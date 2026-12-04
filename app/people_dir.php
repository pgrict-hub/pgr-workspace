<?php
declare(strict_types=1);
require_once __DIR__.'/dmts.php';

/*
 * v4.5.0 — the people and office directory: one place that says which offices exist and which of the directory's sources this server can read.
 * The core: the office keys, the main-office list the Tracking screens have always used (dmr_main_offices now returns it), the combined office list
 * (main offices, then sub-offices) and the capability probes. Then the HRMIS people: the search, the full list, and the office the HRMIS login procedure
 * works out for a person (the §2 rules, done here in PHP from plain SELECTs). Then the Tracking System account of each person, with the sub-office and the office the
 * Tracking screens route from. Then the person record (dir_people, dir_person, dir_picker): the HRMIS people with their office by the rules of spec §5.2, their workspace account and
 * their Tracking account. Then the account of a person who never signed in (dir_account_insert, dir_ensure_account). Last, People without an office (dir_report) and the Super User's
 * office choice (dir_office_set). The only parts that write, all to PGR-WORKSPACE's own tables: og_users and og_audit (the accounts), dbo.PGR_DirectoryOffice and og_audit (the choice).
 * HRMIS and the Tracking System (PGR-DMTS) are only ever read here: every statement on those two connections is a SELECT. Nothing in this file returns or logs the text of a database error.
 * Results are kept per request in one cache (dir_cache), so dir_forget() clears all of them.
 */

/**
 * v4.14.0 - the HRMIS employees as the lists, the pickers and the sign-in read them: dbo.UsersProfile with the NAME taken from the person's
 * Personal Data Sheet (dbo.PDS_PersonalInfo, linked by UseUsersProfileID; the latest-modified row when there are several), each part falling
 * back to UsersProfile when PDS leaves it empty or the person has no PDS row. Upper case. Middle names "N/A", "NA", "-" and "." count as none;
 * "JR" and "SR" become "JR." and "SR.". FullName is "FIRST M. LAST, EXT" (the format of the HRMIS login procedure); NameExt is the extension.
 * A derived table with the columns of WF_HRMIS_COLUMNS (plus is_active when $withActive), named $alias. Read only: one SELECT, nothing in HRMIS changes.
 */
function pgr_hrmis_people_source(string $alias = 'UsersProfile', bool $withActive = false): string {
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,40}$/', $alias)) throw new InvalidArgumentException('alias');
    $uid = 'LTRIM(RTRIM(CAST(%s AS nvarchar(400))))';
    $part = fn(string $pds, string $up): string => "UPPER(LTRIM(RTRIM(COALESCE(NULLIF(LTRIM(RTRIM(p.$pds)), N''), u.$up, N''))))";
    $mid = "UPPER(LTRIM(RTRIM(COALESCE(NULLIF(LTRIM(RTRIM(p.MiddleName)), N''), u.MiddleName, N''))))";
    return "(SELECT u.UsersProfileId, u.Username, n.F AS FirstName, n.M AS MiddleName, n.L AS Surname, n.E AS NameExt,"
        ." LTRIM(RTRIM(n.F + CASE WHEN n.M <> N'' THEN N' ' + LEFT(n.M, 1) + N'.' ELSE N'' END + CASE WHEN n.L <> N'' THEN N' ' + n.L ELSE N'' END + CASE WHEN n.E <> N'' THEN N', ' + n.E ELSE N'' END)) AS FullName,"
        ." u.Department, u.Position".($withActive ? ', u.is_active' : '')
        ." FROM dbo.UsersProfile u"
        ." LEFT JOIN (SELECT ".sprintf($uid, 'UseUsersProfileID')." AS uid, FirstName, MiddleName, LastName, ExtensionName,"
        ." ROW_NUMBER() OVER (PARTITION BY ".sprintf($uid, 'UseUsersProfileID')." ORDER BY DateModified DESC, DateAdded DESC) AS rn"
        ." FROM dbo.PDS_PersonalInfo WHERE UseUsersProfileID IS NOT NULL) p ON p.rn = 1 AND p.uid = ".sprintf($uid, 'u.UsersProfileId')
        ." CROSS APPLY (SELECT ".$part('FirstName', 'FirstName')." AS F,"
        ." CASE WHEN $mid IN (N'N/A', N'NA', N'-', N'.', N'NONE') THEN N'' ELSE $mid END AS M,"
        ." ".$part('LastName', 'Surname')." AS L,"
        ." CASE UPPER(LTRIM(RTRIM(ISNULL(p.ExtensionName, N'')))) WHEN N'JR' THEN N'JR.' WHEN N'SR' THEN N'SR.' WHEN N'N/A' THEN N'' ELSE UPPER(LTRIM(RTRIM(ISNULL(p.ExtensionName, N'')))) END AS E) n"
        .") AS $alias";
}

/** The per-request cache of this file (one array, so dir_forget() cannot miss one). */
function &dir_cache(): array { static $cache = []; return $cache; }
/** Forget everything this file has read in this request (the tests call it between sections). */
function dir_forget(): void { $cache = &dir_cache(); $cache = []; }

/** An office code as compared: trimmed, upper case, at most 100 characters; the Tracking System's "DEFAULT" (no office) is none. Same rule as wf_office_key. */
function dir_office_key(string $v): string { $k = mb_substr(mb_strtoupper(trim($v)), 0, 100); return $k === 'DEFAULT' ? '' : $k; }

/**
 * Main offices [{ab, name}] from MasterList (OfficeMainCat, read through the DMTS connection), else DMTS `offices`, else HRMIS `Office` — whichever this
 * server has (v3.26.3, moved here from dmr_main_offices in v4.5.0); none when no source can be read.
 */
function dir_main_offices(): array {
    $cache = &dir_cache();
    if (isset($cache['main'])) return $cache['main'];
    $ml = (string)(og_config()['masterlist_database'] ?? 'MasterList');
    if (preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $ml)) {
        try { $r = dmts_all("SELECT OfficeAb AS ab, OfficeName AS name FROM [$ml].dbo.OfficeMainCat WHERE OfficeAb IS NOT NULL AND LTRIM(RTRIM(OfficeAb))<>'' ORDER BY OfficeName"); if ($r) return $cache['main'] = $r; } catch (DmtsError) {}
    }
    try { $r = dmts_all('SELECT OfficeAb AS ab, OfficeName AS name FROM offices WHERE is_active=1 ORDER BY OfficeName'); if ($r) return $cache['main'] = $r; } catch (DmtsError) {}
    try { return $cache['main'] = og_all('SELECT OfficeAb AS ab, OfficeName AS name FROM dbo.Office WHERE OfficeAb IS NOT NULL ORDER BY OfficeName', [], 'hrmis'); } catch (Throwable) { return $cache['main'] = []; }
}

/**
 * Every office a person can belong to: [{ab, name, kind}] — the main offices first (one row per code, case-insensitively, the first in name order wins),
 * then the active Tracking System sub-offices. A code may be both a main office and a sub-office (OPAD): it is listed once of each kind.
 */
