<?php
declare(strict_types=1);
require_once __DIR__.'/core.php';
require_once __DIR__.'/applock.php';   // v3.29: the PIN is removed; kept only so old includes still load
require_once __DIR__.'/devices.php';
require_once __DIR__.'/otp.php';   // v4.9.0: the emailed sign-in code
require_once __DIR__.'/hrmis_photos.php';   // v4.0.4: profile pictures from HRMIS
require_once __DIR__.'/people_dir.php';   // v4.5.0: dir_account_insert, the first-account write og_sync_login shares with dir_ensure_account (v4.6.0: it goes through ws_user_insert)

function og_profile(array $row): array {
    $id = og_text(['id'=>(string)($row['UsersProfileId'] ?? '')], 'id', 150, true);
    $username = og_text(['username'=>(string)($row['Username'] ?? '')], 'username', 150, true);
    // v4.14.0: a row from pgr_hrmis_people_source (it has NameExt) carries the PDS name as FullName, "FIRST M. LAST, EXT"
    $name = array_key_exists('NameExt', $row) ? trim((string)preg_replace('/\s+/u', ' ', (string)($row['FullName'] ?? '')))
        : trim(preg_replace('/\s+/u', ' ', (string)($row['FirstName'] ?? '').' '.(string)($row['MiddleName'] ?? '').' '.(string)($row['Surname'] ?? '')));
    if ($name === '') $name = trim((string)($row['FullName'] ?? ''));
    if ($name === '') og_fail('This HRMIS profile needs an employee name.', 409);
    return ['hrmis_id'=>$id, 'username'=>$username, 'full_name'=>og_text(['name'=>$name], 'name', 250, true),
        'department'=>og_text(['department'=>(string)($row['Department'] ?? '')], 'department', 250),
        'position'=>og_text(['position'=>(string)($row['Position'] ?? '')], 'position', 250)];
}
function og_hrmis_profile(string $value, bool $byId = false): array {
    $column = $byId ? 'UsersProfileId' : 'Username';
    $rows = og_all('SELECT TOP(2) UsersProfileId,Username,FirstName,MiddleName,Surname,NameExt,FullName,Department,Position FROM '.pgr_hrmis_people_source().' WHERE '.$column.'=?', [$value], 'hrmis');   // v4.14.0: names from the PDS
    if (count($rows) !== 1) og_fail('HRMIS must contain one matching employee account. Contact your HRMIS administrator.', 409);
    return og_profile($rows[0]);
}
/**
 * v4.0.7 — Position, Department and office code from the LOGIN PROCEDURE's own result row. The Tracking System sign-in reads
 * the same row the same way (office: OfficeAb / Office_Ab / OfficeCode / Office / DeptCode; name: Department / DeptName;
 * Position), so PGR-WORKSPACE now agrees with it. Columns are matched by name, any case; nothing is queried; HRMIS stays
 * read only. A column the row lacks (or leaves empty) comes back as '' — the caller then keeps what it already has.
 */
function pgr_login_row_profile(array $row): array {
    $k = array_change_key_case($row, CASE_LOWER);
    $pick = static function (array $names, int $max) use ($k): string {
        foreach ($names as $n) {
            $v = $k[strtolower($n)] ?? null;
            if (!is_scalar($v)) continue;
            $t = trim((string)preg_replace('/\s+/u', ' ', (string)$v));
            if ($t !== '' && strtoupper($t) !== 'DEFAULT') return mb_substr($t, 0, $max);
        }
        return '';
    };
    return ['office_ab'=>$pick(['OfficeAb', 'Office_Ab', 'OfficeCode', 'Office', 'DeptCode'], 100),
        'department'=>$pick(['Department', 'DeptName', 'OfficeName'], 250),
        'position'=>$pick(['Position', 'PositionTitle', 'PositionName'], 250)];
}
/**
 * The profile that og_sync_login() stores. From a password sign-in ($login = the result row's values) every field the login
 * row actually returned wins and is listed in $profile['from']; a field it did not return keeps the UsersProfile table value
 * and is NOT listed, so og_sync_login() fills it only when nothing is stored yet (a good stored value is never replaced by a
 * table value). Without a login row (portal session, an administrator adding an account) nothing is listed.
 */
