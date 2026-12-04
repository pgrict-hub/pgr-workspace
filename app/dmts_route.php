<?php
declare(strict_types=1);
/*
 * DMTS document routing for the OG phone app — the same queues and the same receive / send / remark / complete
 * steps as DMTS itself (batch_receive.php, batch_transmit.php, add_remark.php, compat/batch_completion.php,
 * combined_documents_repository.php), written into the same DMTS tables with the same history rows.
 *
 * Who may use it: a signed-in OG user whose DMTS account (same HRMIS username) is active — the same rule as signing
 * in to DMTS. The office is the one DMTS routes from for that account (its sub-office when one is selected).
 * DMTS's own history (ticket_history / office_documents_history) records who did what, exactly as when DMTS is used.
 * Nothing new is created in the DMTS database.
 */
require_once __DIR__.'/dmts.php';
require_once __DIR__.'/people_dir.php';   // v4.5.0: the office lists (dmr_main_offices, dmr_offices) and the "New message" people (dmd_people)

const DMR_QUEUES = ['incoming'=>'Incoming', 'received'=>'In my office', 'outgoing'=>'Outgoing', 'floating'=>'Floating', 'my'=>'My documents'];
const DMR_TERMINAL = ['CANCELLED', 'CANCELED', 'DELETED', 'COMPLETE', 'COMPLETED'];

/** The person's DMTS account and office, with every name DMTS may have stored for that office. */
function dmr_context(array $user, ?array $dmtsRow = null): array {
    // v4.0: the pinned account or the one account with the same HRMIS username; monitoring passes the DMTS row itself
    $a = $dmtsRow !== null ? dmts_account_row($dmtsRow) : dmts_account_for($user);
    $isSub = str_ends_with($a['display'], ' (Sub Office)');
    $aliases = [$a['display']];
    $names = [$a['display']];
    $main = dmts_one('SELECT office_ab FROM users WHERE id=?', [$a['id']]);
    $mainAb = strtoupper(trim((string)($main['office_ab'] ?? $a['office'])));
    if ($isSub) {
        $sub = dmts_one('SELECT office_name FROM sub_offices WHERE office_ab=? AND is_active=1', [$a['office']]);
        $name = trim((string)preg_replace('/\s*\((?:SUB|Sub Office)\)\s*$/i', '', (string)($sub['office_name'] ?? '')));
        $aliases[] = $a['office'].' (SUB)';
        if ($name !== '') { $aliases[] = $name.' (SUB)'; $aliases[] = $name.' (Sub Office)'; $names[] = (string)$sub['office_name']; }
        $officeName = $name !== '' ? $name : $a['office'];
    } else {
        // DMTS writes a main office as its full name when sending to it (offices.OfficeName, else the HRMIS Office table).
        $officeName = dmr_main_office_name($a['office']) ?? $a['office'];
        $names[] = $officeName;
    }
    $names[] = $a['office'];
    $admin = 0;
    try { $admin = (int)(dmts_one('SELECT is_admin FROM users WHERE id=?', [$a['id']])['is_admin'] ?? 0); } catch (DmtsError) { $admin = 0; }
    // v4.0 phase 2: delegated Super User document rights (app/docrights.php) — only for the signed-in person's own context,
    // never for a context built for monitoring or for another account.
    $su = ['rights'=>[], 'offices'=>null];
    $uid = (int)($user['id'] ?? 0);
    if ($dmtsRow === null && $uid > 0 && $uid === (int)($GLOBALS['og_current_user_id'] ?? 0)) {
        try { $su = pgr_doc_rights($user); } catch (Throwable $e) { error_log('PGR doc rights: '.$e->getMessage()); }
    }
    return $a + ['ogUserId'=>$uid, 'ogName'=>(string)($user['full_name'] ?? ''), 'isSub'=>$isSub, 'mainAb'=>$mainAb, 'officeName'=>$officeName, 'admin'=>$admin === 1,
        'aliases'=>array_values(array_unique(array_filter($aliases))), 'names'=>array_values(array_unique(array_filter(array_merge($aliases, $names)))),
        'su'=>$su['rights'], 'suOffices'=>$su['offices']];
}
/** v4.4.0: the office's name on its documents list ("OPAD" → "OPAD Documents"; a sub-office: "PTO Sub Office Documents"), as dmts2 names it. */
function dmr_office_label(array $ctx): string {
    $ab = strtoupper(trim((string)($ctx['isSub'] ? ($ctx['office'] ?? '') : (($ctx['mainAb'] ?? '') !== '' ? $ctx['mainAb'] : ($ctx['office'] ?? '')))));
    return $ctx['isSub'] ? $ab.' Sub Office' : $ab;
}
/**
 * The name of a main office. Some DMTS installations have no `offices` table (the office list lives in MasterList or
 * HRMIS), so each source is tried in turn and a missing one is skipped (v3.26.3).
 */
function dmr_main_office_name(string $ab): ?string {
    try { $row = dmts_one('SELECT TOP (1) OfficeName FROM offices WHERE OfficeAb=? AND is_active=1', [$ab]); } catch (DmtsError) { $row = null; }
    if ($row && trim((string)$row['OfficeName']) !== '') return (string)$row['OfficeName'];
    $ml = (string)(og_config()['masterlist_database'] ?? 'MasterList');
    if (preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $ml)) {
        try { $m = dmts_one("SELECT TOP (1) OfficeName FROM [$ml].dbo.OfficeMainCat WHERE OfficeAb=?", [$ab]); } catch (DmtsError) { $m = null; }
        if ($m && trim((string)$m['OfficeName']) !== '') return (string)$m['OfficeName'];
    }
    try { $h = og_one('SELECT TOP (1) OfficeName FROM dbo.Office WHERE OfficeAb=?', [$ab], 'hrmis'); } catch (Throwable) { $h = null; }
    return $h && trim((string)$h['OfficeName']) !== '' ? (string)$h['OfficeName'] : null;
}
function dmr_matches(?string $stored, array $ctx): bool {
    foreach ($ctx['aliases'] as $alias) if (strcasecmp(trim((string)$stored), $alias) === 0) return true;
    return false;
}
function dmr_in(string $expr, array $values): array {
    $values = array_values(array_filter($values, fn($v) => $v !== ''));
    return $values ? [$expr.' IN ('.implode(',', array_fill(0, count($values), '?')).')', $values] : ['1=0', []];
}
/** The office a history row was written for (DMTS's own recovery from "Sent from X to Y" / "Received at X (…)"). */
function dmr_hist_office(string $h, string $resolveKind = ''): string {
    $next = '';
    if ($resolveKind !== '') {
        // A first IN with no remarks is identified by the OUT that follows it (DMTS's floating list does the same).
        [$table, $fk] = $resolveKind === 'ticket' ? ['ticket_history', 'ticket_id'] : ['office_documents_history', 'doc_id'];
        $nr = dmr_recorded_office('scope_next');
        $next = "CASE WHEN $h.action IN ('CREATE','CREATED','IN','RECEIVE') THEN
            (SELECT TOP 1 CASE WHEN scope_next.action IN ('OUT','OUTGOING') THEN $nr ELSE NULL END FROM $table scope_next WHERE scope_next.$fk=$h.$fk
               AND (scope_next.entered_at>$h.entered_at OR (scope_next.entered_at=$h.entered_at AND scope_next.id>$h.id))
               AND scope_next.action IN ('IN','RECEIVE','OUT','OUTGOING') ORDER BY scope_next.entered_at, scope_next.id) ELSE NULL END,";
    }
    return "COALESCE((".dmr_recorded_office($h)."), $next LTRIM(RTRIM($h.office_ab)))";
}
function dmr_recorded_office(string $h): string {
    $remarks = "CAST($h.remarks AS nvarchar(max))";
    $sentLength = "CASE WHEN CHARINDEX(' to ', $remarks, 11)>11 THEN CHARINDEX(' to ', $remarks, 11)-11 ELSE 0 END";
    $receivedLength = "CASE
        WHEN CHARINDEX(' (Sub Office)', $remarks, 13)>0 THEN CHARINDEX(' (Sub Office)', $remarks, 13)
        WHEN CHARINDEX(' (SUB)', $remarks, 13)>0 THEN CHARINDEX(' (SUB)', $remarks, 13)-7
        WHEN CHARINDEX(' (', $remarks, 13)>12 THEN CHARINDEX(' (', $remarks, 13)-13
        ELSE LEN($remarks)-12 END";
    return "CASE
        WHEN $h.office_ab LIKE '%(Sub Office)' OR $h.office_ab LIKE '%(SUB)' THEN LTRIM(RTRIM($h.office_ab))
        WHEN $h.action IN ('OUT','OUTGOING') AND $remarks LIKE 'Sent from % to %' THEN NULLIF(SUBSTRING($remarks,11,$sentLength),'')
        WHEN $h.action IN ('IN','RECEIVE') AND $remarks LIKE 'Received at %' AND $remarks NOT LIKE 'Received at Branch:%' THEN NULLIF(SUBSTRING($remarks,13,$receivedLength),'')
        ELSE NULL END";   // v4.6.3: Ship Document's arrival line ("Received at Branch: …", here and in dmts1) names no office: office_ab is used
}