function dir_offices(): array {
    $cache = &dir_cache();
    if (!isset($cache['sub'])) {
        try { $cache['sub'] = dmts_all('SELECT office_ab AS ab, office_name AS name FROM sub_offices WHERE is_active=1 ORDER BY office_name'); } catch (DmtsError) { $cache['sub'] = []; }
    }
    $out = []; $seen = [];
    foreach (dir_main_offices() as $o) {
        $ab = trim((string)$o['ab']); $key = mb_strtoupper($ab);
        if ($ab === '' || isset($seen[$key])) continue;
        $seen[$key] = true;
        $out[] = ['ab'=>$ab, 'name'=>trim((string)$o['name']) ?: $ab, 'kind'=>'main'];
    }
    foreach ($cache['sub'] as $o) {
        $ab = trim((string)$o['ab']);
        if ($ab !== '') $out[] = ['ab'=>$ab, 'name'=>trim((string)$o['name']) ?: $ab, 'kind'=>'sub'];
    }
    return $out;
}

/**
 * What this server lets the directory read: hrmis_basic (UsersProfile), hrmis_office (the three tables behind the login procedure's Department rule,
 * PDS_PersonalInfo, Plantillia and TemPost, and a non-empty main-office list to match it against), dmts (the Tracking System accounts) and
 * override_table (dbo.PGR_DirectoryOffice, script 057). `unreadable` names the HRMIS tables that failed — object names only, never the error.
 * Each probe is one SELECT TOP (1) naming the columns the directory reads; it is made once per request ($fresh probes again, office list included).
 */
function dir_capabilities(bool $fresh = false): array {
    $cache = &dir_cache();
    if (!$fresh && isset($cache['caps'])) return $cache['caps'];
    if ($fresh) unset($cache['main']);
    $probes = ['UsersProfile'=>'SELECT TOP (1) UsersProfileId FROM dbo.UsersProfile',
               'PDS_PersonalInfo'=>'SELECT TOP (1) PersonalInfoID, UseUsersProfileID FROM dbo.PDS_PersonalInfo',
               'Plantillia'=>'SELECT TOP (1) PersonalInfoId, OfficeName FROM dbo.Plantillia',
               'TemPost'=>'SELECT TOP (1) PersonalInfoId, OfficeName FROM dbo.TemPost'];
    $unreadable = [];
    foreach ($probes as $table => $sql) { try { og_all($sql, [], 'hrmis'); } catch (Throwable) { $unreadable[] = $table; } }
    $basic = !in_array('UsersProfile', $unreadable, true);
    $office = $basic && !array_intersect(['PDS_PersonalInfo', 'Plantillia', 'TemPost'], $unreadable) && dir_main_offices() !== [];
    $dmts = false; try { dmts_all('SELECT TOP (1) id FROM users'); $dmts = true; } catch (DmtsError) {}
    $override = false; try { og_all('SELECT TOP (1) HrmisId FROM dbo.PGR_DirectoryOffice'); $override = true; } catch (Throwable) {}
    return $cache['caps'] = ['hrmis_basic'=>$basic, 'hrmis_office'=>$office, 'dmts'=>$dmts, 'override_table'=>$override, 'unreadable'=>$unreadable];
}

/**
 * The people the list offers, each id held once: the shape of script 058's `p`. A derived table `u` of the dbo.UsersProfile rows that pass wf_hrmis_people's filter (an id and a username,
 * $filter = wf_hrmis_active_filter()) with `hid` (the id, trimmed) and `n` (how many of those rows hold it). Callers keep n = 1: an id held by two active rows is nobody, as in the list
 * (the sign-in profile refuses it), and the Department of one of its rows cannot be told from the other's.
 */
function dir_hrmis_listed(string $filter): string {
    $id = 'LTRIM(RTRIM(CAST(UsersProfileId AS nvarchar(128))))';
    return '(SELECT '.WF_HRMIS_COLUMNS.", $id AS hid, COUNT(*) OVER (PARTITION BY $id) AS n FROM ".pgr_hrmis_people_source('UsersProfile', $filter !== '')." WHERE UsersProfileId IS NOT NULL AND $id<>N'' AND Username IS NOT NULL AND LTRIM(RTRIM(Username))<>N''".$filter.') u';
}

/**
 * The picker's search: active HRMIS employees whose Surname, FirstName, FullName, Username, Department or Position contains $q (og_like: % and _ are characters), each as
 * wf_hrmis_profile() gives them, in Surname, FirstName, UsersProfileId order, at most $limit; the same people as the list, so an id held by two active rows is not offered (dir_hrmis_listed).
 * An empty search or a limit below 1 finds nobody; null when HRMIS cannot be read. One SELECT on dbo.UsersProfile after wf_hrmis_active_filter()'s column check: it needs none of the §2 tables,
 * so it works whatever dir_capabilities() says about them.
 */
function dir_hrmis_search(string $q, int $limit): ?array {
    if (!function_exists('wf_hrmis_people')) require_once __DIR__.'/wf_admin.php';
    $q = trim($q); $limit = min($limit, WF_PEOPLE_MAX);
    if ($q === '' || $limit < 1) return [];
    $filter = wf_hrmis_active_filter(); if ($filter === null) return null;
    try {
        $rows = og_all('SELECT TOP ('.$limit.') '.WF_HRMIS_COLUMNS.' FROM '.dir_hrmis_listed($filter)
            .' WHERE n=1 AND (Surname LIKE ? OR FirstName LIKE ? OR FullName LIKE ? OR Username LIKE ? OR Department LIKE ? OR Position LIKE ?) ORDER BY Surname, FirstName, UsersProfileId', array_fill(0, 6, og_like($q)), 'hrmis');
    } catch (Throwable) { return null; }
    return array_values(array_filter(array_map('wf_hrmis_profile', $rows), fn($p) => $p !== null));
}

/** Every active HRMIS employee, as wf_hrmis_people() gives them (the same rows, and $truncated set the same way); null when HRMIS cannot be read. */
function dir_hrmis_all(?bool &$truncated = null): ?array {
    if (!function_exists('wf_hrmis_people')) require_once __DIR__.'/wf_admin.php';
    return wf_hrmis_people($truncated);
}

/** The rows of one HRMIS SELECT run once per 500 values (far below SQL Server's 2,100 parameters): $sql holds {in} where the (?,?,…) list goes. Never one query per person. */
function dir_hrmis_chunks(string $sql, array $values): array {
    $rows = [];
    foreach (array_chunk(array_values($values), 500) as $chunk)
        foreach (og_all(str_replace('{in}', '('.implode(',', array_fill(0, count($chunk), '?')).')', $sql), $chunk, 'hrmis') as $r) $rows[] = $r;
    return $rows;
}

