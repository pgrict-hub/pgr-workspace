<?php
declare(strict_types=1);
/*
 * DMTS Insights (v3.29) — read-only analysis of the DMTS trail: turnaround per office and person, documents taking
 * longer than usual, bounced documents, payee view, money in process, a document's journey, the weekly digest for the
 * Governor / Executive Assistant and (office heads only) staff workload. Nothing is written to DMTS.
 *
 * Definitions (agreed with the user):
 *   HOLD     a document is held by an office from its receipt (IN / RECEIVE / CREATE row) until that office's next
 *            release (OUT / OUTGOING / COMPLETE, or a receipt by another office), or now if it is still there.
 *            Person level: the hold counts against the person who RECEIVED it (holder on record); the releaser is
 *            shown separately.
 *   SCOPE    "your office's documents" = documents whose DMTS route (creation, receipt or release rows) includes your
 *            office. Super Admins and DMTS administrators may pick any office or all offices.
 *   PRIVACY  amounts and payees are shown only for documents whose route includes the viewer's office (the same rule
 *            as search); Super Admins and DMTS administrators see all. Enforced in SQL here, never in the browser.
 *
 * OG tables (created on first use; database/022_og_insights.sql for DBAs):
 *   OGI_Cache     heavy aggregates for 10 minutes, keyed by (kind, office, period) — no files, no APCu
 *   OGI_Settings  management list (who sees Today and gets the digest), digest offices, last digest week
 */
require_once __DIR__.'/dmts_route.php';   // dmts_* access helpers and dmr_context() (read-only use)

const DMI_PERIODS = [30, 90, 180, 365];
const DMI_CACHE_SECONDS = 600;
const DMI_BASELINE_DAYS = 180;              // "usual" times and expected paths
const DMI_MIN_SAMPLES = 5;
const DMI_TERMINAL_SQL = "('COMPLETED','COMPLETE','CANCELLED','CANCELED','DELETED')";
const DMI_START_SQL = "('IN','RECEIVE','CREATE','CREATED')";
const DMI_ROUTE_SQL = "('IN','RECEIVE','CREATE','CREATED','OUT','OUTGOING','COMPLETE','COMPLETED')";
const DMI_JOURNEY_SQL = "('IN','RECEIVE','CREATE','CREATED','OUT','OUTGOING','COMPLETE','COMPLETED','SHIPPED')";   // v4.6.3: one document's journey also reads SHIPPED (Ship Document: the office visit ends when the waybill leaves; dmi_hops)
const DMI_DEFAULT_DIGEST_OFFICES = ['OG'];
const DMI_TABS = ['board'=>'Turnaround', 'persons'=>'By person', 'unusual'=>'Longer than usual', 'bounced'=>'Bounced', 'payee'=>'Payee',
    'money'=>'Money in process', 'journey'=>'Journey', 'digest'=>'Weekly digest', 'workload'=>'Staff workload'];

/* ======================================================================= OG tables, settings, cache */

function dmi_ensure(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        og_exec("IF OBJECT_ID(N'dbo.OGI_Cache', N'U') IS NULL
            CREATE TABLE dbo.OGI_Cache (CacheKey nvarchar(200) NOT NULL CONSTRAINT PK_OGI_Cache PRIMARY KEY, Payload nvarchar(max) NOT NULL,
                ExpiresAt datetime2(0) NOT NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGI_Cache_At DEFAULT (SYSUTCDATETIME()))");
        og_exec("IF OBJECT_ID(N'dbo.OGI_Settings', N'U') IS NULL
            CREATE TABLE dbo.OGI_Settings (KeyName nvarchar(60) NOT NULL CONSTRAINT PK_OGI_Settings PRIMARY KEY, Value nvarchar(4000) NOT NULL CONSTRAINT DF_OGI_Settings_Value DEFAULT (N''),
                UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGI_Settings_At DEFAULT (SYSUTCDATETIME()), UpdatedBy int NULL)");
    } catch (Throwable $e) { error_log('OG insights tables: '.$e->getMessage().' — run database/022_og_insights.sql'); }
}
function dmi_setting(string $key, ?string $default = null): ?string {
    try { $r = og_one('SELECT Value FROM dbo.OGI_Settings WHERE KeyName=?', [$key]); }
    catch (Throwable) { dmi_ensure(); try { $r = og_one('SELECT Value FROM dbo.OGI_Settings WHERE KeyName=?', [$key]); } catch (Throwable) { $r = null; } }
    return $r ? (string)$r['Value'] : $default;
}
function dmi_setting_save(string $key, string $value, ?int $by): void {
    dmi_ensure();
    og_exec('UPDATE dbo.OGI_Settings SET Value=?, UpdatedAt=SYSUTCDATETIME(), UpdatedBy=? WHERE KeyName=?', [$value, $by, $key]);
    og_exec('INSERT INTO dbo.OGI_Settings (KeyName, Value, UpdatedBy) SELECT ?, ?, ? WHERE NOT EXISTS (SELECT 1 FROM dbo.OGI_Settings WHERE KeyName=?)', [$key, $value, $by, $key]);
}

/** Cached aggregate (10 minutes by default) in OGI_Cache. A cache problem never blocks the answer. */
function dmi_cached(string $kind, string $office, int $period, callable $make, int $ttl = DMI_CACHE_SECONDS, string $extra = ''): array {
    $key = mb_substr($kind.'|'.mb_strtoupper($office).'|'.$period.($extra !== '' ? '|'.$extra : ''), 0, 200);
    try {
        $r = og_one('SELECT Payload FROM dbo.OGI_Cache WHERE CacheKey=? AND ExpiresAt>SYSUTCDATETIME()', [$key]);
        if ($r) { $c = json_decode((string)$r['Payload'], true); if (is_array($c)) return $c + ['cached'=>true]; }
    } catch (Throwable) { dmi_ensure(); }
    $data = $make() + ['computedAt'=>dmi_now()->format('Y-m-d H:i:s')];
    try {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        og_exec('UPDATE dbo.OGI_Cache SET Payload=?, ExpiresAt=DATEADD(second, ?, SYSUTCDATETIME()), CreatedAt=SYSUTCDATETIME() WHERE CacheKey=?', [$json, $ttl, $key]);
        og_exec('INSERT INTO dbo.OGI_Cache (CacheKey, Payload, ExpiresAt) SELECT ?, ?, DATEADD(second, ?, SYSUTCDATETIME()) WHERE NOT EXISTS (SELECT 1 FROM dbo.OGI_Cache WHERE CacheKey=?)', [$key, $json, $ttl, $key]);
        if (random_int(1, 40) === 1) og_exec('DELETE FROM dbo.OGI_Cache WHERE ExpiresAt<DATEADD(hour, -1, SYSUTCDATETIME())');
    } catch (Throwable $e) { error_log('OG insights cache: '.$e->getMessage()); }
    return $data;
}

function dmi_now(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')); }
function dmi_period(mixed $v): int { $p = (int)$v; return in_array($p, DMI_PERIODS, true) ? $p : 90; }
function dmi_from(int $days): string { return dmi_now()->modify('-'.$days.' days')->format('Y-m-d'); }
function dmi_ts(mixed $v): ?string { return $v ? substr((string)$v, 0, 19) : null; }
function dmi_days(mixed $minutes): float { return $minutes === null ? 0.0 : round(((float)$minutes) / 1440, 1); }
function dmi_marks(array $v): string { return implode(',', array_fill(0, count($v), '?')); }

/* ======================================================================= management list */

/** OG user ids on the management list (default: every active Super Admin when the list was never saved). */
function dmi_management_ids(): array {
    $raw = dmi_setting('management');
    if ($raw === null || trim($raw) === '') {   // v4.0 default: administrators with the Monitoring and insights right
        $sql = pgr_installed() ? "SELECT u.id FROM dbo.og_users u WHERE u.role=N'super_admin' AND u.status=N'active' AND u.login_allowed=1 AND EXISTS (SELECT 1 FROM dbo.PGR_AdminRights r WHERE r.UserId=u.id AND r.RightKey='monitoring')" : 'SELECT id FROM dbo.og_users WHERE 1=0';
        return array_map('intval', array_column(og_all($sql), 'id'));
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)json_decode($raw, true)), fn($i) => $i > 0)));
    return $ids;
}
function dmi_is_management(array $user): bool { return in_array((int)$user['id'], dmi_management_ids(), true); }
function dmi_digest_offices(): array {
    $raw = dmi_setting('digest_offices');
    $list = $raw === null || trim($raw) === '' ? DMI_DEFAULT_DIGEST_OFFICES : array_filter(array_map('trim', explode(',', $raw)));
    return array_values(array_unique(array_map('strtoupper', $list)));
}

/* ======================================================================= who is asking, which documents */

/** The viewer: DMTS context (when the person has a DMTS account), admin rights, management membership. */
function dmi_viewer(array $user, bool $needDmts = true): array {
    $super = pgr_admin_can($user, 'monitoring');   // v4.0: province-wide Insights = Monitoring and insights right
    $ctx = null; $err = '';
    try { $ctx = dmr_context($user); } catch (DmtsError $e) { $err = $e->getMessage(); if (str_contains($err, 'could not be reached')) og_fail($err, 503); }
    if (!$ctx && !$super && $needDmts) og_fail($err ?: 'You need an active DMTS account to open Insights.', 403);
    return ['user'=>$user, 'super'=>$super, 'ctx'=>$ctx, 'admin'=>$super || ($ctx['admin'] ?? false), 'management'=>dmi_is_management($user)];
}
/** Office aliases DMTS may have written for an office abbreviation (main office name, sub-office forms). */
function dmi_office_aliases(string $ab): array {
    $ab = strtoupper(trim($ab));
    $out = [$ab];
    $name = null;
    try { $name = dmr_main_office_name($ab); } catch (Throwable) { $name = null; }
    if ($name) $out[] = mb_strtoupper(trim($name));
    try {
        $s = dmts_one('SELECT office_name FROM sub_offices WHERE office_ab=? AND is_active=1', [$ab]);
        if ($s) { $out[] = $ab.' (SUB OFFICE)'; $out[] = $ab.' (SUB)'; if (trim((string)$s['office_name']) !== '') $out[] = mb_strtoupper(trim((string)$s['office_name'])); }
    } catch (Throwable) {}
    return array_values(array_unique(array_filter($out)));
}
/**
 * The documents a request is about. Non-admins: always their own office. Admins: '' = own office (all when they have
 * no DMTS account), '*' = all offices, or an office abbreviation / name as written in DMTS.
 */
