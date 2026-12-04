<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.6.0 — the workspace_database switch and the table-name rewrite.
 *
 * 'workspace_database' => 'PGR-WORKSPACE' in connection.php puts the people and Projects tables in their own database; absent or '' leaves everything in
 * the main database (PGR-OG) as before. The code always writes the tables as dbo.<table> (Projects as dbo.PRJ_<Name>); ws_sql() — the one place the
 * statements of the main connection pass through — turns those names into the right place for the setting. The name is read only from connection.php,
 * never from a request, and is always written bracketed with ] doubled.
 *
 * This file holds constants and functions only and does not load core.php (core.php loads this file): the pure functions work on their own, and
 * the ones that need the configuration or the database (ws_db, ws_sql, ws_catalog, ws_status, ws_assert_ready, ws_copy_marks, ws_projects_copied_at) call og_config(), og_fail() and og_one() only when they run.
 * og_query() sends every statement of the main connection through ws_sql(); og_installed() ends with ws_assert_ready(): with the switch on, a workspace
 * that is not ready is a 503, never a silent fall-back to the old tables in PGR-OG.
 * The id registry (ws_user_insert, ws_adopt_user): PGR-OG's og_users keeps making the account numbers (so the older OG, which shares that table, never meets an id twice); the workspace's og_users is the master the shell
 * reads. ws_user_insert is the only code that inserts into og_users: the registry row first, then the master row with the same id, inside the caller's transaction. Both call og_one, og_exec and og_audit when they run.
 */

/** The tables that move to the workspace database: their dbo.<name> is sent there when the switch is on. */
const WS_MOVED = ['og_users', 'PGR_ModuleAccess', 'PGR_AdminRights', 'PGR_DocRights', 'PGR_IdentityMap', 'PGR_HrmisPhotos', 'PGR_UserCertificates', 'PGR_DirectoryOffice', 'OG_Notifications', 'OG_NotifyPrefs', 'OG_PushConfig', 'OG_PushSubscriptions', 'OG_PushDeliveries'];
/** The Projects tables, after the PRJ_ prefix the code uses: PRJ_<name> in the workspace database; with the switch off it is OGT_<name> in the main one. */
const WS_PROJECT_TABLES = ['Activity', 'Comments', 'DivisionMembers', 'Divisions', 'Files', 'Mentions', 'ProjectMembers', 'Projects', 'ProjectStatus', 'RecurrencePeople', 'Recurrences',
    'RecurrenceSubtasks', 'Sections', 'Seen', 'Settings', 'Subtasks', 'TaskItems', 'TaskPeople', 'Tasks'];

/** A database name PGR-WORKSPACE writes into SQL: letters, digits, _, spaces and -, starting with a letter, digit or _, not ending in a space, at most 128 characters. */
function ws_name_valid(string $name): bool {
    return preg_match('/^[A-Za-z0-9_][A-Za-z0-9_ -]{0,127}$/D', $name) === 1 && !str_ends_with($name, ' ');
}
/** The workspace database named in connection.php, or null when the switch is off (the line is absent or ''). A name that is not valid, or that is the main database itself, is a 503. */
function ws_db(): ?string {
    $config = og_config();
    $name = $config['workspace_database'] ?? '';
    if ($name === '') return null;
    if (!is_string($name) || !ws_name_valid($name)) og_fail('The workspace_database setting in connection.php is not a valid database name. Use letters, digits, spaces, - or _ only.', 503);
    if (strcasecmp($name, (string)($config['database'] ?? '')) === 0) og_fail('workspace_database names the main database itself. Remove the line, or name the PGR-WORKSPACE database.', 503);
    return $name;
}
function ws_enabled(): bool { return ws_db() !== null; }
/** The two lists in one place: the moved tables, and the Projects tables (without the PRJ_ prefix). */
function ws_moved(): array { return ['tables'=>WS_MOVED, 'projects'=>WS_PROJECT_TABLES]; }
/** What goes in front of dbo. for a table of the workspace database: '' when off, '[PGR-WORKSPACE].' when on. Pure. */
function ws_catalog_for(?string $db): string { return $db === null || $db === '' ? '' : '['.str_replace(']', ']]', $db).'].'; }
function ws_catalog(): string { return ws_catalog_for(ws_db()); }
/**
 * A statement written for the one-database layout, sent to where the tables are. Pure: $db is the workspace database or null (off).
 * Every dbo.<moved table>, dbo.CA_<attendance table> and dbo.PRJ_<Projects table> (whole names, any case, also inside OBJECT_ID(N'...') and COL_LENGTH(N'...') text) is changed:
 * on, [<db>]. goes in front (the name and its case are kept); off, a Projects table's PRJ_ becomes OGT_ (the old tables) and the rest is left as it is.
 * A name that has something in front of it (a ].dbo.x or x.dbo.x qualified name, or the end of a longer word) is left alone, so a statement is never
 * rewritten twice. A statement whose trimmed text starts with the comment pgr-raw (slash, star, pgr-raw, star, slash) is returned unchanged in both
 * modes: the id registry has to reach the main database.
 */
