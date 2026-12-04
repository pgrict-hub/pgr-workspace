<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v3.29 — Documents (DMTS) alerts kept on the OG side: watched documents, "Remind the next office",
 * floating / in-transit alerts and the search rate limit. Nothing here writes to the DMTS database.
 *
 * OG tables (OG database, created on first use; also database/021_og_dmts_watch.sql for DBAs):
 *   OGD_Watch      (UserId, TrackingNumber, Kind, LastRouteId, CreatedAt)  one row per person + document, max 200 per person
 *   OGD_Reminders  (TrackingNumber, DayKey, Destination, SentBy, SentByName, SentAt, Recipients)  one per document per Manila day
 *   OGD_RateLimit  (UserId, Kind, WindowStart, Hits)                         search: 30 per minute per person
 *   OGD_State      (KeyName, At)                                             when dmx_tick last ran each check
 *
 * dmx_tick() runs from notify_tick() on ordinary requests (no scheduled process needed):
 *   - watched documents: every 10 minutes, a 'dm_watch' notification when a watched document is received, released or completed
 *   - floating / in transit: every hour, 'dm_floating' to the releaser and the creator when a document has been released
 *     and not received after 48 WORKING hours (Mon–Fri 08:00–17:00 Asia/Manila, app/dmts_hours.php); once per day after that
 *     (dedupe dm_floating:<code>:<releaseRowId>-<Manila yyyymmdd>), for releases up to DMA_FLOATING_MAX_DAYS old.
 * People are matched DMTS → OG by HRMIS username (the same rule as dmts_account), active OG users with an active DMTS account only.
 */
require_once __DIR__.'/dmts_docs.php';
require_once __DIR__.'/dmts_hours.php';

const DMA_WATCH_MAX = 200;
const DMA_FLOATING_MAX_DAYS = 90;
const DMA_MOVES = ['IN', 'RECEIVE', 'OUT', 'OUTGOING', 'COMPLETE', 'COMPLETED'];

/** Creates the OG tables when missing. false = they are missing and could not be created (021 not run, no CREATE right). */
function dma_ensure(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try {
        $have = og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.OGD_Watch', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.OGD_Reminders', N'U') IS NOT NULL
            AND OBJECT_ID(N'dbo.OGD_RateLimit', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.OGD_State', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ok");
        if ((int)($have['ok'] ?? 0) === 1) return $ok = true;
        foreach (dma_ddl() as $sql) og_exec($sql);
        return $ok = true;
    } catch (Throwable $e) { error_log('OG DMTS alerts tables: '.$e->getMessage()); return $ok = false; }
}
/** The same statements as database/021_og_dmts_watch.sql (idempotent). */
function dma_ddl(): array {
    return [
        "IF OBJECT_ID(N'dbo.OGD_Watch', N'U') IS NULL CREATE TABLE dbo.OGD_Watch (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGD_Watch PRIMARY KEY,
            UserId int NOT NULL, TrackingNumber nvarchar(100) NOT NULL, Kind nvarchar(20) NOT NULL CONSTRAINT DF_OGD_Watch_Kind DEFAULT (N''),
            LastRouteId bigint NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGD_Watch_CreatedAt DEFAULT (SYSUTCDATETIME()),
            CONSTRAINT UQ_OGD_Watch_User_Code UNIQUE (UserId, TrackingNumber))",
        "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'IX_OGD_Watch_Code' AND object_id=OBJECT_ID(N'dbo.OGD_Watch')) CREATE INDEX IX_OGD_Watch_Code ON dbo.OGD_Watch (TrackingNumber)",
        "IF OBJECT_ID(N'dbo.OGD_Reminders', N'U') IS NULL CREATE TABLE dbo.OGD_Reminders (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGD_Reminders PRIMARY KEY,
            TrackingNumber nvarchar(100) NOT NULL, DayKey date NOT NULL, Destination nvarchar(400) NOT NULL CONSTRAINT DF_OGD_Reminders_Dest DEFAULT (N''),
            SentBy int NOT NULL, SentByName nvarchar(250) NOT NULL CONSTRAINT DF_OGD_Reminders_Name DEFAULT (N''),
            SentAt datetime2(0) NOT NULL CONSTRAINT DF_OGD_Reminders_SentAt DEFAULT (SYSUTCDATETIME()), Recipients int NOT NULL CONSTRAINT DF_OGD_Reminders_Rcpt DEFAULT (0),
            CONSTRAINT UQ_OGD_Reminders_Code_Day UNIQUE (TrackingNumber, DayKey))",
        "IF OBJECT_ID(N'dbo.OGD_RateLimit', N'U') IS NULL CREATE TABLE dbo.OGD_RateLimit (UserId int NOT NULL, Kind nvarchar(20) NOT NULL, WindowStart datetime NOT NULL,
            Hits int NOT NULL CONSTRAINT DF_OGD_RateLimit_Hits DEFAULT (0), CONSTRAINT PK_OGD_RateLimit PRIMARY KEY (UserId, Kind, WindowStart))",
        "IF OBJECT_ID(N'dbo.OGD_State', N'U') IS NULL CREATE TABLE dbo.OGD_State (KeyName nvarchar(60) NOT NULL CONSTRAINT PK_OGD_State PRIMARY KEY,
            At datetime2(0) NOT NULL CONSTRAINT DF_OGD_State_At DEFAULT (SYSUTCDATETIME()))",
    ];
}
function dma_need(): void { if (!dma_ensure()) og_fail('The Documents alert tables are missing. Ask IT to run database/021_og_dmts_watch.sql on the OG database.', 503); }
const DMA_TODAY = "CONVERT(date, DATEADD(hour, 8, SYSUTCDATETIME()))";   // the Manila calendar day, from the SQL Server clock