function dmi_scope(array $v, string $office): array {
    $office = trim($office);
    if (!$v['admin'] || $office === '') {
        if (!$v['ctx'] && !$v['admin']) og_fail('You need an active DMTS account to open Insights.', 403);
        if (!$v['ctx']) return ['key'=>'*', 'label'=>'All offices', 'all'=>true, 'aliases'=>[], 'names'=>[]];
        $c = $v['ctx'];
        $aliases = array_values(array_unique(array_map(fn($x) => mb_strtoupper(trim((string)$x)), array_merge($c['aliases'], $c['names']))));
        return ['key'=>$c['display'], 'label'=>$c['officeName'].($c['isSub'] ? ' (Sub Office)' : ''), 'all'=>false, 'aliases'=>$aliases, 'names'=>$c['names'], 'own'=>true];
    }
    if ($office === '*') return ['key'=>'*', 'label'=>'All offices', 'all'=>true, 'aliases'=>[], 'names'=>[]];
    if (!preg_match('/^[\p{L}\p{N} _&().,\'\-]{1,120}$/u', $office)) og_fail('Choose an office from the list.', 422);
    $aliases = dmi_office_aliases($office);
    return ['key'=>mb_strtoupper($office), 'label'=>$office, 'all'=>false, 'aliases'=>$aliases, 'names'=>$aliases];
}
/** [sql, params]: the document's route includes one of the scope's offices. $fk = 'ticket' | 'office_document'. */
function dmi_scope_sql(array $scope, string $kind): array {
    if ($scope['all']) return ['', []];
    $m = dmi_marks($scope['aliases']);
    return $kind === 'ticket'
        ? [" AND EXISTS (SELECT 1 FROM ticket_history sc WHERE sc.ticket_id=t.id AND sc.action IN ".DMI_ROUTE_SQL." AND UPPER(LTRIM(RTRIM(CAST(sc.office_ab AS nvarchar(400))))) IN ($m))", $scope['aliases']]
        : [" AND EXISTS (SELECT 1 FROM office_documents_history sc WHERE sc.doc_id=od.id AND sc.action IN ".DMI_ROUTE_SQL." AND UPPER(LTRIM(RTRIM(CAST(sc.office_ab AS nvarchar(400))))) IN ($m))", $scope['aliases']];
}
/** Privacy for payee/amount lists: route includes the viewer's office, or the viewer created/handled it, or admin. */
function dmi_privacy_sql(array $v, string $kind): array {
    if ($v['admin']) return ['', []];
    $c = $v['ctx'];
    $al = array_values(array_unique(array_map(fn($x) => mb_strtoupper(trim((string)$x)), array_merge($c['aliases'], $c['names']))));
    $m = dmi_marks($al);
    if ($kind === 'ticket') return [" AND (CAST(t.created_by AS nvarchar(100))=? OR UPPER(LTRIM(RTRIM(CAST(t.current_office AS nvarchar(400))))) IN ($m)
        OR EXISTS (SELECT 1 FROM ticket_history pv WHERE pv.ticket_id=t.id AND (CAST(pv.entered_by AS nvarchar(100))=? OR UPPER(LTRIM(RTRIM(CAST(pv.office_ab AS nvarchar(400))))) IN ($m)
            OR UPPER(LTRIM(RTRIM(CAST(pv.destination_office AS nvarchar(400))))) IN ($m))))", array_merge([$c['id']], $al, [$c['id']], $al, $al)];
    return [" AND (CAST(od.created_by AS nvarchar(100))=? OR UPPER(LTRIM(RTRIM(CAST(od.current_office AS nvarchar(400))))) IN ($m)
        OR EXISTS (SELECT 1 FROM office_documents_history pv WHERE pv.doc_id=od.id AND (CAST(pv.entered_by AS nvarchar(100))=? OR UPPER(LTRIM(RTRIM(CAST(pv.office_ab AS nvarchar(400))))) IN ($m)
            OR UPPER(LTRIM(RTRIM(CAST(pv.destination_office AS nvarchar(400))))) IN ($m))))", array_merge([$c['id']], $al, [$c['id']], $al, $al)];
}
/** May the viewer see this one document in full (journey)? Same rule as dmd_may_see in DMTS docs. */
function dmi_may_see(array $v, string $kind, int $id): bool {
    if ($v['admin']) return true;
    if (!$v['ctx']) return false;
    [$w, $p] = dmi_privacy_sql($v, $kind);
    return $kind === 'ticket'
        ? (bool)dmts_one("SELECT TOP (1) 1 AS ok FROM tickets t WHERE t.id=?$w", array_merge([$id], $p))
        : (bool)dmts_one("SELECT TOP (1) 1 AS ok FROM office_documents od WHERE od.id=?$w", array_merge([$id], $p));
}

/* ======================================================================= shared SQL */

function dmi_type_t(): string {
    return "CAST(CASE WHEN t.ticket_type LIKE '%travel%' THEN 'Travel Reimbursement' WHEN t.ticket_type='procurement' THEN 'Purchase Request'
        ELSE COALESCE(NULLIF(LTRIM(RTRIM(CAST(t.transaction_type AS nvarchar(200)))),''),'Ticket') END AS nvarchar(200))";
}
function dmi_type_o(): string { return "CAST(COALESCE(NULLIF(LTRIM(RTRIM(CAST(od.document_type AS nvarchar(200)))),''),'Other Document') AS nvarchar(200))"; }
function dmi_norm(string $col): string { return "UPPER(LTRIM(RTRIM(CAST($col AS nvarchar(400)))))"; }

/**
 * Every hold that STARTED since $from (both kinds), within the scope. Columns: kind, doc_id, code, dtype, amount,
 * payee, office, holder_id, holder, in_at, out_at, releaser, mins, is_open. A receipt that directly follows another
 * receipt/creation at the same office continues that hold (not a new one).
 */
function dmi_holds_sql(array $scope, string $from): array {
    [$ts, $tp] = dmi_scope_sql($scope, 'ticket');
    [$os, $op] = dmi_scope_sql($scope, 'office_document');
    $hOff = dmi_norm('h.office_ab'); $xOff = dmi_norm('x.office_ab');
    $t = dmi_type_t(); $o = dmi_type_o(); $term = DMI_TERMINAL_SQL; $start = DMI_START_SQL;
    $sql = "SELECT CAST('ticket' AS nvarchar(20)) AS kind, t.id AS doc_id, CAST(t.tracking_number AS nvarchar(100)) AS code, $t AS dtype, CAST(t.amount AS decimal(18,2)) AS amount,
            CAST(t.payee AS nvarchar(300)) AS payee, $hOff AS office, CAST(h.entered_by AS nvarchar(100)) AS holder_id, CAST(h.entered_by_name AS nvarchar(200)) AS holder,
            h.entered_at AS in_at, nx.entered_at AS out_at, CAST(nx.entered_by_name AS nvarchar(200)) AS releaser,
            DATEDIFF(minute, h.entered_at, COALESCE(nx.entered_at, CASE WHEN ISNULL(t.completed,0)=1 OR t.current_status IN $term THEN COALESCE(t.completed_at, t.updated_at, GETDATE()) ELSE GETDATE() END)) AS mins,
            CAST(CASE WHEN nx.entered_at IS NULL AND ISNULL(t.completed,0)=0 AND t.current_status NOT IN $term THEN 1 ELSE 0 END AS int) AS is_open
        FROM ticket_history h JOIN tickets t ON t.id=h.ticket_id
        OUTER APPLY (SELECT TOP 1 x.action, x.office_ab FROM ticket_history x WHERE x.ticket_id=h.ticket_id AND x.action IN ".DMI_ROUTE_SQL."
            AND (x.entered_at<h.entered_at OR (x.entered_at=h.entered_at AND x.id<h.id)) ORDER BY x.entered_at DESC, x.id DESC) pv
        OUTER APPLY (SELECT TOP 1 x.entered_at, x.entered_by_name FROM ticket_history x WHERE x.ticket_id=h.ticket_id AND x.action IN ".DMI_ROUTE_SQL."
            AND NOT (x.action IN $start AND ISNULL($xOff,'')=$hOff)
            AND (x.entered_at>h.entered_at OR (x.entered_at=h.entered_at AND x.id>h.id)) ORDER BY x.entered_at, x.id) nx
        WHERE h.action IN $start AND t.is_active=1 AND h.entered_at>=CAST(? AS date)
          AND NOT (ISNULL(pv.action,'') IN $start AND ISNULL(".dmi_norm('pv.office_ab').",'')=$hOff)$ts
        UNION ALL
        SELECT CAST('office_document' AS nvarchar(20)), od.id, CAST(od.tracking_number AS nvarchar(100)), $o, CAST(NULL AS decimal(18,2)),
            CAST(COALESCE(NULLIF(od.contact_person,''), od.created_by_name) AS nvarchar(300)), $hOff, CAST(h.entered_by AS nvarchar(100)), CAST(hu.full_name AS nvarchar(200)),
            h.entered_at, nx.entered_at, CAST(nu.full_name AS nvarchar(200)),
            DATEDIFF(minute, h.entered_at, COALESCE(nx.entered_at, CASE WHEN od.status IN $term THEN COALESCE(od.updated_at, GETDATE()) ELSE GETDATE() END)),
            CAST(CASE WHEN nx.entered_at IS NULL AND od.status NOT IN $term THEN 1 ELSE 0 END AS int)
        FROM office_documents_history h JOIN office_documents od ON od.id=h.doc_id
        LEFT JOIN users hu ON CAST(hu.id AS nvarchar(100))=CAST(h.entered_by AS nvarchar(100))
        OUTER APPLY (SELECT TOP 1 x.action, x.office_ab FROM office_documents_history x WHERE x.doc_id=h.doc_id AND x.action IN ".DMI_ROUTE_SQL."
            AND (x.entered_at<h.entered_at OR (x.entered_at=h.entered_at AND x.id<h.id)) ORDER BY x.entered_at DESC, x.id DESC) pv
        OUTER APPLY (SELECT TOP 1 x.entered_at, x.entered_by FROM office_documents_history x WHERE x.doc_id=h.doc_id AND x.action IN ".DMI_ROUTE_SQL."
            AND NOT (x.action IN $start AND ISNULL($xOff,'')=$hOff)
            AND (x.entered_at>h.entered_at OR (x.entered_at=h.entered_at AND x.id>h.id)) ORDER BY x.entered_at, x.id) nx
        LEFT JOIN users nu ON CAST(nu.id AS nvarchar(100))=CAST(nx.entered_by AS nvarchar(100))
        WHERE h.action IN $start AND od.status<>'DELETED' AND h.entered_at>=CAST(? AS date)
          AND NOT (ISNULL(pv.action,'') IN $start AND ISNULL(".dmi_norm('pv.office_ab').",'')=$hOff)$os";
    return [$sql, array_merge([$from], $tp, [$from], $op)];
}
/**
 * Documents being held in an office right now (any age — the open set is small), within the scope.
 * Columns: kind, doc_id, code, dtype, amount, payee, purpose, office, holder, since, mins.
 */
