<?php
declare(strict_types=1);
require_once __DIR__.'/workspace_db.php';   // v4.6.0: the workspace_database switch and the table-name rewrite (constants and functions only)

final class OgError extends RuntimeException {
    public function __construct(string $message, public int $status = 400) { parent::__construct($message); }
}
function og_fail(string $message, int $status = 400): never { throw new OgError($message, $status); }
const OG_VERSION = '4.6.3';     // shown to open apps: when the server has a newer one, they offer "Tap to refresh"
function og_config(): array { static $config; return $config ??= require dirname(__DIR__).'/connection.php'; }
function og_json(mixed $value): string {
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}
function og_html(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function og_text(array $data, string $key, int $max = 150, bool $required = false): string {
    $value = $data[$key] ?? '';
    if (!is_string($value)) og_fail('Check the '.$key.' field.');
    $value = trim($value);
    $length = preg_match_all('/./us', $value);
    if ($length === false || $length > $max || ($required && $value === '') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
        og_fail('Check the '.$key.' field (maximum '.$max.' characters).');
    }
    return $value;
}
function og_id(mixed $id): int {
    if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,9}$/', (string)$id) || (int)$id > 2147483647) og_fail('Choose a valid user.');
    return (int)$id;
}
function og_like(string $value): string { return '%'.str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $value).'%'; }
function og_sql_error(string $operation): never {
    $reference = bin2hex(random_bytes(5));
    $errors = function_exists('sqlsrv_errors') ? (sqlsrv_errors(SQLSRV_ERR_ERRORS) ?: []) : [];
    $detail = [];
    foreach ($errors as $error) {
        // SQL Server's message names the object/column at fault (e.g. "Invalid column name 'Channel'").
        // Bound values, passwords and result rows are never logged.
        $message = preg_replace('/^(\[[^\]]*\])+/', '', (string)($error['message'] ?? ''));
        $detail[] = 'SQLSTATE '.($error['SQLSTATE'] ?? '').' / '.($error['code'] ?? '').': '.trim($message);
        error_log('OG '.$reference.' '.$operation.' SQLSTATE='.($error['SQLSTATE'] ?? '').' CODE='.($error['code'] ?? '').' '.trim($message));
    }
    $GLOBALS['og_last_sql_error'] = implode(' | ', array_slice($detail, 0, 2));
    // A missing column/table (SQL Server 207/208) always means the database scripts are behind the code: say so plainly.
    foreach ($errors as $error) {
        if (in_array((int)($error['code'] ?? 0), [207, 208], true) && preg_match("/'([^']+)'/", (string)($error['message'] ?? ''), $m)) {
            og_fail('The database is missing "'.$m[1].'". Run the scripts in the database folder again (001, then 002) in SQL Server Management Studio, then reload. Reference '.$reference.'.', 503);
        }
    }   // for tools that report per-row reasons (import)
    // Pre-launch troubleshooting: set 'show_database_errors' => true in connection.php to see the cause on screen.
    // Turn it off again before going live.
    // Super Admins always see SQL Server's reason (it names the table / constraint, never the values typed in).
    $show = (!empty(og_config()['show_database_errors']) || ($GLOBALS['og_current_role'] ?? '') === 'super_admin') && $detail;
    og_fail('The database operation could not be completed. Reference '.$reference.'.'
        .($show ? ' Details: '.implode(' | ', array_slice($detail, 0, 2)) : ' Check the private PHP log.'), 503);
}
function og_db(string $name = 'main'): mixed {
    static $connections = [];
    if (isset($connections[$name])) return $connections[$name];
    if (!function_exists('sqlsrv_connect')) og_fail('The SQLSRV PHP extension is required on this server.', 503);
    $config = og_config();
    if (!in_array($name, ['main', 'hrmis'], true)) og_fail('Unknown database.', 500);
    $connection = sqlsrv_connect($config['server'], [
        'Database' => $name === 'main' ? $config['database'] : $config['hrmis_database'],
        'UID' => $config['username'], 'PWD' => $config['password'],
        'CharacterSet' => 'UTF-8', 'ReturnDatesAsStrings' => true,
        'TrustServerCertificate' => (bool)$config['trust_certificate'],
        'Encrypt' => (bool)$config['encrypt'], 'LoginTimeout' => 5,
    ]);
    if ($connection === false) og_sql_error('connect '.$name);
    return $connections[$name] = $connection;
}
function og_query(string $sql, array $params = [], string $name = 'main'): mixed {
    if ($name === 'main') $sql = ws_sql($sql);   // v4.6.0: the one place every statement of the main connection passes: the moved tables and PRJ_ go where the workspace_database switch says (a bad name is a 503 here, before anything is sent)
    $statement = sqlsrv_query(og_db($name), $sql, $params, ['QueryTimeout' => 20]);
    if ($statement === false) og_sql_error('query '.$name);
    return $statement;
}
function og_finish(mixed $statement): void {
    try {
        do { $next = sqlsrv_next_result($statement); if ($next === false) og_sql_error('next result'); }
        while ($next === true);
    } finally { sqlsrv_free_stmt($statement); }
}
function og_all(string $sql, array $params = [], string $name = 'main'): array {
    $statement = og_query($sql, $params, $name);
    $rows = [];
    try {
        while (($row = sqlsrv_fetch_array($statement, SQLSRV_FETCH_ASSOC)) !== null) {
            if ($row === false) og_sql_error('fetch '.$name);
            $rows[] = $row;
        }
    } catch (Throwable $error) { sqlsrv_free_stmt($statement); throw $error; }
    og_finish($statement);
    return $rows;
}
function og_one(string $sql, array $params = [], string $name = 'main'): ?array { return og_all($sql, $params, $name)[0] ?? null; }
function og_exec(string $sql, array $params = []): void { og_finish(og_query($sql, $params)); }
/**
 * v5.4.0: runs a stored procedure of the Workspace database (dbo.usp_*) with NAMED parameters and returns the rows of its first
 * result set ([] when it returns none). The pattern for every module (see database/081): procedures own the data rules; a THROW
 * 51000-51999 is a rule a person can read and comes back as og_fail with that message (51403 -> 403, 51404 -> 404, 51429 -> 429,
 * other 514xx -> 422, the rest -> 409). Any other SQL error goes to og_sql_error (logged, generic 503). Values are never logged.
 */
