<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.0.6 — printable documents of Leave and Travel requests.
 *   leave/print.php   CSC Form 6 (Application for Leave), drawn as native HTML so it stays sharp at any printer resolution.
 *   travel/print.php  doc=request: the Travel Request form (the portal's form image with the entries placed on it)
 *                     doc=order:   the Travel Order, native HTML, built from the immutable snapshot taken when the Governor approved.
 *
 * RULES (all enforced here, on the server)
 *   - Only a person who may READ the request (wf_view_request) can open its print page: the same check as the details. Every print is audited.
 *   - A document is "final" only when the request is APPROVED. In every other state the page carries a large watermark naming the state
 *     (DRAFT, NOT YET APPROVED, RETURNED, DISAPPROVED, CANCELLED…) and the approval boxes (7.C approved days, the Travel Order) are not filled.
 *   - Nothing prints by itself: the page offers a Print / Save as PDF button. Notifications never open or print a document.
 *   - SIGNATURES are shown only when a signature IMAGE was applied by the person on that action; otherwise the space is left for a signature
 *     by hand. An image is never presented as a digital (P12) signature. The footer of the Travel Order states which of the two applies.
 *   - The Travel Order shows what was approved (its snapshot), its number and a verification code (the snapshot's SHA-256), and "VOID"
 *     when the trip was cancelled after approval.
 */
require_once __DIR__.'/wf_flow.php';
require_once __DIR__.'/wf_itin_print.php';   // v4.8.0: the Itinerary of Travel

function wf_pdate(?string $s): string { return $s ? date('m/d/Y', (int)strtotime(substr($s, 0, 10))) : ''; }
/** The calendar date in Manila of a UTC timestamp stored by the database (an order approved at 06:00 Manila time is still that day's order). */
function wf_pdate_pht(?string $utc): string {
    if (!$utc) return '';
    try { return (new DateTimeImmutable(substr($utc, 0, 19), new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Manila'))->format('m/d/Y'); }
    catch (Throwable) { return wf_pdate($utc); }
}
function wf_pdays(mixed $v): string { return rtrim(rtrim(number_format((float)$v, 3, '.', ''), '0'), '.'); }
function wf_pmoney(mixed $v): string { return number_format((float)$v, 2); }

/** The request with everything the form needs, for a person who may read it. */
function wf_print_load(array $actor, string $kind, int $id): array {
    $r = wf_view_request($actor, $id);
    wf_kind_check($r, $kind);
    $r['payload'] = wf_decode((string)$r['payload']);
    $r['certification'] = wf_decode((string)($r['certification'] ?? '')) ?: null;
    $r['actions'] = wf_history((int)$r['id']);
    return $r;
}
/** The latest action of this kind in the CURRENT revision (and, when given, taken at this step). */
function wf_latest(array $r, array|string $actions, ?string $fromStage = null): ?array {
    $actions = (array)$actions;
    foreach (array_reverse($r['actions']) as $a)
        if (in_array($a['action'], $actions, true) && (int)$a['revision'] === (int)$r['revision'] && ($fromStage === null || (string)$a['from_stage'] === $fromStage)) return $a;
    return null;
}
/** What the large watermark says for a request in this state ('' = the document is final and carries none). */
function wf_watermark(array $r): string {
    if (wf_stage_of($r) === 'legacy_review') return 'OLD PORTAL — NOT VALID';
    return match ((string)$r['status']) {
        'approved' => '', 'draft' => 'DRAFT — NOT SUBMITTED', 'submitted', 'pending_approval' => 'NOT YET APPROVED', 'returned' => 'RETURNED FOR CORRECTION',
        'declined' => 'DISAPPROVED', 'cancelled' => 'CANCELLED', 'cancel_pending' => 'APPROVED — CANCELLATION REQUESTED', default => 'NOT APPROVED',
    };
}

function wf_pvalue(mixed $text, string $label, string $class = ''): string {
    return '<span class="leave-value '.og_html($class).'" data-label="'.og_html($label).'">'.og_html($text ?? '').'</span>';
}
function wf_pbox(bool $checked): string { return '<span class="leave-checkbox'.($checked ? ' checked' : '').'" role="img" aria-label="'.($checked ? 'Checked' : 'Not checked').'">'.($checked ? 'X' : '').'</span>'; }
/** The image link of a signature on a printed form: the file and the request it was applied to (the file endpoint re-checks who may see it). */
function wf_sig_src(array $action): string {
    return 'file.php?id='.rawurlencode((string)$action['signature_id']).(isset($action['request_id']) ? '&amp;r='.(int)$action['request_id'] : '');
}
function wf_psign(?array $action, string $name, string $designation, string $label): string {
    $o = '<div class="leave-signature"><div class="leave-signature-space">';
    if ($action && !empty($action['signature_id'])) $o .= '<img alt="Signature image of '.og_html($action['actor_name']).'" src="'.wf_sig_src($action).'">';
    return $o.'</div>'.wf_pvalue($name, $label, 'signer-name').wf_pvalue($designation, $label.': designation', 'signer-designation').'</div>';
}
function wf_pfield(float $x, float $y, float $w, float $h, mixed $text, string $class = '', string $label = 'Additional information'): string {
    if ($text === null || $text === '') return '';
    return '<div class="field '.og_html($class).'" data-label="'.og_html($label).'" style="left:'.$x.'px;top:'.$y.'px;width:'.$w.'px;height:'.$h.'px">'.nl2br(og_html($text)).'</div>';
}
function wf_psig_img(?array $action, float $x, float $y, float $w, float $h): string {
    if (!$action || empty($action['signature_id'])) return '';
    return '<img class="signature" alt="Signature image of '.og_html($action['actor_name']).'" src="'.wf_sig_src($action).'" style="left:'.$x.'px;top:'.$y.'px;width:'.$w.'px;height:'.$h.'px">';
}

/** CSC Form 6. $final = approved: only then are 7.C (approved days) and the Governor's decision filled. */
function wf_print_leave_sheet(array $r): string {
    $p = $r['payload']; $u = $p['applicant'] ?? []; $cert = $r['certification'];
    $submit = wf_latest($r, 'submit'); $hr = wf_latest($r, 'certify'); $rec = wf_latest($r, ['recommend', 'not_recommend']);
    $approve = wf_latest($r, 'approve', 'governor'); $decline = wf_latest($r, 'decline', 'governor'); $hrDecline = wf_latest($r, 'decline', 'hr');
    $status = (string)$r['status'];
    $approved = $approve && $cert && in_array($status, ['approved', 'cancel_pending', 'cancelled'], true);
    $favorable = $rec && $rec['action'] === 'recommend'; $unfavorable = $rec && $rec['action'] === 'not_recommend';
    $final = $approved ? $approve : ($status === 'declined' ? $decline : null);
    $govName = $final['actor_name'] ?? ''; $govDes = 'Provincial Governor';
    $other = [];
    if (in_array('Others', $p['leave_types'] ?? [], true)) $other[] = $p['other_leave'] ?? '';
    if (in_array('Wellness Leave', $p['leave_types'] ?? [], true)) $other[] = 'Wellness Leave';
    $details = $p['details'] ?? [];
    $citations = ['Sec. 51, Rule XVI, Omnibus Rules Implementing E.O. No. 292', 'Sec. 25, Rule XVI, Omnibus Rules Implementing E.O. No. 292', 'Sec. 43, Rule XVI, Omnibus Rules Implementing E.O. No. 292',
        'R.A. No. 11210 / IRR issued by CSC, DOLE and SSS', 'R.A. No. 8187 / CSC MC No. 71, s. 1998, as amended', 'Sec. 21, Rule XVI, Omnibus Rules Implementing E.O. No. 292', 'RA No. 8972 / CSC MC No. 8, s. 2004',
        'Sec. 68, Rule XVI, Omnibus Rules Implementing E.O. No. 292', 'RA No. 9262 / CSC MC No. 15, s. 2005', 'Sec. 55, Rule XVI, Omnibus Rules Implementing E.O. No. 292', 'RA No. 9710 / CSC MC No. 25, s. 2010',
        'CSC MC No. 2, s. 2012, as amended', 'R.A. No. 8552'];
    $wm = wf_watermark($r);
    ob_start(); ?>
    <section class="sheet leave-sheet"><?= $wm !== '' ? '<div class="wf-watermark" aria-hidden="true">'.og_html($wm).'</div>' : '' ?>
      <div class="leave-page">
        <header class="leave-header">
          <div class="leave-form-meta"><span>Civil Service Form No. 6<br>Revised 2020</span><strong>ANNEX A</strong></div>
          <div class="leave-agency"><img src="../assets/logo.png" alt="Provincial seal"><div>Republic of the Philippines<strong>PROVINCIAL GOVERNMENT OF ROMBLON</strong><span>Romblon, Romblon</span></div><div class="leave-receipt">Stamp of Date of Receipt</div></div>
          <h1>APPLICATION FOR LEAVE</h1>
        </header>
        <div class="leave-form">
          <div class="leave-identity leave-row">
            <div class="leave-cell"><div class="leave-label">1. OFFICE / DEPARTMENT</div><?= wf_pvalue(($u['department'] ?? '') ?: ($u['office_ab'] ?? ''), 'Office / department', 'identity-value') ?></div>
            <div class="leave-cell"><div class="leave-label">2. NAME</div><div class="leave-name-grid"><?php foreach (['last_name'=>'Last', 'first_name'=>'First', 'middle_name'=>'Middle'] as $key => $label): ?><div><span class="leave-name-label">(<?= $label ?>)</span><?= wf_pvalue($u[$key] ?? '', $label.' name', 'name-value') ?></div><?php endforeach; ?></div></div>
          </div>
          <div class="leave-employment leave-row">
            <div class="leave-cell"><div class="leave-label">3. DATE OF FILING</div><?= wf_pvalue(wf_pdate($p['filing_date'] ?? ''), 'Date of filing') ?></div>
            <div class="leave-cell"><div class="leave-label">4. POSITION</div><?= wf_pvalue($u['position'] ?? '', 'Position') ?></div>
            <div class="leave-cell"><div class="leave-label">5. SALARY</div><?= wf_pvalue($p['salary'] ?? '', 'Salary') ?></div>
          </div>
          <h2 class="leave-band">6. DETAILS OF APPLICATION</h2>
          <div class="leave-application leave-two-cols leave-row">
            <div class="leave-cell leave-types"><h3>6.A TYPE OF LEAVE TO BE AVAILED OF</h3><div class="leave-type-list">
            <?php foreach ($citations as $i => $citation): $type = WF_LEAVE_TYPES[$i]; ?>
              <div class="leave-type-option"><?= wf_pbox(in_array($type, $p['leave_types'] ?? [], true)) ?><div><span class="leave-type-name"><?= og_html($type) ?></span><small>(<?= og_html($citation) ?>)</small></div></div>
            <?php endforeach; ?></div><div class="leave-others"><span>Others (specify):</span><?= wf_pvalue(implode('; ', array_filter($other)), 'Other leave type') ?></div></div>
            <div class="leave-cell leave-details"><h3>6.B DETAILS OF LEAVE</h3>
              <div class="leave-detail-group"><h4>In case of Vacation / Special Privilege Leave:</h4>
                <div class="leave-choice"><?= wf_pbox(in_array('within_philippines', $details, true)) ?><span>Within the Philippines</span></div><?= wf_pvalue($p['within_location'] ?? '', 'Within the Philippines: location', 'detail-value') ?>
                <div class="leave-choice"><?= wf_pbox(in_array('abroad', $details, true)) ?><span>Abroad (specify)</span></div><?= wf_pvalue($p['abroad_location'] ?? '', 'Abroad: destination', 'detail-value') ?>
              </div>
              <div class="leave-detail-group"><h4>In case of Sick Leave:</h4>
                <div class="leave-choice"><?= wf_pbox(in_array('in_hospital', $details, true)) ?><span>In Hospital (specify illness)</span></div><?= wf_pvalue($p['hospital_illness'] ?? '', 'In hospital: illness', 'detail-value') ?>
                <div class="leave-choice"><?= wf_pbox(in_array('outpatient', $details, true)) ?><span>Out Patient (specify illness)</span></div><?= wf_pvalue($p['outpatient_illness'] ?? '', 'Outpatient: illness', 'detail-value') ?>
              </div>
              <div class="leave-detail-group"><h4>In case of Special Leave Benefits for Women:</h4><span class="leave-detail-caption">Specify illness:</span><?= wf_pvalue($p['women_illness'] ?? '', 'Special leave benefits for women: illness', 'detail-value') ?></div>
              <div class="leave-detail-group"><h4>In case of Study Leave:</h4><div class="leave-choice"><?= wf_pbox(in_array('masters', $details, true)) ?><span>Completion of Master's Degree</span></div><div class="leave-choice"><?= wf_pbox(in_array('bar_board', $details, true)) ?><span>BAR / Board Examination Review</span></div></div>
              <div class="leave-detail-group"><h4>Other purpose:</h4><div class="leave-choice"><?= wf_pbox(in_array('monetization', $details, true)) ?><span>Monetization of Leave Credits</span></div><div class="leave-choice"><?= wf_pbox(in_array('terminal', $details, true)) ?><span>Terminal Leave</span></div></div>
            </div>
          </div>
          <div class="leave-duration leave-two-cols leave-row">
            <div class="leave-cell"><h3>6.C NUMBER OF WORKING DAYS APPLIED FOR</h3><?= wf_pvalue(wf_pdays($p['working_days'] ?? 0), 'Days applied for', 'underlined centered') ?><div class="leave-label inclusive-label">INCLUSIVE DATES</div><?= wf_pvalue(wf_pdate((string)$r['date_from']).' - '.wf_pdate((string)$r['date_to']), 'Inclusive dates', 'underlined centered') ?></div>
            <div class="leave-cell"><h3>6.D COMMUTATION</h3><div class="leave-commutation"><div class="leave-choice"><?= wf_pbox(empty($p['commutation'])) ?><span>Not Requested</span></div><div class="leave-choice"><?= wf_pbox(!empty($p['commutation'])) ?><span>Requested</span></div></div><?= wf_psign($submit, (string)($u['full_name'] ?? ''), 'Signature of Applicant', 'Applicant') ?></div>
          </div>
          <h2 class="leave-band">7. DETAILS OF ACTION ON APPLICATION</h2>
          <div class="leave-certification leave-two-cols leave-row">
            <div class="leave-cell"><h3>7.A CERTIFICATION OF LEAVE CREDITS</h3><div class="leave-asof">As of <span><?= $cert ? og_html(wf_pdate((string)($cert['as_of'] ?? ''))) : '' ?></span></div>
              <table class="leave-credit-table"><thead><tr><th scope="col"></th><th scope="col">Vacation Leave</th><th scope="col">Sick Leave</th></tr></thead><tbody>
                <?php foreach ([['Total Earned', 'vacation', 'sick'], ['Less this application', 'vacation_deduction', 'sick_deduction'], ['Balance', 'vacation_after', 'sick_after']] as [$label, $vl, $sl]): ?><tr><th scope="row"><?= $label ?></th><td><?= $cert ? og_html(wf_pdays($cert[$vl] ?? 0)) : '' ?></td><td><?= $cert ? og_html(wf_pdays($cert[$sl] ?? 0)) : '' ?></td></tr><?php endforeach; ?>
              </tbody></table>
              <?php if ($cert) foreach (($cert['additional_deductions'] ?? []) as $x): ?><div class="leave-other-credit"><?= og_html((string)($x['type'] === 'Others' ? ($x['name'] ?? 'Others') : $x['type']).((string)($x['reference'] ?? '') !== '' ? ' '.$x['reference'] : '').': '.wf_pdays($x['before'] ?? 0).' − '.wf_pdays($x['days'] ?? 0).' = '.wf_pdays($x['after'] ?? 0)) ?></div><?php endforeach; ?>
              <?= wf_psign($cert ? $hr : null, $cert ? (string)($hr['actor_name'] ?? $cert['certifier']['full_name'] ?? '') : '', $cert ? (string)($hr['designation'] ?? 'HR certifying officer') : 'Authorized Officer', 'HR certifying officer') ?>
            </div>
            <div class="leave-cell"><h3>7.B RECOMMENDATION</h3><div class="leave-choice"><?= wf_pbox((bool)$favorable) ?><span>For approval</span></div><div class="leave-choice"><?= wf_pbox((bool)$unfavorable) ?><span>For disapproval due to:</span></div><?= wf_pvalue($unfavorable ? ($rec['remarks'] ?? '') : '', 'Head recommendation: reason for disapproval', 'recommendation-reason') ?>
              <?= wf_psign($rec, (string)($rec['actor_name'] ?? ''), (string)($rec['designation'] ?? 'Department Head'), 'Recommending department head') ?>
            </div>
          </div>
          <div class="leave-decision leave-two-cols leave-row">
            <div class="leave-cell"><h3>7.C APPROVED FOR:</h3><div class="leave-approved-days"><span><?= $approved ? og_html(wf_pdays($cert['days_with_pay'] ?? 0)) : '' ?></span> days with pay</div><div class="leave-approved-days"><span><?= $approved ? og_html(wf_pdays($cert['days_without_pay'] ?? 0)) : '' ?></span> days without pay</div><div class="leave-other-action"><span>Others (specify):</span><?= wf_pvalue($approved ? ($cert['other_action'] ?? '') : '', 'Other action or conditions') ?></div></div>
            <div class="leave-cell"><h3>7.D DISAPPROVED DUE TO:</h3><?= wf_pvalue($status === 'declined' ? (($decline['remarks'] ?? '') ?: ($hrDecline['remarks'] ?? '')) : '', 'Reason for disapproval', 'final-reason') ?></div>
          </div>
          <div class="leave-final-signature"><?= wf_psign($final, $govName, $govDes, 'Final leave signatory') ?></div>
        </div>
        <div class="print-reference"><?= og_html(wf_ref($r)) ?> · <?= og_html(strtoupper(str_replace('_', ' ', $status))) ?> · REV <?= (int)$r['revision'] ?></div>
      </div>
    </section>
    <?php
    return (string)ob_get_clean();
}

/** The Travel Request form: the portal's form image with the entries placed on it. */
function wf_print_travel_sheet(array $r): string {
    $p = $r['payload']; [$u, $filedBy] = wf_applicant_parts($p); $submit = wf_latest($r, 'submit'); $head = wf_latest($r, ['approve', 'decline'], 'head'); $budget = wf_latest($r, 'budget');
    if ($filedBy !== null) $submit = null;   // v4.14.1: Someone else - the applicant signs by hand; the filer's eSignature is never printed as the applicant's
    $status = (string)$r['status']; $wm = wf_watermark($r);
    $o = '<section class="sheet">'.($wm !== '' ? '<div class="wf-watermark" aria-hidden="true">'.og_html($wm).'</div>' : '').'<div class="print-reference">'.og_html(wf_ref($r)).' · '.og_html(strtoupper(str_replace('_', ' ', $status))).' · REV '.(int)$r['revision'].($filedBy !== null ? ' - FILED BY '.og_html(mb_strtoupper((string)($filedBy['full_name'] ?? ''))) : '').'</div><div class="form-canvas travel"><img class="form-background" alt="Travel Request Form" src="../assets/print/forms/travel.png">';
    $o .= wf_pfield(261, 245, 264, 21, $u['full_name'] ?? '', 'center bold').wf_pfield(261, 269, 264, 12, $u['position'] ?? '', 'center').wf_pfield(261, 283, 264, 12, $p['contact'] ?? '');
    $o .= wf_pfield(261, 296, 264, 24, $p['reason_for_travel'] ?? '', '', 'Reason for travel').wf_pfield(261, 322, 264, 14, wf_pdate((string)$r['date_from']).' - '.wf_pdate((string)$r['date_to']));
    $o .= wf_pfield(261, 340, 264, 26, $p['title_activity'] ?? '', '', 'Title of conference, meeting or activity').wf_pfield(261, 369, 264, 21, $p['travel_from'] ?? '', '', 'Travel from').wf_pfield(261, 394, 264, 21, $p['travel_to'] ?? '', '', 'Travel to');
    $o .= wf_pfield(80, 431, 445, 12, ($p['source_of_fund_office_name'] ?? '').((float)($p['amount'] ?? 0) > 0 ? ' · PHP '.wf_pmoney($p['amount']) : ''));
    $o .= wf_psig_img($submit, 108, 462, 121, 35).wf_pfield(77, 502, 176, 11, $u['full_name'] ?? '', 'center bold');
    $o .= '<div class="print-mask" style="left:258px;top:458px;width:273px;height:67px"></div><div class="print-rule" style="left:267px;top:499px;width:256px"></div>';
    $o .= wf_psig_img($head, 315, 461, 145, 36).wf_pfield(261, 501, 267, 11, $head['actor_name'] ?? ($p['head']['name'] ?? ''), 'center bold').wf_pfield(261, 513, 267, 11, $head['designation'] ?? ($p['head']['designation'] ?? ''), 'center');
    if (isset($p['budget'])) {
        $b = $p['budget'];
        $o .= wf_pfield(111, 555, 94, 11, wf_pmoney($b['balance'] ?? 0), 'white center');
        $o .= '<div class="print-mask" style="left:77px;top:570px;width:176px;height:64px"></div>'.wf_psig_img($budget, 90, 572, 153, 25).'<div class="print-rule" style="left:83px;top:599px;width:155px"></div>';
        $o .= wf_pfield(80, 601, 173, 11, $budget['actor_name'] ?? ($b['name'] ?? ''), 'center bold').wf_pfield(80, 613, 173, 10, $budget['designation'] ?? ($b['designation'] ?? ''), 'center tiny').wf_pfield(93, 623, 141, 11, wf_pdate((string)($b['date'] ?? '')), 'center');
    }
    if (in_array($status, ['approved', 'cancel_pending'], true)) $o .= wf_pfield(336, 544, 10, 11, '✓', 'check');
    if ($status === 'cancelled') $o .= wf_pfield(336, 557, 10, 11, '✓', 'check');
    return $o.'</div></section>';
}

/** The Travel Order, from the snapshot taken at approval (never from the editable request). */
function wf_print_order_sheet(array $r, array $order): string {
    $s = wf_decode((string)$order['snapshot']); $a = $s['applicant'] ?? []; $voided = (string)$order['status'] === 'voided'; $state = (string)$order['signature_state'];
    $sigId = (string)($order['signature_id'] ?? '');
    $budget = $s['budget'] ?? null; $money = (float)($s['amount'] ?? 0);
    $sigLine = match ($state) {
        'image' => 'Signature: an eSignature image applied by the approving official in PGR-WORKSPACE. It is an image, not a digital (P12) signature.',
        'wet' => 'Signature: signed by hand on the printed copy.',
        default => 'Signature: none applied in PGR-WORKSPACE — to be signed by hand on the printed copy. This printout is not a digitally signed document.',
    };
    $code = strtoupper(substr((string)$order['snapshot_sha256'], 0, 16));
    ob_start(); ?>
    <section class="sheet order-sheet"><?= $voided ? '<div class="wf-watermark" aria-hidden="true">VOID</div>' : '' ?>
      <div class="order-page">
        <header class="order-head"><img src="../assets/logo.png" alt="Provincial seal"><div>Republic of the Philippines<strong>PROVINCIAL GOVERNMENT OF ROMBLON</strong><span>Romblon, Romblon</span><b>OFFICE OF THE GOVERNOR</b></div></header>
        <h1>TRAVEL ORDER</h1>
        <div class="order-meta"><div><span>Travel Order No.</span><strong><?= og_html(wf_to_show_no($order, (string)$order['order_no'])) ?></strong></div><div><span>Date issued</span><strong><?= og_html(wf_pdate_pht((string)$order['issued_at'])) ?></strong></div><div><span>Request</span><strong><?= og_html($s['reference'] ?? wf_ref($r)) ?></strong></div></div>
        <?php if ($voided): ?><p class="order-void">VOIDED <?= og_html(wf_pdate_pht((string)$order['voided_at'])) ?> — <?= og_html($order['void_reason'] ?? '') ?>. This Travel Order is no longer valid.</p><?php endif; ?>
        <table class="order-table"><tbody>
          <tr><th>Name</th><td><?= og_html($a['full_name'] ?? '') ?></td></tr>
          <tr><th>Position</th><td><?= og_html($a['position'] ?? '') ?></td></tr>
          <tr><th>Office / Department</th><td><?= og_html(($a['department'] ?? '') ?: ($a['office_ab'] ?? '')) ?></td></tr>
          <tr><th>Travel from</th><td><?= og_html($s['travel_from'] ?? '') ?></td></tr>
          <tr><th>Destination</th><td><?= og_html($s['travel_to'] ?? '') ?></td></tr>
          <tr><th>Inclusive dates</th><td><?= og_html(wf_pdate($s['date_from'] ?? '')) ?><?= ($s['date_to'] ?? '') !== ($s['date_from'] ?? '') ? ' – '.og_html(wf_pdate($s['date_to'] ?? '')) : '' ?></td></tr>
          <tr><th>Title of conference, meeting or activity</th><td><?= og_html($s['title_activity'] ?? '') ?></td></tr>
          <tr><th>Reason for travel</th><td><?= nl2br(og_html($s['reason_for_travel'] ?? '')) ?></td></tr>
          <?php if (trim((string)($s['purpose'] ?? '')) !== ''): ?><tr><th>Purpose</th><td><?= nl2br(og_html($s['purpose'])) ?></td></tr><?php endif; ?>
          <tr><th>Chargeable against</th><td><?= og_html(($s['source_of_fund'] ?? '') ?: '— (no expenses charged)') ?><?= $money > 0 ? ' · <strong>PHP '.og_html(wf_pmoney($money)).'</strong>' : '' ?></td></tr>
          <?php if ($budget): ?><tr><th>Budget check</th><td>Funds checked by <?= og_html($budget['name'] ?? '') ?>, <?= og_html($budget['designation'] ?? '') ?> on <?= og_html(wf_pdate((string)($budget['date'] ?? ''))) ?><?= !empty($budget['reference']) ? ' · Ref. '.og_html($budget['reference']) : '' ?></td></tr><?php endif; ?>
        </tbody></table>
        <p class="order-clause">The employee named above is authorized to travel on official business as stated. Expenses, if any, are chargeable against the fund indicated, subject to the usual accounting and auditing rules and regulations.</p>
        <div class="order-sign"><div class="order-approved">Approved:</div>
          <div class="order-sigspace"><?php if ($state === 'image' && $sigId !== ''): ?><img alt="Signature image of <?= og_html($s['approved_by']['name'] ?? '') ?>" src="file.php?id=<?= rawurlencode($sigId) ?>&amp;r=<?= (int)$r['id'] ?>"><?php endif; ?></div>
          <strong><?= og_html(strtoupper((string)($s['approved_by']['name'] ?? $order['approved_by_name']))) ?></strong><span><?= og_html($s['approved_by']['designation'] ?? $order['approved_designation']) ?></span>
        </div>
        <footer class="order-foot"><div><?= og_html($sigLine) ?></div><div>Electronic record of PGR-WORKSPACE · approved <?= og_html(substr((string)($s['approved_at'] ?? ''), 0, 16)) ?> · Verification code <?= og_html($code) ?> (first 16 characters of the SHA-256 of the approved record) · Checked in the Governor’s Office with the request <?= og_html($s['reference'] ?? '') ?>.</div></footer>
      </div>
    </section>
    <?php
    return (string)ob_get_clean();
}

/**
 * v4.1.1 — the Travel Order PDF a person who may read the request opens from it: the saved (signed) file, or for a voided order a copy
 * marked VOID. ['bytes'=>, 'name'=>] — null for a Travel Order issued before v4.1.1 (no printed number), which keeps its HTML page. Audited.
 */
function wf_print_order_pdf(array $actor, int $requestId): ?array {
    $r = wf_view_request($actor, $requestId);
    wf_kind_check($r, 'travel');
    $order = wf_travel_order_of((int)$r['id']);
    if (!$order) og_fail('The Travel Order is issued only after the Governor approves the request.', 422);
    if (trim((string)($order['printed_no'] ?? '')) === '') return null;
    $bytes = (string)$order['status'] === 'voided' ? wf_to_void_pdf($order) : wf_to_pdf($order, (string)$actor['id'])['bytes'];
    wf_audit((string)$actor['id'], 'request', (string)$r['id'], 'print', null, ['doc'=>'order', 'format'=>'pdf', 'status'=>$r['status'], 'revision'=>(int)$r['revision'], 'order'=>$order['printed_no']]);
    return ['bytes'=>$bytes, 'name'=>'Travel Order '.$order['printed_no'].'.pdf'];
}

/** The whole print page. $doc: 'request' (the form) or 'order' (Travel Order). Audited. */
function wf_print_page(array $actor, string $kind, int $id, string $doc = 'request', bool $instructions = false): string {
    $r = wf_print_load($actor, $kind, $id);
    if ($doc === 'order' && $kind !== 'travel') og_fail('Only a travel request has a Travel Order.', 404);
    if ($doc === 'itinerary' && $kind !== 'travel') og_fail('Only a travel request has an itinerary.', 404);
    $final = (string)$r['status'] === 'approved' && wf_stage_of($r) !== 'legacy_review';
    $order = $kind === 'travel' ? wf_travel_order_of((int)$r['id']) : null;
    if ($kind === 'travel' && $doc === 'order') {
        if (!$order) og_fail('The Travel Order is issued only after the Governor approves the request.', 422);
        $sheets = wf_print_order_sheet($r, $order); $final = $final && (string)$order['status'] === 'issued'; $title = 'Travel Order '.$order['order_no'];
    } elseif ($kind === 'leave') {
        $sheets = wf_print_leave_sheet($r).($instructions ? '<section class="sheet"><div class="form-canvas leave"><img class="form-background" alt="CSC leave instructions" src="../assets/print/forms/leave-instructions.png"></div></section>' : ''); $title = 'Leave request '.wf_ref($r);
    } elseif ($doc === 'itinerary') {   // v4.8.0: the itinerary pages alone
        $sheets = wf_itin_sheets($r); if ($sheets === '') og_fail('This travel request has no itinerary.', 404); $title = 'Itinerary of Travel '.wf_ref($r);
    } else { $sheets = wf_print_travel_sheet($r).wf_itin_sheets($r); $title = 'Travel request '.wf_ref($r); }   // v4.8.0: the form, then the itinerary
    wf_audit((string)$actor['id'], 'request', (string)$r['id'], 'print', null, ['doc'=>$doc, 'status'=>$r['status'], 'revision'=>(int)$r['revision']]);
    $note = $final ? 'Approved document' : 'Preview only — '.og_html(wf_watermark($r) ?: 'not final').'. It cannot be used as an approval.';
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>'.og_html($title).'</title>'
        .'<link rel="stylesheet" href="../assets/print/print.css"><link rel="stylesheet" href="../assets/print/leave-print.css?v=4.1.0"><link rel="stylesheet" href="../assets/print/wf-print.css?v=1"><link rel="stylesheet" href="../assets/print/itin-print.css?v=1"></head><body>'
        .'<div class="print-toolbar"><strong>'.og_html($title).'</strong><span class="'.($final ? 'wf-final' : 'wf-draft').'">'.$note.'</span><span>A4 portrait · Scale 100% · Margins: None · Headers and footers: Off · To save a PDF choose “Save as PDF” as the printer</span><button id="printButton" disabled>Preparing…</button></div>'
        .'<div class="print-error" id="printError" role="alert" hidden></div>'.$sheets.'<script src="../assets/print/itin-print.js?v=1"></script><script src="../assets/print/print.js?v=a4-clear-1"></script></body></html>';
}