/**
 * The office the HRMIS login procedure (UsersProfileLoad_AssemblyLogin1) gives each person, worked out in PHP from plain SELECTs (spec §2, with the owner's office-code amendment of
 * spec §10): [HRMIS id => ['department'=>?string, 'office_ab'=>string, 'ambiguous'=>bool]], an entry for every id asked, in the order asked. null when this server cannot read the
 * three tables (dir_capabilities()['hrmis_office'] is false) or one of the reads fails: the caller then has no HRMIS office for anybody. Only the people the list offers are worked out
 * (dir_hrmis_listed: active, an id held once): anybody else, an id held by two active rows included, gets department null, '' and not ambiguous, as script 058 counts them.
 *  - Per PDS_PersonalInfo row of the person (PersonalInfoID, linked by UseUsersProfileID), the Department is the temporary posting (TemPost.OfficeName) when the row has a TemPost row —
 *    even one with no office name — else the plantilla (Plantillia.OfficeName; a plantilla with no office name counts as none), else UsersProfile.Department. Several TemPost or
 *    Plantillia rows of one PersonalInfoID give the MIN of their office names. `department` is that text, trimmed ('' = a Department that is empty; the first in order when PDS rows disagree), null when the person has no PDS row.
 *  - The office is the main office (dir_main_offices) whose name equals the Department, trimmed and case-insensitive; when none does, the one whose code equals it the same way (a
 *    name wins over a code). `office_ab` is its code as dir_office_key gives it, '' when there is none.
 *  - Never guessed: PDS rows that resolve to different Departments, or a Department that is the name of two offices with different codes, are `ambiguous`, with `office_ab` ''.
 * Reads: one PDS_PersonalInfo (joined to the listed UsersProfile rows for their Department), one Plantillia and one TemPost query, each per 500 ids, after wf_hrmis_active_filter()'s column check.
 */
function dir_hrmis_office(array $hrmisIds): ?array {
    if (!function_exists('wf_hrmis_people')) require_once __DIR__.'/wf_admin.php';
    if (!dir_capabilities()['hrmis_office']) return null;
    $filter = wf_hrmis_active_filter(); if ($filter === null) return null;
    $ask = [];   // lower-case id => the ids asked that way
    foreach ($hrmisIds as $id) $ask[mb_strtolower(trim((string)$id))][] = (string)$id;
    $pds = [];   // lower-case HRMIS id => [trimmed, lower-case PersonalInfoID => [PersonalInfoID as read, UsersProfile.Department]] (listed people only)
    try {
        $link = 'LTRIM(RTRIM(CAST(s.UseUsersProfileID AS nvarchar(128))))';
        foreach (dir_hrmis_chunks("SELECT s.PersonalInfoID AS pid, $link AS hid, u.Department AS dept FROM dbo.PDS_PersonalInfo s JOIN ".dir_hrmis_listed($filter)." ON u.hid=$link AND u.n=1 WHERE $link IN {in}",
                array_map(fn($ids) => trim($ids[0]), $ask)) as $r)
            if ($r['pid'] !== null) $pds[mb_strtolower(trim((string)$r['hid']))][mb_strtolower(trim((string)$r['pid']))] ??= ['pid'=>$r['pid'], 'dept'=>$r['dept']];
        $pids = []; foreach ($pds as $rows) foreach ($rows as $k => $p) $pids[$k] = $p['pid'];
        $min = [];   // table => [trimmed, lower-case PersonalInfoID => the MIN of its office names (null when none has one)]; a row of the table is an entry, whatever its office
        foreach (['Plantillia', 'TemPost'] as $table) {
            $min[$table] = [];
            foreach (dir_hrmis_chunks("SELECT PersonalInfoId AS pid, MIN(OfficeName) AS office FROM dbo.$table WHERE PersonalInfoId IN {in} GROUP BY PersonalInfoId", $pids) as $r) $min[$table][mb_strtolower(trim((string)$r['pid']))] = $r['office'];
        }
    } catch (Throwable) { return null; }
    $byName = []; $byCode = [];   // office name (trimmed, upper case) => [its codes]; office codes
    foreach (dir_main_offices() as $o) {
        $ab = dir_office_key((string)$o['ab']); $name = mb_strtoupper(trim((string)$o['name']));
        if ($ab !== '' && $name !== '') { $byName[$name][$ab] = true; $byCode[$ab] = true; }
    }
    $out = [];
    foreach ($ask as $k => $ids) {
        $rec = ['department'=>null, 'office_ab'=>'', 'ambiguous'=>false];
        if (isset($pds[$k])) {
            $depts = [];   // the distinct Departments of the person's PDS rows (trimmed, upper case => text)
            foreach ($pds[$k] as $pk => $p) {
                $d = trim((string)(array_key_exists($pk, $min['TemPost']) ? $min['TemPost'][$pk] : ($min['Plantillia'][$pk] ?? $p['dept'])));
                $depts[mb_strtoupper($d)] ??= $d;
            }
            ksort($depts, SORT_STRING);
            $rec['department'] = (string)reset($depts);
            $upper = mb_strtoupper($rec['department']);
            if (count($depts) > 1 || count($byName[$upper] ?? []) > 1) $rec['ambiguous'] = true;
            elseif (isset($byName[$upper])) $rec['office_ab'] = (string)array_key_first($byName[$upper]);
            elseif (isset($byCode[$upper])) $rec['office_ab'] = $upper;
        }
        foreach ($ids as $id) $out[$id] = $rec;
    }
    return $out;
}

/** The rows of one Tracking System SELECT run once per 500 values (far below SQL Server's 2,100 parameters): $sql holds {in} where the (?,?,…) list goes. As dir_hrmis_chunks, on the DMTS connection. */
function dir_dmts_chunks(string $sql, array $values): array {
    $rows = [];
    foreach (array_chunk(array_values($values), 500) as $chunk)
        foreach (dmts_all(str_replace('{in}', '('.implode(',', array_fill(0, count($chunk), '?')).')', $sql), $chunk) as $r) $rows[] = $r;
    return $rows;
}

/**
 * The Tracking System (PGR-DMTS) account of each person and the office it routes from, found as pgr_dmts_candidate finds it, person by person: it knows nothing of two people holding one username
 * (wf_group_offices gives such a username to nobody; dir_people applies that rule, by asking for those people without their username). $people: list of
 * ['hrmis_id'=>string, 'username'=>string, 'og_user_id'=>?int] (og_user_id = the person's PGR-WORKSPACE account, null when there is none). Returns
 * [hrmis_id => ['status'=>'ok'|'none'|'ambiguous'|'unreadable', 'account_id'=>?int, 'office_ab'=>string, 'sub_office_ab'=>string, 'tracking_office'=>string]], an entry for every person asked.
 *  - An account an administrator pinned to the person's Workspace account (dbo.PGR_IdentityMap) decides alone, whatever its username; a pinned account that no longer exists is `ambiguous`.
 *  - Else the ONE account with the person's username (trimmed, any case): none is `none`; two, active or not, are `ambiguous`; so is an account pinned to another person. Never guessed.
 *  - Only `ok` has an account_id. `office_ab` is the account's own office (dir_office_key) while the account is active. `sub_office_ab` is the sub-office it is assigned to
 *    (user_sub_office_settings: has_sub_office=1 and a code that is an active sub-office), `tracking_office` that sub-office, else the main office: the office dmts_account_row routes
 *    from. An inactive account is `ok` all the same, with '' for the three offices.
 * Reads, all SELECTs and none per person: the pins (one), users (per 500 usernames and per 500 pinned accounts), user_sub_office_settings (per 500 accounts), sub_offices (one).
 * When one of them fails every person is `unreadable`: no exception, no error text.
 */