function og_proc(string $name, array $params = []): array {
    if (!preg_match('/^usp_[A-Za-z0-9_]{1,100}$/D', $name)) og_fail('Unknown procedure.', 500);
    $parts = []; $values = [];
    foreach ($params as $key => $value) {
        if (!is_string($key) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $key)) og_fail('Unknown procedure parameter.', 500);
        $parts[] = '@'.$key.'=?';
        $values[] = is_bool($value) ? ($value ? 1 : 0) : (is_int($value) || is_float($value) || is_string($value) || $value === null ? $value : og_fail('Unknown procedure parameter.', 500));
    }
    $sql = 'EXEC '.ws_catalog().'dbo.'.$name.($parts ? ' '.implode(', ', $parts) : '');
    $stmt = sqlsrv_query(og_db('main'), $sql, $values, ['QueryTimeout' => 20]);
    if ($stmt === false) og_proc_error('proc '.$name);
    $rows = [];
    try {
        while (sqlsrv_num_fields($stmt) === 0) {          // statements without columns before the first result set
            $next = sqlsrv_next_result($stmt);
            if ($next === false) og_proc_error('proc '.$name, $stmt);
            if ($next === null) { sqlsrv_free_stmt($stmt); return []; }
        }
        while (($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) !== null) {
            if ($row === false) og_proc_error('proc '.$name, $stmt);
            $rows[] = $row;
        }
        do {                                              // drain: a THROW after the rows surfaces here
            $next = sqlsrv_next_result($stmt);
            if ($next === false) og_proc_error('proc '.$name, $stmt);
        } while ($next === true);
    } catch (Throwable $e) { if (is_resource($stmt)) @sqlsrv_free_stmt($stmt); throw $e; }
    sqlsrv_free_stmt($stmt);
    return $rows;
}
function og_proc_error(string $operation, mixed $stmt = null): never {
    $errors = sqlsrv_errors(SQLSRV_ERR_ERRORS) ?: [];
    if ($stmt !== null && is_resource($stmt)) @sqlsrv_free_stmt($stmt);
    foreach ($errors as $error) {
        $code = (int)($error['code'] ?? 0);
        if ($code < 51000 || $code > 51999) continue;
        $message = trim((string)preg_replace('/^(\[[^\]]*\])+/', '', (string)($error['message'] ?? '')));
        $status = match (true) { $code === 51403 => 403, $code === 51404 => 404, $code === 51429 => 429, $code >= 51400 && $code <= 51499 => 422, default => 409 };
        og_fail($message !== '' ? $message : 'That cannot be done.', $status);
    }
    og_sql_error($operation);
}
/** v4.0 phase 3: like og_exec, returning the rows affected (an UPDATE … WHERE State=expected with one winner). */
function og_exec_n(string $sql, array $params = []): int {
    $statement = og_query($sql, $params);
    $n = sqlsrv_rows_affected($statement);
    og_finish($statement);
    return is_int($n) ? $n : 0;
}
/** v4.0 phase 3: an application lock for the rest of the current transaction (call inside og_tx), so two requests that
 *  change the same item (a group's members, one person's calls) run one after the other. 409 when it cannot be had in time. */
