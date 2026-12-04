<?php
declare(strict_types=1);
/*
 * OG setup check — shows exactly what is missing or out of date.
 * Who can open it: a signed-in Super Admin, or anyone opening it on the server itself (http://localhost/.../setup_check.php).
 * It only reads; it never changes the database.
 */
ini_set('display_errors', '0');
require_once __DIR__.'/app/core.php';
og_headers();
header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow, noarchive');

$local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
$allowed = $local; $refusal = null;
if (!$allowed && is_file(__DIR__.'/connection.php')) {
    $here = 'http://localhost'.rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/setup_check.php'))), '/').'/setup_check.php';
    try {
        require_once __DIR__.'/app/auth.php';
        $u = null;
        try { $u = og_user(); og_release_session(); }
        catch (OgError $e) {   // 401 = nobody is signed in in this browser; a server error is not described to someone not yet known (final review)
            if ($e->status !== 401) $refusal = ($e->status >= 500 ? 'PGR-WORKSPACE cannot check your sign-in right now.' : $e->getMessage()).' You can also open this page on the server itself: '.$here;
        }
        $allowed = $u !== null && pgr_admin_refusal($u, 'settings') === '';   // v4.0: Administration + Workspace settings right
        if (!$allowed && $refusal === null) $refusal = pgr_setup_check_refusal($u, $here);   // v4.3.1: say which part is missing (field report)
    } catch (Throwable $e) { $allowed = false; }
}
if (!$allowed) { http_response_code(403); echo '<p>'.og_html($refusal ?? 'Sign in to PGR-WORKSPACE as an administrator, or open this page on the server itself (localhost).').'</p>'; exit; }

$checks = [];   // [group, label, ok(true|false|null=warn), detail, fix]
$add = function (string $group, string $label, ?bool $ok, string $detail = '', string $fix = '') use (&$checks) { $checks[] = [$group, $label, $ok, $detail, $fix]; };
$sqlMessage = function (): string {
    $e = function_exists('sqlsrv_errors') ? (sqlsrv_errors(SQLSRV_ERR_ERRORS) ?: []) : [];
    return $e ? trim(preg_replace('/^(\[[^\]]*\])+/', '', (string)$e[0]['message'])).' (SQLSTATE '.$e[0]['SQLSTATE'].' / '.$e[0]['code'].')' : 'unknown error';
};
$bytes = function (string $v): int { $n = (int)$v; $u = strtolower(substr(trim($v), -1)); return $u === 'g' ? $n << 30 : ($u === 'm' ? $n << 20 : ($u === 'k' ? $n << 10 : $n)); };

/* ---------------- PHP ---------------- */
$add('PHP', 'PHP version', version_compare(PHP_VERSION, '8.1.0', '>='), PHP_VERSION, 'Install PHP 8.1 or newer.');
foreach (['sqlsrv' => 'Microsoft SQLSRV driver', 'fileinfo' => 'fileinfo (checks uploaded file types)', 'mbstring' => 'mbstring'] as $ext => $name)
    $add('PHP', $name, extension_loaded($ext), extension_loaded($ext) ? 'loaded' : 'not loaded', 'This PHP extension is part of the standard server setup (OG_5 already needed it). Ask IT to confirm it is enabled.');
$up = ini_get('upload_max_filesize'); $post = ini_get('post_max_size');
$lim = min($bytes($up) ?: 2 << 20, $bytes($post) ?: 8 << 20); $part = max(16 * 1024, min(4 << 20, $lim - min(128 * 1024, intdiv($lim, 4))));
$add('PHP', 'Scanned letter uploads', true, 'Sent in parts of '.round($part / 1048576, 1).' MB (server limit '.$up.') — letters up to 15 MB work without any server change.');