/* ======================================================================= queues */

function dmr_cols_ticket(string $at, string $from, string $dest): string {
    return "CAST('ticket' AS nvarchar(20)) AS kind, t.id AS id, t.tracking_number AS code, CAST(t.transaction_type AS nvarchar(200)) AS type,
        CAST(t.payee AS nvarchar(300)) AS payee, LEFT(CAST(t.purpose AS nvarchar(max)),300) AS purpose, t.amount AS amount,
        t.current_office AS office, t.current_status AS status, CAST($dest AS nvarchar(400)) AS dest, CAST($from AS nvarchar(400)) AS from_office,
        t.created_at AS created_at, $at AS act_at, CAST(ISNULL(t.completed,0) AS int) AS completed";
}
function dmr_cols_other(string $at, string $from, string $dest): string {
    return "CAST('office_document' AS nvarchar(20)) AS kind, od.id AS id, od.tracking_number AS code, CAST(COALESCE(NULLIF(od.document_type,''),'Other Document') AS nvarchar(200)) AS type,
        CAST(COALESCE(NULLIF(od.contact_person,''), od.created_by_name) AS nvarchar(300)) AS payee,
        LEFT(COALESCE(NULLIF(CAST(od.document_title AS nvarchar(max)),''), NULLIF(CAST(od.description AS nvarchar(max)),''), 'Other Document'),300) AS purpose,
        CAST(NULL AS decimal(18,2)) AS amount, od.current_office AS office, od.status AS status, CAST($dest AS nvarchar(400)) AS dest, CAST($from AS nvarchar(400)) AS from_office,
        od.created_at AS created_at, $at AS act_at, CAST(CASE WHEN od.status IN ('COMPLETE','COMPLETED') THEN 1 ELSE 0 END AS int) AS completed";
}

