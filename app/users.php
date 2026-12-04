<?php
declare(strict_types=1);
require_once __DIR__.'/auth.php';
require_once __DIR__.'/assistance_domain.php';
require_once __DIR__.'/notify.php';

function og_admin_lock(int $actorId, string $right = 'users'): array {
    og_one('SELECT id FROM dbo.og_meta WITH(UPDLOCK,HOLDLOCK) WHERE id=1');
    $actor = og_one('SELECT * FROM dbo.og_users WITH(UPDLOCK,HOLDLOCK) WHERE id=?', [$actorId]);
    if (!$actor) og_fail('Please sign in again.', 401);
    pgr_rights($actor, true);   // re-read the actor's rights under the lock (a revocation in another tab applies now)
    og_admin($actor, $right);
    return $actor;
}
function og_check_version(array $row, array $data): void {
    if (!isset($data['version']) || !is_numeric($data['version']) || (string)$data['version'] !== (string)$row['version']) {
        og_fail('This user was updated by another request. Close this window, refresh the list, and try again.', 409);
    }
}
function og_directory(array $data): array {
    $q = og_text($data, 'q', 100);
    $page = isset($data['page']) ? og_id($data['page']) : 1;
    $where = "UsersProfileId IS NOT NULL AND LTRIM(RTRIM(UsersProfileId))<>'' AND Username IS NOT NULL AND LTRIM(RTRIM(Username))<>''";
    $params = [];
    if ($q !== '') {
        $where .= ' AND (Username LIKE ? OR FirstName LIKE ? OR Surname LIKE ? OR FullName LIKE ?)';
        $params = array_fill(0,4,og_like($q));
    }
    $total = (int)og_one('SELECT COUNT(*) total FROM '.pgr_hrmis_people_source().' WHERE '.$where, $params, 'hrmis')['total'];   // v4.14.0: names from the PDS
    $page = max(1,min($page,max(1,(int)ceil($total/25))));
    $rows = og_all('SELECT UsersProfileId,Username,FirstName,MiddleName,Surname,NameExt,FullName,Department,Position FROM '.pgr_hrmis_people_source().' WHERE '.$where.' ORDER BY Surname,FirstName,UsersProfileId OFFSET ? ROWS FETCH NEXT 25 ROWS ONLY', array_merge($params,[($page-1)*25]), 'hrmis');
    $profiles = [];
    foreach ($rows as $row) {
        try { $profile = og_profile($row); }
        catch (OgError $error) { continue; }
        $profiles[] = $profile;
    }
    $result = [];
    if ($profiles) {
        $marks = implode(',',array_fill(0,count($profiles),'?'));
        $existing = og_all('SELECT id,hrmis_id,username,status,login_allowed FROM dbo.og_users WHERE hrmis_id IN ('.$marks.') OR username IN ('.$marks.')',array_merge(array_column($profiles,'hrmis_id'),array_column($profiles,'username')));
        foreach ($profiles as $profile) {
            $known = null;
            foreach ($existing as $account) {
                if ($account['hrmis_id'] === $profile['hrmis_id']) { $known = $account; break; }
                if (strcasecmp($account['username'],$profile['username']) === 0) $known = $account;
            }
            $profile['existing_id'] = $known ? (int)$known['id'] : null;
            $profile['existing_status'] = $known['status'] ?? null;
            $profile['login_allowed'] = $known ? (bool)(int)$known['login_allowed'] : false;
            $profile['identity_conflict'] = $known && $known['hrmis_id'] !== $profile['hrmis_id'];
            $result[] = $profile;
        }
    }
    return ['rows'=>$result,'total'=>$total,'page'=>$page,'page_size'=>25];
}
/* v4.4.0: Donations, Facility Scheduler and Job Orders are used in the older OG Workspace (PGR_OG_ONLY_MODULES). Their roles there (OGAR_/OGFB_/OGJO_Access)
   are neither read nor written by Users & Access Rights here: the editor reports the three as not available, so their role boxes are not shown and
   the screen sends no roles; og_save_user() ignores roles an older open screen still sends. */