function dir_dmts_match(array $people): array {
    if (!$people) return [];
    $record = fn(string $status, ?int $id = null, string $office = '', string $sub = '', string $tracking = ''): array => ['status'=>$status, 'account_id'=>$id, 'office_ab'=>$office, 'sub_office_ab'=>$sub, 'tracking_office'=>$tracking];
    try {
        $pinOf = []; $pinnedTo = [];   // Workspace account => the Tracking System account pinned to it; Tracking System account => the Workspace account it is pinned to
        if (pgr_installed())
            foreach (og_all("SELECT OgUserId, DmtsUserId FROM dbo.PGR_IdentityMap WHERE DmtsStatus=N'pinned' AND DmtsUserId IS NOT NULL") as $r) { $pinOf[(int)$r['OgUserId']] = (int)$r['DmtsUserId']; $pinnedTo[(int)$r['DmtsUserId']] ??= (int)$r['OgUserId']; }
        $names = []; $pinned = [];   // the usernames to look for (lower case; kept as values, because PHP turns a numeric array key into an integer), and the pinned accounts to read
        foreach ($people as $p) {
            $og = (int)($p['og_user_id'] ?? 0);
            if ($og > 0 && isset($pinOf[$og])) $pinned[$pinOf[$og]] = $pinOf[$og];
            elseif (($k = mb_strtolower(trim((string)$p['username']))) !== '') $names[$k] = $k;
        }
        $byId = []; $byName = [];   // account id => row; lower-case username => its rows
        foreach (dir_dmts_chunks('SELECT id, username, office_ab, is_active FROM users WHERE LOWER(LTRIM(RTRIM(username))) IN {in}', $names) as $r) {
            $byId[(int)$r['id']] = $r; $byName[mb_strtolower(trim((string)$r['username']))][] = $r;
        }
        foreach (dir_dmts_chunks('SELECT id, username, office_ab, is_active FROM users WHERE id IN {in}', $pinned) as $r) $byId[(int)$r['id']] ??= $r;
        $found = [];   // HRMIS id => [status, the account]
        foreach ($people as $p) {
            $h = (string)$p['hrmis_id']; $og = (int)($p['og_user_id'] ?? 0);
            if ($og > 0 && isset($pinOf[$og])) { $a = $byId[$pinOf[$og]] ?? null; $found[$h] = [$a !== null ? 'ok' : 'ambiguous', $a]; continue; }
            $rows = $byName[mb_strtolower(trim((string)$p['username']))] ?? [];
            if (!$rows) $found[$h] = ['none', null];
            elseif (count($rows) > 1 || ($pinnedTo[(int)$rows[0]['id']] ?? $og) !== $og) $found[$h] = ['ambiguous', null];   // two accounts, or one that is pinned to another person
            else $found[$h] = ['ok', $rows[0]];
        }
        $active = []; $setting = []; $sub = [];   // the accounts that give an office; their sub-office settings; the active sub-office codes
        foreach ($found as [, $a]) if ($a !== null && (int)$a['is_active'] === 1) $active[(int)$a['id']] = (int)$a['id'];
        if ($active) {
            foreach (dir_dmts_chunks('SELECT user_id, has_sub_office, sub_office_ab FROM user_sub_office_settings WHERE user_id IN {in}', $active) as $r) $setting[(int)$r['user_id']] ??= $r;
            foreach (dmts_all('SELECT office_ab FROM sub_offices WHERE is_active=1') as $r) if (($k = dir_office_key((string)$r['office_ab'])) !== '') $sub[$k] = true;
        }
    } catch (DmtsError | OgError) {
        $out = []; foreach ($people as $p) $out[(string)$p['hrmis_id']] = $record('unreadable');
        return $out;
    }
    $out = [];
    foreach ($people as $p) {
        $h = (string)$p['hrmis_id']; [$status, $a] = $found[$h];
        if ($a === null || (int)$a['is_active'] !== 1) { $out[$h] = $record($status, $a === null ? null : (int)$a['id']); continue; }
        $s = $setting[(int)$a['id']] ?? null; $subAb = $s && (int)$s['has_sub_office'] === 1 ? dir_office_key((string)$s['sub_office_ab']) : '';
        if (!isset($sub[$subAb])) $subAb = '';
        $main = dir_office_key((string)$a['office_ab']);
        $out[$h] = $record($status, (int)$a['id'], $main, $subAb, $subAb !== '' ? $subAb : $main);
    }
    return $out;
}

/**
 * Run $read once per request and keep its answer (null too) under $key in dir_cache(): the whole-table reads of the person record. Call dir_forget() after a change to og_users or
 * dbo.PGR_DirectoryOffice, or the next call in the same request does not see it.
 */
function dir_once(string $key, callable $read): mixed {
    $cache = &dir_cache();
    if (!array_key_exists($key, $cache)) { $value = $read(); $cache[$key] = $value; }
    return $cache[$key];
}

/**
 * The PGR-WORKSPACE accounts (dbo.og_users), one read: ['by'=>[HRMIS id (trimmed, lower case) => ['id'=>int, 'usable'=>bool]], 'names'=>[username (trimmed, lower case) => true]]. `usable` = active and
 * allowed to sign in. Every account holds its username, linked to HRMIS or not (a sign-in with that username would be refused). The first account of an HRMIS id (lowest id) is the person's.
 * Numeric ids and usernames become integer keys in PHP: look them up, never read the keys back.
 */
function dir_accounts(): array {
    return dir_once('accounts', function (): array {
        $by = []; $names = [];
        foreach (og_all('SELECT id, hrmis_id, username, status, login_allowed FROM dbo.og_users ORDER BY id') as $r) {
            if (($u = mb_strtolower(trim((string)$r['username']))) !== '') $names[$u] = true;
            if (($h = mb_strtolower(trim((string)$r['hrmis_id']))) !== '') $by[$h] ??= ['id'=>(int)$r['id'], 'usable'=>(string)$r['status'] === 'active' && (int)$r['login_allowed'] === 1];
        }
        return ['by'=>$by, 'names'=>$names];
    });
}

/** The office each person's last PGR-WORKSPACE sign-in left (og_users.office_ab, script 048): [HRMIS id (trimmed, lower case) => office key], one read; a read that fails (script 048 not run) means no sign-in offices. */
function dir_sign_in_offices(): array {
    return dir_once('signin', function (): array {
        $out = [];
        try {
            foreach (og_all('SELECT hrmis_id, office_ab FROM dbo.og_users WHERE hrmis_id IS NOT NULL AND office_ab IS NOT NULL') as $r)
                if (($h = mb_strtolower(trim((string)$r['hrmis_id']))) !== '' && ($k = dir_office_key((string)$r['office_ab'])) !== '') $out[$h] = $k;
        } catch (Throwable) {}   // the other sources still count
        return $out;
    });
}

/**
 * The office of each person's Leave and Travel record (portal_employees, id 'U:' + HRMIS id): [HRMIS id (trimmed, lower case) => office key], one read; unreadable means none.
 * v4.6.1: read where the engine keeps the records (wf_all: PGR-WORKSPACE with the switch on, the Tracking System with it off).
 */
function dir_portal_offices(): array {
    return dir_once('portal', function (): array {
        $out = [];
        try {
            require_once __DIR__.'/wf_core.php';
            foreach (wf_all("SELECT id, office_ab FROM dbo.portal_employees WHERE id LIKE 'U:%' AND office_ab IS NOT NULL") as $r)
                if (($k = dir_office_key((string)$r['office_ab'])) !== '') $out[mb_strtolower(trim(mb_substr((string)$r['id'], 2)))] = $k;
        } catch (OgError | DmtsError) {}
        return $out;
    });
}