function dmi_open_sql(array $scope, ?array $atOffices = null): array {
    [$ts, $tp] = dmi_scope_sql($scope, 'ticket');
    [$os, $op] = dmi_scope_sql($scope, 'office_document');
    $tAt = ''; $oAt = ''; $ap = [];
    if ($atOffices !== null) {
        $m = dmi_marks($atOffices ?: ['']);
        $tAt = ' AND '.dmi_norm('t.current_office')." IN ($m)"; $oAt = ' AND '.dmi_norm('od.current_office')." IN ($m)"; $ap = $atOffices ?: [''];
    }
    $start = DMI_START_SQL;
    $sql = "SELECT CAST('ticket' AS nvarchar(20)) AS kind, t.id AS doc_id, CAST(t.tracking_number AS nvarchar(100)) AS code, ".dmi_type_t()." AS dtype, CAST(t.amount AS decimal(18,2)) AS amount,
            CAST(t.payee AS nvarchar(300)) AS payee, LEFT(CAST(t.purpose AS nvarchar(max)),200) AS purpose, ".dmi_norm('t.current_office')." AS office,
            CAST(r.entered_by_name AS nvarchar(200)) AS holder, COALESCE(r.entered_at, t.created_at) AS since, DATEDIFF(minute, COALESCE(r.entered_at, t.created_at), GETDATE()) AS mins
        FROM tickets t OUTER APPLY (SELECT TOP 1 h.entered_at, h.entered_by_name FROM ticket_history h WHERE h.ticket_id=t.id AND h.action IN $start ORDER BY h.entered_at DESC, h.id DESC) r
        WHERE t.is_active=1 AND t.current_status='IN_OFFICE' AND ISNULL(t.completed,0)=0 AND t.current_office IS NOT NULL$tAt$ts
        UNION ALL
        SELECT CAST('office_document' AS nvarchar(20)), od.id, CAST(od.tracking_number AS nvarchar(100)), ".dmi_type_o().", CAST(NULL AS decimal(18,2)),
            CAST(COALESCE(NULLIF(od.contact_person,''), od.created_by_name) AS nvarchar(300)), LEFT(COALESCE(CAST(od.document_title AS nvarchar(max)),''),200), ".dmi_norm('od.current_office').",
            CAST(u.full_name AS nvarchar(200)), COALESCE(r.entered_at, od.created_at), DATEDIFF(minute, COALESCE(r.entered_at, od.created_at), GETDATE())
        FROM office_documents od OUTER APPLY (SELECT TOP 1 h.entered_at, h.entered_by FROM office_documents_history h WHERE h.doc_id=od.id AND h.action IN $start ORDER BY h.entered_at DESC, h.id DESC) r
        LEFT JOIN users u ON CAST(u.id AS nvarchar(100))=CAST(r.entered_by AS nvarchar(100))
        WHERE od.status IN ('CREATED','RECEIVED','IN_OFFICE') AND od.current_office IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM office_documents_history d WHERE d.doc_id=od.id AND d.action IN ('COMPLETE','COMPLETED'))$oAt$os";
    return [$sql, array_merge($ap, $tp, $ap, $op)];
}
function dmi_hold_row(array $r): array {
    return ['kind'=>(string)$r['kind'], 'code'=>(string)$r['code'], 'type'=>(string)$r['dtype'], 'office'=>(string)$r['office'],
        'holder'=>trim((string)($r['holder'] ?? '')), 'releaser'=>trim((string)($r['releaser'] ?? '')), 'in'=>dmi_ts($r['in_at']), 'out'=>dmi_ts($r['out_at'] ?? null),
        'days'=>dmi_days($r['mins']), 'minutes'=>(int)$r['mins'], 'open'=>(int)$r['is_open'] === 1, 'amount'=>$r['amount'] === null ? null : (float)$r['amount'], 'payee'=>(string)($r['payee'] ?? '')];
}
function dmi_open_row(array $r): array {
    return ['kind'=>(string)$r['kind'], 'code'=>(string)$r['code'], 'type'=>(string)$r['dtype'], 'office'=>(string)$r['office'], 'holder'=>trim((string)($r['holder'] ?? '')),
        'since'=>dmi_ts($r['since']), 'days'=>dmi_days($r['mins']), 'minutes'=>(int)$r['mins'], 'amount'=>$r['amount'] === null ? null : (float)$r['amount'],
        'payee'=>(string)($r['payee'] ?? ''), 'purpose'=>trim((string)preg_replace('/\s+/u', ' ', (string)($r['purpose'] ?? '')))];
}

/* ======================================================================= 1. turnaround board and by person */

/**
 * v3.29 (median): median of a list of hold minutes, computed in PHP. Odd count: the middle value; even count: the mean of the
 * two middle values. Null for an empty list. Pure (tested).
 */
