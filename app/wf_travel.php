<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.0.6 — Travel Request (phase 6): the request, the PBO budget review, the Governor's approval and the Travel Order.
 * Sequence: Employee → Department Head → PBO (checks the budget and approves) → Governor → Travel Order (printable).
 *   - Nothing moves past the PBO step without a recorded PBO "approved" result (portal_budget_reviews, one per submission).
 *   - A request without a fund source (when money is requested), or without an assigned Head / PBO / Governor, is refused with the
 *     reason; nothing is approved by default.
 *   - The Travel Order exists only after the Governor approves. It has its own number (TO-YYYY-NNNN, never the Job Order sequence),
 *     is created in the same transaction as the approval, keeps an immutable snapshot of what was approved and its SHA-256,
 *     and is voided (not deleted) when an approved trip is cancelled. "Automatically print" means the document is made ready and
 *     Print / Download is offered — nothing is ever printed by itself.
 */
require_once __DIR__.'/wf_core.php';
require_once __DIR__.'/wf_places.php';
require_once __DIR__.'/wf_fund.php';   // v4.2.0: the Source of fund from a list of offices
require_once __DIR__.'/wf_to_doc.php';
require_once __DIR__.'/wf_to_mail.php';
require_once __DIR__.'/wf_group_order.php';
require_once __DIR__.'/wf_itinerary.php';   // v4.8.0: the Itinerary of Travel inside the request   // v4.3.0: the requests a Travel Order covers (database/055)

