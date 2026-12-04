<?php
/* PGR-WORKSPACE v3.36 — Document transfers. The holder passes a document to a co-worker in the same department;
   the co-worker accepts it. Pending transfers live in the OG database (dbo.OGD_Transfers, database/023). DMTS is
   written only on accept: one new route line with the new holder's name, the same rows DMTS already writes for a receipt. */

const DMT_STATUS_PENDING = 'PENDING', DMT_STATUS_ACCEPTED = 'ACCEPTED', DMT_STATUS_CANCELLED = 'CANCELLED';

/** Creates the OG table when missing. false = it is missing and could not be created (023 not run, no CREATE right). */
function dmt_ensure(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $have = og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.OGD_Transfers', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ok");
        if ((int)($have['ok'] ?? 0) === 1) return $ok = true;
        foreach (dmt_ddl() as $sql) og_exec($sql);
        return $ok = true;
    } catch (Throwable $e) { error_log('OG DMTS transfers table: '.$e->getMessage()); return $ok = false; }
}
/** The same statements as database/023_og_dmts_transfers.sql (idempotent). */
function dmt_ddl(): array {
    return [
        "IF OBJECT_ID(N'dbo.OGD_Transfers', N'U') IS NULL CREATE TABLE dbo.OGD_Transfers (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGD_Transfers PRIMARY KEY,
            Kind nvarchar(20) NOT NULL, DocId int NOT NULL, TrackingNumber nvarchar(100) NOT NULL, FromId nvarchar(100) NOT NULL,
            FromName nvarchar(300) NOT NULL CONSTRAINT DF_OGD_Transfers_FromName DEFAULT (N''), ToId nvarchar(100) NOT NULL,
            ToName nvarchar(300) NOT NULL CONSTRAINT DF_OGD_Transfers_ToName DEFAULT (N''),
            Status nvarchar(12) NOT NULL CONSTRAINT DF_OGD_Transfers_Status DEFAULT (N'PENDING'),
            Note nvarchar(400) NOT NULL CONSTRAINT DF_OGD_Transfers_Note DEFAULT (N''),
            CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGD_Transfers_CreatedAt DEFAULT (SYSDATETIME()), DecidedAt datetime2(0) NULL)",
        "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGD_Transfers_To' AND object_id = OBJECT_ID(N'dbo.OGD_Transfers')) CREATE INDEX IX_OGD_Transfers_To ON dbo.OGD_Transfers (ToId, Status)",
        "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGD_Transfers_From' AND object_id = OBJECT_ID(N'dbo.OGD_Transfers')) CREATE INDEX IX_OGD_Transfers_From ON dbo.OGD_Transfers (FromId, Status)",
        "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGD_Transfers_Doc' AND object_id = OBJECT_ID(N'dbo.OGD_Transfers')) CREATE INDEX IX_OGD_Transfers_Doc ON dbo.OGD_Transfers (Kind, DocId, Status)",
    ];
}
function dmt_need(): void {
    if (!dmt_ensure()) og_fail('Transfers are not set up on the OG database yet. Ask IT to run database/023_og_dmts_transfers.sql.', 503);
}
/** The My Documents / My Actions lists that show transfers. */
function dmt_handles(string $area, string $tab): bool {
    return ($area === 'my' && $tab === 'transferred') || ($area === 'act' && in_array($tab, ['incoming', 'transferred'], true));
}

/** Users in the same department as the caller (sub-office users are separate), excluding the caller. */
function dmt_coworkers(array $ctx): array {
    [$users, $uP] = dmd_office_users_sql($ctx);
    return array_map(fn($r) => ['id'=>(string)$r['id'], 'name'=>(string)$r['name']],
        dmts_all("SELECT TOP (300) CAST(u.id AS nvarchar(100)) AS id, u.full_name AS name FROM users u
            WHERE u.is_active=1 AND CAST(u.id AS nvarchar(100))<>? AND CAST(u.id AS nvarchar(100)) IN ($users) ORDER BY u.full_name",
            array_merge([(string)$ctx['id']], $uP)));
}
function dmt_coworker(array $ctx, string $id): ?array {
    foreach (dmt_coworkers($ctx) as $c) if ($c['id'] === $id) return $c;
    return null;
}