function pgr_merge_login_profile(array $profile, ?array $login): array {
    $profile['office_ab'] = ''; $profile['src'] = 'table'; $profile['from'] = [];
    foreach (['office_ab', 'department', 'position'] as $f) {
        if ($login && (string)($login[$f] ?? '') !== '') { $profile[$f] = (string)$login[$f]; $profile['from'][$f] = true; $profile['src'] = 'login'; }
    }
    return $profile;
}
/** True when script 048 (og_users.office_ab) has been run. Checked once per request. */
function pgr_office_column(bool $fresh = false): bool {
    static $ok = null;
    if ($ok !== null && !$fresh) return $ok;
    try { $r = og_one("SELECT CASE WHEN COL_LENGTH(N'dbo.og_users', N'office_ab') IS NOT NULL THEN 1 ELSE 0 END AS ok"); $ok = !empty($r['ok']); }
    catch (Throwable $e) { $ok = false; }
    return $ok;
}
/** $photo (v4.0.5) receives EmpIdPic / PhotoThumbnail from the login procedure's own result row (see pgrh_from_login_row)
 *  — kept apart from the profile array so a picture can never end up in the shared PHP session (the booking page keeps
 *  the profile there). This is the only place PGR-WORKSPACE gets a picture from HRMIS: nothing else is read or changed. */
function og_hrmis_authenticate(string $username, string $password, ?array &$photo = null, ?array &$login = null): array {
    if ($username === '' || $password === '' || strlen($password) > 1024) og_fail('Enter your HRMIS username and password.', 401);
    // Same authentication procedure as the portal; never query or copy HRMIS passwords.
    $statement = og_query('{CALL [dbo].[UsersProfileLoad_AssemblyLogin1] (?, ?)}', [$username, $password], 'hrmis');
    $authenticated = null;
    try {
        do {
            $fields = sqlsrv_num_fields($statement);
            if ($fields === false) og_sql_error('HRMIS result fields');
            if ($fields > 0) {
                $row = sqlsrv_fetch_array($statement, SQLSRV_FETCH_ASSOC);
                if ($row === false) og_sql_error('HRMIS login result');
                if (is_array($row) && isset($row['FirstName']) && (isset($row['Surname']) || isset($row['LastName']))) {
                    $authenticated = $row; break;
                }
            }
            $next = sqlsrv_next_result($statement);
            if ($next === false) og_sql_error('HRMIS next result');
        } while ($next === true);
    } catch (Throwable $error) { sqlsrv_free_stmt($statement); throw $error; }
    // v4.10.2: a refused sign-in has already read every result (sqlsrv_next_result gave null); another og_finish() would ask past
    // the end, fail with IMSSP -26 and show a 503 'database operation' error in place of the wrong-password message.
    if ($authenticated) og_finish($statement); else sqlsrv_free_stmt($statement);
    if (!$authenticated) og_fail('The HRMIS username or password was not accepted.', 401);
    // v4.11.2: the person is the HRMIS account the login procedure just matched (username AND password), found by its own
    // UsersProfileId. Looking the username up alone refused everyone whose username another HRMIS account also has
    // (75 usernames on 2026-12-02, e.g. VINCE and MARIE), although DMTS lets them in.
    $hid = trim((string)($authenticated['UsersProfileId'] ?? ''));
    if ($hid === '') og_fail('HRMIS did not return the employee account. Contact your HRMIS administrator.', 409);
    $profile = og_hrmis_profile($hid, true);
    if (isset($authenticated['Username']) && strcasecmp(trim((string)$authenticated['Username']), $profile['username']) !== 0) og_fail('HRMIS returned a conflicting username.', 409);
    $photo = pgrh_from_login_row($authenticated);
    $login = pgr_login_row_profile($authenticated);   // v4.0.7: Position / Department / office from the same row
    return $profile;
}
function og_login_limit(string $username): void {
    og_tx(function() use ($username) {
        foreach (['ip:'.($_SERVER['REMOTE_ADDR'] ?? 'unknown')=>100, 'user:'.strtolower($username)=>10] as $key=>$limit) {
            $bucket = hash('sha256', $key);
            $row = og_one('SELECT attempts,CASE WHEN reset_at>SYSUTCDATETIME() THEN 1 ELSE 0 END live FROM dbo.og_login_limits WITH(UPDLOCK,HOLDLOCK) WHERE bucket=?', [$bucket]);
            if ($row && (int)$row['live'] && (int)$row['attempts'] >= $limit) og_fail('Too many sign-in attempts. Please wait 15 minutes.', 429);
            if (!$row) og_exec('INSERT INTO dbo.og_login_limits(bucket,attempts,reset_at) VALUES (?,1,DATEADD(minute,15,SYSUTCDATETIME()))', [$bucket]);
            elseif (!(int)$row['live']) og_exec('UPDATE dbo.og_login_limits SET attempts=1,reset_at=DATEADD(minute,15,SYSUTCDATETIME()) WHERE bucket=?', [$bucket]);
            else og_exec('UPDATE dbo.og_login_limits SET attempts=attempts+1 WHERE bucket=?', [$bucket]);
        }
        og_exec('DELETE FROM dbo.og_login_limits WHERE reset_at<DATEADD(day,-1,SYSUTCDATETIME())');
    });
}
/**
 * v4.0.4 — open sign-in: PGR-WORKSPACE is its own system and every employee with an HRMIS account may sign in (HRMIS
 * decides who has an account). The first sign-in creates an ordinary account (member: the default modules, no Super
 * User, no Administration, no management rights). An account an administrator made Inactive or archived becomes Active
 * again at the next sign-in, as an ordinary member: Super User, Administration and every management or document right
 * stop applying until an administrator gives them again (the stored choices are kept, so they show in the editor).
 * Sign-in never changes module access. To keep someone out, their HRMIS account must be deactivated.
 * v4.6.0: with workspace_database on, a person the older OG made after the copy (she is in PGR-OG's og_users, not in the workspace yet) is first copied into the workspace as an ordinary member, with her own id
 * (ws_adopt_user); a new person's id comes from PGR-OG, then the workspace row is written with it (ws_user_insert), in this one transaction.
 */