function ws_sql_for(string $sql, ?string $db): string {
    static $pattern = null;
    if (($db === null || $db === '') && preg_match('/\bdbo\.PRJ_[A-Za-z_]+/i', $sql)) {
        og_fail('Projects requires workspace_database=PGR-WORKSPACE. OG project tables are never used by this installation.', 503);
    }
    if (stripos($sql, 'dbo.') === false || str_starts_with(ltrim($sql), '/*pgr-raw*/')) return $sql;
    if ($pattern === null) {
        $names = fn (array $list): string => implode('|', array_map(fn (string $name): string => preg_quote($name, '/'), $list));
        // group 1 is "dbo.", group 2 the PRJ_ of a Projects table (not set for a moved one); a character before "dbo." that can end a name, a "." or a "]." means it is qualified already
        $pattern = '/(?<![A-Za-z0-9_.])(dbo\.)(?:(PRJ_)(?:'.$names(WS_PROJECT_TABLES).')|(?:'.$names([...WS_MOVED, 'CA_Events', 'CA_Attendees']).'))(?![A-Za-z0-9_])/i';
    }
    $catalog = ws_catalog_for($db);
    return preg_replace_callback($pattern, static function (array $m) use ($catalog): string {
        if ($catalog !== '') return $catalog.$m[0];
        return ($m[2] ?? '') !== '' ? $m[1].'OGT_'.substr($m[0], strlen($m[1]) + strlen($m[2])) : $m[0];
    }, $sql) ?? og_fail('The database statement could not be prepared.', 500);
}
/** The statement for the main connection (og_query calls this for every one). */
function ws_sql(string $sql): string { return ws_sql_for($sql, ws_db()); }
/** The WS_Migrations keys of the two copies (060: people and rights, 061: Projects): the workspace is ready only when both are recorded (final review I1, ruling R17). */
const WS_COPY_MARKERS = ['060.copied', '061.projects_copied', '065.notifications_copied'];
/** v4.6.1: the 21 tables of Leave and Travel (the employee portal's tables the engine uses) that script 063 copies from PGR-DMTS into the workspace database; with the switch on the engine (app/wf_core.php) uses them there. portal_meta, portal_login_limits and portal_workflow_migrations stay in PGR-DMTS. */
const WS_LEAVE_TRAVEL = ['portal_employees', 'portal_heads', 'portal_roles', 'portal_requests', 'portal_actions', 'portal_request_travellers', 'portal_budget_reviews', 'portal_files', 'portal_credits',
    'portal_credit_ledger', 'portal_credit_movements', 'portal_credit_periods', 'portal_credit_post_exceptions', 'portal_travel_orders', 'portal_travel_order_requests', 'portal_travel_order_files',
    'portal_travel_order_mail', 'portal_travel_order_seq', 'portal_travel_order_month_seq', 'portal_audit', 'portal_dmts_links'];
/** v4.6.1: the WS_Migrations key script 063 records when the copy is made: with the switch on, Leave and Travel answer 503 until it is there (wf_status in app/wf_core.php). */
const WS_LEAVE_TRAVEL_COPIED = '063.copied';
/**
 * v4.6.2: with the switch off, when were Leave and Travel copied into PGR-WORKSPACE (063.copied)? Asked by wf_assert_not_moved() (app/wf_core.php): the workspace_database line, and with it the name,
 * is gone, so the name PGR-WORKSPACE is looked for, as the Installation check does: the database, then its WS_Migrations, then the marker, each only when the one before is there (a database or a
 * table that is not there means "not moved", not an error). null = not moved; a statement that fails throws. They start with the comment pgr-raw: they name their database on purpose.
 */
