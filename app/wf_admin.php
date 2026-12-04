<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.0.6 — who may decide Leave and Travel requests (Administration → Leave & Travel approvers) and leave balances.
 *
 * ASSIGNMENTS are data, never job titles: portal_roles (HR Manager, HR staff, PBO, Governor — primary or alternate, effective dates,
 * and the reason recorded for an alternate) and portal_heads (the Department Head of an office, separately for Leave and for Travel,
 * with an alternate for when the head is the applicant or unavailable). Changing them is a Super User function behind the
 * Administration gate AND the 'workflow' management right (og_admin). The same right gives NO authority to decide a request:
 * an administrator who is not assigned cannot act on one. An assignment is soft-deleted (kept, marked), never removed.
 * Everything is versioned (a stale form is refused) and audited with its before and after.
 *
 * v4.0.8: the forms offer lists, nothing is typed — offices (DMTS office list + MasterList.OfficeMainCat, the list address_api.php serves, + every office that has staff),
 * people (active PGR-WORKSPACE accounts linked to HRMIS) and designations (the person's own position and the positions in use).
 * v4.0.9: the people are every ACTIVE EMPLOYEE OF HRMIS (a read-only SELECT on dbo.UsersProfile, the table the sign-in profile and the Users
 * directory already read) — not only the people who have signed in to PGR-WORKSPACE. Someone who has not signed in yet can be assigned; the
 * assignment is saved against their HRMIS id ('U:'+id) and the overview says they must sign in once before they can act.
 * v4.14.0: the page lists one row per office with Leave and Travel ticks (office_save / office_remove), each office with its approvers
 * (database/074, dbo.portal_head_approvers: people who decide for the Department Head); the people lists take names from the PDS.
 */
require_once __DIR__.'/wf_flow.php';

function wf_admin_gate(array $user): string {
    og_admin($user, 'workflow');
    wf_installed();
    return 'U:'.trim((string)($user['hrmis_id'] ?? ''));
}
/** A Workspace account as a portal employee id (created when the person has none yet). Only active accounts that may sign in. */
function wf_person(int $ogUserId): array {
    $u = $ogUserId > 0 ? og_one('SELECT id, hrmis_id, username, full_name, department, position FROM dbo.og_users WHERE id=? AND status=N\'active\' AND login_allowed=1', [$ogUserId]) : null;
    if (!$u || trim((string)$u['hrmis_id']) === '') og_fail('Choose an active Workspace account that is linked to HRMIS.', 422);
    try { return wf_import_person($u); }
    catch (OgError $e) { if (!wf_is_duplicate()) throw $e; return wf_one('SELECT * FROM dbo.portal_employees WHERE id=?', ['U:'.trim((string)$u['hrmis_id'])]) ?? throw $e; }   // created a moment ago by someone else
}
function wf_admin_people(string $q): array {
    $q = trim($q); if (mb_strlen($q) < 2) return [];
    if (mb_strlen($q) > 60) og_fail('Search with fewer characters.');
    $rows = og_all('SELECT TOP (20) id, full_name, username, position, department FROM dbo.og_users WHERE status=N\'active\' AND login_allowed=1 AND hrmis_id<>N\'\' AND (full_name LIKE ? OR username LIKE ?) ORDER BY full_name', [og_like($q), og_like($q)]);
    return array_map(fn($r) => ['id'=>(int)$r['id'], 'name'=>$r['full_name'], 'username'=>$r['username'], 'position'=>$r['position'], 'department'=>$r['department']], $rows);
}
/**
 * Offices of active DMTS accounts (routing offices: the Department Head of an applicant is found by this value). Upper case, 'DEFAULT' left out.
 * v4.6.1: read from the Tracking System on purpose (dmts_all: with the workspace switch on, the engine's own connection is PGR-WORKSPACE, which has no accounts); [] when dmts_database is not set or
 * the list cannot be read (logged). Never throws.
 */
function wf_admin_offices(): array {
    if (!dmts_enabled()) return [];
    try { $rows = dmts_all("SELECT DISTINCT office_ab FROM dbo.users WHERE is_active=1 AND office_ab IS NOT NULL AND LTRIM(RTRIM(office_ab))<>'' AND UPPER(office_ab)<>'DEFAULT' ORDER BY office_ab"); }
    catch (DmtsError $e) { error_log('PGR wf_admin_offices: '.get_class($e)); return []; }
    return array_values(array_unique(array_map(fn($r) => strtoupper(trim((string)$r['office_ab'])), $rows)));
}
/** Adds one office to a CODE => name map: first a real name wins over a bare code; 'DEFAULT' (the placeholder some accounts carry) and blanks are not offices. */
function wf_office_add(array &$map, string $code, string $name = ''): void {
    $code = strtoupper(trim($code)); $name = trim($name);
    if ($code === '' || $code === 'DEFAULT' || mb_strlen($code) > 100) return;
    if (!isset($map[$code]) || ($map[$code] === $code && $name !== '')) $map[$code] = $name !== '' ? mb_substr($name, 0, 200) : $code;
}
/** The quick office list (no extra connection): DMTS's own office list, offices of active DMTS accounts, offices that already have a Department Head. Never throws. */
function wf_office_choices_fast(): array {
    $map = [];
    if (dmts_enabled()) try { foreach (dmts_all('SELECT OfficeAb, OfficeName FROM dbo.offices WHERE is_active=1') as $r) wf_office_add($map, (string)$r['OfficeAb'], (string)$r['OfficeName']); } catch (Throwable $e) { /* DMTS without its office list: the other two sources are enough */ }   // v4.6.1: the Tracking System's own list, on its own connection
    try { foreach (wf_admin_offices() as $c) wf_office_add($map, $c); } catch (Throwable $e) { /* nothing to add */ }
    try { foreach (wf_all('SELECT DISTINCT office_ab FROM dbo.portal_heads WHERE deleted=0') as $r) wf_office_add($map, (string)$r['office_ab']); } catch (Throwable $e) { /* nothing to add */ }
    return $map;
}
/** MasterList.dbo.OfficeMainCat — the office list address_api.php serves (read only; read the way Job Orders reads it: OG login, then Windows authentication). null when it cannot be read. */
function wf_masterlist_offices(): ?array {
    try {
        if (!function_exists('jo_masterlist_db') || !function_exists('jo_ext_all')) require_once __DIR__.'/joborders.php';
        $conn = jo_masterlist_db();
        if (!$conn) return null;
        return array_map(fn($r) => [(string)$r['OfficeAb'], (string)$r['OfficeName']], jo_ext_all($conn, 'SELECT OfficeAb, OfficeName FROM dbo.OfficeMainCat ORDER BY OfficeName'));
    } catch (Throwable $e) { error_log('PGR wf_masterlist_offices: '.get_class($e)); return null; }
}
/** [['code'=>'PBO', 'name'=>'Provincial Budget Office'], …] sorted by code. $withMasterList = false is the quick list only (no second database connection). */
function wf_office_options(bool $withMasterList = true, ?bool &$complete = null): array {
    $map = []; $complete = !$withMasterList ? false : true;   // $complete: the MasterList was read (the list is the full one)
    if ($withMasterList) {
        $ml = wf_masterlist_offices();
        if ($ml === null) $complete = false;
        foreach (($ml ?? []) as [$c, $n]) wf_office_add($map, $c, $n);   // the official names win
    }
    foreach (wf_office_choices_fast() as $c => $n) wf_office_add($map, (string)$c, (string)$n === (string)$c ? '' : (string)$n);   // an office code made only of digits is an int array key: always cast
    ksort($map, SORT_NATURAL | SORT_FLAG_CASE);
    $out = []; foreach ($map as $c => $n) $out[] = ['code'=>(string)$c, 'name'=>$n];
    return $out;
}
/**
 * Is this a listed office? The quick list first; the MasterList only when the code is not in it (so a normal save never waits for a second database).
 * $unverifiable is set when the answer is "no" only because the MasterList could not be read (the caller says so instead of calling the office unlisted).
 */
function wf_office_listed(string $code, ?bool &$unverifiable = null): bool {
    $unverifiable = false;
    $code = strtoupper(trim($code));
    if (isset(wf_office_choices_fast()[$code])) return true;
    $ml = wf_masterlist_offices();
    if ($ml === null) { $unverifiable = true; return false; }
    foreach ($ml as [$c]) if (strtoupper(trim($c)) === $code) return true;
    return false;
}
/**
 * A person as the forms list them: the HRMIS id, the name, "Surname, First Middle" for the list, the position (the login row's wins once the person has signed in), the office ('' when not known) and whether they
 * have an account yet. v4.5.0: the office is the one the directory gives the person ($p['office_ab'], app/people_dir.php: the Super User's choice, else HRMIS, else the last sign-in ...); a $p without one (the
 * signed-in accounts the list falls back to) or with none takes the login office of her account.
 */
function wf_person_row(array $p, ?array $acct): array {
    $o = strtoupper(trim((string)($p['office_ab'] ?? '')));
    if ($o === '' && $acct) $o = strtoupper(trim((string)($acct['office_ab'] ?? '')));
    $pos = $acct && trim((string)$acct['position']) !== '' ? trim((string)$acct['position']) : trim((string)$p['position']);
    return ['id'=>(string)$p['hrmis_id'], 'name'=>(string)$p['full_name'], 'label'=>(string)($p['label'] ?? $p['full_name']), 'position'=>$pos,
        'office'=>$o === 'DEFAULT' ? '' : $o, 'account'=>$acct !== null];
}
/** One HRMIS UsersProfile row as the person the forms offer, or null when it has no usable id, username or name (same rules as the sign-in profile, but a row is skipped instead of refused). The id is at most 78 characters: 'U:' + id must fit portal_employees.id (80). */
const WF_KEY_MAX = 78;
function wf_hrmis_profile(array $r): ?array {
    try {
        $one = fn($v, int $max) => mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)($v ?? ''))), 0, $max);
        $id = trim((string)($r['UsersProfileId'] ?? '')); $user = $one($r['Username'] ?? '', 150);
        if ($id === '' || mb_strlen($id) > WF_KEY_MAX || !mb_check_encoding($id, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $id) || $user === '') return null;   // an id that is not valid UTF-8 would break the whole list when it is sent as JSON
        // v4.14.0: rows from pgr_hrmis_people_source carry the PDS name, already "FIRST M. LAST, EXT" in FullName; the name extension goes with the first name (as on the PDS)
        $pds = array_key_exists('NameExt', $r); $ext = $one($r['NameExt'] ?? '', 20);
        $name = $pds ? $one($r['FullName'] ?? '', 250) : $one(($r['FirstName'] ?? '') . ' ' . ($r['MiddleName'] ?? '') . ' ' . ($r['Surname'] ?? ''), 250);
        if ($name === '') $name = $one($r['FullName'] ?? '', 250);
        if ($name === '') return null;
        $first = $one(($r['FirstName'] ?? '') . ($ext !== '' ? ' ' . $ext : ''), 100);
        $sur = $one($r['Surname'] ?? '', 120); $rest = $one($first . ' ' . ($r['MiddleName'] ?? ''), 120);
        return ['hrmis_id'=>$id, 'username'=>$user, 'full_name'=>$name, 'label'=>$sur !== '' && $rest !== '' ? $sur . ', ' . $rest : $name,
            'first'=>$first, 'middle'=>$one($r['MiddleName'] ?? '', 100), 'last'=>$sur !== '' ? mb_substr($sur, 0, 100) : '',
            'department'=>$one($r['Department'] ?? '', 200), 'position'=>$one($r['Position'] ?? '', 200)];
    } catch (Throwable $e) { return null; }   // text HRMIS handed over that cannot be read as UTF-8: that row is not offered
}
/**
 * The condition that keeps HRMIS's inactive employees out: ' AND ISNULL(is_active, 1)=1' when dbo.UsersProfile has that column (the column the birthday list
 * and the DMTS payee lookup already read), '' when it has none, null when HRMIS cannot be read. Only a genuinely missing column ever lifts the filter —
 * a failed query never does (a timeout must not make retired employees appear).
 */
