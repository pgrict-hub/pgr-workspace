<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.11.0 - one-time account check (decision of 2026-12-02).
 *   After a correct HRMIS username + password sign-in (og_login sets the session mark og_ao_due), the person is asked once to
 *   check their account: a new HRMIS password and their email address. Saving the same values counts as done and changes nothing.
 *   It cannot be skipped; once saved (WS_AccountCheck, script 071) it never shows again.
 *   - Password: HRMIS's own dbo.UsersProfileChangePassword (the approved exception, see app/password.php).
 *   - Email: HRMIS's dbo.UsersProfileChangeEmail, which changes only EmailAddress (approved 2026-12-02; the HRMIS owner installs it,
 *     hrmis/HRMIS_UsersProfileChangeEmail.sql). Until it is installed the email is shown, not editable.
 *     dbo.UsersProfileUpdate is never used: it overwrites every column of the person's HRMIS row.
 *   - Username (approved 2026-12-02): HRMIS's dbo.UsersProfileChangeUsername changes only UsersProfile.Username, in ONE transaction with
 *     the Tracking System (PGR-DMTS users + portal_employees), GAD (GadUsers) and PGR-WORKSPACE (og_users), which find people by it,
 *     so nobody loses their DMTS / GAD account, office or documents. Legal is left alone (own accounts and passwords). 3-50 characters.
 *   - Skip: nothing changes, it counts as done.
 *   - Portal sign-ins (no password typed here) and "Sign in as" never show it. Nothing is asked while signed in as someone else.
 *   - The current password is asked again in the pop-up (it is never kept after sign-in); 5 wrong tries in 15 minutes stop it for
 *     15 minutes (shared with My Profile > Change password). Every change and wrong try goes to the account history, never a password.
 */
require_once __DIR__.'/password.php';

const AO_EMAIL_MAX = 100;
const AO_USER_RE = '/^[A-Za-z0-9._-]{3,50}$/';   // 50 = the Tracking System's users.username size
/* Where a username lives (the same SQL Server, so one transaction covers them all). A test may define these first. */
if (!defined('AO_HRMIS')) define('AO_HRMIS', '[OPAD-HRMIS].[dbo]');
if (!defined('AO_GAD'))   define('AO_GAD', '[PGR-GAD].[dbo]');
function ao_dmts(): string {
    if (defined('AO_DMTS')) return AO_DMTS;
    $db = trim((string)(og_config()['dmts_database'] ?? ''));
    return $db === '' ? '' : '['.str_replace(']', ']]', $db).'].[dbo]';
}

function ao_t(): string {
    if (!ws_enabled()) og_fail('The account check needs the PGR-WORKSPACE database (workspace_database in connection.php).', 503);
    return ws_catalog().'dbo.WS_AccountCheck';
}
function ao_ready(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    if (!ws_enabled()) return $ok = false;
    try { $r = og_one("/*pgr-raw*/ SELECT CASE WHEN OBJECT_ID(N'".ao_t()."', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ok"); return $ok = !empty($r['ok']); }
    catch (Throwable $e) { return $ok = false; }
}
/** HRMIS's username procedure is installed and the Tracking System link is on (a rename must reach DMTS too). */
function ao_username_ready(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    if (ao_dmts() === '') return $ok = false;
    try { $r = og_one("/*pgr-raw*/ SELECT CASE WHEN OBJECT_ID(N'".AO_HRMIS.".[UsersProfileChangeUsername]', N'P') IS NOT NULL THEN 1 ELSE 0 END AS ok"); return $ok = !empty($r['ok']); }
    catch (Throwable $e) { return $ok = false; }
}
/** HRMIS's email procedure is installed (read only). */
function ao_email_ready(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try { $r = og_one("/*pgr-raw*/ SELECT CASE WHEN OBJECT_ID(N'".AO_HRMIS.".[UsersProfileChangeEmail]', N'P') IS NOT NULL THEN 1 ELSE 0 END AS ok"); return $ok = !empty($r['ok']); }
    catch (Throwable $e) { return $ok = false; }
}
function ao_impersonating(): bool { return function_exists('imp_active') ? imp_active() : !empty($_SESSION[og_sk('og_imp_by')] ?? null); }
function ao_done(int $uid): bool { return (bool)og_one('/*pgr-raw*/ SELECT 1 AS d FROM '.ao_t().' WHERE UserId=?', [$uid]); }