function ws_lt_moved_at(): ?string {
    if (!isset(og_one("/*pgr-raw*/ SELECT DB_ID(N'PGR-WORKSPACE') AS lt_db")['lt_db'])) return null;
    if (!isset(og_one("/*pgr-raw*/ SELECT OBJECT_ID(N'[PGR-WORKSPACE].dbo.WS_Migrations', N'U') AS lt_mig")['lt_mig'])) return null;
    $at = og_one("/*pgr-raw*/ SELECT AppliedAt FROM [PGR-WORKSPACE].dbo.WS_Migrations WHERE KeyName = N'".WS_LEAVE_TRAVEL_COPIED."'")['AppliedAt'] ?? null;
    return $at === null ? null : (string)$at;
}
/**
 * Is the workspace database ready? Once per request (the answer is kept): one statement asks OBJECT_ID of each of the 28 tables PGR-WORKSPACE needs in it — the 8 moved tables, the 19 PRJ_ tables and
 * WS_Migrations (script 060 and 061 make them) — as the columns t0 .. t27. It starts with the comment pgr-raw (it names its tables with the database in front already). When every table is there, one
 * statement more (ws_copy_marks) asks for the copy markers 060.copied and 061.projects_copied: 060 and 061 make their tables before they copy, and tables without the copy would make every person a plain
 * member at sign-in and start the Projects ids at 1. Answer: enabled (the switch), ok (nothing missing; true when the switch is off), db (the name, null when off), missing (the names of the tables that are
 * not there, in that order, or the copy markers that are not recorded) and reason ('' when ok; 'tables missing'; 'copy not recorded'; or 'cannot be read by this login' when a statement failed: then every table,
 * or both markers, count as missing). An invalid name is a 503 from ws_db().
 */
function ws_status(): array {
    static $status = null;
    if ($status !== null) return $status;
    $db = ws_db();
    if ($db === null) return $status = ['enabled'=>false, 'ok'=>true, 'db'=>null, 'missing'=>[], 'reason'=>''];
    $tables = array_merge(WS_MOVED, array_map(fn (string $name): string => 'PRJ_'.$name, WS_PROJECT_TABLES), ['WS_Migrations']);
    $columns = [];
    foreach ($tables as $i => $table) $columns[] = "CASE WHEN OBJECT_ID(N'".ws_catalog_for($db)."dbo.$table', N'U') IS NULL THEN 0 ELSE 1 END AS t$i";
    try { $row = og_one('/*pgr-raw*/ SELECT '.implode(', ', $columns)); }
    catch (OgError) { $row = null; }   // a login that cannot read the database, or one that is not there: og_sql_error() has logged it
    if ($row === null) return $status = ['enabled'=>true, 'ok'=>false, 'db'=>$db, 'missing'=>$tables, 'reason'=>'cannot be read by this login'];
    $missing = [];
    foreach ($tables as $i => $table) if ((int)($row['t'.$i] ?? 0) !== 1) $missing[] = $table;
    if ($missing) return $status = ['enabled'=>true, 'ok'=>false, 'db'=>$db, 'missing'=>$missing, 'reason'=>'tables missing'];
    try { $marks = ws_copy_marks(); }
    catch (OgError) { return $status = ['enabled'=>true, 'ok'=>false, 'db'=>$db, 'missing'=>WS_COPY_MARKERS, 'reason'=>'cannot be read by this login']; }
    $missing = array_values(array_filter(WS_COPY_MARKERS, fn (string $key): bool => ($marks[$key] ?? null) === null));
    return $status = ['enabled'=>true, 'ok'=>$missing === [], 'db'=>$db, 'missing'=>$missing, 'reason'=>$missing === [] ? '' : 'copy not recorded'];
}
/** With the switch on and the workspace not ready: a 503 that names what is missing (the first five tables, or the copy markers). Never falls back to PGR-OG. Does nothing when the switch is off or the workspace is ready. */
function ws_assert_ready(): void {
    $status = ws_status();
    if (!$status['enabled'] || $status['ok']) return;
    $missing = $status['missing'];
    if ($status['reason'] === 'copy not recorded') og_fail('PGR-WORKSPACE is switched on in connection.php (workspace_database), but in ['.$status['db'].'] the copy is not recorded ('.implode(' / ', $missing).'): run database/060_pgr_workspace_users_rights.sql and '
        .'061_pgr_workspace_projects.sql on it and read their messages. Nothing was read from PGR-OG instead.', 503);
    og_fail('PGR-WORKSPACE is switched on in connection.php (workspace_database), but ['.$status['db'].'] is missing '.implode(', ', array_slice($missing, 0, 5)).(count($missing) > 5 ? ', and '.(count($missing) - 5).' more' : '')
        .' or cannot be read. Run database/060_pgr_workspace_users_rights.sql and 061_pgr_workspace_projects.sql on it, or check the SQL login\'s access. Nothing was read from PGR-OG instead.', 503);
}
/**
 * The AppliedAt of the WS_Migrations rows 060.copied and 061.projects_copied, as the database writes them (null for a row that is not there): ['060.copied'=>…, '061.projects_copied'=>…]. One statement (one row,
 * one subquery per key), kept for the request; a statement that failed throws and is not kept. Shared by the readiness check and ws_projects_copied_at(). It starts with the comment pgr-raw: it names the workspace
 * itself. Call it with the switch on only.
 */