function wf_hrmis_active_filter(): ?string {
    try { $r = og_one("SELECT COL_LENGTH(N'dbo.UsersProfile', N'is_active') AS c", [], 'hrmis'); }
    catch (Throwable $e) { error_log('PGR wf_hrmis_active_filter: ' . get_class($e)); return null; }
    return $r !== null && $r['c'] !== null ? ' AND ISNULL(is_active, 1)=1' : '';
}
const WF_PEOPLE_MAX = 5000;
const WF_HRMIS_COLUMNS = 'UsersProfileId, Username, FirstName, MiddleName, Surname, NameExt, FullName, Department, Position';   // v4.14.0: read from pgr_hrmis_people_source (names from the PDS)
/**
 * Active employees of HRMIS: [{hrmis_id, username, full_name, label, first, middle, last, department, position}] in surname order — a read-only SELECT on dbo.UsersProfile
 * (the table the sign-in profile and the Users directory read). null when HRMIS cannot be read. $truncated is set when there were more than WF_PEOPLE_MAX rows (the list
 * is then cut, not refused). An id that appears twice is not offered (the sign-in profile refuses it too).
 */
function wf_hrmis_people(?bool &$truncated = null): ?array {
    $truncated = false;
    $filter = wf_hrmis_active_filter(); if ($filter === null) return null;
    try {
        if (!function_exists('pgr_hrmis_people_source')) require_once __DIR__.'/people_dir.php';
        $rows = og_all('SELECT TOP (' . (WF_PEOPLE_MAX + 1) . ') ' . WF_HRMIS_COLUMNS . ' FROM ' . pgr_hrmis_people_source('UsersProfile', $filter !== '')
            . " WHERE UsersProfileId IS NOT NULL AND LTRIM(RTRIM(CAST(UsersProfileId AS nvarchar(128))))<>N'' AND Username IS NOT NULL AND LTRIM(RTRIM(Username))<>N''" . $filter
            . ' ORDER BY Surname, FirstName, UsersProfileId', [], 'hrmis');
    } catch (Throwable $e) { error_log('PGR wf_hrmis_people: ' . get_class($e)); return null; }
    if (count($rows) > WF_PEOPLE_MAX) { $truncated = true; $rows = array_slice($rows, 0, WF_PEOPLE_MAX); }
    $out = []; $count = [];
    foreach ($rows as $r) { $p = wf_hrmis_profile($r); if ($p === null) continue; $k = strtolower($p['hrmis_id']); $count[$k] = ($count[$k] ?? 0) + 1; $out[] = $p; }
    return array_values(array_filter($out, fn($p) => $count[strtolower($p['hrmis_id'])] === 1));
}
/** Portal employee records switched off for Leave and Travel (they cannot act): ids 'U:…'. */
function wf_portal_inactive_ids(): array {
    try { return array_flip(array_map('strval', array_column(wf_all('SELECT id FROM dbo.portal_employees WHERE is_active=0'), 'id'))); }
    catch (Throwable $e) { error_log('PGR wf_portal_inactive_ids: ' . get_class($e)); return []; }
}
/** Usernames held by Leave and Travel records: [lower(username) => employee id]. */
function wf_portal_usernames(): array {
    try { $o = []; foreach (wf_all('SELECT id, username FROM dbo.portal_employees WHERE username IS NOT NULL') as $r) { $u = strtolower(trim((string)$r['username'])); if ($u !== '' && !isset($o[$u])) $o[$u] = (string)$r['id']; } return $o; }
    catch (Throwable $e) { error_log('PGR wf_portal_usernames: ' . get_class($e)); return []; }
}
/** Does another Leave and Travel record (not $selfId) hold this username? */
function wf_username_clash(string $username, string $selfId): bool {
    $r = wf_one('SELECT TOP (1) id FROM dbo.portal_employees WHERE username=? AND id<>?', [mb_substr($username, 0, 150), $selfId]);
    return $r !== null;
}
/** Usernames that more than one HRMIS profile holds, active or not (the sign-in refuses such a username): lower-case set, or null when HRMIS cannot be asked. */
function wf_hrmis_shared_usernames(): ?array {
    try { $o = []; foreach (og_all('SELECT Username FROM dbo.UsersProfile WHERE Username IS NOT NULL AND LTRIM(RTRIM(Username))<>N\'\' GROUP BY Username HAVING COUNT(*)>1', [], 'hrmis') as $r) $o[strtolower(trim((string)$r['Username']))] = true; return $o; }
    catch (Throwable $e) { error_log('PGR wf_hrmis_shared_usernames: ' . get_class($e)); return null; }
}
/**
 * Everyone who can be chosen in the forms: {people, source, complete, hidden}. source 'hrmis' = every active employee of HRMIS (id = HRMIS id), each with account=true when they
 * have signed in to PGR-WORKSPACE and account=false when they have not yet — they can still be assigned and act after their first sign-in. office and the department that tells two alike apart are
 * the directory's (dir_people, v4.5.0); the signed-in accounts of the fallback have their own login office and department.
 * Left out (counted in hidden): a person whose Workspace account is archived or may not sign in, whose Leave and Travel access is switched off, whose HRMIS username is already
 * used by another Workspace account or shared by another HRMIS profile (they could never sign in). When HRMIS cannot be read the list falls back to source 'accounts'
 * (active Workspace accounts linked to HRMIS) and says so; complete=false when that fallback or a cut list is shown.
 * $directory false is for a search that runs on every keystroke and shows no office (wf_credit_people): the HRMIS profiles are read as before v4.5.0, one SELECT, with no HRMIS office
 * and no Tracking System account worked out for anybody — those cost statements per 500 employees — so an office is the signed-in account's own, as it was before the directory.
 */