/** The offices Super Users set by hand (dbo.PGR_DirectoryOffice): [HRMIS id (trimmed, lower case) => office key], one read; none while the table is missing (dir_capabilities()['override_table']) or unreadable. An office is kept as set, even when it is no longer in dir_offices(). */
function dir_overrides(): array {
    return dir_once('override', function (): array {
        $out = [];
        if (!dir_capabilities()['override_table']) return $out;
        try {
            foreach (og_all('SELECT HrmisId, OfficeAb FROM dbo.PGR_DirectoryOffice') as $r)
                if (($h = mb_strtolower(trim((string)$r['HrmisId']))) !== '' && ($k = dir_office_key((string)$r['OfficeAb'])) !== '') $out[$h] = $k;
        } catch (Throwable) {}
        return $out;
    });
}

/**
 * The Super User choices that name an office which is no longer in dir_offices() (the person keeps it; the report flags it): [HRMIS id (trimmed, lower case) => true], one read. None when the office list cannot be
 * read at all (dir_offices() is empty): an outage does not make every choice stale. Numeric ids become integer keys in PHP: look them up, never read the keys back.
 */
function dir_stale_overrides(): array {
    return dir_once('stale', function (): array {
        $listed = array_flip(array_map(fn($o) => dir_office_key((string)$o['ab']), dir_offices())); $out = [];
        if ($listed) foreach (dir_overrides() as $h => $ab) if (!isset($listed[$ab])) $out[$h] = true;
        return $out;
    });
}

/** The usernames two HRMIS profiles hold, active or not (the sign-in refuses them): lower-case set, or null when HRMIS cannot be asked; one read. */
function dir_shared_usernames(): ?array {
    if (!function_exists('wf_hrmis_people')) require_once __DIR__.'/wf_admin.php';
    return dir_once('shared', 'wf_hrmis_shared_usernames');
}

/**
 * The active people the list offers whose HRMIS id is one of $ids (dir_hrmis_listed: an id held by two active rows is nobody), each as wf_hrmis_profile() gives them, in the order asked, each once; an id
 * nobody has is left out. null when HRMIS cannot be read. One SELECT per 500 ids after wf_hrmis_active_filter()'s column check, none for no ids.
 */
function dir_hrmis_by_ids(array $ids): ?array {
    if (!function_exists('wf_hrmis_people')) require_once __DIR__.'/wf_admin.php';
    $ask = [];   // lower-case id => the id as asked
    foreach ($ids as $id) if ((is_string($id) || is_int($id)) && ($id = trim((string)$id)) !== '') $ask[mb_strtolower($id)] ??= $id;
    if (!$ask) return [];
    $filter = wf_hrmis_active_filter(); if ($filter === null) return null;
    try { $rows = dir_hrmis_chunks('SELECT '.WF_HRMIS_COLUMNS.' FROM '.dir_hrmis_listed($filter).' WHERE n=1 AND hid IN {in}', $ask); } catch (Throwable) { return null; }
    $found = [];
    foreach ($rows as $r) if (($p = wf_hrmis_profile($r)) !== null) $found[mb_strtolower($p['hrmis_id'])] = $p;
    $out = [];
    foreach ($ask as $k => $id) if (isset($found[$k])) $out[] = $found[$k];
    return $out;
}

/** What the workspace knows of a profile: ['og_user_id'=>?int, 'account'=>'active'|'blocked'|'none', 'shared'=>bool (another HRMIS profile holds her username), 'create_ok'=>bool]. See dir_people for create_ok. */
function dir_account_state(array $p, array $accounts, ?array $shared): array {
    $a = $accounts['by'][mb_strtolower($p['hrmis_id'])] ?? null;
    $u = mb_strtolower(trim($p['username'])); $isShared = $u !== '' && isset($shared[$u]);
    return ['og_user_id'=>$a['id'] ?? null, 'account'=>$a === null ? 'none' : ($a['usable'] ? 'active' : 'blocked'), 'shared'=>$isShared,
        'create_ok'=>$a === null && $u !== '' && $shared !== null && !$isShared && !isset($accounts['names'][$u])];
}

/** What dir_dmts_match is asked of a person: no username when two HRMIS profiles hold hers, so only a pin can find her Tracking account (R9). $state: her dir_account_state(). */
function dir_dmts_query(array $p, array $state): array {
    return ['hrmis_id'=>$p['hrmis_id'], 'username'=>$state['shared'] ? '' : $p['username'], 'og_user_id'=>$state['og_user_id']];
}

/**
 * The Person records of $profiles (rows as wf_hrmis_profile() gives them; $fromHrmis false = HRMIS could not be read: the profiles are accounts, nothing is asked of HRMIS), in the order given. Reads, each once per
 * request or one per 500 people: og_users, the sign-in offices, the Leave and Travel records, the overrides, the shared usernames, the HRMIS office (dir_hrmis_office) and the Tracking accounts (dir_dmts_match).
 */
function dir_assemble(array $profiles, bool $fromHrmis = true): array {
    if (!$profiles) return [];
    $accounts = dir_accounts(); $shared = $fromHrmis ? dir_shared_usernames() : null;
    $state = []; $ask = [];
    foreach ($profiles as $i => $p) {
        $state[$i] = dir_account_state($p, $accounts, $shared);
        $ask[] = dir_dmts_query($p, $state[$i]);
    }
    $hrmis = $fromHrmis ? dir_hrmis_office(array_column($profiles, 'hrmis_id')) : null;
    $dmts = dir_dmts_match($ask); $override = dir_overrides(); $signIn = dir_sign_in_offices(); $portal = dir_portal_offices();
    $out = [];
    foreach ($profiles as $i => $p) {
        $h = $p['hrmis_id']; $k = mb_strtolower($h); $s = $state[$i];
        $o = $hrmis[$h] ?? ['department'=>null, 'office_ab'=>'', 'ambiguous'=>false]; $m = $dmts[$h];
        $office = ''; $source = '';
        foreach ([['override', $override[$k] ?? ''], ['hrmis', $o['office_ab']], ['signin', $signIn[$k] ?? ''], ['dmts', $m['office_ab']], ['portal', $portal[$k] ?? '']] as [$from, $ab])
            if ($ab !== '') { $office = $ab; $source = $from; break; }
        $out[] = ['hrmis_id'=>$h, 'username'=>$p['username'], 'full_name'=>$p['full_name'], 'label'=>$p['label'], 'first'=>$p['first'], 'middle'=>$p['middle'], 'last'=>$p['last'], 'position'=>$p['position'],
            'department'=>$o['department'] ?? $p['department'], 'office_ab'=>$office, 'office_source'=>$source, 'sub_office_ab'=>$m['sub_office_ab'], 'tracking_office'=>$m['tracking_office'],
            'dmts_user_id'=>$m['account_id'], 'og_user_id'=>$s['og_user_id'], 'account'=>$s['account'], 'create_ok'=>$s['create_ok'],
            'flags'=>['ambiguous'=>$o['ambiguous'], 'mismatch'=>$o['office_ab'] !== '' && $m['office_ab'] !== '' && $o['office_ab'] !== $m['office_ab'], 'no_dmts_account'=>$m['status'] !== 'ok' || $m['tracking_office'] === '']];
    }
    return $out;
}

