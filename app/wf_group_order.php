<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.3.0 — group travel, the Travel Order side (database/055):
 *   - which requests one Travel Order covers (dbo.portal_travel_order_requests: one row per request, is_main = the request whose
 *     purpose the order prints, active = 0 once the order is voided — a request is in at most one valid order);
 *   - finding a request's order through those rows (orders issued before 055, or by v4.2.0 code after it, have no row and are
 *     found by their request_id).
 * The request side (travellers, department, overlaps) is wf_group.php.
 */

/** v4.3.0 needs database/055: refuse with the exact next step instead of a raw SQL error. $recheck: look again (tests). */
function wf_group_ready(bool $recheck = false): void {
    static $ok = false;
    if ($ok && !$recheck) return;
    $ok = false;
    $r = wf_one("SELECT CASE WHEN OBJECT_ID(N'dbo.portal_request_travellers', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.portal_travel_order_requests', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ok");
    if (empty($r['ok'])) og_fail('Group travel needs the v4.3.0 database update. Ask IT to run database/055_pgr_group_travel_dmts.sql on the Tracking System database in SQL Server Management Studio.', 503);
    $ok = true;
}

/** One active link row: this order covers this request ($main: the request whose purpose the order prints). Inside the issuing transaction. */
function wf_order_link(int $orderId, int $requestId, bool $main): void {
    wf_exec('INSERT dbo.portal_travel_order_requests(order_id, request_id, is_main, active) VALUES (?, ?, ?, 1)', [$orderId, $requestId, $main ? 1 : 0]);
}

/**
 * The requests one Travel Order covers, in the order they were linked (main first): [{id, order_id, request_id, is_main, active}].
 * An order with no link row (issued before 055, or by v4.2.0 code after it) gives one row for its own request (no id).
 */
function wf_order_requests(int $orderId, bool $activeOnly = true): array {
    $rows = wf_all('SELECT id, order_id, request_id, is_main, active FROM dbo.portal_travel_order_requests WHERE order_id=? ORDER BY id', [$orderId]);
    if (!$rows) {
        $o = wf_one('SELECT id, request_id, status FROM dbo.portal_travel_orders WHERE id=?', [$orderId]);
        if (!$o) return [];
        $rows = [['order_id'=>(int)$o['id'], 'request_id'=>(int)$o['request_id'], 'is_main'=>1, 'active'=>(string)$o['status'] === 'issued' ? 1 : 0]];
    } else {
        $rows = array_map(fn($r) => ['id'=>(int)$r['id'], 'order_id'=>(int)$r['order_id'], 'request_id'=>(int)$r['request_id'], 'is_main'=>(int)$r['is_main'], 'active'=>(int)$r['active']], $rows);
    }
    return $activeOnly ? array_values(array_filter($rows, fn($r) => $r['active'] === 1)) : $rows;
}