function og_assistance_available(): bool {
    if (pgr_og_only('donations')) return false;
    return (bool)og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.OGAR_Access',N'U') IS NULL THEN 0 ELSE 1 END AS available")['available'];
}
function og_users_with_assistance(array $users): array {
    $available = og_assistance_available();
    $byId = [];
    if ($available && $users) {
        $ids = array_map(static fn(array $u): string => (string)$u['id'], $users);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        foreach (og_all('SELECT ActorId,RoleName FROM dbo.OGAR_Access WHERE IsActive=1 AND ActorId IN ('.$marks.') ORDER BY RoleName', $ids) as $row) {
            $byId[(string)$row['ActorId']][] = $row['RoleName'];
        }
    }
    foreach ($users as &$user) {
        $user['assistance_available'] = $available;
        $user['assistance_roles'] = $byId[(string)$user['id']] ?? [];
    }
    unset($user);
    return og_users_with_joborders(og_users_with_facilities($users));
}
/* Facility Scheduler roles (OGFB_Access): staff = PGR Capitol staff, suboffice = PGR Sub-Office manager, approver = EA, viewer. */
const OG_FB_ROLES = ['staff', 'suboffice', 'approver', 'viewer'];
function og_facilities_available(): bool {
    if (pgr_og_only('facilities')) return false;
    return (bool)og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.OGFB_Access',N'U') IS NULL THEN 0 ELSE 1 END AS available")['available'];
}
function og_users_with_facilities(array $users): array {
    $available = og_facilities_available();
    $byId = [];
    if ($available && $users) {
        $ids = array_map(static fn(array $u): string => (string)$u['id'], $users);
        foreach (og_all('SELECT ActorId,RoleName FROM dbo.OGFB_Access WHERE IsActive=1 AND ActorId IN ('.implode(',', array_fill(0, count($ids), '?')).') ORDER BY RoleName', $ids) as $row)
            $byId[(string)$row['ActorId']][] = $row['RoleName'];
    }
    foreach ($users as &$user) { $user['facilities_available'] = $available; $user['facilities_roles'] = $byId[(string)$user['id']] ?? []; }
    unset($user);
    return $users;
}
function og_save_facilities_roles(array $actor, array $user, array $roles): void {
    if (!og_facilities_available()) {
        if ($roles) og_fail('Facility Scheduler is not installed yet. Run database/003_og_facilities.sql first.', 503);
        return;
    }
    $id = (string)$user['id'];
    $before = array_column(og_all('SELECT RoleName FROM dbo.OGFB_Access WITH(UPDLOCK,HOLDLOCK) WHERE ActorId=? AND IsActive=1 ORDER BY RoleName', [$id]), 'RoleName');
    sort($roles);
    if ($before === $roles) return;
    og_exec('UPDATE dbo.OGFB_Access SET IsActive=0 WHERE ActorId=?', [$id]);
    foreach ($roles as $role) {
        if (og_one('SELECT ActorId FROM dbo.OGFB_Access WHERE ActorId=? AND RoleName=?', [$id, $role]))
            og_exec('UPDATE dbo.OGFB_Access SET IsActive=1,DisplayName=? WHERE ActorId=? AND RoleName=?', [mb_substr($user['full_name'], 0, 160), $id, $role]);
        else og_exec('INSERT dbo.OGFB_Access(ActorId,DisplayName,RoleName,IsActive) VALUES(?,?,?,1)', [$id, mb_substr($user['full_name'], 0, 160), $role]);
    }
    og_audit((int)$actor['id'], (int)$user['id'], 'facilities_access_updated', ['facilities_roles'=>$before], ['facilities_roles'=>$roles]);
}
/* Job Orders roles (OGJO_Access): staff = JO staff, approver = the Governor / EA, viewer. */
const OG_JO_ROLES = ['staff', 'approver', 'viewer'];
function og_joborders_available(): bool {
    if (pgr_og_only('joborders')) return false;
    return (bool)og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.OGJO_Access',N'U') IS NULL THEN 0 ELSE 1 END AS available")['available'];
}
function og_users_with_joborders(array $users): array {
    $available = og_joborders_available();
    $byId = [];
    if ($available && $users) {
        $ids = array_map(static fn(array $u): string => (string)$u['id'], $users);
        foreach (og_all('SELECT ActorId,RoleName FROM dbo.OGJO_Access WHERE IsActive=1 AND ActorId IN ('.implode(',', array_fill(0, count($ids), '?')).') ORDER BY RoleName', $ids) as $row)
            $byId[(string)$row['ActorId']][] = $row['RoleName'];
    }
    foreach ($users as &$user) { $user['joborders_available'] = $available; $user['joborders_roles'] = $byId[(string)$user['id']] ?? []; }
    unset($user);
    return $users;
}
function og_save_joborders_roles(array $actor, array $user, array $roles): void {
    if (!og_joborders_available()) {
        if ($roles) og_fail('Job Orders is not installed yet. Run database/004_og_joborders.sql in SQL Server Management Studio first.', 503);
        return;
    }
    $id = (string)$user['id'];
    $before = array_column(og_all('SELECT RoleName FROM dbo.OGJO_Access WITH(UPDLOCK,HOLDLOCK) WHERE ActorId=? AND IsActive=1 ORDER BY RoleName', [$id]), 'RoleName');
    sort($roles);
    if ($before === $roles) return;
    og_exec('UPDATE dbo.OGJO_Access SET IsActive=0 WHERE ActorId=?', [$id]);
    foreach ($roles as $role) {
        if (og_one('SELECT ActorId FROM dbo.OGJO_Access WHERE ActorId=? AND RoleName=?', [$id, $role]))
            og_exec('UPDATE dbo.OGJO_Access SET IsActive=1,DisplayName=? WHERE ActorId=? AND RoleName=?', [mb_substr($user['full_name'], 0, 160), $id, $role]);
        else og_exec('INSERT dbo.OGJO_Access(ActorId,DisplayName,RoleName,IsActive) VALUES(?,?,?,1)', [$id, mb_substr($user['full_name'], 0, 160), $role]);
    }
    og_audit((int)$actor['id'], (int)$user['id'], 'joborders_access_updated', ['joborders_roles'=>$before], ['joborders_roles'=>$roles]);
}
function og_save_assistance_roles(array $actor, array $user, array $roles): void {
    if (!og_assistance_available()) {
        if ($roles) og_fail('Donations tables have not been installed in the OG database.', 503);
        return;
    }
    $id = (string)$user['id'];
    $before = array_column(og_all('SELECT RoleName FROM dbo.OGAR_Access WITH(UPDLOCK,HOLDLOCK) WHERE ActorId=? AND IsActive=1 ORDER BY RoleName', [$id]), 'RoleName');
    sort($roles);
    if ($before === $roles) return;
    og_exec('UPDATE dbo.OGAR_Access SET IsActive=0 WHERE ActorId=?', [$id]);
    // Old role names from the first version are simply left inactive.
    foreach ($roles as $role) {
        if (og_one('SELECT ActorId FROM dbo.OGAR_Access WHERE ActorId=? AND RoleName=?', [$id,$role])) {
            og_exec('UPDATE dbo.OGAR_Access SET IsActive=1,DisplayName=? WHERE ActorId=? AND RoleName=?', [mb_substr($user['full_name'],0,160),$id,$role]);
        } else {
            og_exec('INSERT dbo.OGAR_Access(ActorId,DisplayName,RoleName,IsActive) VALUES(?,?,?,1)', [$id,mb_substr($user['full_name'],0,160),$role]);
        }
    }
    og_audit((int)$actor['id'], (int)$user['id'], 'assistance_access_updated', ['assistance_roles'=>$before], ['assistance_roles'=>$roles]);
}
function og_user_detail(array $data): array {
    $row = og_one('SELECT * FROM dbo.og_users WHERE id=?',[og_id($data['id'] ?? null)]);
    if (!$row) og_fail('User not found.',404);
    $user = og_users_with_assistance([og_public_user($row)])[0];
    $user['access'] = pgr_access_detail($user);
    $user['docAccess'] = pgr_doc_detail($user);
    $user['identity'] = pgr_identity_summary($user);
    return $user;
}
/** Access summary for list rows: Super User / Administration, turned-off modules, Tracking link (one query each for the page). */
function og_users_with_rights(array $users): array {
    if (!$users || !pgr_installed()) return $users;
    $ids = array_map(fn($u) => (int)$u['id'], $users); $marks = implode(',', array_fill(0, count($ids), '?'));
    $rows = []; foreach (og_all("SELECT UserId, ModuleKey, Access FROM dbo.PGR_ModuleAccess WHERE UserId IN ($marks)", $ids) as $r) $rows[(int)$r['UserId']][] = $r;
    $deny = []; foreach ($rows as $uid => $list) foreach (pgr_module_states($list, false) as $k => $state) if ($state === 'deny' && !pgr_og_only($k)) $deny[$uid][] = PGR_MODULES[$k]['label'] ?? $k;   // v4.4.0: OG-only modules are off for everyone here; v4.6.0: a denial stored under the old key tasks is Projects
    $map = []; foreach (og_all("SELECT OgUserId, DmtsStatus, DmtsAdmin FROM dbo.PGR_IdentityMap WHERE OgUserId IN ($marks)", $ids) as $r) $map[(int)$r['OgUserId']] = $r;
    $docs = []; if (pgr_doc_installed()) foreach (og_all("SELECT UserId, RightKey FROM dbo.PGR_DocRights WHERE UserId IN ($marks)", $ids) as $r) $docs[(int)$r['UserId']][] = (string)$r['RightKey'];
    foreach ($users as &$u) {
        $u['modules_off'] = $deny[(int)$u['id']] ?? [];
        $u['doc_rights'] = !empty($u['is_super_user']) ? array_values(array_filter(array_keys(PGR_DOC_RIGHTS), fn($k) => in_array($k, $docs[(int)$u['id']] ?? [], true))) : [];   // phase 2 (stored; apply while Super User)
        $m = $map[(int)$u['id']] ?? null;
        $u['tracking_link'] = $m ? (string)$m['DmtsStatus'] : '';
        $u['tracking_admin'] = $m && $m['DmtsAdmin'] !== null ? (bool)(int)$m['DmtsAdmin'] : null;
    }
    unset($u);
    return $users;
}
/**
 * v4.0.4 open sign-in: every HRMIS account may sign in, so there is no separate "allowed to sign in" choice any more —
 * an Active account can sign in, an Inactive one is left out of people lists and notifications (and becomes Active again
 * when the employee signs in). login_allowed is kept in step with the status for older code; a value sent by an older
 * screen is accepted and ignored.
 */
