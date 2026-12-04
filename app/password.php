<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.9.2 - My Profile: Change password (decisions of 2026-11-28).
 *   The password is the employee's HRMIS password (the same for the portal, DMTS and PGR-WORKSPACE). It is changed exactly the way DMTS2
 *   changes it (dmts2/change_password.php): through HRMIS's own procedure dbo.UsersProfileChangePassword, for the signed-in person only.
 *   This is the one approved exception to the HRMIS read-only rule: PGR-WORKSPACE never changes that procedure, a table, or anybody
 *   else's password.
 *   Safeguards DMTS2 does not have:
 *     - CSRF token; the signed-in person only (their own HRMIS id from the account, never one sent by the browser).
 *     - The current password is checked first with HRMIS's login procedure (read only); only then is the change procedure run.
 *     - 5 wrong current passwords in 15 minutes stop further tries for 15 minutes.
 *     - Every change and every wrong try is written to the account history (never a password).
 *     - After a change, other browsers and phones must enter a new emailed sign-in code (app/otp.php); this one stays signed in.
 *   Password rule kept the same as DMTS2 (decision): at least 3 characters. At most 200 (HRMIS's parameter size).
 */

const PW_MIN = 3;
const PW_MAX = 200;
const PW_FAILS = 5;

function pw_recent(int $uid, string $action): int {
    return (int)(og_one("SELECT COUNT(*) AS n FROM dbo.og_audit WHERE actor_id=? AND action=? AND created_at > DATEADD(minute, -15, SYSUTCDATETIME())", [$uid, $action])['n'] ?? 0);
}
function pw_field(array $d, string $k, string $label): string {
    $v = $d[$k] ?? '';
    if (!is_string($v) || $v === '') og_fail('Enter '.$label.'.', 422);
    if (mb_strlen($v) > PW_MAX) og_fail('The password is too long (at most '.PW_MAX.' characters).', 422);
    return $v;
}

/** Runs HRMIS's procedure and returns the row that holds Success / Message (any other result set the procedure sends is skipped). */
function pw_run_change(string $hid, string $old, string $new, string $confirm): ?array {
    $st = og_query('SET NOCOUNT ON; DECLARE @S BIT, @M NVARCHAR(500);
        EXEC [dbo].[UsersProfileChangePassword] @UsersProfileId=?, @OldPassword=?, @NewPassword=?, @ConfirmNewPassword=?, @Success=@S OUTPUT, @Message=@M OUTPUT;
        SELECT @S AS Success, @M AS Message;', [$hid, $old, $new, $confirm], 'hrmis');
    $found = null;
    try {
        do {
            $fields = sqlsrv_num_fields($st);
            if ($fields === false) og_sql_error('HRMIS password result fields');
            if ($fields > 0) {
                while (($row = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC)) !== null) {
                    if ($row === false) og_sql_error('HRMIS password result');
                    if (array_key_exists('Success', $row) && array_key_exists('Message', $row)) $found = $row;
                }
            }
            $next = sqlsrv_next_result($st);
            if ($next === false) og_sql_error('HRMIS password next result');
        } while ($next === true);
    } finally { sqlsrv_free_stmt($st); }
    return $found;
}

/** Changes the signed-in person's own HRMIS password. */
function pw_change(array $user, array $d): array {
    $uid = (int)$user['id'];
    $hid = trim((string)($user['hrmis_id'] ?? ''));
    if ($hid === '' || trim((string)($user['username'] ?? '')) === '') og_fail('Your account is not linked to HRMIS, so the password cannot be changed here.', 409);
    if (pw_recent($uid, 'pw_failed') >= PW_FAILS) og_fail('Too many wrong current passwords. Wait 15 minutes, then try again.', 429);
    $old = pw_field($d, 'current', 'your current password');
    $new = pw_field($d, 'new', 'a new password');
    $confirm = pw_field($d, 'confirm', 'the new password again');
    if ($new !== $confirm) og_fail('The new passwords do not match.', 422);
    if (mb_strlen($new) < PW_MIN) og_fail('The new password must be at least '.PW_MIN.' characters.', 422);
    if ($new === $old) og_fail('The new password is the same as the current one.', 422);

    // 1. the current password, with HRMIS's own login procedure (read only)
    try { $p = og_hrmis_authenticate((string)$user['username'], $old); }
    catch (OgError $e) {
        if ($e->status === 401) {
            og_audit($uid, $uid, 'pw_failed', null, ['why'=>'current password']);
            og_fail('Your current password is not correct.', 422);
        }
        throw $e;
    }
    if ((string)$p['hrmis_id'] !== $hid) og_fail('HRMIS returned a different employee. The password was not changed.', 409);

    // 2. the change, with HRMIS's own procedure (the one DMTS2 runs), for this person's HRMIS id only
    try {
        $r = pw_run_change($hid, $old, $new, $confirm);
    } catch (Throwable $e) {
        error_log('PGR change password (HRMIS procedure): '.get_class($e).' '.$e->getMessage());
        og_fail('The password could not be changed in HRMIS. If this keeps happening, ask the ICT office to allow PGR-WORKSPACE to run the HRMIS password change (dbo.UsersProfileChangePassword).', 503);
    }
    $old = $new = $confirm = '';
    if (!$r || empty($r['Success'])) {
        $msg = trim((string)($r['Message'] ?? '')) ?: 'HRMIS did not change the password.';
        og_audit($uid, $uid, 'pw_failed', null, ['why'=>mb_substr($msg, 0, 120)]);
        og_fail($msg, 422);
    }
    $at = time();
    og_audit($uid, $uid, 'pw_changed', null, ['by'=>'self', 'at'=>$at]);
    otp_after_password_change($user, $at);   // other devices need a new emailed code; this one stays trusted
    return ['changed'=>true];
}

/** password.php (POST JSON: csrf, current, new, confirm). */
function pw_handle(): never {
    og_headers();
    og_json_endpoint();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); og_fail('Method not allowed.', 405); }
        og_session_start();
        $data = og_input(4096);
        og_csrf($data);
        $user = og_user();   // signed in, with today's sign-in code
        $out = pw_change($user, $data);
        og_release_session();
        og_reply($out, 'Password changed. Use it for PGR-WORKSPACE, the employee portal and DMTS.');
    } catch (Throwable $e) { og_error($e); }
}