/* ---------------- connection ---------------- */
if (!is_file(__DIR__.'/connection.php')) {
    $add('Database', 'connection.php', false, 'File not found', 'Copy connection.sample.php to connection.php and fill in the values.');
} elseif (!function_exists('sqlsrv_connect')) {
    $add('Database', 'Connection', false, 'SQLSRV driver missing', 'Enable the sqlsrv extension first.');
} else {
    $cfg = og_config();
    /* v4.6.0: the workspace_database switch, read the way ws_db() reads it (this page never calls ws_db(), ws_enabled(), ws_sql() or ws_status(): they stop with a 503 on a bad name, and the page has to go on). $wsName is the name when the switch is on and
       the name can be used, otherwise null (off, or a bad name: $wsBad says what is wrong, and the page checks as if the switch were off); the setting is read from connection.php only. */
    $wsRaw = $cfg['workspace_database'] ?? ''; $wsName = null; $wsBad = '';
    if ($wsRaw !== '') {
        if (!is_string($wsRaw) || !ws_name_valid($wsRaw)) $wsBad = 'is not a valid database name (letters, digits, spaces, - or _ only; no space at the end; at most 128 characters)';
        elseif (strcasecmp($wsRaw, (string)($cfg['database'] ?? '')) === 0) $wsBad = 'names the main database itself';
        else $wsName = $wsRaw;
    }
    // the first row of the PGR-WORKSPACE group: it needs no database, so it is shown even when the page cannot connect to the main one (a bad name is the first thing to fix)
    $wsGroup = 'PGR-WORKSPACE database (059–062)'; $sw = 'Switch (workspace_database in connection.php)';
    $wsSwitch = $wsBad !== '' ? [$wsGroup, $sw, false, "'workspace_database' ".$wsBad.': PGR-WORKSPACE stops with it, and this page checks as if the switch were off',
            "Write 'workspace_database' => 'PGR-WORKSPACE' (the database script 059 made; not the main database), or remove the line to keep users, rights and Projects in PGR-OG."]
        : ($wsName === null ? [$wsGroup, $sw, true, 'not switched on: users, rights and Projects are in PGR-OG'] : [$wsGroup, $sw, true, 'switched on: '.$wsName.' holds the users, rights and Projects']);
    // the fix text of an existing row about a table that lives in the workspace when the switch is on (the old text, unchanged, with the switch off). Only a missing TABLE is fixed by script 060 on the workspace ($what = '').
    // 060 makes missing tables and copies once; it never changes a table that is there or a row in it (final review C1), so anything else — a missing column or constraint, a count — is the developer's call: $what says
    // what is wrong, {ws} standing for the workspace.
    $wsFix = function (string $old, string $what = '') use ($wsName): string {
        if ($wsName === null) return $old;
        return $what === '' ? 'Run database/060_pgr_workspace_users_rights.sql on '.$wsName.'.'
            : str_replace('{ws}', '['.$wsName.']', $what).' Script 060 makes missing tables and copies once; it never changes a table that is there or a row in it: ask the developer.';
    };
    $connect = function (string $db) use ($cfg) {
        return sqlsrv_connect($cfg['server'], ['Database'=>$db, 'UID'=>$cfg['username'], 'PWD'=>$cfg['password'], 'CharacterSet'=>'UTF-8',
            'ReturnDatesAsStrings'=>true, 'TrustServerCertificate'=>(bool)$cfg['trust_certificate'], 'Encrypt'=>(bool)$cfg['encrypt'], 'LoginTimeout'=>5]);
    };
    $q = function ($conn, string $sql, array $p = []) use (&$main, $wsName) {
        if ($conn === $main) $sql = ws_sql_for($sql, $wsName);   // v4.6.0: a statement for the main connection is written for the one-database layout and goes where the switch says (the same rewrite as og_query); HRMIS and the Tracking System are never rewritten
        $s = sqlsrv_query($conn, $sql, $p, ['QueryTimeout'=>20]); if ($s === false) return false;   // v4.0.8: a slow cross-database read must not hold this page for minutes
        $rows = []; while (($r = sqlsrv_fetch_array($s, SQLSRV_FETCH_ASSOC)) !== null && $r !== false) $rows[] = $r;
        sqlsrv_free_stmt($s); return $rows;
    };
    $main = $connect($cfg['database']);
    $add('Database', 'Connect to OG database "'.$cfg['database'].'"', $main !== false, $main ? 'connected' : $sqlMessage(), 'Check server, database name, username and password in connection.php.');
    $hr = $connect($cfg['hrmis_database']);
    $add('Database', 'Connect to HRMIS database "'.$cfg['hrmis_database'].'"', $hr !== false, $hr ? 'connected' : $sqlMessage(), 'The OG login needs read access to HRMIS.');
    if ($hr) {
        $r = $q($hr, "SELECT OBJECT_ID(N'dbo.UsersProfile',N'U') t, OBJECT_ID(N'dbo.UsersProfileLoad_AssemblyLogin1',N'P') p");
        $add('Database', 'HRMIS login objects', $r && $r[0]['t'] && $r[0]['p'], $r ? (($r[0]['t'] ? 'UsersProfile found' : 'UsersProfile MISSING').' · '.($r[0]['p'] ? 'login procedure found' : 'login procedure MISSING or no permission')) : $sqlMessage(),
            'The OG account needs SELECT on dbo.UsersProfile and EXECUTE on dbo.UsersProfileLoad_AssemblyLogin1 in HRMIS.');
    }
    if ($main) {
        $v = $q($main, "SELECT CAST(SERVERPROPERTY('ProductVersion') AS nvarchar(40)) v, CAST(SERVERPROPERTY('ProductLevel') AS nvarchar(40)) l, CAST(SERVERPROPERTY('Edition') AS nvarchar(100)) e");
        $major = $v ? (int)explode('.', $v[0]['v'])[0] : 0;
        $add('Database', 'SQL Server version', $major >= 11, $v ? $v[0]['v'].' '.$v[0]['l'].' · '.$v[0]['e'] : $sqlMessage(), 'SQL Server 2012 (version 11) or newer is required.');

        /* v4.6.0: the PGR-WORKSPACE database (scripts 059-062): the switch, the database, its 28 tables, the id registry and the markers. Every statement is a SELECT (COUNT_BIG(*) only: no certificate and no picture is read) and none shows a
           database error text: a statement that cannot be run is "cannot be read by this login". They name the workspace themselves, so each starts with the comment pgr-raw (ws_sql_for leaves it alone; the registry read also needs PGR-OG's own og_users). */
        $g = $wsGroup;
        $add(...$wsSwitch);
        if ($wsName !== null) {
            $wsc = ws_catalog_for($wsName);
            $certRow = ['Certificate key', true, 'does not depend on workspace_database (stored certificates keep opening)'];   // pgr_cert_key() reads server, database, password and cert_secret only; no certificate is read here
            $r = $q($main, '/*pgr-raw*/ SELECT DB_ID(N\''.$wsName.'\') AS id');
            $there = is_array($r) && isset($r[0]['id']);
            $add($g, 'Reachable', $there, $r === false ? 'cannot be read by this login' : ($there ? 'database found' : 'database not found'),
                $r === false ? 'Ask the DBA to let the SQL login of connection.php use ['.$wsName.'] (script 059 gives the application login read and write there).' : 'Run database/059_pgr_workspace_create_database.sql as an administrator login, then 060 and 061.');
            if (!$there) $add($g, ...$certRow);
            else {
                $r = $q($main, '/*pgr-raw*/ SELECT CAST(DATABASEPROPERTYEX(N\''.$wsName.'\', N\'Collation\') AS nvarchar(128)) AS ws_collation, CAST(DATABASEPROPERTYEX(DB_NAME(), N\'Collation\') AS nvarchar(128)) AS og_collation');
                if (!$r || !isset($r[0]['ws_collation'], $r[0]['og_collation'])) $add($g, 'Collation', null, 'cannot be read by this login', 'Ask the DBA to let the SQL login of connection.php use ['.$wsName.'].');
                else $add($g, 'Collation', $r[0]['ws_collation'] === $r[0]['og_collation'], $r[0]['ws_collation'] === $r[0]['og_collation'] ? 'same as PGR-OG: '.$r[0]['og_collation'] : 'DIFFERENT: '.$wsName.' has '.$r[0]['ws_collation'].', PGR-OG has '.$r[0]['og_collation'],
                    'The two databases must compare text the same way. Script 059 makes the database with the collation of PGR-OG and stops for one that has another: name another database in 059 and in connection.php, or ask the developer.');
                $tables = array_merge(WS_MOVED, array_map(fn (string $t): string => 'PRJ_'.$t, WS_PROJECT_TABLES), ['WS_Migrations']);   // the 28 tables, in the order of ws_status()
                $probe = []; foreach ($tables as $i => $t) $probe[] = "CASE WHEN OBJECT_ID(N'{$wsc}dbo.$t', N'U') IS NULL THEN 0 ELSE 1 END AS t$i";
                $r = $q($main, '/*pgr-raw*/ SELECT '.implode(', ', $probe));
                $present = [];
                if ($r) foreach ($tables as $i => $t) if ((int)($r[0]['t'.$i] ?? 0) === 1) $present[$i] = $t;
                if (!$r) $add($g, 'The '.count($tables).' tables', false, 'cannot be read by this login', 'Ask the DBA to let the SQL login of connection.php read ['.$wsName.'] (script 059 gives the application login read and write there).');
                elseif (!$present) $add($g, 'The '.count($tables).' tables', false, 'none of them is there, or this login cannot see them',
                    'Run database/060_pgr_workspace_users_rights.sql, then database/061_pgr_workspace_projects.sql, on '.$wsName.' with an administrator login. If they were run, run 059 again for the application login.');
                else {
                    $counts = []; foreach ($present as $i => $t) $counts[] = "(SELECT COUNT_BIG(*) FROM {$wsc}dbo.$t) AS c$i";
                    $n = $q($main, '/*pgr-raw*/ SELECT '.implode(', ', $counts));   // one statement over the tables that are there
                    foreach ($tables as $i => $t) {
                        if (!isset($present[$i])) $add($g, 'dbo.'.$t, false, 'table missing', 'Run database/'.(str_starts_with($t, 'PRJ_') ? '061_pgr_workspace_projects.sql' : '060_pgr_workspace_users_rights.sql').' on '.$wsName.'.');
                        elseif ($n && isset($n[0]['c'.$i])) $add($g, 'dbo.'.$t, true, number_format((int)$n[0]['c'.$i]).((int)$n[0]['c'.$i] === 1 ? ' row' : ' rows'));
                        else $add($g, 'dbo.'.$t, null, 'there; its rows cannot be counted: cannot be read by this login', 'Ask the DBA to give the SQL login of connection.php read access to ['.$wsName.'] (script 059 does).');
                    }
                }
                if (in_array('og_users', $present, true)) {   // the people the older OG made after the copy are in PGR-OG's registry and not yet in the workspace: ws_adopt_user copies each of them at her next sign-in
                    $r = $q($main, '/*pgr-raw*/ SELECT TOP (10) r.id, COUNT_BIG(*) OVER () AS n_missing FROM dbo.og_users r WHERE NOT EXISTS (SELECT 1 FROM '.$wsc.'dbo.og_users m WHERE m.id = r.id) ORDER BY r.id');
                    if ($r === false) $add($g, 'Id registry in step', null, 'cannot be read by this login', 'Ask the DBA to let the SQL login of connection.php read dbo.og_users in both databases.');
                    elseif (!$r) $add($g, 'Id registry in step', true, 'every account number of the registry in PGR-OG is in PGR-WORKSPACE');
                    else {
                        $missing = (int)$r[0]['n_missing'];
                        $add($g, 'Id registry in step', null, $missing.($missing === 1 ? ' person the older OG created is' : ' people the older OG created are').' added at their next sign-in (ids '.implode(', ', array_column($r, 'id')).($missing > count($r) ? ' and '.($missing - count($r)).' more' : '').')',
                            'Nothing to run: each is copied into PGR-WORKSPACE, with the same account number, when the person next signs in.');
                    }
                }
                $add($g, ...$certRow);
                $add($g, '059_pgr_workspace_create_database.sql', true, 'database present');
                if (in_array('WS_Migrations', $present, true)) {
                    $r = $q($main, "/*pgr-raw*/ SELECT KeyName, AppliedAt FROM {$wsc}dbo.WS_Migrations WHERE KeyName LIKE N'060.%' OR KeyName LIKE N'061.%' OR KeyName=N'065.notifications_copied' ORDER BY KeyName");
                    if ($r === false) $add($g, 'Markers 060 and 061', null, 'cannot be read by this login', 'Ask the DBA to let the SQL login of connection.php read dbo.WS_Migrations in ['.$wsName.'].');
                    else {
                        $marks = array_column($r, 'AppliedAt', 'KeyName'); $markers = ['060.tables', '060.copied', '061.tables', '061.projects_copied', '065.notifications_copied'];   // the markers of 060 and 061, as script 062 lists them
                        foreach (array_merge($markers, array_diff(array_keys($marks), $markers)) as $k) {
                            // the copy markers 060.copied and 061.projects_copied are red when missing: without them the application answers 503 (ws_status, final review I1); the table markers stay amber
                            if (!array_key_exists($k, $marks)) $add($g, 'Marker '.$k, in_array($k, WS_COPY_MARKERS, true) ? false : null, 'not recorded', 'Run database/'.($k === '065.notifications_copied' ? '065_workspace_notifications.sql' : (str_starts_with($k, '061') ? '061_pgr_workspace_projects.sql' : '060_pgr_workspace_users_rights.sql')).' on '.$wsName.' and read its messages.');
                            else $add($g, 'Marker '.$k, true, 'recorded '.substr((string)$marks[$k], 0, 19).' UTC');
                        }
                    }
                }
                $add($g, '062_check_pgr_workspace.sql', true, 'read-only check, run by hand');
            }
        }

        /* expected schema */
        $expected = [
            'og_meta' => ['id','schema_version','super_admin_initialized'],
            'og_users' => ['id','hrmis_id','username','full_name','department','position','role','status','login_allowed','contact','notes','version','last_login_at','created_at','updated_at'],
            'og_audit' => ['id','actor_id','target_id','action','before_json','after_json','ip_address','created_at'],
            'og_login_limits' => ['bucket','attempts','reset_at'],
            'OGAR_Access' => ['Id','ActorId','DisplayName','RoleName','IsActive'],
            'OGAR_Budgets' => ['Id','FiscalYear','AppropriationCents','Reference','CreatedBy','CreatedByName','CreatedAt'],
            'OGAR_BudgetAdjustments' => ['Id','BudgetId','DeltaCents','Reason','ActorId','ActorName','CreatedAt'],
            'OGAR_Sequences' => ['FiscalYear','LastNo'],
            'OGAR_Requests' => ['Id','ReferenceNo','FiscalYear','Applicant','ApplicantKey','Municipality','BeneficiaryType','AssistanceType','Channel','SenderEmail','ContactName','ContactNo',
                'Purpose','RequestedCents','ApprovedCents','Status','ReceivedAt','EventDate','SubmittedAt','DecidedAt','DecidedBy','DecidedByName','DecisionOnBehalf','DecisionBasis',
                'DecisionNote','ClosingNote','ExternalTrackingNo','CreatedBy','CreatedByName','CreatedAt','UpdatedAt','StageAt','VersionNo','ImportRef','Payee','ParticularsText','FormOverrides',
                'DmtsTrackingNo','DmtsTicketId','DmtsOffice','DmtsStatus','DmtsCheque','DmtsError','DmtsIssuedAt','DmtsIssuedBy','DmtsCheckedAt','DmtsNoAuto'],
            'OGAR_Items' => ['Id','RequestId','Description','Unit','Qty','UnitCostCents','ItemNo'],
            'OGAR_Vouchers' => ['Id','RequestId','FiscalYear','VoucherNo','AmountCents','Payee','Status','IssuedOn','IssuedBy','IssuedByName','ReleasedOn','ReleasedBy','CancelledAt','CancelledBy','CancelReason','Notes','CreatedAt'],
            'OGAR_Attachments' => ['Id','RequestId','Category','OriginalName','MimeType','SizeBytes','Sha256','UploadedBy','UploadedByName','CreatedAt','Content'],
            'OGAR_Uploads' => ['UploadId','ActorId','OriginalName','DeclaredSize','TotalChunks','ReceivedChunks','Content','CreatedAt'],
            'OGAR_Audit' => ['Id','RequestId','ActorId','ActorName','ActionName','Summary','Details','CreatedAt'],
            'OGAR_Settings' => ['KeyName','Value','UpdatedBy','UpdatedAt'],
            'OGAR_Commands' => ['CommandId','ActorId','ResultJson','CreatedAt'],
        ];
        // v4.4.0: Donations is used in the older OG Workspace (same database); its tables are that system's to check, and nothing here advises changing them
        if (pgr_og_only('donations')) $expected = array_filter($expected, fn($t) => str_starts_with($t, 'og_'), ARRAY_FILTER_USE_KEY);
        $cols = $q($main, "SELECT TABLE_NAME t, COLUMN_NAME c FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA='dbo' AND (TABLE_NAME LIKE 'og[_]%' OR TABLE_NAME LIKE 'OGAR[_]%')") ?: [];
        $have = [];
        foreach ($cols as $c) $have[strtolower($c['t'])][] = strtolower($c['c']);
        if ($wsName !== null) {   // v4.6.0: og_users is the workspace's table (PGR-OG keeps only its id registry copy); the other og_ / OGAR_ tables stay where they were. A workspace that cannot be read is "table missing", never PGR-OG's columns instead
            unset($have['og_users']);
            foreach ($q($main, "/*pgr-raw*/ SELECT COLUMN_NAME c FROM ".ws_catalog_for($wsName)."INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA='dbo' AND TABLE_NAME=N'og_users'") ?: [] as $c) $have['og_users'][] = strtolower($c['c']);
        }
        foreach ($expected as $table => $columns) {
            $group = str_starts_with($table, 'og_') ? 'Core tables (001_og_core.sql)' : 'Assistance tables (002_og_assistance.sql)';
            $fix = str_starts_with($table, 'og_') ? 'Run database/001_og_core.sql.' : 'Run database/002_og_assistance.sql.';
            if (!isset($have[strtolower($table)])) { $add($group, $table, false, 'table missing', $table === 'og_users' ? $wsFix($fix) : $fix); continue; }   // v4.6.0: with the switch on og_users is the workspace's table: 060, not 001
            $missing = array_values(array_filter($columns, fn($c) => !in_array(strtolower($c), $have[strtolower($table)], true)));
            if ($missing) {
                $add($group, $table, false, 'missing column(s): '.implode(', ', $missing),
                    str_starts_with($table, 'og_') ? 'This table is from an older setup. Ask for a migration script before changing it.' : 'Run database/002_og_assistance.sql on the OG database. Do not delete or reset Donations data.');
            } else $add($group, $table, true, count($columns).' columns OK');
        }
        foreach (array_keys($have) as $t) if (!pgr_og_only('donations') && str_starts_with($t, 'ogar_') && !array_key_exists($t, array_change_key_case($expected))) {
            $add('Assistance tables (002_og_assistance.sql)', $t, null, 'left over from the first version', 'Harmless. Leave it as it is.');
        }
        /* PGR-WORKSPACE v4.0 access rights (040_pgr_access_rights.sql) */
        $g = 'PGR-WORKSPACE access rights (040_pgr_access_rights.sql)';
        $pc = array_map('strtolower', $have['og_users'] ?? []);
        $miss = array_values(array_filter(['is_super_user', 'admin_access', 'rights_version'], fn($c) => !in_array($c, $pc, true)));
        $add($g, 'og_users access columns', !$miss, $miss ? 'missing: '.implode(', ', $miss) : 'is_super_user, admin_access, rights_version',
            $wsFix('Run database/040_pgr_access_rights.sql on the OG database.', isset($have['og_users']) ? '{ws}.dbo.og_users is missing the column(s) named above.' : ''));
        foreach (['PGR_ModuleAccess', 'PGR_AdminRights', 'PGR_IdentityMap', 'PGR_Migrations'] as $t) {   // v4.6.0: the first three are the workspace's tables with the switch on (PGR_Migrations stays in PGR-OG)
            $r = $q($main, "SELECT CASE WHEN OBJECT_ID(N'dbo.$t', N'U') IS NULL THEN 0 ELSE 1 END AS ok");
            $add($g, $t, $r && (int)$r[0]['ok'] === 1, $r && (int)$r[0]['ok'] === 1 ? 'present' : 'missing', $t === 'PGR_Migrations' ? 'Run database/040_pgr_access_rights.sql on the OG database.' : $wsFix('Run database/040_pgr_access_rights.sql on the OG database.'));
        }
        foreach (['CK_og_users_pgr_admin_needs_super', 'CK_og_users_pgr_role_gate'] as $ck) {
            $r = $q($main, "SELECT COUNT(*) AS n FROM ".ws_catalog_for($wsName)."sys.check_constraints WHERE name=N'$ck'");   // v4.6.0: script 060 makes both constraints in the workspace's og_users
            $add($g, $ck, $r && (int)$r[0]['n'] === 1 ? true : null, $r && (int)$r[0]['n'] === 1 ? 'present' : 'not added (the script printed why)',
                $wsFix('Fix the accounts named by the script, then run 040 again.', isset($have['og_users']) ? '{ws}.dbo.og_users is missing this constraint.' : ''));
        }
        if (!$miss) {
            $r = $q($main, "SELECT COUNT(*) AS n FROM dbo.og_users u WHERE u.status=N'active' AND u.login_allowed=1 AND u.is_super_user=1 AND u.admin_access=1 AND EXISTS (SELECT 1 FROM dbo.PGR_AdminRights r WHERE r.UserId=u.id AND r.RightKey='users')");
            $add($g, 'Accounts that can manage access', $r && (int)$r[0]['n'] > 0, $r ? (int)$r[0]['n'].' active' : $sqlMessage(), $wsFix('Run 040 again (it moves today\'s Super Admins), or ask IT to check og_users.',
                'No active account in {ws} can manage access (an active Super User with Administration and the right Users & Access Rights).'));   // a count: 060 cannot change it (final review C1)
        }
        /* PGR-WORKSPACE v4.0 phase 2 — Super User document rights (041_pgr_document_rights.sql) */
        $r = $q($main, "SELECT CASE WHEN OBJECT_ID(N'dbo.PGR_DocRights', N'U') IS NULL THEN 0 ELSE 1 END AS ok");
        $add('PGR-WORKSPACE document rights (041_pgr_document_rights.sql)', 'PGR_DocRights', $r && (int)$r[0]['ok'] === 1 ? true : null, $r && (int)$r[0]['ok'] === 1 ? 'present' : 'missing (no Super User document right can be given yet)', $wsFix('Run database/041_pgr_document_rights.sql on the OG database.'));
        /* PGR-WORKSPACE v4.0 phase 3 — Chats: presence, calls, attachments (042_pgr_chats_calls.sql) */
        $g = 'PGR-WORKSPACE chats, calls and attachments (042_pgr_chats_calls.sql)';
        foreach (['OGM_Presence', 'OGM_Calls', 'OGM_CallActive', 'OGM_CallSignals', 'OGM_Files', 'OGM_State'] as $t) {
            $r = $q($main, "SELECT CASE WHEN OBJECT_ID(N'dbo.$t', N'U') IS NULL THEN 0 ELSE 1 END AS ok");
            $add($g, $t, $r && (int)$r[0]['ok'] === 1 ? true : null, $r && (int)$r[0]['ok'] === 1 ? 'present' : 'missing (no '.($t === 'OGM_Presence' ? 'Online / Offline' : (str_starts_with($t, 'OGM_Call') ? 'calls' : ($t === 'OGM_Files' ? 'attachments' : 'clean-up turns'))).' until the script runs)', 'Run database/042_pgr_chats_calls.sql on the OG database.');
        }
        $r = $q($main, "SELECT CASE WHEN COL_LENGTH(N'dbo.OGM_Conversations', N'ListVersion') IS NULL THEN 0 ELSE 1 END AS lv, CASE WHEN COL_LENGTH(N'dbo.OGM_Messages', N'CallId') IS NULL THEN 0 ELSE 1 END AS cc");
        $add($g, 'OGM_Conversations.ListVersion, OGM_Messages.CallId', $r && (int)$r[0]['lv'] === 1 && (int)$r[0]['cc'] === 1 ? true : null, $r ? ((int)$r[0]['lv'] === 1 ? 'ListVersion OK' : 'ListVersion missing').', '.((int)$r[0]['cc'] === 1 ? 'CallId OK' : 'CallId missing') : $sqlMessage(), 'Run database/042_pgr_chats_calls.sql on the OG database.');
        $r = $q($main, "SELECT COUNT(*) AS n FROM sys.indexes WHERE name=N'UX_OGM_Messages_Client' AND object_id=OBJECT_ID(N'dbo.OGM_Messages')");
        $add($g, 'UX_OGM_Messages_Client (no duplicate sends)', $r && (int)$r[0]['n'] === 1 ? true : null, $r && (int)$r[0]['n'] === 1 ? 'present' : 'not added (042 printed the duplicate rows that block it, if any)', 'Run database/042_pgr_chats_calls.sql; it reports duplicates without deleting anything.');
        $add($g, 'app/calls_config.php (STUN / TURN)', is_file(__DIR__.'/app/calls_config.php') ? true : null, is_file(__DIR__.'/app/calls_config.php') ? 'present (settings are never shown here)' : 'not present: calls use direct connections only (same network / VPN)', 'Optional: copy app/calls_config.sample.php to app/calls_config.php and fill in a TURN relay for calls across networks.');
        $add($g, 'HTTPS for calls', (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') ? true : null, (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') ? 'this page is on https' : 'this page is not on https: browsers allow the microphone and camera only on https (or localhost)', 'Open PGR-WORKSPACE over https for calls.');
        /* PGR-WORKSPACE v4.0.7 — My Profile digital certificate (.p12) and Signatory Management (044_pgr_user_certificates.sql) */
        $g = 'PGR-WORKSPACE My Profile certificate and Signatory Management (044_pgr_user_certificates.sql)';
        $r = $q($main, "SELECT CASE WHEN OBJECT_ID(N'dbo.PGR_UserCertificates', N'U') IS NULL THEN 0 ELSE 1 END AS ok");
        $certOk = $r && (int)$r[0]['ok'] === 1;
        $add($g, 'dbo.PGR_UserCertificates', $certOk ? true : null, $certOk ? 'present' : 'missing (My Profile says the certificate part is not set up; the e-signature picture works without it)', $wsFix('Run database/044_pgr_user_certificates.sql on the OG database.'));
        $add($g, 'AES-256-GCM encryption in PHP (seals the stored certificate)', in_array('aes-256-gcm', openssl_get_cipher_methods(), true) ? true : null, in_array('aes-256-gcm', openssl_get_cipher_methods(), true) ? 'available' : 'not available: a certificate cannot be stored', 'Tell IT: PHP\'s openssl extension is needed (the Job Orders certificate uses it too).');
        $own = isset($cfg['cert_secret']) && (string)$cfg['cert_secret'] !== '';
        $add($g, 'Key for the stored certificate', $own ? true : null, $own ? 'own cert_secret set in connection.php (value never shown)' : 'derived from the database password in connection.php: if that password is ever changed, stored certificates can no longer be opened and people add theirs again',
            "Recommended before anyone adds a certificate: put your own long random text in connection.php as 'cert_secret' (see connection.sample.php) and keep it. Changing it later has the same effect.");
        /* PGR-WORKSPACE v4.0.7 — Position, Department and office code from the HRMIS login procedure (048_pgr_login_office.sql) */
        $g = 'PGR-WORKSPACE Position / Department / office from the HRMIS login (048_pgr_login_office.sql)';
        $r = $q($main, "SELECT CASE WHEN COL_LENGTH(N'dbo.og_users', N'office_ab') IS NULL THEN 0 ELSE 1 END AS ok");
        $officeOk = $r && (int)$r[0]['ok'] === 1;
        $add($g, 'og_users.office_ab', $officeOk ? true : null, $officeOk ? 'present' : 'missing (Position and Department already follow the login procedure; the office code is not stored, so Leave and Travel use the Tracking System account\'s office)',
            $wsFix('Run database/048_pgr_login_office.sql on the OG database.', isset($have['og_users']) ? '{ws}.dbo.og_users is missing the column office_ab.' : ''));
        if ($officeOk) {
            $r = $q($main, "SELECT COUNT(*) AS n, SUM(CASE WHEN office_ab IS NULL OR office_ab = N'' THEN 0 ELSE 1 END) AS withOffice FROM dbo.og_users WHERE status = N'active'");
            if ($r) $add($g, 'Accounts with an office code', ((int)$r[0]['withOffice'] > 0 || (int)$r[0]['n'] === 0) ? true : null, (int)$r[0]['withOffice'].' of '.(int)$r[0]['n'].' active account(s). The code is stored at each person\'s next sign-in, from the row the HRMIS login procedure returns (columns OfficeAb / Office_Ab / OfficeCode / Office / DeptCode).',
                'If it stays at 0 after people signed in, the login procedure returns no office column; then Leave and Travel use the Tracking System account\'s office.');
        }
        /* PGR-WORKSPACE v4.0.5 — open sign-in and profile pictures from the HRMIS login (043_pgr_open_signin_hrmis_photos.sql) */
        $g = 'PGR-WORKSPACE open sign-in and HRMIS pictures (043_pgr_open_signin_hrmis_photos.sql)';
        $r = $q($main, "SELECT CASE WHEN OBJECT_ID(N'dbo.PGR_HrmisPhotos', N'U') IS NULL THEN 0 ELSE 1 END AS ok");
        $photosOk = $r && (int)$r[0]['ok'] === 1;
        $add($g, 'PGR_HrmisPhotos', $photosOk ? true : null, $photosOk ? 'present' : 'missing (no HRMIS pictures until the script runs; sign-in is open either way)', $wsFix('Run database/043_pgr_open_signin_hrmis_photos.sql on the OG database.'));
        if ($photosOk) {
            require_once __DIR__.'/app/hrmis_photos.php';
            $r = $q($main, "SELECT (SELECT COUNT(*) FROM dbo.PGR_HrmisPhotos WHERE Hash IS NOT NULL) AS pics, (SELECT COUNT(*) FROM dbo.PGR_HrmisPhotos) AS seen,
                (SELECT COUNT(*) FROM dbo.og_users WHERE status=N'active' AND hrmis_id IS NOT NULL) AS people");
            if ($r) $add($g, 'Pictures kept from the HRMIS login', (int)$r[0]['seen'] > 0 && (int)$r[0]['pics'] === 0 ? null : true,
                (int)$r[0]['pics'].' picture(s); '.(int)$r[0]['seen'].' of '.(int)$r[0]['people'].' active people have signed in with their HRMIS password since this update. HRMIS is read only: pictures come only from the result row of the HRMIS login procedure (EmpIdPic, PhotoThumbnail); no HRMIS table is read for pictures and nothing is written to HRMIS.',
                'A picture is taken at each sign-in with the HRMIS password. People signed in through the employee portal or a remembered phone get theirs at their next password sign-in.');
            $r = $q($main, "SELECT TOP (5) Note, COUNT(*) AS n FROM dbo.PGR_HrmisPhotos WHERE Hash IS NULL AND Note IS NOT NULL AND Note <> N'' GROUP BY Note ORDER BY COUNT(*) DESC");
            if ($r) foreach ($r as $row) {
                $fix = $row['Note'] === PGRH_NOTE_NO_COLUMNS ? 'The HRMIS login procedure did not return these columns in its result row for them. HRMIS is not changed; people can add their own picture in My Profile. Tell the developer which columns the procedure returns.'
                    : ($row['Note'] === PGRH_NOTE_FILE ? 'HRMIS keeps the picture as a file elsewhere; PGR-WORKSPACE can show only pictures stored in the database. People can add their own picture in My Profile.' : 'People can add their own picture in My Profile.');
                $add($g, 'Without a picture: '.$row['Note'], $row['Note'] === PGRH_NOTE_EMPTY ? true : null, (int)$row['n'].' person(s)', $fix);
            }
        }
        $add($g, 'PHP GD functions (make HRMIS pictures smaller)', function_exists('imagecreatefromstring') && function_exists('imagescale') ? true : null, function_exists('imagecreatefromstring') && function_exists('imagescale') ? 'available' : 'not available: HRMIS pictures are kept as they are, and pictures larger than about 1.2 MB are not kept', 'Optional. Nothing needs to be installed; without GD, people with very large HRMIS pictures show their initials.');
        if (!pgr_og_only('donations')) {   // v4.4.0: the older OG Workspace's own tables
        if (isset($have['ogar_attachments']) && in_array('storagename', $have['ogar_attachments'], true))
            $add('Assistance tables (002_og_assistance.sql)', 'OGAR_Attachments storage', false, 'still has the old StorageName column (files on disk)', 'Run database/002_og_assistance.sql again — it upgrades this table to keep files in the database.');
        $ux = $q($main, "SELECT 1 AS x FROM sys.indexes WHERE name='UX_OGAR_Requests_ImportRef'");
        if ($ux) $add('Assistance tables (002_og_assistance.sql)', 'Import index', false, 'old filtered index found (can block saving requests)', 'Run database/002_og_assistance.sql again — it replaces this index.');
        $view = $q($main, "SELECT OBJECT_ID(N'dbo.OGAR_BudgetPosition', N'V') v");
        $add('Assistance tables (002_og_assistance.sql)', 'OGAR_BudgetPosition (budget view)', $view && $view[0]['v'], $view && $view[0]['v'] ? 'found' : 'missing', 'Run the end of database/002_og_assistance.sql again (from "Budget position per fiscal year").');
        $role = $q($main, "SELECT definition FROM sys.check_constraints WHERE name='CK_OGAR_Access_Role'");
        if ($role !== false && isset($have['ogar_access']))
            $add('Assistance tables (002_og_assistance.sql)', 'Assistance role names', $role && str_contains($role[0]['definition'], 'staff'), $role ? 'staff / approver / viewer' : 'old role list (processor, reviewer, …)', 'Run database/002_og_assistance.sql again.');
        }
        $meta = isset($have['og_meta']) ? $q($main, 'SELECT schema_version, super_admin_initialized FROM dbo.og_meta WHERE id=1') : false;
        if ($meta !== false) $add('Core tables (001_og_core.sql)', 'Schema version', $meta && (int)$meta[0]['schema_version'] === 2, $meta ? 'version '.$meta[0]['schema_version'].' · first Super Admin '.($meta[0]['super_admin_initialized'] ? 'set' : 'not yet signed in') : 'og_meta row missing', 'Run database/001_og_core.sql.');

        /* permissions the app needs at run time */
        $lockOk = sqlsrv_begin_transaction($main);
        $lock = $lockOk ? $q($main, "SET NOCOUNT ON; DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource=N'OGAR_SETUP_CHECK',@LockMode='Exclusive',@LockOwner='Transaction',@LockTimeout=2000; SELECT @r AS code;") : false;
        if ($lockOk) sqlsrv_rollback($main);
        $add('Permissions', 'Save lock (sp_getapplock)', $lock && (int)$lock[0]['code'] >= 0, $lock ? 'works' : $sqlMessage(), 'The OG database user needs EXECUTE on sys.sp_getapplock (every database user has it by default). Ask the DBA.');
        $perm = $q($main, "SELECT HAS_PERMS_BY_NAME(DB_NAME(),'DATABASE','INSERT') i, HAS_PERMS_BY_NAME(DB_NAME(),'DATABASE','UPDATE') u, HAS_PERMS_BY_NAME(DB_NAME(),'DATABASE','DELETE') d, HAS_PERMS_BY_NAME(DB_NAME(),'DATABASE','SELECT') s");
        if ($perm) $add('Permissions', 'Read / write in OG database', $perm[0]['i'] && $perm[0]['u'] && $perm[0]['d'] && $perm[0]['s'],
            'SELECT '.($perm[0]['s']?'yes':'NO').' · INSERT '.($perm[0]['i']?'yes':'NO').' · UPDATE '.($perm[0]['u']?'yes':'NO').' · DELETE '.($perm[0]['d']?'yes':'NO'),
            'Ask the DBA to give the OG database user db_datareader and db_datawriter on the OG database.');
    } else $add(...$wsSwitch);   // v4.6.0: no connection to the main database: the switch row (it needs no database; a bad name is shown) and nothing else of the group

    /* ---------------- Facility Scheduler (facility booking) — v4.4.0: used in the older OG Workspace, checked there ---------------- */
    if ($main && !pgr_og_only('facilities')) {
        $need = ['OGFB_Access','OGFB_Facilities','OGFB_Requests','OGFB_Attachments','OGFB_Uploads','OGFB_Changes','OGFB_Audit','OGFB_Sequences','OGFB_Settings','OGFB_Mail','OGFB_RateLimits'];
        $have = array_column($q($main, "SELECT TABLE_NAME t FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA='dbo' AND TABLE_NAME LIKE 'OGFB[_]%'") ?: [], 't');
        $missing = array_values(array_diff($need, $have));
        $add('Facility Scheduler (003_og_facilities.sql)', 'Facility booking tables', !$missing, $missing ? 'missing: '.implode(', ', $missing) : count($need).' tables found',
            'Run database/003_og_facilities.sql in SQL Server Management Studio on the OG database.');
        if (!$missing) { $n = $q($main, 'SELECT COUNT(*) n FROM dbo.OGFB_Facilities WHERE IsActive=1'); $add('Facility Scheduler (003_og_facilities.sql)', 'Facilities open for booking', $n && $n[0]['n'] > 0, ($n[0]['n'] ?? 0).' facilities', 'Add facilities in OG → Facility Scheduler → Facilities.'); }
    }
    /* ---------------- Job Orders — v4.4.0: used in the older OG Workspace; only what Travel Orders and the travel form still use is checked here ---------------- */
    if ($main) {
      if (!pgr_og_only('joborders')) {
        $need = ['OGJO_Access','OGJO_Settings','OGJO_Offices','OGJO_Stations','OGJO_Funds','OGJO_Positions','OGJO_Persons','OGJO_Orders','OGJO_Sequences','OGJO_Compliance','OGJO_Audit','OGJO_Uploads'];
        $have = array_column($q($main, "SELECT TABLE_NAME t FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA='dbo' AND TABLE_NAME LIKE 'OGJO[_]%'") ?: [], 't');
        $missing = array_values(array_diff($need, $have));
        $add('Job Orders (004_og_joborders.sql)', 'Job order tables', !$missing, $missing ? 'missing: '.implode(', ', $missing) : count($need).' tables found',
            'Run database/004_og_joborders.sql in SQL Server Management Studio on the OG database.');
        if (!$missing) {
            $n = $q($main, 'SELECT (SELECT COUNT(*) FROM dbo.OGJO_Access WHERE IsActive=1) a, (SELECT COUNT(*) FROM dbo.OGJO_Offices WHERE IsActive=1) o, (SELECT COUNT(*) FROM dbo.OGJO_Orders) r');
            if ($n) {
                $add('Job Orders (004_og_joborders.sql)', 'People with a Job Orders role', $n[0]['a'] > 0 ? true : null, $n[0]['a'].' active role'.($n[0]['a'] == 1 ? '' : 's'), 'Users & access → edit a user → tick a Job Orders role (JO staff / Approver / Viewer).');
                $add('Job Orders (004_og_joborders.sql)', 'Office list', $n[0]['o'] > 0 ? true : null, $n[0]['o'].' offices · '.$n[0]['r'].' orders', 'Job Orders → Settings → Sync from MasterList (or add offices by hand).');
            }
        }
      }
        $add('Travel Orders (v4.1.1)', 'PDF library and signing (lib/tcpdf, OpenSSL)', is_file(__DIR__.'/lib/tcpdf/tcpdf.php') && extension_loaded('openssl'),
            (is_file(__DIR__.'/lib/tcpdf/tcpdf.php') ? 'TCPDF present' : 'lib/tcpdf missing').' · '.(extension_loaded('openssl') ? 'OpenSSL '.OPENSSL_VERSION_TEXT : 'OpenSSL extension NOT loaded'),
            'Copy the lib folder from the update zip; enable extension=openssl in php.ini if it is off (it is on in standard PHP for Windows).');
        if (!pgr_og_only('joborders')) $add('Job Orders (004_og_joborders.sql)', 'Spreadsheet import (zip extension)', class_exists('ZipArchive') ? true : null, class_exists('ZipArchive') ? 'available' : 'not loaded — the .xlsx import will not work', 'Enable extension=zip in php.ini.');
        try {
            require_once __DIR__.'/app/joborders.php';
            foreach (jo_lookup_status() as $k => $st) {
                $label = $k === 'masterlist' ? 'MasterList (official office names)' : 'philippines (PSGC addresses)';
                $add('Office list and addresses (optional lookups)', $label, $st['ok'] ? true : null, $st['ok'] ? 'readable through the '.$st['via'] : 'not readable — '.($k === 'masterlist' ? 'offices are typed by hand' : 'addresses are typed as text').($st['error'] !== '' ? ' ('.$st['error'].')' : ''),
                    'OG tries its SQL login, then Windows authentication like address_api.php. Ask IT to give this site\'s IIS application pool read access to '.$st['database'].' (or run OG in the same application pool as DMTS), or put lookup_username / lookup_password in connection.php.');
            }
        } catch (Throwable $e) { $add('Office list and addresses (optional lookups)', 'Reference databases', null, 'not checked: '.$e->getMessage(), ''); }
        // v4.1.1: what the Travel Order needs — the employees' email address in HRMIS (read only), the Governor's certificate, the address lists
        try {
            require_once __DIR__.'/app/wf_to_mail.php'; require_once __DIR__.'/app/wf_places.php';
            $es = wf_hrmis_email_source();
            $add('Travel Orders (v4.1.1)', 'Email address of employees (HRMIS, read only)', isset($es['error']) ? null : true,
                isset($es['error']) ? $es['error'] : 'dbo.'.$es['table'].'.'.$es['column'].($es['key'] !== '' ? ' (linked by '.$es['key'].')' : '').' · '.($es['how'] === 'auto' ? 'found automatically' : 'named in connection.php'),
                'Ask IT which HRMIS column holds the email address and name it in connection.php: hrmis_email_table, hrmis_email_column (and hrmis_email_key). Without it the Travel Order is still issued and printable, but not emailed.');
            $cert = wf_to_cert(); $until = '';
            if ($cert) { $ci = @openssl_x509_parse((string)$cert['cert']); if (!empty($ci['validTo_time_t'])) $until = ' · valid until '.date('F j, Y', (int)$ci['validTo_time_t']); }
            // v4.4.0 final review I3: Job Orders is in the older OG Workspace; a certificate saved THERE is sealed with that system's connection.php values (jo_key)
            $stored = false; try { $stored = !$cert && wf_to_jo_installed() && function_exists('jo_settings') && (string)(jo_settings()['cert_p12'] ?? '') !== ''; } catch (Throwable $e) { $stored = false; }
            $add('Travel Orders (v4.1.1)', 'Governor’s PNPKI certificate (OG Workspace: Job Orders → Settings)', $cert ? true : ($stored ? false : null),
                $cert ? 'on file: '.(string)$cert['name'].$until.' — Travel Orders are signed digitally'
                    : ($stored ? 'on file, but it CANNOT be opened by this installation — Travel Orders carry the approver’s signature picture, not a digital signature'
                    : 'none on file — Travel Orders carry the approver’s signature picture, not a digital signature'),
                $stored ? 'It was saved by a system whose connection.php gives another key (server, database, password and jo_secret must be the same in both connection.php files). Make them the same, or upload the certificate again from the system whose key matches.' :
                'In the older OG Workspace: Job Orders → Settings → Digital signature, upload the Governor’s .p12 certificate (it signs Job Orders and the Travel Orders made here).');
            $ok = wf_places_ok();
            $add('Travel Orders (v4.1.1)', 'Address lists of the travel form (philippines)', $ok ? true : null, $ok ? 'readable: Province → City/Municipality → Barangay' : 'not readable — the travel form takes typed places',
                'The same access as the Job Orders address lookup above (philippines database, read only).');
        } catch (Throwable $e) { $add('Travel Orders (v4.1.1)', 'Travel Order checks', null, 'not checked: '.$e->getMessage(), ''); }
    }
    $mc = null;
    try { require_once __DIR__.'/app/mailer.php'; $mc = og_mail_config(); } catch (Throwable $e) { $add('Email', 'Mail settings', false, 'could not be read: '.$e->getMessage(), 'Copy app/mailer.php and vendor/ from the update zip.'); }
    if ($mc !== null) {
        if ($mc['source'] === 'none') $add('Email', 'Outgoing email', null, 'not set up — emails are only logged and public requests skip the email confirmation step',
            'Administration → Outgoing email (Workspace settings right): choose Gmail, enter the mailbox and its App Password, send a test, switch it on.');
        else {
            $add('Email', 'Outgoing email', $mc['enabled'] ? true : null, ($mc['enabled'] ? 'ON' : 'set up but switched OFF').' · from '.($mc['from'] ?: '—').' · settings in '.($mc['source'] === 'workspace' ? 'the workspace' : 'connection.php'),
                'Administration → Outgoing email → switch “Send emails” on after a successful test.');
            if ($mc['password_unreadable']) $add('Email', 'Stored password', false, 'cannot be decrypted (connection.php changed)', 'Enter the app password again in Administration → Outgoing email.');
            $errno = 0; $errstr = '';
            $sock = @fsockopen(($mc['secure'] === 'ssl' ? 'ssl://' : '').$mc['host'], (int)$mc['port'], $errno, $errstr, 6);
            if ($sock) fclose($sock);
            $add('Email', 'Mail server reachable ('.$mc['host'].':'.$mc['port'].')', (bool)$sock, $sock ? 'connected' : 'cannot connect: '.$errstr,
                'The server must be allowed to make outgoing connections to '.$mc['host'].' on port '.$mc['port'].' — ask IT to open it in the firewall (or try port 465 with SSL).');
            $add('Email', 'Certificate bundle for secure email (vendor/cacert.pem)', is_file(__DIR__.'/vendor/cacert.pem'), is_file(__DIR__.'/vendor/cacert.pem') ? 'present' : 'missing', 'Copy vendor/cacert.pem from the update zip.');
        }
    }

    /* ---------------- DMTS link (optional) ---------------- */
    if (trim((string)($cfg['dmts_database'] ?? '')) === '') {
        $add('DMTS link', 'DMTS tracking codes', null, 'switched off (no dmts_database in connection.php)', "To create DMTS tracking codes (OG-DNT-…) for requests, add 'dmts_database' => 'PGR-DMTS' and 'dmts_url' to connection.php.");
    } else {
        $du = ($cfg['dmts_username'] ?? '') !== '' ? $cfg['dmts_username'] : $cfg['username'];
        $dm = sqlsrv_connect($cfg['server'], ['Database'=>$cfg['dmts_database'], 'UID'=>$du, 'PWD'=>($cfg['dmts_username'] ?? '') !== '' ? ($cfg['dmts_password'] ?? '') : $cfg['password'],
            'CharacterSet'=>'UTF-8', 'ReturnDatesAsStrings'=>true, 'TrustServerCertificate'=>(bool)$cfg['trust_certificate'], 'Encrypt'=>(bool)$cfg['encrypt'], 'LoginTimeout'=>5]);
        $add('DMTS link', 'Connect to DMTS database "'.$cfg['dmts_database'].'" as '.$du, $dm !== false, $dm ? 'connected' : $sqlMessage(), 'Check dmts_database (and dmts_username / dmts_password if used) in connection.php, or ask the DBA to give this login access to the DMTS database.');
        if ($dm) {
            $need = ['tickets'=>['id','tracking_number','transaction_type','amount','purpose','payee','voucher_no','obr_no','cheque_no','created_by','created_by_username','current_office','ticket_type','current_status','completed','completed_at','is_active'],
                'ticket_history'=>['ticket_id','office_ab','action','entered_by','entered_by_name','remarks','entered_at','destination_office','duration_minutes'],
                'tracking_sequence'=>['office_ab','date_key','last_number','updated_at'], 'users'=>['id','username','full_name','office_ab','is_active'],
                'user_sub_office_settings'=>['user_id','has_sub_office','sub_office_ab'], 'sub_offices'=>['office_ab','is_active']];
            foreach ($need as $t => $cols) {
                $got = array_map('strtolower', array_column($q($dm, 'SELECT c.name FROM sys.columns c WHERE c.object_id=OBJECT_ID(?)', ['dbo.'.$t]) ?: [], 'name'));
                $miss = array_diff($cols, $got);
                $add('DMTS link', 'DMTS table '.$t, !$miss, $got ? ($miss ? 'missing or not visible: '.implode(', ', $miss) : 'columns OK') : 'not found / no permission', 'This DMTS database differs from the uploaded DMTS source, or the login cannot see it. Ask the DBA.');
            }
            $len = $q($dm, "SELECT COL_LENGTH('dbo.tickets','tracking_number') t, COL_LENGTH('dbo.tracking_sequence','office_ab') o, (SELECT system_type_id FROM sys.columns WHERE object_id=OBJECT_ID('dbo.tracking_sequence') AND name='office_ab') ot, (SELECT system_type_id FROM sys.columns WHERE object_id=OBJECT_ID('dbo.tickets') AND name='tracking_number') tt");
            if ($len) {
                $chars = fn($bytes, $type) => $bytes === null ? 0 : ((int)$bytes === -1 ? 9999 : (in_array((int)$type, [231, 239], true) ? intdiv((int)$bytes, 2) : (int)$bytes));
                $tc = $chars($len[0]['t'], $len[0]['tt']); $oc = $chars($len[0]['o'], $len[0]['ot']);
                $add('DMTS link', 'Room for OG-DNT codes', $tc >= 17 && $oc >= 6, 'tracking_number holds '.($tc === 9999 ? 'any length' : $tc.' characters').' (needs 17) · tracking_sequence.office_ab holds '.($oc === 9999 ? 'any length' : $oc).' (needs 6)',
                    'Ask the DBA to widen these DMTS columns, or tell us so the code format can be shortened.');
            }
            $pm = $q($dm, "SELECT HAS_PERMS_BY_NAME('dbo.tickets','OBJECT','INSERT') ti, HAS_PERMS_BY_NAME('dbo.tickets','OBJECT','UPDATE') tu, HAS_PERMS_BY_NAME('dbo.ticket_history','OBJECT','INSERT') hi,
                HAS_PERMS_BY_NAME('dbo.tracking_sequence','OBJECT','INSERT') si, HAS_PERMS_BY_NAME('dbo.tracking_sequence','OBJECT','UPDATE') su");
            if ($pm) $add('DMTS link', 'Create DMTS tickets', $pm[0]['ti'] && $pm[0]['tu'] && $pm[0]['hi'] && $pm[0]['si'] && $pm[0]['su'], 'tickets insert/update · history insert · tracking_sequence insert/update: '
                .implode('/', array_map(fn($k) => $pm[0][$k] ? 'yes' : 'NO', ['ti','tu','hi','si','su'])), 'Ask the DBA for INSERT/UPDATE on these DMTS tables for this login (or set dmts_username / dmts_password to the DMTS app login).');
            /* Documents module (DMTS inside OG, v3.18) */
            $docT = ['office_documents'=>['INSERT','UPDATE'], 'office_documents_history'=>['INSERT'], 'ticket_attachments'=>['INSERT'], 'travel_reimbursements'=>['INSERT'], 'document_notifications'=>['INSERT','UPDATE']];
            foreach ($docT as $t => $perms) {
                $ok = $q($dm, 'SELECT OBJECT_ID(?) AS o, '.implode(', ', array_map(fn($x) => "HAS_PERMS_BY_NAME('dbo.$t','OBJECT','$x') AS p_$x", $perms)), ['dbo.'.$t]);
                $fine = $ok && $ok[0]['o'] !== null && !in_array(0, array_map(fn($x) => (int)($ok[0]['p_'.$x] ?? 0), $perms), true);
                $add('Documents (DMTS inside OG)', 'Table '.$t.' ('.strtolower(implode(' / ', $perms)).')', $fine, $fine ? 'OK' : ($ok && $ok[0]['o'] === null ? 'not found' : 'no '.strtolower(implode(' / ', $perms)).' permission'),
                    'The Documents module writes the same rows as DMTS. Grant the DMTS login '.implode(' and ', $perms).' on dbo.'.$t.'.');
            }
            $ix = $q($dm, "SELECT COUNT(*) AS n FROM sys.indexes WHERE name LIKE 'IX[_]dmts[_]%'");
            $nIx = (int)($ix[0]['n'] ?? 0);
            $add('Documents (DMTS inside OG)', 'DMTS supporting indexes (9)', $nIx >= 9 ? true : null, $nIx.' of 9 present',
                'Without them the queues and counts time out at production volume (DMTS showed all zeros for the same reason). Run database/010_dmts_recommended_indexes.sql on '.$cfg['dmts_database'].', OFF-HOURS.');
            $sa = $q($dm, "SELECT CASE WHEN OBJECT_ID(N'dbo.pgr_doc_audit', N'U') IS NULL OR OBJECT_ID(N'dbo.pgr_doc_revisions', N'U') IS NULL THEN 0 ELSE 1 END AS ok");   // v4.0 phase 2
            $add('Documents (DMTS inside OG)', 'Super User audit and revisions (pgr_doc_audit, pgr_doc_revisions)', $sa && (int)$sa[0]['ok'] === 1 ? true : null, $sa && (int)$sa[0]['ok'] === 1 ? 'present' : 'missing (Super User document actions stay off; viewing works)',
                'Run database/041_pgr_document_rights_dmts.sql on '.$cfg['dmts_database'].'.');
            if ($sa && (int)$sa[0]['ok'] === 1) {
                $sp = $q($dm, "SELECT HAS_PERMS_BY_NAME('dbo.pgr_doc_audit','OBJECT','SELECT') a1, HAS_PERMS_BY_NAME('dbo.pgr_doc_audit','OBJECT','INSERT') a2, HAS_PERMS_BY_NAME('dbo.pgr_doc_revisions','OBJECT','SELECT') r1, HAS_PERMS_BY_NAME('dbo.pgr_doc_revisions','OBJECT','INSERT') r2");
                $spOk = $sp && $sp[0]['a1'] && $sp[0]['a2'] && $sp[0]['r1'] && $sp[0]['r2'];
                $add('Documents (DMTS inside OG)', 'Super User audit tables: read and add rows', (bool)$spOk, $spOk ? 'OK' : 'the DMTS login of PGR-WORKSPACE cannot read or add rows there',
                    'Ask the DBA to give the DMTS login used by PGR-WORKSPACE SELECT and INSERT on dbo.pgr_doc_audit and dbo.pgr_doc_revisions (or the same database role it has on dbo.tickets).');
            }
            // v4.6.3: Ship Document — dmts1's four OGS_ tables (shared with dmts1), and this login may write them
            $sh = $q($dm, "SELECT CASE WHEN OBJECT_ID(N'dbo.OGS_Items', N'U') IS NULL OR OBJECT_ID(N'dbo.OGS_Waybills', N'U') IS NULL OR OBJECT_ID(N'dbo.OGS_Seq', N'U') IS NULL OR OBJECT_ID(N'dbo.OGS_BranchOffices', N'U') IS NULL THEN 0 ELSE 1 END AS ok");
            $shOk = $sh && (int)$sh[0]['ok'] === 1;
            $add('Documents (DMTS inside OG)', 'Ship Document tables (065: OGS_Waybills, OGS_Items, OGS_Seq, OGS_BranchOffices)', $shOk ? true : null, $shOk ? 'present' : 'missing (Ship Document says it is not set up; normal routing works)',
                'Run database/065_dmts_ship_document.sql on '.$cfg['dmts_database'].' (dmts1 makes the same tables the first time it opens Ship Document).');
            if ($shOk) {
                $shp = $q($dm, "SELECT HAS_PERMS_BY_NAME('dbo.OGS_Items','OBJECT','INSERT') i1, HAS_PERMS_BY_NAME('dbo.OGS_Items','OBJECT','UPDATE') i2, HAS_PERMS_BY_NAME('dbo.OGS_Waybills','OBJECT','INSERT') w1,
                    HAS_PERMS_BY_NAME('dbo.OGS_Waybills','OBJECT','UPDATE') w2, HAS_PERMS_BY_NAME('dbo.OGS_Seq','OBJECT','INSERT') s1, HAS_PERMS_BY_NAME('dbo.OGS_Seq','OBJECT','UPDATE') s2, HAS_PERMS_BY_NAME('dbo.OGS_BranchOffices','OBJECT','SELECT') b1,
                    HAS_PERMS_BY_NAME('dbo.OGS_Items','OBJECT','SELECT') i0, HAS_PERMS_BY_NAME('dbo.OGS_Waybills','OBJECT','SELECT') w0");
                // SELECT on OGS_Items and OGS_Waybills matters most: without it the routing guard cannot read them and refuses every send and receive (it never lets a document pass unchecked)
                $shpOk = $shp && $shp[0]['i0'] && $shp[0]['w0'] && $shp[0]['i1'] && $shp[0]['i2'] && $shp[0]['w1'] && $shp[0]['w2'] && $shp[0]['s1'] && $shp[0]['s2'] && $shp[0]['b1'];
                $add('Documents (DMTS inside OG)', 'Ship Document tables: read, add and change rows', (bool)$shpOk, $shpOk ? 'OK' : 'the DMTS login of PGR-WORKSPACE cannot read, add or change rows there'.($shp && (!$shp[0]['i0'] || !$shp[0]['w0']) ? ' — it cannot even read them, so every send and receive is refused' : ''),
                    'Ask the DBA to give the DMTS login used by PGR-WORKSPACE SELECT, INSERT and UPDATE on dbo.OGS_Items, dbo.OGS_Waybills and dbo.OGS_Seq, and SELECT on dbo.OGS_BranchOffices.');
            }
            $proc = (string)($cfg['dmts_cheque_procedure'] ?? '[PTO-DISBURSEMENT].dbo.sp_SearchCheques');
            $pp = $q($dm, 'SELECT OBJECT_ID(?) AS id', [str_replace(['[',']'], '', $proc)]);
            $add('DMTS link', 'PTO cheque status ('.$proc.')', $pp && $pp[0]['id'] ? true : null, $pp && $pp[0]['id'] ? 'found' : 'not visible', 'Without it OG still shows where the DV is, but cannot see "Check Released" — vouchers are then released when DMTS marks them completed, or by hand.');
            if (trim((string)($cfg['dmts_url'] ?? '')) === '') $add('DMTS link', 'dmts_url', null, 'not set', "Add 'dmts_url' => 'http://SERVER/dmts/' so staff can open a code in DMTS.");
        }
    }

    /* ---------------- v4.5.0: the people and office directory (057_pgr_directory_office.sql). HRMIS and the Tracking System are only read (every statement below is a SELECT);
       the probes are those of dir_capabilities() in app/people_dir.php (this page loads no app code). A table this login cannot read is amber, never an error text: the directory then uses the next source of an office. ---------------- */
    $g = 'People and office directory (057_pgr_directory_office.sql)';
    if ($main) {
        $r = $q($main, "SELECT CASE WHEN OBJECT_ID(N'dbo.PGR_DirectoryOffice', N'U') IS NULL THEN 0 ELSE 1 END AS ok");
        $dirOk = $r && (int)$r[0]['ok'] === 1;
        $add($g, 'PGR_DirectoryOffice', $dirOk ? true : null, $dirOk ? 'present' : 'missing (a Super User cannot choose an office for a person until the script runs; offices still come from HRMIS and the sign-ins)', $wsFix('Run database/057_pgr_directory_office.sql on the OG database.'));   // v4.6.0 (final review M3): the workspace's table with the switch on
    }
    if ($hr) {
        foreach (['PDS_PersonalInfo' => 'PersonalInfoID, UseUsersProfileID', 'Plantillia' => 'PersonalInfoId, OfficeName', 'TemPost' => 'PersonalInfoId, OfficeName'] as $t => $cols) {
            $readable = $q($hr, "SELECT TOP (1) $cols FROM dbo.$t") !== false;
            $add($g, 'HRMIS dbo.'.$t.' (read only)', $readable ? true : null, $readable ? 'can be read by this login' : 'cannot be read by this login: offices then come from the last sign-in',
                'Optional. PGR-WORKSPACE only reads HRMIS and changes nothing in it. For each person\'s office to come from HRMIS, the HRMIS administrator lets this login read dbo.'.$t.'; until then the office is the one of the last sign-in.');
        }
    }
    if (isset($dm) && $dm) {
        foreach (['sub_offices' => 'office_ab, office_name, is_active', 'user_sub_office_settings' => 'user_id, has_sub_office, sub_office_ab'] as $t => $cols) {
            $readable = $q($dm, "SELECT TOP (1) $cols FROM dbo.$t") !== false;
            $add($g, 'Tracking System dbo.'.$t.' (read only)', $readable ? true : null, $readable ? 'can be read by this login' : 'cannot be read by this login: sub-offices are then left out of the office list and of the people\'s offices',
                'Optional. The Tracking System is only read here. Ask the DBA to let the Tracking System login of PGR-WORKSPACE (see DMTS link) read dbo.'.$t.'.');
        }
    } else {
        $add($g, 'Tracking System sub-offices', null, 'not checked: no connection to the Tracking System database (see DMTS link)', 'Optional. Without it the directory has no sub-offices and no Tracking System account for anybody.');
    }
}

/* ---------------- v4.6.1: Leave and Travel in PGR-WORKSPACE (063_pgr_workspace_leave_travel.sql). With the switch on: the 21 tables there, their rows next to the rows of the old copy in PGR-DMTS (amber when
   PGR-DMTS holds more: something was written to the old copy after the move) and the markers of 063. With the switch off: where they are, and red when PGR-WORKSPACE (the name script 059 gives it) has
   recorded the copy, so the line was taken out after the move and Leave and Travel read and write the old copy. Every statement is a SELECT (COUNT_BIG(*) only, no content); the ones on PGR-OG's
   connection name PGR-WORKSPACE themselves and the ones on the Tracking System read its old copy on purpose: each starts with the comment pgr-raw. ---------------- */
if (!empty($main)) {   // connected to the main database (the part above ran)
    $g = 'Leave and Travel in PGR-WORKSPACE (063)'; $where = 'Where Leave and Travel are';
    $fix063 = fn (string $db): string => 'Run database/063_pgr_workspace_leave_travel.sql on '.$db.'.';
    if ($main && $wsName === null) {
        // two statements: a statement naming a database that is not there fails as a whole
        $moved = null;
        $r = $q($main, "/*pgr-raw*/ SELECT DB_ID(N'PGR-WORKSPACE') AS lt_id");
        if (is_array($r) && isset($r[0]['lt_id'])) { $r = $q($main, "/*pgr-raw*/ SELECT AppliedAt FROM [PGR-WORKSPACE].dbo.WS_Migrations WHERE KeyName = N'063.copied'"); if (is_array($r) && $r) $moved = (string)$r[0]['AppliedAt']; }
        if ($moved !== null) $add($g, $where, false, 'moved to PGR-WORKSPACE on '.substr($moved, 0, 19).' UTC, but workspace_database is not in connection.php: Leave and Travel now read and write the old copy in PGR-DMTS',
            'Put the workspace_database line back in connection.php. To go back to v4.6.0, copy back the v4.6.0 files instead (README_v4.6.1).');
        else $add($g, $where, true, 'in the Tracking System database (dmts_database): not moved');
    } elseif ($main && $wsName !== null && !empty($there)) {
        $wsc = ws_catalog_for($wsName);
        $add($g, $where, true, 'in '.$wsName.' (workspace_database is on)');
        $pairs = fn (array $tables, callable $f): string => implode(', ', array_map($f, array_keys($tables), $tables));
        $r = $q($main, '/*pgr-raw*/ SELECT '.$pairs(WS_LEAVE_TRAVEL, fn (int $i, string $t): string => "CASE WHEN OBJECT_ID(N'{$wsc}dbo.$t', N'U') IS NULL THEN 0 ELSE 1 END AS t$i"));
        $here = []; if ($r) foreach (WS_LEAVE_TRAVEL as $i => $t) if ((int)($r[0]['t'.$i] ?? 0) === 1) $here[$i] = $t;
        $n = $here ? $q($main, '/*pgr-raw*/ SELECT '.$pairs($here, fn (int $i, string $t): string => "(SELECT COUNT_BIG(*) FROM {$wsc}dbo.$t) AS c$i")) : [];
        $old = null; $oldWhy = trim((string)($cfg['dmts_database'] ?? '')) === '' ? 'no dmts_database' : 'the Tracking System database cannot be read';
        if (isset($dm) && $dm) {   // the old copy in PGR-DMTS, on the Tracking System connection
            $r2 = $q($dm, '/*pgr-raw*/ SELECT '.$pairs(WS_LEAVE_TRAVEL, fn (int $i, string $t): string => "CASE WHEN OBJECT_ID(N'dbo.$t', N'U') IS NULL THEN 0 ELSE 1 END AS t$i"));
            $there2 = []; if ($r2) foreach (WS_LEAVE_TRAVEL as $i => $t) if ((int)($r2[0]['t'.$i] ?? 0) === 1) $there2[$i] = $t;
            $c2 = $r2 && $there2 ? $q($dm, '/*pgr-raw*/ SELECT '.$pairs($there2, fn (int $i, string $t): string => "(SELECT COUNT_BIG(*) FROM dbo.$t) AS c$i")) : ($r2 ? [] : false);
            if (is_array($c2)) { $old = []; foreach ($there2 as $i => $t) if (isset($c2[0]['c'.$i])) $old[$i] = (int)$c2[0]['c'.$i]; }
        }
        foreach (WS_LEAVE_TRAVEL as $i => $t) {
            if (!$r) { $add($g, 'dbo.'.$t, null, 'cannot be read by this login', 'Ask the DBA to let the SQL login of connection.php read ['.$wsName.'].'); continue; }
            if (!isset($here[$i])) { $add($g, 'dbo.'.$t, false, 'table missing', $fix063($wsName)); continue; }
            if (!is_array($n) || !isset($n[0]['c'.$i])) { $add($g, 'dbo.'.$t, null, 'there; its rows cannot be counted: cannot be read by this login', 'Ask the DBA to give the SQL login of connection.php read access to ['.$wsName.'].'); continue; }
            $mine = (int)$n[0]['c'.$i]; $text = number_format($mine).($mine === 1 ? ' row' : ' rows').' here';
            if ($old === null) { $add($g, 'dbo.'.$t, true, $text.' · not compared: '.$oldWhy); continue; }
            if (!array_key_exists($i, $old)) { $add($g, 'dbo.'.$t, true, $text.' · not in PGR-DMTS'); continue; }
            $more = $old[$i] > $mine;
            $add($g, 'dbo.'.$t, $more ? null : true, $text.' · '.number_format($old[$i]).' in PGR-DMTS',
                $more ? 'PGR-DMTS has more rows than '.$wsName.': was something written to the old copy after the move? Run 064_check_leave_travel.sql and tell the developer.' : '');
        }
        $r3 = $q($main, "/*pgr-raw*/ SELECT KeyName, AppliedAt FROM {$wsc}dbo.WS_Migrations WHERE KeyName IN (N'063.tables', N'063.copied')");
        foreach (['063.tables', '063.copied'] as $k) {
            $at = is_array($r3) ? (array_column($r3, 'AppliedAt', 'KeyName')[$k] ?? null) : null;
            if ($r3 === false) $add($g, 'Marker '.$k, null, 'cannot be read by this login', 'Ask the DBA to let the SQL login of connection.php read dbo.WS_Migrations in ['.$wsName.'].');
            elseif ($at === null) $add($g, 'Marker '.$k, $k === '063.copied' ? false : null, 'not recorded', 'Run database/063_pgr_workspace_leave_travel.sql on '.$wsName.' and read its messages.');   // without the copy Leave and Travel answer 503
            else $add($g, 'Marker '.$k, true, 'recorded '.substr((string)$at, 0, 19).' UTC');
        }
        $add($g, '064_check_leave_travel.sql', true, 'read-only check, run by hand');
    } elseif ($wsName !== null) {
        $add($g, $where, null, 'switched on: '.$wsName.' cannot be checked (see the PGR-WORKSPACE database group)', 'Fix what the PGR-WORKSPACE database group says first.');
    }
}

/* ---------------- v4.3.1: connection.php's own text — a setting written twice, misspelled names (names and line numbers only, never a value) ---------------- */
if (is_file(__DIR__.'/connection.php')) {
    require_once __DIR__.'/app/config_check.php';
    $gc = 'connection.php';
    $dups = pgr_config_duplicates((string)@file_get_contents(__DIR__.'/connection.php'));
    foreach ($dups as $dp) {
        $times = count($dp['lines']) === 2 ? 'twice' : count($dp['lines']).' times';
        $what = $dp['key'] !== null ? "'".$dp['key']."'" : 'an entry whose name looks like a value';   // final review I1: such a name is never shown
        $where = $dp['in'] === '' ? '' : ($dp['in'] !== null ? " in '".$dp['in']."'" : ' inside a list');
        $add($gc, $what.' is written '.$times.$where, false,
            pgr_config_lines($dp['lines']).': PHP keeps only the last one, so the earlier '.(count($dp['lines']) === 2 ? 'one is' : 'ones are').' not used.',
            $dp['key'] === null ? 'Check those lines: write each entry as \'name\' => \'value\' (the name first) and only once.'
                : ($dp['in'] === '' ? "Keep one '".$dp['key']."' => [ … ] and put every entry into it." : "Keep one '".$dp['key']."'".$where.'.'));
    }
    try { $cfgAll = og_config(); } catch (Throwable $e) { $cfgAll = []; }
    $unk = is_array($cfgAll) ? pgr_config_unknown($cfgAll) : [];
    foreach ($unk as $uk) {
        if ($uk['key'] === null) { $add($gc, "'".$uk['in']."' holds an entry without a usable name", null, 'it is ignored (its name is not shown: it looks like a value, or there is none)',
            "Write each entry as 'name' => 'value' (the name first), for example 'it_support' => '…'."); continue; }
        $add($gc, "'".$uk['key']."'".($uk['in'] !== '' ? " in '".$uk['in']."'" : '').' is not a name PGR-WORKSPACE uses', null, 'it is ignored',
            $uk['hint'] !== '' ? "Did you mean '".$uk['hint']."'?" : 'Remove it, or check its spelling against connection.sample.php.');
    }
    if (!$dups && !$unk) $add($gc, 'Settings', true, 'every setting is written once and every hand-over name is known');
}

/* ---------------- v4.0.7: hand-over to DMTS and to the older OG Workspace (one-time ticket; 049_pgr_sso_receiver.sql on each of them) ---------------- */
if (isset($cfg, $main, $q) && $main) {
    require_once __DIR__.'/app/services.php'; require_once __DIR__.'/app/sso.php';
    $g = 'PGR-WORKSPACE hand-over to DMTS, IT Support and the older OG Workspace (049 / 054)';
    $ogDb = pgr_og_workspace_db();
    $issSet = pgr_sso_issuer_setting();
    $hint = pgr_sso_host_hint();
    $siteRoot = pgr_sso_site_root((string)($_SERVER['SCRIPT_NAME'] ?? ''), __DIR__, (string)($_SERVER['DOCUMENT_ROOT'] ?? ''));   // the website's root folder, from where this installation really is
    $wanted = (bool)array_filter(array_keys(PGR_SSO_TARGETS), fn($a) => pgr_sso_secret($a) !== null);   // v4.4.0: a secret is in connection.php, so a hand-over is wanted: without sso_issuer it is a problem, not a warning
    $add($g, 'this website\'s address in tickets (sso_issuer)', $issSet !== null && $issSet !== '' ? true : ($wanted ? false : null),
        $issSet === '' ? 'set, but NOT usable: the hand-over is OFF (use scheme and host only, like https://romblon.com.ph)' : ($issSet !== null ? $issSet : 'not set: the hand-over is OFF (the DMTS, IT Support and OG Workspace cards open that system\'s normal sign-in page)'),
        "Add 'sso_issuer' => '".($hint !== '' ? $hint : 'https://your-website-address')."' to connection.php: this website's address as people type it, scheme and host only (no folder). It is written into every ticket; the Host header of a request is never trusted for it.");
    foreach (PGR_SSO_TARGETS as $aud => $label) {   // v4.2.0: DMTS, OG Workspace and IT Support
        $secret = pgr_sso_secret($aud); $url = pgr_sso_receiver_url($aud);
        // v4.0.8: what the card does now and why — the first thing to read when a card lands on that system's sign-in page
        foreach (pgr_sso_check_rows($aud, $hint, (string)($_SERVER['HTTP_HOST'] ?? ''), $siteRoot, __DIR__) as [$hl, $ho, $hd, $hf]) $add($g, $hl, $ho, $hd, $hf);
        [$so, $sd, $sf] = pgr_sso_secret_text($aud, $label, pgr_sso_secret_state($aud));   // v4.4.1: says which way the secret is missing or unusable (the value is never shown)
        $add($g, $label.': secret in connection.php (sso_secrets)', $so, $sd, $sf);
        $add($g, $label.': receiver file address', $url !== null ? true : null, $url ?? 'cannot be worked out', 'Copy sso_receivers/'.$aud.'/pgr_sso.php into the '.$label.' folder. If its address is not next to the system\'s entry address, add \'sso_urls\' => [\''.$aud.'\' => \'https://…/pgr_sso.php\'] to connection.php.');
        // compare with the receiving database when this login can read it (the secret itself is never shown)
        $conn = null; $prefix = '';
        if ($aud === 'dmts') { if (isset($dm) && $dm) { $conn = $dm; } }
        elseif ($aud === 'og' && $ogDb !== null) { $conn = $main; $prefix = '['.str_replace(']', ']]', $ogDb).'].'; }   // IT Support's database is not read from here
        if ($conn) {
            $has = $q($conn, "SELECT CASE WHEN OBJECT_ID(N'".str_replace("'", "''", $prefix)."dbo.pgr_sso_settings', N'U') IS NULL THEN 0 ELSE 1 END AS ok");
            if (!$has) $add($g, $label.': settings table in its database', null, 'this login cannot look (that is fine; press the card once to test)', 'Optional: give the PGR-WORKSPACE SQL login SELECT on dbo.pgr_sso_settings there.');
            elseif (!(int)$has[0]['ok']) $add($g, $label.': settings table in its database', null, 'dbo.pgr_sso_settings not found (script 049 not run there yet)', 'Run database/049_pgr_sso_receiver.sql on the '.$label.' database.');
            else {
                $r = $q($conn, 'SELECT audience, enabled, secret FROM '.$prefix.'dbo.pgr_sso_settings WHERE id = 1');
                if ($r) $r[0]['same'] = $secret !== null && hash_equals((string)$r[0]['secret'], $secret) ? 1 : 0;   // compared here, exactly (a database comparison can ignore upper / lower case)
                if (!$r) $add($g, $label.': secret matches the one in its database', null, 'script 049 has not created the row, or it cannot be read', 'Run database/049_pgr_sso_receiver.sql on the '.$label.' database.');
                else $add($g, $label.': secret matches the one in its database', $secret !== null && (int)$r[0]['same'] === 1 && (int)$r[0]['enabled'] === 1 && $r[0]['audience'] === $aud ? true : null,
                    $secret === null ? 'no secret in connection.php' : ((int)$r[0]['same'] === 1 ? ((int)$r[0]['enabled'] === 1 ? 'same (system "'.$r[0]['audience'].'")' : 'same, but the hand-over is switched OFF in that database') : 'DIFFERENT: tickets would be refused'),
                    'Paste the value printed by 049 on that database into connection.php (sso_secrets), or run: UPDATE dbo.pgr_sso_settings SET enabled = 1 there.');
            }
        }
    }
    // v4.0.8: the latest hand-overs, so a card that still lands on a sign-in page can be explained (no secret and no ticket is ever shown)
    foreach (pgr_sso_recent_rows($q, $main, isset($dm) && $dm ? $dm : null) as [$hl, $ho, $hd, $hf]) $add($g, $hl, $ho, $hd, $hf);
    if ($ogDb === null) {
        $rawOg = trim((string)(og_config()['og_workspace_database'] ?? ''));
        $sameOg = $rawOg !== '' && strcasecmp($rawOg, (string)(og_config()['database'] ?? '')) === 0;   // naming the PGR-WORKSPACE database itself would make everybody look like an OG Workspace account holder
        $add($g, 'og_workspace_database (who has an OG Workspace account)', null, $sameOg ? 'it names the PGR-WORKSPACE database itself, so it is ignored: the OG Workspace card is not shown to anyone' : 'not set: the OG Workspace card is not shown to anyone', "Add 'og_workspace_database' => 'NAME-OF-THE-OLD-OG-DATABASE' to connection.php. The PGR-WORKSPACE SQL login needs SELECT on its dbo.og_users (read only).");
    } else {
        $r = $q($main, 'SELECT COUNT(*) AS n, SUM(CASE WHEN status = N\'active\' AND login_allowed = 1 THEN 1 ELSE 0 END) AS usable FROM ['.str_replace(']', ']]', $ogDb).'].dbo.og_users');
        $add($g, 'og_workspace_database: read the OG Workspace accounts', $r ? true : false, $r ? (int)$r[0]['n'].' account(s), '.(int)($r[0]['usable'] ?? 0).' active — the OG Workspace card is shown only to people who have one' : 'cannot read ['.$ogDb.'].dbo.og_users (the card stays hidden for everyone)',
            'Give the PGR-WORKSPACE SQL login read access (SELECT on dbo.og_users, or db_datareader) in the OG Workspace database. Nothing is ever written there by PGR-WORKSPACE.');
    }
}

/* ---------------- Phone app & notifications (v3.14) ---------------- */
if (is_file(__DIR__.'/connection.php')) {
    require_once __DIR__.'/app/push.php';
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $add('Phone app', 'This page was opened over HTTPS', $https ? true : ($local ? null : false), $https ? 'yes' : 'no (http://)',
        'Installing OG on a phone and phone notifications only work over https:// with a trusted certificate. This is an IIS site binding (and a certificate) that IT must add once — copying files cannot do it. Until then the phone page still works in the browser, without install or notifications.');
    $add('Phone app', 'App files (manifest.php, sw.php, mobile.php, assets/mobile.js)', is_file(__DIR__.'/manifest.php') && is_file(__DIR__.'/sw.php') && is_file(__DIR__.'/mobile.php') && is_file(__DIR__.'/assets/mobile.js'), 'checked', 'Copy the files from the update zip.');
    $pdfjs = is_file(__DIR__.'/assets/pdfjs/pdf.min.js') && is_file(__DIR__.'/assets/pdfjs/pdf.worker.min.js');
    $add('Phone app', 'PDF viewer for Android (assets/pdfjs/)', $pdfjs ? true : null, $pdfjs ? 'present' : 'not added',
        'Android phones cannot show PDFs inside OG without it (iPhones can). Download pdf.js 3.11.174 (legacy build) and copy pdf.min.js and pdf.worker.min.js into assets/pdfjs/.');
    $ec = false; $ecMsg = '';
    try { $k = push_new_ec_key(); $ec = strlen($k['public']) === 65; } catch (Throwable $e) { $ecMsg = $e->getMessage(); }
    $add('Phone app', 'OpenSSL can make notification keys (P-256)', $ec, $ec ? 'yes' : $ecMsg, 'PHP\'s OpenSSL extension must be enabled. On Windows, app/openssl.cnf (in the zip) is used automatically — make sure it was copied.');
    if ($ec) {
        $enc = false; $encMsg = '';
        try { $ua = push_new_ec_key(); $blob = push_encrypt('{"t":"test"}', $ua['public'], random_bytes(16)); $enc = strlen($blob) > 86; } catch (Throwable $e) { $encMsg = $e->getMessage(); }
        $add('Phone app', 'Notification encryption self-test', $enc, $enc ? 'OK' : $encMsg, 'PHP 8.1+ with OpenSSL is needed (openssl_pkey_derive, aes-128-gcm).');
    }
    $add('Phone app', 'Certificate bundle (vendor/cacert.pem)', is_file(__DIR__.'/vendor/cacert.pem'), is_file(__DIR__.'/vendor/cacert.pem') ? 'present' : 'missing', 'Copy vendor/cacert.pem from the update zip.');
    $add('Phone app', 'HTTP client for sending', function_exists('curl_init') ? true : null, function_exists('curl_init') ? 'curl' : 'curl not enabled — using PHP streams', 'Optional: enable extension=curl in php.ini.');
    foreach (['fcm.googleapis.com'=>'Android (Chrome)', 'web.push.apple.com'=>'iPhone / iPad', 'updates.push.services.mozilla.com'=>'Firefox', 'wns2-par02p.notify.windows.com'=>'Edge on Windows'] as $host => $who) {
        $r = push_http_post('https://'.$host.'/', ['Content-Type: application/octet-stream', 'TTL: 0'], '');
        $add('Phone app', 'Server can reach '.$host.' ('.$who.')', $r['code'] > 0 ? true : ($host === 'wns2-par02p.notify.windows.com' || $host === 'updates.push.services.mozilla.com' ? null : false),
            $r['code'] > 0 ? 'reachable (HTTP '.$r['code'].')' : 'not reachable: '.$r['error'],
            'Notifications are delivered by the phone makers\' push services. Ask IT to allow outgoing HTTPS (port 443) from this server to '.$host.'. If the office uses a proxy, add \'push_proxy\' => \'http://PROXY:PORT\' to connection.php; if the network inspects HTTPS, add \'push_cafile\' => \'C:\\path\\company-ca.pem\'.');
    }
    try {
        $ready = push_ready();
        $add('Phone app', 'Notification tables (OG_Push*, OG_Notifications)', $ready, $ready ? 'present' : 'missing', 'OG creates them by itself; if the login may not create tables, run database/008_og_mobile_notifications.sql.');
        if ($ready) {
            $q2 = og_one("SELECT (SELECT COUNT(*) FROM dbo.OG_PushSubscriptions WHERE IsActive=1) AS subs, (SELECT COUNT(*) FROM dbo.OG_PushDeliveries d WHERE d.Status IN ('queued','sending') AND NOT EXISTS (SELECT 1 FROM dbo.OG_Notifications n WHERE n.Id=d.NotificationId AND n.Module IN ('donations','facilities','joborders'))) AS waiting,
                (SELECT COUNT(*) FROM dbo.OG_PushDeliveries WHERE Status='failed') AS failed");
            $add('Phone app', 'Devices and queue', ((int)$q2['failed']) === 0 ? true : null, (int)$q2['subs'].' device(s) on · '.(int)$q2['waiting'].' waiting · '.(int)$q2['failed'].' failed', 'Failed deliveries usually mean the server cannot reach the push service (see above).');
        }
    } catch (Throwable $e) { $add('Phone app', 'Notification tables', false, $e->getMessage(), 'Run database/008_og_mobile_notifications.sql.'); }
    // v4.4.0: no scheduled task is suggested any more (the deployment rules allow none): reminders run whenever someone uses PGR-WORKSPACE
    $add('Phone app', 'Reminders', true, 'checked whenever someone uses PGR-WORKSPACE (every 10 minutes at most); nothing has to be installed or scheduled on the server', '');
}

$fails = count(array_filter($checks, fn($c) => $c[2] === false));
$warns = count(array_filter($checks, fn($c) => $c[2] === null));
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>PGR-WORKSPACE setup check</title>
<link rel="stylesheet" href="assets/tokens.css?v=3.12.0">
<link rel="stylesheet" href="assets/workspace.css?v=3.9.3">
<style>
.wrap{max-width:920px;margin:0 auto;padding:32px 20px 60px}
.sum{margin:14px 0 22px}
table.db td{vertical-align:top}
.ok{color:var(--t-green);font-weight:600}.bad{color:var(--danger);font-weight:600}.warn{color:var(--t-orange);font-weight:600}
.fix{color:var(--text-2);font-size:13px;margin-top:3px}
</style></head><body><div class="wrap">
<h1>PGR-WORKSPACE setup check</h1>
<p class="muted">Read-only. Checks PHP, the database tables and columns the new version expects, and database permissions.</p>
<div class="callout sum <?=$fails ? 'warn' : 'teal'?>"><div>
<?php if ($fails): ?><strong><?=$fails?> problem<?=$fails === 1 ? '' : 's'?> found.</strong> Fix them from the top down — later items often depend on earlier ones.

<?php else: ?><strong>Everything the new version needs is in place.</strong><?php if ($warns): ?> <?=$warns?> warning<?=$warns === 1 ? '' : 's'?> below.<?php endif; ?> If you still see a database error, set <code>'show_database_errors' => true</code> in connection.php to see the exact message.<?php endif; ?>
</div></div>
<div class="table-wrap"><table class="db"><thead><tr><th>Check</th><th>Result</th></tr></thead><tbody>
<?php $last = ''; foreach ($checks as [$group, $label, $ok, $detail, $fix]): if ($group !== $last): $last = $group; ?>
<tr class="static"><td colspan="2" style="background:var(--panel);font-weight:600"><?=$h($group)?></td></tr>
<?php endif; ?>
<tr class="static"><td><?=$h($label)?></td><td><span class="<?=$ok === true ? 'ok' : ($ok === false ? 'bad' : 'warn')?>"><?=$ok === true ? '✓ OK' : ($ok === false ? '✗ Problem' : '! Check')?></span> <span class="small muted"><?=$h($detail)?></span>
<?php if ($ok !== true && $fix): ?><div class="fix">→ <?=$h($fix)?></div><?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<p class="small muted" style="margin-top:16px">PHP error log on this server: <code><?=$h(ini_get('error_log') ?: '(not set — PHP writes errors to the IIS/FastCGI log)')?></code>. Search it for the reference number shown in the error.</p>
</div></body></html>