/* ======================================================================= watch */

function dma_doc_key(string $code): array {
    $f = dmr_find($code);
    if (!$f) og_fail('No DMTS document has tracking no. '.mb_substr(trim($code), 0, 60).'.', 404);
    $code = (string)(dmts_one($f['kind'] === 'ticket' ? 'SELECT tracking_number AS c FROM tickets WHERE id=?' : 'SELECT tracking_number AS c FROM office_documents WHERE id=?', [$f['id']])['c'] ?? trim($code));
    return $f + ['code'=>$code];
}
/** The id of the latest route row (receive / release / complete) of one document, or null. */
function dma_last_route_id(string $kind, int $id): ?int {
    $acts = "'".implode("','", DMA_MOVES)."'";
    $r = $kind === 'ticket'
        ? dmts_one("SELECT TOP 1 id FROM ticket_history WHERE ticket_id=? AND action IN ($acts) ORDER BY entered_at DESC, id DESC", [$id])
        : dmts_one("SELECT TOP 1 id FROM office_documents_history WHERE doc_id=? AND action IN ($acts) ORDER BY entered_at DESC, id DESC", [$id]);
    return $r ? (int)$r['id'] : null;
}
function dma_watch(array $ctx, string $code): array {
    dma_need();
    $f = dma_doc_key($code);
    $uid = (int)$ctx['ogUserId'];
    $last = dma_last_route_id($f['kind'], $f['id']);
    $row = og_one('INSERT dbo.OGD_Watch(UserId, TrackingNumber, Kind, LastRouteId) OUTPUT inserted.Id AS id SELECT ?, ?, ?, ?
        WHERE NOT EXISTS (SELECT 1 FROM dbo.OGD_Watch WHERE UserId=? AND TrackingNumber=?) AND (SELECT COUNT(*) FROM dbo.OGD_Watch WHERE UserId=?)<?',
        [$uid, $f['code'], $f['kind'], $last, $uid, $f['code'], $uid, DMA_WATCH_MAX]);
    if (!$row && !og_one('SELECT TOP 1 Id FROM dbo.OGD_Watch WHERE UserId=? AND TrackingNumber=?', [$uid, $f['code']]))
        og_fail('You are watching '.DMA_WATCH_MAX.' documents already. Stop watching some first.', 409);
    return ['code'=>$f['code'], 'watched'=>true, 'count'=>dma_watch_count($ctx)];
}
function dma_unwatch(array $ctx, string $code): array {
    dma_need();
    og_exec('DELETE dbo.OGD_Watch WHERE UserId=? AND TrackingNumber=?', [(int)$ctx['ogUserId'], mb_substr(trim($code), 0, 100)]);
    return ['code'=>trim($code), 'watched'=>false, 'count'=>dma_watch_count($ctx)];
}
function dma_watch_count(array $ctx): int {
    if (!dma_ensure()) return 0;
    return (int)(og_one('SELECT COUNT(*) AS n FROM dbo.OGD_Watch WHERE UserId=?', [(int)$ctx['ogUserId']])['n'] ?? 0);
}
/** Watched documents (newest watch first), each read live from DMTS; details follow the privacy rule. */
function dma_watch_list(array $ctx, string $q, int $page, int $size, bool $countOnly = false): array {
    if (!dma_ensure()) return ['rows'=>[], 'total'=>0, 'page'=>1, 'pageSize'=>$size, 'more'=>false];
    $uid = (int)$ctx['ogUserId'];
    $q = mb_substr(trim($q), 0, 100);
    $w = $q !== '' ? ' AND TrackingNumber LIKE ?' : ''; $wp = $q !== '' ? [og_like($q)] : [];
    $total = (int)(og_one("SELECT COUNT(*) AS n FROM dbo.OGD_Watch WHERE UserId=?$w", array_merge([$uid], $wp))['n'] ?? 0);
    if ($countOnly || !$total) return ['rows'=>[], 'total'=>$total, 'page'=>$page, 'pageSize'=>$size, 'more'=>false];
    $list = og_all("SELECT TrackingNumber, CreatedAt FROM dbo.OGD_Watch WHERE UserId=?$w ORDER BY CreatedAt DESC, Id DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY",
        array_merge([$uid], $wp, [($page - 1) * $size, $size]));
    $codes = array_map(fn($r) => (string)$r['TrackingNumber'], $list);
    $byCode = [];
    if ($codes) {
        $marks = implode(',', array_fill(0, count($codes), '?'));
        $lr = "action IN ('CREATE','CREATED','IN','RECEIVE','OUT','OUTGOING','COMPLETE','COMPLETED')";
        $rows = dmts_all("SELECT ".dmr_cols_ticket('COALESCE(lr.entered_at, t.created_at)', 'NULL', 't.destination_office').", DATEDIFF(minute, COALESCE(lr.entered_at, t.created_at), GETDATE()) AS since_minutes FROM tickets t
                OUTER APPLY (SELECT TOP 1 h.entered_at FROM ticket_history h WHERE h.ticket_id=t.id AND h.$lr ORDER BY h.entered_at DESC, h.id DESC) lr
                WHERE t.is_active=1 AND t.tracking_number IN ($marks)
            UNION ALL
            SELECT ".dmr_cols_other('COALESCE(lr.entered_at, od.created_at)', 'NULL', "CASE WHEN od.status='IN_TRANSIT' THEN lo.destination_office END").", DATEDIFF(minute, COALESCE(lr.entered_at, od.created_at), GETDATE()) FROM office_documents od
                OUTER APPLY (SELECT TOP 1 h.entered_at FROM office_documents_history h WHERE h.doc_id=od.id AND h.$lr ORDER BY h.entered_at DESC, h.id DESC) lr
                OUTER APPLY (SELECT TOP 1 h.destination_office FROM office_documents_history h WHERE h.doc_id=od.id AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC) lo
                WHERE od.status<>'DELETED' AND od.tracking_number IN ($marks)", array_merge($codes, $codes));
        foreach ($rows as $r) { $k = strtoupper((string)$r['code']); if (!isset($byCode[$k]) || $r['kind'] === 'office_document') $byCode[$k] = $r; }
    }
    $out = []; $missing = [];
    foreach ($list as $w) {
        $r = $byCode[strtoupper((string)$w['TrackingNumber'])] ?? null;
        if (!$r) { $missing[] = ['kind'=>'missing', 'id'=>0, 'code'=>(string)$w['TrackingNumber'], 'type'=>'', 'payee'=>'', 'purpose'=>'', 'amount'=>null, 'office'=>'', 'status'=>'NOT FOUND',
            'dest'=>'', 'from'=>'', 'createdAt'=>null, 'at'=>null, 'completed'=>false, 'watched'=>true, 'move'=>'', 'warn'=>'', 'restricted'=>true]; $out[] = null; continue; }
        $x = dmd_row($r); $x['sinceMinutes'] = $r['since_minutes'] === null ? null : max(0, (int)$r['since_minutes']); $x['watched'] = true;
        $out[] = $x;
    }
    $found = dmd_decorate($ctx, array_values(array_filter($out)), true);
    $rows = []; $i = 0; $m = 0;
    foreach ($out as $x) $rows[] = $x === null ? $missing[$m++] : $found[$i++];
    return ['rows'=>$rows, 'total'=>$total, 'page'=>$page, 'pageSize'=>$size, 'more'=>$page * $size < $total];
}
function dma_is_watched(array $ctx, string $code): bool {
    if (!dma_ensure()) return false;
    return (bool)og_one('SELECT TOP 1 Id FROM dbo.OGD_Watch WHERE UserId=? AND TrackingNumber=?', [(int)$ctx['ogUserId'], $code]);
}

/* ======================================================================= remind the next office */

/** Today's reminder for a document, if one was sent: ['by'=>name, 'at'=>UTC]. */
function dma_reminder_today(string $code): ?array {
    if (!dma_ensure()) return null;
    $r = og_one('SELECT TOP 1 SentByName, SentAt, Destination, Recipients FROM dbo.OGD_Reminders WHERE TrackingNumber=? AND DayKey='.DMA_TODAY, [$code]);
    return $r ? ['by'=>(string)$r['SentByName'], 'at'=>substr((string)$r['SentAt'], 0, 19), 'utc'=>true, 'to'=>(string)$r['Destination'], 'people'=>(int)$r['Recipients']] : null;
}
/** Watch star, today's reminder and whether "Remind <office>" is available — added to a tracked document. */
function dma_doc_extras(array $ctx, array $doc, ?array $move): array {
    $doc['watched'] = false; $doc['reminder'] = null; $doc['can']['remind'] = false; $doc['remindTo'] = ''; $doc['remindWhy'] = '';
    try {
        $doc['watched'] = dma_is_watched($ctx, $doc['code']);
        $doc['reminder'] = dma_reminder_today($doc['code']);
    } catch (Throwable $e) { error_log('OG DMTS doc extras: '.$e->getMessage()); }
    $status = strtoupper((string)$doc['status']);
    $ours = $move && ($move['mine'] || dmr_matches($move['from'], $ctx));
    if ($status === 'FLOATING') $doc['remindWhy'] = $ours ? 'Floating — there is no destination office to remind.' : '';
    elseif ($status === 'IN_TRANSIT' && $ours && trim((string)$doc['dest']) !== '' && empty($doc['done'])) {
        $doc['remindTo'] = (string)$doc['dest'];
        if ($doc['reminder']) $doc['remindWhy'] = 'Reminder sent today by '.$doc['reminder']['by'].'.';
        else $doc['can']['remind'] = true;
    }
    return $doc;
}
/** DMTS user ids → usernames → active OG user ids (HRMIS username, as dmts_account matches them). Returns [dmtsId => ogUserId]. */
function dma_og_ids_for_dmts(array $dmtsIds): array {
    $dmtsIds = array_values(array_unique(array_filter(array_map('strval', $dmtsIds), fn($v) => $v !== '')));
    if (!$dmtsIds) return [];
    $byName = [];
    foreach (array_chunk($dmtsIds, 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        foreach (dmts_all("SELECT CAST(id AS nvarchar(100)) AS id, username FROM users WHERE is_active=1 AND CAST(id AS nvarchar(100)) IN ($marks)", $chunk) as $u)
            if (trim((string)$u['username']) !== '') $byName[mb_strtolower(trim((string)$u['username']))][] = (string)$u['id'];
    }
    $out = [];
    foreach (array_chunk(array_keys($byName), 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        foreach (og_all("SELECT id, username FROM dbo.og_users WHERE status=N'active' AND login_allowed=1 AND username IN ($marks)", $chunk) as $o)
            foreach ($byName[mb_strtolower(trim((string)$o['username']))] ?? [] as $did) $out[$did] = (int)$o['id'];
    }
    return $out;
}
/** Active DMTS accounts of the office a document was sent to (DMTS stores the destination as a name or code). Returns DMTS user ids. */
function dma_office_dmts_users(string $dest): array {
    $dest = trim($dest);
    if ($dest === '') return [];
    $sub = null; $main = null;
    if (preg_match('/^(.+?)\s*\((?:Sub Office|SUB)\)$/i', $dest, $m)) {
        $s = dmts_one('SELECT TOP 1 office_ab FROM sub_offices WHERE is_active=1 AND (office_ab=? OR office_name=? OR office_name=?)', [trim($m[1]), trim($m[1]), $dest]);
        $sub = $s ? strtoupper(trim((string)$s['office_ab'])) : strtoupper(trim($m[1]));
    } else {
        foreach (dmr_main_offices() as $o) if (strcasecmp(trim((string)$o['ab']), $dest) === 0 || strcasecmp(trim((string)$o['name']), $dest) === 0) { $main = strtoupper(trim((string)$o['ab'])); break; }
        if ($main === null) {
            try { $s = dmts_one('SELECT TOP 1 office_ab FROM sub_offices WHERE is_active=1 AND (office_ab=? OR office_name=?)', [$dest, $dest]); } catch (DmtsError) { $s = null; }
            if ($s) $sub = strtoupper(trim((string)$s['office_ab'])); else $main = strtoupper($dest);
        }
    }
    $rows = $sub !== null
        ? dmts_all("SELECT CAST(u.id AS nvarchar(100)) AS id FROM user_sub_office_settings s JOIN users u ON u.id=s.user_id WHERE s.has_sub_office=1 AND UPPER(LTRIM(RTRIM(s.sub_office_ab)))=? AND u.is_active=1", [$sub])
        : dmts_all("SELECT CAST(u.id AS nvarchar(100)) AS id FROM users u LEFT JOIN user_sub_office_settings s ON s.user_id=u.id
            WHERE u.is_active=1 AND UPPER(LTRIM(RTRIM(u.office_ab)))=? AND NOT (ISNULL(s.has_sub_office,0)=1 AND ISNULL(s.sub_office_ab,'')<>'')", [$main]);
    return array_column($rows, 'id');
}
/**
 * "Remind <office>": for a document I or my office released that is in transit (not floating), notify the OG users of the
 * destination office who have a DMTS account there. Once per document per day (unique row in OGD_Reminders). No DMTS write.
 */
function dma_remind(array $ctx, string $code): array {
    dma_need();
    $f = dma_doc_key($code); $code = $f['code'];
    $off = dmr_hist_office('h');
    $doc = $f['kind'] === 'ticket'
        ? dmts_one("SELECT d.current_status AS status, ISNULL(d.completed,0) AS completed, CAST(o.destination_office AS nvarchar(400)) AS dest, CAST(o.entered_by AS nvarchar(100)) AS by_id, CAST(o.office AS nvarchar(400)) AS office, o.id AS out_id
            FROM tickets d OUTER APPLY (SELECT TOP 1 h.id, h.destination_office, h.entered_by, $off AS office FROM ticket_history h WHERE h.ticket_id=d.id AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC) o WHERE d.id=?", [$f['id']])
        : dmts_one("SELECT d.status AS status, 0 AS completed, CAST(o.destination_office AS nvarchar(400)) AS dest, CAST(o.entered_by AS nvarchar(100)) AS by_id, CAST(o.office AS nvarchar(400)) AS office, o.id AS out_id
            FROM office_documents d OUTER APPLY (SELECT TOP 1 h.id, h.destination_office, h.entered_by, $off AS office FROM office_documents_history h WHERE h.doc_id=d.id AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC) o WHERE d.id=?", [$f['id']]);
    $status = strtoupper((string)($doc['status'] ?? ''));
    if (!$doc || !$doc['out_id']) og_fail('This document has not been released yet.', 409);
    if ($status === 'FLOATING') og_fail('This document is floating — it has no destination office to remind.', 409);
    if ($status !== 'IN_TRANSIT' || (int)$doc['completed'] === 1) og_fail('This document is no longer in transit — an office has received it.', 409);
    if ((string)$doc['by_id'] !== (string)$ctx['id'] && !dmr_matches((string)$doc['office'], $ctx)) og_fail('Only the person or office that released this document can send a reminder.', 403);
    $dest = trim((string)$doc['dest']);
    if ($dest === '') og_fail('This release has no destination office.', 409);
    $map = dma_og_ids_for_dmts(dma_office_dmts_users($dest));
    unset($map[(string)$ctx['id']]);
    $ids = array_values(array_unique(array_filter($map, fn($v) => $v !== (int)$ctx['ogUserId'])));
    if (!$ids) og_fail('Nobody in '.$dest.' uses PGR-WORKSPACE with a DMTS account yet. Call or message them in DMTS instead.', 409);
    $sentBy = $ctx['ogName'] !== '' ? $ctx['ogName'] : $ctx['name'];
    $row = og_one('INSERT dbo.OGD_Reminders(TrackingNumber, DayKey, Destination, SentBy, SentByName, Recipients) OUTPUT inserted.Id AS id
        SELECT ?, '.DMA_TODAY.', ?, ?, ?, 0 WHERE NOT EXISTS (SELECT 1 FROM dbo.OGD_Reminders WHERE TrackingNumber=? AND DayKey='.DMA_TODAY.')',
        [$code, mb_substr($dest, 0, 400), (int)$ctx['ogUserId'], mb_substr($sentBy, 0, 250), $code]);
    if (!$row) { $r = dma_reminder_today($code); og_fail('A reminder was already sent today'.($r ? ' by '.$r['by'] : '').'. You can remind again tomorrow.', 409); }
    require_once __DIR__.'/notify.php';
    $made = notify_event('dm_remind', [['users', $ids]], null, notify_route('dm/'.$code, 'r-'.(int)$doc['out_id']), (int)$ctx['ogUserId'], 'dm_remind:'.$code.':'.gmdate('Ymd', time() + 8 * 3600));
    if ($made < 1) {
        og_exec('DELETE dbo.OGD_Reminders WHERE Id=?', [(int)$row['id']]);
        og_fail('Nobody in '.$dest.' could be notified (notifications are off for them, or not set up on this server).', 409);
    }
    og_exec('UPDATE dbo.OGD_Reminders SET Recipients=? WHERE Id=?', [$made, (int)$row['id']]);
    try { og_audit((int)$ctx['ogUserId'], null, 'dmts_remind', null, ['code'=>$code, 'to'=>$dest, 'people'=>$made]); } catch (Throwable) {}
    return ['code'=>$code, 'to'=>$dest, 'people'=>$made, 'reminder'=>dma_reminder_today($code), 'message'=>'Reminder sent to '.$made.' '.($made === 1 ? 'person' : 'people').' in '.$dest.'.'];
}

/* ======================================================================= time-based checks (called by notify_tick) */

/** true once per $minutes for $key across all requests (atomic claim on the SQL Server clock). */
function dma_claim(string $key, int $minutes): bool {
    try { og_exec('INSERT dbo.OGD_State(KeyName, At) SELECT ?, DATEADD(year, -1, SYSUTCDATETIME()) WHERE NOT EXISTS (SELECT 1 FROM dbo.OGD_State WHERE KeyName=?)', [$key, $key]); }
    catch (Throwable) { /* another request inserted it first */ }
    return (bool)og_one('UPDATE dbo.OGD_State SET At=SYSUTCDATETIME() OUTPUT inserted.KeyName AS k WHERE KeyName=? AND At < DATEADD(minute, ?, SYSUTCDATETIME())', [$key, -$minutes]);
}
function dmx_tick(): void {
    try {
        if (!dmts_enabled() || !dma_ensure()) return;
        if (dma_claim('dmx_watch', 10)) { try { dma_tick_watch(); } catch (Throwable $e) { error_log('OG DMTS watch tick: '.$e->getMessage()); } }
        if (dma_claim('dmx_floating', 60)) { try { dma_tick_floating(); } catch (Throwable $e) { error_log('OG DMTS floating tick: '.$e->getMessage()); } }
    } catch (Throwable $e) { error_log('OG dmx_tick: '.$e->getMessage()); }
}
/**
 * Released and not received after 48 WORKING hours (app/dmts_hours.php): releaser and creator. Once per Manila day while it
 * stays so (dedupe dm_floating:<code>:<releaseRowId>-<yyyymmdd>). One DMTS query picks releases at least 48 CALENDAR hours
 * old (working time can never be longer than calendar time, so this is a safe pre-filter); PHP counts the working minutes.
 */
function dma_tick_floating(): void {
    require_once __DIR__.'/notify.php';
    $out = "SELECT TOP 1 h.id, h.entered_by, h.entered_at FROM %s h WHERE h.%s=%s AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC";
    $rows = dmts_all("SELECT TOP (500) x.kind, x.code, x.creator, x.out_id, x.releaser, x.released_at FROM (
            SELECT CAST('ticket' AS nvarchar(20)) AS kind, t.tracking_number AS code, CAST(t.created_by AS nvarchar(100)) AS creator, o.id AS out_id,
                CAST(o.entered_by AS nvarchar(100)) AS releaser, o.entered_at AS released_at, DATEDIFF(minute, o.entered_at, GETDATE()) AS mins
            FROM tickets t CROSS APPLY (".sprintf($out, 'ticket_history', 'ticket_id', 't.id').") o
            WHERE t.current_status IN ('IN_TRANSIT','FLOATING') AND t.is_active=1 AND ISNULL(t.completed,0)=0
            UNION ALL
            SELECT CAST('office_document' AS nvarchar(20)), od.tracking_number, CAST(od.created_by AS nvarchar(100)), o.id,
                CAST(o.entered_by AS nvarchar(100)), o.entered_at, DATEDIFF(minute, o.entered_at, GETDATE())
            FROM office_documents od CROSS APPLY (".sprintf($out, 'office_documents_history', 'doc_id', 'od.id').") o
            WHERE od.status IN ('IN_TRANSIT','FLOATING')
        ) x WHERE x.mins >= ? AND x.mins < ? ORDER BY x.released_at", [DMH_WAIT_MINUTES, DMA_FLOATING_MAX_DAYS * 1440]);
    if (!$rows) return;
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $due = [];
    foreach ($rows as $r) {
        $w = dmh_waiting((string)$r['released_at'], $now);
        if ($w['due']) $due[] = $r + ['working' => $w['minutes']];
    }
    if (!$due) return;
    $day = dmh_day_key($now);
    $map = dma_og_ids_for_dmts(array_merge(array_column($due, 'creator'), array_column($due, 'releaser')));
    foreach ($due as $r) {
        $ids = array_values(array_unique(array_filter([$map[(string)$r['releaser']] ?? 0, $map[(string)$r['creator']] ?? 0])));
        if (!$ids) continue;
        notify_event('dm_floating', [['users', $ids]], null, notify_route('dm/'.$r['code'], 'r-'.(int)$r['out_id']), null, 'dm_floating:'.$r['code'].':'.(int)$r['out_id'].'-'.$day);
    }
}
/** Watched documents: one notification per new route row (received / released / completed), not for the watcher's own moves. */
function dma_tick_watch(): void {
    $watches = og_all("SELECT TOP (5000) w.Id, w.UserId, w.TrackingNumber, w.LastRouteId, u.username FROM dbo.OGD_Watch w JOIN dbo.og_users u ON u.id=w.UserId
        WHERE u.status=N'active' AND u.login_allowed=1 ORDER BY w.Id");
    if (!$watches) return;
    require_once __DIR__.'/notify.php';
    $codes = array_values(array_unique(array_map(fn($w) => (string)$w['TrackingNumber'], $watches)));
    $acts = "'".implode("','", DMA_MOVES)."'";
    $latest = [];
    foreach (array_chunk($codes, 300) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $rows = dmts_all("SELECT CAST('ticket' AS nvarchar(20)) AS kind, t.tracking_number AS code, l.id AS rid, l.action, CAST(l.entered_by AS nvarchar(100)) AS by_id
                FROM tickets t CROSS APPLY (SELECT TOP 1 h.id, h.action, h.entered_by FROM ticket_history h WHERE h.ticket_id=t.id AND h.action IN ($acts) ORDER BY h.entered_at DESC, h.id DESC) l
                WHERE t.is_active=1 AND t.tracking_number IN ($marks)
            UNION ALL
            SELECT CAST('office_document' AS nvarchar(20)), od.tracking_number, l.id, l.action, CAST(l.entered_by AS nvarchar(100))
                FROM office_documents od CROSS APPLY (SELECT TOP 1 h.id, h.action, h.entered_by FROM office_documents_history h WHERE h.doc_id=od.id AND h.action IN ($acts) ORDER BY h.entered_at DESC, h.id DESC) l
                WHERE od.status<>'DELETED' AND od.tracking_number IN ($marks)", array_merge($chunk, $chunk));
        foreach ($rows as $r) { $k = strtoupper((string)$r['code']); if (!isset($latest[$k]) || $r['kind'] === 'office_document') $latest[$k] = $r; }   // same preference as dmr_find
    }
    // the watcher's own DMTS id (by username), to skip moves they made themselves
    $names = array_values(array_unique(array_filter(array_map(fn($w) => (string)$w['username'], $watches))));
    $dmtsIdOf = [];
    foreach (array_chunk($names, 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        foreach (dmts_all("SELECT CAST(id AS nvarchar(100)) AS id, username FROM users WHERE username IN ($marks)", $chunk) as $u) $dmtsIdOf[mb_strtolower((string)$u['username'])] = (string)$u['id'];
    }
    foreach ($watches as $w) {
        $l = $latest[strtoupper((string)$w['TrackingNumber'])] ?? null;
        if (!$l) continue;
        $old = $w['LastRouteId'] === null ? null : (int)$w['LastRouteId'];
        if ($old === (int)$l['rid']) continue;
        $claimed = og_one('UPDATE dbo.OGD_Watch SET LastRouteId=? OUTPUT inserted.Id AS id WHERE Id=? AND '.($old === null ? 'LastRouteId IS NULL' : 'LastRouteId=?'),
            array_merge([(int)$l['rid'], (int)$w['Id']], $old === null ? [] : [$old]));
        if (!$claimed || $old === null) continue;   // first sighting only records the position
        if (($dmtsIdOf[mb_strtolower((string)$w['username'])] ?? '') === (string)$l['by_id']) continue;
        notify_event('dm_watch', [['users', [(int)$w['UserId']]]], null, notify_route('dm/'.$w['TrackingNumber'], 'r-'.(int)$l['rid']), null, 'dm_watch:'.$w['TrackingNumber'].':'.(int)$l['rid']);
    }
}