/** Step 1: the holder transfers a document to a co-worker. Writes only the OG row (PENDING). */
/** v3.53: the checks every transfer needs (also used one code at a time by Scan Document). Returns the DMTS document row; fails with a message. */
function dmt_check(array $ctx, string $code): array {
    $f = dmr_find($code);
    if (!$f) og_fail('No DMTS document has that tracking number.', 404);
    if ($why = dmts_ship_guard(dmts_db(), $f['kind'], (int)$f['id'])) og_fail($why, 409);   // v4.6.3: first, so a shipped document is not called "in another office"
    $code = trim($code);
    $h = dmd_holder($f['kind'], $code);
    if (!$h) og_fail('This document is not in our office now (it is in transit or in another office), so it cannot be transferred.', 409);
    if ((string)$h['holder_id'] !== (string)$ctx['id']) og_fail('Only the person holding this document can transfer it.', 409);
    if (og_one("SELECT TOP (1) Id FROM dbo.OGD_Transfers WHERE Kind=? AND DocId=? AND Status=?", [$f['kind'], (int)$f['id'], DMT_STATUS_PENDING]))
        og_fail('This document already has a pending transfer. Cancel it first.', 409);
    return $f;
}

/** v3.53: Scan Document · Transfer. Same rules as one transfer, many codes, one co-worker. Each code succeeds or fails on its own. */
function dmt_batch(array $ctx, string $toId, array $codes): array {
    dmt_need();
    $to = dmt_coworker($ctx, $toId);
    if (!$to) og_fail('Choose a co-worker in the same department.', 409);
    $codes = array_slice(array_values(array_unique(array_filter(array_map(fn($c) => strtoupper(trim((string)$c)), $codes)))), 0, 100);
    if (!$codes) og_fail('Scan at least one document first.', 400);
    $done = []; $failed = [];
    foreach ($codes as $code) {
        try { dmt_create($ctx, $code, $toId); $done[] = ['code'=>$code, 'message'=>'Transferred to '.$to['name'].'.']; }
        catch (OgError $e) { $failed[] = ['code'=>$code, 'message'=>$e->getMessage()]; }
        catch (DmtsError $e) { $failed[] = ['code'=>$code, 'message'=>$e->getMessage()]; }
    }
    return ['done'=>$done, 'failed'=>$failed, 'to'=>$to['name']];
}

function dmt_create(array $ctx, string $code, string $toId): array {
    dmt_need();
    $f = dmt_check($ctx, $code);
    $code = trim($code);
    $to = dmt_coworker($ctx, $toId);
    if (!$to) og_fail('Choose a co-worker in the same department.', 409);
    $row = og_one("INSERT dbo.OGD_Transfers (Kind, DocId, TrackingNumber, FromId, FromName, ToId, ToName)
        OUTPUT inserted.Id AS id VALUES (?, ?, ?, ?, ?, ?, ?)",
        [$f['kind'], (int)$f['id'], mb_substr($code, 0, 100), (string)$ctx['id'], mb_substr((string)$ctx['name'], 0, 300), $to['id'], mb_substr($to['name'], 0, 300)]);
    return ['code'=>$code, 'transferId'=>(int)($row['id'] ?? 0), 'to'=>$to['name']];
}

