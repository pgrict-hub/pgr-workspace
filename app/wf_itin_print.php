<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.8.0 — the printed Itinerary of Travel (one A4 page per traveller; long itineraries continue on further pages,
 * split in the browser by assets/print/itin-print.js). Drawn as native HTML after PGR's Itinerary workbook.
 *   Prepared by:  the employee who filed the request (v4.8.2; their signature image when applied on submitting).
 *   I certify:    the head of office (immediate supervisor): who approved, else the assigned head (v4.8.2).
 *   Approved by:  the Governor who approved, else the Governor on record (v4.8.2).
 * Same watermark rule as the request form: nothing is final until the request is approved.
 */
require_once __DIR__.'/wf_itinerary.php';

/** The travellers to print, with their itinerary key: the request's traveller rows (not removed), or for a draft the payload's list. */
function wf_itin_people(array $r): array {
    $p = $r['payload']; $filer = (string)$r['employee_id']; $out = [];
    $hasRows = (string)$r['kind'] === 'travel' && wf_one('SELECT TOP (1) 1 AS x FROM dbo.portal_request_travellers WHERE request_id=?', [(int)$r['id']]);
    if (($p['travel_mode'] ?? 'self') === 'group' && !$hasRows) {
        foreach ((array)($p['travellers'] ?? []) as $t) {
            $me = (string)($t['employee_id'] ?? '') === $filer;
            $out[] = ['key'=>$me ? 'me' : (string)($t['hrmis_id'] ?? ''), 'name'=>(string)($t['full_name'] ?? ''), 'position'=>(string)($t['position'] ?? ''), 'me'=>$me];
        }
        return $out;
    }
    foreach (wf_travellers_of(['payload'=>wf_json($p)] + $r) as $t) {   // wf_travellers_of reads the stored (JSON) payload; the print's is decoded
        if (!empty($t['removed_at'])) continue;
        $key = wf_itin_key((string)$t['employee_id'], $filer);
        $out[] = ['key'=>$key, 'name'=>(string)$t['full_name'], 'position'=>(string)$t['position'], 'me'=>$key === 'me'];
    }
    return $out;
}

function wf_itin_ptime(string $t): string { return $t === '' ? '' : date('g:i A', (int)strtotime('2000-01-01 '.$t)); }
function wf_itin_pmoney(int $c): string { return $c > 0 ? number_format($c / 100, 2) : ''; }
function wf_itin_cents_of(mixed $v): int { return (int)round(((float)$v) * 100); }

/**
 * v4.8.2 — the three signatories of the Itinerary, named even before anyone acted:
 *   prepared: the employee who filed the request (the signed-in user who prepared it); signature image = the one applied on submitting.
 *   certify:  the Department Head who approved, else the head of the filer's office (Administration -> Leave & Travel approvers).
 *   approve:  the Governor who approved, else the Governor on record (role holder, else the Travel Order letterhead).
 * Each: ['id' (employee id, '' when unknown), 'name', 'designation', 'action' (portal_actions row or null)].
 */
function wf_itin_signers(array $r): array {
    $p = $r['payload']; $a = wf_applicant_parts($p)[0]; $status = (string)$r['status'];   // v4.14.1: Someone else - the traveller
    $out = ['prepared'=>['id'=>(string)$r['employee_id'], 'name'=>(string)($a['full_name'] ?? ''), 'designation'=>(string)($a['position'] ?? ''), 'action'=>wf_latest($r, 'submit')]];
    $head = wf_latest($r, 'approve', 'head');
    if ($head) $out['certify'] = ['id'=>(string)$head['actor_id'], 'name'=>(string)$head['actor_name'], 'designation'=>(string)$head['designation'], 'action'=>$head];
    else {
        $out['certify'] = ['id'=>'', 'name'=>(string)($p['head']['name'] ?? ''), 'designation'=>(string)($p['head']['designation'] ?? ''), 'action'=>null];
        try {
            $h = wf_resolve_head((string)$r['office_ab'], 'travel', wf_request_people($r));
            if ($h['ok']) $out['certify'] = ['id'=>(string)$h['head']['id'], 'name'=>(string)$h['head']['name'], 'designation'=>(string)$h['head']['designation'], 'action'=>null];
        } catch (Throwable $e) { error_log('PGR itinerary head: '.$e->getMessage()); }
    }
    $gov = in_array($status, ['approved', 'cancel_pending', 'cancelled'], true) ? wf_latest($r, 'approve', 'governor') : null;
    if ($gov) $out['approve'] = ['id'=>(string)$gov['actor_id'], 'name'=>(string)$gov['actor_name'], 'designation'=>(string)$gov['designation'] ?: 'Provincial Governor', 'action'=>$gov];
    else {
        $out['approve'] = ['id'=>'', 'name'=>'', 'designation'=>'Provincial Governor', 'action'=>null];
        try {
            $rows = wf_role_rows('governor');
            $g = null; foreach ($rows as $x) if ((string)$x['holder'] === 'primary') { $g = $x; break; }
            if ($g) $out['approve'] = ['id'=>(string)$g['employee_id'], 'name'=>(string)$g['full_name'], 'designation'=>'Provincial Governor', 'action'=>null];
            else { $lh = wf_to_letterhead(); $out['approve']['name'] = (string)$lh['governor_name']; }
        } catch (Throwable $e) { error_log('PGR itinerary governor: '.$e->getMessage()); }
    }
    return $out;
}