/**
 * The people of the directory: active HRMIS employees as Person records — hrmis_id (always a string), username (internal: never send it to a browser), full_name, label, first, middle, last, position, department
 * (the Department the HRMIS login procedure resolves, UsersProfile.Department when HRMIS gives none), office_ab (main office, '' = none) and office_source ('override' | 'hrmis' | 'signin' | 'dmts' | 'portal' | ''),
 * sub_office_ab, tracking_office, dmts_user_id (?int), og_user_id (?int), account ('active' | 'blocked' = archived or sign-in off | 'none' = never signed in), create_ok and flags {ambiguous, mismatch, no_dmts_account}.
 *  - The office, first answer wins (spec §5.2): the Super User override (PGR_DirectoryOffice), the office HRMIS gives (dir_hrmis_office), the office of the last sign-in (og_users.office_ab), the active Tracking
 *    System account's office, the Leave and Travel record's office. An office is kept as set even when it is no longer in dir_offices().
 *  - flags.ambiguous: HRMIS cannot tell the office (dir_hrmis_office); flags.mismatch: the HRMIS office and the Tracking account's own office are both known and differ; flags.no_dmts_account: no Tracking System
 *    account that gives a Tracking office (none, ambiguous, unreadable or inactive).
 *  - A username that two HRMIS profiles hold finds no Tracking account (as wf_group_offices has always done): dir_people asks dir_dmts_match for her without the username, so only an administrator's pin can
 *    give her an account. When HRMIS cannot tell which usernames are shared that rule cannot be applied, and nobody may be created.
 *  - create_ok: she has no workspace account and could sign in the first time — a username that is neither empty, nor held by any og_users row, nor shared by two HRMIS profiles.
 * $opt: q (search text, og_like), ids (list of HRMIS ids: exactly these people, in the order asked; q is not used), limit (default 20 when q has two or more letters, else WF_PEOPLE_MAX; at most WF_PEOPLE_MAX).
 * Returns ['people'=>list<Person>, 'source'=>'hrmis', 'truncated'=>bool (more people than the limit)], or null when HRMIS cannot be read. Statements: one per source, and per 500 people for the HRMIS office
 * and the Tracking accounts; never one per person.
 */
function dir_people(array $opt = []): ?array {
    if (!function_exists('wf_hrmis_people')) require_once __DIR__.'/wf_admin.php';
    $q = trim((string)($opt['q'] ?? ''));
    $limit = max(0, min((int)($opt['limit'] ?? (mb_strlen($q) >= 2 ? 20 : WF_PEOPLE_MAX)), WF_PEOPLE_MAX)); $cut = false;
    if (isset($opt['ids'])) $rows = dir_hrmis_by_ids((array)$opt['ids']);
    elseif ($q !== '') $rows = dir_hrmis_search($q, $limit + 1);   // one more than the limit, to know whether there were more
    else $rows = dir_hrmis_all($cut);
    if ($rows === null) return null;
    return ['people'=>dir_assemble(array_slice($rows, 0, $limit)), 'source'=>'hrmis', 'truncated'=>$cut || count($rows) > $limit];
}

/** One person of the directory by HRMIS id; null when HRMIS holds no active employee with that id (held once) or cannot be read. */
function dir_person(string $hrmisId): ?array { return dir_people(['ids'=>[$hrmisId]])['people'][0] ?? null; }

/**
 * The active accounts the picker offers when HRMIS cannot be read: signed in (active, allowed to sign in), linked to an HRMIS id, matching $q on full name, username, department or position (the search Chats and
 * Tasks have always had), in name order, at most $limit, without $skip; as profiles for dir_assemble (the HRMIS name parts are not known: first, middle and last are empty).
 */
function dir_account_profiles(string $q, int $limit, string $skip): array {
    if ($limit < 1) return [];
    $w = "status=N'active' AND login_allowed=1 AND hrmis_id IS NOT NULL AND CAST(hrmis_id AS nvarchar(128))<>N''"; $p = [];
    if ($q !== '') { $w .= ' AND (full_name LIKE ? OR username LIKE ? OR department LIKE ? OR position LIKE ?)'; array_push($p, ...array_fill(0, 4, og_like($q))); }
    if ($skip !== '') { $w .= ' AND CAST(hrmis_id AS nvarchar(128))<>?'; $p[] = $skip; }
    return array_map(fn($r) => ['hrmis_id'=>trim((string)$r['hid']), 'username'=>trim((string)$r['username']), 'full_name'=>trim((string)$r['full_name']), 'label'=>trim((string)$r['full_name']), 'first'=>'', 'middle'=>'', 'last'=>'',
        'department'=>trim((string)$r['department']), 'position'=>trim((string)$r['position'])],
        og_all("SELECT TOP ($limit) CAST(hrmis_id AS nvarchar(128)) AS hid, username, full_name, department, position FROM dbo.og_users WHERE $w ORDER BY full_name, id", $p));
}

/**
 * The people a picker (Chats, Tasks, Users & Access Rights) offers: those who are signed in (account 'active') or could be at once (create_ok), matching $opt['q'], without $opt['exclude_hrmis_id'], at most
 * $opt['limit'] (default 20) — the people it cannot offer do not use up the limit. With no search (empty or only spaces: the boxes that open with nothing typed) only the signed-in people are offered, as they were
 * before the directory, in the same order and limit: a person an account would have to be made for is offered once the user types a search. ['people'=>list<Person>, 'source'=>'hrmis']; when HRMIS cannot be read,
 * the active og_users accounts that have an HRMIS id and match q on full name, username, department and position, 'source'=>'accounts' (what Chats and Tasks offered before the directory). The records carry the
 * username: a caller must not send it to a browser.
 */
function dir_picker(array $opt): array {
    if (!function_exists('wf_hrmis_people')) require_once __DIR__.'/wf_admin.php';
    $q = trim((string)($opt['q'] ?? '')); $limit = max(0, min((int)($opt['limit'] ?? 20), WF_PEOPLE_MAX)); $skip = trim((string)($opt['exclude_hrmis_id'] ?? ''));
    $rows = $q !== '' ? dir_hrmis_search($q, WF_PEOPLE_MAX) : dir_hrmis_all();   // a cheap read of profiles; the Tracking accounts and offices are worked out for the people kept only
    if ($rows === null) return ['people'=>dir_assemble(dir_account_profiles($q, $limit, $skip), false), 'source'=>'accounts'];
    $accounts = dir_accounts(); $shared = dir_shared_usernames(); $keep = [];
    foreach ($rows as $p) {
        if (count($keep) >= $limit) break;
        if ($skip !== '' && mb_strtolower($p['hrmis_id']) === mb_strtolower($skip)) continue;
        $s = dir_account_state($p, $accounts, $shared);
        if ($s['account'] === 'active' || ($q !== '' && $s['create_ok'])) $keep[] = $p;   // nobody is made an account by an empty box (Enter in the dock picks the first hit)
    }
    return ['people'=>dir_assemble($keep), 'source'=>'hrmis'];
}