/** Every Travel Order of a request, oldest first: the orders it is linked to, and those issued for it without a link row. */
function wf_orders_of_request(int $requestId): array {
    return wf_all('SELECT o.* FROM dbo.portal_travel_orders o WHERE o.id IN (SELECT l.order_id FROM dbo.portal_travel_order_requests l WHERE l.request_id=?)
        OR (o.request_id=? AND NOT EXISTS (SELECT 1 FROM dbo.portal_travel_order_requests x WHERE x.order_id=o.id)) ORDER BY o.id', [$requestId, $requestId]);
}

/* ------------------------------------------------------------------------------------------------ the trip key (spec D2) */
/**
 * Which requests are the same trip: the dates, then the place — listed places by province and city/municipality (the barangay is
 * not compared), abroad by country and city, typed places (the lists were down) by their text — case and spaces ignored.
 */
function wf_group_key(array $r): string {
    $p = wf_decode((string)$r['payload']);
    $k = substr((string)$r['date_from'], 0, 10).'|'.substr((string)$r['date_to'], 0, 10).'|';
    if (!empty($p['to_abroad'])) return $k.'A|'.wf_dept_key((string)($p['to_country'] ?? '')).'|'.wf_dept_key((string)($p['to_city'] ?? ''));
    if (!empty($p['place_typed']) || trim((string)($p['to_citymun_code'] ?? '')) === '') return $k.'T|'.wf_dept_key((string)($p['travel_to'] ?? ''));
    return $k.'P|'.trim((string)($p['to_province_code'] ?? '')).'|'.trim((string)$p['to_citymun_code']);
}
/** "Nov 12–14 · Tagaytay City, Cavite" — how the Governor's queue names a trip. */
function wf_group_label(array $r): string {
    return wf_short_dates((string)$r['date_from'], (string)$r['date_to']).' · '.trim((string)(wf_decode((string)$r['payload'])['travel_to'] ?? ''));
}

/* ------------------------------------------------------------------------------------------------ issuing an order for one or several requests */
/**
 * The Travel Order of one or several approved requests (inside the approval's transaction). $requests: the locked rows, the main
 * one first (its purpose and title are printed; spec D3). One number from the month's counter, one portal_travel_orders row (its
 * request_id is the main request), one link row per request, and — once committed — the PDF and the email (a mail failure never
 * undoes the approval). A duplicate number (two approvals at the same instant) is retried on the next number, never reused.
 */
function wf_group_issue(array $actor, array $requests, int $mainId, string $designation, ?string $signatureId, ?string $customNo = null): array {
    $main = $requests[0];
    if ((int)$main['id'] !== $mainId) og_fail('Choose the main request from the ticked ones.', 422);
    $custom = $customNo !== null ? wf_to_clean_number((string)$customNo) : '';   // v4.9.13: the number the Governor typed, else ''
    if ($custom !== '') { $dup = wf_one('SELECT TOP (1) order_no FROM dbo.portal_travel_orders WHERE printed_no_custom IS NOT NULL AND UPPER(printed_no_custom)=UPPER(?)', [$custom]); if ($dup) og_fail('Travel Order number "'.$custom.'" is already used by '.$dup['order_no'].'. Choose another.', 409); }
    $payload = wf_decode((string)$main['payload']);
    $today = wf_today(); $year = (int)substr($today, 0, 4); $month = (int)substr($today, 5, 2);   // one date: the number's month and the printed ISSUED date always agree
    $history = array_values(array_filter(wf_history($mainId), fn($a) => (int)$a['revision'] === (int)$main['revision'] && in_array($a['action'], ['submit', 'approve', 'budget', 'approve_together'], true)));
    $travellers = []; $reqs = []; $funds = [];
    foreach ($requests as $r) {
        $p = $r === $main ? $payload : wf_decode((string)$r['payload']);
        foreach (wf_travellers_of($r) as $t) { unset($t['seq'], $t['removed_at']); $travellers[] = $t + ['request'=>wf_ref($r)]; }
        $fund = trim((string)($p['budget']['fund_source'] ?? '')) ?: trim((string)($p['source_of_fund_office_name'] ?? ''));
        $funds[] = $fund;
        $reqs[] = ['id'=>(int)$r['id'], 'ref'=>wf_ref($r), 'office'=>(string)$r['office_ab'], 'filer_id'=>(string)$r['employee_id'], 'filer_name'=>(string)((wf_applicant_parts($p)[1] ?? $p['applicant'] ?? [])['full_name'] ?? ''), 'fund'=>$fund];
    }
    $base = ['request_id'=>$mainId, 'reference'=>wf_ref($main), 'revision'=>(int)$main['revision'], 'applicant'=>wf_applicant_parts($payload)[0],   // v4.14.1
        'date_from'=>substr((string)$main['date_from'], 0, 10), 'date_to'=>substr((string)$main['date_to'], 0, 10),
        'reason_for_travel'=>$payload['reason_for_travel'] ?? '', 'title_activity'=>$payload['title_activity'] ?? '', 'travel_from'=>$payload['travel_from'] ?? '', 'travel_to'=>$payload['travel_to'] ?? '',
        'purpose'=>$payload['purpose'] ?? '', 'source_of_fund'=>$payload['source_of_fund_office_name'] ?? '', 'amount'=>$payload['amount'] ?? '0.00', 'budget'=>$payload['budget'] ?? null, 'head'=>$payload['head'] ?? null,
        'places'=>array_intersect_key($payload, array_flip(WF_TO_PLACE_KEYS)),
        'approved_by'=>['id'=>(string)$actor['id'], 'name'=>(string)$actor['full_name'], 'designation'=>$designation], 'approved_at'=>gmdate('Y-m-d H:i:s').' UTC', 'issued_on'=>$today,
        'steps'=>array_map(fn($a) => ['action'=>$a['action'], 'by'=>$a['actor_name'], 'designation'=>$a['designation'], 'at'=>substr((string)$a['created_at'], 0, 19)], $history),
        // v4.3.0: everyone the order covers (spec §5)
        'travellers'=>$travellers, 'requests'=>$reqs, 'main'=>wf_ref($main)];
    if (count($requests) > 1) $base['fund_text'] = count(array_unique($funds)) === 1 && $funds[0] !== '' ? $funds[0] : 'the respective funds of the offices concerned';   // spec D3
    $state = $signatureId !== null ? 'image' : 'unsigned';
    for ($try = 0; $try < 4; $try++) {
        $n = wf_to_allocate($year, $month);
        $printed = wf_to_number($month, $n['month_seq']); $no = wf_to_order_key($year, $month, $n['month_seq']);
        $json = wf_json($base + ['printed_no'=>$printed, 'printed_no_custom'=>$custom]); $sha = hash('sha256', $json);
        try {
            wf_exec('INSERT dbo.portal_travel_orders(request_id, order_year, order_seq, order_no, snapshot, snapshot_sha256, approved_by, approved_by_name, approved_designation, signature_id, signature_state, order_month, month_seq, printed_no, printed_no_custom) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$mainId, $year, $n['order_seq'], $no, $json, $sha, (string)$actor['id'], mb_substr((string)$actor['full_name'], 0, 310), mb_substr($designation, 0, 200), $signatureId, $state, $month, $n['month_seq'], $printed, $custom === '' ? null : $custom]);
        } catch (OgError $e) { if (!wf_is_duplicate() || $try === 3) throw $e; continue; }
        $row = wf_one('SELECT * FROM dbo.portal_travel_orders WHERE order_no=?', [$no]) ?? og_fail('The Travel Order could not be loaded.', 503);
        $oid = (int)$row['id'];
        foreach ($requests as $r) wf_order_link($oid, (int)$r['id'], (int)$r['id'] === $mainId);   // a request already in a valid order fails here (UX_portal_to_requests_active): the whole approval is undone
        wf_audit((string)$actor['id'], 'travel_order', $no, 'issue', null, ['request_id'=>$mainId, 'requests'=>array_column($reqs, 'id'), 'travellers'=>count($travellers), 'printed_no'=>$printed, 'sha256'=>$sha, 'signature'=>$state]);
        wf_after_commit(function () use ($actor, $oid) { $GLOBALS['wf_to_delivery'] = wf_to_deliver($actor, $oid); });   // once committed: the PDF and the email
        return $row;
    }
    og_fail('The Travel Order number could not be reserved. Try again.', 409);
}

/* ------------------------------------------------------------------------------------------------ approve together (the Governor step; spec §4) */
/**
 * POST decide_together {ids, versions:{id:version}, main, remarks, use_esig}: the Governor step approves several requests for the same
 * trip into ONE Travel Order — in one transaction, all or nothing. Each request is checked exactly like a single approval.
 */
function wf_decide_together(array $actor, array $d): array {
    $raw = $d['ids'] ?? null;
    if (!is_array($raw)) og_fail('Choose at least two requests to approve together.', 422);
    $ids = array_values(array_unique(array_filter(array_map(fn($v) => is_numeric($v) ? (int)$v : 0, $raw), fn($v) => $v > 0)));
    if (count($ids) < 2) og_fail('Choose at least two requests to approve together.', 422);
    if (count($ids) > 50) og_fail('Approve at most 50 requests together.', 422);
    $main = is_numeric($d['main'] ?? null) ? (int)$d['main'] : 0;
    if (!in_array($main, $ids, true)) og_fail('Choose the main request from the ticked ones.', 422);
    $versions = is_array($d['versions'] ?? null) ? $d['versions'] : [];
    $remarks = wf_text($d, 'remarks', 1500, false, 'your remarks');
    $sig = wf_signature_for($actor, $d);
    $customNo = is_string($d['order_no'] ?? null) ? $d['order_no'] : null;   // v4.9.13
    return wf_tx(function () use ($actor, $ids, $main, $versions, $remarks, $sig, $customNo) {
        $sorted = $ids; sort($sorted);   // one locking order for everyone: two Governor-step users never wait on each other in a circle
        $rows = [];
        foreach ($sorted as $id) {
            $r = wf_request($id, true);
            if ((string)$r['kind'] !== 'travel' || !wf_can_view($actor, $r)) og_fail('Request not found.', 404);
            wf_check_version($r, ['version'=>$versions[(string)$id] ?? $versions[$id] ?? null]);
            if ((string)$r['status'] !== 'pending_approval' || wf_stage_of($r) !== 'governor') og_fail(wf_ref($r).' is not waiting for the Governor’s approval.', 409);
            wf_decision_gate($actor, $r, 'approve');   // the reason a single approval would give: own request, a traveller (D6), not a Governor-step approver
            $rows[$id] = $r;
        }
        $key = wf_group_key($rows[$main]);
        foreach ($rows as $r) if (wf_group_key($r) !== $key) og_fail('These requests are not for the same dates and place.', 422);
        $seen = [];
        foreach ($sorted as $id) foreach (wf_travellers_of($rows[$id]) as $t) {
            $e = (string)$t['employee_id'];
            if (isset($seen[$e]) && $seen[$e] !== $id) og_fail($t['full_name'].' is in two of these requests: '.wf_ref($rows[$seen[$e]]).', '.wf_ref($rows[$id]), 409);
            $seen[$e] = $id;
        }
        $ordered = [$rows[$main]]; foreach ($ids as $id) if ($id !== $main) $ordered[] = $rows[$id];   // the main request first, then as ticked
        $des = wf_actor_designation($actor, 'governor', $rows[$main]);
        $order = wf_group_issue($actor, $ordered, $main, $des, $sig, $customNo);
        $note = 'Travel Order '.$order['printed_no'].($remarks !== '' ? ' · '.$remarks : '');
        foreach ($ordered as $r) {
            $r2 = wf_apply($actor, $r, ['status'=>'approved', 'stage'=>null, 'action'=>'approve_together', 'head_id'=>null], $note, $sig, $des);
            wf_notify_owner($actor, $r2);
        }
        return ['order'=>$order, 'ids'=>array_map(fn($r) => (int)$r['id'], $ordered)];
    });
}

/* ------------------------------------------------------------------------------------------------ who gets the order by email (spec §6) */
/**
 * Everyone an order is emailed to: its travellers and the filer of each of its requests, each person once, each address once (letter
 * case ignored). ['people'=>[{employee_id, name, email}], 'missing'=>[names without an HRMIS email], 'count'=>distinct people].
 */
/** Everyone an order is for, from its snapshot only: [employee id => name] — the travellers, then each request's filer, each once. */
function wf_to_people(array $s): array {
    $who = [];
    foreach ((array)($s['travellers'] ?? []) as $t) { $e = (string)($t['employee_id'] ?? ''); if ($e !== '' && !isset($who[$e])) $who[$e] = (string)($t['full_name'] ?? ''); }
    if (!$who) { $a = (array)($s['applicant'] ?? []); $e = (string)($a['id'] ?? ''); if ($e !== '') $who[$e] = (string)($a['full_name'] ?? ''); }
    foreach ((array)($s['requests'] ?? []) as $q) { $e = (string)($q['filer_id'] ?? ''); if ($e !== '' && !isset($who[$e])) $who[$e] = (string)($q['filer_name'] ?? ''); }
    return $who;
}
/** The travellers an order lists, from its snapshot: [employee id => name] (orders made before v4.3.0: the applicant). */
function wf_to_order_travellers(array $s): array {
    $who = [];
    foreach ((array)($s['travellers'] ?? []) as $t) { $e = (string)($t['employee_id'] ?? ''); if ($e !== '' && !isset($who[$e])) $who[$e] = (string)($t['full_name'] ?? ''); }
    if (!$who) { $a = (array)($s['applicant'] ?? []); $e = (string)($a['id'] ?? ''); if ($e !== '') $who[$e] = (string)($a['full_name'] ?? ''); }
    return $who;
}
/**
 * Who gets the order: the travellers first, then the filers who do not travel; each address once. 'count' and 'missing' are about the
 * TRAVELLERS (final review I3: "for 47 employees" and "sent to 45 of 47" count the people on the order, not the filers).
 */
function wf_to_recipients(array $order): array {
    $s = wf_decode((string)$order['snapshot']); $tv = wf_to_order_travellers($s);
    $people = []; $missing = []; $seen = [];
    foreach (wf_to_people($s) as $e => $name) {
        $m = wf_hrmis_email($e);
        if ($m['email'] === '') { if (isset($tv[$e])) $missing[] = $name; continue; }
        $k = strtolower($m['email']); if (isset($seen[$k])) continue; $seen[$k] = true;
        $people[] = ['employee_id'=>$e, 'name'=>$name, 'email'=>$m['email'], 'traveller'=>isset($tv[$e])];
    }
    return ['people'=>$people, 'missing'=>$missing, 'count'=>count($tv)];
}
/** The mail log's line for an order of several people: "sent to 45 of 47 (2 without an HRMIS email: …)". */
function wf_to_reach_line(int $count, array $missing): string {
    return 'sent to '.($count - count($missing)).' of '.$count.($missing ? ' ('.count($missing).' without an HRMIS email: '.implode(', ', $missing).')' : '');
}

/* ------------------------------------------------------------------------------------------------ changes after issue (spec §7, G6, D4) */
/**
 * Final review I5: a decision on a travel cancellation or removal voids an order that may cover other requests, then locks those.
 * Every such decision therefore locks the request's valid Travel Order FIRST, then the request: two approvals on requests of the
 * same order take turns instead of deadlocking (R1 → order → R2 against R2 → order). Inside the decision's transaction.
 */
function wf_lock_order_first(int $requestId): void {
    $s = wf_one('SELECT status FROM dbo.portal_requests WHERE id=?', [$requestId]);
    if (!$s || (string)$s['status'] !== 'cancel_pending') return;
    $l = wf_one('SELECT TOP (1) order_id FROM dbo.portal_travel_order_requests WHERE request_id=? AND active=1', [$requestId]);
    if ($l) wf_one("SELECT id FROM dbo.portal_travel_orders WITH (UPDLOCK, HOLDLOCK) WHERE id=? AND status='issued'", [(int)$l['order_id']]);
}
/**
 * Inside the decision's transaction: voids an issued order (kept, marked VOID; its links switched off) and, for the requests it covered
 * that still have travellers (minus $dropRequestId), issues a NEW order with a new number at once — the main request stays main when it
 * remains, otherwise the first remaining one is. Returns the new order (emailed once committed), or null when nobody is left.
 */
function wf_order_void_reissue(array $actor, array $order, string $reason, ?int $dropRequestId, ?string $signatureId): ?array {
    $o = wf_one('SELECT * FROM dbo.portal_travel_orders WITH (UPDLOCK, HOLDLOCK) WHERE id=?', [(int)$order['id']]);
    if (!$o || (string)$o['status'] !== 'issued') return null;
    $links = wf_order_requests((int)$o['id']);   // active, in link order (main first)
    wf_exec("UPDATE dbo.portal_travel_orders SET status='voided', version=version+1, voided_at=SYSUTCDATETIME(), void_reason=? WHERE id=?", [wf_clip($reason, 500), (int)$o['id']]);
    wf_exec('UPDATE dbo.portal_travel_order_requests SET active=0 WHERE order_id=?', [(int)$o['id']]);
    wf_audit((string)$actor['id'], 'travel_order', (string)$o['order_no'], 'void', ['status'=>'issued'], ['status'=>'voided', 'reason'=>$reason]);
    $main = null; $rest = [];
    foreach ($links as $l) {
        $rid = (int)$l['request_id'];
        if ($dropRequestId !== null && $rid === $dropRequestId) continue;
        $r = wf_request($rid, true);
        if (!in_array((string)$r['status'], ['approved', 'cancel_pending'], true) || !wf_travellers_of($r)) continue;
        if ((int)$l['is_main'] === 1 && $main === null) $main = $r; else $rest[] = $r;
    }
    if ($main === null && $rest) $main = array_shift($rest);
    if ($main === null) return null;
    $new = wf_group_issue($actor, array_merge([$main], $rest), (int)$main['id'], wf_actor_designation($actor, 'governor', $main), $signatureId);
    wf_audit((string)$actor['id'], 'travel_order', (string)$new['order_no'], 'reissue', ['replaces'=>(string)(($o['printed_no'] ?? '') ?: $o['order_no'])], ['printed_no'=>(string)$new['printed_no']]);
    return $new;
}

/**
 * POST remove_traveller {id, version, employee_id, remarks}: the filer asks the Governor step to take one traveller off an approved
 * request for several employees (the request waits as cancel_pending with payload.removal). Before approval the filer withdraws and edits instead.
 */
function wf_remove_traveller(array $actor, array $d): array {
    return wf_tx(function () use ($actor, $d) {
        $r = wf_own_request($actor, 'travel', (int)($d['id'] ?? 0)); wf_check_version($r, $d);
        if ((string)$r['status'] !== 'approved') og_fail('Only an approved request can have a traveller removed. Withdraw it to edit the list.', 409);
        $p = wf_decode((string)$r['payload']);
        if (($p['travel_mode'] ?? 'self') !== 'group') og_fail('Only a request for several employees has travellers to remove.', 409);
        $eid = trim((string)($d['employee_id'] ?? ''));
        if ($eid === '' || !in_array($eid, array_column(wf_travellers_of($r), 'employee_id'), true)) og_fail('Choose the traveller to remove.', 422);
        $remarks = wf_text($d, 'remarks', 1500, true, 'the reason for removing the traveller');
        if (wf_one('SELECT TOP (1) request_id FROM dbo.portal_dmts_links WHERE request_id=?', [(int)$r['id']])) og_fail('This trip has a reimbursement filed in the Tracking System. Resolve the claim first, then ask for the cancellation.', 409);
        if (!wf_role_holders('governor', wf_request_people($r))) og_fail('No Governor other than you is assigned to decide this cancellation. Ask an administrator to assign one.', 409);
        $r2 = wf_apply($actor, $r, ['status'=>'cancel_pending', 'stage'=>'governor', 'action'=>'request_removal', 'certification'=>false, 'payload'=>$p + ['removal'=>[$eid]], 'head_id'=>null], $remarks);
        wf_notify_stage($actor, $r2, 'governor');
        return $r2;
    });
}