/** Called by og_login() after a correct HRMIS password (session still open). */
function ao_mark_due(int $uid): void { $_SESSION[og_sk('og_ao_due')] = $uid; }

/** Is the check due for this person in this session? */
function ao_due(array $user): bool {
    $uid = (int)$user['id'];
    if ((int)($_SESSION[og_sk('og_ao_due')] ?? 0) !== $uid || ao_impersonating() || !ao_ready()) return false;
    if (trim((string)($user['hrmis_id'] ?? '')) === '' || trim((string)($user['username'] ?? '')) === '') return false;
    if (ao_done($uid)) { unset($_SESSION[og_sk('og_ao_due')]); return false; }
    return true;
}

/** The person's own HRMIS email (read only; '' when none). */
function ao_email(array $user): string {
    $r = og_one('/*pgr-raw*/ SELECT TOP (1) LTRIM(RTRIM(ISNULL(EmailAddress, N\'\'))) AS e FROM '.AO_HRMIS.'.[UsersProfile] WHERE UsersProfileId=?', [(string)$user['hrmis_id']]);
    return (string)($r['e'] ?? '');
}
function ao_state(array $user): array {
    if (!ao_due($user)) return ['due'=>false];
    $email = ao_email($user);
    return ['due'=>true, 'username'=>(string)$user['username'], 'username_editable'=>ao_username_ready(), 'email'=>$email, 'email_editable'=>ao_email_ready(),
            'email_required'=>ao_email_ready() && $email === '', 'min_password'=>PW_MIN];
}

function ao_valid_email(string $e): bool {
    return $e !== '' && mb_strlen($e) <= AO_EMAIL_MAX && filter_var($e, FILTER_VALIDATE_EMAIL) !== false && !preg_match('/[\s,;<>]/', $e);
}

