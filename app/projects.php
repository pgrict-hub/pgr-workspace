<?php
declare(strict_types=1);
/*
 * Projects (called Tasks up to v4.5.0) — projects, assignments, recurring tasks and compliance for Office of the Governor employees.
 *
 * Decisions of the Office (Oct 2026): people = HRMIS employees whose Department is the Office of the Governor
 * (the exact text is a setting); anyone among them may assign to anyone among them; an unfinished task is MISSED at the
 * end of its due day and both the person who assigned it and the division head(s) are alerted. Divisions and their heads
 * are kept in Projects settings by Super Admins.
 * v3.29: Updates (what other people changed since I last looked), @mentions, photos/PDFs on comments (kept in the database),
 * "Waiting for …", reminders the day before, and the upgrade of servers that ran the v3.21 scripts.
 * v4.5.0: the people pickers and ogt_person use the people and office directory (app/people_dir.php): someone who never signed in is offered and gets her account when she is chosen.
 * Tables dbo.PRJ_<Name>. With workspace_database off og_query() sends them as the old OGT_<Name> tables of PGR-OG (database/011, 013, 014, 016, 017, 018), which OG creates itself on first use; with it on they are the PRJ_ tables of the workspace database (script 061):
 * ogt_install() then only checks that the workspace is ready (a 503 when it is not) and creates nothing. The PHP names (ogt_, OGT_STATUS, ...) keep their prefix.
 */
require_once __DIR__.'/core.php';
if (is_file(__DIR__.'/notify.php')) require_once __DIR__.'/notify.php';
require_once __DIR__.'/projects_lists.php';
require_once __DIR__.'/people_dir.php';   // v4.5.0: the pickers (ogt_people) and ogt_person are the directory's

const OGT_STATUS = ['open'=>'To do', 'done'=>'Done', 'missed'=>'Missed', 'cancelled'=>'Cancelled'];
const OGT_RULES = ['daily'=>'Every day', 'weekdays'=>'Every weekday (Mon–Fri)', 'weekly'=>'Every week on…', 'monthly'=>'Every month on day…', 'monthly_last'=>'Every month on the last day', 'yearly'=>'Every year on…'];
const OGT_AHEAD_DAYS = 6;                       // recurring tasks appear this many days before they are due
const OGT_DEFAULT_DEPARTMENTS = 'Office of the Governor';
const OGT_FILE_MAX = 10 * 1024 * 1024;          // one attachment (photo or PDF)
const OGT_FILE_PART = 512 * 1024;               // the largest part of an upload the server accepts (the app sends 256 KB parts)
const OGT_FILES_PER_COMMENT = 5;
const OGT_UPDATES_DAYS = 30;                    // Updates show what changed in the last 30 days

/* ======================================================================= install, time, settings */