function og_access_flag(array $data, string $status): bool {
    $flag = $data['login_allowed'] ?? null;
    if ($flag !== null && !in_array($flag,[true,false,1,0,'1','0'],true)) og_fail('Choose a valid sign-in setting.');
    return $status === 'active';
}
function og_user_list(array $data): array {
    $q = og_text($data, 'q', 100);
    $role = og_text($data, 'role', 20);
    $status = og_text($data, 'status', 20);
    $pageRaw = $data['page'] ?? '1';
    if (!is_scalar($pageRaw) || !preg_match('/^[1-9][0-9]{0,5}$/', (string)$pageRaw)) og_fail('Invalid page.');
    $page = (int)$pageRaw;
    if (!in_array($role, ['', 'super_admin', 'member', 'super_user'], true) || !in_array($status, ['', 'active', 'inactive', 'archived', 'all'], true)) og_fail('Choose a valid filter.');
    $where = []; $params = [];
    if ($status === '') $where[] = "status<>'archived'";
    elseif ($status !== 'all') { $where[] = 'status=?'; $params[] = $status; }
    if ($role === 'super_user') { if (pgr_installed()) $where[] = 'is_super_user=1'; else $where[] = '1=0'; }
    elseif ($role !== '') { $where[] = 'role=?'; $params[] = $role; }   // role is kept in step with Super User + Administration
    if ($q !== '') {
        $where[] = '(username LIKE ? OR full_name LIKE ? OR department LIKE ?)';
        array_push($params, og_like($q), og_like($q), og_like($q));
    }
    $sqlWhere = $where ? ' WHERE '.implode(' AND ', $where) : '';
    $total = (int)og_one('SELECT COUNT(*) total FROM dbo.og_users'.$sqlWhere, $params)['total'];
    $page = max(1, min($page, (int)ceil($total / 25)));
    $rows = og_all('SELECT * FROM dbo.og_users'.$sqlWhere.' ORDER BY full_name,id OFFSET ? ROWS FETCH NEXT 25 ROWS ONLY', array_merge($params, [($page-1)*25]));
    return ['rows'=>og_users_with_rights(og_users_with_assistance(array_map('og_public_user', $rows))), 'total'=>$total, 'page'=>$page, 'page_size'=>25];
}
function og_save_user(array $actor, array $data): array {
    og_admin($actor, 'users');
    $id = isset($data['id']) && $data['id'] !== '' && $data['id'] !== null ? og_id($data['id']) : null;
    // v4.0: 'role' from older screens (the phone app) is accepted but not used — the role follows Super User + Administration.
    if (array_key_exists('role', $data) && !in_array($data['role'], ['super_admin', 'member'], true)) og_fail('Choose a valid role.');
    $status = og_text($data, 'status', 20, true);
    if (!in_array($status, ['active', 'inactive'], true)) og_fail('Choose a valid status.');
    $assistanceRoles = null;
    if (array_key_exists('assistance_roles', $data) && !pgr_og_only('donations')) {
        $assistanceRoles = $data['assistance_roles'];
        $validRoles = AR_ROLES;
        if (!is_array($assistanceRoles) || count($assistanceRoles)>count(AR_ROLES)) og_fail('Choose valid Donations roles.');
        foreach ($assistanceRoles as $value) {
            if (!is_string($value) || !in_array($value,$validRoles,true)) og_fail('Choose valid Donations roles.');
        }
        $assistanceRoles = array_values(array_unique($assistanceRoles));
    }
    $facilitiesRoles = null;
    if (array_key_exists('facilities_roles', $data) && !pgr_og_only('facilities')) {
        $facilitiesRoles = $data['facilities_roles'];
        if (!is_array($facilitiesRoles) || count($facilitiesRoles) > count(OG_FB_ROLES)) og_fail('Choose valid Facility Scheduler roles.');
        foreach ($facilitiesRoles as $value) if (!is_string($value) || !in_array($value, OG_FB_ROLES, true)) og_fail('Choose valid Facility Scheduler roles.');
        $facilitiesRoles = array_values(array_unique($facilitiesRoles));
    }
    $joRoles = null;
    if (array_key_exists('joborders_roles', $data) && !pgr_og_only('joborders')) {
        $joRoles = $data['joborders_roles'];
        if (!is_array($joRoles) || count($joRoles) > count(OG_JO_ROLES)) og_fail('Choose valid Job Orders roles.');
        foreach ($joRoles as $value) if (!is_string($value) || !in_array($value, OG_JO_ROLES, true)) og_fail('Choose valid Job Orders roles.');
        $joRoles = array_values(array_unique($joRoles));
    }
    $allowed = og_access_flag($data, $status);
    $contact = og_text($data, 'contact', 80);
    $notes = og_text($data, 'notes', 1000);
    $acc = pgr_access_input($data);   // only these whitelisted access fields are read; nothing else from the request reaches og_users
    $doc = pgr_doc_input($data);      // phase 2: delegated document rights (doc_rights[], create_offices)
    // Fetch directory data only for a new user. Browser-supplied names cannot replace HRMIS identity.
    $profile = $id ? null : og_hrmis_profile(og_text($data, 'hrmis_id', 150, true), true);
    return og_tx(function() use ($actor,$data,$id,$status,$allowed,$contact,$notes,$profile,$assistanceRoles,$facilitiesRoles,$joRoles,$acc,$doc) {
        og_admin_lock((int)$actor['id'], 'users');
        $before = null; $adopted = false;
        if ($id) {
            $before = og_one('SELECT * FROM dbo.og_users WITH(UPDLOCK,HOLDLOCK) WHERE id=?', [$id]);
            if (!$before) og_fail('User not found.', 404);
            if ($before['status'] === 'archived') og_fail('Restore this account before editing it.', 409);
            og_check_version($before, $data);
        } else {
            // v4.6.0: with workspace_database on, a person the older OG made (in PGR-OG's table, not in the workspace yet) is copied into the workspace first, with her own id (ws_adopt_user; the lock of og_admin_lock
            // covers it): the save then goes on as an edit of that account, with every check of the edit below, and is written as an add. Off, or a person who is not in the registry: null, the add as it was.
            // Her username held by another person is refused with the add's own sentence, the one it gives with the switch off (final review M2).
            $held = 'This employee already has a PGR-WORKSPACE account. Edit or restore the existing account.';
            $adoptedId = ws_adopt_user($profile['hrmis_id'], $profile['username'], $held);
            if ($adoptedId !== null) {
                $id = $adoptedId; $adopted = true;
                $before = og_one('SELECT * FROM dbo.og_users WITH(UPDLOCK,HOLDLOCK) WHERE id=?', [$id]);
                if (!$before) og_fail('User not found.', 404);
                if ($before['status'] === 'archived') og_fail('Restore this account before editing it.', 409);
            } else {
                $exists = og_one('SELECT id FROM dbo.og_users WITH(UPDLOCK,HOLDLOCK) WHERE hrmis_id=? OR username=?', [$profile['hrmis_id'],$profile['username']]);
                if ($exists) og_fail($held, 409);
            }
        }
        $stored = $id ? pgr_access_stored($id) : ['modules'=>[], 'admin_rights'=>[]];
        $super = $acc['is_super_user'] ?? ($before ? (bool)(int)$before['is_super_user'] : false);
        $admin = $acc['admin_access'] ?? ($before ? (bool)(int)$before['admin_access'] : false);
        if ($acc['is_super_user'] === false && $acc['admin_access'] !== true) $admin = false;   // removing Super User removes Administration in the same save
        if ($admin && !$super) og_fail('Administration can be given only to a Super User. Tick Super User first.', 422);
        $rights = $acc['admin_rights'] ?? $stored['admin_rights'];
        if (!$admin) $rights = [];   // removing Super User or Administration revokes every management right in the same transaction
        sort($rights);
        $modulesAfter = $stored['modules'];
        if ($acc['module_access'] !== null) foreach ($acc['module_access'] as $k => $v) { if ($v === 'default') unset($modulesAfter[$k]); else $modulesAfter[$k] = $v; }
        ksort($modulesAfter);
        // delegated document rights belong to the Super User designation: removing Super User removes them in this save
        $docStored = $id ? pgr_doc_stored($id) : ['rights'=>[], 'offices'=>null];
        $docRights = $super ? ($doc['rights'] ?? $docStored['rights']) : [];
        $docOffices = in_array('create_any', $docRights, true) ? ($doc['officesSent'] ? $doc['offices'] : $docStored['offices']) : null;
        if ($docRights && !pgr_doc_installed()) og_fail(PGR_DOC_SETUP_OG, 503);
        $accessChanged = !$before || $super !== (bool)(int)$before['is_super_user'] || $admin !== (bool)(int)$before['admin_access'] || $rights !== $stored['admin_rights'] || $modulesAfter !== $stored['modules']
            || $docRights !== $docStored['rights'] || $docOffices !== $docStored['offices'];
        if ($id === (int)$actor['id'] && ($accessChanged || $status !== 'active'))
            og_fail('You cannot change your own access rights or status. Ask another administrator to do it.', 409);
        if ($id === (int)$actor['id'] && ($assistanceRoles !== null || $facilitiesRoles !== null || $joRoles !== null)) {   // nor your own module roles (Donations, Facility Scheduler, Job Orders; none of them since v4.4.0)
            $mineNow = og_users_with_assistance([og_public_user($before)])[0];
            foreach (['assistance_roles'=>$assistanceRoles, 'facilities_roles'=>$facilitiesRoles, 'joborders_roles'=>$joRoles] as $k => $want) {
                if ($want === null) continue;
                $have = array_values(array_filter((array)($mineNow[$k] ?? []), fn($r) => $r !== 'admin')); sort($have); $w = $want; sort($w);
                if ($have !== $w) og_fail('You cannot change your own module roles. Ask another administrator to do it.', 409);
            }
        }
        // Nobody gives a management right they do not hold themselves (removing is allowed).
        $mine = pgr_rights(og_one('SELECT * FROM dbo.og_users WHERE id=?', [(int)$actor['id']]), true)['adminRights'];
        $added = array_values(array_diff($rights, $stored['admin_rights'], $mine));
        if ($added) og_fail('You can give only the management rights you hold yourself. Not yours: '.implode(', ', array_map(fn($k) => PGR_ADMIN_RIGHTS[$k]['label'], $added)).'.', 403);
        $role = $super && $admin ? 'super_admin' : 'member';
        if ($id) {
            pgr_protect_last_manager($id,
                pgr_is_manager_state((string)$before['status'], (bool)(int)$before['login_allowed'], (bool)(int)$before['is_super_user'], (bool)(int)$before['admin_access'], $stored['admin_rights']),
                pgr_is_manager_state($status, $allowed, $super, $admin, $rights));
            og_exec('UPDATE dbo.og_users SET role=?,status=?,login_allowed=?,contact=?,notes=?,is_super_user=?,admin_access=?,rights_version=rights_version+1,version=version+1,updated_at=SYSUTCDATETIME() WHERE id=?',
                [$role,$status,$allowed?1:0,$contact,$notes,$super?1:0,$admin?1:0,$id]);
            $after = og_one('SELECT * FROM dbo.og_users WHERE id=?', [$id]);
            if ($adopted) og_audit((int)$actor['id'], $id, 'user_added', null, $after + ['method'=>'adopted']);   // she was added here; her account number came from the older OG
            else og_audit((int)$actor['id'], $id, 'user_updated', $before, $after);
        } else {
            ws_user_insert(['hrmis_id'=>$profile['hrmis_id'], 'username'=>$profile['username'], 'full_name'=>$profile['full_name'], 'department'=>$profile['department'], 'position'=>$profile['position'], 'role'=>$role,
                'status'=>$status, 'login_allowed'=>$allowed ? 1 : 0, 'contact'=>$contact, 'notes'=>$notes, 'is_super_user'=>$super ? 1 : 0, 'admin_access'=>$admin ? 1 : 0]);   // v4.6.0: the id from PGR-OG, then the workspace row
            $after = og_one('SELECT * FROM dbo.og_users WHERE hrmis_id=?', [$profile['hrmis_id']]);
            og_audit((int)$actor['id'], (int)$after['id'], 'user_added', null, $after);
        }
        $uid = (int)$after['id'];
        $written = pgr_access_write($uid, (int)$actor['id'], $acc['module_access'], $rights);
        $docWritten = pgr_doc_write($uid, (int)$actor['id'], $docRights, $docOffices);
        if ($accessChanged) og_audit((int)$actor['id'], $uid, 'access_rights_updated',
            ['super_user'=>$before ? (bool)(int)$before['is_super_user'] : false, 'administration'=>$before ? (bool)(int)$before['admin_access'] : false, 'admin_rights'=>$stored['admin_rights'], 'modules'=>$stored['modules'], 'doc_rights'=>$docStored['rights'], 'create_offices'=>$docStored['offices']],
            ['super_user'=>$super, 'administration'=>$admin, 'admin_rights'=>$written['admin_rights'], 'modules'=>$written['modules'], 'doc_rights'=>$docWritten['rights'], 'create_offices'=>$docWritten['offices']]);
        if ($assistanceRoles !== null) og_save_assistance_roles($actor, $after, $assistanceRoles);
        if ($facilitiesRoles !== null) og_save_facilities_roles($actor, $after, $facilitiesRoles);
        if ($joRoles !== null) og_save_joborders_roles($actor, $after, $joRoles);
        // phone notifications: a blocked or inactive account stops receiving them; otherwise tell the person their access changed
        if ($after['status'] !== 'active' || empty($after['login_allowed'])) push_disable_user($uid, 'sign-in access removed');
        elseif ($id && !$adopted) notify_event('access_changed', [['users', [$uid]]], null, 'me', (int)$actor['id']);   // (an added person, adopted or not, has nothing changed to be told)
        $out = og_users_with_rights(og_users_with_assistance([og_public_user($after)]))[0];
        $out['access'] = pgr_access_detail($out);
        $out['docAccess'] = pgr_doc_detail($out);
        $out['identity'] = pgr_identity_summary($out);
        return $out;
    });
}
/** Last access manager rule on archive/restore (the account's management rights are kept but stop applying). */
function og_protect_last_admin(array $before, string $status, bool $allowed): void {
    $rights = array_column(og_all('SELECT RightKey FROM dbo.PGR_AdminRights WHERE UserId=?', [(int)$before['id']]), 'RightKey');
    pgr_protect_last_manager((int)$before['id'],
        pgr_is_manager_state((string)$before['status'], (bool)(int)$before['login_allowed'], (bool)(int)$before['is_super_user'], (bool)(int)$before['admin_access'], $rights),
        pgr_is_manager_state($status, $allowed, (bool)(int)$before['is_super_user'], (bool)(int)$before['admin_access'], $rights));
}
function og_archive_user(array $actor, array $data, bool $restore): array {
    og_admin($actor, 'users');
    $id = og_id($data['id'] ?? null);
    $reason = og_text($data, 'reason', 500, true);
    return og_tx(function() use ($actor,$data,$id,$reason,$restore) {
        og_admin_lock((int)$actor['id'], 'users');
        $before = og_one('SELECT * FROM dbo.og_users WITH(UPDLOCK,HOLDLOCK) WHERE id=?', [$id]);
        if (!$before) og_fail('User not found.', 404);
        og_check_version($before, $data);
        if ($id === (int)$actor['id']) og_fail('You cannot archive your own account.', 409);
        if ($restore && $before['status'] !== 'archived') og_fail('This account is not archived.', 409);
        if (!$restore && $before['status'] === 'archived') og_fail('This account is already archived.', 409);
        $status = $restore ? 'inactive' : 'archived';
        og_protect_last_admin($before, $status, false);
        og_exec('UPDATE dbo.og_users SET status=?,login_allowed=0,rights_version=rights_version+1,version=version+1,updated_at=SYSUTCDATETIME() WHERE id=?', [$status,$id]);
        $after = og_one('SELECT * FROM dbo.og_users WHERE id=?', [$id]);
        og_audit((int)$actor['id'], $id, $restore ? 'user_restored' : 'user_archived', $before, ['user'=>$after,'reason'=>$reason]);
        push_disable_user($id, $restore ? 'account restored as inactive' : 'account archived');
        return og_public_user($after);
    });
}
/**
 * What "refresh from HRMIS" writes: the username and name always follow HRMIS; Department and Position follow the HRMIS profile TABLE only where nothing is stored yet.
 * A stored value usually came from the sign-in procedure's own row (the current one), while the table can be old, so it is never put over a stored value.
 */