function og_sync_login(array $profile, string $method): array {
    return og_tx(function() use ($profile, $method) {
        // Serialize account administration and bootstrap decisions on one existing row.
        $meta = og_one('SELECT super_admin_initialized FROM dbo.og_meta WITH(UPDLOCK,HOLDLOCK) WHERE id=1');
        if (!$meta) og_fail('OG database setup is incomplete.', 503);
        ws_adopt_user($profile['hrmis_id'], $profile['username']);   // v4.6.0: a person the older OG made (in PGR-OG's table, not in the workspace yet) is copied into the workspace first, as an ordinary member
        $old = og_one('SELECT * FROM dbo.og_users WITH(UPDLOCK,HOLDLOCK) WHERE hrmis_id=?', [$profile['hrmis_id']]);
        // Only this named, authenticated HRMIS identity can initialize Super Admin.
        // The old configurable first-admin and self-registration flags are ignored.
        $bootstrap = !(int)$meta['super_admin_initialized'] && strcasecmp($profile['username'], 'pgr.gov.admin') === 0;
        $collision = og_one('SELECT id FROM dbo.og_users WHERE username=? AND hrmis_id<>?', [$profile['username'], $profile['hrmis_id']]);
        if ($collision) og_fail('This username is linked to another PGR-WORKSPACE account. Contact your administrator.', 409);
        // Sign-in / HRMIS sync only refreshes the employee details. Super User, Administration, module access and
        // management rights are never given here (except the one-time bootstrap of the first administrator).
        $pgr = pgr_flag_columns();
        $office = pgr_office_column();   // v4.0.7: og_users.office_ab (script 048); without it Position / Department still work
        $event = 'sign_in';
        if (!$old) {
            dir_account_insert($profile, $bootstrap, $pgr, $office);   // v4.5.0: the one place that makes a first account (app/people_dir.php), shared with dir_ensure_account; v4.6.0: id from PGR-OG, then the workspace row
            if (!$bootstrap) $event = 'account_created';
        } else {
            // v4.0.7: a password sign-in brings the login row's Position / Department / office and they win; a sign-in without
            // that row (portal session) only fills what is still empty, so a good stored value is never replaced by a table value.
            $keep = static fn(string $field, string $new, string $stored): string => !empty($profile['from'][$field]) ? $new : ($stored !== '' ? $stored : $new);
            $dept = $keep('department', (string)$profile['department'], (string)($old['department'] ?? ''));
            $pos = $keep('position', (string)$profile['position'], (string)($old['position'] ?? ''));
            $ofc = $keep('office_ab', (string)($profile['office_ab'] ?? ''), (string)($old['office_ab'] ?? ''));
            // back from Inactive / archived / sign-in turned off: an ordinary member again (never a returning administrator)
            $returning = !$bootstrap && ($old['status'] !== 'active' || empty($old['login_allowed']));
            $demote = $returning && ($old['role'] === 'super_admin' || ($pgr && (!empty($old['is_super_user']) || !empty($old['admin_access']))));
            og_exec('UPDATE dbo.og_users SET username=?,full_name=?,department=?,position=?,'.($office ? 'office_ab=?,' : '')
                .($bootstrap && $pgr ? 'is_super_user=1,admin_access=1,' : '').($demote && $pgr ? 'is_super_user=0,admin_access=0,' : '')
                .(($bootstrap || $returning) && $pgr ? 'rights_version=rights_version+1,' : '')
                .'role=?,status=N\'active\',login_allowed=1,version=version+1,updated_at=SYSUTCDATETIME() WHERE id=?', array_merge([
                $profile['username'], $profile['full_name'], $dept, $pos], $office ? [$ofc] : [], [$bootstrap ? 'super_admin' : ($demote ? 'member' : $old['role']), $old['id']],
            ));
            if ($returning) { $event = 'account_reactivated'; $removed = og_returning_reset((int)$old['id']); }
        }
        if ($bootstrap) {
            og_exec('UPDATE dbo.og_meta SET super_admin_initialized=1 WHERE id=1');
            if (pgr_installed()) {   // the first administrator gets every management right (later changes are made in Users & Access Rights)
                $bid = (int)og_one('SELECT id FROM dbo.og_users WHERE hrmis_id=?', [$profile['hrmis_id']])['id'];
                foreach (array_keys(PGR_ADMIN_RIGHTS) as $right)
                    og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.PGR_AdminRights WHERE UserId=? AND RightKey=?) INSERT dbo.PGR_AdminRights(UserId,RightKey,GrantedBy) VALUES (?,?,NULL)', [$bid, $right, $bid, $right]);
            }
        }
        $user = og_one('SELECT * FROM dbo.og_users WHERE hrmis_id=?', [$profile['hrmis_id']]);
        og_exec('UPDATE dbo.og_users SET last_login_at=SYSUTCDATETIME() WHERE id=?', [$user['id']]);
        if ($event !== 'sign_in') og_audit(null, (int)$user['id'], $event, $old, ['method'=>$method, 'role'=>$user['role'], 'status'=>'active', 'by'=>'open sign-in'] + (isset($removed) ? ['removed'=>$removed] : []));   // made by the sign-in itself
        og_audit((int)$user['id'], (int)$user['id'], $bootstrap ? 'super_admin_initialized' : 'sign_in', $bootstrap ? $old : null, ['method'=>$method,'role'=>$user['role']]);
        return og_public_user(og_one('SELECT * FROM dbo.og_users WHERE id=?', [$user['id']]));
    });
}
/**
 * A returning account (it was Inactive, archived or had sign-in off) comes back as an ordinary user: besides Super User
 * and Administration (cleared by the caller), its roles inside Donations, Facility Scheduler and Job Orders are switched
 * off (rows kept, IsActive = 0, so an administrator sees and can give them again) and it leaves a saved Today management
 * list. Returns what was removed, for the audit row. Runs inside the sign-in transaction.
 */