function og_applock(string $resource, int $timeoutMs = 10000): void {
    $row = og_one("DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource=?,@LockMode='Exclusive',@LockOwner='Transaction',@LockTimeout=?; SELECT @r AS code;",
        [mb_substr($resource, 0, 200), $timeoutMs]);
    if ($row && (int)$row['code'] < 0) og_fail('Someone else is saving the same item. Try again in a moment.', 409);
}
function og_tx(callable $work): mixed {
    $connection = og_db();
    if (!sqlsrv_begin_transaction($connection)) og_sql_error('begin transaction');
    try {
        $result = $work();
        if (!sqlsrv_commit($connection)) og_sql_error('commit');
        return $result;
    } catch (Throwable $error) { sqlsrv_rollback($connection); throw $error; }
}
function og_installed(): void {
    static $checked = false;
    if ($checked) return;
    if (empty(og_one("SELECT OBJECT_ID('dbo.og_meta', 'U') AS id")['id'])) {
        og_fail('PGR-WORKSPACE setup is incomplete. Run database/001_PGR_OG.sql in SQL Server Management Studio.', 503);
    }
    $meta = og_one('SELECT schema_version FROM dbo.og_meta WHERE id=1');
    if (!$meta || (int)$meta['schema_version'] !== 2) og_fail('Run the updated database/001_PGR_OG.sql script before using OG v1.1 (schema version 2).', 503);
    ws_assert_ready();   // v4.6.0: with workspace_database on, the workspace database must have its tables: a 503, never a fall-back to PGR-OG
    $checked = true;
}
function og_headers(): void {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
}
/**
 * v4.0.4 — the name of one of PGR-WORKSPACE's own session values. The browser's PHP session is shared with the
 * Tracking System, the portal and the older OG Workspace (same cookie, so the portal sign-in can be reused), and the
 * older OG Workspace uses the same value names (og_user_id, og_csrf, …). Every PGR-WORKSPACE value is therefore kept
 * under a prefix made from this installation's folder: signing in, signing out or a new page token in one system never
 * changes the other, and two copies of PGR-WORKSPACE in two folders are separate too. The portal's own values
 * (logged_in, ess_employee_id, ess_username, username) are read as before.
 */
function og_sk(string $name): string {
    static $prefix = null;
    if ($prefix === null) {
        $base = str_replace('\\', '/', (string)(realpath(dirname(__DIR__)) ?: dirname(__DIR__)));
        $prefix = 'pgr.'.substr(hash('sha256', strtolower(rtrim($base, '/'))), 0, 12).'.';
    }
    return $prefix.$name;
}
function og_session_start(): void {
    date_default_timezone_set('Asia/Manila');
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    $config = og_config();
    session_name($config['session_name']);
    // Auto detection allows localhost HTTP and uses secure cookies on HTTPS.
    // Never trust a caller-supplied Forwarded / X-Forwarded-Proto header.
    $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    $secure = $config['cookie_secure'] === null ? $https : (bool)$config['cookie_secure'];
    if ($secure && !$https && PHP_SAPI !== 'cli') og_fail('Open OG using HTTPS to save your sign-in session.', 400);
    session_set_cookie_params(['lifetime'=>0, 'path'=>'/', 'secure'=>$secure, 'httponly'=>true, 'samesite'=>'Lax']);
    if (!session_start()) og_fail('PHP could not open its configured session storage.', 503);
    if (empty($_SESSION[og_sk('og_csrf')])) $_SESSION[og_sk('og_csrf')] = bin2hex(random_bytes(32));
}
function og_release_session(): void { if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); }
function og_csrf(array $data): void {
    $token = $data['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($token) || !isset($_SESSION[og_sk('og_csrf')]) || !hash_equals($_SESSION[og_sk('og_csrf')], $token)) {
        og_fail('Your session changed. Reload the page and try again.', 419);
    }
}
function og_input(int $max = 32768): array {   // v4.6.3: $max bytes (the Tracking System API reads up to 256 KB for Ship Document's receive)
    if (str_contains(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) return og_json_body(file_get_contents('php://input', false, null, 0, $max + 1), $max);
    return $_POST;
}
/** The JSON object of a request body of at most $max bytes; its size is kept for og_input_bytes(). */
function og_json_body(string|false $raw, int $max): array {
    if ($raw === false || strlen($raw) > $max) og_fail('This request is too large.', 413);
    $GLOBALS['og_input_bytes'] = strlen($raw);
    try { $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); }
    catch (JsonException $error) { og_fail('The request is not valid JSON.'); }
    if (!is_array($data) || array_is_list($data)) og_fail('The request must be an object.');
    return $data;
}
function og_input_bytes(): int { return (int)($GLOBALS['og_input_bytes'] ?? 0); }
/**
 * The account as the rest of the application sees it. PGR-WORKSPACE (v4.0): `role` is derived from the Administration
 * gate (active, allowed to sign in, Super User, Administration checked) — every older role === 'super_admin' check
 * therefore follows the new rule, and a stored legacy role alone never opens Administration. See app/access.php.
 */