function og_refresh_values(array $profile, array $before): array {
    $keep = static fn(string $field): string => trim((string)($before[$field] ?? '')) !== '' ? (string)$before[$field] : (string)($profile[$field] ?? '');
    return ['username'=>(string)$profile['username'], 'full_name'=>(string)$profile['full_name'], 'department'=>$keep('department'), 'position'=>$keep('position')];
}
function og_refresh_profile(array $actor, array $data): array {
    og_admin($actor, 'users');
    $id = og_id($data['id'] ?? null);
    $known = og_one('SELECT * FROM dbo.og_users WHERE id=?', [$id]);
    if (!$known) og_fail('User not found.', 404);
    $profile = og_hrmis_profile($known['hrmis_id'], true);
    return og_tx(function() use ($actor,$data,$id,$profile) {
        og_admin_lock((int)$actor['id'], 'users');
        $before = og_one('SELECT * FROM dbo.og_users WITH(UPDLOCK,HOLDLOCK) WHERE id=?', [$id]);
        if (!$before) og_fail('User not found.', 404);
        og_check_version($before, $data);
        if (og_one('SELECT id FROM dbo.og_users WHERE username=? AND id<>?', [$profile['username'],$id])) og_fail('The new HRMIS username conflicts with another PGR-WORKSPACE account.', 409);
        $v = og_refresh_values($profile, $before);
        og_exec('UPDATE dbo.og_users SET username=?,full_name=?,department=?,position=?,version=version+1,updated_at=SYSUTCDATETIME() WHERE id=?', [$v['username'],$v['full_name'],$v['department'],$v['position'],$id]);
        $after = og_one('SELECT * FROM dbo.og_users WHERE id=?', [$id]);
        og_audit((int)$actor['id'], $id, 'profile_synced', $before, $after);
        return og_public_user($after);
    });
}
function og_audit_list(?int $target = null, int $page = 1): array {
    $where = $target ? ' WHERE a.target_id=?' : '';
    $params = $target ? [$target] : [];
    $total = (int)og_one('SELECT COUNT(*) total FROM dbo.og_audit a'.$where, $params)['total'];
    $page = max(1, min($page, (int)ceil($total/25)));
    $rows = og_all('SELECT a.id,a.action,a.before_json,a.after_json,a.created_at,actor.full_name actor_name,target.full_name target_name FROM dbo.og_audit a LEFT JOIN dbo.og_users actor ON actor.id=a.actor_id LEFT JOIN dbo.og_users target ON target.id=a.target_id'.$where.' ORDER BY a.id DESC OFFSET ? ROWS FETCH NEXT 25 ROWS ONLY', array_merge($params, [($page-1)*25]));
    return ['rows'=>$rows,'total'=>$total,'page'=>$page];
}
function og_dashboard(array $user): array {
    // v4.0: the office-wide account numbers need Users & Access Rights, the office-wide activity needs the audit right
    if (!pgr_admin_can($user, 'users') && !pgr_admin_can($user, 'audit')) return ['stats'=>null, 'activity'=>og_audit_list((int)$user['id'])['rows']];
    if (!pgr_admin_can($user, 'audit')) return ['stats'=>og_dashboard_stats(), 'activity'=>og_audit_list((int)$user['id'])['rows']];
    if (!pgr_admin_can($user, 'users')) return ['stats'=>null, 'activity'=>array_slice(og_audit_list()['rows'],0,8)];
    return ['stats'=>og_dashboard_stats(), 'activity'=>array_slice(og_audit_list()['rows'],0,8)];
}
function og_dashboard_stats(): ?array {
    $stats = og_one("SELECT COUNT(*) total,COALESCE(SUM(CASE WHEN status='active' AND login_allowed=1 THEN 1 ELSE 0 END),0) active,COALESCE(SUM(CASE WHEN status<>'archived' AND (status='inactive' OR login_allowed=0) THEN 1 ELSE 0 END),0) inactive,COALESCE(SUM(CASE WHEN status='archived' THEN 1 ELSE 0 END),0) archived,COALESCE(SUM(CASE WHEN role='super_admin' AND status='active' AND login_allowed=1 THEN 1 ELSE 0 END),0) admins FROM dbo.og_users");
    return $stats;
}