/** [sql, params] of one queue — the same rows DMTS shows in that list (incoming: sent to this office, not yet received). */
function dmr_queue_sql(string $queue, array $ctx): array {
    [$tAt, $tAtP] = dmr_in('t.current_office', $ctx['aliases']);
    [$oAt, $oAtP] = dmr_in('od.current_office', $ctx['aliases']);
    $th = dmr_hist_office('th'); $oh = dmr_hist_office('oh');
    $currentIn = "OUTER APPLY (SELECT TOP 1 th.entered_at FROM ticket_history th WHERE th.ticket_id=t.id AND th.action='IN' AND th.out_time IS NULL ORDER BY th.entered_at DESC) current_in";
    $received = "OUTER APPLY (SELECT TOP 1 oh.entered_at FROM office_documents_history oh WHERE oh.doc_id=od.id AND oh.action IN ('RECEIVE','IN') ORDER BY oh.entered_at DESC) received_event";
    switch ($queue) {
        case 'incoming':
            [$tTo, $tToP] = dmr_in('t.destination_office', $ctx['names']);
            [$oTo, $oToP] = dmr_in('last_out.destination_office', $ctx['names']);
            return ["SELECT ".dmr_cols_ticket('ISNULL(last_out.entered_at, t.updated_at)', 'last_out.office', 't.destination_office')." FROM tickets t
                OUTER APPLY (SELECT TOP 1 th.entered_at, $th AS office FROM ticket_history th WHERE th.ticket_id=t.id AND th.action IN ('OUT','OUTGOING') ORDER BY th.entered_at DESC, th.id DESC) last_out
                WHERE t.is_active=1 AND t.current_status='IN_TRANSIT' AND $tTo
                UNION ALL
                SELECT ".dmr_cols_other('last_out.entered_at', 'last_out.office', 'last_out.destination_office')." FROM office_documents od
                CROSS APPLY (SELECT TOP 1 oh.entered_at, oh.destination_office, $oh AS office FROM office_documents_history oh WHERE oh.doc_id=od.id AND oh.action IN ('OUT','OUTGOING') ORDER BY oh.entered_at DESC, oh.id DESC) last_out
                WHERE od.status='IN_TRANSIT' AND $oTo", array_merge($tToP, $oToP)];
        case 'received':
            return ["SELECT ".dmr_cols_ticket('COALESCE(current_in.entered_at, t.created_at)', 'NULL', 'NULL')." FROM tickets t $currentIn
                WHERE $tAt AND t.is_active=1 AND t.current_status='IN_OFFICE' AND (t.completed IS NULL OR t.completed<>1)
                  AND COALESCE((SELECT TOP 1 r.action FROM ticket_history r WHERE r.ticket_id=t.id AND r.action IN ('IN','RECEIVE','OUT','OUTGOING','COMPLETE','COMPLETED') ORDER BY r.entered_at DESC, r.id DESC), 'IN') IN ('IN','RECEIVE')
                UNION ALL
                SELECT ".dmr_cols_other('COALESCE(received_event.entered_at, od.created_at)', 'NULL', 'NULL')." FROM office_documents od $received
                WHERE $oAt AND od.status IN ('RECEIVED','IN_OFFICE','CREATED') AND od.status<>'DELETED'
                  AND NOT EXISTS (SELECT 1 FROM office_documents_history done WHERE done.doc_id=od.id AND done.action IN ('COMPLETE','COMPLETED'))
                  AND COALESCE((SELECT TOP 1 r.action FROM office_documents_history r WHERE r.doc_id=od.id AND r.action IN ('IN','RECEIVE','OUT','OUTGOING','COMPLETE','COMPLETED') ORDER BY r.entered_at DESC, r.id DESC), 'RECEIVE') IN ('IN','RECEIVE')",
                array_merge($tAtP, $oAtP)];
        case 'outgoing':
            [$tFrom, $tFromP] = dmr_in($th, $ctx['aliases']);
            [$oFrom, $oFromP] = dmr_in($oh, $ctx['aliases']);
            return ["SELECT ".dmr_cols_ticket('out_event.entered_at', 'out_event.office', 'out_event.destination_office')." FROM tickets t
                CROSS APPLY (SELECT TOP 1 th.entered_at, th.destination_office, $th AS office FROM ticket_history th WHERE th.ticket_id=t.id AND th.action='OUTGOING' AND $tFrom ORDER BY th.entered_at DESC) out_event
                WHERE t.is_active=1 AND t.current_status NOT IN ('COMPLETED','CANCELLED','CANCELED','DELETED') AND (t.completed IS NULL OR t.completed<>1)
                  AND NOT EXISTS (SELECT 1 FROM ticket_history done WHERE done.ticket_id=t.id AND done.action='COMPLETE')
                UNION ALL
                SELECT ".dmr_cols_other('office_out.entered_at', 'office_out.office', 'office_out.destination_office')." FROM office_documents od
                CROSS APPLY (SELECT TOP 1 oh.entered_at, oh.destination_office, $oh AS office FROM office_documents_history oh WHERE oh.doc_id=od.id AND oh.action IN ('OUTGOING','OUT') AND $oFrom ORDER BY oh.entered_at DESC) office_out
                WHERE od.status NOT IN ('DELETED','COMPLETE','COMPLETED','CANCELLED','CANCELED')
                  AND NOT EXISTS (SELECT 1 FROM office_documents_history done WHERE done.doc_id=od.id AND done.action IN ('COMPLETE','COMPLETED'))",
                array_merge($tFromP, $oFromP)];
        case 'floating':
            [$tSeen, $tSeenP] = dmr_in(dmr_hist_office('scope_h', 'ticket'), $ctx['aliases']);
            [$oSeen, $oSeenP] = dmr_in(dmr_hist_office('scope_h', 'office_document'), $ctx['aliases']);
            return ["SELECT ".dmr_cols_ticket('ISNULL(last_out.entered_at, t.created_at)', 'last_out.office_ab', 'NULL')." FROM tickets t
                OUTER APPLY (SELECT TOP 1 out_h.entered_at, out_h.office_ab FROM ticket_history out_h WHERE out_h.ticket_id=t.id AND out_h.action IN ('OUT','OUTGOING') ORDER BY out_h.entered_at DESC, out_h.id DESC) last_out
                WHERE t.current_office IS NULL AND t.current_status='FLOATING' AND t.is_active=1 AND ISNULL(t.completed,0)=0
                  AND NOT EXISTS (SELECT 1 FROM ticket_history done WHERE done.ticket_id=t.id AND done.action IN ('COMPLETE','COMPLETED','CANCEL','DELETE'))
                  AND EXISTS (SELECT 1 FROM ticket_history scope_h WHERE scope_h.ticket_id=t.id AND scope_h.action IN ('CREATE','CREATED','IN','RECEIVE','OUT','OUTGOING') AND $tSeen)
                UNION ALL
                SELECT ".dmr_cols_other('ISNULL(last_out.entered_at, od.created_at)', 'last_out.office_ab', 'NULL')." FROM office_documents od
                OUTER APPLY (SELECT TOP 1 out_h.entered_at, out_h.office_ab FROM office_documents_history out_h WHERE out_h.doc_id=od.id AND out_h.action IN ('OUT','OUTGOING') ORDER BY out_h.entered_at DESC, out_h.id DESC) last_out
                WHERE od.current_office IS NULL AND od.status='FLOATING'
                  AND NOT EXISTS (SELECT 1 FROM office_documents_history done WHERE done.doc_id=od.id AND done.action IN ('COMPLETE','COMPLETED','CANCEL','DELETE'))
                  AND EXISTS (SELECT 1 FROM office_documents_history scope_h WHERE scope_h.doc_id=od.id AND scope_h.action IN ('CREATE','CREATED','IN','RECEIVE','OUT','OUTGOING') AND $oSeen)",
                array_merge($tSeenP, $oSeenP)];
        case 'my':
            return ["SELECT ".dmr_cols_ticket('t.created_at', 'NULL', 't.destination_office')." FROM tickets t WHERE t.is_active=1 AND t.created_by=?
                UNION ALL
                SELECT ".dmr_cols_other('od.created_at', 'NULL', 'NULL')." FROM office_documents od WHERE od.created_by=? AND od.status<>'DELETED'",
                [$ctx['id'], $ctx['id']]];
    }
    og_fail('Unknown list.', 400);
}
function dmr_row(array $r): array {
    return ['kind'=>(string)$r['kind'], 'id'=>(int)$r['id'], 'code'=>(string)$r['code'], 'type'=>(string)($r['type'] ?? ''), 'payee'=>(string)($r['payee'] ?? ''),
        'purpose'=>trim(preg_replace('/\s+/u', ' ', (string)($r['purpose'] ?? '')) ?? ''), 'amount'=>$r['amount'] === null ? null : (float)$r['amount'],
        'office'=>(string)($r['office'] ?? ''), 'status'=>(string)($r['status'] ?? ''), 'dest'=>(string)($r['dest'] ?? ''), 'from'=>(string)($r['from_office'] ?? ''),
        'createdAt'=>$r['created_at'] ? substr((string)$r['created_at'], 0, 19) : null, 'at'=>$r['act_at'] ? substr((string)$r['act_at'], 0, 19) : null, 'completed'=>(int)$r['completed'] === 1];
}
function dmr_list(array $ctx, string $queue, string $q, int $page, int $size = 25): array {
    if (!isset(DMR_QUEUES[$queue])) og_fail('Unknown list.', 400);
    [$sql, $p] = dmr_queue_sql($queue, $ctx);
    $where = ''; $fp = [];
    $q = mb_substr(trim($q), 0, 100);
    if ($q !== '') { $where = ' WHERE (m.code LIKE ? OR m.type LIKE ? OR m.payee LIKE ? OR m.purpose LIKE ?)'; $fp = array_fill(0, 4, og_like($q)); }
    $total = (int)(dmts_one("WITH merged AS ($sql) SELECT COUNT(*) AS n FROM merged m$where", array_merge($p, $fp))['n'] ?? 0);
    $rows = dmts_all("WITH merged AS ($sql) SELECT m.* FROM merged m$where ORDER BY m.act_at DESC, m.code DESC, m.kind, m.id DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY",
        array_merge($p, $fp, [($page - 1) * $size, $size]));
    return ['label'=>DMR_QUEUES[$queue], 'rows'=>array_map('dmr_row', $rows), 'total'=>$total, 'page'=>$page, 'more'=>$page * $size < $total];
}
function dmr_counts(array $ctx): array {
    $out = [];
    foreach (array_keys(DMR_QUEUES) as $queue) {
        [$sql, $p] = dmr_queue_sql($queue, $ctx);
        $out[$queue] = (int)(dmts_one("WITH merged AS ($sql) SELECT COUNT(*) AS n FROM merged", $p)['n'] ?? 0);
    }
    return $out;
}
/** Is this document in one of the person's lists (DMTS only lets a list's own documents be completed)? */
function dmr_in_queue(array $ctx, string $kind, int $id, array $queues): bool {
    foreach ($queues as $queue) {
        [$sql, $p] = dmr_queue_sql($queue, $ctx);
        if (dmts_one("WITH merged AS ($sql) SELECT TOP (1) 1 AS ok FROM merged m WHERE m.kind=? AND m.id=?", array_merge($p, [$kind, $id]))) return true;
    }
    return false;
}

/* ======================================================================= one document */

function dmr_find(string $code, bool $withRemoved = false): ?array {
    $code = trim($code);
    if ($code === '' || mb_strlen($code) > 100) return null;
    $o = dmts_one("SELECT TOP (1) id FROM office_documents WHERE tracking_number=? AND status<>'DELETED' ORDER BY id", [$code]);
    if ($o) return ['kind'=>'office_document', 'id'=>(int)$o['id']];
    $t = dmts_one('SELECT TOP (1) id FROM tickets WHERE tracking_number=? AND is_active=1 ORDER BY id', [$code]);
    if ($t || !$withRemoved) return $t ? ['kind'=>'ticket', 'id'=>(int)$t['id']] : null;
    // v4.0 phase 2: a deleted record, for Super Users who may view across all offices (read-only, for audit)
    $o = dmts_one('SELECT TOP (1) id FROM office_documents WHERE tracking_number=? ORDER BY id DESC', [$code]);
    if ($o) return ['kind'=>'office_document', 'id'=>(int)$o['id'], 'removed'=>true];
    $t = dmts_one('SELECT TOP (1) id FROM tickets WHERE tracking_number=? ORDER BY id DESC', [$code]);
    return $t ? ['kind'=>'ticket', 'id'=>(int)$t['id'], 'removed'=>true] : null;
}
function dmr_cheque_status(string $chequeNo): string {
    if (trim($chequeNo) === '') return '';
    try {
        $proc = (string)(og_config()['dmts_cheque_procedure'] ?? '[PTO-DISBURSEMENT].dbo.sp_SearchCheques');
        if (!preg_match('/^[\w\[\]\.\- ]+$/', $proc)) return '';
        return trim((string)(dmts_one('{call '.$proc.'(?, ?)}', [$chequeNo, null])['ChequeStatusDisplay'] ?? ''));
    } catch (DmtsError) { return ''; }
}
/** v3.30 · Travel reimbursements: the travel details the form collected (dates, reason, title, places, source of fund). */
function dmr_travel_refs(string $code): array {
    try { $t = dmts_one("SELECT TOP (1) travel_from_date, travel_to_date, reason_for_travel, title_activity, from_region_desc, from_province_desc, from_citymun_desc,
        to_region_desc, to_province_desc, to_citymun_desc, source_of_fund_office_name, source_of_fund_office_ab FROM travel_reimbursements WHERE tracking_number=?", [$code]); }
    catch (Throwable $e) { error_log('OG DMTS travel: '.$e->getMessage()); return []; }
    if (!$t) return [];
    $place = function (string $s) use ($t): string {
        $parts = [trim((string)($t[$s.'_citymun_desc'] ?? '')), trim((string)($t[$s.'_province_desc'] ?? '')), trim((string)($t[$s.'_region_desc'] ?? ''))];
        return implode(', ', array_values(array_filter($parts, fn($x) => $x !== '')));
    };
    $dates = substr((string)$t['travel_from_date'], 0, 10).(trim((string)$t['travel_to_date']) !== '' ? ' → '.substr((string)$t['travel_to_date'], 0, 10) : '');
    return array_values(array_filter([
        ['Travel dates', trim($dates)], ['Reason for travel', (string)$t['reason_for_travel']], ['Title of activity', (string)$t['title_activity']],
        ['Travel from', $place('from')], ['Travel to', $place('to')],
        ['Source of fund', trim((string)$t['source_of_fund_office_name']) !== '' ? (string)$t['source_of_fund_office_name'] : (string)$t['source_of_fund_office_ab']],
    ], fn($x) => trim($x[1]) !== ''));
}
/** Everything the tracking page shows, plus what this person may do with it now. */
function dmr_track(array $ctx, string $code, bool $withRemoved = false): array {
    $f = dmr_find($code, $withRemoved);
    if (!$f) og_fail('No DMTS document has tracking no. '.mb_substr(trim($code), 0, 60).'.', 404);
    if ($f['kind'] === 'ticket') {
        $t = dmts_one("SELECT id, tracking_number, transaction_type, payee, CAST(purpose AS nvarchar(max)) AS purpose, current_status, current_office, destination_office,
            pr_no, amount, voucher_no, obr_no, bac_no, po_no, jev_no, cheque_no, created_at, ticket_type, is_rejected, ISNULL(completed,0) AS completed, completed_at,
            ISNULL(is_active,1) AS is_active
            FROM tickets WHERE id=?", [$f['id']]);
        $hist = dmts_all("SELECT TOP (150) id, office_ab, action, destination_office, entered_by_name, CAST(remarks AS nvarchar(max)) AS remarks, entered_at, duration_minutes, out_time,
            CASE WHEN action='IN' AND out_time IS NULL THEN DATEDIFF(minute, entered_at, GETDATE()) ELSE NULL END AS live_minutes
            FROM ticket_history WHERE ticket_id=? ORDER BY entered_at DESC, id DESC", [$f['id']]);
        $cheque = dmr_cheque_status((string)$t['cheque_no']);
        $status = strtoupper((string)$t['current_status']);
        $done = $status === 'COMPLETED' || (int)$t['completed'] === 1 || strcasecmp($cheque, 'Check Released') === 0
            || (bool)array_filter($hist, fn($h) => strtoupper((string)$h['action']) === 'COMPLETE');
        $step = $done ? 3 : (trim((string)$t['cheque_no']) !== '' ? 2 : ($status === 'CREATE' ? 0 : 1));
        $doc = ['kind'=>'ticket', 'id'=>(int)$t['id'], 'code'=>(string)$t['tracking_number'], 'type'=>(string)$t['transaction_type'], 'ticketType'=>(string)$t['ticket_type'],
            'payee'=>(string)$t['payee'], 'purpose'=>(string)$t['purpose'], 'amount'=>$t['amount'] === null ? null : (float)$t['amount'],
            'status'=>(string)$t['current_status'], 'office'=>(string)$t['current_office'], 'dest'=>(string)$t['destination_office'], 'rejected'=>(int)$t['is_rejected'] === 1,
            'createdAt'=>substr((string)$t['created_at'], 0, 19), 'completedAt'=>$t['completed_at'] ? substr((string)$t['completed_at'], 0, 19) : null,
            'refs'=>array_values(array_filter([['PR no.', (string)$t['pr_no']], ['ObR no.', (string)$t['obr_no']], ['DV no.', (string)$t['voucher_no']], ['BAC no.', (string)$t['bac_no']],
                ['PO no.', (string)$t['po_no']], ['JEV no.', (string)$t['jev_no']], ['Cheque no.', (string)$t['cheque_no']]], fn($x) => trim($x[1]) !== '')),
            'cheque'=>$cheque, 'steps'=>['Created', 'In process', 'Cheque', 'Completed'], 'step'=>$step, 'done'=>$done];
        if (strtoupper((string)$t['transaction_type']) === 'TRAVEL') $doc['refs'] = array_merge(dmr_travel_refs((string)$t['tracking_number']), $doc['refs']);
        $terminal = in_array($status, DMR_TERMINAL, true) || (int)$t['completed'] === 1 || (int)$t['is_active'] === 0;
    } else {
        $o = dmts_one("SELECT id, tracking_number, document_type, document_number, CAST(document_title AS nvarchar(max)) AS document_title, CAST(requested_action AS nvarchar(max)) AS requested_action,
            deadline_date, contact_person, contact_number, CAST(description AS nvarchar(max)) AS description, department, created_by_name, current_office, status, created_at
            FROM office_documents WHERE id=?", [$f['id']]);
        $hist = dmts_all("SELECT TOP (150) h.id, h.office_ab, h.action, h.destination_office, u.full_name AS entered_by_name, CAST(h.remarks AS nvarchar(max)) AS remarks, h.entered_at,
            CAST(NULL AS int) AS duration_minutes, CAST(NULL AS datetime) AS out_time, CAST(NULL AS int) AS live_minutes
            FROM office_documents_history h LEFT JOIN users u ON CAST(u.id AS nvarchar(100))=CAST(h.entered_by AS nvarchar(100)) WHERE h.doc_id=? ORDER BY h.entered_at DESC, h.id DESC", [$f['id']]);
        $status = strtoupper((string)$o['status']);
        $done = in_array($status, ['COMPLETE', 'COMPLETED'], true) || (bool)array_filter($hist, fn($h) => in_array(strtoupper((string)$h['action']), ['COMPLETE', 'COMPLETED'], true));
        $doc = ['kind'=>'office_document', 'id'=>(int)$o['id'], 'code'=>(string)$o['tracking_number'], 'type'=>(string)($o['document_type'] ?: 'Other Document'), 'ticketType'=>'other_document',
            'payee'=>(string)($o['contact_person'] ?: $o['created_by_name']), 'purpose'=>(string)($o['document_title'] ?: $o['description']), 'amount'=>null,
            'status'=>(string)$o['status'], 'office'=>(string)$o['current_office'], 'dest'=>'', 'rejected'=>false,
            'createdAt'=>substr((string)$o['created_at'], 0, 19), 'completedAt'=>null,
            'refs'=>array_values(array_filter([['Document no.', (string)$o['document_number']], ['Requested action', (string)$o['requested_action']], ['Deadline', $o['deadline_date'] ? substr((string)$o['deadline_date'], 0, 10) : ''],
                ['From', (string)$o['department']], ['Contact', trim((string)$o['contact_person'].' '.(string)$o['contact_number'])], ['Description', (string)$o['description']]], fn($x) => trim($x[1]) !== '')),
            'cheque'=>'', 'steps'=>['Created', 'In process', 'Completed'], 'step'=>$done ? 2 : 1, 'done'=>$done];
        $terminal = in_array($status, DMR_TERMINAL, true) || $done;
        if ($status === 'IN_TRANSIT') foreach ($hist as $h) if (in_array(strtoupper((string)$h['action']), ['OUT', 'OUTGOING'], true)) { $doc['dest'] = (string)$h['destination_office']; break; }
    }
    $doc['history'] = array_map(fn($h) => ['id'=>(int)$h['id'], 'action'=>strtoupper((string)$h['action']), 'office'=>(string)$h['office_ab'], 'dest'=>(string)($h['destination_office'] ?? ''),
        'by'=>(string)($h['entered_by_name'] ?? ''), 'remarks'=>(string)($h['remarks'] ?? ''), 'at'=>$h['entered_at'] ? substr((string)$h['entered_at'], 0, 19) : null,
        'minutes'=>$h['live_minutes'] !== null ? (int)$h['live_minutes'] : ($h['duration_minutes'] !== null ? (int)$h['duration_minutes'] : null), 'live'=>$h['live_minutes'] !== null], $hist);
    // v4.0 phase 2: a deleted record opened by a Super User (view across all offices) is read-only
    $doc['removed'] = !empty($f['removed']);
    if ($doc['removed']) $terminal = true;
    $here = !$doc['removed'] && dmr_matches($doc['office'], $ctx);
    $doc['here'] = $here;
    $doc['toMe'] = !$here && in_array(strtoupper($doc['status']), ['IN_TRANSIT'], true) && in_array(mb_strtolower(trim($doc['dest'])), array_map('mb_strtolower', $ctx['names']), true);
    // v3.56: a document can only be received once its current office has sent it out (to us, or floating); never pulled from another office's desk
    $doc['receiveWhy'] = $here ? '' : dmr_receive_block($doc['status'], $doc['office'], $doc['dest'], $ctx);
    // v4.6.3: while a Ship Document step is still true (tagged, packed, shipped, unconfirmed on arrival), normal routing waits (app/dmts_ship_guard.php)
    $doc['shipWhy'] = $terminal ? '' : dmts_ship_guard(dmts_db(), $doc['kind'], $doc['id']);
    if ($doc['shipWhy'] !== '') $doc['receiveWhy'] = $doc['shipWhy'];
    // v3.70: who is following this document up (open follow-up tasks)
    if (is_file(__DIR__.'/project_items.php')) { require_once __DIR__.'/project_items.php'; $doc['followups'] = ogti_doc_followups((string)$doc['code']); }
    $doc['can'] = [
        'receive'=>!$terminal && !$here && $doc['receiveWhy'] === '' && strtoupper($doc['status']) !== 'COMPLETED',
        'followup'=>!$terminal && !$here && dmr_can_followup($ctx, (string)$doc['code']),
        'send'=>!$terminal && $here && $doc['shipWhy'] === '',
        'remark'=>$doc['kind'] === 'ticket' && !$terminal && dmr_remark_allowed($doc['office'], $ctx),
        'complete'=>!$terminal && $doc['shipWhy'] === '' && dmr_complete_reason($doc, $ctx) === '',
    ];
    $doc['completeWhy'] = $terminal ? '' : ($doc['shipWhy'] !== '' ? $doc['shipWhy'] : dmr_complete_reason($doc, $ctx));
    return $doc;
}

/* ======================================================================= writes (DMTS's own SQL) */

/** v3.56: why $ctx's office may not receive a document now ('' = it may). Only a document sent out to us, or floating, can be received. */
function dmr_receive_block(string $status, ?string $office, ?string $dest, array $ctx): string {
    $status = strtoupper(trim($status)); $office = trim((string)$office); $dest = trim((string)$dest);
    // v4.6.3: a document shipped between branches has no office, but it is never floating: only Ship Document receives it
    if ($status === 'SHIPPED') return 'This document is being shipped between branches under a waybill. The destination branch receives it through Ship Document › Receive shipment.';
    if ($office !== '' && dmr_matches($office, $ctx)) return '';
    if ($status === 'FLOATING' || ($office === '' && !in_array($status, ['IN_TRANSIT'], true))) return '';
    if ($status === 'IN_TRANSIT') {
        if ($dest === '' || in_array(mb_strtolower($dest), array_map('mb_strtolower', $ctx['names']), true)) return '';
        return 'This document was sent to '.$dest.', not to '.$ctx['display'].'.';
    }
    return 'This document is with '.($office !== '' ? $office : 'another office').'. They must send it out before '.$ctx['display'].' can receive it.';
}

/** v3.56: true when the follow-up rules (creator, someone in its route, or an administrator) let this user follow up the document. */
function dmr_can_followup(array $ctx, string $code): bool {
    if (!function_exists('dmd_followup_target')) return false;
    try { dmd_followup_target($ctx, $code); return true; }
    catch (Throwable $e) { return false; }
}

/** batch_receive.php for one tracking no. Returns [ok, message]. */
function dmr_receive_one(array $ctx, string $code): array {
    $f = dmr_find($code);
    if (!$f) return [false, "Document $code not found in DMTS."];
    if ($f['kind'] === 'office_document') {
        return dmts_tx(function () use ($ctx, $code, $f) {
            $row = dmts_one("SELECT od.id, od.current_office, od.status,
                (SELECT MAX(h.id) FROM office_documents_history h WHERE h.doc_id=od.id AND h.action IN ('COMPLETE','COMPLETED')) AS completion_history_id,
                (SELECT TOP 1 h.action FROM office_documents_history h WHERE h.doc_id=od.id AND h.action IN ('IN','RECEIVE','OUT','OUTGOING','COMPLETE','COMPLETED') ORDER BY h.entered_at DESC, h.id DESC) AS last_route_action
                FROM office_documents od WITH (UPDLOCK, HOLDLOCK) WHERE od.id=?", [$f['id']]);
            $status = strtoupper(trim((string)($row['status'] ?? '')));
            if (!$row || $status === 'DELETED') return [false, "Document $code is no longer available."];
            if (in_array($status, DMR_TERMINAL, true) || !empty($row['completion_history_id'])) return [false, "$code is completed or cancelled and cannot be received again."];
            if ($why = dmts_ship_guard(dmts_db(), 'office_document', (int)$f['id'])) return [false, "$code: $why"];   // v4.6.3
            $dest = '';
            if ($status === 'IN_TRANSIT') { $o = dmts_one("SELECT TOP (1) destination_office FROM office_documents_history WHERE doc_id=? AND action IN ('OUT','OUTGOING') ORDER BY entered_at DESC, id DESC", [$f['id']]); $dest = (string)($o['destination_office'] ?? ''); }
            if ($why = dmr_receive_block($status, (string)$row['current_office'], $dest, $ctx)) return [false, "$code: $why"];
            // Already received here (e.g. the phone lost the answer and tried again): nothing more to write.
            if (dmr_matches($row['current_office'], $ctx) && $status === 'RECEIVED' && in_array(strtoupper((string)$row['last_route_action']), ['IN', 'RECEIVE'], true))
                return [true, "$code is already received at {$ctx['display']}."];
            $type = (empty($row['current_office']) && $status === 'FLOATING') ? 'FLOATING' : ($status === 'IN_TRANSIT' ? 'IN_TRANSIT (ANY office can receive)'
                : (!empty($row['current_office']) ? 'RE-RECEIVE (Already at: '.$row['current_office'].')' : ($status === 'CREATED' ? 'CREATED (New document)' : 'FORCE_RECEIVE (Status: '.$row['status'].')')));
            $remarks = 'Received at '.$ctx['display'].' ('.$type.')';
            dmts_query("INSERT INTO office_documents_history (doc_id, office_ab, action, entered_by, entered_at, remarks) VALUES (?, ?, 'RECEIVE', ?, GETDATE(), ?)",
                [$f['id'], $ctx['display'], $ctx['id'], $remarks]);
            dmts_query("UPDATE office_documents SET current_office=?, status='RECEIVED', updated_at=GETDATE() WHERE id=?", [$ctx['display'], $f['id']]);
            return [true, "$code received."];
        });
    }
    return dmts_tx(function () use ($ctx, $code, $f) {
        $t = dmts_one('SELECT id, current_status, current_office, destination_office, is_active, completed FROM tickets WITH (UPDLOCK, HOLDLOCK) WHERE id=?', [$f['id']]);
        if (!$t || (isset($t['is_active']) && !$t['is_active'])) return [false, "$code is no longer available."];
        $status = strtoupper((string)$t['current_status']);
        if (in_array($status, DMR_TERMINAL, true) || !empty($t['completed'])) return [false, "$code is cancelled, deleted or completed and cannot be routed or changed."];
        if ($why = dmts_ship_guard(dmts_db(), 'ticket', (int)$f['id'])) return [false, "$code: $why"];   // v4.6.3
        if ($why = dmr_receive_block($status, (string)$t['current_office'], (string)($t['destination_office'] ?? ''), $ctx)) return [false, "$code: $why"];
        $type = (empty($t['current_office']) && $status === 'FLOATING') ? 'FLOATING' : ($status === 'IN_TRANSIT' ? 'IN_TRANSIT'
            : (!empty($t['current_office']) ? 'RE-RECEIVE (Already at: '.$t['current_office'].')' : ($status === 'CREATE' ? 'CREATE (New document)' : 'FORCE_RECEIVE (Status: '.$t['current_status'].')')));
        if (!dmr_matches($t['current_office'], $ctx))
            dmts_query("UPDATE ticket_history SET out_time=GETDATE(), duration_minutes=DATEDIFF(minute,entered_at,GETDATE()) WHERE ticket_id=? AND action='IN' AND out_time IS NULL", [$f['id']]);
        $open = dmts_one("SELECT TOP (1) id FROM ticket_history WHERE ticket_id=? AND action='IN' AND out_time IS NULL ORDER BY entered_at DESC", [$f['id']]);
        if (!$open) dmts_query("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, entered_at, remarks) VALUES (?, ?, 'IN', ?, ?, GETDATE(), ?)",
            [$f['id'], $ctx['display'], $ctx['id'], $ctx['name'], 'Received at '.$ctx['display'].' ('.$type.')']);
        dmts_query("UPDATE tickets SET current_office=?, current_status='IN_OFFICE', destination_office=NULL, updated_at=GETDATE() WHERE id=?", [$ctx['display'], $f['id']]);
        try { dmts_query("UPDATE travel_reimbursements SET current_office=?, current_status='IN_OFFICE', updated_at=GETDATE() WHERE tracking_number=? AND is_active=1", [$ctx['display'], $code]); }
        catch (DmtsError $e) { error_log('OG DMTS travel mirror (receive '.$code.'): '.$e->getMessage()); }   // DMTS also only warns
        return [true, "$code received."];
    });
}

/** Where a destination code is shown, exactly as batch_transmit.php writes it ('' = floating). */
function dmr_destination(string $ab, bool $isSub): string {
    $ab = trim($ab);
    if ($ab === '') return '';
    if (!preg_match('/^[A-Za-z0-9 _&().\-]{1,60}$/', $ab)) og_fail('Choose an office from the list.', 422);
    $main = dmr_main_office_name($ab);
    if ($main !== null) return mb_substr($main, 0, 400);
    $sub = dmts_one('SELECT office_ab, office_name, office_type FROM sub_offices WHERE office_ab=? AND is_active=1', [$ab]);
    if ($isSub) return $sub && $sub['office_type'] !== 'SUB OFFICE' ? (string)($sub['office_name'] ?: $ab) : $ab.' (Sub Office)';
    return $sub ? (string)($sub['office_name'] ?: $ab) : $ab;
}

/** batch_transmit.php for one tracking no. */
function dmr_send_one(array $ctx, string $code, string $dest): array {
    $f = dmr_find($code);
    if (!$f) return [false, "Document $code not found in DMTS."];
    $remarks = 'Sent from '.$ctx['display'].' to '.($dest !== '' ? $dest : 'Floating');
    if ($f['kind'] === 'office_document') {
        return dmts_tx(function () use ($ctx, $code, $f, $dest, $remarks) {
            $row = dmts_one("SELECT od.id, od.current_office, od.status,
                (SELECT MAX(h.id) FROM office_documents_history h WHERE h.doc_id=od.id AND h.action IN ('COMPLETE','COMPLETED')) AS completion_history_id
                FROM office_documents od WITH (UPDLOCK, HOLDLOCK) WHERE od.id=?", [$f['id']]);
            $status = strtoupper(trim((string)($row['status'] ?? '')));
            if (!$row || $status === 'DELETED') return [false, "Document $code is no longer available."];
            if (!dmr_matches($row['current_office'], $ctx)) return [false, "$code is not in your office now (it shows: ".($row['current_office'] ?: ($status === 'IN_TRANSIT' ? 'in transit' : strtolower($status))).').'];
            if (in_array($status, DMR_TERMINAL, true) || !empty($row['completion_history_id'])) return [false, "$code is completed or cancelled and cannot be sent again."];
            if ($why = dmts_ship_guard(dmts_db(), 'office_document', (int)$f['id'])) return [false, "$code: $why"];   // v4.6.3
            dmts_query("INSERT INTO office_documents_history (doc_id, office_ab, action, destination_office, entered_by, entered_at, remarks) VALUES (?, ?, 'OUTGOING', ?, ?, GETDATE(), ?)",
                [$f['id'], $ctx['display'], $dest !== '' ? $dest : null, $ctx['id'], $remarks]);
            dmts_query($dest !== '' ? "UPDATE office_documents SET current_office=NULL, status='IN_TRANSIT', updated_at=GETDATE() WHERE id=?"
                : "UPDATE office_documents SET current_office=NULL, status='FLOATING', updated_at=GETDATE() WHERE id=?", [$f['id']]);
            return [true, "$code sent to ".($dest !== '' ? $dest : 'any office (floating)').'.'];
        });
    }
    return dmts_tx(function () use ($ctx, $code, $f, $dest, $remarks) {
        $t = dmts_one('SELECT id, current_status, current_office, is_active, completed FROM tickets WITH (UPDLOCK, HOLDLOCK) WHERE id=?', [$f['id']]);
        if (!$t || (isset($t['is_active']) && !$t['is_active'])) return [false, "$code is no longer available."];
        if (in_array(strtoupper((string)$t['current_status']), DMR_TERMINAL, true) || !empty($t['completed'])) return [false, "$code is cancelled, deleted or completed and cannot be routed or changed."];
        if (!dmr_matches($t['current_office'], $ctx)) return [false, "$code is not in your office now (it shows: ".($t['current_office'] ?: strtolower((string)$t['current_status'])).').'];
        if ($why = dmts_ship_guard(dmts_db(), 'ticket', (int)$f['id'])) return [false, "$code: $why"];   // v4.6.3
        $in = dmts_one("SELECT TOP (1) id, entered_at FROM ticket_history WHERE ticket_id=? AND action='IN' AND out_time IS NULL ORDER BY entered_at DESC", [$f['id']]);
        if (!$in) {
            dmts_query("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, entered_at) VALUES (?, ?, 'IN', ?, ?, GETDATE())", [$f['id'], $ctx['display'], $ctx['id'], $ctx['name']]);
            $in = dmts_one("SELECT TOP (1) id, entered_at FROM ticket_history WHERE ticket_id=? AND action='IN' AND out_time IS NULL ORDER BY entered_at DESC", [$f['id']]);
            if (!$in) throw new DmtsError("Could not record the receipt of $code before sending.");
        }
        $minutes = (int)(dmts_one('SELECT DATEDIFF(minute, entered_at, GETDATE()) AS m FROM ticket_history WHERE id=?', [(int)$in['id']])['m'] ?? 0);
        dmts_query('UPDATE ticket_history SET out_time=GETDATE(), duration_minutes=? WHERE id=?', [$minutes, (int)$in['id']]);
        dmts_query("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, duration_minutes, destination_office, entered_at, remarks) VALUES (?, ?, 'OUTGOING', ?, ?, ?, ?, GETDATE(), ?)",
            [$f['id'], $ctx['display'], $ctx['id'], $ctx['name'], $minutes, $dest !== '' ? $dest : null, $remarks]);
        if ($dest !== '') dmts_query("UPDATE tickets SET current_office=NULL, current_status='IN_TRANSIT', destination_office=?, updated_at=GETDATE() WHERE id=?", [$dest, $f['id']]);
        else dmts_query("UPDATE tickets SET current_office=NULL, current_status='FLOATING', destination_office=NULL, updated_at=GETDATE() WHERE id=?", [$f['id']]);
        try {
            dmts_query($dest !== '' ? "UPDATE travel_reimbursements SET current_office=NULL, current_status='IN_TRANSIT', updated_at=GETDATE() WHERE tracking_number=? AND is_active=1"
                : "UPDATE travel_reimbursements SET current_office=NULL, current_status='FLOATING', updated_at=GETDATE() WHERE tracking_number=? AND is_active=1", [$code]);
        } catch (DmtsError $e) { error_log('OG DMTS travel mirror (send '.$code.'): '.$e->getMessage()); }
        return [true, "$code sent to ".($dest !== '' ? $dest : 'any office (floating)').'.'];
    });
}

/** add_remark.php: tickets currently in one of the person's offices (main or sub). */
function dmr_remark_allowed(string $office, array $ctx): bool {
    $o = strtoupper(trim($office));
    if ($o === '') return false;
    foreach (array_unique([$ctx['mainAb'], $ctx['office']]) as $ab) {
        $ab = strtoupper(trim((string)$ab));
        if ($ab !== '' && ($o === $ab || preg_match('/(^|[^A-Z0-9])'.preg_quote($ab, '/').'([^A-Z0-9]|$)/', $o))) return true;
    }
    return false;
}
function dmr_remark(array $ctx, string $code, string $text): void {
    $text = trim($text);
    if ($text === '' || mb_strlen($text) > 1000) og_fail('Write the remark (up to 1,000 characters).', 422);
    $t = dmts_one('SELECT id, current_office FROM tickets WHERE tracking_number=? AND is_active=1', [trim($code)]);
    if (!$t) og_fail('Remarks can be added to DMTS tickets only (this one was not found).', 404);
    if (!dmr_remark_allowed((string)$t['current_office'], $ctx)) og_fail('You can only add remarks to documents currently in your office.', 403);
    dmts_query("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, remarks, entered_at) VALUES (?, ?, 'REMARK', ?, ?, ?, GETDATE())",
        [(int)$t['id'], strtoupper($ctx['office']), $ctx['id'], $ctx['name'], $text]);
}

/** compat/batch_completion.php rules: tickets by PTO or a DMTS administrator; other documents by the office holding them. */
function dmr_complete_reason(array $doc, array $ctx): string {
    $status = strtoupper($doc['status']);
    $lastRoute = '';
    foreach ($doc['history'] ?? [] as $h) if (in_array($h['action'], ['IN','RECEIVE','OUT','OUTGOING','COMPLETE','COMPLETED','CANCEL','DELETE'], true)) { $lastRoute = $h['action']; break; }
    $held = dmr_matches($doc['office'], $ctx) && in_array($status, ['IN_OFFICE', 'CREATED', 'RECEIVED'], true) && !in_array($lastRoute, ['OUT', 'OUTGOING'], true);
    if ($doc['kind'] === 'ticket') return ($ctx['office'] === 'PTO' || $ctx['admin']) ? '' : 'Only PTO or a DMTS administrator completes PR and travel tickets.';
    if (!$held && !$ctx['admin']) return 'Only the office holding this document completes it.';
    if (!in_array($status, ['IN_OFFICE', 'CREATED', 'RECEIVED'], true)) return 'Receive this document before completing it.';
    return '';
}
function dmr_complete(array $ctx, string $code, string $note): string {
    if (mb_strlen($note) > 1000) og_fail('Completion notes can be up to 1,000 characters.', 422);
    return dmts_tx(function () use ($ctx, $code, $note) {
        $f = dmr_find($code);
        if (!$f) og_fail('Document not found in DMTS.', 404);
        $ticket = $f['kind'] === 'ticket';
        // lock first (same order as DMTS), then judge against the locked row
        if ($ticket) dmts_one('SELECT id FROM tickets WITH (UPDLOCK, HOLDLOCK) WHERE id=?', [$f['id']]);
        else dmts_one('SELECT id FROM office_documents WITH (UPDLOCK, HOLDLOCK) WHERE id=?', [$f['id']]);
        $doc = dmr_track($ctx, $code);
        if (!$doc['can']['complete']) og_fail($doc['completeWhy'] ?: 'This document is completed, cancelled or deleted.', 409);
        if (!dmr_in_queue($ctx, $f['kind'], $f['id'], ['received', 'outgoing', 'my'])) og_fail('This document is not in your Received, Outgoing or My documents list. Nothing was completed.', 409);
        $text = 'Marked COMPLETED.'.($note !== '' ? ' '.$note : '');
        if ($ticket) {
            $type = strtolower((string)$doc['ticketType']);
            $travel = in_array($type, ['travel', 'travel_reimbursement', 'travel reimbursement'], true);
            $mirrors = [];
            if ($travel) {
                if (count(dmts_all("SELECT id FROM tickets WHERE tracking_number=? AND LOWER(ticket_type) IN ('travel','travel_reimbursement','travel reimbursement')", [$doc['code']])) !== 1)
                    og_fail('The travel tracking number is duplicated. Resolve the duplicate in DMTS before completing it.', 409);
                foreach (dmts_all('SELECT id, current_status, is_active FROM travel_reimbursements WITH (UPDLOCK, HOLDLOCK) WHERE tracking_number=? ORDER BY id', [$doc['code']]) as $m) {
                    if ((int)$m['is_active'] !== 1 || in_array(strtoupper((string)$m['current_status']), ['DELETED', 'CANCELLED', 'CANCELED'], true)) og_fail('A linked travel reimbursement is inactive or cancelled. Nothing was completed.', 409);
                    $mirrors[] = (int)$m['id'];
                }
            }
            dmts_query("UPDATE tickets SET current_status='COMPLETED', completed=1, completed_at=GETDATE(), completed_by=? WHERE id=?", [$ctx['id'], $f['id']]);
            dmts_query("UPDATE ticket_history SET out_time=GETDATE(), duration_minutes=CASE WHEN entered_at>GETDATE() THEN 0 ELSE DATEDIFF(minute,entered_at,GETDATE()) END WHERE ticket_id=? AND action='IN' AND out_time IS NULL", [$f['id']]);
            dmts_query("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, remarks, entered_at) VALUES (?, ?, 'COMPLETE', ?, ?, ?, GETDATE())", [$f['id'], $ctx['display'], $ctx['id'], $ctx['name'], $text]);
            foreach ($mirrors as $id) dmts_query("UPDATE travel_reimbursements SET current_status='COMPLETED', updated_at=GETDATE() WHERE id=?", [$id]);
        } else {
            dmts_query("UPDATE office_documents SET status='COMPLETED', updated_at=GETDATE() WHERE id=?", [$f['id']]);
            dmts_query("INSERT INTO office_documents_history (doc_id, office_ab, action, entered_by, remarks, entered_at) VALUES (?, ?, 'COMPLETE', ?, ?, GETDATE())", [$f['id'], $ctx['display'], $ctx['id'], $text]);
        }
        return $doc['code'].' marked completed.';
    });
}

/** Offices a document can be sent to: the main offices, then the sub-offices — the directory's lists (app/people_dir.php, v4.5.0: MasterList, else DMTS `offices`, else HRMIS; active `sub_offices`), without the sender's own office. */
function dmr_offices(array $ctx): array {
    $seen = []; $outMain = [];
    foreach (dir_main_offices() as $o) {
        $ab = trim((string)$o['ab']); if ($ab === '' || isset($seen[strtoupper($ab)])) continue;
        $seen[strtoupper($ab)] = true;
        if (!$ctx['isSub'] && strcasecmp($ab, $ctx['office']) === 0) continue;      // DMTS leaves out your own office
        $outMain[] = ['ab'=>$ab, 'name'=>trim((string)$o['name']) ?: $ab];
    }
    $outSub = [];
    foreach (dir_offices() as $o) {
        if ($o['kind'] !== 'sub' || ($ctx['isSub'] && strcasecmp($o['ab'], $ctx['office']) === 0)) continue;
        $outSub[] = ['ab'=>$o['ab'], 'name'=>$o['name']];
    }
    return ['main'=>$outMain, 'sub'=>$outSub, 'frequent'=>array_values(array_filter(['OG', 'OPAD', 'BAC', 'PBO', 'PGSO', 'OPACC', 'PTO'], fn($ab) => (bool)array_filter($outMain, fn($o) => strcasecmp($o['ab'], $ab) === 0)))];
}

/** Main offices [{ab, name}] from MasterList, else DMTS `offices`, else HRMIS — whichever this server has (v3.26.3; since v4.5.0 the directory's list, app/people_dir.php). */
function dmr_main_offices(): array { return dir_main_offices(); }