function wf_people_choices(bool $directory = true): array {
    $ofc = !function_exists('pgr_office_column') || pgr_office_column();
    $accounts = og_all('SELECT id, hrmis_id, username, full_name, position, department, status, login_allowed, ' . ($ofc ? 'office_ab' : "N'' AS office_ab") . ' FROM dbo.og_users ORDER BY full_name, id');
    $byHr = []; $nameOwner = [];
    foreach ($accounts as $a) {
        $k = strtolower(trim((string)$a['hrmis_id'])); if ($k !== '' && !isset($byHr[$k])) $byHr[$k] = $a;
        $u = strtolower(trim((string)$a['username'])); if ($u !== '' && !isset($nameOwner[$u])) $nameOwner[$u] = $k;
    }
    $usable = fn(array $a): bool => (string)$a['status'] === 'active' && (int)$a['login_allowed'] === 1;
    $off = wf_portal_inactive_ids();
    if ($directory) {
        if (!function_exists('dir_people')) require_once __DIR__.'/people_dir.php';
        $dir = dir_people(['limit'=>WF_PEOPLE_MAX]); $hr = $dir['people'] ?? null; $trunc = $dir['truncated'] ?? false;   // v4.5.0: every active employee with the office and department the directory works out (null = HRMIS cannot be read)
    } else { $trunc = false; $hr = wf_hrmis_people($trunc); }   // the profiles alone (null = HRMIS cannot be read)
    if ($hr === null) {
        $rows = []; $dept = [];
        foreach ($accounts as $a) {
            $hid = trim((string)$a['hrmis_id']); if ($hid === '' || !$usable($a) || isset($off['U:' . $hid])) continue;
            $rows[] = wf_person_row(['hrmis_id'=>$hid, 'full_name'=>(string)$a['full_name'], 'position'=>(string)$a['position']], $a); $dept[] = (string)$a['department'];
        }
        return ['people'=>wf_people_tell_apart($rows, $dept), 'source'=>'accounts', 'complete'=>false, 'hidden'=>0];
    }
    $shared = wf_hrmis_shared_usernames();
    if ($shared === null) { $shared = []; $uCount = []; foreach ($hr as $p) { $u = strtolower($p['username']); $uCount[$u] = ($uCount[$u] ?? 0) + 1; } foreach ($uCount as $u => $n) if ($n > 1) $shared[$u] = true; }   // the best that can be told from the active profiles alone
    $held = wf_portal_usernames();
    $rows = []; $dept = []; $hidden = 0;
    foreach ($hr as $p) {
        $a = $byHr[strtolower($p['hrmis_id'])] ?? null;
        if (($a !== null && !$usable($a)) || isset($off['U:' . $p['hrmis_id']])) { $hidden++; continue; }
        $u = strtolower($p['username']);
        if (isset($shared[$u]) || ($a === null && isset($nameOwner[$u]) && $nameOwner[$u] !== strtolower($p['hrmis_id'])) || (isset($held[$u]) && $held[$u] !== 'U:' . $p['hrmis_id'])) { $hidden++; continue; }   // could never sign in, or never act in Leave and Travel
        $rows[] = wf_person_row($p, $a); $dept[] = $p['department'];
    }
    return ['people'=>wf_people_tell_apart($rows, $dept), 'source'=>'hrmis', 'complete'=>!$trunc, 'hidden'=>$hidden];
}
/** Two people who would read exactly alike in the list ("Cruz, Juan — Clerk") get their department added to the label, and their HRMIS id when even that is not enough. */
function wf_people_tell_apart(array $rows, array $dept): array {
    $key = fn(array $r): string => mb_strtolower($r['label'] . '|' . $r['position']);
    $n = []; foreach ($rows as $r) $n[$key($r)] = ($n[$key($r)] ?? 0) + 1;
    foreach ($rows as $i => $r) if ($n[$key($r)] > 1) { $d = trim((string)($dept[$i] ?? '')); if ($d !== '') $rows[$i]['label'] = $r['label'] . ' (' . mb_substr($d, 0, 60) . ')'; }
    $n = []; foreach ($rows as $r) $n[$key($r)] = ($n[$key($r)] ?? 0) + 1;
    foreach ($rows as $i => $r) if ($n[$key($r)] > 1) $rows[$i]['label'] = $r['label'] . ' [' . $r['id'] . ']';
    return $rows;
}
/** The list only (see wf_people_choices). */
function wf_people_options(): array { return wf_people_choices()['people']; }
/**
 * Step 1 of choosing a person by HRMIS id — reads only, so it can run before a transaction is opened: checks who this is and returns the plan
 * ['id'=>'U:…', 'row'=>existing portal record|null, 'make'=>fields for a new record|null]. Refused (422/503) when HRMIS does not hold exactly one ACTIVE employee with that id
 * (when HRMIS can be read), when the Workspace account may not sign in, when the Leave and Travel record is switched off, or when the HRMIS username could never sign in.
 * HRMIS being unreadable only stops people who have no usable Workspace account yet (those who have one are taken from it).
 */
function wf_person_plan(string $key): array {
    $key = trim($key);
    if ($key === '' || mb_strlen($key) > WF_KEY_MAX || !mb_check_encoding($key, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $key)) og_fail('Choose the person from the list.', 422);
    $emp = wf_one('SELECT * FROM dbo.portal_employees WHERE id=?', ['U:' . $key]);
    if ($emp && (int)$emp['is_active'] !== 1) og_fail('This person’s Leave and Travel access is switched off. Choose someone else.', 422);
    $acct = og_one('SELECT id, hrmis_id, username, full_name, department, position, status, login_allowed FROM dbo.og_users WHERE hrmis_id=?', [$key]);
    if ($acct && ((string)$acct['status'] !== 'active' || (int)$acct['login_allowed'] !== 1)) og_fail('This person’s PGR-WORKSPACE account is archived or may not sign in. Choose someone else or ask Users & Access Rights to restore it.', 422);
    $filter = wf_hrmis_active_filter(); $rows = null;
    if ($filter !== null) {
        if (!function_exists('pgr_hrmis_people_source')) require_once __DIR__.'/people_dir.php';
        try { $rows = og_all('SELECT TOP(2) ' . WF_HRMIS_COLUMNS . ' FROM ' . pgr_hrmis_people_source('UsersProfile', $filter !== '') . ' WHERE CAST(UsersProfileId AS nvarchar(128))=?' . $filter, [$key], 'hrmis'); }
        catch (Throwable $e) { error_log('PGR wf_person_plan: ' . get_class($e)); }
    }
    if ($rows === null) {   // HRMIS cannot be read: only a person who already has a usable account (or record) can be taken without it
        if (!$acct && !$emp) og_fail('HRMIS could not be read just now, so this person cannot be confirmed. Try again in a moment.', 503);
        if ($emp) return ['id'=>'U:' . $key, 'row'=>$emp, 'make'=>null];
        return ['id'=>'U:' . $key, 'row'=>null, 'make'=>['hrmis_id'=>trim((string)$acct['hrmis_id']), 'username'=>(string)$acct['username'], 'full_name'=>(string)$acct['full_name'], 'department'=>(string)$acct['department'], 'position'=>(string)$acct['position']] + ['_parts'=>wf_name_parts($acct)]];
    }
    if (count($rows) !== 1) og_fail('Choose an active employee from the list (HRMIS does not hold exactly one active employee with that id).', 422);
    $p = wf_hrmis_profile($rows[0]) ?? og_fail('This HRMIS profile has no usable name or username. Choose someone else.', 422);
    if ($p['hrmis_id'] !== $key) og_fail('Choose the person from the list.', 422);   // the id must be spelled the way HRMIS holds it
    // Leave and Travel refuse a person whose HRMIS username is held by another Leave and Travel record (wf_actor, on every call): assigning them would never work
    if (wf_username_clash($p['username'], 'U:' . $key)) og_fail('Another Leave and Travel record already uses this person’s HRMIS username, so they could not file or decide requests. Resolve it first (Users & Access Rights).', 422);
    if ($emp) return ['id'=>'U:' . $key, 'row'=>$emp, 'make'=>null];
    // the person could not sign in with a username that another Workspace account already holds, or that two HRMIS profiles share (sign-in refuses both)
    if (!$acct) {
        if (og_one('SELECT TOP (1) id FROM dbo.og_users WHERE username=? AND hrmis_id<>?', [$p['username'], $key])) og_fail('This person’s HRMIS username is already used by another PGR-WORKSPACE account, so they could not sign in. Resolve it in Users & Access Rights first.', 422);
        $dup = og_one('SELECT COUNT(*) AS n FROM dbo.UsersProfile WHERE Username=?', [$p['username']], 'hrmis');
        if ($dup && (int)$dup['n'] > 1) og_fail('Two HRMIS profiles share this person’s username, so they could not sign in. Ask your HRMIS administrator to fix it.', 422);
    }
    return ['id'=>'U:' . $key, 'row'=>null, 'make'=>['hrmis_id'=>$p['hrmis_id'], 'username'=>$p['username'], 'full_name'=>$p['full_name'], 'department'=>$p['department'], 'position'=>$p['position'],
        '_parts'=>['first'=>$p['first'], 'middle'=>$p['middle'], 'last'=>$p['last']]]];
}
/** Step 2 (inside the transaction): the portal record of a planned person, read again now (switched off meanwhile = refused) and created from the plan when it does not exist yet. */
function wf_person_commit(array $plan): array {
    $row = wf_one('SELECT * FROM dbo.portal_employees WHERE id=?', [$plan['id']]);
    if (!$row && !empty($plan['make'])) {
        try { $row = wf_import_person($plan['make']); }
        catch (OgError $e) { if (!wf_is_duplicate()) throw $e; $row = wf_one('SELECT * FROM dbo.portal_employees WHERE id=?', [$plan['id']]) ?? throw $e; }   // created a moment ago by someone else
    }
    if (!$row) og_fail('This person’s Leave and Travel record changed while you were choosing. Choose again.', 409);
    if ((int)$row['is_active'] !== 1) og_fail('This person’s Leave and Travel access is switched off. Choose someone else.', 422);
    return $row;
}
/** Both steps at once (for callers that are already inside a transaction, and the tests). */
function wf_person_key(string $key): array { return wf_person_commit(wf_person_plan($key)); }
/** Reads only: what a form field chose — the HRMIS id (person_key / alternate_person_key). null = nobody chosen. */
function wf_chosen_plan(array $d, string $keyField, string $idField, ?string $current = null): ?array {
    $k = $d[$keyField] ?? null;
    if (is_string($k) || is_int($k)) { if (trim((string)$k) !== '') { $k = trim((string)$k); return $current !== null && 'U:' . $k === $current ? ['same'=>$current] : wf_person_plan($k); } }
    elseif ($k !== null) og_fail('Choose the person from the list.', 422);   // any other type (true, a list, a number with decimals) is not an id
    // v4.0.8's page sent a PGR-WORKSPACE account number in $idField; v4.0.9 sends HRMIS ids. A page left open across the update must not have an HRMIS id read as an account number (a different person): refuse and ask for a reload.
    if (!empty($d[$idField])) og_fail('This page is out of date. Reload it (Ctrl+F5) and try again.', 409);
    return null;
}
/**
 * Inside the transaction: the employee id of a chosen plan (see wf_chosen_plan). A plan that says "the person this assignment already has" (editing an assignment without
 * changing the person — so a person who has left HRMIS since can still have the assignment ended or its dates changed) is checked against what the locked record holds now.
 */