function dmi_median(array $values): ?float {
    if (!$values) return null;
    sort($values, SORT_NUMERIC);
    $n = count($values); $m = intdiv($n, 2);
    return $n % 2 ? (float)$values[$m] : ((float)$values[$m - 1] + (float)$values[$m]) / 2;
}
/** Holds read for the medians (the same holds as the averages). Above this, the newest holds are not all read — noted in the reply. */
const DMI_MEDIAN_CAP = 20000;
function dmi_median_days(?float $minutes): ?float { return $minutes === null ? null : dmi_days($minutes); }
function dmi_turnaround(array $v, array $scope, int $period): array {
    return dmi_cached('board2', $scope['key'], $period, function () use ($scope, $period) {
        [$h, $p] = dmi_holds_sql($scope, dmi_from($period));
        $rows = dmts_all("WITH h AS ($h) SELECT TOP (600) office, dtype, COUNT(*) AS n, COUNT(DISTINCT code) AS docs, AVG(CAST(mins AS float)) AS avg_m, MAX(mins) AS max_m, SUM(is_open) AS open_n
            FROM h GROUP BY office, dtype ORDER BY AVG(CAST(mins AS float)) DESC", $p);
        $mins = dmts_all("WITH h AS ($h) SELECT TOP (".DMI_MEDIAN_CAP.") office, dtype, mins FROM h", $p);
        $byOffice = []; $byType = [];
        foreach ($mins as $m) { $byOffice[(string)$m['office']][] = (int)$m['mins']; $byType[(string)$m['office']."\t".(string)$m['dtype']][] = (int)$m['mins']; }
        $offices = [];
        foreach ($rows as $r) {
            $o = (string)$r['office'];
            $x = &$offices[$o];
            $x ??= ['office'=>$o, 'holds'=>0, 'sum'=>0.0, 'max'=>0, 'open'=>0, 'types'=>[]];
            $x['holds'] += (int)$r['n']; $x['sum'] += (float)$r['avg_m'] * (int)$r['n']; $x['max'] = max($x['max'], (int)$r['max_m']); $x['open'] += (int)$r['open_n'];
            $x['types'][] = ['type'=>(string)$r['dtype'], 'holds'=>(int)$r['n'], 'docs'=>(int)$r['docs'], 'medianDays'=>dmi_median_days(dmi_median($byType[$o."\t".(string)$r['dtype']] ?? [])),
                'avgDays'=>dmi_days($r['avg_m']), 'maxDays'=>dmi_days($r['max_m']), 'open'=>(int)$r['open_n']];
            unset($x);
        }
        $out = array_map(fn($x) => ['office'=>$x['office'], 'holds'=>$x['holds'], 'medianDays'=>dmi_median_days(dmi_median($byOffice[$x['office']] ?? [])),
            'avgDays'=>dmi_days($x['holds'] ? $x['sum'] / $x['holds'] : 0), 'maxDays'=>dmi_days($x['max']), 'open'=>$x['open'], 'types'=>$x['types']], array_values($offices));
        usort($out, fn($a, $b) => ($b['medianDays'] ?? -1) <=> ($a['medianDays'] ?? -1) ?: $b['avgDays'] <=> $a['avgDays'] ?: $b['maxDays'] <=> $a['maxDays']);
        return ['rows'=>array_slice($out, 0, 150), 'medianCapped'=>count($mins) >= DMI_MEDIAN_CAP,
            'note'=>'Median (the middle hold) is shown first, then the average. A few very long holds pull the average up, not the median. Hold = from an office’s receipt until it released the document (or now). Holds that started in the last '.$period.' days.'];
    }) + ['scope'=>$scope['label'], 'period'=>$period];
}
function dmi_persons(array $v, array $scope, int $period): array {
    return dmi_cached('persons2', $scope['key'], $period, function () use ($scope, $period) {
        [$h, $p] = dmi_holds_sql($scope, dmi_from($period));
        $rows = dmts_all("WITH h AS ($h) SELECT TOP (60) holder_id, MAX(holder) AS holder, office, COUNT(DISTINCT code) AS docs, COUNT(*) AS n,
                AVG(CAST(mins AS float)) AS avg_m, MAX(mins) AS max_m, SUM(is_open) AS open_n
            FROM h WHERE holder_id IS NOT NULL AND holder_id<>'' GROUP BY holder_id, office ORDER BY AVG(CAST(mins AS float)) DESC", $p);
        $mins = dmts_all("WITH h AS ($h) SELECT TOP (".DMI_MEDIAN_CAP.") holder_id, office, mins FROM h WHERE holder_id IS NOT NULL AND holder_id<>''", $p);
        $by = [];
        foreach ($mins as $m) $by[(string)$m['holder_id']."\t".(string)$m['office']][] = (int)$m['mins'];
        $out = array_map(fn($r) => ['id'=>(string)$r['holder_id'], 'name'=>trim((string)$r['holder']) ?: '(unknown)', 'office'=>(string)$r['office'], 'docs'=>(int)$r['docs'],
            'holds'=>(int)$r['n'], 'medianDays'=>dmi_median_days(dmi_median($by[(string)$r['holder_id']."\t".(string)$r['office']] ?? [])),
            'avgDays'=>dmi_days($r['avg_m']), 'maxDays'=>dmi_days($r['max_m']), 'open'=>(int)$r['open_n']], $rows);
        usort($out, fn($a, $b) => ($b['medianDays'] ?? -1) <=> ($a['medianDays'] ?? -1) ?: $b['avgDays'] <=> $a['avgDays']);
        return ['rows'=>$out, 'medianCapped'=>count($mins) >= DMI_MEDIAN_CAP,
            'note'=>'Median (the middle hold) is shown first, then the average. The person who received the document is the holder on record until the office released it, even when someone else released it.'];
    }) + ['scope'=>$scope['label'], 'period'=>$period];
}
/** The documents behind a number: holds at an office (and type), or of one holder. Not cached (small, on demand). */
function dmi_holds(array $v, array $scope, int $period, array $d): array {
    [$h, $p] = dmi_holds_sql($scope, dmi_from($period));
    $w = []; $wp = [];
    $at = mb_strtoupper(trim((string)($d['at'] ?? ''))); $type = trim((string)($d['type'] ?? '')); $holder = trim((string)($d['holder'] ?? ''));
    if ($at !== '') { $w[] = 'office=?'; $wp[] = mb_substr($at, 0, 400); }
    if ($type !== '') { $w[] = 'dtype=?'; $wp[] = mb_substr($type, 0, 200); }
    if ($holder !== '') { $w[] = 'holder_id=?'; $wp[] = mb_substr($holder, 0, 100); }
    if (!$w) og_fail('Choose an office, a type or a person.', 422);
    $rows = dmts_all("WITH h AS ($h) SELECT TOP (200) * FROM h WHERE ".implode(' AND ', $w).' ORDER BY mins DESC', array_merge($p, $wp));
    return ['rows'=>array_map('dmi_hold_row', $rows), 'limit'=>200];
}

/* ======================================================================= 2. longer than usual */

/** Median hold (minutes) per type+office and per type over the last 180 days, closed holds only, all offices. */
function dmi_medians(): array {
    return dmi_cached('medians', '*', DMI_BASELINE_DAYS, function () {
        [$h, $p] = dmi_holds_sql(['all'=>true, 'key'=>'*', 'aliases'=>[], 'names'=>[]], dmi_from(DMI_BASELINE_DAYS));
        $pair = dmts_all("WITH h AS ($h), c AS (SELECT dtype, office, mins, ROW_NUMBER() OVER (PARTITION BY dtype, office ORDER BY mins) AS rn,
                COUNT(*) OVER (PARTITION BY dtype, office) AS cnt FROM h WHERE is_open=0 AND out_at IS NOT NULL)
            SELECT TOP (5000) dtype, office, MAX(cnt) AS n, AVG(CAST(mins AS float)) AS med FROM c WHERE rn IN ((cnt+1)/2, (cnt+2)/2) GROUP BY dtype, office", $p);
        $type = dmts_all("WITH h AS ($h), c AS (SELECT dtype, mins, ROW_NUMBER() OVER (PARTITION BY dtype ORDER BY mins) AS rn,
                COUNT(*) OVER (PARTITION BY dtype) AS cnt FROM h WHERE is_open=0 AND out_at IS NOT NULL)
            SELECT TOP (1000) dtype, MAX(cnt) AS n, AVG(CAST(mins AS float)) AS med FROM c WHERE rn IN ((cnt+1)/2, (cnt+2)/2) GROUP BY dtype", $p);
        $out = ['pair'=>[], 'type'=>[]];
        foreach ($pair as $r) $out['pair'][$r['dtype']."\t".$r['office']] = [(int)$r['n'], (float)$r['med']];
        foreach ($type as $r) $out['type'][(string)$r['dtype']] = [(int)$r['n'], (float)$r['med']];
        return $out;
    }, 6 * 3600);
}
/** Pure rule (tested): the usual time for a document, or null when there are too few samples. */
function dmi_usual(array $med, string $type, string $office): ?array {
    $p = $med['pair'][$type."\t".$office] ?? null;
    if ($p && $p[0] >= DMI_MIN_SAMPLES) return ['minutes'=>$p[1], 'samples'=>$p[0], 'basis'=>'office'];
    $t = $med['type'][$type] ?? null;
    if ($t && $t[0] >= DMI_MIN_SAMPLES) return ['minutes'=>$t[1], 'samples'=>$t[0], 'basis'=>'type'];
    return null;
}
function dmi_is_unusual(int $holdMinutes, ?array $usual): bool { return $usual !== null && $holdMinutes > 1440 && $holdMinutes > 2 * $usual['minutes']; }
function dmi_days_words(float $minutes): string {
    if ($minutes < 1440) { $h = max(1, (int)round($minutes / 60)); return $h.' hour'.($h === 1 ? '' : 's'); }
    $d = (int)round($minutes / 1440); return $d.' day'.($d === 1 ? '' : 's');
}
function dmi_unusual(array $v, array $scope): array {
    $med = dmi_medians();
    [$sql, $p] = dmi_open_sql($scope);
    $rows = dmts_all("WITH o AS ($sql) SELECT TOP (1500) * FROM o WHERE mins>1440 ORDER BY mins DESC", $p);
    $out = [];
    foreach ($rows as $r) {
        $x = dmi_open_row($r);
        $u = dmi_usual($med, $x['type'], $x['office']);
        if (!dmi_is_unusual($x['minutes'], $u)) continue;
        $x['usualDays'] = dmi_days($u['minutes']); $x['samples'] = $u['samples']; $x['basis'] = $u['basis']; $x['times'] = round($x['minutes'] / max(1.0, $u['minutes']), 1);
        $x['sentence'] = 'A '.$x['type'].' normally leaves '.($u['basis'] === 'office' ? $x['office'] : 'an office').' in '.dmi_days_words($u['minutes']).'; this one has been '.($u['basis'] === 'office' ? 'there' : 'at '.$x['office']).' '.dmi_days_words((float)$x['minutes']).'.';
        $out[] = $x;
        if (count($out) >= 200) break;
    }
    return ['rows'=>$out, 'scope'=>$scope['label'], 'baselineDays'=>DMI_BASELINE_DAYS, 'baselineAt'=>$med['computedAt'] ?? null,
        'note'=>'Usual = median hold for that document type at that office over the last '.DMI_BASELINE_DAYS.' days (at least '.DMI_MIN_SAMPLES.' samples, otherwise the median for the type at any office). Flagged when more than twice the usual and over 1 day.'];
}

/* ======================================================================= 3. bounced documents */

function dmi_bounced(array $v, array $scope, int $period): array {
    return dmi_cached('bounced', $scope['key'], $period, function () use ($v, $scope, $period) {
        $from = dmi_from($period);
        $tOff = ''; $oOff = ''; $ap = [];
        if (!$scope['all']) { $m = dmi_marks($scope['aliases']); $tOff = ' AND '.dmi_norm('h.office_ab')." IN ($m)"; $oOff = $tOff; $ap = $scope['aliases']; }
        $docs = dmts_all("WITH r AS (
                SELECT CAST('ticket' AS nvarchar(20)) AS kind, h.ticket_id AS doc_id, ".dmi_norm('h.office_ab')." AS office, h.entered_at FROM ticket_history h JOIN tickets t ON t.id=h.ticket_id
                    WHERE t.is_active=1 AND h.action IN ('IN','RECEIVE') AND h.entered_at>=CAST(? AS date)$tOff
                UNION ALL
                SELECT CAST('office_document' AS nvarchar(20)), h.doc_id, ".dmi_norm('h.office_ab').", h.entered_at FROM office_documents_history h JOIN office_documents od ON od.id=h.doc_id
                    WHERE od.status<>'DELETED' AND h.action IN ('IN','RECEIVE') AND h.entered_at>=CAST(? AS date)$oOff)
            SELECT TOP (100) kind, doc_id, office, COUNT(*) AS n, MAX(entered_at) AS last_at FROM r GROUP BY kind, doc_id, office HAVING COUNT(*)>=2 ORDER BY COUNT(*) DESC, MAX(entered_at) DESC",
            array_merge([$from], $ap, [$from], $ap));
        $byKind = ['ticket'=>[], 'office_document'=>[]];
        foreach ($docs as $r) $byKind[(string)$r['kind']][(int)$r['doc_id']][] = $r;
        $info = []; $hist = [];
        foreach ($byKind as $kind => $ids) {
            if (!$ids) continue;
            $list = array_keys($ids); $m = dmi_marks($list);
            if ($kind === 'ticket') {
                foreach (dmts_all('SELECT t.id, CAST(t.tracking_number AS nvarchar(100)) AS code, '.dmi_type_t()." AS dtype, CAST(t.amount AS decimal(18,2)) AS amount, CAST(t.payee AS nvarchar(300)) AS payee,
                        t.current_office AS office, t.current_status AS status FROM tickets t WHERE t.id IN ($m)", $list) as $r) $info[$kind][(int)$r['id']] = $r;
                foreach (dmts_all("SELECT TOP (3000) h.ticket_id AS doc_id, h.id, h.action, ".dmi_norm('h.office_ab')." AS office, CAST(h.entered_by_name AS nvarchar(200)) AS by_name,
                        CAST(h.remarks AS nvarchar(1000)) AS remarks, h.entered_at FROM ticket_history h WHERE h.ticket_id IN ($m) ORDER BY h.ticket_id, h.entered_at, h.id", $list) as $r) $hist[$kind][(int)$r['doc_id']][] = $r;
            } else {
                foreach (dmts_all('SELECT od.id, CAST(od.tracking_number AS nvarchar(100)) AS code, '.dmi_type_o()." AS dtype, CAST(NULL AS decimal(18,2)) AS amount,
                        CAST(COALESCE(NULLIF(od.contact_person,''), od.created_by_name) AS nvarchar(300)) AS payee, od.current_office AS office, od.status AS status FROM office_documents od WHERE od.id IN ($m)", $list) as $r) $info[$kind][(int)$r['id']] = $r;
                foreach (dmts_all("SELECT TOP (3000) h.doc_id, h.id, h.action, ".dmi_norm('h.office_ab')." AS office, CAST(u.full_name AS nvarchar(200)) AS by_name,
                        CAST(h.remarks AS nvarchar(1000)) AS remarks, h.entered_at FROM office_documents_history h LEFT JOIN users u ON CAST(u.id AS nvarchar(100))=CAST(h.entered_by AS nvarchar(100))
                        WHERE h.doc_id IN ($m) ORDER BY h.doc_id, h.entered_at, h.id", $list) as $r) $hist[$kind][(int)$r['doc_id']][] = $r;
            }
        }
        $rows = []; $types = [];
        foreach ($docs as $d) {
            $kind = (string)$d['kind']; $id = (int)$d['doc_id']; $i = $info[$kind][$id] ?? null;
            if (!$i) continue;
            $rows[] = $x = ['kind'=>$kind, 'code'=>(string)$i['code'], 'type'=>(string)$i['dtype'], 'office'=>(string)$d['office'], 'receipts'=>(int)$d['n'],
                'amount'=>$i['amount'] === null ? null : (float)$i['amount'], 'payee'=>(string)$i['payee'], 'now'=>(string)($i['office'] ?: $i['status']),
                'returns'=>dmi_returns($hist[$kind][$id] ?? [], (string)$d['office'])];
            $t = &$types[$x['type']]; $t ??= ['type'=>$x['type'], 'docs'=>0, 'returns'=>0, 'from'=>[]];
            $t['docs']++; $t['returns'] += count($x['returns']);
            foreach ($x['returns'] as $ret) if ($ret['from'] !== '') $t['from'][$ret['from']] = ($t['from'][$ret['from']] ?? 0) + 1;
            unset($t);
        }
        $types = array_values(array_map(function ($t) { arsort($t['from']); $t['from'] = array_map(fn($o, $n) => ['office'=>$o, 'n'=>$n], array_keys(array_slice($t['from'], 0, 3, true)), array_values(array_slice($t['from'], 0, 3, true))); return $t; }, $types));
        usort($types, fn($a, $b) => $b['docs'] <=> $a['docs']);
        return ['rows'=>$rows, 'types'=>$types, 'note'=>'Documents received by the office two or more times in the period, with the remarks written around each return.'];
    }) + ['scope'=>$scope['label'], 'period'=>$period];
}
/** Pure (tested): each return to $office after the first receipt — who sent it back, when, and the remarks written meanwhile. */
function dmi_returns(array $hist, string $office): array {
    $out = []; $seen = 0; $lastOut = null; $notes = [];
    foreach ($hist as $h) {
        $a = strtoupper((string)$h['action']); $o = (string)$h['office'];
        $rem = trim((string)($h['remarks'] ?? ''));
        $auto = $rem === '' || preg_match('/^(Sent from |Received at |Created from OG|Marked COMPLETED\.?$)/', $rem);
        if (in_array($a, ['OUT', 'OUTGOING'], true)) { $lastOut = ['office'=>$o, 'by'=>(string)$h['by_name'], 'at'=>dmi_ts($h['entered_at'])]; if (!$auto) $notes[] = ['by'=>(string)$h['by_name'], 'office'=>$o, 'at'=>dmi_ts($h['entered_at']), 'text'=>mb_substr($rem, 0, 500)]; continue; }
        if (in_array($a, ['IN', 'RECEIVE'], true) && $o === $office) {
            $seen++;
            if ($seen >= 2) $out[] = ['at'=>dmi_ts($h['entered_at']), 'by'=>(string)$h['by_name'], 'from'=>$lastOut['office'] ?? '', 'sentBy'=>$lastOut['by'] ?? '', 'remarks'=>$notes];
            $notes = [];
            continue;
        }
        if (!$auto && $seen >= 1) $notes[] = ['by'=>(string)$h['by_name'], 'office'=>$o, 'at'=>dmi_ts($h['entered_at']), 'text'=>mb_substr($rem, 0, 500)];
    }
    return $out;
}

/* ======================================================================= 4. payee view */

function dmi_payee(array $v, string $q, int $period, bool $exact): array {
    $q = trim(preg_replace('/\s+/u', ' ', $q) ?? '');
    if (mb_strlen($q) < 2) og_fail('Type at least 2 letters of the payee.', 422);
    $q = mb_substr($q, 0, 100);
    $from = dmi_from($period);
    [$tw, $tp] = dmi_privacy_sql($v, 'ticket'); [$ow, $op] = dmi_privacy_sql($v, 'office_document');
    $tm = $exact ? 'LTRIM(RTRIM(CAST(t.payee AS nvarchar(300))))=?' : 't.payee LIKE ?';
    $om = $exact ? "LTRIM(RTRIM(CAST(COALESCE(NULLIF(od.contact_person,''), od.created_by_name) AS nvarchar(300))))=?" : 'od.contact_person LIKE ?';
    $qp = $exact ? $q : og_like($q);
    $rows = dmts_all("SELECT TOP (300) * FROM (
            SELECT CAST('ticket' AS nvarchar(20)) AS kind, CAST(t.tracking_number AS nvarchar(100)) AS code, ".dmi_type_t()." AS dtype, CAST(t.payee AS nvarchar(300)) AS payee,
                CAST(t.amount AS decimal(18,2)) AS amount, CAST(t.current_status AS nvarchar(40)) AS status, CAST(t.current_office AS nvarchar(400)) AS office,
                CAST(t.destination_office AS nvarchar(400)) AS dest, t.created_at, LEFT(CAST(t.purpose AS nvarchar(max)),200) AS purpose,
                CAST(CASE WHEN ISNULL(t.completed,0)=1 OR t.current_status IN ('COMPLETED','COMPLETE') THEN 1 ELSE 0 END AS int) AS done
            FROM tickets t WHERE t.is_active=1 AND $tm AND t.created_at>=CAST(? AS date)$tw
            UNION ALL
            SELECT CAST('office_document' AS nvarchar(20)), CAST(od.tracking_number AS nvarchar(100)), ".dmi_type_o().", CAST(COALESCE(NULLIF(od.contact_person,''), od.created_by_name) AS nvarchar(300)),
                CAST(NULL AS decimal(18,2)), CAST(od.status AS nvarchar(40)), CAST(od.current_office AS nvarchar(400)), CAST(NULL AS nvarchar(400)), od.created_at,
                LEFT(COALESCE(CAST(od.document_title AS nvarchar(max)),''),200), CAST(CASE WHEN od.status IN ('COMPLETED','COMPLETE') THEN 1 ELSE 0 END AS int)
            FROM office_documents od WHERE od.status<>'DELETED' AND $om AND od.created_at>=CAST(? AS date)$ow
        ) x ORDER BY created_at DESC", array_merge([$qp, $from], $tp, [$qp, $from], $op));
    $docs = []; $payees = []; $tot = ['docs'=>0, 'amount'=>0.0, 'open'=>0.0, 'done'=>0.0, 'cancelled'=>0.0];
    foreach ($rows as $r) {
        $st = strtoupper((string)$r['status']); $amt = $r['amount'] === null ? null : (float)$r['amount'];
        $cancel = in_array($st, ['CANCELLED', 'CANCELED', 'DELETED'], true);
        $where = (int)$r['done'] === 1 ? 'Completed' : ($cancel ? 'Cancelled' : ($st === 'IN_TRANSIT' ? 'In transit → '.($r['dest'] ?: '—') : ($st === 'FLOATING' ? 'Floating' : ((string)$r['office'] ?: $st))));
        $docs[] = ['kind'=>(string)$r['kind'], 'code'=>(string)$r['code'], 'type'=>(string)$r['dtype'], 'payee'=>(string)$r['payee'], 'amount'=>$amt, 'status'=>(string)$r['status'],
            'where'=>$where, 'createdAt'=>dmi_ts($r['created_at']), 'purpose'=>trim((string)preg_replace('/\s+/u', ' ', (string)$r['purpose'])), 'done'=>(int)$r['done'] === 1];
        $tot['docs']++;
        if ($amt !== null) { $tot['amount'] += $amt; $tot[(int)$r['done'] === 1 ? 'done' : ($cancel ? 'cancelled' : 'open')] += $amt; }
        $k = trim((string)$r['payee']); if ($k !== '') $payees[$k] = ($payees[$k] ?? 0) + 1;
    }
    arsort($payees);
    return ['q'=>$q, 'exact'=>$exact, 'period'=>$period, 'rows'=>$docs, 'totals'=>array_map(fn($x) => is_float($x) ? round($x, 2) : $x, $tot), 'limit'=>300,
        'payees'=>array_map(fn($n, $c) => ['name'=>$n, 'docs'=>$c], array_keys(array_slice($payees, 0, 20, true)), array_values(array_slice($payees, 0, 20, true))),
        'note'=>$v['admin'] ? 'All offices (administrator).' : 'Only documents whose route includes your office.'];
}

/* ======================================================================= 5. money in process */

function dmi_money_sql(array $scope, string $from): array {
    [$ts, $tp] = dmi_scope_sql($scope, 'ticket');
    $sql = "SELECT CAST(t.tracking_number AS nvarchar(100)) AS code, ".dmi_type_t()." AS dtype, CAST(t.amount AS decimal(18,2)) AS amount, CAST(t.payee AS nvarchar(300)) AS payee,
            CAST(CASE WHEN t.current_status='IN_TRANSIT' THEN 'transit' WHEN t.current_status='FLOATING' THEN 'floating' ELSE 'office' END AS nvarchar(20)) AS state,
            CAST(CASE WHEN t.current_status='IN_TRANSIT' THEN COALESCE(NULLIF(LTRIM(RTRIM(CAST(t.destination_office AS nvarchar(400)))),''),'?')
                 WHEN t.current_status='FLOATING' THEN 'Floating' ELSE ".dmi_norm('t.current_office')." END AS nvarchar(400)) AS loc,
            t.updated_at AS moved_at, t.created_at, LEFT(CAST(t.purpose AS nvarchar(max)),200) AS purpose
        FROM tickets t WHERE t.is_active=1 AND ISNULL(t.completed,0)=0 AND t.current_status IN ('IN_OFFICE','IN_TRANSIT','FLOATING') AND t.amount>0
          AND t.created_at>=CAST(? AS date)$ts";
    return [$sql, array_merge([$from], $tp)];
}
function dmi_money(array $v, array $scope, int $period): array {
    return dmi_cached('money', $scope['key'], $period, function () use ($scope, $period) {
        [$m, $p] = dmi_money_sql($scope, dmi_from($period));
        $rows = dmts_all("WITH m AS ($m) SELECT TOP (800) state, loc, dtype, COUNT(*) AS n, SUM(amount) AS total FROM m GROUP BY state, loc, dtype ORDER BY SUM(amount) DESC", $p);
        $locs = []; $grand = 0.0; $count = 0;
        foreach ($rows as $r) {
            $k = $r['state'].'|'.$r['loc'];
            $x = &$locs[$k]; $x ??= ['state'=>(string)$r['state'], 'loc'=>(string)$r['loc'], 'docs'=>0, 'amount'=>0.0, 'types'=>[]];
            $x['docs'] += (int)$r['n']; $x['amount'] += (float)$r['total'];
            $x['types'][] = ['type'=>(string)$r['dtype'], 'docs'=>(int)$r['n'], 'amount'=>round((float)$r['total'], 2)];
            $grand += (float)$r['total']; $count += (int)$r['n'];
            unset($x);
        }
        $out = array_values(array_map(fn($x) => ['amount'=>round($x['amount'], 2)] + $x, $locs));
        usort($out, fn($a, $b) => $b['amount'] <=> $a['amount']);
        return ['rows'=>array_slice($out, 0, 200), 'total'=>round($grand, 2), 'docs'=>$count,
            'note'=>'Open documents with an amount (created in the last '.$period.' days), by where they are now: at an office, in transit to an office, or floating.'];
    }) + ['scope'=>$scope['label'], 'period'=>$period];
}
function dmi_money_list(array $v, array $scope, int $period, array $d): array {
    [$m, $p] = dmi_money_sql($scope, dmi_from($period));
    $w = []; $wp = [];
    foreach (['state'=>20, 'loc'=>400] as $k => $max) { $x = trim((string)($d[$k] ?? '')); if ($x !== '') { $w[] = "$k=?"; $wp[] = mb_substr($x, 0, $max); } }
    $type = trim((string)($d['type'] ?? '')); if ($type !== '') { $w[] = 'dtype=?'; $wp[] = mb_substr($type, 0, 200); }
    $rows = dmts_all("WITH m AS ($m) SELECT TOP (200) * FROM m".($w ? ' WHERE '.implode(' AND ', $w) : '').' ORDER BY amount DESC', array_merge($p, $wp));
    return ['rows'=>array_map(fn($r) => ['code'=>(string)$r['code'], 'type'=>(string)$r['dtype'], 'amount'=>(float)$r['amount'], 'payee'=>(string)$r['payee'], 'state'=>(string)$r['state'],
        'where'=>(string)$r['loc'], 'since'=>dmi_ts($r['moved_at']), 'createdAt'=>dmi_ts($r['created_at']), 'purpose'=>trim((string)preg_replace('/\s+/u', ' ', (string)$r['purpose']))], $rows), 'limit'=>200];
}

/* ======================================================================= 6. the journey */

function dmi_find(string $code): ?array {
    $code = trim($code);
    if ($code === '' || mb_strlen($code) > 100 || !preg_match('/^[\w\-]+$/u', $code)) return null;
    $o = dmts_one("SELECT TOP (1) id FROM office_documents WHERE tracking_number=? AND status<>'DELETED' ORDER BY id", [$code]);
    if ($o) return ['kind'=>'office_document', 'id'=>(int)$o['id']];
    $t = dmts_one('SELECT TOP (1) id FROM tickets WHERE tracking_number=? AND is_active=1 ORDER BY id', [$code]);
    return $t ? ['kind'=>'ticket', 'id'=>(int)$t['id']] : null;
}
/** Pure (tested): hops from a document's history (oldest first). */
function dmi_hops(array $hist, string $nowTs): array {
    $hops = []; $cur = null; $lastOut = null;
    $close = function (?array &$cur, ?string $at, string $by) use (&$hops) {
        if (!$cur) return;
        $cur['out'] = $at; $cur['releaser'] = $by; $cur['open'] = $at === null;
        $hops[] = $cur; $cur = null;
    };
    foreach ($hist as $h) {
        $a = strtoupper((string)$h['action']); $o = (string)$h['office']; $at = dmi_ts($h['entered_at']); $by = trim((string)($h['by_name'] ?? ''));
        if (in_array($a, ['IN', 'RECEIVE', 'CREATE', 'CREATED'], true)) {
            if ($cur && $cur['office'] === $o) continue;            // same office receiving again: same hold
            if ($cur) $close($cur, $at, '');
            $cur = ['office'=>$o, 'in'=>$at, 'holder'=>$by, 'transitMinutes'=>$lastOut ? max(0, (int)round((strtotime($at) - strtotime($lastOut)) / 60)) : null];
            $lastOut = null;
        } elseif (in_array($a, ['OUT', 'OUTGOING', 'COMPLETE', 'COMPLETED', 'SHIPPED'], true)) {
            if ($cur) { $close($cur, $at, $by); }
            $lastOut = $a === 'OUT' || $a === 'OUTGOING' ? $at : null;   // v4.6.3: the days a waybill is on the road are neither an office hold nor "in transit"
        }
    }
    if ($cur) { $cur['out'] = null; $cur['releaser'] = ''; $cur['open'] = true; $hops[] = $cur; }
    foreach ($hops as &$x) {
        $end = $x['out'] ?? $nowTs;
        $x['minutes'] = max(0, (int)round((strtotime($end) - strtotime((string)$x['in'])) / 60));
        $x['days'] = dmi_days($x['minutes']);
    }
    unset($x);
    return ['hops'=>$hops, 'transitSince'=>$lastOut];
}
/** Pure (tested): the most common collapsed office sequence; null with fewer than DMI_MIN_SAMPLES samples. */
function dmi_mode_path(array $sequences): ?array {
    if (count($sequences) < DMI_MIN_SAMPLES) return null;
    $count = [];
    foreach ($sequences as $s) { $k = implode("\x1f", $s); $count[$k] = ($count[$k] ?? 0) + 1; }
    arsort($count);
    $k = (string)array_key_first($count);
    return ['path'=>$k === '' ? [] : explode("\x1f", $k), 'samples'=>count($sequences), 'share'=>round($count[$k] / count($sequences), 2), 'count'=>$count[$k]];
}
/** Pure (tested): where a document stands on the expected path. */
function dmi_position(array $path, array $visited, bool $done, string $current): array {
    $pos = -1;
    foreach ($visited as $o) { $i = array_search($o, array_slice($path, $pos + 1), true); if ($i !== false) $pos = $pos + 1 + (int)$i; }
    if ($done) return ['step'=>count($path), 'of'=>count($path), 'remaining'=>[], 'onPath'=>true];
    $onPath = $current !== '' && $pos >= 0 && ($path[$pos] ?? '') === $current;
    return ['step'=>$pos + 1, 'of'=>count($path), 'remaining'=>array_values(array_slice($path, $pos + 1)), 'onPath'=>$onPath];
}
function dmi_collapse(array $offices): array { $out = []; foreach ($offices as $o) if (!$out || end($out) !== $o) $out[] = $o; return $out; }
function dmi_expected_path(string $kind, string $type): ?array {
    $r = dmi_cached('path', '*', DMI_BASELINE_DAYS, function () use ($kind, $type) {
        $from = dmi_from(DMI_BASELINE_DAYS);
        $rows = $kind === 'ticket'
            ? dmts_all("SELECT TOP (6000) h.ticket_id AS id, ".dmi_norm('h.office_ab')." AS office FROM ticket_history h WHERE h.action IN ".DMI_START_SQL." AND h.ticket_id IN (
                    SELECT TOP (300) t.id FROM tickets t WHERE t.is_active=1 AND (ISNULL(t.completed,0)=1 OR t.current_status IN ('COMPLETED','COMPLETE')) AND t.created_at>=CAST(? AS date)
                    AND ".dmi_type_t()."=? ORDER BY t.id DESC) ORDER BY h.ticket_id, h.entered_at, h.id", [$from, $type])
            : dmts_all("SELECT TOP (6000) h.doc_id AS id, ".dmi_norm('h.office_ab')." AS office FROM office_documents_history h WHERE h.action IN ".DMI_START_SQL." AND h.doc_id IN (
                    SELECT TOP (300) od.id FROM office_documents od WHERE od.status IN ('COMPLETED','COMPLETE') AND od.created_at>=CAST(? AS date)
                    AND ".dmi_type_o()."=? ORDER BY od.id DESC) ORDER BY h.doc_id, h.entered_at, h.id", [$from, $type]);
        $seq = [];
        foreach ($rows as $x) $seq[(int)$x['id']][] = (string)$x['office'];
        return ['mode'=>dmi_mode_path(array_map('dmi_collapse', array_values($seq))), 'samples'=>count($seq)];
    }, DMI_CACHE_SECONDS, $kind.':'.mb_substr($type, 0, 120));
    return $r['mode'] ?? null;
}
/** The route lines of one document, oldest first, as dmi_hops reads them (v4.6.3: with SHIPPED, DMI_JOURNEY_SQL). */
function dmi_journey_hist(string $kind, int $id): array {
    return $kind === 'ticket'
        ? dmts_all("SELECT TOP (200) h.action, ".dmi_norm('h.office_ab')." AS office, CAST(h.entered_by_name AS nvarchar(200)) AS by_name, h.entered_at FROM ticket_history h
            WHERE h.ticket_id=? AND h.action IN ".DMI_JOURNEY_SQL." ORDER BY h.entered_at, h.id", [$id])
        : dmts_all("SELECT TOP (200) h.action, ".dmi_norm('h.office_ab')." AS office, CAST(u.full_name AS nvarchar(200)) AS by_name, h.entered_at, CAST(h.destination_office AS nvarchar(400)) AS dest
            FROM office_documents_history h LEFT JOIN users u ON CAST(u.id AS nvarchar(100))=CAST(h.entered_by AS nvarchar(100)) WHERE h.doc_id=? AND h.action IN ".DMI_JOURNEY_SQL." ORDER BY h.entered_at, h.id", [$id]);
}
function dmi_journey(array $v, string $code): array {
    $f = dmi_find($code);
    if (!$f) og_fail('No DMTS document has tracking no. '.mb_substr(trim($code), 0, 60).'.', 404);
    if (!dmi_may_see($v, $f['kind'], $f['id'])) og_fail('This document’s route does not include your office.', 403);
    if ($f['kind'] === 'ticket') {
        $d = dmts_one('SELECT CAST(t.tracking_number AS nvarchar(100)) AS code, '.dmi_type_t()." AS dtype, t.current_status AS status, ".dmi_norm('t.current_office')." AS office,
            CAST(t.destination_office AS nvarchar(400)) AS dest, CAST(CASE WHEN ISNULL(t.completed,0)=1 OR t.current_status IN ('COMPLETED','COMPLETE') THEN 1 ELSE 0 END AS int) AS done FROM tickets t WHERE t.id=?", [$f['id']]);
        $hist = dmi_journey_hist('ticket', $f['id']);
    } else {
        $d = dmts_one('SELECT CAST(od.tracking_number AS nvarchar(100)) AS code, '.dmi_type_o()." AS dtype, od.status AS status, ".dmi_norm('od.current_office')." AS office,
            CAST(NULL AS nvarchar(400)) AS dest, CAST(CASE WHEN od.status IN ('COMPLETED','COMPLETE') OR EXISTS (SELECT 1 FROM office_documents_history c WHERE c.doc_id=od.id AND c.action IN ('COMPLETE','COMPLETED')) THEN 1 ELSE 0 END AS int) AS done
            FROM office_documents od WHERE od.id=?", [$f['id']]);
        $hist = dmi_journey_hist('office_document', $f['id']);
        if (strtoupper((string)$d['status']) === 'IN_TRANSIT') foreach (array_reverse($hist) as $h) if (in_array(strtoupper((string)$h['action']), ['OUT', 'OUTGOING'], true)) { $d['dest'] = $h['dest']; break; }
    }
    $nowRow = dmts_one('SELECT CONVERT(varchar(19), GETDATE(), 120) AS now');   // DMTS's clock (DMTS writes GETDATE())
    $j = dmi_hops($hist, (string)($nowRow['now'] ?? dmi_now()->format('Y-m-d H:i:s')));
    $done = (int)$d['done'] === 1; $status = strtoupper((string)$d['status']);
    $current = $done ? '' : ($status === 'IN_OFFICE' || $status === 'RECEIVED' || $status === 'CREATED' ? (string)$d['office'] : '');
    $exp = dmi_expected_path($f['kind'], (string)$d['dtype']);
    $pos = null; $text = '';
    if ($exp && $exp['path']) {
        $pos = dmi_position($exp['path'], dmi_collapse(array_column($j['hops'], 'office')), $done, $current);
        $next = $pos['remaining'] ? implode(' → ', $pos['remaining']) : '';
        $text = match (true) {
            $done => 'Completed — '.count($j['hops']).' office'.(count($j['hops']) === 1 ? '' : 's').' visited.',
            $pos['onPath'] => 'Step '.$pos['step'].' of '.$pos['of'].': '.$current.($next !== '' ? ' → '.$next : ' (last office on the usual path)'),
            $current === '' && $pos['step'] > 0 => 'Passed step '.$pos['step'].' of '.$pos['of'].($next !== '' ? '; usually next: '.$next : ''),
            default => 'Off the usual path'.($next !== '' ? '; usually next: '.$next : ''),
        };
    }
    $usual = null;
    if ($current !== '' && $j['hops']) {
        $u = dmi_usual(dmi_medians(), (string)$d['dtype'], $current);
        $last = end($j['hops']);
        if ($u) $usual = ['days'=>dmi_days($u['minutes']), 'basis'=>$u['basis'], 'samples'=>$u['samples'], 'late'=>dmi_is_unusual((int)$last['minutes'], $u)];
    }
    return ['code'=>(string)$d['code'], 'kind'=>$f['kind'], 'type'=>(string)$d['dtype'], 'status'=>(string)$d['status'], 'done'=>$done, 'current'=>$current,
        'inTransitTo'=>$status === 'IN_TRANSIT' ? (string)$d['dest'] : '', 'transitSince'=>$j['transitSince'], 'hops'=>$j['hops'],
        'expected'=>$exp ? ['path'=>$exp['path'], 'samples'=>$exp['samples'], 'share'=>$exp['share']] : null, 'position'=>$pos, 'text'=>$text, 'usual'=>$usual,
        'totalDays'=>dmi_days(array_sum(array_column($j['hops'], 'minutes')))];
}

/* ======================================================================= 7. expected today */

function dmi_expected(array $scope): array {
    if ($scope['all'] || !$scope['names']) return ['incoming'=>null, 'sentToday'=>null];
    $names = array_values(array_unique(array_merge($scope['names'], $scope['aliases'])));
    $m = dmi_marks($names);
    $r = dmts_one("SELECT
        (SELECT COUNT(*) FROM tickets t WHERE t.is_active=1 AND t.current_status='IN_TRANSIT' AND ".dmi_norm('t.destination_office')." IN ($m))
      + (SELECT COUNT(*) FROM office_documents od CROSS APPLY (SELECT TOP 1 oh.destination_office FROM office_documents_history oh WHERE oh.doc_id=od.id AND oh.action IN ('OUT','OUTGOING') ORDER BY oh.entered_at DESC, oh.id DESC) lo
            WHERE od.status='IN_TRANSIT' AND ".dmi_norm('lo.destination_office')." IN ($m)) AS incoming,
        (SELECT COUNT(*) FROM tickets t WHERE t.is_active=1 AND t.current_status='IN_TRANSIT' AND ".dmi_norm('t.destination_office')." IN ($m) AND t.updated_at>=CAST(GETDATE() AS date)) AS sent_today",
        array_merge(array_map('mb_strtoupper', $names), array_map('mb_strtoupper', $names), array_map('mb_strtoupper', $names)));
    return ['incoming'=>(int)($r['incoming'] ?? 0), 'sentToday'=>(int)($r['sent_today'] ?? 0)];
}

/* ======================================================================= 8. weekly digest */

/** [ISO week key, Monday 00:00, next Monday 00:00] (Manila) of the last COMPLETE week, or of $week ("2026-W40"). */
function dmi_week(?string $week = null): array {
    $now = dmi_now();
    if ($week !== null && preg_match('/^(\d{4})-W(\d{2})$/', $week, $m)) $mon = $now->setISODate((int)$m[1], (int)$m[2], 1)->setTime(0, 0);
    else $mon = $now->modify('monday this week')->setTime(0, 0)->modify('-7 days');
    return [$mon->format('o-\WW'), $mon->format('Y-m-d'), $mon->modify('+7 days')->format('Y-m-d')];
}
function dmi_digest(?string $week = null): array {
    [$key, $from, $to] = dmi_week($week);
    $offices = dmi_digest_offices();
    return dmi_cached('digest', implode(',', $offices), 7, function () use ($offices, $key, $from, $to) {
        $out = ['week'=>$key, 'from'=>$from, 'to'=>(new DateTimeImmutable($to))->modify('-1 day')->format('Y-m-d'), 'offices'=>[]];
        foreach ($offices as $ab) {
            $al = dmi_office_aliases($ab); $m = dmi_marks($al);
            $c = dmts_one("SELECT
                (SELECT COUNT(*) FROM ticket_history h WHERE h.action IN ('IN','RECEIVE') AND h.entered_at>=CAST(? AS date) AND h.entered_at<CAST(? AS date) AND ".dmi_norm('h.office_ab')." IN ($m))
              + (SELECT COUNT(*) FROM office_documents_history h WHERE h.action IN ('IN','RECEIVE') AND h.entered_at>=CAST(? AS date) AND h.entered_at<CAST(? AS date) AND ".dmi_norm('h.office_ab')." IN ($m)) AS received,
                (SELECT COUNT(*) FROM ticket_history h WHERE h.action IN ('OUT','OUTGOING') AND h.entered_at>=CAST(? AS date) AND h.entered_at<CAST(? AS date) AND ".dmi_norm('h.office_ab')." IN ($m))
              + (SELECT COUNT(*) FROM office_documents_history h WHERE h.action IN ('OUT','OUTGOING') AND h.entered_at>=CAST(? AS date) AND h.entered_at<CAST(? AS date) AND ".dmi_norm('h.office_ab')." IN ($m)) AS released",
                array_merge([$from, $to], $al, [$from, $to], $al, [$from, $to], $al, [$from, $to], $al));
            $all = ['all'=>true, 'key'=>'*', 'aliases'=>[], 'names'=>[]];
            [$o, $op] = dmi_open_sql($all, $al);
            $pending = (int)(dmts_one("WITH o AS ($o) SELECT COUNT(*) AS n FROM o", $op)['n'] ?? 0);
            $oldest = array_map('dmi_open_row', dmts_all("WITH o AS ($o) SELECT TOP (5) * FROM o ORDER BY since", $op));
            $big = array_map('dmi_open_row', dmts_all("WITH o AS ($o) SELECT TOP (5) * FROM o WHERE amount>0 ORDER BY amount DESC", $op));
            $waiting = (float)(dmts_one("WITH o AS ($o) SELECT SUM(amount) AS s FROM o WHERE amount>0", $op)['s'] ?? 0);
            $scope = ['all'=>false, 'key'=>$ab, 'aliases'=>$al, 'names'=>$al];
            $out['offices'][] = ['office'=>$ab, 'name'=>dmr_main_office_name($ab) ?? $ab, 'received'=>(int)($c['received'] ?? 0), 'released'=>(int)($c['released'] ?? 0),
                'pending'=>$pending, 'amountWaiting'=>round($waiting, 2), 'oldest'=>$oldest, 'biggest'=>$big, 'expected'=>dmi_expected($scope)];
        }
        return $out;
    }, DMI_CACHE_SECONDS, $key);
}
/** Called by notify_tick() on requests. Cheap when nothing is due: a clock check, then one guarded UPDATE a week. */
function dmi_tick(): void {
    try {
        $now = dmi_now();
        $start = $now->modify('monday this week')->setTime(7, 0);
        if ($now < $start || (int)$now->format('N') > 2) return;   // Monday from 07:00 (Tuesday if nobody opened OG on Monday)
        $week = $now->format('o-\WW');
        static $checked = null;
        if ($checked === $week) return;
        $checked = $week;
        try { $claim = og_one("UPDATE dbo.OGI_Settings SET Value=?, UpdatedAt=SYSUTCDATETIME() OUTPUT INSERTED.KeyName AS k WHERE KeyName=N'digest_week' AND Value<>?", [$week, $week]); }
        catch (Throwable) { dmi_ensure(); $claim = null; }
        if (!$claim) {
            $ins = og_one("INSERT INTO dbo.OGI_Settings (KeyName, Value) OUTPUT INSERTED.KeyName AS k SELECT N'digest_week', ? WHERE NOT EXISTS (SELECT 1 FROM dbo.OGI_Settings WHERE KeyName=N'digest_week')", [$week]);
            if (!$ins) return;   // already sent this week
        }
        $ids = dmi_management_ids();
        if ($ids && function_exists('notify_event')) notify_event('dm_digest', [['users', $ids]], null, 'today', null, 'dm_digest:'.$week);
    } catch (Throwable $e) { error_log('OG dmi_tick: '.$e->getMessage()); }
}

/* ======================================================================= 9. staff workload (office heads only) */

/** DMTS has no "office head" flag: DMTS administrators, OG Super Admins and the management list may see it. */
function dmi_can_workload(array $v): bool { return $v['admin'] || $v['management']; }
function dmi_workload(array $v, array $scope, int $period): array {
    if (!dmi_can_workload($v)) og_fail('Staff workload is for office heads (DMTS administrators, Super Admins and the management list).', 403);
    if ($scope['all']) og_fail('Choose one office for staff workload.', 422);
    return dmi_cached('workload', $scope['key'], $period, function () use ($scope, $period) {
        $from = dmi_from($period); $al = $scope['aliases']; $m = dmi_marks($al);
        $acts = dmts_all("SELECT TOP (500) who, MAX(name) AS name, SUM(rec) AS received, SUM(rel) AS released FROM (
                SELECT CAST(h.entered_by AS nvarchar(100)) AS who, CAST(h.entered_by_name AS nvarchar(200)) AS name,
                    CASE WHEN h.action IN ('IN','RECEIVE') THEN 1 ELSE 0 END AS rec, CASE WHEN h.action IN ('OUT','OUTGOING') THEN 1 ELSE 0 END AS rel
                FROM ticket_history h WHERE h.action IN ('IN','RECEIVE','OUT','OUTGOING') AND h.entered_at>=CAST(? AS date) AND ".dmi_norm('h.office_ab')." IN ($m)
                UNION ALL
                SELECT CAST(h.entered_by AS nvarchar(100)), CAST(u.full_name AS nvarchar(200)),
                    CASE WHEN h.action IN ('IN','RECEIVE') THEN 1 ELSE 0 END, CASE WHEN h.action IN ('OUT','OUTGOING') THEN 1 ELSE 0 END
                FROM office_documents_history h LEFT JOIN users u ON CAST(u.id AS nvarchar(100))=CAST(h.entered_by AS nvarchar(100))
                WHERE h.action IN ('IN','RECEIVE','OUT','OUTGOING') AND h.entered_at>=CAST(? AS date) AND ".dmi_norm('h.office_ab')." IN ($m)
            ) a WHERE who IS NOT NULL GROUP BY who", array_merge([$from], $al, [$from], $al));
        [$h, $p] = dmi_holds_sql($scope, $from);
        $hold = dmts_all("WITH h AS ($h) SELECT TOP (500) holder_id, AVG(CAST(mins AS float)) AS avg_m, MAX(mins) AS max_m, SUM(is_open) AS open_n FROM h WHERE office IN ($m) GROUP BY holder_id", array_merge($p, $al));
        $hx = []; foreach ($hold as $r) $hx[(string)$r['holder_id']] = $r;
        $rows = array_map(fn($r) => ['id'=>(string)$r['who'], 'name'=>trim((string)$r['name']) ?: '(unknown)', 'received'=>(int)$r['received'], 'released'=>(int)$r['released'],
            'avgHours'=>isset($hx[(string)$r['who']]) ? round((float)$hx[(string)$r['who']]['avg_m'] / 60, 1) : null,
            'maxDays'=>isset($hx[(string)$r['who']]) ? dmi_days($hx[(string)$r['who']]['max_m']) : null, 'holding'=>(int)($hx[(string)$r['who']]['open_n'] ?? 0)], $acts);
        usort($rows, fn($a, $b) => ($b['received'] + $b['released']) <=> ($a['received'] + $a['released']));
        return ['rows'=>$rows, 'note'=>'Receipts and releases recorded by each person at the office, and the average time between their receipt and the office’s release.'];
    }) + ['scope'=>$scope['label'], 'period'=>$period];
}

/* ======================================================================= offices for the admin picker */

function dmi_offices(): array {
    return dmi_cached('offices', '*', 0, function () {
        $rows = dmts_all("SELECT TOP (400) office, COUNT(*) AS n FROM (
                SELECT ".dmi_norm('h.office_ab')." AS office FROM ticket_history h WHERE h.action IN ('IN','RECEIVE') AND h.entered_at>=CAST(? AS date)
                UNION ALL SELECT ".dmi_norm('h.office_ab')." FROM office_documents_history h WHERE h.action IN ('IN','RECEIVE') AND h.entered_at>=CAST(? AS date)
            ) x WHERE office IS NOT NULL AND office<>'' GROUP BY office ORDER BY office", [dmi_from(365), dmi_from(365)]);
        return ['rows'=>array_map(fn($r) => ['office'=>(string)$r['office'], 'n'=>(int)$r['n']], $rows)];
    }, 6 * 3600)['rows'] ?? [];
}