function ws_copy_marks(): array {
    static $marks = null;
    if ($marks !== null) return $marks;
    $at = fn (string $key): string => '(SELECT AppliedAt FROM '.ws_catalog().'dbo.WS_Migrations WHERE KeyName=N\''.$key.'\')';
    $row = og_one('/*pgr-raw*/ SELECT '.$at('060.copied').' AS users_copied, '.$at('061.projects_copied').' AS projects_copied, '.$at('065.notifications_copied').' AS notifications_copied');
    return $marks = ['060.copied'=>$row['users_copied'] ?? null, '061.projects_copied'=>$row['projects_copied'] ?? null, '065.notifications_copied'=>$row['notifications_copied'] ?? null];
}
/**
 * When the Projects data was copied into the workspace: the time script 061 recorded as WS_Migrations key 061.projects_copied, as the database writes it (read by ws_copy_marks). Null when the switch is off (nothing is
 * asked), when there is no such row, and when its value is not a time (a date, a space or T, a time, up to 7 fraction digits: notify_shown_sql() writes the value into its statement text, so only that one form may be).
 * The answer is kept for the request, a null too; a statement that failed is not kept.
 */
function ws_projects_copied_at(): ?string {
    if (!ws_enabled()) return null;
    $at = ws_copy_marks()['061.projects_copied'];
    return is_string($at) && preg_match('/^\d{4}-\d\d-\d\d[ T]\d\d:\d\d:\d\d(\.\d{1,7})?$/D', $at) === 1 ? $at : null;
}

/** The og_users columns ws_user_insert may write. Their names go into the statement text, so nothing else may. */
const WS_USER_COLUMNS = ['hrmis_id', 'username', 'full_name', 'department', 'position', 'role', 'status', 'login_allowed', 'contact', 'notes', 'is_super_user', 'admin_access', 'office_ab'];

/**
 * The one place an og_users row is made (spec 4.4). $values: column => value, the keys from WS_USER_COLUMNS only (anything else, or nothing, is a 500 before any statement). Call it inside og_tx (every caller is).
 * The id is made by PGR-OG's table first: INSERT INTO dbo.og_users(<cols>) OUTPUT INSERTED.id AS id, written with the comment pgr-raw in front (see ws_sql_for), so it is not rewritten to the workspace. With the switch on the master
 * row follows, with the same id: INSERT INTO dbo.og_users(id, <cols>), which ws_sql sends to the workspace. Registry first, always, so the locks are taken in one order; if the master INSERT fails the caller's transaction takes the registry row back.
 * $registryId is for ws_adopt_user alone: the person already has that id in the registry, so only the master row is written. Returns the id.
 */