function wf_chosen_commit(?array $plan, ?string $currentNow = null): ?string {
    if ($plan === null) return null;
    if (isset($plan['same'])) { if ($currentNow !== $plan['same']) og_fail('This assignment was changed by someone else. Close the form and open it again.', 409); return $plan['same']; }
    return (string)wf_person_commit($plan)['id'];
}
/** Designations offered: a few fixed ones for these assignments, and every position in use among the accounts (the form also puts the chosen person's own position first). */
const WF_DESIGNATION_STANDARD = ['Department Head', 'Acting Department Head', 'Officer-in-Charge', 'Provincial Governor', 'Provincial Budget Officer', 'HR Manager', 'Human Resource Management Officer'];
function wf_designation_options(): array {
    $rows = og_all('SELECT LTRIM(RTRIM(position)) AS p, COUNT(*) AS n FROM dbo.og_users WHERE status=N\'active\' AND login_allowed=1 AND position IS NOT NULL AND LTRIM(RTRIM(position))<>N\'\' GROUP BY LTRIM(RTRIM(position)) ORDER BY LTRIM(RTRIM(position))');
    $used = []; foreach ($rows as $r) { $p = trim((string)$r['p']); if ($p !== '' && mb_strlen($p) <= 200 && strcasecmp($p, 'User') !== 0) $used[$p] = true; }
    return ['standard'=>WF_DESIGNATION_STANDARD, 'positions'=>array_map('strval', array_keys($used))];
}
/** Why an assignment is (not) in force today: in_effect · off (switched off) · ended · scheduled (starts later) · person_inactive (the person's account is not active). The page explains it and offers the way out. */
function wf_assignment_state(array $r): string {
    $t = wf_today();
    if ((int)($r['is_active'] ?? 1) !== 1) return 'off';
    if (!empty($r['effective_to']) && substr((string)$r['effective_to'], 0, 10) < $t) return 'ended';
    if (!empty($r['effective_from']) && substr((string)$r['effective_from'], 0, 10) > $t) return 'scheduled';
    if (isset($r['emp_active']) && (int)$r['emp_active'] !== 1) return 'person_inactive';
    return 'in_effect';
}
function wf_in_effect(array $r): bool {
    $t = wf_today();
    return (int)($r['is_active'] ?? 1) === 1 && (empty($r['effective_from']) || substr((string)$r['effective_from'], 0, 10) <= $t) && (empty($r['effective_to']) || substr((string)$r['effective_to'], 0, 10) >= $t);
}