/** Every itinerary page of a travel request ('' when it has no itinerary). */
function wf_itin_sheets(array $r): string {
    $p = $r['payload']; $it = $p['itinerary'] ?? null;
    if (!is_array($it) || !wf_itin_rows_of($it)) return '';
    $o = '';
    foreach (wf_itin_people($r) as $person) $o .= wf_itin_sheet($r, $it, $person);
    return $o;
}

function wf_itin_sheet(array $r, array $it, array $person): string {
    $p = $r['payload']; $wm = wf_watermark($r); $status = (string)$r['status'];
    $info = $it['people'][$person['key']] ?? ['sg'=>'', 'residence'=>''];
    $station = (string)($it['station'] ?? '');
    $sg = wf_itin_signers($r);
    $purpose = trim((string)preg_replace('/^to\s+/i', '', trim((string)($p['purpose'] ?? ''))));
    $purpose = $purpose !== '' ? 'To '.$purpose : (string)($p['title_activity'] ?? '');
    $rows = ''; $grand = 0; $prev = null;
    foreach (wf_itin_rows_of($it) as $x) {
        $date = (string)($x['date'] ?? ''); $first = $date !== $prev; $prev = $date;
        $dl = $date !== '' ? date('M j', (int)strtotime($date)) : '';
        $fare = wf_itin_cents_of($x['transport'] ?? 0); $inc = wf_itin_cents_of($x['incidental'] ?? 0); $meal = wf_itin_cents_of($x['meals'] ?? 0); $lod = wf_itin_cents_of($x['lodging'] ?? 0);
        $sum = $fare + $inc + $meal + $lod; $grand += $sum;
        $rows .= '<tr'.($first ? ' class="day-start"' : '').' data-date="'.og_html($dl).'">'
            .'<td class="c-date">'.($first ? og_html($dl) : '').'</td>'
            .'<td class="c-place">'.og_html((string)($x['place'] ?? '')).'</td><td class="c-time">'.og_html(wf_itin_ptime((string)($x['dep'] ?? ''))).'</td><td class="c-time">'.og_html(wf_itin_ptime((string)($x['arr'] ?? ''))).'</td>'
            .'<td class="c-mode">'.og_html((string)($x['mode'] ?? '')).'</td><td class="c-num">'.wf_itin_pmoney($fare).'</td><td class="c-num">'.wf_itin_pmoney($inc).'</td><td class="c-num">'.wf_itin_pmoney($meal).'</td>'
            .'<td class="c-num">'.wf_itin_pmoney($lod).'</td><td class="c-num c-total">'.wf_itin_pmoney($sum).'</td></tr>';
    }
    $sign = function (?array $action, string $name, string $designation, bool $image) {
        $img = $image && $action && !empty($action['signature_id']) ? '<img alt="Signature image of '.og_html($action['actor_name']).'" src="'.wf_sig_src($action).'">' : '';
        return '<div class="itin-sigspace">'.$img.'</div><strong>'.og_html(mb_strtoupper($name)).'</strong><span>'.og_html($designation).'</span>';
    };
    ob_start(); ?>
    <section class="sheet itin-sheet"><?= $wm !== '' ? '<div class="wf-watermark" aria-hidden="true">'.og_html($wm).'</div>' : '' ?>
      <div class="print-reference"><?= og_html(wf_ref($r)) ?> · ITINERARY OF TRAVEL · <?= og_html(strtoupper(str_replace('_', ' ', $status))) ?> · REV <?= (int)$r['revision'] ?></div>
      <div class="itin-page">
        <header class="itin-agency">Republic of the Philippines<strong>PROVINCE OF ROMBLON</strong><span>Romblon, Romblon</span></header>
        <table class="itin-info"><colgroup><col style="width:46%"><col style="width:30%"><col style="width:24%"></colgroup><tbody>
          <tr><td class="itin-title">ITINERARY OF TRAVEL</td><td><span class="lbl">No.</span><b><?= og_html(wf_ref($r)) ?></b></td><td><span class="lbl">Date:</span><b><?= og_html(wf_pdate((string)($p['filing_date'] ?? ''))) ?></b></td></tr>
          <tr><td><span class="lbl">Name:</span><b><?= og_html(mb_strtoupper($person['name'])) ?></b></td><td><span class="lbl">Position:</span><b><?= og_html(mb_strtoupper($person['position'])) ?></b></td><td><span class="lbl">Monthly Salary:</span><b><?= og_html($info['sg'] ?? '') ?></b></td></tr>
          <tr><td><span class="lbl">Official Station:</span><b><?= og_html(mb_strtoupper($station)) ?></b></td><td colspan="2"><span class="lbl">Residence:</span><b><?= og_html(mb_strtoupper((string)(($info['residence'] ?? '') ?: $station))) ?></b></td></tr>
          <tr><td colspan="3"><span class="lbl">Purpose of Travel:</span><b class="itin-purpose"><?= og_html(mb_strtoupper($purpose)) ?></b></td></tr>
        </tbody></table>
        <table class="itin-table">
          <colgroup><col class="w-date"><col class="w-place"><col class="w-time"><col class="w-time"><col class="w-mode"><col class="w-num"><col class="w-num"><col class="w-num"><col class="w-num"><col class="w-tot"></colgroup>
          <thead>
            <tr><th rowspan="2">Date</th><th rowspan="2">Places to be visited<br><small>(Destination)</small></th><th colspan="2">Time</th><th rowspan="2">Means of<br>Transpor&shy;tation</th><th colspan="5">Allowable Expenses</th></tr>
            <tr><th>Departure</th><th>Arrival</th><th>Transpor&shy;tation</th><th>Incidental Expenses</th><th>Meal Allowance</th><th>Lodging</th><th>Total Amount</th></tr>
          </thead>
          <tbody><?= $rows ?></tbody>
        </table>
        <div class="itin-foot">
          <table class="itin-sum"><tbody><tr><td>Total</td><td class="c-num"><?= og_html(number_format($grand / 100, 2)) ?></td></tr></tbody></table>
          <div class="itin-signs">
            <div class="itin-cert"><p>I CERTIFY THAT: (1) I have reviewed the foregoing itinerary, (2) the travel is necessary to the service, (3) the period covered is reasonable and (4) the expenses claimed are proper.</p>
              <div class="itin-sign"><?= $sign($sg['certify']['action'], $sg['certify']['name'], $sg['certify']['designation'] ?: 'Immediate Supervisor', true) ?></div></div>
            <div class="itin-right">
              <div class="itin-lbl">PREPARED BY:</div><div class="itin-sign"><?= $sign($sg['prepared']['action'], $sg['prepared']['name'], $sg['prepared']['designation'], true) ?></div>
              <div class="itin-lbl">APPROVED BY:</div><div class="itin-sign"><?= $sign($sg['approve']['action'], $sg['approve']['name'], $sg['approve']['designation'], true) ?></div>
            </div>
          </div>
          <p class="itin-note">Daily travel expenses: <?= og_html(WF_DTE['basis']) ?>, PHP <?= og_html(number_format((float)WF_DTE['daily'], 2)) ?> a day (lodging 50%, meals 30%, incidental expenses 20%). Prepared in PGR-WORKSPACE from travel request <?= og_html(wf_ref($r)) ?>.</p>
        </div>
      </div>
    </section>
    <?php
    return (string)ob_get_clean();
}