/** Runs HRMIS's email procedure for this person only. */
function ao_run_email(string $hid, string $password, string $email): array {
    return og_one('/*pgr-raw*/ SET NOCOUNT ON; DECLARE @S BIT, @C BIT, @M NVARCHAR(500);
        EXEC '.AO_HRMIS.'.[UsersProfileChangeEmail] @UsersProfileId=?, @Password=?, @NewEmail=?, @Success=@S OUTPUT, @Changed=@C OUTPUT, @Message=@M OUTPUT;
        SELECT @S AS Success, @C AS Changed, @M AS Message; SET NOCOUNT OFF;', [$hid, $password, $email])
        ?? ['Success'=>0, 'Changed'=>0, 'Message'=>'HRMIS did not answer.'];
}

/**
 * Renames the person in ONE transaction: HRMIS (its own procedure, which checks the password), the Tracking System
 * (users + portal_employees), GAD and PGR-WORKSPACE. Any refusal or error rolls every system back. Legal is not touched:
 * it has its own accounts and passwords and never asks HRMIS. Returns [old, new] or null when nothing changed.
 */
function ao_rename(array $user, string $password, string $new): ?array {
    $uid = (int)$user['id']; $hid = (string)$user['hrmis_id']; $dm = ao_dmts();
    if ($dm === '') og_fail('The username cannot be changed while the Tracking System link is off.', 503);
    return og_tx(function () use ($uid, $hid, $dm, $password, $new): ?array {
        $r = og_one('/*pgr-raw*/ SET NOCOUNT ON; DECLARE @S BIT, @C BIT, @O NVARCHAR(100), @M NVARCHAR(500);
            EXEC '.AO_HRMIS.'.[UsersProfileChangeUsername] @UsersProfileId=?, @Password=?, @NewUsername=?, @Success=@S OUTPUT, @Changed=@C OUTPUT, @OldUsername=@O OUTPUT, @Message=@M OUTPUT;
            SELECT @S AS Success, @C AS Changed, @O AS OldUsername, @M AS Message; SET NOCOUNT OFF;', [$hid, $password, $new]);
        if (!$r || empty($r['Success'])) og_fail(trim((string)($r['Message'] ?? '')) ?: 'HRMIS did not change the username.', 422);
        if (empty($r['Changed'])) return null;
        $old = (string)$r['OldUsername'];
        $clash = static fn(string $sql, array $p): bool => (bool)og_one('/*pgr-raw*/ '.$sql, $p);
        // the new name must not already belong to someone else in the systems that follow it
        if ($clash('SELECT TOP (1) 1 AS x FROM '.$dm.'.[users] WITH (UPDLOCK, HOLDLOCK) WHERE username=? AND username<>?', [$new, $old]))
            og_fail('This username is already used by another account in the Tracking System (DMTS). Choose another.', 422);
        if ($clash('SELECT TOP (1) 1 AS x FROM '.AO_GAD.'.[GadUsers] WITH (UPDLOCK, HOLDLOCK) WHERE username=? AND username<>?', [$new, $old]))
            og_fail('This username is already used by another account in GAD. Choose another.', 422);
        if ($clash('SELECT TOP (1) 1 AS x FROM dbo.og_users WITH (UPDLOCK, HOLDLOCK) WHERE username=? AND id<>?', [$new, $uid]))
            og_fail('This username is already used by another PGR-WORKSPACE account. Choose another.', 422);
        $n = [];
        $n['dmts'] = og_exec_n('/*pgr-raw*/ UPDATE '.$dm.'.[users] SET username=? WHERE username=?', [$new, $old]);
        $n['dmts_portal'] = og_exec_n('/*pgr-raw*/ UPDATE '.$dm.'.[portal_employees] SET username=? WHERE id=?', [$new, 'U:'.$hid]);
        $n['gad'] = og_exec_n('/*pgr-raw*/ UPDATE '.AO_GAD.'.[GadUsers] SET username=? WHERE username=?', [$new, $old]);
        $n['workspace'] = og_exec_n('UPDATE dbo.og_users SET username=? WHERE id=?', [$new, $uid]);
        if ($n['dmts'] > 1 || $n['gad'] > 1) og_fail('More than one account matched the old username. Nothing was changed; please contact the ICT office.', 409);
        og_audit($uid, $uid, 'username_changed', ['username'=>$old], ['username'=>$new, 'by'=>'account check', 'renamed'=>$n]);
        return [$old, $new];
    });
}

function ao_mask(string $e): string { return function_exists('otp_mask') ? otp_mask($e) : ($e === '' ? '' : '***'); }

/** Saves the check: email first (checked with the current password), then the password. */
function ao_save(array $user, array $d): array {
    $uid = (int)$user['id'];
    $hid = trim((string)$user['hrmis_id']);
    if (!ao_due($user)) return ['done'=>true, 'password_changed'=>false, 'email_changed'=>false];
    if (pw_recent($uid, 'pw_failed') >= PW_FAILS) og_fail('Too many wrong current passwords. Wait 15 minutes, then try again.', 429);
    $current = pw_field($d, 'current', 'your current password');
    $new = is_string($d['new'] ?? null) ? (string)$d['new'] : '';
    $again = is_string($d['confirm'] ?? null) ? (string)$d['confirm'] : '';
    $emailIn = is_string($d['email'] ?? null) ? trim((string)$d['email']) : '';
    $userIn = is_string($d['username'] ?? null) ? trim((string)$d['username']) : '';
    if (mb_strlen($new) > PW_MAX || mb_strlen($again) > PW_MAX) og_fail('The password is too long (at most '.PW_MAX.' characters).', 422);
    $pwWanted = $new !== '' && $new !== $current;   // the same password as now: nothing to change
    if ($pwWanted) {
        if ($new !== $again) og_fail('The new passwords do not match.', 422);
        if (mb_strlen($new) < PW_MIN) og_fail('The new password must be at least '.PW_MIN.' characters.', 422);
    }
    $emailNow = ao_email($user);
    $emailWanted = false;
    if (ao_email_ready()) {
        if ($emailIn === '' && $emailNow === '') og_fail('Enter your email address. It is where your sign-in codes are sent.', 422);
        if ($emailIn !== '' && $emailIn !== $emailNow) {
            if (!ao_valid_email($emailIn)) og_fail('Enter a valid email address.', 422);
            $emailWanted = true;
        }
    }

    $userNow = (string)$user['username'];
    $userWanted = false;
    if ($userIn !== '' && $userIn !== $userNow) {   // the same username as now: nothing to change
        if (!ao_username_ready()) og_fail('The username cannot be changed yet. Leave it as it is.', 422);
        if (!preg_match(AO_USER_RE, $userIn)) og_fail('A username has 3 to 50 characters: letters, numbers, dot, underscore or hyphen.', 422);
        $userWanted = true;
    }

    // 1. the current password, with HRMIS's own login procedure (read only)
    try { $p = og_hrmis_authenticate((string)$user['username'], $current); }
    catch (OgError $e) {
        if ($e->status === 401) { og_audit($uid, $uid, 'pw_failed', null, ['why'=>'current password (account check)']); og_fail('Your current password is not correct.', 422); }
        throw $e;
    }
    if ((string)$p['hrmis_id'] !== $hid) og_fail('HRMIS returned a different employee. Nothing was changed.', 409);

    // 2. the email (while the current password is still the password)
    $emailChanged = false;
    if ($emailWanted) {
        try { $r = ao_run_email($hid, $current, $emailIn); }
        catch (Throwable $e) {
            error_log('PGR account check (HRMIS email procedure): '.get_class($e).' '.$e->getMessage());
            og_fail('The email address could not be changed in HRMIS. Nothing was changed; please try again later.', 503);
        }
        if (empty($r['Success'])) og_fail(trim((string)($r['Message'] ?? '')) ?: 'HRMIS did not change the email address.', 422);
        $emailChanged = !empty($r['Changed']);
        if ($emailChanged) og_audit($uid, $uid, 'email_changed', ['email'=>ao_mask($emailNow)], ['email'=>ao_mask($emailIn), 'by'=>'account check']);
    }

    // 3. the username: HRMIS, the Tracking System, GAD and PGR-WORKSPACE together, or none of them
    $userChanged = false;
    if ($userWanted) {
        try { $rn = ao_rename($user, $current, $userIn); }
        catch (OgError $e) { throw new OgError(($emailChanged ? 'Your email address was changed. ' : '').$e->getMessage(), $e->status); }
        catch (Throwable $e) {
            error_log('PGR account check (rename): '.get_class($e).' '.$e->getMessage());
            og_fail(($emailChanged ? 'Your email address was changed, but the username' : 'The username').' could not be changed. Nothing else was changed; please try again.', 503);
        }
        if ($rn) {
            $userChanged = true;
            $_SESSION[og_sk('og_username')] = $rn[1];
            foreach (['username', 'ess_username'] as $k) if (isset($_SESSION[$k]) && strcasecmp((string)$_SESSION[$k], $rn[0]) === 0) $_SESSION[$k] = $rn[1];   // the DMTS / portal sign-in shared with this session
        }
    }

    // 4. the password (HRMIS's own procedure, as My Profile does)
    $pwChanged = false;
    if ($pwWanted) {
        try { $r = pw_run_change($hid, $current, $new, $again); }
        catch (Throwable $e) {
            error_log('PGR account check (HRMIS password procedure): '.get_class($e).' '.$e->getMessage());
            og_fail(($emailChanged || $userChanged ? 'Your other changes were saved, but the password' : 'The password').' could not be changed in HRMIS. Please try again.', 503);
        }
        if (!$r || empty($r['Success'])) {
            $msg = trim((string)($r['Message'] ?? '')) ?: 'HRMIS did not change the password.';
            og_fail(($emailChanged || $userChanged ? 'Your other changes were saved. ' : '').$msg, 422);
        }
        $pwChanged = true;
        $at = time();
        og_audit($uid, $uid, 'pw_changed', null, ['by'=>'account check', 'at'=>$at]);
        otp_after_password_change($user, $at);
    }
    $current = $new = $again = '';

    // 5. done, once
    og_exec('/*pgr-raw*/ IF NOT EXISTS (SELECT 1 FROM '.ao_t().' WITH (UPDLOCK, HOLDLOCK) WHERE UserId=?) INSERT INTO '.ao_t().' (UserId, PasswordChanged, EmailChanged, UsernameChanged) VALUES (?, ?, ?, ?)',
        [$uid, $uid, $pwChanged ? 1 : 0, $emailChanged ? 1 : 0, $userChanged ? 1 : 0]);
    og_audit($uid, $uid, 'account_checked', null, ['password_changed'=>$pwChanged, 'email_changed'=>$emailChanged, 'username_changed'=>$userChanged]);
    unset($_SESSION[og_sk('og_ao_due')]);
    return ['done'=>true, 'password_changed'=>$pwChanged, 'email_changed'=>$emailChanged, 'username_changed'=>$userChanged, 'username'=>$userChanged ? $userIn : $userNow];
}

/** Skip (decision of 2026-12-02): nothing changes, no password is needed, and it counts as done - the pop-up is not shown again. */
function ao_skip(array $user): array {
    $uid = (int)$user['id'];
    if (!ao_due($user)) return ['done'=>true, 'password_changed'=>false, 'email_changed'=>false, 'skipped'=>false];
    og_exec('/*pgr-raw*/ IF NOT EXISTS (SELECT 1 FROM '.ao_t().' WITH (UPDLOCK, HOLDLOCK) WHERE UserId=?) INSERT INTO '.ao_t().' (UserId) VALUES (?)', [$uid, $uid]);
    og_audit($uid, $uid, 'account_check_skipped', null, null);
    unset($_SESSION[og_sk('og_ao_due')]);
    return ['done'=>true, 'password_changed'=>false, 'email_changed'=>false, 'skipped'=>true];
}

/** account_once.php - GET: is the check due? POST JSON {csrf, current, new, confirm, email} saves it; {csrf, skip:true} skips it. */
function ao_handle(): never {
    og_headers();
    og_json_endpoint();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    try {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        og_session_start();
        $user = og_user();
        if ($method === 'GET') { $out = ao_state($user); og_release_session(); og_reply($out); }
        if ($method !== 'POST') { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
        $data = og_input(4096);
        og_csrf($data);
        if (ao_impersonating()) og_fail('You are signed in as another person. The account check is only for your own account.', 403);
        $out = ($data['skip'] ?? false) === true ? ao_skip($user) : ao_save($user, $data);
        og_release_session();
        $parts = array_keys(array_filter(['username'=>!empty($out['username_changed']), 'password'=>!empty($out['password_changed']), 'email address'=>!empty($out['email_changed'])]));
        $msg = !empty($out['skipped']) ? 'Nothing was changed.' : ($parts ? 'Saved: your new '.implode(' and ', $parts).'.'.(!empty($out['username_changed']) ? ' Sign in with '.$out['username'].' from now on, also in DMTS and GAD.' : '') : 'Thank you, your account is checked.');
        og_reply($out, $msg);
    } catch (Throwable $e) { og_error($e); }
}