function ws_user_insert(array $values, ?int $registryId = null): int {
    $columns = array_keys($values);
    if (!$columns || array_diff($columns, WS_USER_COLUMNS)) og_fail('The account could not be saved: the list of columns is not one og_users takes.', 500);
    $list = implode(',', $columns); $marks = implode(',', array_fill(0, count($columns), '?')); $params = array_values($values);
    if ($registryId === null) {
        $made = og_one('/*pgr-raw*/ INSERT INTO dbo.og_users('.$list.') OUTPUT INSERTED.id AS id VALUES ('.$marks.')', $params);
        $registryId = (int)($made['id'] ?? 0);
        if ($registryId < 1) og_fail('The account number could not be made. Nothing was saved.', 500);
    }
    if (ws_enabled()) og_exec('INSERT INTO dbo.og_users(id,'.$list.') VALUES (?,'.$marks.')', array_merge([$registryId], $params));
    return $registryId;
}

/**
 * A person the OLDER OG made after the copy (she is in PGR-OG's og_users, the registry, and not in the workspace master yet) is copied into the master with her own id before her first lookup. Call it inside the
 * caller's og_tx, after the caller's og_meta WITH(UPDLOCK,HOLDLOCK) read. The switch off: null, no statement. The registry is asked by HRMIS id; by username only when the caller has no HRMIS id. The registry row must
 * have an HRMIS id (an old account that never had one cannot be matched, and is left alone). The master has her already: null, or a 409 when her id there is not the registry's (never merged). The master holds her
 * username for another HRMIS id: 409. Otherwise the registry row is copied as a member (no Super User, no Administration; no rights row of the registry's old tables is read), og_audit gets account_adopted, and her
 * id is returned. A caller with an HRMIS id who is not in the registry, and not in the master, while the registry holds her username for a row with another HRMIS id: that is another person's account, which is never adopted
 * for her: the same 409 (the registry's unique username key would refuse her INSERT with a database error); nothing is written, the caller's transaction goes back. $clash is the sentence of those two 409s:
 * the sign-in's by default; the picker (dir_ensure_account) passes its own, the one it gives with the switch off.
 */
function ws_adopt_user(?string $hrmisId, ?string $username, ?string $clash = null): ?int {
    if (!ws_enabled()) return null;
    $registry = null; $clash ??= 'This username is linked to another PGR-WORKSPACE account. Contact your administrator.';
    if (($hrmisId ?? '') !== '') {
        $registry = og_one('/*pgr-raw*/ SELECT * FROM dbo.og_users WHERE hrmis_id=?', [$hrmisId]);
        if (!$registry) {   // she is not in the registry: only the username can still be hers to lose
            $held = ($username ?? '') !== '' ? og_one('/*pgr-raw*/ SELECT hrmis_id FROM dbo.og_users WHERE username=?', [$username]) : null;
            if ($held && (string)($held['hrmis_id'] ?? '') !== '' && !og_one('SELECT id FROM dbo.og_users WHERE hrmis_id=?', [$hrmisId])) og_fail($clash, 409);
            return null;
        }
    }
    elseif (($username ?? '') !== '') $registry = og_one('/*pgr-raw*/ SELECT * FROM dbo.og_users WHERE username=?', [$username]);
    $hrmis = (string)($registry['hrmis_id'] ?? '');
    if (!$registry || $hrmis === '') return null;
    $id = (int)$registry['id'];
    $master = og_one('SELECT id FROM dbo.og_users WHERE hrmis_id=?', [$hrmis]);
    if ($master) {
        if ((int)$master['id'] !== $id) og_fail('This person has a different account number in PGR-OG ('.$id.') and in PGR-WORKSPACE ('.(int)$master['id'].'). Ask IT to check the account before signing in.', 409);
        return null;
    }
    if (og_one('SELECT id FROM dbo.og_users WHERE username=? AND hrmis_id<>?', [(string)$registry['username'], $hrmis])) og_fail($clash, 409);
    ws_user_insert(['hrmis_id'=>$hrmis, 'username'=>$registry['username'], 'full_name'=>$registry['full_name'] ?? '', 'department'=>$registry['department'] ?? '', 'position'=>$registry['position'] ?? '',
        'role'=>'member', 'status'=>$registry['status'] ?? 'active', 'login_allowed'=>(int)($registry['login_allowed'] ?? 1), 'contact'=>$registry['contact'] ?? '', 'notes'=>$registry['notes'] ?? '',
        'is_super_user'=>0, 'admin_access'=>0, 'office_ab'=>$registry['office_ab'] ?? null], $id);
    og_audit(null, $id, 'account_adopted', null, ['from'=>'PGR-OG registry']);
    return $id;
}