function og_returning_reset(int $userId): array {
    $removed = [];
    foreach (['OGAR_Access'=>'donations', 'OGFB_Access'=>'facilities', 'OGJO_Access'=>'joborders'] as $table => $label) {
        if (!(og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.$table', N'U') IS NULL THEN 0 ELSE 1 END AS t")['t'] ?? 0)) continue;
        $roles = array_column(og_all("SELECT RoleName FROM dbo.$table WHERE ActorId=? AND IsActive=1", [(string)$userId]), 'RoleName');
        if ($roles) { og_exec("UPDATE dbo.$table SET IsActive=0 WHERE ActorId=? AND IsActive=1", [(string)$userId]); $removed[$label] = $roles; }
    }
    if (og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.OGI_Settings', N'U') IS NULL THEN 0 ELSE 1 END AS t")['t'] ?? 0) {
        $row = og_one("SELECT Value FROM dbo.OGI_Settings WITH(UPDLOCK,HOLDLOCK) WHERE KeyName=N'management'");
        $ids = $row && trim((string)$row['Value']) !== '' ? (array)json_decode((string)$row['Value'], true) : [];
        $keep = array_values(array_filter(array_map('intval', $ids), fn($i) => $i > 0 && $i !== $userId));
        if (count($keep) !== count(array_filter(array_map('intval', $ids), fn($i) => $i > 0))) {
            og_exec("UPDATE dbo.OGI_Settings SET Value=?, UpdatedAt=SYSUTCDATETIME(), UpdatedBy=NULL WHERE KeyName=N'management'", [json_encode($keep)]);   // stays an explicit list (empty = nobody), as Today settings save it
            $removed['management_list'] = true;
        }
    }
    return $removed;
}
function og_set_session(array $user): void {
    $_SESSION[og_sk('og_user_id')] = (int)$user['id'];
    $_SESSION[og_sk('og_hrmis_id')] = $user['hrmis_id'];
    $_SESSION[og_sk('og_username')] = $user['username'];
    $_SESSION[og_sk('og_last_active')] = time();
    $_SESSION[og_sk('og_csrf')] = bin2hex(random_bytes(32));
    unset($_SESSION[og_sk('og_signed_out')]);
}
function og_portal_identity(bool $respectSignOut = true): ?array {
    if (!og_config()['reuse_portal_session'] || ($respectSignOut && !empty($_SESSION[og_sk('og_signed_out')])) || ($_SESSION['logged_in'] ?? false) !== true) return null;
    $id = (string)($_SESSION['ess_employee_id'] ?? '');
    $name = trim((string)($_SESSION['ess_username'] ?? ''));
    // Only reuse an HRMIS-backed portal identity. A DMTS-local D: account is not an HRMIS proof.
    if (!str_starts_with($id, 'U:') || $name === '') return null;
    if (isset($_SESSION['username']) && strcasecmp(trim((string)$_SESSION['username']), $name) !== 0) return null;
    return ['hrmis_id'=>substr($id, 2), 'username'=>$name];
}
function og_user(bool $allowPortal = true): array {
    og_session_start();
    og_installed();
    $phone = ogdev_session_guard();   // phone app with a remembered phone: stays signed in (website keeps the idle sign-out)
    if (!empty($_SESSION[og_sk('og_user_id')])) {
        $last = (int)($_SESSION[og_sk('og_last_active')] ?? 0);
        if (!$phone && $last < time() - (int)og_config()['idle_timeout']) {
            unset($_SESSION[og_sk('og_user_id')], $_SESSION[og_sk('og_hrmis_id')], $_SESSION[og_sk('og_username')]);
            $_SESSION[og_sk('og_signed_out')] = true;
            og_fail('Your PGR-WORKSPACE session has expired. Please sign in again.', 401);
        }
        $user = og_one('SELECT * FROM dbo.og_users WHERE id=?', [(int)$_SESSION[og_sk('og_user_id')]]);
        if (!$user || $user['hrmis_id'] !== ($_SESSION[og_sk('og_hrmis_id')] ?? '') || $user['status'] !== 'active' || empty($user['login_allowed'])) {
            // made Inactive / archived by an administrator while signed in (or the row changed): this session ends; the
            // person may sign in again with HRMIS (open sign-in), as an ordinary member
            unset($_SESSION[og_sk('og_user_id')], $_SESSION[og_sk('og_hrmis_id')], $_SESSION[og_sk('og_username')]);
            $_SESSION[og_sk('og_signed_out')] = true;
            og_fail('Your PGR-WORKSPACE session has ended. Please sign in again.', 401);
        }
        if (empty($_SESSION[og_sk('og_imp_by')])) {   // v4.9.12: an impersonation session is not the portal's identity
            $portal = og_portal_identity();
            if ($portal && $portal['hrmis_id'] !== $user['hrmis_id']) og_fail('The portal is signed in as another employee. Sign out of PGR-WORKSPACE and sign in again.', 401);
        }
        otp_gate($user);   // v4.9.0: the emailed sign-in code (once a day per device)
        $_SESSION[og_sk('og_last_active')] = time();
        $user = og_public_user($user);
        $GLOBALS['og_current_role'] = (string)$user['role'];
        $GLOBALS['og_current_user_id'] = (int)$user['id'];   // v4.0 phase 2: delegated document rights apply to the signed-in person only
        pgr_guard_request($user);   // a module turned off for this account is refused on every endpoint of that module
        return $user;
    }
    $portal = $allowPortal ? og_portal_identity() : null;
    if ($portal) {
        $profile = og_hrmis_profile($portal['hrmis_id'], true);
        if (strcasecmp($profile['username'], $portal['username']) !== 0) og_fail('The portal identity changed. Sign in with HRMIS again.', 401);
        $user = og_sync_login($profile, 'portal_session');
        og_set_session($user);
        otp_gate($user);   // v4.9.0: an automatic sign-in from the portal / DMTS session also needs the day's code
        $GLOBALS['og_current_role'] = (string)($user['role'] ?? '');
        $GLOBALS['og_current_user_id'] = (int)($user['id'] ?? 0);
        pgr_guard_request($user);
        return $user;
    }
    og_fail('Please sign in to PGR-WORKSPACE.', 401);
}
function og_login(array $data): array {
    og_installed();
    $username = og_text($data, 'username', 150, true);
    $password = $data['password'] ?? '';
    if (!is_string($password) || $password === '' || strlen($password) > 1024) og_fail('Enter your HRMIS password.', 401);
    og_login_limit($username);
    $photo = null; $login = null;
    $profile = pgr_merge_login_profile(og_hrmis_authenticate($username, $password, $photo, $login), $login);   // v4.0.7: the login row's Position / Department / office
    $portal = og_portal_identity(false);
    if ($portal && $portal['hrmis_id'] !== $profile['hrmis_id']) og_fail('The portal is signed in as another employee. Sign out of the portal before switching accounts.', 409);
    $user = og_sync_login($profile, 'hrmis');
    og_exec('DELETE FROM dbo.og_login_limits WHERE bucket=?', [hash('sha256', 'user:'.strtolower($username))]);
    if (!session_regenerate_id(true)) og_fail('PHP could not renew the session. Please try again.', 503);
    og_set_session($user);
    $_SESSION[og_sk('og_ao_due')] = (int)$user['id'];   // v4.11.0: a correct HRMIS password - the one-time account check may be due (app/account_once.php)
    unset($_SESSION[og_sk('og_otp_ok')]);   // v4.9.0: every sign-in is checked again (a device trusted today passes at once)
    $otpTo = otp_needed($user);
    if ($otpTo !== '') {
        $_SESSION[og_sk('og_otp_pending')] = (int)$user['id'];
        if (!otp_live((int)$user['id'])) { try { otp_send($user, $otpTo); } catch (OgError $e) { error_log('PGR OTP at sign-in: '.$e->getMessage()); } }   // the code page says what happened and offers a new code
    }
    og_release_session();   // the shared session is not held while HRMIS is read (the portal and DMTS share it)
    pgrh_sync_user((int)$user['id'], (string)$user['hrmis_id'], $photo);   // v4.0.5: the HRMIS picture from the login result (best effort, never fails the sign-in)
    if ($otpTo !== '') return ['otp'=>true];
    return ['redirect'=>'./'];
}
/**
 * Sends a signed-out visitor to the sign-in page and brings them back to the same screen afterwards. The screen is in
 * the part after # (never sent to the server), so a small page reads it in the browser. Only OG's own pages are allowed.
 */
function og_login_redirect(string $page): never {
    if (!in_array($page, ['dashboard.php', 'mobile.php'], true)) $page = 'dashboard.php';
    header('Content-Type: text/html; charset=utf-8');
    $p = json_encode($page);
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Sign in · PGR-WORKSPACE</title>'
        .'<script>var h=(location.hash||"").replace(/[^A-Za-z0-9#\/_-]/g,"").slice(0,81),p='.$p.',n=p==="dashboard.php"?(h.length>1?h:""):p+h;location.replace("./"+(n?"?next="+encodeURIComponent(n):""));</script>'
        .'<p style="font-family:system-ui,sans-serif;padding:24px"><a href="./">Sign in to PGR-WORKSPACE</a></p>';
    exit;
}
function og_logout(): void {
    // Keep the portal/DMTS identity intact. OG sign-out suppresses automatic portal reuse.
    foreach (['og_user_id','og_hrmis_id','og_username','og_last_active'] as $key) unset($_SESSION[og_sk($key)]);
    $_SESSION[og_sk('og_signed_out')] = true;
    $_SESSION[og_sk('og_csrf')] = bin2hex(random_bytes(32));
    otp_forget_session();   // v4.9.0
    ogdev_forget_this();   // a phone that signs out is forgotten (it must sign in with HRMIS again)
}