/** v4.1.1 needs database/052 (monthly number, saved PDF, email log): refuse with the exact next step instead of a raw SQL error. $recheck: look again (tests). */
function wf_to_ready(bool $recheck = false): void {
    static $ok = false;
    if ($ok && !$recheck) return;
    $ok = false;
    $r = wf_one("SELECT CASE WHEN OBJECT_ID(N'dbo.portal_travel_order_month_seq', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.portal_travel_order_files', N'U') IS NOT NULL
        AND OBJECT_ID(N'dbo.portal_travel_order_mail', N'U') IS NOT NULL AND COL_LENGTH(N'dbo.portal_travel_orders', N'printed_no') IS NOT NULL THEN 1 ELSE 0 END AS ok");
    if (empty($r['ok'])) og_fail('Travel Orders need the v4.1.1 database update. Ask IT to run database/052_pgr_travel_order_number_pdf_mail.sql on the Tracking System database in SQL Server Management Studio.', 503);
    $ok = true;
}

/** Travel request fields (names kept compatible with the employee portal's reimbursement filing). */
function wf_travel_payload(array $applicant, array $d, bool $submit, ?array $old = null): array {
    $p = [];
    $p['date_from'] = wf_date($d['date_from'] ?? '', 'travel start date'); $p['date_to'] = wf_date($d['date_to'] ?? '', 'travel end date');
    if ($p['date_to'] < $p['date_from']) og_fail('The end date must be on or after the start date.');
    // v4.2.0: a travel request cannot be filed late (a draft may hold any dates; approvals of requests already filed are not affected).
    // A request already submitted on time (returned, or withdrawn to edit) may be resubmitted with its own departure date after it passed (user decision).
    $filedOnTime = $old !== null && !empty($old['submitted_at']) && substr((string)$old['date_from'], 0, 10) === $p['date_from'];
    if ($submit && $p['date_from'] < wf_today() && !$filedOnTime) og_fail('The departure date cannot be earlier than today: travel requests cannot be filed late.', 422);
    $p['filing_date'] = wf_today(); $p['applicant'] = wf_snapshot($applicant);
    $p['contact'] = wf_text($d, 'contact', 80, false, 'the contact number');
    // v4.1.1: the purpose is required on submit (it completes the Travel Order's sentence "…, to ___")
    $labels = ['reason_for_travel'=>[350, 'the reason for travel'], 'title_activity'=>[220, 'the title of the conference, meeting or activity'], 'purpose'=>[350, 'the purpose']];
    foreach ($labels as $k => [$max, $label]) $p[$k] = wf_text($d, $k, $max, $submit, $label);
    wf_travel_places($p, $d, $submit);
    $p += wf_group_travellers($applicant, $d, $submit);   // v4.3.0: a request for several employees of the filer's department
    wf_itin_apply($p, $applicant, $d, $submit);   // v4.8.0: the itinerary; the amount requested is its total for every traveller (the browser's amount is not taken)
    $p += wf_fund_resolve($d, $submit, wf_units($p['amount'], 2) > 0);   // v4.2.0: from the office list (the browser's text is never taken while a list can be read)
    if (!empty($p['for_other']) && !empty($p['travellers'][0])) { $p['filed_by'] = $p['applicant']; $p['applicant'] = wf_traveller_snapshot($p['travellers'][0]); }   // v4.14.1: Someone else - the traveller is the applicant, the account owner filed it
    $p['payee'] = !empty($p['for_other']) && !empty($p['travellers'][0]['full_name']) ? (string)$p['travellers'][0]['full_name'] : (string)$applicant['full_name'];   // v4.14.0: Someone else is paid, not the filer
    return $p;
}

/**
 * v4.1.1 — the places of a travel request. With the PSGC lists readable: Province → City/Municipality → Barangay (optional) for both
 * sides, checked and named from the database. Abroad: typed Country and City ("Tokyo, Japan"). When the lists cannot be read the
 * places are typed as in v4.1.0 ('place_typed' records it).
 */
function wf_travel_places(array &$p, array $d, bool $submit): void {
    foreach (['from', 'to'] as $side) foreach (['region', 'province', 'citymun', 'brgy'] as $part) { $p[$side.'_'.$part.'_code'] = ''; $p[$side.'_'.$part.'_desc'] = ''; }
    $abroad = wf_flag($d, 'to_abroad');
    $p['to_abroad'] = $abroad; $p['to_country'] = ''; $p['to_city'] = ''; $p['place_typed'] = false;
    $one = fn(string $k, string $label) => (string)preg_replace('/\s+/u', ' ', wf_text($d, $k, 80, $submit, $label));
    if (!wf_places_ok()) {
        $p['place_typed'] = true;
        $p['travel_from'] = wf_text($d, 'travel_from', 180, $submit, 'where you travel from');
        if (!$abroad) { $p['travel_to'] = wf_text($d, 'travel_to', 180, $submit, 'the destination'); return; }
    } else {
        $from = wf_place_resolve($d, 'from', $submit);
        foreach (['region', 'province', 'citymun', 'brgy'] as $part) { $p['from_'.$part.'_code'] = $from[$part.'_code']; $p['from_'.$part.'_desc'] = $from[$part.'_desc']; }
        $p['travel_from'] = $from['text'];
        if (!$abroad) {
            $to = wf_place_resolve($d, 'to', $submit);
            foreach (['region', 'province', 'citymun', 'brgy'] as $part) { $p['to_'.$part.'_code'] = $to[$part.'_code']; $p['to_'.$part.'_desc'] = $to[$part.'_desc']; }
            $p['travel_to'] = $to['text'];
            return;
        }
    }
    $p['to_country'] = $one('to_country', 'the country'); $p['to_city'] = $one('to_city', 'the city');
    $p['travel_to'] = $p['to_city'] !== '' && $p['to_country'] !== '' ? $p['to_city'].', '.$p['to_country'] : trim($p['to_city'].' '.$p['to_country']);
}

/** One decision at one step of a travel request ($stage 'cancel' = a cancellation review). See wf_leave_decide for the return shape. */
function wf_travel_decide(array $actor, array $r, string $stage, string $decision, array $d): array {
    $remarks = wf_text($d, 'remarks', 1500, !in_array($decision, ['approve'], true), 'your remarks');
    $sig = wf_signature_for($actor, $d);
    $payload = wf_decode((string)$r['payload']);
    $des = wf_actor_designation($actor, $stage === 'cancel' ? 'governor' : $stage, $r);
    $out = ['remarks'=>$remarks, 'signature'=>$sig, 'designation'=>$des];
    if ($stage === 'pbo') return wf_travel_pbo($actor, $r, $payload, $decision, $d, $out, $remarks, $des);
    if ($decision === 'return')  return $out + ['o'=>['status'=>'returned', 'stage'=>null, 'action'=>'return', 'head_id'=>null]];
    if ($decision === 'decline') return $out + ['o'=>['status'=>'declined', 'stage'=>null, 'action'=>'decline', 'head_id'=>null]];
    switch ($stage) {
        case 'head':
            $payload['head'] = ['id'=>(string)$actor['id'], 'name'=>(string)$actor['full_name'], 'designation'=>$des];
            return $out + ['o'=>['status'=>'pending_approval', 'stage'=>'pbo', 'action'=>'approve', 'payload'=>$payload, 'head_id'=>null]];
        case 'governor':
            $order = wf_travel_order_issue($actor, $r, $payload, $des, $sig, is_string($d['order_no'] ?? null) ? $d['order_no'] : null);
            return $out + ['o'=>['status'=>'approved', 'stage'=>null, 'action'=>'approve', 'head_id'=>null], 'order'=>$order];
        case 'cancel':
            $note = $remarks !== '' ? ' — '.$remarks : '';
            $order = wf_travel_order_of((int)$r['id']);
            if (!empty($payload['removal'])) {   // v4.3.0: one traveller taken off an approved group request (spec §7)
                $eid = (string)((array)$payload['removal'])[0]; unset($payload['removal']);
                if ($decision !== 'approve_cancel') return $out + ['o'=>['status'=>'approved', 'stage'=>null, 'action'=>'decline_removal', 'payload'=>$payload, 'head_id'=>null]];
                $who = wf_one('SELECT full_name FROM dbo.portal_request_travellers WHERE request_id=? AND employee_id=?', [(int)$r['id'], $eid]);
                wf_exec('UPDATE dbo.portal_request_travellers SET removed_at=SYSUTCDATETIME(), removed_by=? WHERE request_id=? AND employee_id=? AND removed_at IS NULL', [(string)$actor['id'], (int)$r['id'], $eid]);
                $left = wf_travellers_of($r);
                if ($order) wf_order_void_reissue($actor, $order, 'Traveller removed: '.(string)($who['full_name'] ?? $eid).' ('.wf_ref($r).')'.$note, $left ? null : (int)$r['id'], $sig);
                return $out + ['o'=>['status'=>$left ? 'approved' : 'cancelled', 'stage'=>null, 'action'=>'approve_removal', 'payload'=>$payload, 'head_id'=>null]];
            }
            if ($decision === 'approve_cancel') {   // v4.3.0: the order is voided and re-issued for the other requests it covered (spec D4)
                if ($order) wf_order_void_reissue($actor, $order, 'Cancelled: '.wf_ref($r).$note, (int)$r['id'], $sig);
                return $out + ['o'=>['status'=>'cancelled', 'stage'=>null, 'action'=>'approve_cancel', 'head_id'=>null]];
            }
            return $out + ['o'=>['status'=>'approved', 'stage'=>null, 'action'=>'decline_cancel', 'head_id'=>null]];
    }
    og_fail('This decision is not available for the request’s present step.', 409);
}

/** The PBO step: the budget result is recorded (one per submission) and decides whether the request may go to the Governor. */
function wf_travel_pbo(array $actor, array $r, array $payload, string $decision, array $d, array $out, string $remarks, string $des): array {
    $requested = (string)($payload['amount'] ?? '0.00');
    $fundSource = wf_text($d, 'fund_source', 200, $decision === 'approve', 'the source of fund checked');
    if ($fundSource === '' && $decision !== 'approve') $fundSource = (string)($payload['source_of_fund_office_name'] ?? '');
    $reference = wf_text($d, 'budget_reference', 100, false, 'the budget reference');
    $needBalance = $decision === 'approve' && wf_units($requested, 2) > 0;
    $hasBalance = isset($d['available_balance']) && $d['available_balance'] !== '' && $d['available_balance'] !== null;
    if ($needBalance && !$hasBalance) og_fail('Enter the available balance you checked. A request that asks for money cannot be approved without it.', 422);
    $balance = $hasBalance ? wf_decimal(wf_units($d['available_balance'], 2), 2) : null;
    if ($decision === 'approve' && $balance !== null && wf_units($requested, 2) > wf_units($balance, 2))
        og_fail('The available balance is lower than the requested amount. Record "Insufficient funds" instead of approving.', 409);
    $result = ['approve'=>'approved', 'insufficient'=>'insufficient', 'return'=>'returned', 'decline'=>'disapproved'][$decision] ?? null;
    if ($result === null) og_fail('This decision is not available at the budget step.', 409);
    try {
        wf_exec('INSERT dbo.portal_budget_reviews(request_id, revision, result, fund_source, budget_reference, requested_amount, available_balance, remarks, reviewer_id, reviewer_name, designation) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [(int)$r['id'], (int)$r['revision'], $result, $fundSource, $reference, $requested, $balance, $remarks, (string)$actor['id'], mb_substr((string)$actor['full_name'], 0, 310), mb_substr($des, 0, 200)]);
    } catch (OgError $e) {
        if (wf_is_duplicate()) og_fail('The budget for this submission was already reviewed. Reload the request.', 409);
        throw $e;
    }
    if ($decision === 'approve') {
        $payload['budget'] = ['balance'=>$balance ?? '0.00', 'date'=>wf_today(), 'name'=>(string)$actor['full_name'], 'designation'=>$des, 'remarks'=>$remarks, 'fund_source'=>$fundSource, 'reference'=>$reference, 'requested'=>$requested];
        return $out + ['o'=>['status'=>'pending_approval', 'stage'=>'governor', 'action'=>'budget', 'payload'=>$payload, 'head_id'=>null]];
    }
    $action = $decision === 'insufficient' ? 'insufficient' : ($decision === 'decline' ? 'decline' : 'return');
    return $out + ['o'=>['status'=>$decision === 'decline' ? 'declined' : 'returned', 'stage'=>null, 'action'=>$action, 'head_id'=>null]];
}

/**
 * The Travel Order of an approved request: a unique number per year, an immutable snapshot and its SHA-256. Runs inside the approval's
 * transaction; a duplicate number (two approvals at the same instant) is retried on the next number, never reused.
 */
function wf_travel_order_issue(array $actor, array $r, array $payload, string $designation, ?string $signatureId, ?string $customNo = null): array {
    $existing = wf_travel_order_of((int)$r['id']);
    if ($existing && $existing['status'] === 'issued') return $existing;
    if ($existing) og_fail('A Travel Order was already issued and voided for this request. File a new travel request.', 409);
    return wf_group_issue($actor, [$r], (int)$r['id'], $designation, $signatureId, $customNo);   // v4.3.0: one request is a group of one
}
/**
 * v4.3.0 — the Travel Order of a request: the order of its ACTIVE link row (its one valid order), else the most recent order it was
 * linked to (voided), else — for orders without link rows (issued before 055, or by v4.2.0 code after it) — its newest order by request_id.
 */
function wf_travel_order_of(int $requestId): ?array {
    $o = wf_one('SELECT TOP (1) o.* FROM dbo.portal_travel_order_requests l JOIN dbo.portal_travel_orders o ON o.id=l.order_id WHERE l.request_id=? ORDER BY l.active DESC, o.id DESC', [$requestId]);
    if ($o) return $o;
    return wf_one('SELECT TOP (1) * FROM dbo.portal_travel_orders WHERE request_id=? ORDER BY id DESC', [$requestId]);
}

/* ------------------------------------------------------------------------------------------------ v4.1.1: the Office's monthly number MM-NNN */
/** The payload keys of the places that the Travel Order snapshot keeps (the request stays editable; the order never changes). */
const WF_TO_PLACE_KEYS = ['from_region_code', 'from_region_desc', 'from_province_code', 'from_province_desc', 'from_citymun_code', 'from_citymun_desc', 'from_brgy_code', 'from_brgy_desc',
    'to_region_code', 'to_region_desc', 'to_province_code', 'to_province_desc', 'to_citymun_code', 'to_citymun_desc', 'to_brgy_code', 'to_brgy_desc', 'to_abroad', 'to_country', 'to_city', 'place_typed'];
/** The number printed on the Travel Order: month of issue and the count within that month (11-001; from 1000 on simply 4 digits). */
function wf_to_number(int $month, int $seq): string { return sprintf('%02d-%03d', $month, $seq); }
/** The internal key (unique across years; the audit log names it). */
function wf_to_order_key(int $year, int $month, int $seq): string { return sprintf('TO-%d-%02d-%03d', $year, $month, $seq); }
/* v4.9.13: a custom Travel Order number chosen when the Governor approves (printed_no_custom; baked into the signed PDF). */
function wf_to_show_no(array $o, string $fallback): string { $c = trim((string)($o['printed_no_custom'] ?? '')); return $c !== '' ? $c : $fallback; }
/** Validate a typed Travel Order number: letters, numbers, space and - . _ / only, up to 40, starting alphanumeric. '' = the automatic number. */
function wf_to_clean_number(string $v): string {
    $v = trim(preg_replace('/\s+/', ' ', $v) ?? '');
    if ($v === '') return '';
    if (mb_strlen($v) > 40 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._\/-]{0,39}$/', $v))
        og_fail('Use letters, numbers, spaces and - . _ / only (up to 40 characters), starting with a letter or number. Example: 12-001-A.', 422);
    return $v;
}
/**
 * The next numbers for an order issued in $year/$month: the yearly running number (portal_travel_order_seq, internal) and the
 * monthly number (portal_travel_order_month_seq). Both counters are locked and each heals itself from the highest number already
 * issued, so a lagging counter never gives a duplicate. Must run inside wf_tx (the approval's transaction).
 */
function wf_to_allocate(int $year, int $month): array {
    $seq = wf_one('SELECT last_seq FROM dbo.portal_travel_order_seq WITH (UPDLOCK, HOLDLOCK) WHERE order_year=?', [$year]);
    if (!$seq) {
        try { wf_exec('INSERT dbo.portal_travel_order_seq(order_year, last_seq) VALUES (?, 0)', [$year]); } catch (OgError $e) { if (!wf_is_duplicate()) throw $e; }
        $seq = wf_one('SELECT last_seq FROM dbo.portal_travel_order_seq WITH (UPDLOCK, HOLDLOCK) WHERE order_year=?', [$year]) ?? ['last_seq'=>0];
    }
    $ms = wf_one('SELECT last_seq FROM dbo.portal_travel_order_month_seq WITH (UPDLOCK, HOLDLOCK) WHERE order_year=? AND order_month=?', [$year, $month]);
    if (!$ms) {
        try { wf_exec('INSERT dbo.portal_travel_order_month_seq(order_year, order_month, last_seq) VALUES (?, ?, 0)', [$year, $month]); } catch (OgError $e) { if (!wf_is_duplicate()) throw $e; }
        $ms = wf_one('SELECT last_seq FROM dbo.portal_travel_order_month_seq WITH (UPDLOCK, HOLDLOCK) WHERE order_year=? AND order_month=?', [$year, $month]) ?? ['last_seq'=>0];
    }
    $yearMax = (int)(wf_one('SELECT MAX(order_seq) AS m FROM dbo.portal_travel_orders WHERE order_year=?', [$year])['m'] ?? 0);
    $monthMax = (int)(wf_one('SELECT MAX(month_seq) AS m FROM dbo.portal_travel_orders WHERE order_year=? AND order_month=?', [$year, $month])['m'] ?? 0);
    $y = max((int)$seq['last_seq'], $yearMax) + 1; $m = max((int)$ms['last_seq'], $monthMax) + 1;
    wf_exec('UPDATE dbo.portal_travel_order_seq SET last_seq=? WHERE order_year=?', [$y, $year]);
    wf_exec('UPDATE dbo.portal_travel_order_month_seq SET last_seq=? WHERE order_year=? AND order_month=?', [$m, $year, $month]);
    return ['order_seq'=>$y, 'month_seq'=>$m];
}
