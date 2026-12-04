<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.0.6 — Leave Request (phase 5) and Travel Request (phase 6): the shared core.
 *
 * WHERE THE DATA LIVES  The employee portal's tables (dbo.portal_*): with the workspace_database switch off, in the Tracking
 * System database (connection.php 'dmts_database'); v4.6.1, with the switch on, in the workspace database (PGR-WORKSPACE),
 * where script 063 copied the 21 of them once (WS_LEAVE_TRAVEL) — never in PGR-DMTS then. Leave balances, requests, attachments, history, credit movements, Travel Orders and reimbursement links
 * are written on ONE connection, so one approval = one transaction: the request row, its history line, the leave-credit
 * debit and the Travel Order number commit together or not at all. Nothing is written to HRMIS. Sign-in, module access
 * and Administration come from the main connection as everywhere else in PGR-WORKSPACE.
 *
 * WHO MAY DO WHAT (never Administration, never a job title):
 *   HR Manager · PBO · Governor   assignments in dbo.portal_roles (primary / alternate, effective dates, reason)
 *   Department Head               dbo.portal_heads for the applicant's own office (primary, or the alternate when the head
 *                                 is the applicant or inactive); nobody else is guessed
 *   Applicant                     never approves, certifies or decides their own request
 * Every read, attachment, mutation, approval and print re-checks ownership, the assigned role, the current stage and the
 * request's version on the server. The page only shows what the server already allows.
 *
 * SEQUENCES  Leave: Employee → HR Manager → Department Head → Governor.   Travel: Employee → Department Head → PBO → Governor.
 */
/*
 * v4.14.0 - several approvers per office: besides the Department Head (and the old single alternate), dbo.portal_head_approvers
 * (database/074) names other people who may decide at the Department Head step, each for Leave, Travel or both. Any one of them
 * may act; the history and the printout name the person who did, with "<their position>, for the <head's designation>".
 * Nobody the request is about decides it, as before (D6).
 */
require_once __DIR__.'/core.php';
require_once __DIR__.'/dmts.php';
require_once __DIR__.'/identity.php';

const WF_LEAVE_CHAIN  = ['hr', 'head', 'governor'];
const WF_TRAVEL_CHAIN = ['head', 'pbo', 'governor'];
/** What the person holding a stage may decide. 'certify' = HR Manager checks the balance and forwards. */
const WF_DECISIONS = [
    'leave'  => ['hr'=>['certify', 'return', 'decline'], 'head'=>['approve', 'decline', 'return'], 'governor'=>['approve', 'decline', 'return', 'back_to_hr']],
    'travel' => ['head'=>['approve', 'decline', 'return'], 'pbo'=>['approve', 'insufficient', 'return', 'decline'], 'governor'=>['approve', 'decline', 'return']],
];
const WF_ROLES = ['hr_manager'=>'HR Manager', 'hr_staff'=>'HR staff (leave balances)', 'pbo'=>'Provincial Budget Officer', 'governor'=>'Provincial Governor'];
const WF_STAGE_ROLE = ['hr'=>'hr_manager', 'pbo'=>'pbo', 'governor'=>'governor'];
const WF_STAGE_LABEL = ['hr'=>'HR Manager', 'head'=>'Department Head', 'pbo'=>'Provincial Budget Officer', 'governor'=>'Provincial Governor'];
const WF_PART_BYTES = 49152;          // one upload part: below the web server's 64 KB request limit
const WF_SUPPORT_LIMIT = 5242880;     // 5 MB per attachment
const WF_SIGNATURE_LIMIT = 2097152;   // 2 MB per eSignature image
const WF_MAX_FILES = 10;              // attachments per request