function og_public_user(array $user): array {
    foreach (['id', 'version'] as $field) $user[$field] = (int)$user[$field];
    $user['login_allowed'] = (bool)(int)($user['login_allowed'] ?? 0);
    $user['is_super_user'] = (bool)(int)($user['is_super_user'] ?? 0);
    $user['admin_access'] = (bool)(int)($user['admin_access'] ?? 0);
    $user['rights_version'] = (int)($user['rights_version'] ?? 0);
    $user['role'] = pgr_gate($user) ? 'super_admin' : 'member';
    return $user;
}
function og_audit(?int $actor, ?int $target, string $action, mixed $before = null, mixed $after = null): void {
    og_exec('INSERT INTO dbo.og_audit (actor_id,target_id,action,before_json,after_json,ip_address) VALUES (?,?,?,?,?,?)', [
        $actor, $target, $action, $before === null ? null : og_json($before), $after === null ? null : og_json($after),
        substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
    ]);
}
/**
 * For JSON endpoints: whatever happens (PHP warnings printed by the server, a fatal error, a timeout),
 * the browser always gets a JSON reply instead of an HTML error page.
 */
function og_json_endpoint(): void {
    ini_set('display_errors', '0');   // errors go to the PHP log, never into the reply
    ini_set('log_errors', '1');
    ob_start();
    register_shutdown_function(static function (): void {
        $e = error_get_last();
        if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;
        $reference = bin2hex(random_bytes(5));
        error_log('OG '.$reference.' FATAL '.$e['message'].' at '.basename((string)$e['file']).':'.$e['line']);
        og_discard_output();
        if (!headers_sent()) { http_response_code(500); header('Content-Type: application/json; charset=utf-8'); }
        $show = false; try { $show = !empty(og_config()['show_database_errors']); } catch (Throwable $ignored) {}   // v3.29: technical details only when IT turns show_database_errors on (never by role)
        echo json_encode(['success'=>false, 'message'=>'The server stopped with an error. Reference '.$reference.'.'
            .($show ? ' Details: '.$e['message'].' ('.basename((string)$e['file']).':'.$e['line'].')' : ' Check the PHP log.')]);
    });
}
/** Drops anything already printed (e.g. PHP startup warnings) so the JSON reply stays clean. */
function og_discard_output(): void { while (ob_get_level() > 0) @ob_end_clean(); }
function og_reply(mixed $data = null, string $message = ''): never {
    og_discard_output();
    header('Content-Type: application/json; charset=utf-8');
    echo og_json(['success'=>true, 'data'=>$data, 'message'=>$message]); exit;
}
function og_error(Throwable $error): never {
    $status = $error instanceof OgError ? $error->status : 500;
    $message = $error instanceof OgError ? $error->getMessage() : 'The request could not be completed. Check the private PHP log.';
    if (!($error instanceof OgError)) {
        $reference = bin2hex(random_bytes(5));
        error_log('OG '.$reference.' '.get_class($error).': '.$error->getMessage().' at '.basename($error->getFile()).':'.$error->getLine());
        $show = false; try { $show = !empty(og_config()['show_database_errors']); } catch (Throwable $ignored) {}   // v3.29: technical details only when IT turns show_database_errors on (never by role)
        $message = 'The request could not be completed. Reference '.$reference.'.'
            .($show ? ' Details: '.$error->getMessage().' ('.basename($error->getFile()).':'.$error->getLine().')' : ' Check the private PHP log.');
    }
    og_discard_output();
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo og_json(['success'=>false, 'message'=>$message]); exit;
}
require_once __DIR__.'/access.php';   // PGR-WORKSPACE access rights (module access, Administration gate, og_admin())