/** The sender cancels a transfer that nobody has accepted yet. */
function dmt_cancel(array $ctx, int $id): array {
    dmt_need();
    $row = og_one("UPDATE dbo.OGD_Transfers SET Status=?, Note=?, DecidedAt=SYSDATETIME() OUTPUT inserted.TrackingNumber AS code
        WHERE Id=? AND FromId=? AND Status=?", [DMT_STATUS_CANCELLED, 'Cancelled by the sender.', $id, (string)$ctx['id'], DMT_STATUS_PENDING]);
    if (!$row) og_fail('This transfer cannot be cancelled. It may already be accepted or cancelled.', 409);
    return ['code'=>(string)$row['code']];
}

/** Step 2: the co-worker accepts. Writes one new route line in DMTS, so the new person is the holder. */
function dmt_accept(array $ctx, int $id): array {
    dmt_need();
    $t = og_one("SELECT TOP (1) Id, Kind, DocId, TrackingNumber, FromId, FromName, ToId, Status FROM dbo.OGD_Transfers WHERE Id=?", [$id]);
    if (!$t || (string)$t['ToId'] !== (string)$ctx['id']) og_fail('This transfer is not addressed to you.', 404);
    if ($t['Status'] !== DMT_STATUS_PENDING) og_fail('This transfer is already '.strtolower((string)$t['Status']).'.', 409);
    $code = (string)$t['TrackingNumber'];
    $h = dmd_holder((string)$t['Kind'], $code);
    if ($h && (string)$h['holder_id'] === (string)$ctx['id']) {   // already done (an earlier try wrote DMTS but not OG)
        og_exec("UPDATE dbo.OGD_Transfers SET Status=?, DecidedAt=SYSDATETIME() WHERE Id=?", [DMT_STATUS_ACCEPTED, $id]);
        return ['code'=>$code, 'accepted'=>true];
    }
    if (!$h || (string)$h['holder_id'] !== (string)$t['FromId']) {
        og_exec("UPDATE dbo.OGD_Transfers SET Status=?, Note=?, DecidedAt=SYSDATETIME() WHERE Id=?", [DMT_STATUS_CANCELLED, 'The document is no longer with the sender.', $id]);
        og_fail('This document is no longer with '.$t['FromName'].', so the transfer was cancelled.', 409);
    }
    $from = (string)$t['FromName'];
    dmts_tx(function () use ($ctx, $t, $from) {
        if ($t['Kind'] === 'ticket') {
            // close the sender's open receipt line, then add the new holder's line (as DMTS does on a receipt)
            dmts_query("UPDATE ticket_history SET out_time=GETDATE(), duration_minutes=DATEDIFF(minute, entered_at, GETDATE()) WHERE ticket_id=? AND action='IN' AND out_time IS NULL", [(int)$t['DocId']]);
            dmts_query("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, entered_at, remarks) VALUES (?, ?, 'IN', ?, ?, GETDATE(), ?)",
                [(int)$t['DocId'], $ctx['display'], $ctx['id'], $ctx['name'], 'Transferred from '.$from.' to '.$ctx['name'].' (accepted)']);
        } else {
            dmts_query("INSERT INTO office_documents_history (doc_id, office_ab, action, entered_by, entered_at, remarks) VALUES (?, ?, 'RECEIVE', ?, GETDATE(), ?)",
                [(int)$t['DocId'], $ctx['display'], $ctx['id'], 'Transferred from '.$from.' to '.$ctx['name'].' (accepted)']);
        }
    });
    og_exec("UPDATE dbo.OGD_Transfers SET Status=?, DecidedAt=SYSDATETIME() WHERE Id=?", [DMT_STATUS_ACCEPTED, $id]);
    return ['code'=>$code, 'accepted'=>true];
}

/** Rows for the transfer lists. Documents come from DMTS by id; transfer state comes from OG. */
function dmt_list(array $ctx, string $area, string $tab, string $filter, int $page, int $size, bool $countOnly): array {
    dmt_need();
    $me = (string)$ctx['id'];
    if ($tab === 'incoming') { $w = " WHERE ToId=? AND Status=?"; $p = [$me, DMT_STATUS_PENDING]; }
    else {
        $w = " WHERE FromId=?"; $p = [$me];
        if ($filter === 'accepted') { $w .= " AND Status=?"; $p[] = DMT_STATUS_ACCEPTED; }
        elseif ($filter === 'pending') { $w .= " AND Status=?"; $p[] = DMT_STATUS_PENDING; }
    }
    $total = (int)(og_one("SELECT COUNT(*) AS n FROM dbo.OGD_Transfers$w", $p)['n'] ?? 0);
    if ($countOnly) return ['rows'=>[], 'total'=>$total, 'page'=>1, 'pageSize'=>$size, 'more'=>false];
    $t = og_all("SELECT Id, Kind, DocId, TrackingNumber, FromId, FromName, ToId, ToName, Status, Note, CreatedAt, DecidedAt
        FROM dbo.OGD_Transfers$w ORDER BY CreatedAt DESC, Id DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", array_merge($p, [($page - 1) * $size, $size]));
    return ['rows'=>dmt_rows($t, $tab), 'total'=>$total, 'page'=>$page, 'pageSize'=>$size, 'more'=>$page * $size < $total];
}
function dmt_iso(mixed $v): string { return $v instanceof DateTimeInterface ? $v->format('Y-m-d H:i:s') : substr((string)$v, 0, 19); }
function dmt_rows(array $transfers, string $tab): array {
    $ids = ['ticket'=>[], 'office_document'=>[]];
    foreach ($transfers as $t) $ids[(string)$t['Kind']][] = (int)$t['DocId'];
    $docs = [];
    if ($ids['ticket']) foreach (dmts_all('SELECT id, tracking_number, CAST(transaction_type AS nvarchar(200)) AS type, CAST(payee AS nvarchar(300)) AS payee,
            LEFT(CAST(purpose AS nvarchar(max)),300) AS purpose, CAST(amount AS decimal(18,2)) AS amount, current_office, current_status,
            CAST(CASE WHEN ISNULL(completed,0)=1 THEN 1 ELSE 0 END AS int) AS completed FROM tickets WHERE id IN ('.implode(',', array_fill(0, count($ids['ticket']), '?')).')', $ids['ticket']) as $r)
        $docs['ticket'][(int)$r['id']] = $r;
    if ($ids['office_document']) foreach (dmts_all("SELECT id, tracking_number, CAST(COALESCE(NULLIF(document_type,''),'Other Document') AS nvarchar(200)) AS type,
            CAST(COALESCE(NULLIF(contact_person,''), created_by_name) AS nvarchar(300)) AS payee,
            LEFT(COALESCE(NULLIF(CAST(document_title AS nvarchar(max)),''), NULLIF(CAST(description AS nvarchar(max)),''), 'Other Document'),300) AS purpose,
            NULL AS amount, current_office, status AS current_status, CAST(CASE WHEN status IN ('COMPLETE','COMPLETED') THEN 1 ELSE 0 END AS int) AS completed
            FROM office_documents WHERE id IN (".implode(',', array_fill(0, count($ids['office_document']), '?')).')', $ids['office_document']) as $r)
        $docs['office_document'][(int)$r['id']] = $r;
    $out = [];
    foreach ($transfers as $t) {
        $kind = (string)$t['Kind']; $d = $docs[$kind][(int)$t['DocId']] ?? null;
        $status = (string)$t['Status'];
        $line = match (true) {
            $tab === 'incoming' => 'From '.$t['FromName'].' · waiting for you to accept',
            $status === DMT_STATUS_PENDING => 'Transferred to '.$t['ToName'].' · waiting for acceptance',
            $status === DMT_STATUS_ACCEPTED => 'Accepted by '.$t['ToName'],
            default => 'Transfer to '.$t['ToName'].' cancelled',
        };
        $out[] = [
            'kind'=>$kind, 'id'=>(int)$t['DocId'], 'code'=>(string)$t['TrackingNumber'],
            'type'=>$d ? (string)$d['type'] : '—', 'payee'=>$d ? (string)$d['payee'] : '', 'purpose'=>$d ? (string)$d['purpose'] : '',
            'amount'=>$d && $d['amount'] !== null ? (float)$d['amount'] : null,
            'office'=>$d ? (string)$d['current_office'] : '', 'status'=>$d ? (string)$d['current_status'] : 'UNAVAILABLE',
            'dest'=>'', 'from'=>'', 'completed'=>$d ? (int)$d['completed'] : 0, 'at'=>dmt_iso($t['CreatedAt']), 'restricted'=>false, 'warn'=>'', 'move'=>$line,
            'transfer'=>['id'=>(int)$t['Id'], 'status'=>$status, 'fromId'=>(string)$t['FromId'], 'from'=>(string)$t['FromName'],
                'toId'=>(string)$t['ToId'], 'to'=>(string)$t['ToName'], 'at'=>dmt_iso($t['CreatedAt']), 'decided'=>$t['DecidedAt'] ? dmt_iso($t['DecidedAt']) : '', 'note'=>(string)$t['Note']],
        ];
    }
    return $out;
}
/** Sidebar number: transfers waiting for me to accept. */
function dmt_incoming_count(array $ctx): int {
    dmt_need();
    return (int)(og_one("SELECT COUNT(*) AS n FROM dbo.OGD_Transfers WHERE ToId=? AND Status=?", [(string)$ctx['id'], DMT_STATUS_PENDING])['n'] ?? 0);
}
/** Sidebar number on My Documents > Transferred: my transfers still waiting for acceptance. */
function dmt_sent_pending_count(array $ctx): int {
    dmt_need();
    return (int)(og_one("SELECT COUNT(*) AS n FROM dbo.OGD_Transfers WHERE FromId=? AND Status=?", [(string)$ctx['id'], DMT_STATUS_PENDING])['n'] ?? 0);
}