/* ------------------------------------------------------------------------------------------------ validation */
function wf_text(array $data, string $key, int $max = 200, bool $required = false, string $label = ''): string {
    $name = $label !== '' ? $label : str_replace('_', ' ', $key);
    $v = $data[$key] ?? '';
    if ($v === null) $v = '';
    if (!is_string($v)) og_fail('Check '.$name.'.');
    $v = trim($v);
    if ($required && $v === '') og_fail('Enter '.$name.'.');
    $len = preg_match('//u', $v) ? intdiv(strlen((string)mb_convert_encoding($v, 'UTF-16LE', 'UTF-8')), 2) : false;   // nvarchar(N) holds N UTF-16 units (an emoji is two): count them the way SQL Server does
    if ($len === false || $len > $max || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $v)) og_fail('Check '.$name.' (maximum '.$max.' characters).');
    return $v;
}
/** At most $max UTF-16 units of the text (what nvarchar($max) holds); never cuts a character in half. */
function wf_clip(string $v, int $max): string {
    $out = ''; $n = 0;
    foreach (preg_split('//u', $v, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) { $w = strlen($ch) >= 4 ? 2 : 1; if ($n + $w > $max) break; $out .= $ch; $n += $w; }
    return $out;
}
function wf_date(mixed $v, string $label = 'date'): string {
    $s = is_string($v) ? $v : '';
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    if (!$d || $d->format('Y-m-d') !== $s || $s < '1900-01-01' || $s > '2199-12-31') og_fail('Enter a valid '.$label.'.');
    return $s;
}
/** "12.5" → 12500 (thousandths) so balances are added and compared as whole numbers, never as floats. */
function wf_units(mixed $v, int $scale = 3): int {
    if (is_int($v)) $v = (string)$v;
    if (is_float($v)) $v = number_format($v, $scale, '.', '');
    if (!is_string($v) || !preg_match('/^\d{1,7}(?:\.\d{1,'.$scale.'})?$/', $v)) og_fail('Enter a non-negative number with at most '.$scale.' decimal places.');
    $p = explode('.', $v);
    return (int)$p[0] * (10 ** $scale) + (int)str_pad($p[1] ?? '', $scale, '0');
}
function wf_decimal(int $v, int $scale = 3): string { return intdiv($v, 10 ** $scale).'.'.str_pad((string)($v % (10 ** $scale)), $scale, '0', STR_PAD_LEFT); }
/** v4.1.0: a signed figure in thousandths ("-1.250"), for the leave card. */
function wf_sdecimal(int $v, int $scale = 3): string { return ($v < 0 ? '-' : '').wf_decimal(abs($v), $scale); }
/** v4.1.0: a calendar month "YYYY-MM" (1900–2199). */
function wf_month(mixed $v, string $label = 'month'): string {
    $s = is_string($v) ? trim($v) : '';
    if (!preg_match('/^(\d{4})-(\d{2})$/', $s, $m) || (int)$m[2] < 1 || (int)$m[2] > 12 || $s < '1900-01' || $s > '2199-12') og_fail('Enter a valid '.$label.' (year and month).');
    return $s;
}
function wf_flag(array $d, string $key): bool { return ($d[$key] ?? false) === true || ($d[$key] ?? null) === 1 || ($d[$key] ?? null) === '1'; }
function wf_json(mixed $v): string { return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); }
function wf_decode(?string $v): array { if ($v === null || $v === '') return []; $x = json_decode($v, true); return is_array($x) ? $x : []; }
function wf_uuid(): string {
    $v = random_bytes(16); $v[6] = chr((ord($v[6]) & 15) | 64); $v[8] = chr((ord($v[8]) & 63) | 128);
    $h = bin2hex($v); return substr($h, 0, 8).'-'.substr($h, 8, 4).'-'.substr($h, 12, 4).'-'.substr($h, 16, 4).'-'.substr($h, 20);
}
function wf_today(): string { return (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d'); }
function wf_check_version(array $row, array $data): void {
    if (!isset($data['version']) || !is_numeric($data['version']) || (int)$data['version'] !== (int)$row['version']) og_fail('This request changed since you opened it. Reload it and look again before you act.', 409);
}
function wf_ref(array $r): string { return ($r['kind'] === 'leave' ? 'LV' : 'TR').'-'.substr((string)$r['created_at'], 0, 4).'-'.str_pad((string)$r['id'], 6, '0', STR_PAD_LEFT); }

/* ------------------------------------------------------------------------------------------------ the database (PGR-DMTS, or PGR-WORKSPACE with the switch on) */
/**
 * The engine's connection. The switch off (no workspace_database in connection.php): the Tracking System's (dmts_db()), as before. v4.6.1, the switch on: a connection of its own to the workspace
 * database (wf_ws_conn), used only once wf_assert_ready() found the 21 tables and the marker 063.copied there; not ready is a 503 for Leave and Travel, never PGR-DMTS instead.
 * v4.6.2, the switch off: wf_assert_not_moved() first, so a line taken out after the move never brings back the old copy.
 */
function wf_db(): mixed {
    static $ready = null;
    if (ws_enabled()) { $c = wf_ws_conn(); wf_assert_ready(); }
    else {
        wf_assert_not_moved();
        if (!dmts_enabled()) og_fail('Leave and Travel use the Tracking System database. Ask IT to set dmts_database in connection.php.', 503);
        try { $c = dmts_db(); }
        catch (DmtsError $e) { og_fail('The Tracking System database could not be reached. Try again in a moment.', 503); }
    }
    if ($ready !== $c) {   // a server whose default 'user options' include NOCOUNT would hide the changed-row counts the versioned UPDATEs rely on
        $st = @sqlsrv_query($c, 'SET NOCOUNT OFF'); if ($st !== false) sqlsrv_free_stmt($st);
        $ready = $c;
    }
    return $c;
}
/**
 * v4.6.2: with the switch off, were Leave and Travel moved? The workspace_database line taken out of connection.php after script 063 would send the engine back to the old copy in PGR-DMTS, which
 * no longer gets what is filed and approved. So it asks the main database whether 063 recorded the copy in PGR-WORKSPACE (ws_lt_moved_at() in app/workspace_db.php). Moved, or a question that
 * fails: a 503, never the old copy. Once per request (the answer is kept, a refusal too).
 */
function wf_assert_not_moved(): void {
    static $refusal = null;   // null: not asked yet; '': not moved; otherwise the 503's message
    if ($refusal === null) {
        $refusal = '';
        try {
            $at = ws_lt_moved_at();
            if ($at !== null) $refusal = 'Leave and Travel were moved to PGR-WORKSPACE on '.substr($at, 0, 16).' UTC, but the workspace_database line is missing from connection.php. '
                .'Ask IT to put the line back (README_v4.6.1). Nothing was read from the old copy in PGR-DMTS.';
        } catch (OgError $e) {
            $refusal = 'Leave and Travel cannot check just now whether they were moved to PGR-WORKSPACE. Try again in a moment; if it stays, ask IT. Nothing was read from PGR-DMTS.';
        }
    }
    if ($refusal !== '') og_fail($refusal, 503);
}
/** v4.6.1: the engine's own connection to the workspace database: the name only from connection.php (ws_db()), the main connection's server and login, kept for the request (a failure too). */
function wf_ws_conn(): mixed {
    static $conn = null, $failed = false;
    if ($conn) return $conn;
    if ($failed || !function_exists('sqlsrv_connect')) og_fail('PGR-WORKSPACE could not be reached for Leave and Travel. Try again in a moment.', 503);
    $c = og_config();
    $conn = @sqlsrv_connect($c['server'], ['Database'=>ws_db(), 'UID'=>$c['username'], 'PWD'=>$c['password'], 'CharacterSet'=>'UTF-8', 'ReturnDatesAsStrings'=>true,
        'TrustServerCertificate'=>(bool)$c['trust_certificate'], 'Encrypt'=>(bool)$c['encrypt'], 'LoginTimeout'=>5]);
    if ($conn === false) { $conn = null; $failed = true; wf_log_sql('connect PGR-WORKSPACE', bin2hex(random_bytes(5))); og_fail('PGR-WORKSPACE could not be reached for Leave and Travel. Try again in a moment.', 503); }
    return $conn;
}
/**
 * v4.6.1: are Leave and Travel ready in the workspace database? Once per request (the answer is kept), on the engine's own connection: one statement asks OBJECT_ID of the 21 tables (WS_LEAVE_TRAVEL) and
 * WS_Migrations as the columns t0 .. t21; when all are there, one more asks for the marker 063.copied (script 063 makes its tables before it copies). Both run with sqlsrv_query directly: wf_query
 * would call wf_db, which calls this. Answer as ws_status(): enabled (the switch), ok (true when the switch is off), db, missing (the tables that are not there, or the marker) and reason ('',
 * 'tables missing', 'copy not recorded', or 'cannot be read by this login' when a statement failed: then they all count as missing).
 */
function wf_status(): array {
    static $status = null;
    if ($status !== null) return $status;
    $db = ws_db();
    if ($db === null) return $status = ['enabled'=>false, 'ok'=>true, 'db'=>null, 'missing'=>[], 'reason'=>''];
    $first = function (string $sql): ?array {   // the first row of the answer; null when the statement failed (logged, never shown)
        $st = sqlsrv_query(wf_ws_conn(), $sql, [], ['QueryTimeout'=>20]);
        if ($st === false) { wf_log_sql('readiness', bin2hex(random_bytes(5))); return null; }
        $row = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC); sqlsrv_free_stmt($st);
        return is_array($row) ? $row : null;
    };
    $tables = array_merge(WS_LEAVE_TRAVEL, ['WS_Migrations']);
    $columns = []; foreach ($tables as $i => $t) $columns[] = "CASE WHEN OBJECT_ID(N'dbo.$t', N'U') IS NULL THEN 0 ELSE 1 END AS t$i";
    $row = $first('SELECT '.implode(', ', $columns));
    if ($row === null) return $status = ['enabled'=>true, 'ok'=>false, 'db'=>$db, 'missing'=>$tables, 'reason'=>'cannot be read by this login'];
    $missing = []; foreach ($tables as $i => $t) if ((int)($row['t'.$i] ?? 0) !== 1) $missing[] = $t;
    if ($missing) return $status = ['enabled'=>true, 'ok'=>false, 'db'=>$db, 'missing'=>$missing, 'reason'=>'tables missing'];
    $mark = $first("SELECT (SELECT AppliedAt FROM dbo.WS_Migrations WHERE KeyName=N'".WS_LEAVE_TRAVEL_COPIED."') AS copied");
    if ($mark === null) return $status = ['enabled'=>true, 'ok'=>false, 'db'=>$db, 'missing'=>[WS_LEAVE_TRAVEL_COPIED], 'reason'=>'cannot be read by this login'];
    $ok = ($mark['copied'] ?? null) !== null;
    return $status = ['enabled'=>true, 'ok'=>$ok, 'db'=>$db, 'missing'=>$ok ? [] : [WS_LEAVE_TRAVEL_COPIED], 'reason'=>$ok ? '' : 'copy not recorded'];
}
/** v4.6.1: with the switch on and Leave and Travel not ready in the workspace database, a 503 that names script 063 (and the first five tables, or the marker). Never falls back to PGR-DMTS. */
function wf_assert_ready(): void {
    $s = wf_status();
    if (!$s['enabled'] || $s['ok']) return;
    if ($s['reason'] === 'copy not recorded') og_fail('Leave and Travel are switched to PGR-WORKSPACE (workspace_database in connection.php), but in ['.$s['db'].'] the copy is not recorded ('.WS_LEAVE_TRAVEL_COPIED.'). '
        .'Ask IT to run database/063_pgr_workspace_leave_travel.sql on it and read its messages. Nothing was read from PGR-DMTS instead.', 503);
    // not "not set up": the login could not read the database, so the next step is its access, not a script (callers tell the two apart by the script's name in the message)
    if ($s['reason'] === 'cannot be read by this login') og_fail('Leave and Travel are switched to PGR-WORKSPACE (workspace_database in connection.php), but ['.$s['db'].'] cannot be read by the SQL login of connection.php just now. '
        .'Try again in a moment; if it stays, ask IT to check that login\'s access to it. Nothing was read from PGR-DMTS instead.', 503);
    $m = $s['missing'];
    og_fail('Leave and Travel are switched to PGR-WORKSPACE (workspace_database in connection.php), but ['.$s['db'].'] is missing '.implode(', ', array_slice($m, 0, 5)).(count($m) > 5 ? ', and '.(count($m) - 5).' more' : '')
        .'. Ask IT to run database/063_pgr_workspace_leave_travel.sql on it. Nothing was read from PGR-DMTS instead.', 503);
}
/** The script that makes the engine's tables, as the next step of a message: 063 on the workspace database with the switch on (v4.6.1), 045 on the Tracking System database with it off. */
function wf_script_hint(): string {
    $db = ws_db();
    return $db !== null ? 'Ask IT to run database/063_pgr_workspace_leave_travel.sql on '.$db : 'Ask IT to run database/045_pgr_leave_travel_dmts.sql on the Tracking System database';
}
/** SQL Server error numbers of the last failed statement (2627/2601 = duplicate key), for callers that retry. */
function wf_last_sql_codes(?array $set = null): array { static $c = []; if ($set !== null) $c = $set; return $c; }
/** Writes SQL Server's errors of the last statement to the private PHP log under the reference $ref (never the values sent) and returns their numbers. */
function wf_log_sql(string $what, string $ref): array {
    $errors = function_exists('sqlsrv_errors') ? (sqlsrv_errors(SQLSRV_ERR_ERRORS) ?: []) : [];
    $codes = [];
    foreach ($errors as $e) {
        $codes[] = (int)($e['code'] ?? 0);
        error_log('OG WF '.$ref.' '.$what.' SQLSTATE='.($e['SQLSTATE'] ?? '').' CODE='.($e['code'] ?? '').' '.trim((string)preg_replace('/^(\[[^\]]*\])+/', '', (string)($e['message'] ?? ''))));
    }
    return $codes;
}
function wf_sql_error(string $what): never {
    $ref = bin2hex(random_bytes(5));
    $codes = wf_log_sql($what, $ref);
    wf_last_sql_codes($codes);
    foreach ($codes as $c) if (in_array($c, [207, 208], true)) og_fail('The Leave and Travel database update is missing. '.wf_script_hint().'. Reference '.$ref.'.', 503);
    og_fail('The Leave and Travel database operation could not be completed. Reference '.$ref.'. Check the private PHP log.', 503);
}
function wf_is_duplicate(): bool { return (bool)array_intersect(wf_last_sql_codes(), [2627, 2601]); }
function wf_query(string $sql, array $params = []): mixed {
    $st = sqlsrv_query(wf_db(), $sql, $params, ['QueryTimeout' => 20]);
    if ($st === false) wf_sql_error('query');
    return $st;
}
function wf_finish(mixed $st): void {
    try { do { $n = sqlsrv_next_result($st); if ($n === false) wf_sql_error('next result'); } while ($n === true); }
    finally { sqlsrv_free_stmt($st); }
}
/**
 * v4.1.0: the decimal / numeric columns of a result. The SQLSRV driver returns them as strings WITHOUT the leading zero below 1
 * ('.500', '-.250', '.000'; its FormatDecimals option exists only from driver 5.6 and an older driver refuses it), which the
 * day arithmetic (wf_units) and the screens would misread: wf_all() puts the zero back.
 */
function wf_decimal_columns(mixed $st): array {
    $m = function_exists('sqlsrv_field_metadata') ? @sqlsrv_field_metadata($st) : false; $out = [];
    foreach (is_array($m) ? $m : [] as $f) if (in_array((int)($f['Type'] ?? 0), [2, 3], true)) $out[] = (string)$f['Name'];   // SQL_NUMERIC = 2, SQL_DECIMAL = 3 (also money)
    return $out;
}
function wf_all(string $sql, array $params = []): array {
    $st = wf_query($sql, $params); $rows = []; $dec = wf_decimal_columns($st);
    try { while (($r = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC)) !== null) {
        if ($r === false) wf_sql_error('fetch');
        foreach ($dec as $k) if (isset($r[$k]) && is_string($r[$k]) && preg_match('/^-?\./', $r[$k])) $r[$k] = preg_replace('/^(-?)\./', '${1}0.', $r[$k]);
        $rows[] = $r;
    } }
    catch (Throwable $e) { sqlsrv_free_stmt($st); throw $e; }
    wf_finish($st);
    return $rows;
}
function wf_one(string $sql, array $params = []): ?array { return wf_all($sql, $params)[0] ?? null; }
function wf_exec(string $sql, array $params = []): void { wf_finish(wf_query($sql, $params)); }
/** Rows changed by the statement (an UPDATE … WHERE version=? has exactly one winner). */
function wf_exec_n(string $sql, array $params = []): int {
    $st = wf_query($sql, $params); $n = sqlsrv_rows_affected($st); wf_finish($st);
    return is_int($n) ? $n : 0;
}
/** Re-entrant transaction on the Tracking System connection; callbacks queued with wf_after_commit() run only after the outermost commit. */
function wf_tx(callable $work): mixed {
    static $depth = 0;
    if ($depth > 0) return $work();
    $c = wf_db();
    if (!sqlsrv_begin_transaction($c)) wf_sql_error('begin transaction');
    $depth = 1; $GLOBALS['wf_after_commit'] = [];
    try {
        $out = $work();
        if (!sqlsrv_commit($c)) wf_sql_error('commit');
    } catch (Throwable $e) { $depth = 0; $GLOBALS['wf_after_commit'] = []; sqlsrv_rollback($c); throw $e; }
    $depth = 0;
    $queue = $GLOBALS['wf_after_commit'] ?? []; $GLOBALS['wf_after_commit'] = [];
    foreach ($queue as $fn) { try { $fn(); } catch (Throwable $e) { error_log('OG WF after-commit: '.$e->getMessage()); } }
    return $out;
}
function wf_after_commit(callable $fn): void { $GLOBALS['wf_after_commit'][] = $fn; }
/** Leave and Travel need the 045 script: refuse with the exact next step instead of a raw SQL error. */
function wf_installed(): void {
    static $ok = false;
    if ($ok) return;
    $r = wf_one("SELECT CASE WHEN OBJECT_ID(N'dbo.portal_roles', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.portal_travel_orders', N'U') IS NOT NULL
        AND OBJECT_ID(N'dbo.portal_budget_reviews', N'U') IS NOT NULL AND COL_LENGTH(N'dbo.portal_requests', N'stage') IS NOT NULL THEN 1 ELSE 0 END AS ok");
    if (empty($r['ok'])) og_fail('Leave and Travel are not set up yet. '.wf_script_hint().' in SQL Server Management Studio.', 503);
    $ok = true;
}
function wf_audit(string $actorId, string $entity, string $id, string $action, mixed $before = null, mixed $after = null): void {
    wf_exec('INSERT dbo.portal_audit(actor_id, entity, entity_id, action, before_json, after_json) VALUES (?,?,?,?,?,?)',
        [$actorId, $entity, mb_substr($id, 0, 100), $action, $before === null ? null : wf_json($before), $after === null ? null : wf_json($after)]);
}

/* ------------------------------------------------------------------------------------------------ the person (portal employee record) */
/** The name parts HRMIS holds for this employee (read-only SELECT, the same table and style as the sign-in profile). */
function wf_name_parts(array $user): array {
    $full = trim((string)($user['full_name'] ?? ''));
    $parts = ['first' => '', 'middle' => '', 'last' => ''];
    try {
        if (!function_exists('pgr_hrmis_people_source')) require_once __DIR__.'/people_dir.php';   // v4.14.0: the PDS name parts (the extension goes with the first name, as on the PDS)
        $r = og_one('SELECT TOP(1) FirstName, MiddleName, Surname, NameExt FROM '.pgr_hrmis_people_source().' WHERE UsersProfileId=?', [(string)$user['hrmis_id']], 'hrmis');
        if ($r && trim((string)($r['FirstName'] ?? '')) !== '') return ['first'=>trim(trim((string)$r['FirstName']).' '.trim((string)($r['NameExt'] ?? ''))), 'middle'=>trim((string)($r['MiddleName'] ?? '')), 'last'=>trim((string)($r['Surname'] ?? ''))];
    } catch (Throwable $e) { /* HRMIS not reachable right now: fall through to the name Workspace already holds */ }
    $w = preg_split('/\s+/u', $full) ?: [];
    if (count($w) >= 2) { $parts['last'] = (string)array_pop($w); $parts['first'] = (string)array_shift($w); $parts['middle'] = implode(' ', $w); }
    else $parts['first'] = $full;
    return $parts;
}
/**
 * The portal employee record of a signed-in Workspace account, created or refreshed from HRMIS-sourced fields and the
 * Tracking System office. Only changed fields are written. Flags of the old portal (is_admin/is_hr/is_budget) are never
 * set here and never read as approver authority. 409 when the account has no HRMIS id or the id is held by another record.
 */
function wf_actor(array $user): array {
    static $cache = [];
    wf_installed();
    $hid = trim((string)($user['hrmis_id'] ?? ''));
    if ($hid === '') og_fail('Leave and Travel need your account to be linked to HRMIS.', 409);
    $id = 'U:'.$hid;
    if (isset($cache[$id])) return $cache[$id];
    [$status, $acct] = pgr_dmts_candidate($user);
    // v4.0.7: the office code the HRMIS login procedure reported at sign-in (og_users.office_ab, script 048) comes first; the
    // linked Tracking System account's office is the fallback for people who have not signed in since the upgrade
    $office = mb_substr(strtoupper(trim((string)($user['office_ab'] ?? ''))), 0, 100);
    if ($office === 'DEFAULT') $office = '';
    if ($office === '' && $acct && (int)($acct['is_active'] ?? 0) === 1) $office = mb_substr(strtoupper(trim((string)$acct['office_ab'])), 0, 100);
    if ($office === 'DEFAULT') $office = '';
    $row = wf_one('SELECT * FROM dbo.portal_employees WHERE id=?', [$id]);
    if ($row && !(int)$row['is_active']) og_fail('Your Leave and Travel access is inactive. Contact HR.', 403);
    $dept = mb_substr(trim((string)($user['department'] ?? '')), 0, 200); $pos = mb_substr(trim((string)($user['position'] ?? '')), 0, 200);
    $uname = mb_substr((string)($user['username'] ?? ''), 0, 150);
    $needs = !$row || ($row['full_name'] ?? '') !== mb_substr((string)$user['full_name'], 0, 310) || ($uname !== '' && ($row['username'] ?? '') !== $uname)
        || ($office !== '' && ($row['office_ab'] ?? '') !== $office) || ($dept !== '' && ($row['department'] ?? '') !== $dept) || ($pos !== '' && ($row['position'] ?? '') !== $pos)
        || ($row && trim((string)$row['last_name']) === '');
    if ($needs) {
        $n = wf_name_parts($user);
        $row = wf_tx(function () use ($id, $user, $office, $dept, $pos, $uname, $n) {
            $old = wf_one('SELECT * FROM dbo.portal_employees WITH (UPDLOCK, HOLDLOCK) WHERE id=?', [$id]);
            if ($old && !(int)$old['is_active']) og_fail('Your Leave and Travel access is inactive. Contact HR.', 403);
            if ($uname !== '') {
                $dup = wf_one('SELECT TOP (1) id FROM dbo.portal_employees WHERE username=? AND id<>?', [$uname, $id]);
                if ($dup) og_fail('Another Leave and Travel record uses your HRMIS username. An administrator must resolve it in Users & Access Rights before you can file.', 409);
            }
            $name = mb_substr((string)$user['full_name'], 0, 310);
            if (!$old) wf_exec('INSERT dbo.portal_employees(id, username, first_name, middle_name, last_name, full_name, office_ab, department, position) VALUES (?,?,?,?,?,?,?,?,?)',
                [$id, $uname !== '' ? $uname : null, mb_substr($n['first'], 0, 100), mb_substr($n['middle'], 0, 100), mb_substr($n['last'], 0, 100), $name, $office, $dept, $pos]);
            else wf_exec('UPDATE dbo.portal_employees SET username=COALESCE(?, username), first_name=?, middle_name=?, last_name=?, full_name=?, office_ab=CASE WHEN ?=\'\' THEN office_ab ELSE ? END,
                department=CASE WHEN ?=\'\' THEN department ELSE ? END, position=CASE WHEN ?=\'\' THEN position ELSE ? END, version=version+1, updated_at=SYSUTCDATETIME() WHERE id=?',
                [$uname !== '' ? $uname : null, mb_substr($n['first'], 0, 100), mb_substr($n['middle'], 0, 100), mb_substr($n['last'], 0, 100), $name, $office, $office, $dept, $dept, $pos, $pos, $id]);
            return wf_one('SELECT * FROM dbo.portal_employees WHERE id=?', [$id]);
        });
    }
    $row['hrmis_id'] = $hid; $row['og_user_id'] = (int)$user['id']; $row['dmts_status'] = $status;
    return $cache[$id] = $row;
}
/** Another person's portal record, created from the Workspace account when they have none yet (approver assignments). */
function wf_import_person(array $ogUser): array {
    $id = 'U:'.trim((string)$ogUser['hrmis_id']);
    $row = wf_one('SELECT * FROM dbo.portal_employees WHERE id=?', [$id]);
    if ($row) return $row;
    $n = is_array($ogUser['_parts'] ?? null) ? $ogUser['_parts'] : wf_name_parts($ogUser);   // v4.0.9: the caller may already hold the name parts (read before the transaction)
    $uname = mb_substr((string)($ogUser['username'] ?? ''), 0, 150);
    $dup = $uname !== '' ? wf_one('SELECT TOP (1) id FROM dbo.portal_employees WHERE username=? AND id<>?', [$uname, $id]) : null;
    wf_exec('INSERT dbo.portal_employees(id, username, first_name, middle_name, last_name, full_name, department, position) VALUES (?,?,?,?,?,?,?,?)',
        [$id, $dup ? null : ($uname !== '' ? $uname : null), mb_substr($n['first'], 0, 100), mb_substr($n['middle'], 0, 100), mb_substr($n['last'], 0, 100), mb_substr((string)$ogUser['full_name'], 0, 310),
         mb_substr((string)($ogUser['department'] ?? ''), 0, 200), mb_substr((string)($ogUser['position'] ?? ''), 0, 200)]);
    return wf_one('SELECT * FROM dbo.portal_employees WHERE id=?', [$id]) ?? og_fail('The employee record could not be created.', 503);
}
function wf_snapshot(array $e): array {
    return ['id'=>(string)$e['id'], 'first_name'=>(string)$e['first_name'], 'middle_name'=>(string)$e['middle_name'], 'last_name'=>(string)$e['last_name'], 'full_name'=>(string)$e['full_name'],
        'position'=>(string)$e['position'], 'department'=>(string)$e['department'], 'office_ab'=>(string)$e['office_ab'], 'contact'=>(string)($e['contact'] ?? '')];
}

/* ------------------------------------------------------------------------------------------------ who holds which role */
function wf_role_rows(string $role): array {
    $t = wf_today();
    return wf_all("SELECT r.id, r.role, r.employee_id, r.holder, r.designation, r.reason, e.full_name, e.position
        FROM dbo.portal_roles r JOIN dbo.portal_employees e ON e.id=r.employee_id
        WHERE r.role=? AND r.deleted=0 AND r.is_active=1 AND e.is_active=1
          AND (r.effective_from IS NULL OR r.effective_from<=?) AND (r.effective_to IS NULL OR r.effective_to>=?)
        ORDER BY CASE r.holder WHEN 'primary' THEN 0 ELSE 1 END, e.full_name", [$role, $t, $t]);
}
/** People who may act in this role right now, minus the people a request is about (the applicant never decides their own request; v4.3.0: nor a traveller, D6). */
function wf_role_holders(string $role, string|array|null $except = null): array {
    $ex = $except === null ? [] : array_map('strval', (array)$except);
    return array_values(array_filter(wf_role_rows($role), fn($r) => !in_array((string)$r['employee_id'], $ex, true)));
}
function wf_has_role(string $employeeId, string $role): bool {
    foreach (wf_role_rows($role) as $r) if ((string)$r['employee_id'] === $employeeId) return true;
    return false;
}
/** The head assignment of one office for Leave or Travel with the people it names (active today), or null. */
function wf_head_row(string $office, string $kind): ?array {
    $t = wf_today();
    return wf_one("SELECT h.id, h.employee_id, h.alternate_id, h.designation, e.full_name, e.is_active AS emp_active, a.full_name AS alt_name, a.position AS alt_position, a.is_active AS alt_active
        FROM dbo.portal_heads h JOIN dbo.portal_employees e ON e.id=h.employee_id LEFT JOIN dbo.portal_employees a ON a.id=h.alternate_id
        WHERE UPPER(h.office_ab)=? AND h.kind=? AND h.deleted=0 AND h.is_active=1 AND (h.effective_from IS NULL OR h.effective_from<=?) AND (h.effective_to IS NULL OR h.effective_to>=?)",
        [strtoupper(trim($office)), $kind, $t, $t]);
}
/**
 * Who is the head of a request's applicant, given the assignment row: the head, or the alternate when the head is the applicant, a
 * traveller of the request (v4.3.0, D6) or inactive. $excluded: the applicant's id, or the list of the people the request is about with the applicant first.
 */
/** v4.14.0: is dbo.portal_head_approvers there (database/074)? Asked once per request; before 074 nobody but the head and the alternate approves. */
function wf_approvers_ready(bool $recheck = false): bool {
    static $ok = null;
    if ($ok === null || $recheck) { $r = wf_one("SELECT CASE WHEN OBJECT_ID(N'dbo.portal_head_approvers', N'U') IS NULL THEN 0 ELSE 1 END AS ok"); $ok = (int)($r['ok'] ?? 0) === 1; }
    return $ok;
}
/** v4.14.0: the other people assigned to approve for the Department Head of an office, for Leave or Travel (switched on, not removed). */
function wf_head_approvers(string $office, string $kind): array {
    if (!wf_approvers_ready()) return [];
    $col = $kind === 'leave' ? 'for_leave' : 'for_travel';   // a fixed column name, never input
    return wf_all("SELECT a.id, a.employee_id, e.full_name, e.position, e.is_active AS emp_active FROM dbo.portal_head_approvers a JOIN dbo.portal_employees e ON e.id=a.employee_id
        WHERE UPPER(a.office_ab)=? AND a.$col=1 AND a.deleted=0 AND a.is_active=1 ORDER BY e.full_name, a.id", [strtoupper(trim($office))]);
}
/** v4.14.0: the offices where this person decides the Department Head step of Leave or Travel: as the head, the old alternate or an approver. */
function wf_head_offices_of(string $employeeId, string $kind): array {
    $sql = 'SELECT UPPER(office_ab) AS office FROM dbo.portal_heads WHERE kind=? AND deleted=0 AND is_active=1 AND (employee_id=? OR alternate_id=?)';
    $p = [$kind, $employeeId, $employeeId];
    if (wf_approvers_ready()) { $sql .= ' UNION SELECT UPPER(office_ab) FROM dbo.portal_head_approvers WHERE deleted=0 AND is_active=1 AND employee_id=? AND '.($kind === 'leave' ? 'for_leave' : 'for_travel').'=1'; $p[] = $employeeId; }
    return array_values(array_unique(array_column(wf_all($sql, $p), 'office')));
}
/** v4.14.0: this person's line among the people who may act at the Department Head step (wf_pick_head's 'people'), or null. */
function wf_head_person(array $h, string $employeeId): ?array {
    foreach ((array)($h['people'] ?? []) as $p) if ((string)$p['id'] === $employeeId) return $p;
    return null;
}
function wf_pick_head(?array $h, string $office, string $kind, string|array $excluded, ?array $approvers = null): array {
    $ex = array_values(array_map('strval', (array)$excluded)); $applicantId = $ex[0] ?? '';
    if (!$h) return ['ok'=>false, 'why'=>'No Department Head is assigned for '.$office.' ('.($kind === 'leave' ? 'Leave' : 'Travel').'). Ask an administrator to assign one in Administration → Leave & Travel approvers.'];
    // v4.14.0: everyone who may act, the head first: the head, the old single alternate, then the approvers of the office (database/074)
    $des = (string)$h['designation']; $people = []; $seen = [];
    $add = function (string $id, string $name, string $designation, string $via) use (&$people, &$seen, $ex, $h): void {
        if ($id === '' || isset($seen[$id]) || in_array($id, $ex, true)) return;
        $seen[$id] = true;
        $people[] = ['id'=>$id, 'name'=>$name, 'designation'=>wf_clip($designation, 200), 'assignment_id'=>(int)$h['id'], 'via'=>$via];
    };
    if ((int)$h['emp_active'] === 1) $add((string)$h['employee_id'], (string)$h['full_name'], $des, 'primary');
    $altId = (string)($h['alternate_id'] ?? '');
    if ($altId !== '' && (int)($h['alt_active'] ?? 0) === 1) { $pos = trim((string)($h['alt_position'] ?? '')); $add($altId, (string)$h['alt_name'], $pos !== '' ? $pos : 'Acting '.$des, 'alternate'); }
    foreach ($approvers ?? wf_head_approvers($office, $kind) as $a) {
        if ((int)$a['emp_active'] !== 1) continue;
        $pos = trim((string)$a['position']);
        $add((string)$a['employee_id'], (string)$a['full_name'], ($pos !== '' ? $pos.', for the ' : 'For the ').$des, 'approver');
    }
    if (!$people)
        return ['ok'=>false, 'why'=>(string)$h['employee_id'] !== $applicantId && in_array((string)$h['employee_id'], $ex, true)
            ? 'The Department Head of '.$office.' travels on this request and no other approver is assigned for the office. Ask an administrator to add an approver in Administration > Leave & Travel approvers.'
            : 'The Department Head of '.$office.' is unavailable or is the applicant, and no other approver is assigned for the office. Ask an administrator to add an approver in Administration > Leave & Travel approvers.'];
    return ['ok'=>true, 'head'=>$people[0], 'people'=>$people];
}
/** The Department Head of an office for Leave or Travel (see wf_pick_head). Nobody is guessed: no assignment = no head. */
function wf_resolve_head(string $office, string $kind, string|array $excluded): array {
    $office = strtoupper(trim($office));
    if ($office === '') return ['ok'=>false, 'why'=>'Your department is not set on your account. Ask your administrator to set it before you submit.'];
    return wf_pick_head(wf_head_row($office, $kind), $office, $kind, $excluded);
}
function wf_chain(string $kind): array { return $kind === 'leave' ? WF_LEAVE_CHAIN : WF_TRAVEL_CHAIN; }
/** Can this request be routed through every stage of its sequence? Returns [] when yes, otherwise the plain-language problems (nothing is approved by default). */
function wf_route_problems(string $kind, array $applicant, array $travellerIds = []): array {
    $problems = []; $me = (string)$applicant['id'];
    $ex = array_values(array_unique(array_merge([$me], array_map('strval', $travellerIds))));   // v4.3.0: nobody the request is about decides it (D6)
    foreach (wf_chain($kind) as $stage) {
        if ($stage === 'head') { $h = wf_resolve_head((string)$applicant['office_ab'], $kind, $ex); if (!$h['ok']) $problems[] = $h['why']; continue; }
        $role = WF_STAGE_ROLE[$stage];
        if (wf_role_holders($role, $me) && !wf_role_holders($role, $ex)) { $problems[] = 'No '.WF_ROLES[$role].' is assigned who is not travelling on this request. Ask an administrator to assign one in Administration → Leave & Travel approvers.'; continue; }
        if (!wf_role_holders($role, $me)) {
            $problems[] = $stage === 'governor' && wf_has_role($me, 'governor')
                ? 'The Governor’s own request needs another authorized approver (for example an Officer-in-Charge). Ask an administrator to assign an alternate, or use the authorized manual approval process.'
                : 'No '.WF_ROLES[$role].' is assigned'.(wf_has_role($me, $role) ? ' other than you' : '').'. Ask an administrator to assign one in Administration → Leave & Travel approvers.';
        }
    }
    return $problems;
}
/** May this person act at this stage of this request right now? Returns '' when yes, otherwise why not. */
function wf_stage_actor_problem(array $actor, array $r, string $stage): string {
    $me = (string)$actor['id'];
    if ($me === (string)$r['employee_id']) return 'You cannot decide your own request.';
    $people = wf_request_people($r);
    if (in_array($me, $people, true)) return 'You cannot decide a request you travel in.';   // v4.3.0 (D6)
    if ($stage === 'head') {
        $h = wf_resolve_head((string)$r['office_ab'], (string)$r['kind'], $people);
        if (!$h['ok']) return $h['why'];
        return wf_head_person($h, $me) ? '' : 'Only the Department Head of this office or an approver assigned for it can act at this step.';
    }
    $role = WF_STAGE_ROLE[$stage] ?? null;
    if ($role === null) return 'This step cannot be decided here.';
    return wf_has_role($me, $role) ? '' : 'Only the assigned '.WF_ROLES[$role].' can act at this step.';
}

/* ------------------------------------------------------------------------------------------------ requests, history, labels */
function wf_request(int $id, bool $lock = false): array {
    $r = $id > 0 ? wf_one('SELECT * FROM dbo.portal_requests'.($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '').' WHERE id=?', [$id]) : null;
    if (!$r) og_fail('Request not found.', 404);
    return $r;
}
function wf_stage_of(array $r): string { return (string)($r['stage'] ?? ''); }
function wf_status_label(array $r): string {
    $st = (string)$r['status']; $stage = wf_stage_of($r);
    if ($stage === 'legacy_review') return 'Filed in the old portal — withdraw and file again';
    return match ($st) {
        'draft' => 'Draft', 'returned' => 'Returned for correction', 'declined' => 'Disapproved', 'cancelled' => 'Cancelled', 'approved' => 'Approved',
        'cancel_pending' => !empty(wf_decode((string)($r['payload'] ?? ''))['removal']) ? 'Removal of a traveller waiting for the Governor' : 'Cancellation waiting for the Governor',   // v4.3.0
        default => 'Waiting for '.(WF_STAGE_LABEL[$stage] ?? 'review'),
    };
}
function wf_history(int $requestId): array {
    return wf_all('SELECT id, request_id, revision, action, actor_id, actor_name, designation, signature_id, remarks, created_at, from_status, to_status, from_stage, to_stage FROM dbo.portal_actions WHERE request_id=? ORDER BY id', [$requestId]);
}
/** One history line (actor, time, old and new state, remarks). Called inside the transaction that changes the request. */
function wf_log(array $actor, array $r, string $action, string $remarks = '', ?string $signature = null, ?string $designation = null, array $to = []): void {
    wf_exec('INSERT dbo.portal_actions(request_id, revision, action, actor_id, actor_name, designation, signature_id, remarks, from_status, to_status, from_stage, to_stage, request_version) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [(int)$r['id'], (int)($to['revision'] ?? $r['revision']), $action, (string)$actor['id'], mb_substr((string)$actor['full_name'], 0, 310), mb_substr($designation ?? (string)$actor['position'], 0, 200), $signature, mb_substr($remarks, 0, 1500),
         (string)$r['status'], $to['status'] ?? (string)$r['status'], $r['stage'] !== null ? (string)$r['stage'] : null, array_key_exists('stage', $to) ? $to['stage'] : ($r['stage'] !== null ? (string)$r['stage'] : null), (int)$r['version'] + (isset($to['bump']) ? 1 : 0)]);
}
function wf_reached_stage(int $requestId, string $stage): bool {
    return (bool)wf_one('SELECT TOP (1) id FROM dbo.portal_actions WHERE request_id=? AND to_stage=?', [$requestId, $stage]);
}
function wf_acted(int $requestId, string $employeeId): bool {
    return (bool)wf_one('SELECT TOP (1) id FROM dbo.portal_actions WHERE request_id=? AND actor_id=?', [$requestId, $employeeId]);
}
/**
 * May this person READ the request (details, history, attachments, print)? The applicant; anyone who acted on it; the
 * Department Head / HR Manager / PBO / Governor once the request has REACHED their step (then and afterwards).
 * Drafts are the applicant's alone; a returned request is also readable by those who acted on it. Administration alone gives no reading right.
 */
function wf_can_view(array $actor, array $r): bool {
    $me = (string)$actor['id'];
    if ($me === (string)$r['employee_id']) return true;
    if ((string)$r['status'] === 'draft') return false;   // a draft (also one the applicant took back) is the applicant's alone, whoever acted on an earlier version
    if ((string)$r['kind'] === 'travel' && wf_is_traveller($me, (int)$r['id'])) return true;   // v4.3.0: a traveller reads the request and its Travel Order (never edits it)
    if ((string)$r['status'] === 'returned' && !wf_acted((int)$r['id'], $me)) return false;   // a returned request stays readable to the people who acted on it
    if (wf_acted((int)$r['id'], $me)) return true;
    $id = (int)$r['id']; $kind = (string)$r['kind'];
    foreach (wf_chain($kind) as $stage) {
        if (!wf_reached_stage($id, $stage)) continue;
        if ($stage === 'head') { $h = wf_resolve_head((string)$r['office_ab'], $kind, wf_request_people($r)); if ($h['ok'] && wf_head_person($h, $me)) return true; continue; }
        if (wf_has_role($me, WF_STAGE_ROLE[$stage])) return true;
    }
    return false;
}
function wf_view_request(array $actor, int $id, bool $lock = false): array {
    $r = wf_request($id, $lock);
    if (!wf_can_view($actor, $r)) og_fail('Request not found.', 404);   // the same answer as a missing id: no cross-user disclosure
    return $r;
}
/** Who currently has the request in hand (for the applicant's dashboard): a role name, never a hidden assignment. */
function wf_waiting_for(array $r): string {
    $stage = wf_stage_of($r);
    if (in_array((string)$r['status'], ['submitted', 'pending_approval', 'cancel_pending'], true) && isset(WF_STAGE_LABEL[$stage])) return WF_STAGE_LABEL[$stage];
    return '';
}

/* ------------------------------------------------------------------------------------------------ notifications (after the commit, never fatal) */
/** og_users ids of portal employee ids ('U:<hrmis id>'). */
function wf_og_ids(array $employeeIds): array {
    $h = []; foreach ($employeeIds as $e) if (str_starts_with((string)$e, 'U:')) $h[substr((string)$e, 2)] = true;
    if (!$h) return [];
    $list = array_keys($h); $marks = implode(',', array_fill(0, count($list), '?'));
    try { return array_map('intval', array_column(og_all("SELECT id FROM dbo.og_users WHERE hrmis_id IN ($marks)", array_map('strval', $list)), 'id')); }
    catch (Throwable $e) { return []; }
}
/** $stageRecipients: portal employee ids who now hold the step; $ownerId: the applicant (for updates). */
function wf_notify(string $kind, string $type, array $employeeIds, int $requestId, int $revision, string $dedupe, ?int $actorOgId): void {
    if (!$employeeIds || !function_exists('notify_event')) return;
    $ids = wf_og_ids($employeeIds);
    if (!$ids) return;
    $route = ($kind === 'leave' ? 'lv/' : 'tr/').$requestId;
    wf_after_commit(function () use ($type, $ids, $requestId, $route, $actorOgId, $dedupe) { notify_event($type, [['users', $ids]], $requestId, $route, $actorOgId, $dedupe); });   // a LIST of recipient rules, as notify_event() documents
}
/** The people to tell about the step the request just reached. */
function wf_stage_people(array $r, string $stage): array {
    if ($stage === 'head') { $h = wf_resolve_head((string)$r['office_ab'], (string)$r['kind'], wf_request_people($r)); return $h['ok'] ? array_column($h['people'], 'id') : []; }
    $role = WF_STAGE_ROLE[$stage] ?? null;
    return $role ? array_column(wf_role_holders($role, wf_request_people($r)), 'employee_id') : [];
}

/** The designation printed with an action: the Department Head's own title, or the role's designation (Governor is always "Provincial Governor"). */
function wf_actor_designation(array $actor, string $stage, array $r): string {
    if ($stage === 'head') { $h = wf_resolve_head((string)$r['office_ab'], (string)$r['kind'], wf_request_people($r)); if ($h['ok'] && ($p = wf_head_person($h, (string)$actor['id']))) return (string)$p['designation']; }
    $role = WF_STAGE_ROLE[$stage] ?? null;
    if ($role !== null) foreach (wf_role_rows($role) as $x) if ((string)$x['employee_id'] === (string)$actor['id']) {
        if ($role === 'governor') return 'Provincial Governor';
        return trim((string)$x['designation']) !== '' ? (string)$x['designation'] : WF_ROLES[$role];
    }
    return (string)$actor['position'];
}

/* ------------------------------------------------------------------------------------------------ the generic transition */
/**
 * Applies one transition under the request's lock. $o = ['status'=>, 'stage'=>?string, 'action'=>, 'payload'=>?array, 'certification'=>array|null|false(keep),
 * 'head_id'=>?, 'revision_bump'=>bool, 'submitted_at'=>bool]. The UPDATE names the version the caller saw: if anything else changed the row
 * since it was locked and read (impossible under the lock, kept as a second guard) the whole action is refused.
 */
function wf_apply(array $actor, array $r, array $o, string $remarks = '', ?string $signature = null, ?string $designation = null): array {
    $payload = array_key_exists('payload', $o) && $o['payload'] !== null ? $o['payload'] : wf_decode((string)$r['payload']);
    $cert = array_key_exists('certification', $o) ? ($o['certification'] === false ? $r['certification'] : ($o['certification'] === null ? null : wf_json($o['certification']))) : $r['certification'];
    $rev = (int)$r['revision'] + (!empty($o['revision_bump']) ? 1 : 0);
    $headId = array_key_exists('head_id', $o) ? $o['head_id'] : ($r['head_id'] ?? null);
    $n = wf_exec_n('UPDATE dbo.portal_requests SET status=?, stage=?, payload=?, certification=?, head_id=?, revision=?, flow_version=?, '.(!empty($o['submitted_at']) ? 'submitted_at=SYSUTCDATETIME(), ' : '').'version=version+1, updated_at=SYSUTCDATETIME() WHERE id=? AND version=?',
        [$o['status'], $o['stage'] ?? null, wf_json($payload), $cert, $headId, $rev, 2, (int)$r['id'], (int)$r['version']]);
    if ($n !== 1) og_fail('This request changed while you were acting. Reload it and look again.', 409);
    wf_log($actor, $r, (string)$o['action'], $remarks, $signature, $designation, ['status'=>$o['status'], 'stage'=>$o['stage'] ?? null, 'bump'=>1, 'revision'=>$rev]);
    return wf_request((int)$r['id']);
}
/** The decision that applies to a request at its present stage, validated for who is acting. Throws the specific reason. */
function wf_decision_gate(array $actor, array $r, string $decision): string {
    $kind = (string)$r['kind']; $stage = wf_stage_of($r); $status = (string)$r['status'];
    if ((int)$r['flow_version'] !== 2 || $stage === 'legacy_review') og_fail('This request was filed in the old portal. Its owner must withdraw it and file it again before it can be decided here.', 409);
    if ($status === 'cancel_pending') {
        if (!in_array($decision, ['approve_cancel', 'decline_cancel'], true)) og_fail('This decision is not available for the request’s present step.', 409);
        $why = wf_stage_actor_problem($actor, $r, 'governor'); if ($why !== '') og_fail($why, 403);
        return 'cancel';
    }
    if (!in_array($status, ['submitted', 'pending_approval'], true) || !in_array($stage, wf_chain($kind), true)) og_fail('This request is not waiting for a decision.', 409);
    if (!in_array($decision, WF_DECISIONS[$kind][$stage], true)) og_fail('This decision is not available at the request’s present step ('.(WF_STAGE_LABEL[$stage] ?? $stage).').', 409);
    $why = wf_stage_actor_problem($actor, $r, $stage); if ($why !== '') og_fail($why, 403);
    return $stage;
}

require_once __DIR__.'/wf_group.php';   // v4.3.0: the travellers of a request (database/055); Leave never touches the new table
