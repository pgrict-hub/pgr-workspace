<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.6.3 — Ship Document: documents carried between branches by a liaison officer under a waybill. dmts1's module (\\10.0.0.5\wwwroot\dmts1, app/dmts_ship.php) in the workspace's
 * Tracking System, with the same rules, states, history actions and tables, so a waybill can be handled from either system.
 *
 *   SHIPPED    = a document physically carried between branches by a liaison officer, covered by a waybill.
 *   IN TRANSIT = normal routing between offices (unchanged; never used for shipping).
 *
 *   1. Prepare shipment  the office that HOLDS a document tags it For Shipping, names a liaison officer (any active Tracking System user) and the destination branch.
 *   2. Pack & ship       the liaison scans only documents tagged to him/her; each scan adds the document to the open waybill for its route (one per liaison, origin and
 *                        destination; WB-2026-00001). "Shipped" ships every document in the waybill: each becomes SHIPPED and its office visit ends.
 *   3. Receive shipment  personnel of the destination branch confirm each document: Received · Damaged (received, noted) · Missing · Other (a note is required).
 *                        Received / damaged documents are received into the receiver's office and route normally again; missing / other stay shipped until confirmed.
 *   4. Waybills          what the person may see, filtered and searched.
 *
 * Storage: dbo.OGS_Waybills, OGS_Items, OGS_Seq, OGS_BranchOffices in the Tracking System database (PGR-DMTS; dmts1 made them on 13 Oct 2026, database/065 makes them on a server
 * without them). Every OGS statement runs on the Tracking System connection (dmts_*); nothing here creates a table. Each step also writes a line in the Tracking System's own
 * history (SHIP_TAG, SHIP_ADD, SHIPPED, SHIP_ISSUE, SHIP_UNTAG, and the normal IN / RECEIVE on arrival).
 * Differences from dmts1 (spec §3, §8): notifications through notify_event() (dm_ship_tagged, dm_ship_left, dm_ship_checked), the audit in og_audit, the pending-transfer check in
 * PGR-OG's OGD_Transfers; classic DMTS and dmts2 do not know about shipping, so an item whose step another system has undone is STALE (dmts_ship_holds() in dmts_ship_guard.php):
 * it is shown as "moved outside Ship Document", cannot be packed or shipped, and receiving it records the branch's result on the waybill without touching the document.
 */
require_once __DIR__.'/dmts_route.php';
require_once __DIR__.'/dmts_ship_guard.php';

const DSH_BRANCHES = [
    'CAPITOL' => 'Provincial Government Capitol',
    'TABLAS'  => 'Provincial Government Sub-Office – Tablas',
    'RPH'     => 'Romblon Provincial Hospital',
    'RDH'     => 'Romblon District Hospital',
    'SDH'     => 'Sibuyan District Hospital',
    'TIDH'    => 'Tablas Island District Hospital',
    'DMFSMH'  => 'Don Modesto Formilleza Senior Memorial Hospital',
    'SJMH'    => 'San Jose Municipal Hospital',
    'CMH'     => 'Corcuera Municipal Hospital',
    'SAMH'    => 'San Andres Municipal Hospital',
];
const DSH_PACKAGES = ['Envelope', 'Pouch', 'Box', 'Other'];
const DSH_ACTIVE = ['FOR_SHIPPING', 'ADDED', 'SHIPPED', 'MISSING', 'OTHER'];
const DSH_RESULTS = ['RECEIVED', 'DAMAGED', 'MISSING', 'OTHER'];
const DSH_MAX = 50;
const DSH_SETUP = 'Ship Document is not set up yet. Ask IT to run database/065_dmts_ship_document.sql on the Tracking System database.';
/** How a document's status reads in "moved outside Ship Document (now …)". */
const DSH_STATUS_WORDS = ['IN_OFFICE'=>'in office', 'RECEIVED'=>'received', 'CREATED'=>'created', 'CREATE'=>'created', 'IN_TRANSIT'=>'in transit', 'FLOATING'=>'floating',
    'SHIPPED'=>'shipped', 'COMPLETED'=>'completed', 'COMPLETE'=>'completed', 'CANCELLED'=>'cancelled', 'CANCELED'=>'cancelled', 'DELETED'=>'deleted'];
/** Column lists (explicit names keep the keys exactly as written on every driver). */
function dsh_icols(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return implode(', ', array_map(fn($c) => $p.$c.' AS '.$c, ['Id','Kind','DocId','TrackingNumber','WaybillId','State','OriginBranch','DestBranch','TaggedById','TaggedByName','TaggedOffice','LiaisonId','LiaisonName','Note','ResultNote','TaggedAt','AddedAt','ShippedAt','ResultAt','ResultById','ResultByName'])); }
function dsh_wcols(string $a = ''): string { $p = $a !== '' ? $a.'.' : ''; return implode(', ', array_map(fn($c) => $p.$c.' AS '.$c, ['Id','WaybillNo','OriginBranch','DestBranch','LiaisonId','LiaisonName','PackageType','Status','DocCount','CreatedAt','ShippedAt','ReceivedAt','ReceivedById','ReceivedByName','ReceivedOffice','Remarks'])); }

/* ======================================================================= tables */