const WF_NO_ACCOUNT = 'has no PGR-WORKSPACE account';
/** Why an assigned approver could not act today in PGR-WORKSPACE ('' = nothing in the way): no account, archived or sign-in off, or the Leave / Travel module turned off for them. */
function wf_account_problem(string $employeeId, array $kinds): string {
    if (strncmp($employeeId, 'U:', 2) !== 0) return '';   // a record from the old portal: nothing to compare until the person signs in
    $hid = substr($employeeId, 2);
    try { $u = og_one('SELECT * FROM dbo.og_users WHERE hrmis_id=?', [$hid]) ?? false; }
    catch (Throwable $e) { error_log('PGR wf_account_problem: '.$e->getMessage()); return ''; }   // an informational check: never stops the page
    if ($u === false) return WF_NO_ACCOUNT;
    if ((string)$u['status'] !== 'active' || !(int)$u['login_allowed']) return 'cannot sign in to PGR-WORKSPACE (account inactive or archived)';
    foreach ($kinds as $k) if (!pgr_module_allowed($u, $k)) return 'has '.(PGR_MODULES[$k]['label'] ?? $k).' turned off';
    return '';
}
/** Everything the approver administration page shows: assignments, what is missing, and requests that have nobody to act on them. */
function wf_admin_overview(array $user): array {
    wf_admin_gate($user);
    $roles = array_map(fn($r) => ['id'=>(int)$r['id'], 'role'=>$r['role'], 'employee_id'=>$r['employee_id'], 'name'=>$r['full_name'], 'position'=>$r['position'], 'office'=>$r['office_ab'], 'holder'=>$r['holder'], 'designation'=>$r['designation'],
        'active'=>(int)$r['is_active'] === 1, 'from'=>$r['effective_from'] ? substr((string)$r['effective_from'], 0, 10) : null, 'to'=>$r['effective_to'] ? substr((string)$r['effective_to'], 0, 10) : null, 'reason'=>$r['reason'], 'source'=>$r['source'],
        'version'=>(int)$r['version'], 'in_effect'=>wf_in_effect($r) && (int)$r['emp_active'] === 1, 'person_active'=>(int)$r['emp_active'] === 1, 'state'=>wf_assignment_state($r)],
        wf_all('SELECT r.*, e.full_name, e.position, e.office_ab, e.is_active AS emp_active FROM dbo.portal_roles r JOIN dbo.portal_employees e ON e.id=r.employee_id WHERE r.deleted=0 ORDER BY r.role, CASE r.holder WHEN \'primary\' THEN 0 ELSE 1 END, e.full_name'));
    $heads = array_map(fn($h) => ['id'=>(int)$h['id'], 'office'=>$h['office_ab'], 'kind'=>$h['kind'], 'employee_id'=>$h['employee_id'], 'name'=>$h['full_name'], 'alternate_id'=>$h['alternate_id'], 'alternate'=>$h['alt_name'], 'designation'=>$h['designation'],
        'active'=>(int)$h['is_active'] === 1, 'from'=>$h['effective_from'] ? substr((string)$h['effective_from'], 0, 10) : null, 'to'=>$h['effective_to'] ? substr((string)$h['effective_to'], 0, 10) : null, 'version'=>(int)$h['version'],
        'in_effect'=>wf_in_effect($h) && (int)$h['emp_active'] === 1, 'person_active'=>(int)$h['emp_active'] === 1, 'state'=>wf_assignment_state($h)],
        wf_all('SELECT h.*, e.full_name, e.is_active AS emp_active, a.full_name AS alt_name FROM dbo.portal_heads h JOIN dbo.portal_employees e ON e.id=h.employee_id LEFT JOIN dbo.portal_employees a ON a.id=h.alternate_id WHERE h.deleted=0 ORDER BY h.office_ab, h.kind'));
    // the forms pick people by HRMIS id: 'U:123' is the person with HRMIS id 123
    $keyOf = fn($e) => is_string($e) && strncmp($e, 'U:', 2) === 0 && strlen($e) > 2 ? substr($e, 2) : null;
    foreach ($roles as &$r) $r['person_key'] = $keyOf($r['employee_id']);
    unset($r);
    foreach ($heads as &$h) { $h['person_key'] = $keyOf($h['employee_id']); $h['alternate_person_key'] = !empty($h['alternate_id']) ? $keyOf($h['alternate_id']) : null; }
    unset($h);
    $issues = [];
    foreach (['hr_manager', 'pbo', 'governor'] as $role) if (!wf_role_rows($role)) $issues[] = ['level'=>'blocking', 'text'=>'No '.WF_ROLES[$role].' is assigned: '.($role === 'pbo' ? 'travel requests' : ($role === 'hr_manager' ? 'leave requests' : 'leave and travel requests')).' cannot be submitted.', 'action'=>'role', 'role'=>$role];
    if (!wf_role_rows('hr_staff') && !wf_role_rows('hr_manager')) $issues[] = ['level'=>'warning', 'text'=>'Nobody can enter leave balances: assign the HR Manager or HR staff.', 'action'=>'role', 'role'=>'hr_staff'];
    $headOf = []; foreach ($heads as $h) if ($h['in_effect']) $headOf[$h['kind']][strtoupper($h['office'])] = true;
    foreach (wf_admin_offices() as $o) foreach (['leave'=>'Leave', 'travel'=>'Travel'] as $k => $label)
        if (empty($headOf[$k][$o])) $issues[] = ['level'=>'warning', 'text'=>'Office '.$o.' has no Department Head for '.$label.': its employees cannot submit '.strtolower($label).' requests.', 'action'=>'head', 'office'=>$o, 'kind'=>$k];
    foreach ($heads as $h) if (!$h['person_active'] && empty($h['alternate_id'])) $issues[] = ['level'=>'blocking', 'text'=>'The Department Head of '.$h['office'].' ('.$h['kind'].') is inactive and has no alternate.'];
    // an approver who cannot sign in to PGR-WORKSPACE (archived, sign-in off) or has Leave / Travel switched off could be assigned yet never act: say so here
    $kindsOfRole = ['hr_staff'=>['leave'], 'hr_manager'=>['leave'], 'pbo'=>['travel'], 'governor'=>['leave', 'travel']]; $seen = [];
    $people = [];
    foreach ($roles as $r) if ($r['in_effect']) $people[] = [$r['employee_id'], $r['name'], $kindsOfRole[$r['role']] ?? ['leave', 'travel'], WF_ROLES[$r['role']] ?? $r['role']];
    $approvers = wf_admin_approvers();   // v4.14.0
    foreach ($approvers as $a) if ($a['active']) { $k = array_keys(array_filter(['leave'=>$a['leave'], 'travel'=>$a['travel']])); if ($k) $people[] = [$a['employee_id'], $a['name'], $k, 'approver for the Department Head of '.$a['office']]; }
    foreach ($heads as $h) if ($h['in_effect']) {
        $people[] = [$h['employee_id'], $h['name'], [$h['kind']], 'Department Head of '.$h['office']];
        if (!empty($h['alternate_id'])) $people[] = [$h['alternate_id'], $h['alternate'], [$h['kind']], 'alternate Department Head of '.$h['office']];
    }
    $memo = [];   // one lookup per person and set of modules
    foreach ($people as [$empId, $name, $kinds, $label]) {
        $why = $memo[$empId.'|'.implode(',', $kinds)] ??= wf_account_problem((string)$empId, $kinds);
        if ($why !== '' && !isset($seen[$empId.'|'.$label])) {
            $seen[$empId.'|'.$label] = 1;
            if ($why === WF_NO_ACCOUNT) $issues[] = ['level'=>'warning', 'text'=>(string)$name.' ('.$label.') has not signed in to PGR-WORKSPACE yet: the assignment is saved and takes effect when they sign in for the first time (that creates their account). They are not notified before then — ask them to sign in once. Until then requests waiting for this person cannot be acted on.'];
            else $issues[] = ['level'=>'blocking', 'text'=>(string)$name.' ('.$label.') '.$why.': requests waiting for this person cannot be acted on until Users & Access Rights is fixed.'];
        }
    }
    return ['roles'=>$roles, 'heads'=>$heads, 'issues'=>$issues, 'offices'=>wf_office_options(false), 'stuck'=>wf_admin_stuck(), 'role_labels'=>WF_ROLES,
        'approvers'=>$approvers, 'office_rows'=>wf_admin_office_rows($heads, $approvers, $roles), 'approvers_ready'=>wf_approvers_ready()];   // v4.14.0   // offices: the quick list; the page asks for the full one (action=offices) without waiting
}
/** In-flight requests whose present step has nobody who may act (the assignment was removed or expired after they were filed). */
function wf_admin_stuck(): array {
    $out = [];
    foreach (wf_all("SELECT TOP (200) r.id, r.kind, r.employee_id, r.office_ab, r.status, r.stage, r.created_at, r.updated_at, r.payload, e.full_name AS applicant FROM dbo.portal_requests r JOIN dbo.portal_employees e ON e.id=r.employee_id
        WHERE r.flow_version=2 AND r.status IN ('submitted','pending_approval','cancel_pending') ORDER BY r.updated_at") as $r) {
        $stage = $r['status'] === 'cancel_pending' ? 'governor' : (string)$r['stage'];
        if ($stage === '' || wf_stage_people($r, $stage)) continue;
        [$sa, $sf] = wf_applicant_parts(wf_decode((string)$r['payload']));   // v4.14.1
        $out[] = ['id'=>(int)$r['id'], 'kind'=>$r['kind'], 'ref'=>wf_ref($r), 'applicant'=>$sf !== null ? (string)($sa['full_name'] ?? $r['applicant']) : $r['applicant'], 'office'=>$r['office_ab'], 'step'=>WF_STAGE_LABEL[$stage] ?? $stage, 'since'=>$r['updated_at']];
        if (count($out) >= 50) break;
    }
    return $out;
}
/** Re-points a stuck request at the approver who is assigned now and tells them. No decision is made and nothing is approved. */
function wf_admin_refresh(array $user, int $requestId): array {
    $adminId = wf_admin_gate($user);
    return wf_tx(function () use ($user, $adminId, $requestId) {
        $r = wf_request($requestId, true);
        if ((int)$r['flow_version'] !== 2 || !in_array((string)$r['status'], ['submitted', 'pending_approval', 'cancel_pending'], true)) og_fail('This request is not waiting for an approver.', 409);
        $stage = $r['status'] === 'cancel_pending' ? 'governor' : (string)$r['stage'];
        $people = wf_stage_people($r, $stage);
        if (!$people) og_fail('There is still nobody assigned for this step. Assign the '.(WF_STAGE_LABEL[$stage] ?? 'approver').' first.', 409);
        if ($stage === 'head') wf_exec('UPDATE dbo.portal_requests SET head_id=?, version=version+1, updated_at=SYSUTCDATETIME() WHERE id=?', [wf_head_id_for($r, 'head'), $requestId]);
        wf_audit($adminId, 'request', (string)$requestId, 'reassign', null, ['stage'=>$stage, 'notified'=>count($people)]);
        wf_notify((string)$r['kind'], wf_event((string)$r['kind'], true), $people, $requestId, (int)$r['revision'], 'wfr:'.$r['kind'].':'.$requestId.':'.bin2hex(random_bytes(4)), (int)($user['id'] ?? 0) ?: null);
        return ['stage'=>$stage, 'notified'=>count($people)];
    });
}

/* ------------------------------------------------------------------------------------------------ writing assignments */
function wf_dates(array $d): array {
    $from = ($d['from'] ?? '') === '' ? null : wf_date($d['from'], 'start date'); $to = ($d['to'] ?? '') === '' ? null : wf_date($d['to'], 'end date');
    if ($from !== null && $to !== null && $to < $from) og_fail('The end date must be on or after the start date.');
    return [$from, $to];
}
function wf_admin_role_save(array $user, array $d): array {
    $adminId = wf_admin_gate($user);
    // what needs no database first (v4.0.9: the person is checked against HRMIS BEFORE the transaction opens, so a slow HRMIS never holds a lock on the approver tables)
    $role = wf_text($d, 'role', 20, true, 'the role'); if (!isset(WF_ROLES[$role])) og_fail('Choose a listed role.');
    $holder = wf_text($d, 'holder', 10, false) ?: 'primary'; if (!in_array($holder, ['primary', 'alternate'], true)) og_fail('Choose primary or alternate.');
    [$from, $to] = wf_dates($d);
    $designation = wf_text($d, 'designation', 200); $reason = wf_text($d, 'reason', 300, $holder === 'alternate', 'the reason for this alternate (the delegation record)');
    $active = !array_key_exists('active', $d) || wf_flag($d, 'active');
    $id = (int)($d['id'] ?? 0);
    $plan = $id > 0 ? null : (wf_chosen_plan($d, 'person_key', 'person') ?? og_fail('Choose the person from the list.', 422));   // an existing assignment keeps its person
    return wf_tx(function () use ($adminId, $role, $holder, $from, $to, $designation, $reason, $active, $id, $plan, $d) {
        $old = null;
        if ($id > 0) { $old = wf_one('SELECT * FROM dbo.portal_roles WITH (UPDLOCK, HOLDLOCK) WHERE id=? AND deleted=0', [$id]); if (!$old) og_fail('This assignment no longer exists.', 404); wf_check_version($old, $d); $emp = (string)$old['employee_id']; $role = (string)$old['role']; }   // the stored role decides, not the one the form sent
        else $emp = (string)wf_chosen_commit($plan);
        try {
            if ($old) wf_exec('UPDATE dbo.portal_roles SET holder=?, designation=?, is_active=?, effective_from=?, effective_to=?, reason=?, source=\'admin\', version=version+1, updated_by=?, updated_at=SYSUTCDATETIME() WHERE id=?',
                [$holder, $designation, $active ? 1 : 0, $from, $to, $reason, $adminId, $id]);
            else wf_exec('INSERT dbo.portal_roles(role, employee_id, holder, designation, is_active, effective_from, effective_to, reason, updated_by) VALUES (?,?,?,?,?,?,?,?,?)',
                [$role, $emp, $holder, $designation, $active ? 1 : 0, $from, $to, $reason, $adminId]);
        } catch (OgError $e) { if (wf_is_duplicate()) og_fail('This person already holds this role. Edit the existing assignment instead.', 409); throw $e; }
        $new = wf_one('SELECT * FROM dbo.portal_roles WHERE role=? AND employee_id=? AND deleted=0', [$role, $emp]);
        wf_audit($adminId, 'role', $role.':'.$emp, $old ? 'edit' : 'add', $old, $new);
        return ['id'=>(int)$new['id']];
    });
}
function wf_admin_role_remove(array $user, array $d): void {
    $adminId = wf_admin_gate($user);
    wf_tx(function () use ($adminId, $d) {
        $old = wf_one('SELECT * FROM dbo.portal_roles WITH (UPDLOCK, HOLDLOCK) WHERE id=? AND deleted=0', [(int)($d['id'] ?? 0)]);
        if (!$old) og_fail('This assignment no longer exists.', 404);
        wf_check_version($old, $d);
        wf_exec('UPDATE dbo.portal_roles SET deleted=1, is_active=0, version=version+1, updated_by=?, updated_at=SYSUTCDATETIME() WHERE id=?', [$adminId, (int)$old['id']]);
        wf_audit($adminId, 'role', $old['role'].':'.$old['employee_id'], 'remove', $old, null);
    });
}
/** An existing Department Head assignment as an edit may touch it: it exists, the form was opened on its latest version, and its office and request type are the ones sent (they never change). */
function wf_head_edit_check(?array $old, array $d, string $office, string $kind): void {
    if (!$old) og_fail('This assignment no longer exists.', 404);
    wf_check_version($old, $d);
    // an existing assignment keeps its office and request type (changing them would move the record under another office's requests): remove it and add a new one instead
    if (strtoupper(trim((string)$old['office_ab'])) !== $office || (string)$old['kind'] !== $kind) og_fail('The office and the request type of an existing assignment cannot be changed. Remove it and add a new one.', 400);
}
function wf_admin_head_save(array $user, array $d): array {
    $adminId = wf_admin_gate($user);
    // reads and checks first, outside the transaction (v4.0.9: HRMIS and MasterList are consulted before any lock is taken)
    $id = (int)($d['id'] ?? 0);
    if ($id < 0) og_fail('Check the assignment.', 400);
    $kind = wf_text($d, 'kind', 10, true, 'Leave or Travel'); if (!in_array($kind, $id > 0 ? ['leave', 'travel'] : ['leave', 'travel', 'both'], true)) og_fail('Choose Leave, Travel or both.');
    $office = strtoupper(wf_text($d, 'office', 100, true, 'the office'));
    if ($office === 'DEFAULT') og_fail('Choose a real office.');
    [$from, $to] = wf_dates($d);
    $designation = wf_text($d, 'designation', 200, true, 'the head’s designation (printed on the request)');
    $active = !array_key_exists('active', $d) || wf_flag($d, 'active');
    if ($id === 0) {
        $unverifiable = false;
        if (!wf_office_listed($office, $unverifiable)) {
            if ($unverifiable) og_fail('The full office list could not be read just now, so this office cannot be confirmed. Try again in a moment, or choose an office from the short list.', 503);
            og_fail('Choose the office from the list.', 422);
        }
    }
    // the people the form chose; the person an existing assignment already has is not looked up again (so it can still be edited after that person has left HRMIS).
    // An existing assignment is checked (exists, not changed since the form was opened, same office and type) BEFORE its people are looked up, so a stale form gets that answer; the transaction checks it again under the lock.
    $pre = null;
    if ($id > 0) { $pre = wf_one('SELECT * FROM dbo.portal_heads WHERE id=? AND deleted=0', [$id]); wf_head_edit_check($pre, $d, $office, $kind); }
    $plan = wf_chosen_plan($d, 'person_key', 'person', $pre ? (string)$pre['employee_id'] : null);
    if ($id === 0 && $plan === null) og_fail('Choose the Department Head from the list.', 422);
    $altAsked = array_key_exists('alternate_person_key', $d) || array_key_exists('alternate_person', $d);   // sent (even empty = clear it); not sent = keep what an edit already has
    $altPlan = wf_chosen_plan($d, 'alternate_person_key', 'alternate_person', $pre && !empty($pre['alternate_id']) ? (string)$pre['alternate_id'] : null);
    return wf_tx(function () use ($adminId, $d, $id, $kind, $office, $from, $to, $designation, $active, $plan, $altPlan, $altAsked) {
        $old = null;
        if ($id > 0) { $old = wf_one('SELECT * FROM dbo.portal_heads WITH (UPDLOCK, HOLDLOCK) WHERE id=? AND deleted=0', [$id]); wf_head_edit_check($old, $d, $office, $kind); }
        $emp = $plan === null ? (string)$old['employee_id'] : (string)wf_chosen_commit($plan, $old ? (string)$old['employee_id'] : null);
        $alt = $altPlan !== null ? wf_chosen_commit($altPlan, $old && !empty($old['alternate_id']) ? (string)$old['alternate_id'] : null) : ($old && !$altAsked ? $old['alternate_id'] : null);
        if ($alt !== null && $alt === $emp) og_fail('The alternate must be a different person.');
        $kinds = $old ? [$kind] : ($kind === 'both' ? ['leave', 'travel'] : [$kind]);   // "both" (new assignments only) makes the two records in one step: all or none
        $ids = [];
        foreach ($kinds as $k) {
            try {
                if ($old) wf_exec('UPDATE dbo.portal_heads SET office_ab=?, kind=?, employee_id=?, alternate_id=?, designation=?, is_active=?, effective_from=?, effective_to=?, version=version+1, updated_at=SYSUTCDATETIME() WHERE id=?',
                    [$office, $k, $emp, $alt, $designation, $active ? 1 : 0, $from, $to, $id]);
                else wf_exec('INSERT dbo.portal_heads(office_ab, kind, employee_id, alternate_id, designation, is_active, effective_from, effective_to) VALUES (?,?,?,?,?,?,?,?)', [$office, $k, $emp, $alt, $designation, $active ? 1 : 0, $from, $to]);
            } catch (OgError $e) { if (wf_is_duplicate()) og_fail('A Department Head is already assigned for '.$office.' ('.$k.'). Edit that assignment instead.', 409); throw $e; }
            $new = wf_one('SELECT * FROM dbo.portal_heads WHERE office_ab=? AND kind=? AND deleted=0', [$office, $k]);
            wf_audit($adminId, 'head', $office.':'.$k, $old ? 'edit' : 'add', $old, $new);
            $ids[] = (int)$new['id'];
        }
        return ['id'=>$ids[0], 'ids'=>$ids];
    });
}
function wf_admin_head_remove(array $user, array $d): void {
    $adminId = wf_admin_gate($user);
    wf_tx(function () use ($adminId, $d) {
        $old = wf_one('SELECT * FROM dbo.portal_heads WITH (UPDLOCK, HOLDLOCK) WHERE id=? AND deleted=0', [(int)($d['id'] ?? 0)]);
        if (!$old) og_fail('This assignment no longer exists.', 404);
        wf_check_version($old, $d);
        wf_exec('UPDATE dbo.portal_heads SET deleted=1, is_active=0, version=version+1, updated_at=SYSUTCDATETIME() WHERE id=?', [(int)$old['id']]);
        wf_audit($adminId, 'head', $old['office_ab'].':'.$old['kind'], 'remove', $old, null);
    });
}

/* ------------------------------------------------------------------------------------------------ v4.14.0: one row per office, Leave and Travel ticks, several approvers */
/** The approvers of every office (database/074) for the overview; [] before 074. */
function wf_admin_approvers(): array {
    if (!wf_approvers_ready()) return [];
    $keyOf = fn($e) => is_string($e) && strncmp($e, 'U:', 2) === 0 && strlen($e) > 2 ? substr($e, 2) : null;
    return array_map(fn($a) => ['id'=>(int)$a['id'], 'office'=>strtoupper(trim((string)$a['office_ab'])), 'employee_id'=>(string)$a['employee_id'], 'person_key'=>$keyOf((string)$a['employee_id']),
        'name'=>(string)$a['full_name'], 'position'=>(string)$a['position'], 'leave'=>(int)$a['for_leave'] === 1, 'travel'=>(int)$a['for_travel'] === 1, 'active'=>(int)$a['is_active'] === 1,
        'person_active'=>(int)$a['emp_active'] === 1, 'version'=>(int)$a['version']],
        wf_all('SELECT a.*, e.full_name, e.position, e.is_active AS emp_active FROM dbo.portal_head_approvers a JOIN dbo.portal_employees e ON e.id=a.employee_id WHERE a.deleted=0 ORDER BY a.office_ab, e.full_name, a.id'));
}
/**
 * The Department Heads as the page lists them: one row per office when its Leave and Travel assignments name the same person with the same designation,
 * dates and switch (the usual case), else one row per assignment. Each row says which request types it covers (leave / travel ticks), the records behind
 * it (id, version), the office's approvers and the other roles its head holds (HR Manager, PBO, Governor: one approval then covers both steps).
 */
function wf_admin_office_rows(array $heads, array $approvers, array $roles): array {
    $by = []; foreach ($heads as $h) $by[strtoupper(trim((string)$h['office']))][(string)$h['kind']] = $h;
    $apv = []; foreach ($approvers as $a) $apv[$a['office']][] = $a;
    $held = []; foreach ($roles as $r) if ($r['in_effect']) $held[(string)$r['employee_id']][(string)$r['role']] = WF_ROLES[$r['role']] ?? (string)$r['role'];
    $same = fn(array $a, array $b): bool => $a['employee_id'] === $b['employee_id'] && (string)$a['designation'] === (string)$b['designation'] && $a['from'] === $b['from'] && $a['to'] === $b['to']
        && $a['active'] === $b['active'] && (string)($a['alternate_id'] ?? '') === (string)($b['alternate_id'] ?? '');
    $rows = [];
    foreach ($by as $office => $k) {
        $groups = isset($k['leave'], $k['travel']) && $same($k['leave'], $k['travel']) ? [[$k['leave'], $k['travel']]] : array_map(fn($h) => [$h], array_values($k));
        foreach ($groups as $g) {
            $h = $g[0]; $rec = [];
            foreach ($g as $x) $rec[(string)$x['kind']] = ['id'=>(int)$x['id'], 'version'=>(int)$x['version']];
            $rows[] = ['key'=>$office.'|'.implode(',', array_keys($rec)), 'office'=>$office, 'leave'=>isset($rec['leave']), 'travel'=>isset($rec['travel']), 'recs'=>$rec, 'split'=>count($k) > 1 && count($g) === 1,
                'employee_id'=>$h['employee_id'], 'person_key'=>$h['person_key'], 'name'=>$h['name'], 'designation'=>$h['designation'], 'from'=>$h['from'], 'to'=>$h['to'], 'active'=>$h['active'],
                'in_effect'=>$h['in_effect'], 'state'=>$h['state'], 'person_active'=>$h['person_active'], 'alternate'=>$h['alternate'], 'alternate_person_key'=>$h['alternate_person_key'],
                'approvers'=>$apv[$office] ?? [], 'also'=>array_values($held[(string)$h['employee_id']] ?? [])];
        }
    }
    foreach ($apv as $office => $list) if (!isset($by[$office]))   // approvers left behind after the head was removed: listed so they can be cleared
        $rows[] = ['key'=>$office.'|', 'office'=>$office, 'leave'=>false, 'travel'=>false, 'recs'=>[], 'split'=>false, 'employee_id'=>'', 'person_key'=>null, 'name'=>'', 'designation'=>'', 'from'=>null, 'to'=>null,
            'active'=>false, 'in_effect'=>false, 'state'=>'none', 'person_active'=>false, 'alternate'=>null, 'alternate_person_key'=>null, 'approvers'=>$list, 'also'=>[]];
    usort($rows, fn($a, $b) => strnatcasecmp($a['office'], $b['office']) ?: strcmp($a['key'], $b['key']));
    return $rows;
}
/** The records named in $d['recs'] ({leave:{id,version}, travel:{id,version}}): [kind => [id, version]], checked for shape only. */
function wf_admin_recs(array $d): array {
    $out = []; $recs = $d['recs'] ?? [];
    if (!is_array($recs)) og_fail('This page is out of date. Reload it (Ctrl+F5) and try again.', 409);
    foreach (['leave', 'travel'] as $k) {
        if (!isset($recs[$k])) continue;
        $x = $recs[$k];
        if (!is_array($x) || !isset($x['id'], $x['version']) || !is_numeric($x['id']) || !is_numeric($x['version']) || (int)$x['id'] < 1) og_fail('This page is out of date. Reload it (Ctrl+F5) and try again.', 409);
        $out[$k] = [(int)$x['id'], (int)$x['version']];
    }
    return $out;
}
/**
 * POST office_save: the Department Head of an office for Leave, Travel or both, and (when `approvers` is sent) the other people who approve for the head.
 * $d: office, leave (bool), travel (bool), recs (the records the row stands for, with their versions), person_key (the head's HRMIS id; required for a new
 * row, may change the person of an existing one), designation, from, to, active, approvers: [{person_key, leave, travel}] (the whole list; omitted = unchanged).
 * Ticking a type the office already has under ANOTHER person moves it to this one (the other record is removed, recorded). Unticking removes this row's
 * record of that type. People are checked against HRMIS before the transaction (wf_person_plan); every change is versioned and audited.
 */
function wf_admin_office_save(array $user, array $d): array {
    $adminId = wf_admin_gate($user);
    $office = strtoupper(wf_text($d, 'office', 100, true, 'the office'));
    if ($office === 'DEFAULT') og_fail('Choose a real office.');
    $want = ['leave'=>wf_flag($d, 'leave'), 'travel'=>wf_flag($d, 'travel')];
    if (!$want['leave'] && !$want['travel']) og_fail('Tick Leave, Travel or both. To take the Department Head off both, use Remove.', 422);
    $recs = wf_admin_recs($d);
    [$from, $to] = wf_dates($d);
    $designation = wf_text($d, 'designation', 200, true, "the head's designation (printed on the request)");
    $active = !array_key_exists('active', $d) || wf_flag($d, 'active');
    $pre = [];
    foreach ($recs as $k => [$id, $ver]) {
        $row = wf_one('SELECT * FROM dbo.portal_heads WHERE id=? AND deleted=0', [$id]);
        wf_head_edit_check($row, ['version'=>$ver], $office, $k);
        $pre[$k] = $row;
    }
    if (!$recs) {
        $unverifiable = false;
        if (!wf_office_listed($office, $unverifiable)) {
            if ($unverifiable) og_fail('The full office list could not be read just now, so this office cannot be confirmed. Try again in a moment, or choose an office from the short list.', 503);
            og_fail('Choose the office from the list.', 422);
        }
    }
    $current = $pre ? (string)reset($pre)['employee_id'] : null;
    $plan = wf_chosen_plan($d, 'person_key', 'person', $current);
    if ($plan === null && $current === null) og_fail('Choose the Department Head from the list.', 422);
    $apvAsked = array_key_exists('approvers', $d);
    $apvPlans = [];
    if ($apvAsked) {
        if (!wf_approvers_ready()) og_fail('Approvers need the v4.14.0 database update. Ask IT to run database/074_pgr_head_approvers.sql on the PGR-WORKSPACE database.', 503);
        if (!is_array($d['approvers']) || count($d['approvers']) > 30) og_fail('Choose at most 30 approvers from the list.', 422);
        $existing = [];
        foreach (wf_all('SELECT employee_id FROM dbo.portal_head_approvers WHERE UPPER(office_ab)=? AND deleted=0', [$office]) as $x) $existing[(string)$x['employee_id']] = true;
        foreach (array_values($d['approvers']) as $a) {
            if (!is_array($a)) og_fail('Choose the approvers from the list.', 422);
            $k = $a['person_key'] ?? null;
            if (!is_string($k) && !is_int($k)) og_fail('Choose the approvers from the list.', 422);
            $k = trim((string)$k); if ($k === '') og_fail('Choose the approvers from the list.', 422);
            if (isset($apvPlans['U:'.$k])) og_fail('An approver is chosen twice.', 422);
            $f = ['leave'=>wf_flag($a, 'leave'), 'travel'=>wf_flag($a, 'travel')];
            if (!$f['leave'] && !$f['travel']) og_fail('Tick Leave, Travel or both for every approver.', 422);
            $apvPlans['U:'.$k] = ['plan'=>isset($existing['U:'.$k]) ? ['same'=>'U:'.$k] : wf_person_plan($k), 'flags'=>$f];
        }
    }
    return wf_tx(function () use ($adminId, $office, $want, $recs, $from, $to, $designation, $active, $plan, $current, $apvAsked, $apvPlans) {
        $old = [];
        foreach ($recs as $k => [$id, $ver]) { $row = wf_one('SELECT * FROM dbo.portal_heads WITH (UPDLOCK, HOLDLOCK) WHERE id=? AND deleted=0', [$id]); wf_head_edit_check($row, ['version'=>$ver], $office, $k); $old[$k] = $row; }
        $emp = $plan === null ? (string)$current : (string)wf_chosen_commit($plan, $old ? (string)reset($old)['employee_id'] : null);
        $ids = [];
        foreach (['leave', 'travel'] as $k) {
            $cur = $old[$k] ?? null;
            if (!$want[$k]) {
                if ($cur) { wf_exec('UPDATE dbo.portal_heads SET deleted=1, is_active=0, version=version+1, updated_at=SYSUTCDATETIME() WHERE id=?', [(int)$cur['id']]); wf_audit($adminId, 'head', $office.':'.$k, 'remove', $cur, null); }
                continue;
            }
            if ($cur) {
                if ((string)($cur['alternate_id'] ?? '') === $emp) wf_exec('UPDATE dbo.portal_heads SET alternate_id=NULL WHERE id=?', [(int)$cur['id']]);   // the head cannot be their own alternate
                wf_exec('UPDATE dbo.portal_heads SET employee_id=?, designation=?, is_active=?, effective_from=?, effective_to=?, version=version+1, updated_at=SYSUTCDATETIME() WHERE id=?',
                    [$emp, $designation, $active ? 1 : 0, $from, $to, (int)$cur['id']]);
            } else {
                $other = wf_one('SELECT * FROM dbo.portal_heads WITH (UPDLOCK, HOLDLOCK) WHERE UPPER(office_ab)=? AND kind=? AND deleted=0', [$office, $k]);
                if ($other) { wf_exec('UPDATE dbo.portal_heads SET deleted=1, is_active=0, version=version+1, updated_at=SYSUTCDATETIME() WHERE id=?', [(int)$other['id']]); wf_audit($adminId, 'head', $office.':'.$k, 'replace', $other, null); }
                try { wf_exec('INSERT dbo.portal_heads(office_ab, kind, employee_id, alternate_id, designation, is_active, effective_from, effective_to) VALUES (?,?,?,?,?,?,?,?)', [$office, $k, $emp, null, $designation, $active ? 1 : 0, $from, $to]); }
                catch (OgError $e) { if (wf_is_duplicate()) og_fail('Another administrator changed '.$office.' just now. Reload the page and try again.', 409); throw $e; }
            }
            $new = wf_one('SELECT * FROM dbo.portal_heads WHERE UPPER(office_ab)=? AND kind=? AND deleted=0', [$office, $k]);
            wf_audit($adminId, 'head', $office.':'.$k, $cur ? 'edit' : 'add', $cur, $new);
            $ids[$k] = (int)$new['id'];
        }
        if ($apvAsked) {
            $have = [];
            foreach (wf_all('SELECT * FROM dbo.portal_head_approvers WITH (UPDLOCK, HOLDLOCK) WHERE UPPER(office_ab)=? AND deleted=0', [$office]) as $x) $have[(string)$x['employee_id']] = $x;
            $keep = [];
            foreach ($apvPlans as $eid => $a) {
                $id = isset($a['plan']['same']) ? (isset($have[$eid]) ? $eid : og_fail('The approvers of '.$office.' were changed by someone else. Reload the page and try again.', 409)) : (string)wf_person_commit($a['plan'])['id'];
                if ($id === $emp) og_fail('The Department Head cannot also be listed as an approver of the same office.', 422);
                $keep[$id] = true; $x = $have[$id] ?? null;
                if ($x) {
                    if ((int)$x['for_leave'] !== (int)$a['flags']['leave'] || (int)$x['for_travel'] !== (int)$a['flags']['travel'] || (int)$x['is_active'] !== 1) {
                        wf_exec('UPDATE dbo.portal_head_approvers SET for_leave=?, for_travel=?, is_active=1, version=version+1, updated_by=?, updated_at=SYSUTCDATETIME() WHERE id=?', [$a['flags']['leave'] ? 1 : 0, $a['flags']['travel'] ? 1 : 0, $adminId, (int)$x['id']]);
                        wf_audit($adminId, 'head_approver', $office.':'.$id, 'edit', $x, wf_one('SELECT * FROM dbo.portal_head_approvers WHERE id=?', [(int)$x['id']]));
                    }
                } else {
                    wf_exec('INSERT dbo.portal_head_approvers(office_ab, employee_id, for_leave, for_travel, updated_by) VALUES (?,?,?,?,?)', [$office, $id, $a['flags']['leave'] ? 1 : 0, $a['flags']['travel'] ? 1 : 0, $adminId]);
                    wf_audit($adminId, 'head_approver', $office.':'.$id, 'add', null, wf_one('SELECT * FROM dbo.portal_head_approvers WHERE UPPER(office_ab)=? AND employee_id=? AND deleted=0', [$office, $id]));
                }
            }
            foreach ($have as $id => $x) if (!isset($keep[$id])) {
                wf_exec('UPDATE dbo.portal_head_approvers SET deleted=1, is_active=0, version=version+1, updated_by=?, updated_at=SYSUTCDATETIME() WHERE id=?', [$adminId, (int)$x['id']]);
                wf_audit($adminId, 'head_approver', $office.':'.$id, 'remove', $x, null);
            }
        }
        return ['ids'=>$ids];
    });
}
/** POST office_remove: removes the records of one row (recs) and, when the office then has no Department Head left, its approvers too. Recorded. */
function wf_admin_office_remove(array $user, array $d): void {
    $adminId = wf_admin_gate($user);
    $office = strtoupper(wf_text($d, 'office', 100, true, 'the office'));
    $recs = wf_admin_recs($d);
    wf_tx(function () use ($adminId, $office, $recs) {
        foreach ($recs as $k => [$id, $ver]) {
            $row = wf_one('SELECT * FROM dbo.portal_heads WITH (UPDLOCK, HOLDLOCK) WHERE id=? AND deleted=0', [$id]);
            wf_head_edit_check($row, ['version'=>$ver], $office, $k);
            wf_exec('UPDATE dbo.portal_heads SET deleted=1, is_active=0, version=version+1, updated_at=SYSUTCDATETIME() WHERE id=?', [$id]);
            wf_audit($adminId, 'head', $office.':'.$k, 'remove', $row, null);
        }
        if (wf_approvers_ready() && !wf_one('SELECT TOP (1) id FROM dbo.portal_heads WHERE UPPER(office_ab)=? AND deleted=0', [$office]))
            foreach (wf_all('SELECT * FROM dbo.portal_head_approvers WITH (UPDLOCK, HOLDLOCK) WHERE UPPER(office_ab)=? AND deleted=0', [$office]) as $x) {
                wf_exec('UPDATE dbo.portal_head_approvers SET deleted=1, is_active=0, version=version+1, updated_by=?, updated_at=SYSUTCDATETIME() WHERE id=?', [$adminId, (int)$x['id']]);
                wf_audit($adminId, 'head_approver', $office.':'.$x['employee_id'], 'remove', $x, null);
            }
    });
}

/* ------------------------------------------------------------------------------------------------ leave balances (HR Manager / HR staff) */
function wf_credit_list(array $actor, array $d): array {
    if (!wf_can_manage_credits($actor)) og_fail('Only the HR Manager or HR staff assigned in Administration can see leave balances.', 403);
    $q = trim((string)($d['q'] ?? '')); if (mb_strlen($q) > 60) og_fail('Search with fewer characters.');
    $page = max(1, min(10000, (int)($d['page'] ?? 1))); $size = 20;
    $where = 'c.deleted=0'; $p = [];
    if ($q !== '') { $where .= ' AND (e.full_name LIKE ? OR e.office_ab LIKE ?)'; $p = [og_like($q), og_like($q)]; }
    $total = (int)(wf_one("SELECT COUNT(*) AS n FROM dbo.portal_credits c JOIN dbo.portal_employees e ON e.id=c.employee_id WHERE $where", $p)['n'] ?? 0);
    $rows = wf_all("SELECT c.employee_id, e.full_name, e.office_ab, c.vacation, c.sick, c.as_of, c.version, c.updated_at, c.additional_credits, c.earned_through FROM dbo.portal_credits c JOIN dbo.portal_employees e ON e.id=c.employee_id WHERE $where ORDER BY e.full_name OFFSET ? ROWS FETCH NEXT ? ROWS ONLY",
        array_merge($p, [($page - 1) * $size, $size]));
    $missing = wf_all("SELECT TOP (30) r.id, e.id AS employee_id, e.full_name, e.office_ab FROM dbo.portal_requests r JOIN dbo.portal_employees e ON e.id=r.employee_id
        WHERE r.kind='leave' AND r.flow_version=2 AND r.stage='hr' AND r.status IN ('submitted','pending_approval') AND NOT EXISTS (SELECT 1 FROM dbo.portal_credits c WHERE c.employee_id=e.id AND c.deleted=0) ORDER BY r.id");
    $year = substr(wf_today(), 0, 4);
    $yearOf = function (array $r) use ($year): array {   // this year's yearly rows (null = not posted yet for this employee)
        $rows = wf_decode($r['additional_credits'] ?? null); $o = [];
        foreach (['fl'=>'Mandatory/Forced Leave', 'spl'=>'Special Privilege Leave', 'wl'=>'Wellness Leave', 'solo'=>'Solo Parent Leave'] as $k => $t) { $x = wf_year_row($rows, $t, $year); $o[$k] = $x ? (string)$x['balance'] : null; }
        return $o;
    };
    return ['rows'=>array_map(fn($r) => ['employee_id'=>$r['employee_id'], 'name'=>$r['full_name'], 'office'=>$r['office_ab'], 'vacation'=>(string)$r['vacation'], 'sick'=>(string)$r['sick'], 'as_of'=>substr((string)$r['as_of'], 0, 10), 'version'=>(int)$r['version'],
            'earned_through'=>trim((string)($r['earned_through'] ?? ''))] + $yearOf($r), $rows),
        'year'=>$year, 'total'=>$total, 'page'=>$page, 'page_size'=>$size, 'waiting_without_balance'=>array_map(fn($r) => ['request_id'=>(int)$r['id'], 'employee_id'=>$r['employee_id'], 'name'=>$r['full_name'], 'office'=>$r['office_ab']], $missing)];
}
function wf_credit_one(array $actor, string $employeeId): array {
    if (!wf_can_manage_credits($actor)) og_fail('Only the HR Manager or HR staff assigned in Administration can see leave balances.', 403);
    $e = wf_one('SELECT id, full_name, office_ab, position FROM dbo.portal_employees WHERE id=?', [$employeeId]);
    if (!$e) og_fail('Employee not found.', 404);
    return ['employee'=>['id'=>$e['id'], 'name'=>$e['full_name'], 'office'=>$e['office_ab'], 'position'=>$e['position']], 'credit'=>wf_credit_public(wf_credit_get($employeeId)), 'credit_types'=>WF_ADDITIONAL_LEAVE_CREDITS,
        'rules'=>WF_LEAVE_RULES, 'yearly_days'=>array_map(fn($u) => wf_decimal($u), WF_YEARLY_DAYS), 'last_month'=>wf_last_ended_month(wf_today())];
}
/**
 * HR enters a balance for an employee: v4.1.0 chosen by HRMIS id (person_key — every active HRMIS employee, also one who never signed in;
 * checked against HRMIS before the transaction), by portal id (employee_id, an existing balance), or by Workspace account (person, a page from before v4.1.0).
 */
function wf_credit_save_request(array $actor, array $d): array {
    if (!wf_can_manage_credits($actor)) og_fail('Only the HR Manager or HR staff assigned in Administration can enter leave balances.', 403);
    $plan = null;
    if (isset($d['person_key']) && $d['person_key'] !== '') $plan = wf_chosen_plan($d, 'person_key', 'person');
    elseif (empty($d['employee_id']) && !empty($d['person'])) $d['employee_id'] = (string)wf_person((int)$d['person'])['id'];
    return wf_save_credit($actor, $d, $plan);
}
/**
 * v4.1.0: the employee search of the balance dialog — every active HRMIS employee whose name or position matches (20 at most), chosen by HRMIS id. It runs on every keystroke, so it reads the
 * profiles only (wf_people_choices(false)): a constant number of statements, whatever the number of employees. The dialog shows no office; the one in the answer is the signed-in account's own.
 */
function wf_credit_people(array $actor, string $q): array {
    if (!wf_can_manage_credits($actor)) og_fail('Only the HR Manager or HR staff assigned in Administration can see leave balances.', 403);
    $q = trim($q); $n = mb_strlen($q);
    if ($n < 2 || $n > 60) og_fail('Type at least 2 letters of the name (at most 60).');
    $needle = mb_strtolower($q); $out = [];
    foreach (wf_people_choices(false)['people'] as $p) {
        if (!str_contains(mb_strtolower($p['label'].' '.$p['name'].' '.$p['position']), $needle)) continue;
        $out[] = ['key'=>$p['id'], 'id'=>'U:'.$p['id'], 'label'=>$p['label'], 'full_name'=>$p['name'], 'position'=>$p['position'], 'office'=>$p['office'], 'account'=>$p['account']];
        if (count($out) >= 20) break;
    }
    return $out;
}