/**
 * The one place that makes an og_users row for a person who has none: the first sign-in (og_sync_login) and dir_ensure_account both call it, so the two cannot differ. It hands the values to ws_user_insert (app/workspace_db.php),
 * which makes the id in PGR-OG's table and, with workspace_database on, the same row in the workspace. An ordinary member: active, may sign in, no Super User, no Administration; only $bootstrap (the first administrator)
 * gives role super_admin and both flags. $profile: hrmis_id, username, full_name, department, position and office_ab ('' = none). $withFlags: script 040 has been run (pgr_flag_columns()); $withOffice: script 048 has
 * (pgr_office_column()). The caller's transaction.
 */
function dir_account_insert(array $profile, bool $bootstrap, bool $withFlags, bool $withOffice): void {
    ws_user_insert([
        'hrmis_id'=>$profile['hrmis_id'], 'username'=>$profile['username'], 'full_name'=>$profile['full_name'], 'department'=>$profile['department'], 'position'=>$profile['position'],
        'role'=>$bootstrap ? 'super_admin' : 'member', 'status'=>'active', 'login_allowed'=>1,
    ] + ($withFlags ? ['is_super_user'=>$bootstrap ? 1 : 0, 'admin_access'=>$bootstrap ? 1 : 0] : []) + ($withOffice ? ['office_ab'=>(string)($profile['office_ab'] ?? '')] : []));
}

/**
 * The og_users id of a person chosen in a picker, making the account the first sign-in would make when she has none (Chats and Tasks call it only for a person with no og_user_id). Refuses
 * with og_fail, in this order: an id that is empty, longer than WF_KEY_MAX, not UTF-8 or with a control character, 422; HRMIS unreadable, 503; not exactly one active employee by that id, 422; an account that is archived
 * or may not sign in, 422; a username that another og_users row holds, 409, or that two HRMIS profiles share, 422 (and 503 when HRMIS cannot say which are shared): she could never sign in.
 * The new account is the directory's person: her name, department, position and sign-in office (office_ab = the office HRMIS gives her, '' when her office comes from anywhere else), a member with the default modules and no right. It is made inside
 * og_tx, which locks dbo.og_meta as og_sync_login does, adopts a person the older OG made (ws_adopt_user: she is copied into the workspace, og_audit account_adopted), then re-reads the row by hrmis_id and returns its id when it now exists
 * (two requests for one person make one account; an adopted person is found here), then writes it (dir_account_insert) and the og_audit row account_created ($byUserId, the person who chose her, or null). Opens its own transaction: never call it inside one. Forgets what the directory has read (dir_forget).
 */
function dir_ensure_account(string $hrmisId, ?int $byUserId = null): int {
    if (!function_exists('wf_hrmis_people')) require_once __DIR__.'/wf_admin.php';   // WF_KEY_MAX
    $archived = fn() => og_fail('This person’s PGR-WORKSPACE account is archived or may not sign in. Ask Users & Access Rights to restore it.', 422);
    $heldText = 'This person’s HRMIS username is already used by another PGR-WORKSPACE account, so they could not sign in. Resolve it in Users & Access Rights first.';
    $held = fn() => og_fail($heldText, 409);
    $unreadable = fn() => og_fail('HRMIS could not be read just now, so this person cannot be confirmed. Try again in a moment.', 503);
    $id = trim($hrmisId);
    if (!mb_check_encoding($hrmisId, 'UTF-8') || preg_match('/\p{Cc}/u', $hrmisId) === 1 || $id === '' || mb_strlen($id) > WF_KEY_MAX) og_fail('Choose the person from the list.', 422);
    $found = dir_people(['ids'=>[$id]]);
    if ($found === null) $unreadable();
    $p = $found['people'][0] ?? null;
    if ($p === null) og_fail('Choose an active employee from the list (HRMIS does not hold exactly one active employee with that id).', 422);
    if ($p['account'] === 'blocked') $archived();
    if ($p['account'] === 'active') return (int)$p['og_user_id'];
    if (!$p['create_ok']) {   // she has no account and could not sign in: the username is held, shared by two HRMIS profiles, or HRMIS cannot say (the list offers nobody without a username)
        $shared = dir_shared_usernames();
        if ($shared === null) $unreadable();
        if (isset($shared[mb_strtolower(trim($p['username']))])) og_fail('Two HRMIS profiles share this person’s username, so they could not sign in. Ask your HRMIS administrator to fix it.', 422);
        $held();
    }
    // og_users.office_ab is the office of the person's last sign-in, and a first sign-in stores only the office HRMIS gives (spec §5.7): a Super User's choice, a Tracking System account's office or a Leave and Travel
    // record's office is not stored there. Stored, it would stay as her "Last sign-in" when the choice is removed, and she would not return to HRMIS's answer (spec §5.6).
    $profile = ['hrmis_id'=>$p['hrmis_id'], 'username'=>$p['username'], 'full_name'=>$p['full_name'], 'department'=>mb_substr($p['department'], 0, 250), 'position'=>$p['position'], 'office_ab'=>$p['office_source'] === 'hrmis' ? $p['office_ab'] : ''];
    $office = !function_exists('pgr_office_column') || pgr_office_column();   // og_users.office_ab exists only after script 048; auth.php (pgr_office_column) is not loaded in every harness
    $newId = og_tx(function () use ($profile, $byUserId, $office, $archived, $held, $heldText): int {
        if (!og_one('SELECT id FROM dbo.og_meta WITH(UPDLOCK,HOLDLOCK) WHERE id=1')) og_fail('OG database setup is incomplete.', 503);   // the lock og_sync_login takes: one account decision at a time
        ws_adopt_user($profile['hrmis_id'], $profile['username'], $heldText);   // v4.6.0: a person the older OG made (in PGR-OG's table, not in the workspace yet) is copied first, and found below as "made by another request"; her username held by another person is refused with this function's own sentence
        $now = og_one('SELECT id, status, login_allowed FROM dbo.og_users WITH(UPDLOCK,HOLDLOCK) WHERE hrmis_id=?', [$profile['hrmis_id']]);
        if ($now) { if (!pgr_account_open($now)) $archived(); return (int)$now['id']; }   // another request made it first
        if (og_one('SELECT id FROM dbo.og_users WHERE username=?', [$profile['username']])) $held();   // another account took her username since the directory was read
        dir_account_insert($profile, false, pgr_flag_columns(), $office);
        $new = (int)og_one('SELECT id FROM dbo.og_users WHERE hrmis_id=?', [$profile['hrmis_id']])['id'];
        og_audit($byUserId, $new, 'account_created', null, ['method'=>'directory', 'by'=>'chosen in a picker']);
        return $new;
    });
    dir_forget();   // the directory has read og_users: the next call must see the account
    return $newId;
}

/**
 * The report rows of $people (Person records), in the order given: hrmis_id, name, position, department (the Department HRMIS resolves), dmts_office (the office of her active Tracking System account, '' when she has none that
 * gives one), office_ab and office_source (dir_people), override (the office a Super User chose, '' = none) and flags: the person's three (ambiguous, mismatch, no_dmts_account) and stale (her override names an office that
 * is no longer in dir_offices(), dir_stale_overrides). The username and the e-mail are not part of a row. One dir_dmts_match for all of them, never one per person.
 */