/** Runs one of OG's own database scripts (batches split on GO); batches containing $skip (the closing report) are left out. */
function ogt_run_sql(string $file, string $skip = 'AS created_table'): void {
    foreach (preg_split('/^\s*GO\s*$/mi', (string)@file_get_contents(dirname(__DIR__).'/database/'.$file)) ?: [] as $batch) {
        $batch = trim($batch);
        if ($batch === '' || ($skip !== '' && stripos($batch, $skip) !== false)) continue;
        $st = @sqlsrv_query(og_db(), $batch);
        if ($st !== false) { while (@sqlsrv_next_result($st)) {} sqlsrv_free_stmt($st); }
        else error_log('OG tasks '.$file.': '.implode(' | ', array_column(sqlsrv_errors() ?: [], 'message')));
    }
    $st = @sqlsrv_query(og_db(), 'SET NOCOUNT OFF');   // the scripts turn it on for the connection; other code counts changed rows
    if ($st !== false) sqlsrv_free_stmt($st);
}
function ogt_install(): void {
    static $done = false;
    if (!ws_enabled()) og_fail('Projects requires the independent PGR-WORKSPACE database. Restore workspace_database in connection.php.', 503);
    if ($done) return;
    if (ws_enabled()) { ws_assert_ready(); $done = true; return; }   // v4.6.0: with workspace_database on the PRJ_ tables are script 061's: this only checks them (a 503 when they are not there) and never runs a script or an upgrade
    // fast path: everything of v3.29 is there (one small query on every request)
    if ((int)(og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.PRJ_Files', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.PRJ_Seen', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.PRJ_Mentions', N'U') IS NOT NULL
            AND OBJECT_ID(N'dbo.PRJ_ProjectStatus', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.PRJ_RecurrenceSubtasks', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.PRJ_RecurrencePeople', N'U') IS NOT NULL
            AND COL_LENGTH(N'dbo.PRJ_Activity', N'SubtaskId') IS NOT NULL AND COL_LENGTH(N'dbo.PRJ_Tasks', N'WaitingNote') IS NOT NULL AND COL_LENGTH(N'dbo.PRJ_Subtasks', N'DueDate') IS NOT NULL
            AND COL_LENGTH(N'dbo.PRJ_TaskPeople', N'RoleName') IS NOT NULL AND COL_LENGTH(N'dbo.PRJ_RecurrencePeople', N'RoleName') IS NOT NULL AND COL_LENGTH(N'dbo.PRJ_Recurrences', N'ProjectId') IS NOT NULL
            AND COL_LENGTH(N'dbo.PRJ_Tasks', N'AssignerHrmisId') >= 256 AND COL_LENGTH(N'dbo.PRJ_DivisionMembers', N'HrmisId') >= 256 THEN 1 ELSE 0 END AS ok")['ok'] ?? 0) === 1) { $done = true; return; }
    $have = array_column(og_all("SELECT name FROM sys.tables WHERE name LIKE N'OGT[_]%'"), 'name');
    $need = ['OGT_Settings', 'OGT_Divisions', 'OGT_DivisionMembers', 'OGT_Recurrences', 'OGT_Tasks', 'OGT_Comments', 'OGT_Activity'];
    if (array_diff($need, $have)) {
        ogt_run_sql('011_og_tasks.sql');
        $have = array_column(og_all("SELECT name FROM sys.tables WHERE name LIKE N'OGT[_]%'"), 'name');
        if ($missing = array_diff($need, $have)) og_fail('Projects is not installed yet. Run database/011_og_tasks.sql in SQL Server Management Studio on the OG database (missing: '.implode(', ', $missing).').', 503);
    }
    ogt_widen_ids();
    ogt_upgrade_shared();
    ogt_upgrade_projects();
    ogt_upgrade_status();
    ogt_upgrade_updates();
    $done = true;
}
/** v3.20.1: HRMIS employee IDs are longer than 40 characters — widen the columns (database/013) and repair division members saved shortened. */
function ogt_widen_ids(): void {
    $len = (int)(og_one("SELECT COL_LENGTH(N'dbo.PRJ_DivisionMembers', N'HrmisId') AS n")['n'] ?? 0);
    $tl = (int)(og_one("SELECT COL_LENGTH(N'dbo.PRJ_Tasks', N'AssignerHrmisId') AS n")['n'] ?? 0);
    if ($len >= 256 && $tl >= 256) return;
    ogt_run_sql('013_og_tasks_longer_ids.sql', 'INFORMATION_SCHEMA.COLUMNS');
    if ((int)(og_one("SELECT COL_LENGTH(N'dbo.PRJ_Tasks', N'AssignerHrmisId') AS n")['n'] ?? 0) < 256 || (int)(og_one("SELECT COL_LENGTH(N'dbo.PRJ_DivisionMembers', N'HrmisId') AS n")['n'] ?? 0) < 256)
        og_fail('Projects needs a small database update. Run database/013_og_tasks_longer_ids.sql in SQL Server Management Studio on the OG database.', 503);
    // division members saved before this fix hold only the first 40 characters of the ID: restore the full ID from HRMIS
    foreach (og_all('SELECT DivisionId, HrmisId FROM dbo.PRJ_DivisionMembers WHERE LEN(HrmisId)=40') as $m) {
        $prefix = strtr((string)$m['HrmisId'], ['!'=>'!!', '%'=>'!%', '_'=>'!_', '['=>'![']);
        try { $full = og_all("SELECT TOP (2) CAST(UsersProfileId AS nvarchar(128)) AS id FROM dbo.UsersProfile WHERE CAST(UsersProfileId AS nvarchar(128)) LIKE ? ESCAPE '!'", [$prefix.'%'], 'hrmis'); }
        catch (Throwable) { continue; }
        if (count($full) !== 1 || $full[0]['id'] === $m['HrmisId']) continue;
        if (og_one('SELECT 1 AS x FROM dbo.PRJ_DivisionMembers WHERE DivisionId=? AND HrmisId=?', [(int)$m['DivisionId'], $full[0]['id']])) continue;
        og_exec('UPDATE dbo.PRJ_DivisionMembers SET HrmisId=? WHERE DivisionId=? AND HrmisId=?', [$full[0]['id'], (int)$m['DivisionId'], $m['HrmisId']]);
    }
}
/** v3.21: several people in charge of one task, and sub-tasks (database/014). Also upgrades the v3.21 table names. */
function ogt_upgrade_shared(): void {
    $ok = "SELECT CASE WHEN OBJECT_ID(N'dbo.PRJ_TaskPeople', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.PRJ_Subtasks', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.PRJ_RecurrencePeople', N'U') IS NOT NULL
        AND OBJECT_ID(N'dbo.PRJ_RecurrenceSubtasks', N'U') IS NOT NULL AND COL_LENGTH(N'dbo.PRJ_Subtasks', N'DueDate') IS NOT NULL
        AND NOT EXISTS (SELECT 1 FROM sys.tables WHERE name IN (N'OGT_RecPeople', N'OGT_RecSubtasks')) THEN 1 ELSE 0 END AS ok";   // the v3.21 names are gone (a physical-name check of the old layout, like the catalogue lines of ogt_install; off mode only)
    if ((int)(og_one($ok)['ok'] ?? 0) === 1) return;
    ogt_run_sql('014_og_tasks_shared_subtasks.sql');
    if ((int)(og_one($ok)['ok'] ?? 0) !== 1) og_fail('Projects needs a database update for shared tasks and sub-tasks. Run database/014_og_tasks_shared_subtasks.sql in SQL Server Management Studio on the OG database.', 503);
}
/** v3.23: Projects, sections, task position, Responsible/Monitor roles (database/016). */
function ogt_upgrade_projects(): void {
    $ok = "SELECT CASE WHEN OBJECT_ID(N'dbo.PRJ_Sections', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.PRJ_ProjectMembers', N'U') IS NOT NULL AND COL_LENGTH(N'dbo.PRJ_Tasks', N'SortOrder') IS NOT NULL
        AND COL_LENGTH(N'dbo.PRJ_TaskPeople', N'RoleName') IS NOT NULL AND COL_LENGTH(N'dbo.PRJ_RecurrencePeople', N'RoleName') IS NOT NULL AND COL_LENGTH(N'dbo.PRJ_Recurrences', N'ProjectId') IS NOT NULL THEN 1 ELSE 0 END AS ok";
    if ((int)(og_one($ok)['ok'] ?? 0) === 1) return;
    ogt_run_sql('016_og_tasks_projects.sql');
    if ((int)(og_one($ok)['ok'] ?? 0) !== 1) og_fail('Projects needs a database update for projects and sections. Run database/016_og_tasks_projects.sql in SQL Server Management Studio on the OG database.', 503);
}
/** v3.25: project status updates (database/017). */
function ogt_upgrade_status(): void {
    if (og_one("SELECT OBJECT_ID(N'dbo.PRJ_ProjectStatus', N'U') AS t")['t'] ?? null) return;
    ogt_run_sql('017_og_project_status.sql');
    if (!(og_one("SELECT OBJECT_ID(N'dbo.PRJ_ProjectStatus', N'U') AS t")['t'] ?? null))
        og_fail('Projects needs a small database update. Run database/017_og_project_status.sql in SQL Server Management Studio on the OG database.', 503);
}
/** v3.29: Updates, @mentions, attachments, Waiting for (database/018). */
function ogt_upgrade_updates(): void {
    $ok = "SELECT CASE WHEN OBJECT_ID(N'dbo.PRJ_Files', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.PRJ_Seen', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.PRJ_Mentions', N'U') IS NOT NULL
        AND COL_LENGTH(N'dbo.PRJ_Activity', N'ActorHrmisId') IS NOT NULL AND COL_LENGTH(N'dbo.PRJ_Activity', N'SubtaskId') IS NOT NULL AND COL_LENGTH(N'dbo.PRJ_Tasks', N'WaitingNote') IS NOT NULL THEN 1 ELSE 0 END AS ok";
    if ((int)(og_one($ok)['ok'] ?? 0) === 1) return;
    ogt_run_sql('018_og_tasks_updates.sql');
    if ((int)(og_one($ok)['ok'] ?? 0) !== 1) og_fail('Projects needs a database update (v3.29: updates, mentions, attachments). Run database/018_og_tasks_updates.sql in SQL Server Management Studio on the OG database.', 503);
}
function ogt_tz(): DateTimeZone { static $tz; return $tz ??= new DateTimeZone('Asia/Manila'); }
function ogt_today(): string { return (new DateTimeImmutable('now', ogt_tz()))->format('Y-m-d'); }
function ogt_setting(string $key, string $default = ''): string { $r = og_one('SELECT Value FROM dbo.PRJ_Settings WHERE KeyName=?', [$key]); return $r ? (string)$r['Value'] : $default; }
function ogt_setting_set(string $key, string $value): void {
    og_exec('UPDATE dbo.PRJ_Settings SET Value=?, UpdatedAt=SYSUTCDATETIME() WHERE KeyName=?', [$value, $key]);
    og_exec('INSERT dbo.PRJ_Settings(KeyName,Value) SELECT ?,? WHERE NOT EXISTS (SELECT 1 FROM dbo.PRJ_Settings WHERE KeyName=?)', [$key, $value, $key]);
}
/** Takes a once-per-period turn (the sweep every 5 minutes, a reminder once a day): true for exactly one request. */
function ogt_claim(string $key, string $value, string $sqlCondition, array $p): bool {
    try { og_exec("INSERT dbo.PRJ_Settings(KeyName,Value) SELECT ?,N'' WHERE NOT EXISTS (SELECT 1 FROM dbo.PRJ_Settings WITH (UPDLOCK, HOLDLOCK) WHERE KeyName=?)", [$key, $key]); }
    catch (Throwable) { /* another request created it at the same moment */ }
    return (bool)og_one("UPDATE dbo.PRJ_Settings SET Value=?, UpdatedAt=SYSUTCDATETIME() OUTPUT INSERTED.KeyName AS k WHERE KeyName=? AND ($sqlCondition)", array_merge([$value, $key], $p));
}
function ogt_departments(): array {
    return array_values(array_filter(array_map('trim', explode(',', ogt_setting('departments', OGT_DEFAULT_DEPARTMENTS)))));
}
/**
 * One line of a task's history. It is also what "Updates" shows: who did it (ActorHrmisId, from the signed-in person;
 * NULL for OG itself) and what it points at (a comment or a sub-task, for the deep link). Returns the new row's id.
 */
function ogt_activity(?int $taskId, ?int $recId, string $actor, string $action, string $summary, array $ref = []): int {
    $hid = $actor === 'PGR-WORKSPACE' ? null : (($GLOBALS['ogt_actor_hid'] ?? '') ?: null);
    $r = og_one('INSERT dbo.PRJ_Activity(TaskId,RecurrenceId,ActorName,ActorHrmisId,ActionName,Summary,CommentId,SubtaskId) OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?,?,?,?)',
        [$taskId, $recId, mb_substr($actor, 0, 200), $hid, mb_substr($action, 0, 40), mb_substr($summary, 0, 500), $ref['comment'] ?? null, $ref['subtask'] ?? null]);
    return (int)($r['id'] ?? 0);
}

/* ======================================================================= people */

/** The signed-in person in Tasks terms. Super Admins may always open Tasks (to set it up). */
function ogt_me(array $user): array {
    // v3.26: Tasks is for everyone the OG admins gave access in Users (any department). People are identified by their HRMIS link.
    $hid = trim((string)($user['hrmis_id'] ?? ''));
    $super = pgr_admin_can($user, 'modules');   // v4.0: Tasks administration = Administration + Business-module administrator right
    if ($hid === '' && !$super) og_fail('Your PGR-WORKSPACE account is not linked to HRMIS yet, so tasks cannot be given to you. Ask an administrator to link it in Users & Access Rights.', 403);
    // heads of ACTIVE divisions only (an inactive division gives no access and no alerts)
    $heads = $hid !== '' ? array_map('intval', array_column(og_all('SELECT m.DivisionId FROM dbo.PRJ_DivisionMembers m JOIN dbo.PRJ_Divisions d ON d.Id=m.DivisionId AND d.IsActive=1 WHERE m.HrmisId=? AND m.IsHead=1', [$hid]), 'DivisionId')) : [];
    $GLOBALS['ogt_actor_hid'] = $hid; $GLOBALS['ogt_actor_id'] = (int)$user['id'];   // for the activity line, and for the audit row of an account made for a person she chooses (ogt_person)
    return ['userId'=>(int)$user['id'], 'hid'=>$hid, 'name'=>(string)$user['full_name'], 'tagged'=>$hid !== '', 'super'=>$super, 'headOf'=>$heads];
}
/** The row Tasks sends for a person: HRMIS id, name, position, department, canSignIn and office ('' = none). No username, no e-mail. */
function ogt_person_shape(string $hid, string $name, string $position, string $department, string $office = ''): array {
    return ['id'=>$hid, 'name'=>$name, 'position'=>$position, 'department'=>$department, 'canSignIn'=>true, 'office'=>$office];
}
/**
 * Someone who may be given tasks (v4.5.0): a person of the directory (app/people_dir.php) with an active PGR-WORKSPACE account, or who never signed in and could at once — her account is made here (dir_ensure_account),
 * as her first sign-in would make it, so every screen that keys people by HRMIS id needs no change. null for a blocked account (archived, or not allowed to sign in), an id nobody holds, and a person who could never
 * sign in (her username is held by another account, or two HRMIS profiles share it). When the directory returns nobody for the id — HRMIS cannot be read, or lists no (single) active employee with it, as for someone
 * who has left — an active account is still someone, as before the directory (office ''): the people already on a task, project or division stay saveable; nobody is made an account then. The picker (ogt_people)
 * offers HRMIS people only. An account is made in a transaction of its own: never call this inside an og_tx. Its audit row (account_created) names the signed-in person, whom ogt_me keeps for the request.
 */
function ogt_person(string $hid): ?array {
    $hid = trim($hid); if ($hid === '') return null;
    $p = dir_person($hid);
    if ($p === null) {
        $r = og_one("SELECT TOP (1) CAST(hrmis_id AS nvarchar(128)) AS hid, full_name, position, department FROM dbo.og_users WHERE status=N'active' AND login_allowed=1 AND CAST(hrmis_id AS nvarchar(128))=?", [$hid]);
        return $r ? ogt_person_shape((string)$r['hid'], (string)$r['full_name'], (string)($r['position'] ?? ''), (string)($r['department'] ?? '')) : null;
    }
    if ($p['account'] === 'blocked' || ($p['account'] === 'none' && !$p['create_ok'])) return null;
    if ($p['account'] === 'none') dir_ensure_account($p['hrmis_id'], ((int)($GLOBALS['ogt_actor_id'] ?? 0)) ?: null);   // the audit row names the person who chose her (ogt_me), none when the call did not go through it
    return ogt_person_shape($p['hrmis_id'], $p['full_name'], $p['position'], $p['department'], $p['office_ab']);
}
function ogt_person_row(array $r): array {
    $name = trim((string)($r['FullName'] ?? '')) ?: trim(trim(($r['FirstName'] ?? '').' '.($r['MiddleName'] ?? '')).' '.($r['Surname'] ?? ''));
    return ['id'=>(string)$r['id'], 'name'=>$name, 'position'=>(string)($r['Position'] ?? ''), 'department'=>(string)($r['Department'] ?? '')];
}
/** People search for Tasks: the directory's picker (dir_picker), by HRMIS id — people who have signed in and people who never have but could (ogt_person makes their account when they are chosen); the signed-in accounts linked to HRMIS when HRMIS cannot be read. */
function ogt_people(string $q, int $limit = 20): array {
    return array_map(fn($p) => ogt_person_shape($p['hrmis_id'], $p['full_name'], $p['position'], $p['department'], $p['office_ab']), dir_picker(['q'=>$q, 'limit'=>$limit])['people']);
}
/** OG user ids of HRMIS ids (to notify them). */
function ogt_user_ids(array $hids): array {
    $hids = array_values(array_unique(array_filter(array_map('strval', $hids)))); if (!$hids) return [];
    $out = [];
    foreach (array_chunk($hids, 500) as $chunk)
        $out = array_merge($out, array_map('intval', array_column(og_all('SELECT id FROM dbo.og_users WHERE status=N\'active\' AND login_allowed=1 AND CAST(hrmis_id AS nvarchar(128)) IN ('.implode(',', array_fill(0, count($chunk), '?')).')', $chunk), 'id')));
    return array_values(array_unique($out));
}
/** HRMIS ids of the heads of every ACTIVE division the person belongs to. */
function ogt_heads_of(string $hid): array {
    static $cache = [];
    return $cache[$hid] ??= array_column(og_all('SELECT DISTINCT h.HrmisId FROM dbo.PRJ_DivisionMembers m JOIN dbo.PRJ_Divisions d ON d.Id=m.DivisionId AND d.IsActive=1
        JOIN dbo.PRJ_DivisionMembers h ON h.DivisionId=m.DivisionId AND h.IsHead=1 WHERE m.HrmisId=?', [$hid]), 'HrmisId');
}
function ogt_notify(string $type, array $hids, ?int $taskId, string $route, ?int $actorUserId = null, ?string $dedupe = null, int $count = 1): void {
    if (!function_exists('notify_event')) return;
    $ids = ogt_user_ids($hids);
    if ($ids) notify_event($type, [['users', $ids]], $taskId, $route, $actorUserId, $dedupe, $count);
}
/** "prj/15#c-88" (notify_route() of app/notify.php when it is there). */
function ogt_route(int $taskId, string $anchor = ''): string {
    return function_exists('notify_route') ? notify_route('prj/'.$taskId, $anchor) : 'prj/'.$taskId.($anchor !== '' ? '#'.$anchor : '');
}

/* ======================================================================= divisions (Super Admin) */

function ogt_divisions(): array {
    $divs = og_all('SELECT Id, Name, IsActive FROM dbo.PRJ_Divisions ORDER BY Name');
    $mem = []; foreach (og_all('SELECT DivisionId, HrmisId, FullName, IsHead FROM dbo.PRJ_DivisionMembers ORDER BY IsHead DESC, FullName') as $m)
        $mem[(int)$m['DivisionId']][] = ['id'=>(string)$m['HrmisId'], 'name'=>(string)$m['FullName'], 'head'=>(int)$m['IsHead'] === 1];
    return array_map(fn($d) => ['id'=>(int)$d['Id'], 'name'=>(string)$d['Name'], 'active'=>(int)$d['IsActive'] === 1, 'members'=>$mem[(int)$d['Id']] ?? []], $divs);
}
function ogt_division_save(array $me, array $d): array {
    if (!$me['super']) og_fail('Only a Super Admin manages divisions.', 403);
    $id = (int)($d['id'] ?? 0); $name = mb_substr(trim((string)($d['name'] ?? '')), 0, 160);
    if ($name === '') og_fail('Enter the division name.', 422);
    if (og_one('SELECT Id FROM dbo.PRJ_Divisions WHERE Name=? AND Id<>?', [$name, $id])) og_fail('A division with that name already exists.', 409);
    // the members are resolved first: ogt_person makes the account of a person who never signed in, in a transaction of its own (og_tx is not nested)
    $rows = []; $seen = [];
    foreach (array_slice(is_array($d['members'] ?? null) ? $d['members'] : [], 0, 300) as $m) {
        $hid = trim((string)($m['id'] ?? '')); if ($hid === '' || isset($seen[$hid])) continue; $seen[$hid] = true;
        $p = ogt_person($hid); if (!$p || isset($rows[$p['id']])) continue;
        $rows[$p['id']] = ['id'=>$p['id'], 'name'=>$p['name'], 'head'=>!empty($m['head']) ? 1 : 0];
    }
    return og_tx(function () use ($me, $id, $name, $d, $rows) {
        if ($id) og_exec('UPDATE dbo.PRJ_Divisions SET Name=?, IsActive=? WHERE Id=?', [$name, !empty($d['active']) ? 1 : 0, $id]);
        else $id = (int)og_one('INSERT dbo.PRJ_Divisions(Name) OUTPUT INSERTED.Id AS id VALUES(?)', [$name])['id'];
        og_exec('DELETE FROM dbo.PRJ_DivisionMembers WHERE DivisionId=?', [$id]);
        foreach ($rows as $r) og_exec('INSERT dbo.PRJ_DivisionMembers(DivisionId,HrmisId,FullName,IsHead) VALUES(?,?,?,?)', [$id, $r['id'], mb_substr($r['name'], 0, 200), $r['head']]);
        ogt_activity(null, null, $me['name'], 'division_saved', "Division “{$name}” saved (".count($rows).' people)');
        return ogt_divisions();
    });
}
function ogt_division_delete(array $me, int $id): array {
    if (!$me['super']) og_fail('Only a Super Admin manages divisions.', 403);
    og_tx(function () use ($me, $id) { og_exec('DELETE dbo.PRJ_DivisionMembers WHERE DivisionId=?', [$id]); og_exec('DELETE dbo.PRJ_Divisions WHERE Id=?', [$id]); ogt_activity(null, null, $me['name'], 'division_deleted', "Division #$id removed"); });
    return ogt_divisions();
}

/* ======================================================================= recurrence */

/** Does a recurrence fall on this date (YYYY-MM-DD)? */
function ogt_rule_hits(array $r, DateTimeImmutable $d): bool {
    $dow = (int)$d->format('N');           // 1 = Monday … 7 = Sunday
    switch ((string)$r['RuleKind']) {
        case 'daily': return true;
        case 'weekdays': return $dow <= 5;
        case 'weekly': return in_array((string)$dow, explode(',', (string)$r['Weekdays']), true);
        case 'monthly': { $dom = (int)$r['DayOfMonth']; $last = (int)$d->format('t'); return (int)$d->format('j') === min($dom, $last); }   // day 31 → last day of short months
        case 'monthly_last': return (int)$d->format('j') === (int)$d->format('t');
        case 'yearly': return (int)$d->format('n') === (int)$r['MonthOfYear'] && (int)$d->format('j') === min((int)$r['DayOfMonth'], (int)$d->format('t'));
    }
    return false;
}
/** One occurrence of a recurrence: the task, its people (Responsible / Monitors) and its sub-task checklist. Returns the task id or 0 if it is already there. */
function ogt_generate_one(array $r, string $day, array $people, array $subs): int {
    // INSERT … SELECT … WHERE NOT EXISTS: an occurrence that is already there gives an empty result, not an error
    $ins = og_one("INSERT dbo.PRJ_Tasks(Title,Notes,LinkUrl,AssigneeHrmisId,AssigneeName,AssignerHrmisId,AssignerName,AssignerUserId,Priority,DueDate,DueTime,RecurrenceId,ProjectId,SectionId)
        OUTPUT INSERTED.Id AS id SELECT ?,?,?,?,?,?,?,?,?,?,?,?,?,? WHERE NOT EXISTS (SELECT 1 FROM dbo.PRJ_Tasks WITH (UPDLOCK, HOLDLOCK) WHERE RecurrenceId=? AND DueDate=?)",
        [$r['Title'], $r['Notes'], $r['LinkUrl'], $r['AssigneeHrmisId'], $r['AssigneeName'], $r['AssignerHrmisId'], $r['AssignerName'], $r['AssignerUserId'], (int)$r['Priority'], $day, $r['DueTime'], (int)$r['Id'], $r['ProjectId'] ?? null, $r['SectionId'] ?? null, (int)$r['Id'], $day]);
    if (!$ins) return 0;
    $tid = (int)$ins['id'];
    $done = [];
    foreach ($people as $p) { $h = (string)$p['HrmisId']; if ($h === '' || isset($done[$h])) continue; $done[$h] = true;
        og_exec('INSERT dbo.PRJ_TaskPeople(TaskId,HrmisId,FullName,RoleName) VALUES(?,?,?,?)', [$tid, $h, mb_substr((string)$p['FullName'], 0, 200), ($p['RoleName'] ?? '') === 'responsible' || $h === (string)$r['AssigneeHrmisId'] ? 'responsible' : 'monitor']); }
    if (!isset($done[(string)$r['AssigneeHrmisId']]))
        og_exec("INSERT dbo.PRJ_TaskPeople(TaskId,HrmisId,FullName,RoleName) VALUES(?,?,?,N'responsible')", [$tid, $r['AssigneeHrmisId'], mb_substr((string)$r['AssigneeName'], 0, 200)]);
    foreach ($subs as $x) og_exec('INSERT dbo.PRJ_Subtasks(TaskId,Title,AssigneeHrmisId,AssigneeName,SortOrder) VALUES(?,?,?,?,?)', [$tid, $x['Title'], $x['AssigneeHrmisId'], $x['AssigneeName'], (int)$x['SortOrder']]);
    return $tid;
}
/**
 * Creates the occurrences of active recurrences up to today + OGT_AHEAD_DAYS, each with its people in charge and its
 * sub-task checklist. Each occurrence is its own transaction and one repeating task's problem never stops the others.
 * $inTx: called inside the caller's transaction (creating a recurring task) — no own transaction, errors go up.
 */
function ogt_generate(?int $onlyId = null, bool $inTx = false): int {
    $today = new DateTimeImmutable(ogt_today(), ogt_tz()); $horizon = $today->modify('+'.OGT_AHEAD_DAYS.' days');
    $made = 0;
    foreach (og_all('SELECT * FROM dbo.PRJ_Recurrences WHERE IsActive=1'.($onlyId ? ' AND Id=?' : ''), $onlyId ? [$onlyId] : []) as $r) {
        try {
            $start = new DateTimeImmutable(substr((string)$r['StartDate'], 0, 10), ogt_tz());
            $from = $r['GeneratedThrough'] ? (new DateTimeImmutable(substr((string)$r['GeneratedThrough'], 0, 10), ogt_tz()))->modify('+1 day') : $start;
            if ($from < $start) $from = $start;
            $end = $r['EndDate'] ? new DateTimeImmutable(substr((string)$r['EndDate'], 0, 10), ogt_tz()) : null;
            $to = $end && $end < $horizon ? $end : $horizon;
            $people = og_all('SELECT HrmisId, FullName, RoleName FROM dbo.PRJ_RecurrencePeople WHERE RecurrenceId=?', [(int)$r['Id']]);
            $subs = og_all('SELECT Title, AssigneeHrmisId, AssigneeName, SortOrder FROM dbo.PRJ_RecurrenceSubtasks WHERE RecurrenceId=? ORDER BY SortOrder, Id', [(int)$r['Id']]);
            for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
                if (!ogt_rule_hits($r, $d)) continue;
                $day = $d->format('Y-m-d');
                if ($inTx) { if (ogt_generate_one($r, $day, $people, $subs)) $made++; }
                else og_tx(function () use ($r, $day, $people, $subs, &$made) { if (ogt_generate_one($r, $day, $people, $subs)) $made++; });
            }
            if ($to >= $from) og_exec('UPDATE dbo.PRJ_Recurrences SET GeneratedThrough=? WHERE Id=? AND (GeneratedThrough IS NULL OR GeneratedThrough<?)', [$to->format('Y-m-d'), (int)$r['Id'], $to->format('Y-m-d')]);
        } catch (Throwable $e) { if ($inTx) throw $e; error_log('OG tasks generate #'.$r['Id'].': '.$e->getMessage()); }
    }
    return $made;
}
/**
 * Runs at most every 5 minutes (any Tasks request and the regular OG check): creates upcoming recurring tasks, marks
 * yesterday's (and older) unfinished tasks MISSED and alerts the people in charge, the assigner, the monitors and the
 * division head(s) of every person in charge. The daily reminders are in ogt_tick().
 */
function ogt_sweep(bool $force = false): array {
    ogt_install();      // the sweep can run from notify_tick before anyone opened Tasks after an update
    $now = time();
    if (!ogt_claim('last_sweep', (string)$now, $force ? '1=1' : "Value=N'' OR LEN(Value)<>10 OR Value<=?", $force ? [] : [(string)($now - 300)])) return ['ran'=>false];
    $made = 0; $missed = 0;
    try { $made = ogt_generate(); } catch (Throwable $e) { error_log('OG tasks generate: '.$e->getMessage()); }
    $today = ogt_today();
    try {
        // one statement marks them and returns exactly the rows it changed: two sweeps that meet never alert twice
        $late = og_all("UPDATE dbo.PRJ_Tasks SET Status=N'missed', MissedAt=SYSUTCDATETIME(), UpdatedAt=SYSUTCDATETIME(), Version=Version+1
            OUTPUT INSERTED.Id, INSERTED.AssignerHrmisId, INSERTED.DueDate WHERE Status=N'open' AND DueDate<?", [$today]);
        if ($late) {
            $people = ogt_people_of(array_column($late, 'Id'));
            $alert = [];   // recipient → [count, one task id, the activity id, route when several]
            foreach ($late as $t) {
                $tid = (int)$t['Id'];
                $aid = ogt_activity($tid, null, 'PGR-WORKSPACE', 'missed', 'Missed — not done by the end of '.substr((string)$t['DueDate'], 0, 10));
                $inCharge = array_column(ogt_collab($people[$tid] ?? []), 'id');
                $heads = []; foreach ($inCharge as $h) $heads = array_merge($heads, ogt_heads_of($h));
                $monitors = ogt_monitors_of($tid);
                $add = function (string $h, string $route) use (&$alert, $tid, $aid) {
                    if ($h === '') return;
                    $alert[$h][0] = ($alert[$h][0] ?? 0) + 1; $alert[$h][1] = $tid; $alert[$h][2] = $aid;
                    $rank = ['prj-team'=>3, 'prj-assigned'=>2, 'prj-monitoring'=>1, 'prj-mine'=>0];      // a head opens the division's list, an assigner the tasks they assigned
                    if (!isset($alert[$h][3]) || $rank[$route] > $rank[$alert[$h][3]]) $alert[$h][3] = $route;
                };
                foreach ($inCharge as $h) $add((string)$h, 'prj-mine');
                foreach ($monitors as $h) if (!in_array($h, $inCharge, true)) $add((string)$h, 'prj-monitoring');
                if (!in_array((string)$t['AssignerHrmisId'], $inCharge, true)) $add((string)$t['AssignerHrmisId'], 'prj-assigned');
                foreach (array_unique($heads) as $h) if (!in_array($h, $inCharge, true)) $add((string)$h, 'prj-team');
            }
            foreach ($alert as $h => [$n, $one, $aid, $route])
                ogt_notify('project_missed', [(string)$h], $n === 1 ? $one : null, $n === 1 ? ogt_route($one, 'a-'.$aid) : $route, null, 'project_missed:'.$today.':'.$h, $n);
            $missed = count($late);
        }
    } catch (Throwable $e) { error_log('OG tasks missed: '.$e->getMessage()); }
    return ['ran'=>true, 'created'=>$made, 'missed'=>$missed];
}
/**
 * Called by notify_tick() (app/notify.php) on ordinary requests. Each part limits itself to once a day; never throws.
 *   after 7:00 Manila — "due today" to the Responsible people (not monitors)
 *   after 8:00 Manila — "due tomorrow" to the Responsible people (not monitors)
 *   unfinished uploads older than a day are removed
 */
function ogt_tick(): void {
    // only where Tasks is already in use (its tables exist); a server that never opened Tasks is not touched here
    try { if (!(og_one("SELECT OBJECT_ID(N'dbo.PRJ_Settings', N'U') AS t")['t'] ?? null)) return; } catch (Throwable $e) { return; }
    try { ogt_install(); } catch (Throwable $e) { error_log('OG tasks tick: '.$e->getMessage()); return; }
    $now = new DateTimeImmutable('now', ogt_tz()); $today = $now->format('Y-m-d'); $hour = (int)$now->format('G');
    $remind = function (string $type, string $day, string $dedupe): void {
        foreach (og_all("SELECT p.HrmisId, COUNT(DISTINCT t.Id) AS n, MIN(t.Id) AS one FROM dbo.PRJ_Tasks t JOIN dbo.PRJ_TaskPeople p ON p.TaskId=t.Id AND p.RoleName=N'responsible'
                WHERE t.Status=N'open' AND t.DueDate=? GROUP BY p.HrmisId", [$day]) as $r)
            ogt_notify($type, [(string)$r['HrmisId']], (int)$r['n'] === 1 ? (int)$r['one'] : null, (int)$r['n'] === 1 ? ogt_route((int)$r['one']) : 'prj-mine', null, $dedupe.':'.$r['HrmisId'], (int)$r['n']);
    };
    if ($hour >= 7) try { if (ogt_claim('due_reminder', $today, 'Value<>?', [$today])) $remind('project_due', $today, 'project_due:'.$today); }
        catch (Throwable $e) { error_log('OG tasks due: '.$e->getMessage()); }
    if ($hour >= 8) try { if (ogt_claim('due_soon_reminder', $today, 'Value<>?', [$today])) $remind('project_due_soon', $now->modify('+1 day')->format('Y-m-d'), 'project_due_soon:'.$today); }
        catch (Throwable $e) { error_log('OG tasks due soon: '.$e->getMessage()); }
    try { if (ogt_claim('files_cleanup', $today, 'Value<>?', [$today])) og_exec('DELETE dbo.PRJ_Files WHERE CommentId IS NULL AND CreatedAt<DATEADD(day,-1,SYSUTCDATETIME())'); }
    catch (Throwable $e) { error_log('OG tasks files cleanup: '.$e->getMessage()); }
}

/* ======================================================================= tasks */

function ogt_text(array $d, string $k, int $max): string { $v = $d[$k] ?? ''; return is_scalar($v) ? mb_substr(trim((string)$v), 0, $max) : ''; }
function ogt_link(string $url): string {
    $url = trim($url); if ($url === '') return '';
    if (!preg_match('~^https?://[^\s<>"]+$~i', $url) || mb_strlen($url) > 500) og_fail('The link must start with http:// or https://.', 422);
    return $url;
}
function ogt_date(string $v, string $label): string {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) og_fail("Choose the $label.", 422);
    return $v;
}
const OGT_COLS = 't.*, (SELECT COUNT(*) FROM dbo.PRJ_Comments c WHERE c.TaskId=t.Id) AS Comments,
    (SELECT COUNT(*) FROM dbo.PRJ_Subtasks s WHERE s.TaskId=t.Id) AS SubTotal, (SELECT COUNT(*) FROM dbo.PRJ_Subtasks s WHERE s.TaskId=t.Id AND s.IsDone=1) AS SubDone';
/** "Is this person in charge of task t (or of one of its sub-tasks)?" as SQL. */
function ogt_involves_sql(string $alias = 't'): string {
    return "(EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople ip WHERE ip.TaskId=$alias.Id AND ip.RoleName=N'responsible' AND ip.HrmisId=?) OR EXISTS (SELECT 1 FROM dbo.PRJ_Subtasks isub WHERE isub.TaskId=$alias.Id AND isub.AssigneeHrmisId=?))";
}
function ogt_waiting_row(array $r): ?array {
    return !empty($r['WaitingNote']) ? ['note'=>(string)$r['WaitingNote'], 'by'=>(string)($r['WaitingByName'] ?? ''), 'since'=>$r['WaitingSince'] ? substr((string)$r['WaitingSince'], 0, 19) : null] : null;
}
function ogt_row(array $r, array $people = []): array {
    return ['id'=>(int)$r['Id'], 'title'=>(string)$r['Title'], 'notes'=>(string)$r['Notes'], 'link'=>(string)$r['LinkUrl'],
        'people'=>$people ?: [['id'=>(string)$r['AssigneeHrmisId'], 'name'=>(string)$r['AssigneeName'], 'role'=>'responsible']],
        'assignee'=>(string)$r['AssigneeName'], 'assigneeId'=>(string)$r['AssigneeHrmisId'], 'assigner'=>(string)$r['AssignerName'], 'assignerId'=>(string)$r['AssignerHrmisId'],
        'priority'=>(int)$r['Priority'], 'due'=>substr((string)$r['DueDate'], 0, 10), 'start'=>array_key_exists('StartDate', $r) ? (!empty($r['StartDate']) ? substr((string)$r['StartDate'], 0, 10) : null) : false, 'health'=>array_key_exists('Health', $r) ? (in_array((string)$r['Health'], OGT_HEALTH_KEYS, true) ? (string)$r['Health'] : null) : false, 'dueTime'=>(string)($r['DueTime'] ?? ''), 'status'=>(string)$r['Status'], 'late'=>(int)$r['IsLate'] === 1,
        'waiting'=>ogt_waiting_row($r),
        'completedAt'=>$r['CompletedAt'] ? substr((string)$r['CompletedAt'], 0, 19) : null, 'completedBy'=>(string)($r['CompletedByName'] ?? ''),
        'recurring'=>$r['RecurrenceId'] !== null, 'recurrenceId'=>$r['RecurrenceId'] !== null ? (int)$r['RecurrenceId'] : null,
        'comments'=>(int)($r['Comments'] ?? 0), 'subTotal'=>(int)($r['SubTotal'] ?? 0), 'subDone'=>(int)($r['SubDone'] ?? 0), 'version'=>(int)$r['Version'],
        'createdAt'=>substr((string)($r['CreatedAt'] ?? ''), 0, 19), 'updatedAt'=>substr((string)($r['UpdatedAt'] ?? ''), 0, 19),
        'projectId'=>isset($r['ProjectId']) && $r['ProjectId'] !== null ? (int)$r['ProjectId'] : null, 'sectionId'=>isset($r['SectionId']) && $r['SectionId'] !== null ? (int)$r['SectionId'] : null, 'sort'=>(int)($r['SortOrder'] ?? 0)];
}
/** The collaborators (people in charge) of a task, from its people list. */
function ogt_collab(array $people): array { return array_values(array_filter($people, fn($p) => ($p['role'] ?? 'responsible') === 'responsible')); }
/** People of several tasks at once: [taskId => [[id, name, role], …]] (Responsible first). */
function ogt_people_of(array $taskIds): array {
    $out = []; $taskIds = array_values(array_unique(array_map('intval', $taskIds)));
    foreach (array_chunk($taskIds, 500) as $chunk)
        foreach (og_all("SELECT TaskId, HrmisId, FullName, RoleName FROM dbo.PRJ_TaskPeople WHERE TaskId IN (".implode(',', array_fill(0, count($chunk), '?')).") ORDER BY CASE WHEN RoleName=N'responsible' THEN 0 ELSE 1 END, FullName", $chunk) as $p)
            $out[(int)$p['TaskId']][] = ['id'=>(string)$p['HrmisId'], 'name'=>(string)$p['FullName'], 'role'=>(string)($p['RoleName'] ?? '')];
    return $out;
}
/** Everyone on the task's people list (Responsible and Monitors). */
function ogt_in_charge(int $taskId): array { return array_column(og_all('SELECT HrmisId FROM dbo.PRJ_TaskPeople WHERE TaskId=?', [$taskId]), 'HrmisId'); }
/** The Responsible people (collaborators) of a task. */
function ogt_responsible_of(int $taskId): array { return array_column(og_all("SELECT HrmisId FROM dbo.PRJ_TaskPeople WHERE TaskId=? AND RoleName=N'responsible'", [$taskId]), 'HrmisId'); }
/** Monitors of a task: its own monitors, plus the Responsible person and Monitors of its project. */
function ogt_monitors_of(int $taskId): array {
    return array_values(array_unique(array_merge(
        array_column(og_all("SELECT HrmisId FROM dbo.PRJ_TaskPeople WHERE TaskId=? AND RoleName=N'monitor'", [$taskId]), 'HrmisId'),
        array_column(og_all("SELECT m.HrmisId FROM dbo.PRJ_ProjectMembers m JOIN dbo.PRJ_Tasks t ON t.ProjectId=m.ProjectId WHERE t.Id=? AND m.RoleName IN (N'responsible', N'monitor')", [$taskId]), 'HrmisId'))));
}
/** Supervisors of a task (for "Waiting for" alerts): the assigner, the monitors, the heads of the people in charge. */
function ogt_supervisors_of(array $t): array {
    $heads = []; foreach (ogt_responsible_of((int)$t['Id']) as $h) $heads = array_merge($heads, ogt_heads_of((string)$h));
    return array_values(array_unique(array_filter(array_merge([(string)$t['AssignerHrmisId']], ogt_monitors_of((int)$t['Id']), $heads))));
}
/** May this person see the task? In charge, a sub-task's person, the assigner, a monitor, a project member, a head of an in-charge person's (active) division, or a Super Admin. */
function ogt_may_see(array $me, array $t): bool {
    if ($me['super'] || $t['AssignerHrmisId'] === $me['hid']) return true;
    if ($me['hid'] === '') return false;
    if (og_one('SELECT TOP 1 1 AS ok FROM dbo.PRJ_Tasks t WHERE t.Id=? AND '.ogt_involves_sql(), [(int)$t['Id'], $me['hid'], $me['hid']])) return true;
    if (og_one('SELECT TOP 1 1 AS ok FROM dbo.PRJ_TaskPeople WHERE TaskId=? AND HrmisId=?', [(int)$t['Id'], $me['hid']])) return true;
    if (!empty($t['ProjectId']) && og_one('SELECT TOP 1 1 AS ok FROM dbo.PRJ_ProjectMembers WHERE ProjectId=? AND HrmisId=?', [(int)$t['ProjectId'], $me['hid']])) return true;
    return $me['headOf'] && (bool)og_one('SELECT TOP 1 1 AS ok FROM dbo.PRJ_TaskPeople p JOIN dbo.PRJ_DivisionMembers m ON m.HrmisId=p.HrmisId WHERE p.TaskId=? AND m.DivisionId IN ('.implode(',', array_fill(0, count($me['headOf']), '?')).')', array_merge([(int)$t['Id']], $me['headOf']));
}
function ogt_task(array $me, int $id): array {
    $t = og_one('SELECT '.OGT_COLS.' FROM dbo.PRJ_Tasks t WHERE t.Id=?', [$id]);
    if (!$t || !ogt_may_see($me, $t)) og_fail('Task not found.', 404);
    return $t;
}
/** What the signed-in person is to this task. */
function ogt_roles(array $me, array $t, array $people): array {
    $collab = $me['hid'] !== '' && in_array($me['hid'], array_column(ogt_collab($people), 'id'), true);
    $projRole = !empty($t['ProjectId']) && $me['hid'] !== '' ? (string)(og_one('SELECT RoleName FROM dbo.PRJ_ProjectMembers WHERE ProjectId=? AND HrmisId=?', [(int)$t['ProjectId'], $me['hid']])['RoleName'] ?? '') : '';
    $assigner = $me['hid'] !== '' && $t['AssignerHrmisId'] === $me['hid'];
    return ['collab'=>$collab, 'assigner'=>$assigner, 'projLead'=>$projRole === 'responsible', 'projRole'=>$projRole,
        'boss'=>$assigner || $me['super'] || $projRole === 'responsible', 'open'=>in_array($t['Status'], ['open', 'missed'], true)];
}
/** People who may be @mentioned on a task (all of them can already see it): its people, sub-task people, the assigner, project members, division heads of the people in charge. */
function ogt_mentionable(array $t, array $people): array {
    $out = [];
    $put = function (string $id, string $name, string $role) use (&$out) { if ($id === '' || $name === '' || isset($out[$id])) return; $out[$id] = ['id'=>$id, 'name'=>$name, 'role'=>$role]; };
    foreach ($people as $p) $put($p['id'], $p['name'], $p['role'] === 'monitor' ? 'monitor' : 'responsible');
    $put((string)$t['AssignerHrmisId'], (string)$t['AssignerName'], 'assigner');
    foreach (og_all('SELECT DISTINCT AssigneeHrmisId, AssigneeName FROM dbo.PRJ_Subtasks WHERE TaskId=? AND AssigneeHrmisId IS NOT NULL', [(int)$t['Id']]) as $s) $put((string)$s['AssigneeHrmisId'], (string)$s['AssigneeName'], 'subtask');
    if (!empty($t['ProjectId'])) foreach (og_all('SELECT HrmisId, FullName, RoleName FROM dbo.PRJ_ProjectMembers WHERE ProjectId=?', [(int)$t['ProjectId']]) as $m) $put((string)$m['HrmisId'], (string)$m['FullName'], 'project '.$m['RoleName']);
    $resp = array_column(ogt_collab($people), 'id');
    if ($resp) foreach (og_all('SELECT DISTINCT h.HrmisId, h.FullName FROM dbo.PRJ_DivisionMembers m JOIN dbo.PRJ_Divisions d ON d.Id=m.DivisionId AND d.IsActive=1
            JOIN dbo.PRJ_DivisionMembers h ON h.DivisionId=m.DivisionId AND h.IsHead=1 WHERE m.HrmisId IN ('.implode(',', array_fill(0, count($resp), '?')).')', $resp) as $h) $put((string)$h['HrmisId'], (string)$h['FullName'], 'division head');
    return array_values($out);
}
function ogt_file_row(array $f): array {
    $mime = (string)$f['Mime'];
    return ['id'=>(int)$f['Id'], 'name'=>(string)$f['FileName'], 'mime'=>$mime, 'size'=>(int)$f['SizeBytes'], 'image'=>str_starts_with($mime, 'image/'),
        'url'=>'projects/file.php?id='.(int)$f['Id'], 'by'=>(string)($f['UploadedByName'] ?? ''), 'at'=>substr((string)($f['CreatedAt'] ?? ''), 0, 19), 'commentId'=>$f['CommentId'] !== null ? (int)$f['CommentId'] : null];
}
/** Marks everything on the task as seen by me (opening a task). */
function ogt_seen(array $me, int $taskId): int {
    if ($me['hid'] === '') return 0;
    $max = (int)(og_one('SELECT ISNULL(MAX(Id),0) AS m FROM dbo.PRJ_Activity WHERE TaskId=?', [$taskId])['m'] ?? 0);
    og_exec('UPDATE dbo.PRJ_Seen SET LastActivityId=?, SeenAt=SYSUTCDATETIME() WHERE HrmisId=? AND TaskId=? AND LastActivityId<?', [$max, $me['hid'], $taskId, $max]);
    try { og_exec('INSERT dbo.PRJ_Seen(HrmisId,TaskId,LastActivityId) SELECT ?,?,? WHERE NOT EXISTS (SELECT 1 FROM dbo.PRJ_Seen WITH (UPDLOCK, HOLDLOCK) WHERE HrmisId=? AND TaskId=?)', [$me['hid'], $taskId, $max, $me['hid'], $taskId]); }
    catch (Throwable) { /* the same person opened it twice at the same moment */ }
    return $max;
}
function ogt_detail(array $me, int $id): array {
    $t = ogt_task($me, $id);
    $people = ogt_people_of([$id])[$id] ?? [];
    $x = ogt_row($t, $people);
    $collab = ogt_collab($people);
    $R = ogt_roles($me, $t, $people);
    $inCharge = $R['collab']; $boss = $R['boss']; $open = $R['open'];
    $proj = !empty($t['ProjectId']) ? og_one('SELECT p.Id, p.Name, p.Color FROM dbo.PRJ_Projects p WHERE p.Id=?', [(int)$t['ProjectId']]) : null;
    $isMonitor = in_array($me['hid'], ogt_monitors_of($id), true);
    $x['subtasks'] = array_map(fn($s) => ['id'=>(int)$s['Id'], 'anchor'=>'s-'.(int)$s['Id'], 'title'=>(string)$s['Title'], 'assigneeId'=>(string)($s['AssigneeHrmisId'] ?? ''), 'assignee'=>(string)($s['AssigneeName'] ?? ''),
        'due'=>$s['DueDate'] ? substr((string)$s['DueDate'], 0, 10) : null, 'done'=>(int)$s['IsDone'] === 1, 'doneBy'=>(string)($s['DoneByName'] ?? ''),
        'doneAt'=>$s['DoneAt'] ? substr((string)$s['DoneAt'], 0, 19) : null,
        // v3.29: only the people in charge, the sub-task's own person, the assigner and Super Admins tick it (not monitors)
        'canTick'=>$open && ($inCharge || $R['assigner'] || $me['super'] || ($me['hid'] !== '' && (string)$s['AssigneeHrmisId'] === $me['hid'])), 'canDelete'=>$open && ($boss || $inCharge)],
        og_all('SELECT * FROM dbo.PRJ_Subtasks WHERE TaskId=? ORDER BY SortOrder, Id', [$id]));
    $files = []; foreach (og_all('SELECT Id, CommentId, FileName, Mime, SizeBytes, UploadedByName, CreatedAt FROM dbo.PRJ_Files WHERE TaskId=? AND CommentId IS NOT NULL AND IsComplete=1 ORDER BY Id', [$id]) as $f) $files[(int)$f['CommentId']][] = ogt_file_row($f);
    $mentions = []; foreach (og_all('SELECT CommentId, HrmisId, FullName FROM dbo.PRJ_Mentions WHERE TaskId=?', [$id]) as $m) $mentions[(int)$m['CommentId']][] = ['id'=>(string)$m['HrmisId'], 'name'=>(string)$m['FullName']];
    $x['comments'] = array_map(fn($c) => ['id'=>(int)$c['Id'], 'anchor'=>'c-'.(int)$c['Id'], 'who'=>(string)$c['AuthorName'], 'whoId'=>(string)$c['AuthorHrmisId'], 'mine'=>(string)$c['AuthorHrmisId'] === $me['hid'],
        'text'=>(string)$c['Body'], 'at'=>substr((string)$c['CreatedAt'], 0, 19), 'files'=>$files[(int)$c['Id']] ?? [], 'mentions'=>$mentions[(int)$c['Id']] ?? []],
        og_all('SELECT Id, AuthorHrmisId, AuthorName, Body, CreatedAt FROM dbo.PRJ_Comments WHERE TaskId=? ORDER BY Id', [$id]));
    $x['activity'] = array_map(fn($a) => ['id'=>(int)$a['Id'], 'anchor'=>'a-'.(int)$a['Id'], 'kind'=>(string)$a['ActionName'], 'who'=>(string)$a['ActorName'], 'what'=>(string)$a['Summary'], 'at'=>substr((string)$a['CreatedAt'], 0, 19),
        'commentId'=>$a['CommentId'] !== null ? (int)$a['CommentId'] : null, 'subtaskId'=>$a['SubtaskId'] !== null ? (int)$a['SubtaskId'] : null],
        og_all('SELECT TOP (100) Id, ActorName, ActionName, Summary, CreatedAt, CommentId, SubtaskId FROM dbo.PRJ_Activity WHERE TaskId=? ORDER BY Id DESC', [$id]));
    if ($t['RecurrenceId'] !== null) { $r = og_one('SELECT * FROM dbo.PRJ_Recurrences WHERE Id=?', [(int)$t['RecurrenceId']]); if ($r) $x['recurrence'] = ogt_rec_row($r); }
    $x['inCharge'] = $inCharge; $x['monitoring'] = $isMonitor;
    $x['responsible'] = ['id'=>(string)$t['AssigneeHrmisId'], 'name'=>(string)$t['AssigneeName']];
    $x['collaborators'] = $collab;
    $x['monitors'] = array_values(array_filter($people, fn($p) => ($p['role'] ?? '') === 'monitor'));
    $x['project'] = $proj ? ['id'=>(int)$proj['Id'], 'name'=>(string)$proj['Name'], 'color'=>(string)$proj['Color']] : null;
    $x['sectionId'] = $t['SectionId'] !== null ? (int)$t['SectionId'] : null;
    if ($proj) $x['sections'] = array_map(fn($r) => ['id'=>(int)$r['Id'], 'name'=>(string)$r['Name']], og_all('SELECT Id, Name FROM dbo.PRJ_Sections WHERE ProjectId=? ORDER BY SortOrder, Id', [(int)$proj['Id']]));
    $x['mentionable'] = ogt_mentionable($t, $people);
    $x['fileLimits'] = ['maxBytes'=>OGT_FILE_MAX, 'perComment'=>OGT_FILES_PER_COMMENT, 'partBytes'=>256 * 1024, 'types'=>['image/jpeg', 'image/png', 'image/webp', 'application/pdf']];
    $waiting = $x['waiting'] !== null;
    // v4.16.0: project Members and Monitors may also add collaborators to the open tasks of their project (removing stays with the assigner, the Responsible person and Super Admins)
    $x['can'] = ['complete'=>$open && ($inCharge || $boss), 'reopen'=>$t['Status'] === 'done' && ($inCharge || $boss), 'comment'=>true, 'attach'=>true,
        'edit'=>$open && $boss, 'cancel'=>$open && $boss, 'addSubtask'=>$open && ($inCharge || $boss), 'people'=>$open && $boss,
        'collaborators'=>$open && ($boss || $inCharge || in_array($R['projRole'], ['member', 'monitor'], true)), 'removeCollaborators'=>$open && $boss, 'rename'=>$open && ($boss || $inCharge), 'project'=>$open && ($boss || $inCharge), 'purge'=>ogt_can_purge($me),
        'wait'=>$open && $inCharge && !$waiting, 'resume'=>$open && $waiting && ($inCharge || $boss),
        'stopRepeat'=>$t['RecurrenceId'] !== null && ($x['recurrence']['active'] ?? false) && $boss];
    if (!empty($GLOBALS['ogt_mark_seen'])) $x['seenThrough'] = ogt_seen($me, $id);
    if (function_exists('ogti_attach')) $x = ogti_attach($x);   // v3.70: follow-up items (links, automatic ticks)
    return $x;
}
function ogt_rec_row(array $r): array {
    $days = ['1'=>'Mon', '2'=>'Tue', '3'=>'Wed', '4'=>'Thu', '5'=>'Fri', '6'=>'Sat', '7'=>'Sun'];
    $label = match ((string)$r['RuleKind']) {
        'daily' => 'Every day', 'weekdays' => 'Every weekday',
        'weekly' => 'Every '.implode(', ', array_map(fn($d) => $days[$d] ?? $d, array_filter(explode(',', (string)$r['Weekdays'])))),
        'monthly' => 'Every month on day '.(int)$r['DayOfMonth'], 'monthly_last' => 'Every month on the last day',
        'yearly' => 'Every year on '.date('F', mktime(0, 0, 0, max(1, (int)$r['MonthOfYear']), 1)).' '.(int)$r['DayOfMonth'], default => '' };
    return ['id'=>(int)$r['Id'], 'label'=>$label, 'kind'=>(string)$r['RuleKind'], 'active'=>(int)$r['IsActive'] === 1, 'start'=>substr((string)$r['StartDate'], 0, 10), 'end'=>$r['EndDate'] ? substr((string)$r['EndDate'], 0, 10) : null];
}
/** Sub-tasks typed in a form: [{title, assignee?, due?}] → checked rows (people must be OG staff). */
function ogt_subtask_input(mixed $list, bool $withDates): array {
    $out = [];
    foreach (array_slice(is_array($list) ? $list : [], 0, 50) as $i => $s) {
        if (!is_array($s)) continue;
        $title = mb_substr(trim((string)($s['title'] ?? '')), 0, 300); if ($title === '') continue;
        $hid = trim((string)($s['assignee'] ?? '')); $name = null;
        if ($hid !== '') { $p = ogt_person($hid); if (!$p) og_fail('Sub-task “'.mb_substr($title, 0, 40).'”: only Office of the Governor employees can be assigned.', 422); $name = $p['name']; } else $hid = null;
        $due = $withDates ? trim((string)($s['due'] ?? '')) : ''; $due = $due !== '' ? ogt_date($due, 'sub-task date') : null;
        $out[] = ['title'=>$title, 'hid'=>$hid, 'name'=>$name, 'due'=>$due, 'sort'=>$i];
    }
    return $out;
}
function ogt_create(array $me, array $d): array {
    if (!$me['tagged'] && !$me['super']) og_fail('Only Office of the Governor employees assign tasks.', 403);
    if ($me['hid'] === '') og_fail('Your PGR-WORKSPACE account is not linked to HRMIS.', 409);
    $title = ogt_text($d, 'title', 300); if ($title === '') og_fail('Write what needs to be done.', 422);
    $notes = ogt_text($d, 'notes', 4000); $link = ogt_link(ogt_text($d, 'link', 500));
    $prio = max(1, min(3, (int)($d['priority'] ?? 2)));
    $time = ogt_text($d, 'dueTime', 5); if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) og_fail('The time is not valid.', 422);
    $ids = is_array($d['assignees'] ?? null) ? array_values(array_unique(array_map('strval', $d['assignees']))) : [];
    if (!$ids) og_fail('Choose who will do it.', 422);
    if (count($ids) > 50) og_fail('Up to 50 people at a time.', 422);
    $people = [];
    foreach ($ids as $hid) { $p = ogt_person($hid); if (!$p) og_fail('Only Office of the Governor employees can be assigned.', 422); $people[] = $p; }
    $monitors = [];
    $eachOwn = count($people) > 1 && ($d['mode'] ?? '') === 'each';      // v3.26: several people = one task they share (collaborators); "each" = one task per person
    foreach (array_values(array_unique(array_map('strval', is_array($d['monitors'] ?? null) ? $d['monitors'] : []))) as $mh) { if (in_array($mh, array_column($people, 'id'), true)) continue; $mp = ogt_person($mh); if (!$mp) og_fail('Monitors must be Office of the Governor employees.', 422); $monitors[] = $mp; }
    $projectId = (int)($d['projectId'] ?? 0) ?: null; $sectionId = (int)($d['sectionId'] ?? 0) ?: null;
    if ($projectId) { ogt_project_access($me, $projectId, 'add'); if ($sectionId && !og_one('SELECT 1 AS x FROM dbo.PRJ_Sections WHERE Id=? AND ProjectId=?', [$sectionId, $projectId])) $sectionId = null; } else $sectionId = null;
    $repeat = (string)($d['repeat'] ?? '');
    $subs = ogt_subtask_input($d['subtasks'] ?? [], $repeat === '');
    $today = ogt_today();
    $due = null; $rec = ['wd'=>'', 'dom'=>null, 'moy'=>null, 'start'=>$today, 'end'=>null];
    if ($repeat === '') {
        $due = ogt_date(ogt_text($d, 'due', 10), 'due date');
        if ($due < $today) og_fail('The due date has already passed.', 422);
    } else {
        if (!isset(OGT_RULES[$repeat])) og_fail('Choose how it repeats.', 422);
        $start = ogt_date(ogt_text($d, 'start', 10) ?: $today, 'start date'); if ($start < $today) $start = $today;
        $end = ogt_text($d, 'end', 10); $end = $end !== '' ? ogt_date($end, 'end date') : null;
        if ($end !== null && $end < $start) og_fail('The end date is before the start.', 422);
        $wd = $repeat === 'weekly' ? implode(',', array_values(array_unique(array_filter(array_map('intval', (array)($d['weekdays'] ?? [])), fn($x) => $x >= 1 && $x <= 7)))) : '';
        if ($repeat === 'weekly' && $wd === '') og_fail('Choose the days of the week.', 422);
        $rec = ['wd'=>$wd, 'dom'=>in_array($repeat, ['monthly', 'yearly'], true) ? max(1, min(31, (int)($d['dayOfMonth'] ?? 1))) : null,
            'moy'=>$repeat === 'yearly' ? max(1, min(12, (int)($d['month'] ?? 1))) : null, 'start'=>$start, 'end'=>$end];
    }
    $groups = $eachOwn ? array_map(fn($p) => [$p], $people) : [$people];
    $created = [];
    og_tx(function () use ($me, $groups, $title, $notes, $link, $prio, $time, $repeat, $due, $rec, $subs, $monitors, $projectId, $sectionId, &$created) {
        foreach ($groups as $group) {
            $lead = $group[0]; $names = implode(', ', array_column($group, 'name'));
            if ($repeat === '') {
                $sort = $projectId ? (int)(og_one('SELECT ISNULL(MAX(SortOrder),0)+10 AS n FROM dbo.PRJ_Tasks WHERE ProjectId=? AND ISNULL(SectionId,0)=?', [$projectId, $sectionId ?? 0])['n'] ?? 0) : 0;
                $id = (int)og_one('INSERT dbo.PRJ_Tasks(Title,Notes,LinkUrl,AssigneeHrmisId,AssigneeName,AssignerHrmisId,AssignerName,AssignerUserId,Priority,DueDate,DueTime,ProjectId,SectionId,SortOrder) OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    [$title, $notes, $link, $lead['id'], $lead['name'], $me['hid'], $me['name'], $me['userId'], $prio, $due, $time !== '' ? $time : null, $projectId, $sectionId, $sort])['id'];
                foreach ($group as $p) og_exec("INSERT dbo.PRJ_TaskPeople(TaskId,HrmisId,FullName,RoleName) VALUES(?,?,?,N'responsible')", [$id, $p['id'], mb_substr($p['name'], 0, 200)]);
                foreach ($monitors as $p) if (!in_array($p['id'], array_column($group, 'id'), true)) og_exec("INSERT dbo.PRJ_TaskPeople(TaskId,HrmisId,FullName,RoleName) VALUES(?,?,?,N'monitor')", [$id, $p['id'], mb_substr($p['name'], 0, 200)]);
                foreach ($subs as $x) og_exec('INSERT dbo.PRJ_Subtasks(TaskId,Title,AssigneeHrmisId,AssigneeName,DueDate,SortOrder) VALUES(?,?,?,?,?,?)', [$id, $x['title'], $x['hid'], $x['name'], $x['due'], $x['sort']]);
                ogt_activity($id, null, $me['name'], 'created', 'Assigned to '.$names.', due '.$due.($subs ? ' · '.count($subs).' sub-task'.(count($subs) === 1 ? '' : 's') : ''));
                $created[] = ['task'=>$id, 'hids'=>array_values(array_unique(array_merge(array_column($group, 'id'), array_column($monitors, 'id'), array_filter(array_column($subs, 'hid')))))];
            } else {
                $rid = (int)og_one('INSERT dbo.PRJ_Recurrences(Title,Notes,LinkUrl,AssigneeHrmisId,AssigneeName,AssignerHrmisId,AssignerName,AssignerUserId,Priority,RuleKind,Weekdays,DayOfMonth,MonthOfYear,DueTime,StartDate,EndDate,ProjectId,SectionId)
                    OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    [$title, $notes, $link, $lead['id'], $lead['name'], $me['hid'], $me['name'], $me['userId'], $prio, $repeat, $rec['wd'], $rec['dom'], $rec['moy'], $time !== '' ? $time : null, $rec['start'], $rec['end'], $projectId, $sectionId])['id'];
                foreach ($group as $p) og_exec("INSERT dbo.PRJ_RecurrencePeople(RecurrenceId,HrmisId,FullName,RoleName) VALUES(?,?,?,N'responsible')", [$rid, $p['id'], mb_substr($p['name'], 0, 200)]);
                foreach ($monitors as $p) if (!in_array($p['id'], array_column($group, 'id'), true)) og_exec("INSERT dbo.PRJ_RecurrencePeople(RecurrenceId,HrmisId,FullName,RoleName) VALUES(?,?,?,N'monitor')", [$rid, $p['id'], mb_substr($p['name'], 0, 200)]);
                foreach ($subs as $x) og_exec('INSERT dbo.PRJ_RecurrenceSubtasks(RecurrenceId,Title,AssigneeHrmisId,AssigneeName,SortOrder) VALUES(?,?,?,?,?)', [$rid, $x['title'], $x['hid'], $x['name'], $x['sort']]);
                ogt_activity(null, $rid, $me['name'], 'recurring_created', 'Recurring task for '.$names);
                ogt_generate($rid, true);
                $first = og_one('SELECT TOP 1 Id FROM dbo.PRJ_Tasks WHERE RecurrenceId=? ORDER BY DueDate', [$rid]);
                $created[] = ['recurrence'=>$rid, 'task'=>$first ? (int)$first['Id'] : null, 'hids'=>array_values(array_unique(array_merge(array_column($group, 'id'), array_column($monitors, 'id'), array_filter(array_column($subs, 'hid')))))];
            }
        }
    });
    foreach ($created as $c) ogt_notify('project_assigned', array_values(array_diff($c['hids'], [$me['hid']])), $c['task'] ?? null, !empty($c['task']) ? ogt_route((int)$c['task']) : 'prj-mine', $me['userId']);
    return ['created'=>count($created), 'shared'=>!$eachOwn && count($people) > 1, 'id'=>$created[0]['task'] ?? null];
}
function ogt_update(array $me, array $d): array {
    $id = (int)($d['id'] ?? 0); $t = ogt_task($me, $id);
    $R = ogt_roles($me, $t, ogt_people_of([$id])[$id] ?? []);
    if (!$R['open'] || !$R['boss']) og_fail($R['open'] ? 'Only the person who assigned it can change it.' : 'This task is '.($t['Status'] === 'done' ? 'done' : 'cancelled').'. Reopen it first to change it.', $R['open'] ? 403 : 409);
    if (isset($d['version']) && (int)$d['version'] !== (int)$t['Version']) og_fail('Someone changed this task a moment ago. Close it and open it again.', 409);
    $title = ogt_text($d, 'title', 300); if ($title === '') og_fail('Write what needs to be done.', 422);
    $due = ogt_date(ogt_text($d, 'due', 10), 'due date');
    $oldDue = substr((string)$t['DueDate'], 0, 10);
    if ($due !== $oldDue && $due < ogt_today()) og_fail('Choose today or a later date.', 422);
    if ($due !== $oldDue && $t['RecurrenceId'] !== null && og_one('SELECT 1 AS x FROM dbo.PRJ_Tasks WHERE RecurrenceId=? AND DueDate=? AND Id<>?', [(int)$t['RecurrenceId'], $due, $id]))
        og_fail('This repeating task already has an occurrence on that date. Choose another date.', 409);
    $time = ogt_text($d, 'dueTime', 5); if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) og_fail('The time is not valid.', 422);
    $status = $t['Status'] === 'missed' && $due >= ogt_today() ? 'open' : $t['Status'];    // moving a missed task to a new date reopens it (the miss stays in its history)
    og_tx(function () use ($me, $d, $t, $id, $title, $due, $oldDue, $time, $status) {
        if (!og_one("UPDATE dbo.PRJ_Tasks SET Title=?, Notes=?, LinkUrl=?, Priority=?, DueDate=?, DueTime=?, Status=?, UpdatedAt=SYSUTCDATETIME(), Version=Version+1 OUTPUT INSERTED.Id AS id WHERE Id=? AND Version=? AND Status IN (N'open', N'missed')",
            [$title, ogt_text($d, 'notes', 4000), ogt_link(ogt_text($d, 'link', 500)), max(1, min(3, (int)($d['priority'] ?? 2))), $due, $time !== '' ? $time : null, $status, $id, (int)$t['Version']]))
            og_fail('Someone changed this task a moment ago. Close it and open it again.', 409);
        ogt_activity($id, null, $me['name'], $due !== $oldDue ? 'due_changed' : 'edited', 'Edited'.($due !== $oldDue ? ' — due date moved from '.$oldDue.' to '.$due : ''));
    });
    return ogt_detail($me, $id);
}
/** Replace the Monitors (assigner, project Responsible person or Super Admin, while not done). A collaborator named as a monitor becomes a monitor (role change). */
function ogt_people_save(array $me, int $id, array $hids): array {
    $d = ogt_detail($me, $id);
    if (!$d['can']['people']) og_fail(in_array($d['status'], ['open', 'missed'], true) ? 'Only the person who assigned it can change its monitors.' : 'This task is no longer open. Reopen it first.', in_array($d['status'], ['open', 'missed'], true) ? 403 : 409);
    $hids = array_values(array_unique(array_filter(array_map(fn($x) => trim((string)$x), $hids))));
    if (count($hids) > 50) og_fail('Up to 50 monitors.', 422);
    $collabIds = array_column($d['collaborators'], 'id');
    $people = []; foreach ($hids as $h) { $p = ogt_person($h); if (!$p) og_fail('Monitors must be PGR-WORKSPACE users linked to HRMIS.', 422); $people[] = $p; }
    $demote = array_values(array_filter($people, fn($p) => in_array($p['id'], $collabIds, true)));
    $keep = array_values(array_diff($collabIds, array_column($demote, 'id')));
    if ($demote && !$keep) og_fail(implode(', ', array_column($demote, 'name')).(count($demote) === 1 ? ' is' : ' are').' the only collaborator'.(count($demote) === 1 ? '' : 's').'. Add another collaborator first.', 422);
    $before = array_column($d['monitors'], 'id');
    og_tx(function () use ($me, $id, $people, $demote, $keep, $d) {
        if (!og_one("UPDATE dbo.PRJ_Tasks SET UpdatedAt=SYSUTCDATETIME(), Version=Version+1 OUTPUT INSERTED.Id AS id WHERE Id=? AND Status IN (N'open', N'missed')", [$id])) og_fail('This task was closed a moment ago. Open it again.', 409);
        og_exec("DELETE dbo.PRJ_TaskPeople WHERE TaskId=? AND RoleName=N'monitor'", [$id]);
        foreach ($people as $p) {
            if (in_array($p['id'], array_column($demote, 'id'), true)) og_exec("UPDATE dbo.PRJ_TaskPeople SET RoleName=N'monitor' WHERE TaskId=? AND HrmisId=?", [$id, $p['id']]);
            else og_exec("INSERT dbo.PRJ_TaskPeople(TaskId,HrmisId,FullName,RoleName) VALUES(?,?,?,N'monitor')", [$id, $p['id'], mb_substr($p['name'], 0, 200)]);
        }
        if (in_array($d['responsible']['id'], array_column($demote, 'id'), true)) {   // the lead became a monitor: the next collaborator leads
            $lead = array_values(array_filter($d['collaborators'], fn($c) => $c['id'] === $keep[0]))[0];
            og_exec('UPDATE dbo.PRJ_Tasks SET AssigneeHrmisId=?, AssigneeName=? WHERE Id=?', [$lead['id'], mb_substr($lead['name'], 0, 200), $id]);
        }
        ogt_activity($id, null, $me['name'], 'monitors', ($people ? 'Monitors: '.implode(', ', array_column($people, 'name')) : 'No monitors').($demote ? ' ('.implode(', ', array_column($demote, 'name')).' changed from collaborator to monitor)' : ''));
    });
    $added = array_values(array_diff(array_column($people, 'id'), $before, $collabIds, [$me['hid']]));
    if ($added) ogt_notify('project_assigned', $added, $id, ogt_route($id), $me['userId']);
    return ogt_detail($me, $id);
}
function ogt_set_status(array $me, int $id, string $to, string $note = '', ?int $version = null): array {
    $t = ogt_task($me, $id);
    if ($version !== null && $version !== (int)$t['Version']) og_fail('Someone changed this task a moment ago. Open it again to see the change.', 409);
    $d = ogt_detail($me, $id);
    if ($to === 'done') {
        if (!$d['can']['complete']) og_fail($t['Status'] === 'done' ? 'This task is already done.' : 'Only a person in charge marks it done.', $t['Status'] === 'done' ? 409 : 403);
        $late = $t['Status'] === 'missed' || substr((string)$t['DueDate'], 0, 10) < ogt_today();
        $openSubs = count(array_filter($d['subtasks'], fn($s) => !$s['done']));
        $aid = og_tx(function () use ($me, $id, $late, $openSubs) {
            if (!og_one("UPDATE dbo.PRJ_Tasks SET Status=N'done', IsLate=?, CompletedAt=SYSUTCDATETIME(), CompletedByName=?, WaitingNote=NULL, WaitingSince=NULL, WaitingByName=NULL, UpdatedAt=SYSUTCDATETIME(), Version=Version+1
                OUTPUT INSERTED.Id AS id WHERE Id=? AND Status IN (N'open', N'missed')", [$late ? 1 : 0, $me['name'], $id]))
                og_fail('Someone changed this task a moment ago (it is no longer open). Open it again to see it.', 409);
            if ($openSubs) og_exec('UPDATE dbo.PRJ_Subtasks SET IsDone=1, DoneAt=SYSUTCDATETIME(), DoneByName=? WHERE TaskId=? AND IsDone=0', [mb_substr($me['name'], 0, 200), $id]);
            return ogt_activity($id, null, $me['name'], 'done', ($late ? 'Marked done (late)' : 'Marked done').($openSubs ? ' — with '.$openSubs.' open sub-task'.($openSubs === 1 ? '' : 's') : ''));
        });
        // v3.21 'project_done': a shared task, or one marked done by someone other than its person in charge → the others and the assigner hear it
        $resp = array_column($d['collaborators'], 'id');
        if (count($resp) > 1 || !in_array($me['hid'], $resp, true)) {
            $who = array_values(array_diff(array_unique(array_merge($resp, [(string)$t['AssignerHrmisId']])), [$me['hid']]));
            if ($who) ogt_notify('project_done', $who, $id, ogt_route($id, 'a-'.$aid), $me['userId']);
        }
    } elseif ($to === 'reopen') {
        if (!$d['can']['reopen']) og_fail($t['Status'] !== 'done' ? 'This task is not done.' : 'This task cannot be reopened by you.', $t['Status'] !== 'done' ? 409 : 403);
        $status = substr((string)$t['DueDate'], 0, 10) < ogt_today() ? 'missed' : 'open';
        og_tx(function () use ($me, $id, $status, $note) {
            if (!og_one("UPDATE dbo.PRJ_Tasks SET Status=?, IsLate=0, CompletedAt=NULL, CompletedByName=NULL, UpdatedAt=SYSUTCDATETIME(), Version=Version+1 OUTPUT INSERTED.Id AS id WHERE Id=? AND Status=N'done'", [$status, $id]))
                og_fail('Someone changed this task a moment ago. Open it again to see it.', 409);
            ogt_activity($id, null, $me['name'], 'reopened', 'Reopened'.($note !== '' ? ' — '.$note : ''));
        });
    } elseif ($to === 'cancelled') {
        if (!$d['can']['cancel']) og_fail(in_array($t['Status'], ['open', 'missed'], true) ? 'Only the person who assigned it can cancel it.' : 'This task is no longer open.', in_array($t['Status'], ['open', 'missed'], true) ? 403 : 409);
        og_tx(function () use ($me, $id, $note) {
            if (!og_one("UPDATE dbo.PRJ_Tasks SET Status=N'cancelled', WaitingNote=NULL, WaitingSince=NULL, WaitingByName=NULL, UpdatedAt=SYSUTCDATETIME(), Version=Version+1 OUTPUT INSERTED.Id AS id WHERE Id=? AND Status IN (N'open', N'missed')", [$id]))
                og_fail('Someone changed this task a moment ago. Open it again to see it.', 409);
            ogt_activity($id, null, $me['name'], 'cancelled', 'Cancelled'.($note !== '' ? ' — '.$note : ''));
        });
    } else og_fail('Unknown action.', 400);
    return ogt_detail($me, $id);
}
/**
 * "Waiting for …": a person in charge says the task is blocked by someone or something else (a short note, required).
 * The task stays open and still becomes missed if its due date passes (accountability stays); supervisors are told.
 * Resume: a person in charge or the assigner clears it.
 */
function ogt_waiting(array $me, int $id, bool $on, string $note = ''): array {
    $t = ogt_task($me, $id); $d = ogt_detail($me, $id);
    if ($on) {
        if (!$d['can']['wait']) {
            if (!in_array($t['Status'], ['open', 'missed'], true)) og_fail('This task is no longer open.', 409);
            if ($d['waiting']) og_fail('It is already marked as waiting.', 409);
            og_fail('Only a person in charge marks it as waiting.', 403);
        }
        $note = mb_substr(trim($note), 0, 300); if ($note === '') og_fail('Write who or what it is waiting for.', 422);
        $aid = og_tx(function () use ($me, $id, $note) {
            if (!og_one("UPDATE dbo.PRJ_Tasks SET WaitingNote=?, WaitingSince=SYSUTCDATETIME(), WaitingByName=?, UpdatedAt=SYSUTCDATETIME(), Version=Version+1 OUTPUT INSERTED.Id AS id WHERE Id=? AND Status IN (N'open', N'missed') AND WaitingNote IS NULL", [$note, mb_substr($me['name'], 0, 200), $id]))
                og_fail('Someone changed this task a moment ago. Open it again to see it.', 409);
            return ogt_activity($id, null, $me['name'], 'waiting', 'Waiting for: '.$note);
        });
        $who = array_values(array_diff(ogt_supervisors_of($t), [$me['hid']], array_column($d['collaborators'], 'id')));
        if ($who) ogt_notify('project_waiting', $who, $id, ogt_route($id, 'a-'.$aid), $me['userId']);
    } else {
        if (!$d['can']['resume']) og_fail($d['waiting'] ? 'Only a person in charge or the person who assigned it can resume it.' : 'It is not waiting.', $d['waiting'] ? 403 : 409);
        og_tx(function () use ($me, $id, $note) {
            if (!og_one("UPDATE dbo.PRJ_Tasks SET WaitingNote=NULL, WaitingSince=NULL, WaitingByName=NULL, UpdatedAt=SYSUTCDATETIME(), Version=Version+1 OUTPUT INSERTED.Id AS id WHERE Id=? AND WaitingNote IS NOT NULL", [$id]))
                og_fail('Someone changed this task a moment ago. Open it again to see it.', 409);
            ogt_activity($id, null, $me['name'], 'resumed', 'No longer waiting'.(trim($note) !== '' ? ' — '.mb_substr(trim($note), 0, 200) : ''));
        });
    }
    return ogt_detail($me, $id);
}
/** Stops a recurring task: no new occurrences; open future ones (after today) are cancelled. */
function ogt_stop_repeat(array $me, int $taskId): array {
    $d = ogt_detail($me, $taskId);
    if (!$d['can']['stopRepeat']) og_fail('Only the person who assigned it can stop it.', 403);
    $rid = (int)$d['recurrenceId'];
    og_tx(function () use ($me, $rid, $taskId) {
        og_exec('UPDATE dbo.PRJ_Recurrences SET IsActive=0, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [$rid]);
        og_exec("UPDATE dbo.PRJ_Tasks SET Status=N'cancelled', UpdatedAt=SYSUTCDATETIME(), Version=Version+1 WHERE RecurrenceId=? AND Status=N'open' AND DueDate>?", [$rid, ogt_today()]);
        ogt_activity(null, $rid, $me['name'], 'recurring_stopped', 'Stopped repeating');
        ogt_activity($taskId, null, $me['name'], 'recurring_stopped', 'Stopped repeating — later occurrences cancelled');
    });
    return ogt_detail($me, $taskId);
}

/* ======================================================================= comments: @mentions, attachments */

/**
 * A comment (text and/or up to 5 uploaded files). @Full Name of anyone in the task's mentionable list (people who can
 * already see it) mentions them: they get 'project_mention' instead of 'project_comment'. Files are ids from file_part uploads.
 */
function ogt_comment(array $me, int $id, string $text, array $fileIds = []): array {
    $t = ogt_task($me, $id); $text = mb_substr(trim($text), 0, 2000);
    $fileIds = array_values(array_unique(array_filter(array_map('intval', $fileIds))));
    if ($text === '' && !$fileIds) og_fail('Write a comment.', 422);
    if (count($fileIds) > OGT_FILES_PER_COMMENT) og_fail('Up to '.OGT_FILES_PER_COMMENT.' files per comment.', 422);
    if ($me['hid'] === '') og_fail('Your PGR-WORKSPACE account is not linked to HRMIS.', 409);
    $people = ogt_people_of([$id])[$id] ?? [];
    $mentioned = [];
    if (str_contains($text, '@')) {
        $cands = ogt_mentionable($t, $people);
        usort($cands, fn($a, $b) => mb_strlen($b['name']) <=> mb_strlen($a['name']));
        foreach ($cands as $c) if ($c['id'] !== $me['hid'] && mb_stripos($text, '@'.$c['name']) !== false) $mentioned[$c['id']] = $c;
    }
    [$cid, $aid] = og_tx(function () use ($me, $id, $text, $fileIds, $mentioned) {
        $cid = (int)og_one('INSERT dbo.PRJ_Comments(TaskId,AuthorHrmisId,AuthorName,Body) OUTPUT INSERTED.Id AS id VALUES(?,?,?,?)', [$id, $me['hid'], mb_substr($me['name'], 0, 200), $text])['id'];
        if ($fileIds) {
            $got = og_all('UPDATE dbo.PRJ_Files SET CommentId=? OUTPUT INSERTED.Id AS id WHERE TaskId=? AND CommentId IS NULL AND IsComplete=1 AND UploadedByHrmisId=? AND Id IN ('.implode(',', array_fill(0, count($fileIds), '?')).')',
                array_merge([$cid, $id, $me['hid']], $fileIds));
            if (count($got) !== count($fileIds)) og_fail('An attached file is no longer there (or did not finish uploading). Attach it again.', 409);
        }
        foreach ($mentioned as $m) og_exec('INSERT dbo.PRJ_Mentions(CommentId,HrmisId,FullName,TaskId) VALUES(?,?,?,?)', [$cid, $m['id'], mb_substr($m['name'], 0, 200), $id]);
        $n = count($fileIds);
        $aid = ogt_activity($id, null, $me['name'], 'comment', ($text !== '' ? mb_substr($text, 0, 300) : 'Attached').($n ? ' · '.$n.' file'.($n === 1 ? '' : 's') : ''), ['comment'=>$cid]);
        og_exec('UPDATE dbo.PRJ_Tasks SET UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [$id]);
        return [$cid, $aid];
    });
    $route = ogt_route($id, 'c-'.$cid);
    $mentionIds = array_keys($mentioned);
    if ($mentionIds) ogt_notify('project_mention', $mentionIds, $id, $route, $me['userId']);
    $subPeople = array_column(og_all('SELECT DISTINCT AssigneeHrmisId FROM dbo.PRJ_Subtasks WHERE TaskId=? AND AssigneeHrmisId IS NOT NULL', [$id]), 'AssigneeHrmisId');
    $to = array_values(array_diff(array_unique(array_merge(array_column($people, 'id'), $subPeople, [(string)$t['AssignerHrmisId']], ogt_monitors_of($id))), [$me['hid']], $mentionIds));
    if ($to) ogt_notify('project_comment', $to, $id, $route, $me['userId']);
    return ogt_detail($me, $id);
}
/** What a file's first bytes say it is (never the name). */
function ogt_sniff(string $b): ?string {
    if (str_starts_with($b, "\xFF\xD8\xFF")) return 'image/jpeg';
    if (str_starts_with($b, "\x89PNG\r\n\x1A\n")) return 'image/png';
    if (strlen($b) >= 12 && substr($b, 0, 4) === 'RIFF' && substr($b, 8, 4) === 'WEBP') return 'image/webp';
    if (str_starts_with($b, '%PDF-')) return 'application/pdf';
    return null;
}
/** Photos are drawn again (GD) so camera details and the location (EXIF) are not kept; anything GD cannot read is kept as it is. */
function ogt_reencode(string $bytes, string $mime): array {
    if (!function_exists('imagecreatefromstring') || $mime === 'application/pdf') return [$bytes, $mime];
    $info = @getimagesizefromstring($bytes);
    if (!$info || $info[0] < 1 || $info[1] < 1) og_fail('This picture could not be read. Choose another photo.', 422);
    if ($info[0] * $info[1] > 50000000) return [$bytes, $mime];             // too many pixels to redraw safely: kept as sent
    $im = @imagecreatefromstring($bytes); if (!$im) return [$bytes, $mime];
    try {
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {   // turn it the way the camera held it (the EXIF note is dropped)
            $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode(substr($bytes, 0, 131072)));
            $rot = [3=>180, 6=>-90, 8=>90][(int)($exif['Orientation'] ?? 1)] ?? 0;
            if ($rot) { $r = @imagerotate($im, $rot, 0); if ($r) { imagedestroy($im); $im = $r; } }
        }
        $w = imagesx($im); $h = imagesy($im); $max = 3000;
        if (max($w, $h) > $max) { $k = $max / max($w, $h); $s = @imagescale($im, max(1, (int)round($w * $k)), max(1, (int)round($h * $k))); if ($s) { imagedestroy($im); $im = $s; } }
        ob_start();
        if ($mime === 'image/png') { imagesavealpha($im, true); $ok = imagepng($im, null, 6); $out = 'image/png'; }
        elseif ($mime === 'image/webp' && function_exists('imagewebp')) { $ok = imagewebp($im, null, 85); $out = 'image/webp'; }
        else { $ok = imagejpeg($im, null, 85); $out = 'image/jpeg'; }
        $data = (string)ob_get_clean();
        return $ok && $data !== '' ? [$data, $out] : [$bytes, $mime];
    } finally { imagedestroy($im); }
}
function ogt_bin(string $bytes): array { return [$bytes, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')]; }
function ogt_blob(string $sql, array $params): ?string {
    $st = og_query($sql, $params);
    try {
        $has = sqlsrv_fetch($st);
        if ($has === false) og_sql_error('fetch file');
        if ($has === null) return null;
        $data = sqlsrv_get_field($st, 0, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY));
        return $data === false ? null : ($data ?? '');
    } finally { sqlsrv_free_stmt($st); }
}
/**
 * Receives one part of a file for a comment (the body of the request is the raw bytes; no multipart, no php.ini or IIS
 * change: big request bodies are refused on some servers, so the app sends 256 KB parts). Parts arrive in order.
 * d: uploadId (uuid made by the app), index, total, name. Returns {received,total} or, after the last part, {file:{…}}.
 */
function ogt_file_part(array $me, int $taskId, array $d, string $bytes): array {
    ogt_task($me, $taskId);
    if ($me['hid'] === '') og_fail('Your PGR-WORKSPACE account is not linked to HRMIS.', 409);
    $key = strtolower((string)($d['uploadId'] ?? ''));
    if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $key)) og_fail('Invalid upload. Choose the file again.', 400);
    $index = filter_var($d['index'] ?? null, FILTER_VALIDATE_INT); $total = filter_var($d['total'] ?? null, FILTER_VALIDATE_INT);
    $maxParts = (int)ceil(OGT_FILE_MAX / (64 * 1024));
    if ($index === false || $total === false || $total < 1 || $total > $maxParts || $index < 0 || $index >= $total) og_fail('Invalid upload part. Try again.', 400);
    if ($bytes === '' || strlen($bytes) > OGT_FILE_PART) og_fail('Part of the file did not arrive correctly. Try again.', 422);
    if ($index === 0) {
        $mime = ogt_sniff($bytes);
        if (!$mime) og_fail('Only photos (JPG, PNG, WebP) and PDF files can be attached.', 422);
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', '_', mb_substr(trim((string)($d['name'] ?? '')), 0, 150)) ?: '';
        $ext = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp', 'application/pdf'=>'pdf'][$mime];
        if ($name === '' || $name === '.' ) $name = 'attachment.'.$ext;
        if (og_one('SELECT COUNT(*) AS n FROM dbo.PRJ_Files WHERE UploadedByHrmisId=? AND CommentId IS NULL AND CreatedAt>DATEADD(hour,-6,SYSUTCDATETIME())', [$me['hid']])['n'] >= 20)
            og_fail('Too many files waiting to be posted. Post your comment or reload the page first.', 429);
        $fid = (int)og_one('INSERT dbo.PRJ_Files(TaskId,UploadKey,FileName,Mime,SizeBytes,Content,PartsDone,PartsTotal,IsComplete,UploadedByHrmisId,UploadedByName) OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?,?,1,?,0,?,?)',
            [$taskId, $key, mb_substr($name, 0, 200), $mime, strlen($bytes), ogt_bin($bytes), $total, $me['hid'], mb_substr($me['name'], 0, 200)])['id'];
    } else {
        $row = og_one('UPDATE dbo.PRJ_Files SET Content.WRITE(?,NULL,NULL), PartsDone=PartsDone+1, SizeBytes=SizeBytes+? OUTPUT INSERTED.Id AS id
            WHERE UploadKey=? AND TaskId=? AND UploadedByHrmisId=? AND IsComplete=0 AND PartsDone=? AND PartsTotal=? AND SizeBytes+?<=?',
            [ogt_bin($bytes), strlen($bytes), $key, $taskId, $me['hid'], $index, $total, strlen($bytes), OGT_FILE_MAX]);
        if (!$row) {
            $f = og_one('SELECT SizeBytes FROM dbo.PRJ_Files WHERE UploadKey=? AND UploadedByHrmisId=? AND IsComplete=0', [$key, $me['hid']]);
            if ($f && (int)$f['SizeBytes'] + strlen($bytes) > OGT_FILE_MAX) { og_exec('DELETE dbo.PRJ_Files WHERE UploadKey=? AND UploadedByHrmisId=? AND IsComplete=0', [$key, $me['hid']]); og_fail('The file is larger than 10 MB.', 413); }
            og_fail('The upload was interrupted. Attach the file again.', 409);
        }
        $fid = (int)$row['id'];
    }
    if ($index < $total - 1) return ['received'=>$index + 1, 'total'=>$total];
    // last part: check the whole file and finish it
    $f = og_one('SELECT Id, Mime, FileName FROM dbo.PRJ_Files WHERE Id=?', [$fid]);
    $all = (string)ogt_blob('SELECT Content FROM dbo.PRJ_Files WHERE Id=?', [$fid]);
    $mime = ogt_sniff($all);
    $bad = fn(string $m, int $s) => (function () use ($fid, $m, $s) { og_exec('DELETE dbo.PRJ_Files WHERE Id=?', [$fid]); og_fail($m, $s); })();
    if (!$mime || $mime !== $f['Mime']) $bad('Only photos (JPG, PNG, WebP) and PDF files can be attached.', 422);
    if (strlen($all) > OGT_FILE_MAX) $bad('The file is larger than 10 MB.', 413);
    if ($mime === 'application/pdf' && !str_contains(substr($all, -4096), '%%EOF')) $bad('This PDF is incomplete or damaged. Save it again and retry.', 422);
    try { [$out, $outMime] = ogt_reencode($all, $mime); } catch (OgError $e) { $bad($e->getMessage(), $e->status); }
    $name = (string)$f['FileName'];
    $ext = ['image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp', 'application/pdf'=>'pdf'][$outMime];
    $name = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $name).'.'.$ext;
    og_exec('UPDATE dbo.PRJ_Files SET Content=?, Mime=?, SizeBytes=?, FileName=?, IsComplete=1 WHERE Id=?', [ogt_bin($out), $outMime, strlen($out), mb_substr($name, 0, 200), $fid]);
    return ['file'=>ogt_file_row(['Id'=>$fid, 'FileName'=>$name, 'Mime'=>$outMime, 'SizeBytes'=>strlen($out), 'UploadedByName'=>$me['name'], 'CreatedAt'=>'', 'CommentId'=>null])];
}
/** Removes a file that was uploaded but not posted yet (the person changed their mind). */
function ogt_file_discard(array $me, int $fileId): array {
    og_exec('DELETE dbo.PRJ_Files WHERE Id=? AND CommentId IS NULL AND UploadedByHrmisId=?', [$fileId, $me['hid']]);
    return ['discarded'=>$fileId];
}
/** One attachment, for projects/file.php: only people who can see the task (a not-yet-posted file: only the person who uploaded it). */
function ogt_file_get(array $me, int $fileId): array {
    $f = og_one('SELECT Id, TaskId, CommentId, FileName, Mime, IsComplete, UploadedByHrmisId FROM dbo.PRJ_Files WHERE Id=?', [$fileId]);
    if (!$f || !(int)$f['IsComplete'] || ($f['CommentId'] === null && $f['UploadedByHrmisId'] !== $me['hid'])) og_fail('File not found.', 404);
    ogt_task($me, (int)$f['TaskId']);
    $bytes = ogt_blob('SELECT Content FROM dbo.PRJ_Files WHERE Id=?', [$fileId]);
    if ($bytes === null) og_fail('File not found.', 404);
    return ['name'=>(string)$f['FileName'], 'mime'=>(string)$f['Mime'], 'bytes'=>$bytes];
}
/** The attachments of a task (newest first). */
function ogt_files(array $me, int $taskId): array {
    ogt_task($me, $taskId);
    return array_map('ogt_file_row', og_all('SELECT Id, CommentId, FileName, Mime, SizeBytes, UploadedByName, CreatedAt FROM dbo.PRJ_Files WHERE TaskId=? AND CommentId IS NOT NULL AND IsComplete=1 ORDER BY Id DESC', [$taskId]));
}

/* ======================================================================= sub-tasks */

function ogt_subtask_add(array $me, int $taskId, array $d): array {
    $det = ogt_detail($me, $taskId);
    if (!$det['can']['addSubtask']) og_fail('Only the people in charge or the person who assigned it can add sub-tasks while it is not done.', 403);
    if (count($det['subtasks']) >= 50) og_fail('Up to 50 sub-tasks per task.', 422);
    $x = ogt_subtask_input([$d], true)[0] ?? og_fail('Write the sub-task.', 422);
    $sid = og_tx(function () use ($me, $taskId, $x) {
        $sort = (int)(og_one('SELECT ISNULL(MAX(SortOrder),-1)+1 AS n FROM dbo.PRJ_Subtasks WHERE TaskId=?', [$taskId])['n'] ?? 0);
        $sid = (int)og_one('INSERT dbo.PRJ_Subtasks(TaskId,Title,AssigneeHrmisId,AssigneeName,DueDate,SortOrder) OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?,?)', [$taskId, $x['title'], $x['hid'], $x['name'], $x['due'], $sort])['id'];
        ogt_activity($taskId, null, $me['name'], 'subtask_added', 'Sub-task added: '.$x['title'].($x['name'] ? ' ('.$x['name'].')' : ''), ['subtask'=>$sid]);
        return $sid;
    });
    if ($x['hid'] && $x['hid'] !== $me['hid']) ogt_notify('project_assigned', [$x['hid']], $taskId, ogt_route($taskId, 's-'.$sid), $me['userId']);
    return ogt_detail($me, $taskId);
}
function ogt_subtask_set(array $me, int $subId, ?bool $done, bool $delete = false): array {
    $s = og_one('SELECT Id, TaskId, Title, IsDone FROM dbo.PRJ_Subtasks WHERE Id=?', [$subId]);
    if (!$s) og_fail('Sub-task not found.', 404);
    $taskId = (int)$s['TaskId']; $det = ogt_detail($me, $taskId);
    $row = array_values(array_filter($det['subtasks'], fn($x) => $x['id'] === $subId))[0] ?? null;
    if (!in_array($det['status'], ['open', 'missed'], true)) og_fail('This task is '.$det['status'].'. Reopen it first.', 409);
    if ($delete) {
        if (!$row || !$row['canDelete']) og_fail('Only the people in charge or the person who assigned it can remove sub-tasks.', 403);
        og_tx(function () use ($me, $taskId, $subId, $s) {
            og_exec('DELETE dbo.PRJ_Subtasks WHERE Id=?', [$subId]);
            ogt_activity($taskId, null, $me['name'], 'subtask_removed', 'Sub-task removed: '.$s['Title']);
        });
    } else {
        if (!$row || !$row['canTick']) og_fail('Only the people in charge, the sub-task’s person or the person who assigned it can tick this sub-task.', 403);
        if ((bool)(int)$s['IsDone'] === (bool)$done) return $det;
        og_tx(function () use ($me, $taskId, $subId, $s, $done) {
            if (!og_one('UPDATE dbo.PRJ_Subtasks SET IsDone=?, DoneAt=CASE WHEN ?=1 THEN SYSUTCDATETIME() ELSE NULL END, DoneByName=CASE WHEN ?=1 THEN ? ELSE NULL END OUTPUT INSERTED.Id AS id WHERE Id=? AND IsDone=?',
                [$done ? 1 : 0, $done ? 1 : 0, $done ? 1 : 0, mb_substr($me['name'], 0, 200), $subId, $done ? 0 : 1])) return;   // someone ticked it at the same moment: same result
            ogt_activity($taskId, null, $me['name'], $done ? 'subtask_done' : 'subtask_undone', ($done ? 'Sub-task done: ' : 'Sub-task reopened: ').$s['Title'], ['subtask'=>$subId]);
        });
    }
    return ogt_detail($me, $taskId);
}

/* ======================================================================= lists */

/** The SQL (and its parameters) choosing the tasks of a list: mine · assigned · monitoring · team · all · any (= all of mine, for Updates). */
function ogt_scope_sql(array $me, string $scope, int $division = 0): array {
    $hid = $me['hid'];
    $monitor = "(EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople mp WHERE mp.TaskId=t.Id AND mp.HrmisId=? AND mp.RoleName=N'monitor') OR EXISTS (SELECT 1 FROM dbo.PRJ_ProjectMembers pm WHERE pm.ProjectId=t.ProjectId AND pm.HrmisId=? AND pm.RoleName IN (N'responsible', N'monitor') AND t.AssigneeHrmisId<>?))";
    $team = function (array $divs): array {
        if (!$divs) return ['1=0', []];
        return ['EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople tp JOIN dbo.PRJ_DivisionMembers dm ON dm.HrmisId=tp.HrmisId WHERE tp.TaskId=t.Id AND dm.DivisionId IN ('.implode(',', array_fill(0, count($divs), '?')).'))', $divs];
    };
    switch ($scope) {
        case 'mine': return [ogt_involves_sql(), [$hid, $hid]];
        case 'assigned': return ['t.AssignerHrmisId=?', [$hid]];
        case 'monitoring': return [$monitor, [$hid, $hid, $hid]];
        case 'team':
            if (!$me['headOf'] && !$me['super']) og_fail('Only division heads see their division\'s tasks.', 403);
            if ($me['super'] && !$division) return ['1=1', []];
            $divs = $division ? [$division] : $me['headOf'];
            if (!$me['super'] && array_diff($divs, $me['headOf'])) og_fail('You are not the head of that division.', 403);
            return $team($divs);
        case 'all': if (!$me['super']) og_fail('Only Super Admins see every task.', 403); return ['1=1', []];
        case 'any':
            [$tw, $tp] = $team($me['headOf']);
            return ['('.ogt_involves_sql().' OR t.AssignerHrmisId=? OR '.$monitor.' OR EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople ap WHERE ap.TaskId=t.Id AND ap.HrmisId=?) OR '.$tw.')',
                array_merge([$hid, $hid, $hid, $hid, $hid, $hid, $hid], $tp)];
    }
    og_fail('Unknown list.', 400);
}
/**
 * mine (I am in charge, or have a sub-task) · assigned (by me) · team (my divisions, heads) · monitoring · all (Super Admin).
 * when: today · upcoming · overdue (missed) · done · open (all not done) · waiting · any.
 */
function ogt_list(array $me, array $q): array {
    $scope = (string)($q['scope'] ?? 'mine'); $when = (string)($q['when'] ?? 'open'); $today = ogt_today();
    $w = []; $p = [];
    if (!empty($q['projectId'])) { $w[] = 't.ProjectId=?'; $p[] = (int)$q['projectId']; }
    [$sw, $sp] = ogt_scope_sql($me, $scope, (int)($q['division'] ?? 0)); $w[] = $sw; array_push($p, ...$sp);
    switch ($when) {
        case 'today': $w[] = "t.Status=N'open' AND t.DueDate=?"; $p[] = $today; break;
        case 'upcoming': $w[] = "t.Status=N'open' AND t.DueDate>?"; $p[] = $today; break;
        case 'overdue': $w[] = "t.Status=N'missed'"; break;
        case 'done': $w[] = "t.Status=N'done'"; break;
        case 'open': $w[] = "t.Status IN (N'open', N'missed')"; break;
        case 'waiting': $w[] = "t.Status IN (N'open', N'missed') AND t.WaitingNote IS NOT NULL"; break;
        case 'any': $w[] = "t.Status<>N'cancelled'"; break;
    }
    $s = mb_substr(trim((string)($q['q'] ?? '')), 0, 100);
    if ($s !== '') { $w[] = '(t.Title LIKE ? OR t.Notes LIKE ? OR t.AssignerName LIKE ? OR EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople sp WHERE sp.TaskId=t.Id AND sp.FullName LIKE ?) OR EXISTS (SELECT 1 FROM dbo.PRJ_Subtasks ss WHERE ss.TaskId=t.Id AND ss.Title LIKE ?))'; array_push($p, ...array_fill(0, 5, og_like($s))); }
    $ws = $w ? 'WHERE '.implode(' AND ', $w) : '';
    $order = $when === 'done' ? 't.CompletedAt DESC, t.Id DESC' : ($when === 'overdue' ? 't.DueDate DESC, t.Priority, t.Id' : 't.DueDate, CASE WHEN t.DueTime IS NULL THEN 1 ELSE 0 END, t.DueTime, t.Priority, t.Id');
    $page = max(1, (int)($q['page'] ?? 1)); $size = max(10, min(200, (int)($q['pageSize'] ?? 50)));
    $total = (int)og_one("SELECT COUNT(*) AS n FROM dbo.PRJ_Tasks t $ws", $p)['n'];
    $rows = og_all('SELECT '.OGT_COLS." FROM dbo.PRJ_Tasks t $ws ORDER BY $order OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", array_merge($p, [($page - 1) * $size, $size]));
    $people = ogt_people_of(array_column($rows, 'Id'));
    $mySubs = [];
    if ($rows && $me['hid'] !== '') foreach (og_all('SELECT TaskId, COUNT(*) AS n FROM dbo.PRJ_Subtasks WHERE AssigneeHrmisId=? AND IsDone=0 AND TaskId IN ('.implode(',', array_fill(0, count($rows), '?')).') GROUP BY TaskId', array_merge([$me['hid']], array_map(fn($r) => (int)$r['Id'], $rows))) as $x) $mySubs[(int)$x['TaskId']] = (int)$x['n'];
    return ['rows'=>array_map(function ($r) use ($people, $mySubs, $me) { $x = ogt_row($r, $people[(int)$r['Id']] ?? []); $x['mySubtasks'] = $mySubs[(int)$r['Id']] ?? 0;
        $x['inCharge'] = in_array($me['hid'], array_column(ogt_collab($x['people']), 'id'), true); $x['collaborators'] = ogt_collab($x['people']); return $x; }, $rows), 'total'=>$total, 'page'=>$page, 'more'=>$page * $size < $total];
}

/* ======================================================================= Updates (v3.29) */

/** Activity rows older than this are never "new": the larger of the v3.29 baseline and the first row of the last 30 days, minus one. */
function ogt_updates_floor(): int {
    static $f = null; if ($f !== null) return $f;
    $base = (int)ogt_setting('updates_baseline', '0');
    $r = og_one('SELECT MIN(Id) AS m FROM dbo.PRJ_Activity WHERE CreatedAt>=DATEADD(day,?,SYSUTCDATETIME())', [-OGT_UPDATES_DAYS]);
    $recent = $r && $r['m'] !== null ? (int)$r['m'] - 1 : (int)(og_one('SELECT ISNULL(MAX(Id),0) AS m FROM dbo.PRJ_Activity')['m'] ?? 0);
    return $f = max($base, $recent);
}
/** The tasks with something new from other people (activity after what I last saw), as SQL (2 parameters: me, me). */
function ogt_unseen_sql(int $floor): string {
    return "SELECT DISTINCT a.TaskId FROM dbo.PRJ_Activity a LEFT JOIN dbo.PRJ_Seen s ON s.TaskId=a.TaskId AND s.HrmisId=?
        WHERE a.Id>$floor AND a.TaskId IS NOT NULL AND (a.ActorHrmisId IS NULL OR a.ActorHrmisId<>?) AND a.Id>ISNULL(s.LastActivityId,0)";
}
/** Number of tasks with unseen updates, per list (one small query; zero queries' worth of work when nothing is new). */
function ogt_update_counts(array $me): array {
    $out = ['updates'=>0, 'updatesMine'=>0, 'updatesAssigned'=>0, 'updatesMonitoring'=>0, 'updatesTeam'=>0];
    if ($me['hid'] === '') return $out;
    $floor = ogt_updates_floor();
    $parts = ['updatesMine'=>ogt_scope_sql($me, 'mine'), 'updatesAssigned'=>ogt_scope_sql($me, 'assigned'), 'updatesMonitoring'=>ogt_scope_sql($me, 'monitoring')];
    if ($me['headOf']) $parts['updatesTeam'] = ogt_scope_sql($me, 'team');
    [$anyW, $anyP] = ogt_scope_sql($me, 'any');
    $cols = []; $p = [];
    foreach ($parts as $k => [$w, $wp]) { $cols[] = "CASE WHEN $w THEN 1 ELSE 0 END AS $k"; array_push($p, ...$wp); }
    $p = array_merge($p, [$me['hid'], $me['hid']], $anyP);
    foreach (og_all('SELECT t.Id, '.implode(', ', $cols).' FROM dbo.PRJ_Tasks t WHERE t.Id IN ('.ogt_unseen_sql($floor).") AND $anyW", $p) as $r) {
        $out['updates']++;
        foreach (array_keys($parts) as $k) $out[$k] += (int)$r[$k];
    }
    return $out;
}
/**
 * Updates: the tasks of a list where other people did something in the last 30 days, newest first, each with the latest
 * thing they did (and its deep-link anchor), how many things are new for me, and whether I have seen it.
 * scope: mine · assigned · monitoring · team · any (everything I am part of). unseen=1: only those with something new.
 */
function ogt_updates(array $me, array $q): array {
    $scope = (string)($q['scope'] ?? 'any');
    if (!in_array($scope, ['mine', 'assigned', 'monitoring', 'team', 'any'], true)) og_fail('Unknown list.', 400);
    $floor = ogt_updates_floor();
    [$sw, $sp] = ogt_scope_sql($me, $scope, (int)($q['division'] ?? 0));
    $last = "SELECT a.TaskId, MAX(a.Id) AS LastId FROM dbo.PRJ_Activity a WHERE a.Id>$floor AND a.TaskId IS NOT NULL AND (a.ActorHrmisId IS NULL OR a.ActorHrmisId<>?) GROUP BY a.TaskId";
    $onlyNew = !empty($q['unseen']) ? ' AND u.LastId>ISNULL(s.LastActivityId,0)' : '';
    $from = "FROM dbo.PRJ_Tasks t JOIN ($last) u ON u.TaskId=t.Id LEFT JOIN dbo.PRJ_Seen s ON s.TaskId=t.Id AND s.HrmisId=? WHERE $sw$onlyNew";
    $p = array_merge([$me['hid'], $me['hid']], $sp);
    $page = max(1, (int)($q['page'] ?? 1)); $size = max(10, min(100, (int)($q['pageSize'] ?? 30)));
    $total = (int)og_one("SELECT COUNT(*) AS n $from", $p)['n'];
    $rows = og_all('SELECT '.OGT_COLS.", u.LastId AS UpdLastId, ISNULL(s.LastActivityId,0) AS UpdSeenId $from ORDER BY u.LastId DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", array_merge($p, [($page - 1) * $size, $size]));
    $acts = []; $news = [];
    if ($rows) {
        $ids = array_map(fn($r) => (int)$r['UpdLastId'], $rows);
        foreach (og_all('SELECT Id, TaskId, ActorName, ActionName, Summary, CommentId, SubtaskId, CreatedAt FROM dbo.PRJ_Activity WHERE Id IN ('.implode(',', array_fill(0, count($ids), '?')).')', $ids) as $a) $acts[(int)$a['TaskId']] = $a;
        $tids = array_map(fn($r) => (int)$r['Id'], $rows);
        foreach (og_all("SELECT a.TaskId, COUNT(*) AS n FROM dbo.PRJ_Activity a LEFT JOIN dbo.PRJ_Seen s ON s.TaskId=a.TaskId AND s.HrmisId=?
                WHERE a.Id>$floor AND a.TaskId IN (".implode(',', array_fill(0, count($tids), '?')).') AND (a.ActorHrmisId IS NULL OR a.ActorHrmisId<>?) AND a.Id>ISNULL(s.LastActivityId,0) GROUP BY a.TaskId',
                array_merge([$me['hid']], $tids, [$me['hid']])) as $n) $news[(int)$n['TaskId']] = (int)$n['n'];
    }
    $people = ogt_people_of(array_column($rows, 'Id'));
    $out = array_map(function ($r) use ($people, $acts, $news, $me) {
        $x = ogt_row($r, $people[(int)$r['Id']] ?? []); $x['collaborators'] = ogt_collab($x['people']);
        $a = $acts[(int)$r['Id']] ?? null;
        $anchor = $a ? ($a['CommentId'] !== null ? 'c-'.(int)$a['CommentId'] : ($a['SubtaskId'] !== null ? 's-'.(int)$a['SubtaskId'] : 'a-'.(int)$a['Id'])) : '';
        $x['update'] = $a ? ['activityId'=>(int)$a['Id'], 'kind'=>(string)$a['ActionName'], 'who'=>(string)$a['ActorName'], 'what'=>(string)$a['Summary'], 'at'=>substr((string)$a['CreatedAt'], 0, 19),
            'anchor'=>$anchor, 'route'=>ogt_route((int)$r['Id'], $anchor)] : null;
        $x['unseen'] = (int)$r['UpdLastId'] > (int)$r['UpdSeenId']; $x['newCount'] = $news[(int)$r['Id']] ?? 0;
        return $x;
    }, $rows);
    return ['rows'=>$out, 'total'=>$total, 'page'=>$page, 'more'=>$page * $size < $total, 'counts'=>ogt_update_counts($me)];
}
/** Mark one task (id) or every task of an Updates list (scope) as seen. */
function ogt_seen_mark(array $me, int $id, string $scope = ''): array {
    if ($id) { ogt_task($me, $id); ogt_seen($me, $id); }
    elseif ($scope !== '') {
        if (!in_array($scope, ['mine', 'assigned', 'monitoring', 'team', 'any'], true)) og_fail('Unknown list.', 400);
        [$sw, $sp] = ogt_scope_sql($me, $scope);
        foreach (array_slice(og_all('SELECT t.Id FROM dbo.PRJ_Tasks t WHERE t.Id IN ('.ogt_unseen_sql(ogt_updates_floor()).") AND $sw", array_merge([$me['hid'], $me['hid']], $sp)), 0, 500) as $r) ogt_seen($me, (int)$r['Id']);
    }
    return ogt_counts($me);
}

function ogt_counts(array $me): array {
    $today = ogt_today(); $mine = "EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople cp WHERE cp.TaskId=t.Id AND cp.RoleName=N'responsible' AND cp.HrmisId=?)"; $others = "EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople op WHERE op.TaskId=t.Id AND op.RoleName=N'responsible' AND op.HrmisId<>?)";
    // SQL Server cannot total a condition that is itself a sub-query (error 130), so the sub-query goes in WHERE.
    $c = og_one("SELECT SUM(CASE WHEN t.Status=N'open' AND t.DueDate=? THEN 1 ELSE 0 END) AS today,
            SUM(CASE WHEN t.Status=N'missed' THEN 1 ELSE 0 END) AS overdue,
            SUM(CASE WHEN t.Status=N'open' AND t.DueDate>? THEN 1 ELSE 0 END) AS upcoming,
            SUM(CASE WHEN t.Status IN (N'open', N'missed') AND t.WaitingNote IS NOT NULL THEN 1 ELSE 0 END) AS waiting
        FROM dbo.PRJ_Tasks t WHERE $mine", [$today, $today, $me['hid']]) ?? [];
    $a = og_one("SELECT SUM(CASE WHEN t.Status IN (N'open', N'missed') THEN 1 ELSE 0 END) AS assignedOpen,
            SUM(CASE WHEN t.Status=N'missed' THEN 1 ELSE 0 END) AS assignedMissed,
            SUM(CASE WHEN t.Status IN (N'open', N'missed') AND t.WaitingNote IS NOT NULL THEN 1 ELSE 0 END) AS assignedWaiting
        FROM dbo.PRJ_Tasks t WHERE t.AssignerHrmisId=? AND $others", [$me['hid'], $me['hid']]) ?? [];
    $c = array_merge(['today'=>0, 'overdue'=>0, 'upcoming'=>0, 'waiting'=>0, 'assignedOpen'=>0, 'assignedMissed'=>0, 'assignedWaiting'=>0], array_map(fn($v) => $v ?? 0, $c), array_map(fn($v) => $v ?? 0, $a));
    $out = array_map('intval', $c);
    $out['mySubtasks'] = (int)(og_one("SELECT COUNT(*) AS n FROM dbo.PRJ_Subtasks s JOIN dbo.PRJ_Tasks t ON t.Id=s.TaskId WHERE s.AssigneeHrmisId=? AND s.IsDone=0 AND t.Status IN (N'open', N'missed')", [$me['hid']])['n'] ?? 0);
    $out['monitoring'] = (int)(og_one("SELECT COUNT(*) AS n FROM dbo.PRJ_Tasks t WHERE t.Status IN (N'open', N'missed') AND (EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople p WHERE p.TaskId=t.Id AND p.HrmisId=? AND p.RoleName=N'monitor')
        OR EXISTS (SELECT 1 FROM dbo.PRJ_ProjectMembers m WHERE m.ProjectId=t.ProjectId AND m.HrmisId=? AND m.RoleName IN (N'responsible', N'monitor') AND t.AssigneeHrmisId<>?))", [$me['hid'], $me['hid'], $me['hid']])['n'] ?? 0);
    $out['teamMissed'] = 0;
    if ($me['headOf']) $out['teamMissed'] = (int)og_one("SELECT COUNT(*) AS n FROM dbo.PRJ_Tasks t WHERE t.Status=N'missed' AND EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople p JOIN dbo.PRJ_DivisionMembers m ON m.HrmisId=p.HrmisId
        WHERE p.TaskId=t.Id AND m.DivisionId IN (".implode(',', array_fill(0, count($me['headOf']), '?')).'))', $me['headOf'])['n'];
    try { $out += ogt_update_counts($me); } catch (Throwable $e) { error_log('OG tasks update counts: '.$e->getMessage()); $out += ['updates'=>0, 'updatesMine'=>0, 'updatesAssigned'=>0, 'updatesMonitoring'=>0, 'updatesTeam'=>0]; }
    return $out;
}

/* ======================================================================= compliance (each person in charge counts the task) */

function ogt_compliance(array $me, array $q): array {
    $tz = ogt_tz(); $today = new DateTimeImmutable(ogt_today(), $tz);
    $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($q['to'] ?? '')) ? (string)$q['to'] : $today->format('Y-m-d');
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($q['from'] ?? '')) ? (string)$q['from'] : $today->modify('first day of this month')->format('Y-m-d');
    if ($from > $to) [$from, $to] = [$to, $from];
    $w = ["t.Status<>N'cancelled'", 't.DueDate>=?', 't.DueDate<=?']; $p = [$from, $to];
    $div = (int)($q['division'] ?? 0);
    if ($me['super']) { if ($div) { $w[] = 'tp.HrmisId IN (SELECT HrmisId FROM dbo.PRJ_DivisionMembers WHERE DivisionId=?)'; $p[] = $div; } }
    elseif ($me['headOf']) {
        $divs = $div && in_array($div, $me['headOf'], true) ? [$div] : $me['headOf'];
        $w[] = '(tp.HrmisId=? OR t.AssignerHrmisId=? OR tp.HrmisId IN (SELECT HrmisId FROM dbo.PRJ_DivisionMembers WHERE DivisionId IN ('.implode(',', array_fill(0, count($divs), '?')).')))';
        array_push($p, $me['hid'], $me['hid'], ...$divs);
    } else { $w[] = '(tp.HrmisId=? OR t.AssignerHrmisId=?)'; array_push($p, $me['hid'], $me['hid']); }
    $ws = implode(' AND ', $w);
    $from_ = "FROM dbo.PRJ_Tasks t JOIN dbo.PRJ_TaskPeople tp ON tp.TaskId=t.Id AND tp.RoleName=N'responsible'";
    $agg = "COUNT(*) AS total, SUM(CASE WHEN t.Status=N'done' AND t.IsLate=0 THEN 1 ELSE 0 END) AS ontime, SUM(CASE WHEN t.Status=N'done' AND t.IsLate=1 THEN 1 ELSE 0 END) AS late,
        SUM(CASE WHEN t.Status=N'missed' THEN 1 ELSE 0 END) AS missed, SUM(CASE WHEN t.Status=N'open' THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN t.Status IN (N'open', N'missed') AND t.WaitingNote IS NOT NULL THEN 1 ELSE 0 END) AS waiting";
    $fmt = function (array $r): array { $ot = (int)$r['ontime']; $lt = (int)$r['late']; $ms = (int)$r['missed']; $due = $ot + $lt + $ms;
        return ['total'=>(int)$r['total'], 'ontime'=>$ot, 'late'=>$lt, 'missed'=>$ms, 'pending'=>(int)$r['pending'], 'waiting'=>(int)($r['waiting'] ?? 0), 'rate'=>$due ? round($ot * 100 / $due) : null]; };
    $people = array_map(fn($r) => ['id'=>(string)$r['HrmisId'], 'name'=>(string)$r['FullName']] + $fmt($r),
        og_all("SELECT TOP (500) tp.HrmisId, MAX(tp.FullName) AS FullName, $agg $from_ WHERE $ws GROUP BY tp.HrmisId ORDER BY MAX(tp.FullName)", $p));
    $recurring = array_map(fn($r) => ['id'=>(int)$r['RecurrenceId'], 'title'=>(string)$r['Title'], 'name'=>(string)$r['FullName']] + $fmt($r),
        og_all("SELECT TOP (300) t.RecurrenceId, MAX(t.Title) AS Title, MAX(tp.FullName) AS FullName, $agg $from_ WHERE $ws AND t.RecurrenceId IS NOT NULL GROUP BY t.RecurrenceId ORDER BY MAX(t.Title)", $p));
    $total = $fmt(og_one("SELECT $agg $from_ WHERE $ws", $p) ?? ['total'=>0, 'ontime'=>0, 'late'=>0, 'missed'=>0, 'pending'=>0, 'waiting'=>0]);
    return ['from'=>$from, 'to'=>$to, 'total'=>$total, 'people'=>$people, 'recurring'=>$recurring, 'scope'=>$me['super'] ? 'everyone' : ($me['headOf'] ? 'your division(s)' : 'you'),
        'note'=>'Each task counts for its Responsible person. “Waiting” tasks still count as missed when their due date passes.'];
}