/** The four OGS_ tables exist on the Tracking System database. */
function dsh_installed(): bool {
    return (int)(dmts_one("SELECT CASE WHEN OBJECT_ID(N'dbo.OGS_Items', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.OGS_Waybills', N'U') IS NOT NULL
        AND OBJECT_ID(N'dbo.OGS_Seq', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.OGS_BranchOffices', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ok")['ok'] ?? 0) === 1;
}
function dsh_need(): void { if (!dsh_installed()) og_fail(DSH_SETUP, 503); }

/* ======================================================================= branches */

function dsh_branch_name(string $key): string { return DSH_BRANCHES[$key] ?? $key; }
function dsh_branch_list(): array { return array_map(fn($k, $v) => ['key'=>$k, 'name'=>$v], array_keys(DSH_BRANCHES), DSH_BRANCHES); }
/**
 * The branch of the person's office:
 *   1. a row in dbo.OGS_BranchOffices for the office (or sub-office) code — set by IT in SSMS when the rule below is wrong;
 *   2. a hospital code (RPH, RDH, …) → that hospital;
 *   3. a sub-office account → Provincial Government Sub-Office – Tablas;
 *   4. everything else → Provincial Government Capitol.
 */
function dsh_branch(array $ctx): string {
    $ab = strtoupper(trim((string)$ctx['office']));
    $main = strtoupper(trim((string)$ctx['mainAb']));
    try {
        foreach (array_unique([$ctx['isSub'] ? $ab.' (SUB OFFICE)' : $ab, $ab, $main]) as $code) {
            $r = dmts_one('SELECT TOP (1) Branch FROM dbo.OGS_BranchOffices WHERE UPPER(OfficeAb)=?', [$code]);
            if ($r && isset(DSH_BRANCHES[strtoupper(trim((string)$r['Branch']))])) return strtoupper(trim((string)$r['Branch']));
        }
    } catch (DmtsError) { /* table missing: use the rule */ }
    if (isset(DSH_BRANCHES[$ab]) && !in_array($ab, ['CAPITOL', 'TABLAS'], true)) return $ab;
    if (isset(DSH_BRANCHES[$main]) && !in_array($main, ['CAPITOL', 'TABLAS'], true) && !$ctx['isSub']) return $main;
    return $ctx['isSub'] ? 'TABLAS' : 'CAPITOL';
}
function dsh_valid_branch(string $b): string {
    $b = strtoupper(trim($b));
    if (!isset(DSH_BRANCHES[$b])) og_fail('Choose a destination branch from the list.', 422);
    return $b;
}

/* ======================================================================= helpers */

function dsh_who(array $ctx): string { return ($ctx['ogName'] ?? '') !== '' ? (string)$ctx['ogName'] : (string)$ctx['name']; }
function dsh_dt(?string $v): ?string { return $v ? substr((string)$v, 0, 19) : null; }
function dsh_code(string $c): string {
    $c = strtoupper(trim($c));
    if ($c === '' || !preg_match('/^[\w\-]{1,100}$/u', $c)) og_fail('That is not a tracking number.', 422);
    return $c;
}
/** A Tracking System history line for the document (the same tables and columns DMTS writes). */
function dsh_hist(string $kind, int $id, string $action, string $office, array $ctx, string $remarks, ?string $dest = null): void {
    if ($kind === 'ticket')
        dmts_query('INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, destination_office, entered_at, remarks) VALUES (?, ?, ?, ?, ?, ?, GETDATE(), ?)',
            [$id, mb_substr($office, 0, 400), $action, $ctx['id'], $ctx['name'], $dest, mb_substr($remarks, 0, 2000)]);
    else
        dmts_query('INSERT INTO office_documents_history (doc_id, office_ab, action, destination_office, entered_by, entered_at, remarks) VALUES (?, ?, ?, ?, ?, GETDATE(), ?)',
            [$id, mb_substr($office, 0, 400), $action, $dest, $ctx['id'], mb_substr($remarks, 0, 2000)]);
}
/** The document row (locked when asked) with what shipping needs. An other document counts as completed by its status or by a COMPLETE line (as the routing code reads it). */
function dsh_doc(string $kind, int $id, bool $lock = false): ?array {
    $l = $lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '';
    return $kind === 'ticket'
        ? dmts_one("SELECT id, tracking_number AS code, current_office AS office, current_status AS status, ISNULL(completed,0) AS completed, is_active, CAST(transaction_type AS nvarchar(100)) AS type,
            CAST(purpose AS nvarchar(400)) AS purpose, payee, amount FROM tickets$l WHERE id=?", [$id])
        : dmts_one("SELECT id, tracking_number AS code, current_office AS office, status,
            CASE WHEN status IN ('COMPLETE','COMPLETED') OR EXISTS (SELECT 1 FROM office_documents_history dn WHERE dn.doc_id=office_documents.id AND dn.action IN ('COMPLETE','COMPLETED')) THEN 1 ELSE 0 END AS completed,
            1 AS is_active, CAST(COALESCE(NULLIF(document_type,''),'Other Document') AS nvarchar(200)) AS type,
            CAST(document_title AS nvarchar(400)) AS purpose, created_by_name AS payee, CAST(NULL AS decimal(18,2)) AS amount FROM office_documents$l WHERE id=?", [$id]);
}
function dsh_done(?array $d): bool { return $d === null || (int)$d['completed'] === 1 || (isset($d['is_active']) && (int)$d['is_active'] === 0); }
function dsh_in_office(array $d): bool {
    return !dsh_done($d) && trim((string)$d['office']) !== '' && in_array(strtoupper(trim((string)$d['status'])), DMTS_SHIP_IN_OFFICE, true);
}
/** Is the item's shipping step still true for the document row $d (dsh_doc)? */
function dsh_doc_holds(array $i, ?array $d): bool {
    return $d !== null && dmts_ship_holds((string)$i['State'], (string)$i['TaggedOffice'], (string)$d['status'], (string)$d['office'], dsh_done($d));
}
/** Where a document is now, for "moved outside Ship Document (now …)". */
function dsh_where(?string $status, ?string $office, bool $done): string {
    if ($status === null) return 'no longer in the Tracking System';
    if ($done) return 'now completed';
    $s = strtoupper(trim($status)); $o = trim((string)$office);
    return 'now '.(DSH_STATUS_WORDS[$s] ?? strtolower($s)).($o !== '' ? ' at '.$o : '');
}
function dsh_where_doc(?array $d): string { return $d === null ? dsh_where(null, null, false) : dsh_where((string)$d['status'], (string)$d['office'], dsh_done($d)); }
/** A newer shipping entry (not removed) exists for the item's document. */
function dsh_superseded(array $i): bool {
    return (bool)dmts_one("SELECT TOP (1) Id FROM dbo.OGS_Items WHERE Kind=? AND DocId=? AND Id>? AND State<>N'CANCELLED'", [(string)$i['Kind'], (int)$i['DocId'], (int)$i['Id']]);
}
function dsh_notify(array $dmtsIds, string $type, ?int $objectId, array $ctx, string $dedupe, int $count = 1): void {
    try {
        if (!function_exists('notify_event')) require_once __DIR__.'/notify.php';
        require_once __DIR__.'/dmts_alerts.php';
        $ids = array_values(array_unique(array_values(dma_og_ids_for_dmts($dmtsIds))));
        if ($ids) notify_event($type, [['users', $ids]], $objectId, 'dm-ship', (int)($ctx['ogUserId'] ?? 0) > 0 ? (int)$ctx['ogUserId'] : null, $dedupe, $count);
    } catch (Throwable $e) { error_log('OG Ship Document notify: '.$e->getMessage()); }
}
function dsh_audit(array $ctx, string $what, array $details): void {
    try { og_audit((int)($ctx['ogUserId'] ?? 0) > 0 ? (int)$ctx['ogUserId'] : null, null, 'ship_'.$what, null, $details); } catch (Throwable $e) { error_log('OG Ship Document audit: '.$e->getMessage()); }
}
/** "" for an item whose step is still true; otherwise where its document went (another system moved it, or a newer shipment took it over). */
function dsh_moved(array $r): string {
    if (!in_array((string)$r['State'], DSH_ACTIVE, true)) return '';
    if ((int)($r['Superseded'] ?? 0) === 1) return 'in a newer shipment';
    if (dmts_ship_holds((string)$r['State'], (string)$r['TaggedOffice'], $r['DocStatus'] ?? null, $r['DocOffice'] ?? null, (int)($r['DocDone'] ?? 0) === 1)) return '';
    return dsh_where($r['DocStatus'] ?? null, $r['DocOffice'] ?? null, (int)($r['DocDone'] ?? 0) === 1);
}
function dsh_item_row(array $r): array {
    return ['id'=>(int)$r['Id'], 'code'=>(string)$r['TrackingNumber'], 'kind'=>(string)$r['Kind'], 'state'=>(string)$r['State'],
        'origin'=>(string)$r['OriginBranch'], 'originName'=>dsh_branch_name((string)$r['OriginBranch']), 'dest'=>(string)$r['DestBranch'], 'destName'=>dsh_branch_name((string)$r['DestBranch']),
        'taggedBy'=>(string)$r['TaggedByName'], 'taggedOffice'=>(string)$r['TaggedOffice'], 'liaison'=>(string)$r['LiaisonName'], 'liaisonId'=>(string)$r['LiaisonId'],
        'note'=>(string)$r['Note'], 'resultNote'=>(string)$r['ResultNote'], 'taggedAt'=>dsh_dt($r['TaggedAt'] ?? null), 'addedAt'=>dsh_dt($r['AddedAt'] ?? null),
        'shippedAt'=>dsh_dt($r['ShippedAt'] ?? null), 'resultAt'=>dsh_dt($r['ResultAt'] ?? null), 'resultBy'=>(string)($r['ResultByName'] ?? ''),
        'waybillId'=>$r['WaybillId'] === null ? null : (int)$r['WaybillId'], 'waybill'=>(string)($r['WaybillNo'] ?? ''),
        'type'=>(string)($r['type'] ?? ''), 'purpose'=>trim((string)($r['purpose'] ?? '')), 'amount'=>isset($r['amount']) && $r['amount'] !== null ? (float)$r['amount'] : null,
        'moved'=>dsh_moved($r)];
}
/** Items with document details (type, purpose, amount) and whether their step is still true. */
function dsh_items(string $where, array $p, string $order = 'i.Id'): array {
    $rows = dmts_all("SELECT TOP (500) ".dsh_icols('i').", w.WaybillNo AS WaybillNo,
            COALESCE(CAST(t.transaction_type AS nvarchar(100)), CAST(COALESCE(NULLIF(od.document_type,''),'Other Document') AS nvarchar(200))) AS type,
            COALESCE(CAST(t.purpose AS nvarchar(400)), CAST(od.document_title AS nvarchar(400))) AS purpose, t.amount, ".DMTS_SHIP_DOC_COLS.",
            CASE WHEN EXISTS (SELECT 1 FROM dbo.OGS_Items n WHERE n.Kind=i.Kind AND n.DocId=i.DocId AND n.Id>i.Id AND n.State<>N'CANCELLED') THEN 1 ELSE 0 END AS Superseded
        FROM dbo.OGS_Items i LEFT JOIN dbo.OGS_Waybills w ON w.Id=i.WaybillId ".DMTS_SHIP_DOC_JOIN."
        WHERE $where ORDER BY $order", $p);
    return array_map('dsh_item_row', $rows);
}
function dsh_wb_row(array $w): array {
    return ['id'=>(int)$w['Id'], 'no'=>(string)$w['WaybillNo'], 'origin'=>(string)$w['OriginBranch'], 'originName'=>dsh_branch_name((string)$w['OriginBranch']),
        'dest'=>(string)$w['DestBranch'], 'destName'=>dsh_branch_name((string)$w['DestBranch']), 'liaison'=>(string)$w['LiaisonName'], 'liaisonId'=>(string)$w['LiaisonId'],
        'package'=>(string)$w['PackageType'], 'status'=>(string)$w['Status'], 'count'=>(int)$w['DocCount'],
        'createdAt'=>dsh_dt($w['CreatedAt'] ?? null), 'shippedAt'=>dsh_dt($w['ShippedAt'] ?? null), 'receivedAt'=>dsh_dt($w['ReceivedAt'] ?? null),
        'receivedBy'=>(string)($w['ReceivedByName'] ?? ''), 'receivedOffice'=>(string)($w['ReceivedOffice'] ?? ''), 'remarks'=>(string)$w['Remarks']];
}
function dsh_wb(int $id, bool $lock = false): ?array {
    return dmts_one('SELECT '.dsh_wcols().' FROM dbo.OGS_Waybills'.($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '').' WHERE Id=?', [$id]);
}
/** The next waybill number of year $yr (WB-2026-00001), inside the caller's transaction: the year's row stays locked until it commits, so two liaisons never get the same number. */
function dsh_next_no(int $yr): string {
    $r = dmts_one('SELECT LastNo FROM dbo.OGS_Seq WITH (UPDLOCK, HOLDLOCK) WHERE Yr=?', [$yr]);
    if ($r) { $n = (int)$r['LastNo'] + 1; dmts_query('UPDATE dbo.OGS_Seq SET LastNo=? WHERE Yr=?', [$n, $yr]); }
    else { $n = 1; dmts_query('INSERT INTO dbo.OGS_Seq (Yr, LastNo) VALUES (?, ?)', [$yr, 1]); }
    return sprintf('WB-%d-%05d', $yr, $n);
}

/* ======================================================================= screen data */

/** Tab badges and what this person may do. */
function dsh_init(array $ctx): array {
    dsh_need();
    $b = dsh_branch($ctx);
    $mine = (int)(dmts_one("SELECT COUNT(*) AS n FROM dbo.OGS_Items WHERE LiaisonId=? AND State IN (N'FOR_SHIPPING', N'ADDED')", [(string)$ctx['id']])['n'] ?? 0);
    $incoming = (int)(dmts_one("SELECT COUNT(*) AS n FROM dbo.OGS_Waybills WHERE DestBranch=? AND Status IN (N'SHIPPED', N'RECEIVED_ISSUES')", [$b])['n'] ?? 0);
    return ['branch'=>$b, 'branchName'=>dsh_branch_name($b), 'branches'=>dsh_branch_list(), 'packages'=>DSH_PACKAGES, 'liaisonCount'=>$mine, 'incomingCount'=>$incoming,
        'admin'=>$ctx['admin'], 'office'=>$ctx['display'], 'max'=>DSH_MAX];
}

/** Prepare shipment: documents the person's office holds now (not already in shipping), plus the office's tagged items. */
function dsh_holdable(array $ctx, string $q): array {
    dsh_need();
    [$tIn, $tP] = dmr_in('t.current_office', $ctx['aliases']);
    [$oIn, $oP] = dmr_in('od.current_office', $ctx['aliases']);
    $q = trim(mb_substr($q, 0, 80));
    $like = '%'.str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $q).'%';
    $qt = $q !== '' ? ' AND (t.tracking_number LIKE ? OR CAST(t.purpose AS nvarchar(400)) LIKE ? OR t.payee LIKE ?)' : '';
    $qo = $q !== '' ? ' AND (od.tracking_number LIKE ? OR CAST(od.document_title AS nvarchar(400)) LIKE ? OR od.created_by_name LIKE ?)' : '';
    // not in shipping: for a document in an office (dmts_ship_holds) only a For Shipping / packed item of that same office holds it; an item another system made stale does not hide it
    $free = "NOT EXISTS (SELECT 1 FROM dbo.OGS_Items s WHERE s.Kind=%s AND s.DocId=%s AND s.State IN (N'FOR_SHIPPING', N'ADDED') AND UPPER(LTRIM(RTRIM(s.TaggedOffice)))=UPPER(LTRIM(RTRIM(%s))))";
    $rows = array_merge(
        dmts_all("SELECT TOP (200) 'ticket' AS kind, t.id, t.tracking_number AS code, CAST(t.transaction_type AS nvarchar(100)) AS type, CAST(t.purpose AS nvarchar(400)) AS purpose,
                t.payee, t.amount, t.current_status AS status
            FROM tickets t WHERE t.is_active=1 AND ISNULL(t.completed,0)=0 AND t.current_status='IN_OFFICE' AND $tIn$qt AND ".sprintf($free, "'ticket'", 't.id', 't.current_office'),
            array_merge($tP, $q !== '' ? [$like, $like, $like] : [])),
        dmts_all("SELECT TOP (200) 'office_document' AS kind, od.id, od.tracking_number AS code, CAST(COALESCE(NULLIF(od.document_type,''),'Other Document') AS nvarchar(200)) AS type,
                CAST(od.document_title AS nvarchar(400)) AS purpose, od.created_by_name AS payee, CAST(NULL AS decimal(18,2)) AS amount, od.status
            FROM office_documents od WHERE od.status IN ('CREATED','RECEIVED','IN_OFFICE') AND $oIn$qo AND ".sprintf($free, "'office_document'", 'od.id', 'od.current_office'),
            array_merge($oP, $q !== '' ? [$like, $like, $like] : [])));
    $docs = array_map(fn($r) => ['kind'=>(string)$r['kind'], 'id'=>(int)$r['id'], 'code'=>(string)$r['code'], 'type'=>(string)$r['type'], 'purpose'=>trim((string)$r['purpose']),
        'payee'=>(string)$r['payee'], 'amount'=>$r['amount'] === null ? null : (float)$r['amount'], 'status'=>(string)$r['status']], $rows);
    usort($docs, fn($a, $b) => strcmp($a['code'], $b['code']));
    [$iIn, $iP] = dmr_in('i.TaggedOffice', $ctx['aliases']);
    $tagged = dsh_items("$iIn AND i.State IN (N'FOR_SHIPPING', N'ADDED')", $iP, 'i.Id DESC');
    $b = dsh_branch($ctx);
    return ['docs'=>$docs, 'tagged'=>$tagged, 'branch'=>$b, 'branchName'=>dsh_branch_name($b)];
}

/** Liaison picker: any active Tracking System user in any office. */
function dsh_people(array $ctx, string $q): array {
    $q = trim(mb_substr($q, 0, 60));
    if (mb_strlen($q) < 2) return [];
    $like = '%'.str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $q).'%';
    $rows = dmts_all('SELECT TOP (30) CAST(u.id AS nvarchar(100)) AS id, u.full_name AS name, u.username, u.office_ab AS office FROM users u
        WHERE u.is_active=1 AND (u.full_name LIKE ? OR u.username LIKE ? OR u.office_ab LIKE ?) ORDER BY u.full_name', [$like, $like, $like]);
    return array_map(fn($r) => ['id'=>(string)$r['id'], 'name'=>(string)$r['name'], 'office'=>strtoupper(trim((string)$r['office'])), 'me'=>(string)$r['id'] === (string)$ctx['id']], $rows);
}

/* ======================================================================= 1 · prepare (tag) */

/** Tags up to DSH_MAX documents the person's office holds. Each code succeeds or fails on its own: ['done' => codes, 'failed' => [{code, message}]]. */
function dsh_tag(array $ctx, array $codes, string $liaisonId, string $dest, string $note): array {
    dsh_need();
    $codes = array_values(array_unique(array_filter(array_map(fn($c) => strtoupper(trim(is_scalar($c) ? (string)$c : '')), $codes), fn($c) => $c !== '')));
    if (!$codes) og_fail('Choose at least one document.', 422);
    if (count($codes) > DSH_MAX) og_fail('Tag up to '.DSH_MAX.' documents at a time.', 422);
    $dest = dsh_valid_branch($dest);
    $origin = dsh_branch($ctx);
    if ($dest === $origin) og_fail('The destination is your own branch ('.dsh_branch_name($origin).'). Use Send in Scan Document for offices in the same branch.', 422);
    $note = trim(mb_substr($note, 0, 400));
    $l = dmts_one('SELECT CAST(id AS nvarchar(100)) AS id, full_name AS name, office_ab AS office FROM users WHERE is_active=1 AND CAST(id AS nvarchar(100))=?', [trim($liaisonId)]);
    if (!$l) og_fail('Choose the liaison officer from the list (an active Tracking System user).', 422);
    require_once __DIR__.'/dmts_transfer.php';
    $transfers = dmt_ensure();
    $done = []; $failed = [];
    foreach ($codes as $code) {
        try {
            $code = dsh_code($code);
            dmts_tx(function () use ($ctx, $code, $l, $dest, $origin, $note, $transfers, &$done) {
                $f = dmr_find($code);
                if (!$f) og_fail('not found in the Tracking System.', 404);
                $d = dsh_doc($f['kind'], $f['id'], true);
                if (!$d || !dsh_in_office($d)) og_fail('is not in an office now (it is in transit, shipped, completed or cancelled).', 409);
                if (!dmr_matches((string)$d['office'], $ctx)) og_fail('is with '.trim((string)$d['office']).', not with '.$ctx['display'].'. Only the office holding it can ship it.', 409);
                if ($why = dmts_ship_guard(dmts_db(), $f['kind'], $f['id'])) og_fail('is already in shipping. '.$why, 409);
                if ($transfers && og_one("SELECT TOP (1) Id FROM dbo.OGD_Transfers WHERE Kind=? AND DocId=? AND Status=N'PENDING'", [$f['kind'], $f['id']]))
                    og_fail('has a pending transfer to a co-worker. Cancel it first.', 409);
                // TaggedOffice = the office name AS STORED on the document (one of this office's names): the hold rule and dmts1's scan compare it with the document's office as it is
                dmts_query("INSERT INTO dbo.OGS_Items (Kind, DocId, TrackingNumber, State, OriginBranch, DestBranch, TaggedById, TaggedByName, TaggedOffice, LiaisonId, LiaisonName, Note, TaggedAt)
                    VALUES (?, ?, ?, N'FOR_SHIPPING', ?, ?, ?, ?, ?, ?, ?, ?, GETDATE())",
                    [$f['kind'], $f['id'], (string)$d['code'], $origin, $dest, (string)$ctx['id'], mb_substr(dsh_who($ctx), 0, 300), mb_substr(trim((string)$d['office']), 0, 400),
                     $l['id'], mb_substr((string)$l['name'], 0, 300), $note]);
                dsh_hist($f['kind'], $f['id'], 'SHIP_TAG', $ctx['display'], $ctx,
                    'For Shipping: prepared for shipment to '.dsh_branch_name($dest).' · liaison officer '.$l['name'].($note !== '' ? ' · '.$note : ''), dsh_branch_name($dest));
                $done[] = (string)$d['code'];
            });
        } catch (OgError $e) { $failed[] = ['code'=>$code, 'message'=>$code.' '.$e->getMessage()]; }
        catch (DmtsError $e) { $failed[] = ['code'=>$code, 'message'=>$code.': '.$e->getMessage()]; }
    }
    if ($done) {
        dsh_notify([$l['id']], 'dm_ship_tagged', null, $ctx, 'ship_tag:'.$l['id'].':'.implode(',', $done), count($done));
        dsh_audit($ctx, 'tag', ['codes'=>$done, 'liaison'=>$l['id'], 'dest'=>$dest]);
    }
    return ['done'=>$done, 'failed'=>$failed, 'liaison'=>(string)$l['name'], 'destName'=>dsh_branch_name($dest)];
}

/** Remove a document from shipping before it is packed (the tagging office, the liaison, or an administrator). A stale tag can be removed the same way. */
function dsh_untag(array $ctx, int $itemId): array {
    dsh_need();
    return dmts_tx(function () use ($ctx, $itemId) {
        $i = dmts_one('SELECT '.dsh_icols().' FROM dbo.OGS_Items WITH (UPDLOCK, HOLDLOCK) WHERE Id=?', [$itemId]);
        if (!$i) og_fail('That shipping entry was not found.', 404);
        if ((string)$i['State'] !== 'FOR_SHIPPING') og_fail($i['State'] === 'ADDED' ? 'It is already packed in a waybill. The liaison officer must take it out first.' : 'It is no longer waiting for shipment.', 409);
        if (!dmr_matches((string)$i['TaggedOffice'], $ctx) && (string)$i['LiaisonId'] !== (string)$ctx['id'] && !$ctx['admin']) og_fail('Only the office that tagged it, its liaison officer or an administrator can remove it.', 403);
        dmts_query("UPDATE dbo.OGS_Items SET State=N'CANCELLED', ResultAt=GETDATE(), ResultById=?, ResultByName=? WHERE Id=?", [(string)$ctx['id'], mb_substr(dsh_who($ctx), 0, 300), $itemId]);
        dsh_hist((string)$i['Kind'], (int)$i['DocId'], 'SHIP_UNTAG', $ctx['display'], $ctx, 'Removed from shipping by '.dsh_who($ctx).'. Back to normal routing.');
        dsh_audit($ctx, 'untag', ['code'=>$i['TrackingNumber']]);
        return ['code'=>(string)$i['TrackingNumber']];
    });
}

/* ======================================================================= 2 · pack & ship (liaison) */

function dsh_liaison(array $ctx): array {
    dsh_need();
    $items = dsh_items("i.LiaisonId=? AND i.State IN (N'FOR_SHIPPING', N'ADDED')", [(string)$ctx['id']], 'i.DestBranch, i.Id');
    $wbs = array_map('dsh_wb_row', dmts_all("SELECT ".dsh_wcols()." FROM dbo.OGS_Waybills WHERE LiaisonId=? AND Status=N'PACKING' ORDER BY Id", [(string)$ctx['id']]));
    $recent = array_map('dsh_wb_row', dmts_all("SELECT TOP (10) ".dsh_wcols()." FROM dbo.OGS_Waybills WHERE LiaisonId=? AND Status<>N'PACKING' ORDER BY Id DESC", [(string)$ctx['id']]));
    return ['items'=>$items, 'waybills'=>$wbs, 'recent'=>$recent];
}

/** One scan by the liaison: the document must be tagged to him/her and still be in the office that tagged it. Packs it in the open waybill for its route (made when needed). */
function dsh_scan(array $ctx, string $code, string $package): array {
    dsh_need();
    $code = dsh_code($code);
    $package = in_array($package, DSH_PACKAGES, true) ? $package : 'Envelope';
    return dmts_tx(function () use ($ctx, $code, $package) {
        $f = dmr_find($code);
        if (!$f) og_fail("$code was not found in the Tracking System.", 404);
        $i = dmts_one("SELECT TOP (1) ".dsh_icols()." FROM dbo.OGS_Items WITH (UPDLOCK, HOLDLOCK) WHERE Kind=? AND DocId=? AND State IN (N'FOR_SHIPPING', N'ADDED', N'SHIPPED', N'MISSING', N'OTHER') ORDER BY Id DESC", [$f['kind'], $f['id']]);
        if (!$i || (string)$i['LiaisonId'] !== (string)$ctx['id'])
            og_fail("$code was not tagged to you as liaison officer, so it cannot be added. Ask the office holding it to tag it to you first.", 409);
        if ((string)$i['State'] === 'ADDED') return ['code'=>$code, 'already'=>true, 'waybill'=>dsh_wb_row(dsh_wb((int)$i['WaybillId']))];
        if ((string)$i['State'] !== 'FOR_SHIPPING') og_fail("$code is already shipped.", 409);
        if (!dsh_doc_holds($i, dsh_doc($f['kind'], $f['id'], true))) og_fail("$code is no longer in ".$i['TaggedOffice'].'. Ask them to check it.', 409);
        $w = dmts_one("SELECT TOP (1) ".dsh_wcols()." FROM dbo.OGS_Waybills WITH (UPDLOCK, HOLDLOCK) WHERE LiaisonId=? AND OriginBranch=? AND DestBranch=? AND Status=N'PACKING' ORDER BY Id", [(string)$ctx['id'], (string)$i['OriginBranch'], (string)$i['DestBranch']]);
        if (!$w) {
            $no = dsh_next_no((int)date('Y'));
            dmts_query("INSERT INTO dbo.OGS_Waybills (WaybillNo, OriginBranch, DestBranch, LiaisonId, LiaisonName, PackageType, Status, DocCount, CreatedAt) VALUES (?, ?, ?, ?, ?, ?, N'PACKING', 0, GETDATE())",
                [$no, (string)$i['OriginBranch'], (string)$i['DestBranch'], (string)$ctx['id'], mb_substr(dsh_who($ctx), 0, 300), $package]);
            $w = dmts_one('SELECT '.dsh_wcols().' FROM dbo.OGS_Waybills WHERE WaybillNo=?', [$no]);
        }
        dmts_query("UPDATE dbo.OGS_Items SET State=N'ADDED', WaybillId=?, AddedAt=GETDATE() WHERE Id=?", [(int)$w['Id'], (int)$i['Id']]);
        dmts_query("UPDATE dbo.OGS_Waybills SET DocCount=(SELECT COUNT(*) FROM dbo.OGS_Items WHERE WaybillId=? AND State<>N'CANCELLED' AND State<>N'FOR_SHIPPING') WHERE Id=?", [(int)$w['Id'], (int)$w['Id']]);
        dsh_hist($f['kind'], $f['id'], 'SHIP_ADD', (string)$i['TaggedOffice'], $ctx,
            'Added to Waybill '.$w['WaybillNo'].' for shipment to '.dsh_branch_name((string)$i['DestBranch']).'.', dsh_branch_name((string)$i['DestBranch']));
        return ['code'=>$code, 'already'=>false, 'waybill'=>dsh_wb_row(dsh_wb((int)$w['Id']))];
    });
}

/** The liaison takes a document out of a waybill that has not left yet (it goes back to For Shipping). */
function dsh_unpack(array $ctx, int $itemId): array {
    dsh_need();
    return dmts_tx(function () use ($ctx, $itemId) {
        $i = dmts_one('SELECT '.dsh_icols().' FROM dbo.OGS_Items WITH (UPDLOCK, HOLDLOCK) WHERE Id=?', [$itemId]);
        if (!$i || (string)$i['State'] !== 'ADDED') og_fail('That document is not packed in a waybill.', 409);
        if ((string)$i['LiaisonId'] !== (string)$ctx['id'] && !$ctx['admin']) og_fail('Only the liaison officer can change the waybill.', 403);
        $w = dsh_wb((int)$i['WaybillId'], true);
        if (!$w || (string)$w['Status'] !== 'PACKING') og_fail('This waybill has already left.', 409);
        dmts_query("UPDATE dbo.OGS_Items SET State=N'FOR_SHIPPING', WaybillId=NULL, AddedAt=NULL WHERE Id=?", [$itemId]);
        dmts_query("UPDATE dbo.OGS_Waybills SET DocCount=(SELECT COUNT(*) FROM dbo.OGS_Items WHERE WaybillId=? AND State=N'ADDED') WHERE Id=?", [(int)$w['Id'], (int)$w['Id']]);
        dsh_hist((string)$i['Kind'], (int)$i['DocId'], 'SHIP_TAG', (string)$i['TaggedOffice'], $ctx, 'Taken out of Waybill '.$w['WaybillNo'].' by the liaison officer. Still For Shipping.', dsh_branch_name((string)$i['DestBranch']));
        return ['code'=>(string)$i['TrackingNumber']];
    });
}
function dsh_package(array $ctx, int $wbId, string $package): array {
    dsh_need();
    if (!in_array($package, DSH_PACKAGES, true)) og_fail('Choose Envelope, Pouch, Box or Other.', 422);
    $w = dsh_wb($wbId);
    if (!$w || (string)$w['LiaisonId'] !== (string)$ctx['id'] || (string)$w['Status'] !== 'PACKING') og_fail('Only the liaison officer can change a waybill that has not left.', 409);
    dmts_query('UPDATE dbo.OGS_Waybills SET PackageType=? WHERE Id=?', [$package, $wbId]);
    return dsh_wb_row(dsh_wb($wbId));
}

/** "Shipped": every document packed in the waybill becomes SHIPPED (not In transit) and its office visit ends. All or nothing: one document no longer in the tagging office stops the waybill. */
function dsh_ship(array $ctx, int $wbId): array {
    dsh_need();
    $out = dmts_tx(function () use ($ctx, $wbId) {
        $w = dsh_wb($wbId, true);
        if (!$w) og_fail('Waybill not found.', 404);
        if ((string)$w['LiaisonId'] !== (string)$ctx['id'] && !$ctx['admin']) og_fail('Only the liaison officer can mark the waybill shipped.', 403);
        if ((string)$w['Status'] !== 'PACKING') og_fail('Waybill '.$w['WaybillNo'].' has already left.', 409);
        $items = dmts_all("SELECT ".dsh_icols()." FROM dbo.OGS_Items WITH (UPDLOCK, HOLDLOCK) WHERE WaybillId=? AND State=N'ADDED' ORDER BY Id", [$wbId]);
        if (!$items) og_fail('Scan at least one document into the waybill first.', 409);
        $dest = dsh_branch_name((string)$w['DestBranch']); $origin = dsh_branch_name((string)$w['OriginBranch']);
        $codes = []; $taggers = [];
        foreach ($items as $i) {
            $kind = (string)$i['Kind']; $id = (int)$i['DocId'];
            $d = dsh_doc($kind, $id, true);
            if (!dsh_doc_holds($i, $d)) og_fail($i['TrackingNumber'].' is no longer in '.$i['TaggedOffice'].' ('.dsh_where_doc($d).'). Take it out of the waybill first.', 409);
            if (dsh_superseded($i)) og_fail($i['TrackingNumber'].' was tagged again for a newer shipment after it left '.$i['TaggedOffice'].'. Take it out of this waybill first.', 409);
            $from = (string)$d['office'];
            $text = 'Shipped from '.$origin.' to '.$dest.' under Waybill '.$w['WaybillNo'].' · liaison officer '.$w['LiaisonName'].'.';
            if ($kind === 'ticket') {
                $in = dmts_one("SELECT TOP (1) id FROM ticket_history WHERE ticket_id=? AND action='IN' AND out_time IS NULL ORDER BY entered_at DESC", [$id]);
                if ($in) dmts_query('UPDATE ticket_history SET out_time=GETDATE(), duration_minutes=DATEDIFF(minute, entered_at, GETDATE()) WHERE id=?', [(int)$in['id']]);
                dsh_hist($kind, $id, 'SHIPPED', $from, $ctx, $text, $dest);
                dmts_query("UPDATE tickets SET current_office=NULL, current_status='SHIPPED', destination_office=?, updated_at=GETDATE() WHERE id=?", [$dest, $id]);
                try { dmts_query("UPDATE travel_reimbursements SET current_office=NULL, current_status='SHIPPED', updated_at=GETDATE() WHERE tracking_number=? AND is_active=1", [(string)$d['code']]); }
                catch (DmtsError $e) { error_log('OG Ship Document travel mirror: '.$e->getMessage()); }
            } else {
                dsh_hist($kind, $id, 'SHIPPED', $from, $ctx, $text, $dest);
                dmts_query("UPDATE office_documents SET current_office=NULL, status='SHIPPED', updated_at=GETDATE() WHERE id=?", [$id]);
            }
            dmts_query("UPDATE dbo.OGS_Items SET State=N'SHIPPED', ShippedAt=GETDATE() WHERE Id=?", [(int)$i['Id']]);
            $codes[] = (string)$i['TrackingNumber']; $taggers[] = (string)$i['TaggedById'];
        }
        dmts_query("UPDATE dbo.OGS_Waybills SET Status=N'SHIPPED', ShippedAt=GETDATE(), DocCount=? WHERE Id=?", [count($items), $wbId]);
        return ['waybill'=>dsh_wb_row(dsh_wb($wbId)), 'codes'=>$codes, 'taggers'=>$taggers];
    });
    dsh_notify($out['taggers'], 'dm_ship_left', (int)$out['waybill']['id'], $ctx, 'ship_out:'.$out['waybill']['no']);
    dsh_audit($ctx, 'shipped', ['waybill'=>$out['waybill']['no'], 'codes'=>$out['codes']]);
    unset($out['taggers']);
    return $out;
}

/* ======================================================================= 3 · receive */

function dsh_incoming(array $ctx): array {
    dsh_need();
    $b = dsh_branch($ctx);
    $rows = dmts_all("SELECT TOP (100) ".dsh_wcols()." FROM dbo.OGS_Waybills WHERE ".($ctx['admin'] ? '1=1' : 'DestBranch=?')." AND Status IN (N'SHIPPED', N'RECEIVED_ISSUES') ORDER BY ShippedAt, Id", $ctx['admin'] ? [] : [$b]);
    return ['branch'=>$b, 'branchName'=>dsh_branch_name($b), 'waybills'=>array_map('dsh_wb_row', $rows)];
}

/** May this person see the waybill? Administrators, its liaison, anyone in its origin or destination branch, and offices that tagged a document in it. */
function dsh_can_view(array $ctx, array $w): bool {
    if ($ctx['admin'] || (string)$w['LiaisonId'] === (string)$ctx['id']) return true;
    $b = dsh_branch($ctx);
    if ($b === (string)$w['OriginBranch'] || $b === (string)$w['DestBranch']) return true;
    [$iIn, $iP] = dmr_in('TaggedOffice', $ctx['aliases']);
    return (bool)dmts_one("SELECT TOP (1) Id FROM dbo.OGS_Items WHERE WaybillId=? AND $iIn", array_merge([(int)$w['Id']], $iP));
}
function dsh_can_receive(array $ctx, array $w): bool {
    return in_array((string)$w['Status'], ['SHIPPED', 'RECEIVED_ISSUES'], true) && ($ctx['admin'] || dsh_branch($ctx) === (string)$w['DestBranch']);
}

/** One waybill by number (scanned) or id, with every document in it. */
function dsh_waybill(array $ctx, string $no, int $id = 0): array {
    dsh_need();
    $no = strtoupper(trim($no));
    $w = $id > 0 ? dsh_wb($id) : ($no !== '' && preg_match('/^WB-\d{4}-\d{1,8}$/', $no) ? dmts_one('SELECT '.dsh_wcols().' FROM dbo.OGS_Waybills WHERE WaybillNo=?', [$no]) : null);
    if (!$w) og_fail('No waybill has that number.', 404);
    if (!dsh_can_view($ctx, $w)) og_fail('This waybill belongs to other branches. Only its branches, its liaison officer and administrators can open it.', 403);
    $items = dsh_items("i.WaybillId=? AND i.State<>N'CANCELLED'", [(int)$w['Id']]);
    return ['waybill'=>dsh_wb_row($w), 'items'=>$items, 'canReceive'=>dsh_can_receive($ctx, $w),
        'canShip'=>(string)$w['Status'] === 'PACKING' && ((string)$w['LiaisonId'] === (string)$ctx['id'] || $ctx['admin']), 'office'=>$ctx['display']];
}

/**
 * The receiving personnel confirm each document. $results: [{id: itemId, result: RECEIVED|DAMAGED|MISSING|OTHER, note}]. Every document still shipped must have a result.
 * Received / damaged → received into the receiver's office (normal routing again). A document another system has already moved out of SHIPPED (or a newer shipment took over)
 * is not overwritten: the item records the branch's result and the reply ('moved') says where the document is now.
 */
function dsh_receive(array $ctx, int $wbId, array $results, string $remarks): array {
    dsh_need();
    $remarks = trim(mb_substr($remarks, 0, 1000));
    $byItem = [];
    foreach ($results as $r) {
        if (!is_array($r)) continue;
        $res = strtoupper(trim((string)($r['result'] ?? '')));
        $iid = (int)($r['id'] ?? 0);
        if ($iid <= 0 || $res === '') continue;
        if (!in_array($res, DSH_RESULTS, true)) og_fail('Choose Received, Damaged, Missing or Other for each document.', 422);
        $note = trim(mb_substr((string)($r['note'] ?? ''), 0, 400));
        if ($res === 'OTHER' && $note === '') og_fail('Describe the discrepancy for each document marked Other.', 422);
        $byItem[$iid] = [$res, $note];
    }
    if (!$byItem) og_fail('Mark at least one document.', 422);
    $out = dmts_tx(function () use ($ctx, $wbId, $byItem, $remarks) {
        $w = dsh_wb($wbId, true);
        if (!$w) og_fail('Waybill not found.', 404);
        if (!dsh_can_receive($ctx, $w)) og_fail((string)$w['Status'] === 'PACKING' ? 'This waybill has not left yet.' : ((string)$w['Status'] === 'RECEIVED' ? 'This waybill is already fully received.' : 'Only personnel of '.dsh_branch_name((string)$w['DestBranch']).' can receive this waybill.'), 403);
        $items = dmts_all("SELECT ".dsh_icols()." FROM dbo.OGS_Items WITH (UPDLOCK, HOLDLOCK) WHERE WaybillId=? AND State IN (N'SHIPPED', N'MISSING', N'OTHER') ORDER BY Id", [$wbId]);
        $open = array_column($items, null, 'Id');
        foreach ($items as $i) if ((string)$i['State'] === 'SHIPPED' && !isset($byItem[(int)$i['Id']]))
            og_fail('Mark every document: '.$i['TrackingNumber'].' has no result yet. Nothing was saved.', 422);
        $branch = dsh_branch_name((string)$w['DestBranch']); $who = dsh_who($ctx);
        $tally = ['RECEIVED'=>0, 'DAMAGED'=>0, 'MISSING'=>0, 'OTHER'=>0]; $notify = []; $issues = []; $moved = [];
        $close = fn(int $iid, string $res, string $note) => dmts_query('UPDATE dbo.OGS_Items SET State=?, ResultNote=?, ResultAt=GETDATE(), ResultById=?, ResultByName=? WHERE Id=?', [$res, $note, (string)$ctx['id'], mb_substr($who, 0, 300), $iid]);
        foreach ($byItem as $iid => [$res, $note]) {
            if (!isset($open[$iid])) continue;      // already received earlier, or not in this waybill
            $i = $open[$iid]; $kind = (string)$i['Kind']; $id = (int)$i['DocId']; $code = (string)$i['TrackingNumber'];
            if ((string)$i['State'] === $res && (string)$i['ResultNote'] === $note) continue;   // nothing new
            $d = dsh_doc($kind, $id, true);
            $issue = in_array($res, ['MISSING', 'OTHER'], true);
            if ($d === null || strtoupper(trim((string)$d['status'])) !== 'SHIPPED' || dsh_superseded($i)) {
                $close($iid, $res, $note);                                 // moved outside Ship Document: the result is recorded, the document is left as it is
                $tally[$res]++; $moved[] = ['code'=>$code, 'now'=>dsh_superseded($i) ? 'in a newer shipment' : dsh_where_doc($d)];
                if ($issue) $issues[] = $code;
                if ($res !== 'RECEIVED') $notify[] = (string)$i['TaggedById'];
                continue;
            }
            if ($issue) {
                $close($iid, $res, $note);
                dsh_hist($kind, $id, 'SHIP_ISSUE', $ctx['display'], $ctx, 'Not received at '.$branch.': '.($res === 'MISSING' ? 'Missing' : 'Other discrepancy').($note !== '' ? ' — '.$note : '').' (Waybill '.$w['WaybillNo'].', checked by '.$who.').', $branch);
                $tally[$res]++; $issues[] = $code; $notify[] = (string)$i['TaggedById'];
                continue;
            }
            $text = 'Received at Branch: document received at '.$branch.' by '.$who.' ('.$ctx['display'].') · Waybill '.$w['WaybillNo'].($res === 'DAMAGED' ? ' · DAMAGED'.($note !== '' ? ': '.$note : '') : ($note !== '' ? ' · '.$note : ''));
            if ($kind === 'ticket') {
                dmts_query("UPDATE ticket_history SET out_time=GETDATE(), duration_minutes=DATEDIFF(minute, entered_at, GETDATE()) WHERE ticket_id=? AND action='IN' AND out_time IS NULL", [$id]);
                dsh_hist($kind, $id, 'IN', $ctx['display'], $ctx, $text);
                dmts_query("UPDATE tickets SET current_office=?, current_status='IN_OFFICE', destination_office=NULL, updated_at=GETDATE() WHERE id=?", [$ctx['display'], $id]);
                try { dmts_query("UPDATE travel_reimbursements SET current_office=?, current_status='IN_OFFICE', updated_at=GETDATE() WHERE tracking_number=? AND is_active=1", [$ctx['display'], $code]); }
                catch (DmtsError $e) { error_log('OG Ship Document travel mirror: '.$e->getMessage()); }
            } else {
                dsh_hist($kind, $id, 'RECEIVE', $ctx['display'], $ctx, $text);
                dmts_query("UPDATE office_documents SET current_office=?, status='RECEIVED', updated_at=GETDATE() WHERE id=?", [$ctx['display'], $id]);
            }
            $close($iid, $res, $note);
            $tally[$res]++;
            if ($res === 'DAMAGED') $notify[] = (string)$i['TaggedById'];
        }
        $left = (int)(dmts_one("SELECT COUNT(*) AS n FROM dbo.OGS_Items WHERE WaybillId=? AND State IN (N'SHIPPED', N'MISSING', N'OTHER')", [$wbId])['n'] ?? 0);
        $status = $left > 0 ? 'RECEIVED_ISSUES' : 'RECEIVED';
        $line = date('M j, Y g:i A').' · '.$who.': '.$tally['RECEIVED'].' received, '.$tally['DAMAGED'].' damaged, '.$tally['MISSING'].' missing, '.$tally['OTHER'].' other'.($remarks !== '' ? ' — '.$remarks : '');
        $allRemarks = trim((string)$w['Remarks'] !== '' ? $w['Remarks']."\n".$line : $line);
        if ($w['ReceivedAt'] === null)
            dmts_query('UPDATE dbo.OGS_Waybills SET Status=?, ReceivedAt=GETDATE(), ReceivedById=?, ReceivedByName=?, ReceivedOffice=?, Remarks=? WHERE Id=?',
                [$status, (string)$ctx['id'], mb_substr($who, 0, 300), mb_substr($ctx['display'], 0, 400), mb_substr($allRemarks, -2000), $wbId]);
        else dmts_query('UPDATE dbo.OGS_Waybills SET Status=?, Remarks=? WHERE Id=?', [$status, mb_substr($allRemarks, -2000), $wbId]);
        return ['tally'=>$tally, 'status'=>$status, 'no'=>(string)$w['WaybillNo'], 'notify'=>array_merge($notify, $issues ? [(string)$w['LiaisonId']] : []), 'issues'=>$issues, 'moved'=>$moved];
    });
    if ($out['notify']) dsh_notify($out['notify'], 'dm_ship_checked', $wbId, $ctx, 'ship_rcv:'.$out['no'].':'.md5(json_encode($out['tally'])));
    dsh_audit($ctx, 'received', ['waybill'=>$out['no'], 'tally'=>$out['tally'], 'moved'=>array_column($out['moved'], 'code')]);
    unset($out['notify']);
    return $out + dsh_waybill($ctx, '', $wbId);
}

/* ======================================================================= 4 · waybills list */

function dsh_waybills(array $ctx, string $filter, string $q, int $page): array {
    dsh_need();
    $b = dsh_branch($ctx);
    $where = []; $p = [];
    if (!$ctx['admin']) {
        [$iIn, $iP] = dmr_in('s.TaggedOffice', $ctx['aliases']);
        $where[] = "(w.OriginBranch=? OR w.DestBranch=? OR w.LiaisonId=? OR EXISTS (SELECT 1 FROM dbo.OGS_Items s WHERE s.WaybillId=w.Id AND $iIn))";
        array_push($p, $b, $b, (string)$ctx['id']); $p = array_merge($p, $iP);
    }
    $map = ['packing'=>"w.Status=N'PACKING'", 'shipped'=>"w.Status=N'SHIPPED'", 'issues'=>"w.Status=N'RECEIVED_ISSUES'", 'received'=>"w.Status=N'RECEIVED'"];
    if (isset($map[$filter])) $where[] = $map[$filter];
    $q = strtoupper(trim(mb_substr($q, 0, 60)));
    if ($q !== '') {
        $like = '%'.str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $q).'%';
        $where[] = '(w.WaybillNo LIKE ? OR w.LiaisonName LIKE ? OR EXISTS (SELECT 1 FROM dbo.OGS_Items s2 WHERE s2.WaybillId=w.Id AND s2.TrackingNumber LIKE ?))';
        array_push($p, $like, $like, $like);
    }
    $sqlWhere = $where ? implode(' AND ', $where) : '1=1';
    $total = (int)(dmts_one("SELECT COUNT(*) AS n FROM dbo.OGS_Waybills w WHERE $sqlWhere", $p)['n'] ?? 0);
    $page = max(1, min(400, $page)); $size = 25;
    $rows = dmts_all("SELECT ".dsh_wcols('w')." FROM dbo.OGS_Waybills w WHERE $sqlWhere ORDER BY w.Id DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", array_merge($p, [($page - 1) * $size, $size]));
    return ['rows'=>array_map('dsh_wb_row', $rows), 'total'=>$total, 'page'=>$page, 'pages'=>max(1, (int)ceil($total / $size))];
}

/* ======================================================================= the document's own view */

/** Shipping state shown on a document (the document panel's shipping box). null when it never shipped, or Ship Document is not installed. */
function dsh_doc_info(array $ctx, string $kind, int $id): ?array {
    try {
        if (!dsh_installed()) return null;
        $rows = dsh_items('i.Kind=? AND i.DocId=? AND i.State<>N\'CANCELLED\'', [$kind, $id], 'i.Id DESC');
    } catch (Throwable $e) { error_log('OG Ship Document doc info: '.$e->getMessage()); return null; }
    if (!$rows) return null;
    $i = $rows[0];
    $labels = ['FOR_SHIPPING'=>'For Shipping', 'ADDED'=>'Added to Shipment', 'SHIPPED'=>'Shipped', 'RECEIVED'=>'Received at Branch', 'DAMAGED'=>'Received at Branch (damaged)', 'MISSING'=>'Missing on arrival', 'OTHER'=>'Discrepancy on arrival'];
    $wbs = [];
    foreach ($rows as $r) if ($r['waybill'] !== '') $wbs[$r['waybill']] = ['no'=>$r['waybill'], 'id'=>$r['waybillId']];
    return ['state'=>$i['state'], 'label'=>$labels[$i['state']] ?? $i['state'], 'active'=>in_array($i['state'], DSH_ACTIVE, true), 'moved'=>$i['moved'],
        'waybill'=>$i['waybill'], 'waybillId'=>$i['waybillId'], 'dest'=>$i['destName'], 'origin'=>$i['originName'], 'liaison'=>$i['liaison'], 'taggedBy'=>$i['taggedBy'],
        'taggedOffice'=>$i['taggedOffice'], 'note'=>$i['resultNote'], 'itemId'=>$i['id'], 'waybills'=>array_values($wbs),
        'canUntag'=>$i['state'] === 'FOR_SHIPPING' && (dmr_matches($i['taggedOffice'], $ctx) || $i['liaisonId'] === (string)$ctx['id'] || $ctx['admin'])];
}