function dir_report_rows(array $people): array {
    if (!$people) return [];
    $accounts = dir_accounts(); $shared = dir_shared_usernames(); $ask = [];
    foreach ($people as $p) $ask[] = dir_dmts_query($p, dir_account_state($p, $accounts, $shared));
    $dmts = dir_dmts_match($ask); $override = dir_overrides(); $stale = dir_stale_overrides(); $out = [];
    foreach ($people as $p) {
        $m = $dmts[$p['hrmis_id']]; $k = mb_strtolower($p['hrmis_id']);
        $out[] = ['hrmis_id'=>$p['hrmis_id'], 'name'=>$p['full_name'], 'position'=>$p['position'], 'department'=>$p['department'], 'dmts_office'=>$m['status'] === 'ok' ? $m['office_ab'] : '',
            'office_ab'=>$p['office_ab'], 'office_source'=>$p['office_source'], 'override'=>$override[$k] ?? '', 'flags'=>$p['flags'] + ['stale'=>isset($stale[$k])]];
    }
    return $out;
}

/**
 * People without an office (Administration, for a Super User with Users & Access Rights: api.php checks): ['capabilities'=>dir_capabilities(), 'offices'=>dir_offices(), 'people'=>list<row>, 'counts'=>['none', 'ambiguous', 'mismatch', 'stale']].
 * The rows are the active HRMIS employees (dir_people) whose office is none (office_ab ''), or flags.ambiguous (HRMIS cannot tell), flags.mismatch (HRMIS and the Tracking account name different offices) or flags.stale (a Super
 * User's choice names an office that has left the list), as dir_report_rows gives them, in name order. A person is listed once and counted under each reason she has (an ambiguous person with no choice is one of 'none' and
 * one of 'ambiguous'). A person a Super User has chosen an office for keeps it, shown as `override`, and stays listed while one of those reasons holds. HRMIS unreadable is 503: an empty list would say everybody has an office.
 */
function dir_report(): array {
    $found = dir_people();
    if ($found === null) og_fail('The employee list cannot be read right now. Try again in a moment.', 503);
    $stale = dir_stale_overrides();
    $rows = dir_report_rows(array_values(array_filter($found['people'], fn($p) => $p['office_ab'] === '' || $p['flags']['ambiguous'] || $p['flags']['mismatch'] || isset($stale[mb_strtolower($p['hrmis_id'])]))));
    usort($rows, fn($a, $b) => mb_strtolower($a['name']) <=> mb_strtolower($b['name']) ?: $a['hrmis_id'] <=> $b['hrmis_id']);
    $count = fn(callable $is): int => count(array_filter($rows, $is));
    return ['capabilities'=>dir_capabilities(), 'offices'=>dir_offices(), 'people'=>$rows, 'counts'=>['none'=>$count(fn($x) => $x['office_ab'] === ''), 'ambiguous'=>$count(fn($x) => $x['flags']['ambiguous']),
        'mismatch'=>$count(fn($x) => $x['flags']['mismatch']), 'stale'=>$count(fn($x) => $x['flags']['stale'])]];
}

/**
 * A Super User's choice of office for a person (api.php checks that $actor holds Users & Access Rights): $officeAb '' removes the choice, else it is that office, kept in upper case, which must be in dir_offices(). The person must
 * be an active HRMIS employee held once (dir_people). Returns her refreshed report row (dir_report_rows), whether or not she is still in the report. Refuses with og_fail, in this order: dbo.PGR_DirectoryOffice missing (script
 * 057 not run), 503; an office that is not in the list, 422; an id that is empty, longer than WF_KEY_MAX, not UTF-8 or with a control character, or not exactly one active employee, 422; HRMIS unreadable, 503.
 * One og_tx: the dbo.PGR_DirectoryOffice row (SetBy = $actor['id']; replaced when she has one, removed for '', nothing at all when there is none to remove) and the og_audit row directory_office_set (target = her account, null
 * when she never signed in) with before = hrmis_id, name, the office she had and where from, after = hrmis_id, name and the office chosen ('' = the choice removed): both sides name her, so the row says who it is about
 * also when she has no account. Forgets what the directory has read (dir_forget). Opens its own transaction: never call it inside one.
 */
function dir_office_set(array $actor, string $hrmisId, string $officeAb): array {
    if (!function_exists('wf_hrmis_people')) require_once __DIR__.'/wf_admin.php';   // WF_KEY_MAX
    $unreadable = fn() => og_fail('HRMIS could not be read just now, so this person cannot be confirmed. Try again in a moment.', 503);
    if (!dir_capabilities()['override_table']) og_fail('Run database/057_pgr_directory_office.sql on the PGR-WORKSPACE (OG) database first.', 503);
    $office = '';
    if (trim($officeAb) !== '') {
        $office = dir_office_key($officeAb);   // DEFAULT is none: '' is no office to choose
        if ($office === '' || !in_array($office, array_map(fn($o) => dir_office_key((string)$o['ab']), dir_offices()), true)) og_fail('Choose an office from the list.', 422);
    }
    $id = trim($hrmisId);
    if (!mb_check_encoding($hrmisId, 'UTF-8') || preg_match('/\p{Cc}/u', $hrmisId) === 1 || $id === '' || mb_strlen($id) > WF_KEY_MAX) og_fail('Choose an active employee from the list.', 422);
    $found = dir_people(['ids'=>[$id]]);
    if ($found === null) $unreadable();
    $person = $found['people'][0] ?? null;
    if ($person === null) og_fail('Choose an active employee from the list.', 422);
    $key = mb_strtolower($person['hrmis_id']); $by = (int)$actor['id']; $who = ['hrmis_id'=>$person['hrmis_id'], 'name'=>$person['full_name']];   // the audit row names her: she may have no account to be its target
    $had = $who + ['office'=>$person['office_ab'], 'source'=>$person['office_source']];
    og_tx(function () use ($person, $office, $key, $by, $had, $who): void {
        $row = og_one('SELECT HrmisId FROM dbo.PGR_DirectoryOffice WITH (UPDLOCK, HOLDLOCK) WHERE LOWER(LTRIM(RTRIM(HrmisId)))=?', [$key]);   // the lock that makes two Super Users' choices for one person run one after the other
        if ($office === '') {
            if ($row === null) return;   // no choice to remove
            og_exec('DELETE FROM dbo.PGR_DirectoryOffice WHERE LOWER(LTRIM(RTRIM(HrmisId)))=?', [$key]);
        }
        elseif ($row === null) og_exec('INSERT INTO dbo.PGR_DirectoryOffice (HrmisId, OfficeAb, SetBy) VALUES (?,?,?)', [$person['hrmis_id'], $office, $by]);
        else og_exec('UPDATE dbo.PGR_DirectoryOffice SET OfficeAb=?, SetBy=?, SetAt=SYSUTCDATETIME() WHERE LOWER(LTRIM(RTRIM(HrmisId)))=?', [$office, $by, $key]);
        og_audit($by, $person['og_user_id'], 'directory_office_set', $had, $who + ['office'=>$office]);
    });
    dir_forget();   // the directory has read the overrides: the refreshed row must see the change
    $now = dir_person($person['hrmis_id']);
    if ($now === null) $unreadable();
    return dir_report_rows([$now])[0];
}
