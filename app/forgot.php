<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.9.3 - Forgot password: sign in with a code sent to the HRMIS email (decisions of 2026-11-28).
 *   - The person types their HRMIS username AND email (always both: 16 HRMIS addresses are shared by more than one account).
 *   - When both belong to the same HRMIS account, a 6-digit code goes to that address (the same address the sign-in code uses:
 *     UsersProfile.EmailAddress, else the personal data sheet's Email). The reply is the same whether or not they match, so the
 *     page never tells a stranger which usernames or addresses exist.
 *   - The right code signs the person in like a password sign-in (any HRMIS employee: the first time it makes their account), counts
 *     as today's emailed sign-in code and trusts this device for 24 hours.
 *   - Sign-in only: HRMIS's only password procedure needs the old password, so the password itself is not changed here.
 *   - Limits: a code works 10 minutes and 5 tries; one request a minute per browser; per username 10 requests and per network
 *     address 100 (sign-ins included) in 15 minutes.
 *   HRMIS is read only here. The code is kept only as a keyed hash in the PHP session, never in the database or a log.
 */

const FP_CODE_SECONDS = 600;
const FP_TRIES = 5;
const FP_RESEND_GAP = 60;
const FP_SENT_MSG = 'If the username and email belong to the same HRMIS account, we emailed a 6-digit code to the email addresses on file for it. It works for 10 minutes.';

/** Mails a code when $username and $email belong to one HRMIS account. Says nothing either way. */
function fp_send(string $username, string $email): void {
    $last = (int)($_SESSION[og_sk('og_fp_sent_at')] ?? 0);
    if ($last > time() - FP_RESEND_GAP) og_fail('A code was requested less than a minute ago. Check your email (also Spam), or wait a moment.', 429);
    if (!otp_mail_ready()) og_fail('Email is not set up on this server, so a code cannot be sent. Ask the ICT office for help.', 503);
    og_login_limit('forgot:'.$username);   // 10 per username, 100 per network address in 15 minutes (shared with sign-in)
    $_SESSION[og_sk('og_fp_sent_at')] = time();
    unset($_SESSION[og_sk('og_fp')]);   // an older code stops working
    try { $profile = og_hrmis_profile($username); }
    catch (OgError $e) { if ($e->status !== 409) throw $e; fp_audit(null, 'fp_no_match', ['why'=>'username']); return; }
    $addresses = otp_emails(['hrmis_id'=>$profile['hrmis_id']]);   // v4.19.0: UsersProfile and personal data sheet addresses; the typed one may be any of them
    $typedOk = false;
    foreach ($addresses as $a) if (strcasecmp($a, $email) === 0) { $typedOk = true; break; }
    if (!$typedOk) {
        fp_audit(fp_account_id($profile['hrmis_id']), 'fp_no_match', ['why'=>$addresses ? 'email' : 'no email in HRMIS']);
        return;
    }
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    if (!function_exists('og_send_mail')) require_once __DIR__.'/mailer.php';
    $name = trim((string)$profile['full_name']);
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1f2a33;line-height:1.5">'
        .'<p>Good day'.($name !== '' ? ', '.htmlspecialchars($name, ENT_QUOTES, 'UTF-8') : '').'.</p>'
        .'<p>Someone asked to sign in to PGR-WORKSPACE without the password (Forgot password). Your code is:</p>'
        .'<p style="font-size:28px;font-weight:700;letter-spacing:6px;margin:12px 0">'.$code.'</p>'
        .'<p>It works for 10 minutes. It signs you in only; your HRMIS password stays the same. To get a new password, ask the HR or ICT office.</p>'
        .'<p style="color:#5b6770">If this was not you, do not share this code and tell the ICT office.</p>'
        .'<p style="color:#5b6770">Provincial Government of Romblon - PGR-WORKSPACE</p></div>';
    $text = "Your PGR-WORKSPACE code (Forgot password) is $code\nIt works for 10 minutes and signs you in only; your HRMIS password stays the same.\nIf this was not you, do not share this code and tell the ICT office.";
    $sent = [];
    foreach ($addresses as $to) {
        $r = og_send_mail($to, 'PGR-WORKSPACE sign-in code (forgot password)', $html, $text);
        if (($r['status'] ?? '') === 'sent') $sent[] = $to;
        else error_log('PGR forgot password mail: '.(string)($r['error'] ?? $r['status'] ?? 'failed'));
    }
    if (!$sent) og_fail('The code could not be emailed right now. Try again in a moment, or ask the ICT office.', 503);
    $_SESSION[og_sk('og_fp')] = ['hid'=>$profile['hrmis_id'], 'user'=>$profile['username'], 'exp'=>time() + FP_CODE_SECONDS, 'tries'=>0,
        'hash'=>hash_hmac('sha256', 'FP|'.$profile['hrmis_id'].'|'.$code, otp_key())];
    fp_audit(fp_account_id($profile['hrmis_id']), 'fp_sent', ['to'=>otp_mask_all($sent)]);
}

/** Checks the code and signs the person in. */
function fp_verify(string $code): array {
    $c = $_SESSION[og_sk('og_fp')] ?? null;
    if (!is_array($c)) og_fail('Ask for a code first.', 410);
    if ((int)$c['exp'] <= time()) { unset($_SESSION[og_sk('og_fp')]); og_fail('This code has expired. Ask for a new code.', 410); }
    if ((int)$c['tries'] >= FP_TRIES) { unset($_SESSION[og_sk('og_fp')]); og_fail('Too many wrong codes. Ask for a new code.', 429); }
    $code = (string)preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6 || !hash_equals((string)$c['hash'], hash_hmac('sha256', 'FP|'.$c['hid'].'|'.$code, otp_key()))) {
        $c['tries'] = (int)$c['tries'] + 1; $_SESSION[og_sk('og_fp')] = $c;
        fp_audit(fp_account_id((string)$c['hid']), 'fp_failed', ['tries'=>$c['tries']]);
        $left = FP_TRIES - $c['tries'];
        if ($left <= 0) { unset($_SESSION[og_sk('og_fp')]); og_fail('Too many wrong codes. Ask for a new code.', 429); }
        og_fail('That code is not right. '.$left.' '.($left === 1 ? 'try' : 'tries').' left.', 422);
    }
    unset($_SESSION[og_sk('og_fp')], $_SESSION[og_sk('og_fp_sent_at')]);
    // the same account as when the code was sent (HRMIS read again, read only)
    $profile = og_hrmis_profile((string)$c['hid'], true);
    if (strcasecmp($profile['username'], (string)$c['user']) !== 0) og_fail('The HRMIS account changed. Ask for a new code.', 409);
    $portal = og_portal_identity(false);
    if ($portal && $portal['hrmis_id'] !== $profile['hrmis_id']) og_fail('The portal is signed in as another employee. Sign out of the portal before switching accounts.', 409);
    $user = og_sync_login($profile, 'email_code');   // like a password sign-in (makes the account the first time)
    og_exec('DELETE FROM dbo.og_login_limits WHERE bucket=?', [hash('sha256', 'user:'.strtolower('forgot:'.$profile['username']))]);
    if (!session_regenerate_id(true)) og_fail('PHP could not renew the session. Please try again.', 503);
    og_set_session($user);
    // the emailed code is today's sign-in code too: this device is trusted for 24 hours
    $_SESSION[og_sk('og_otp_ok')] = (int)$user['id'];
    $_SESSION[og_sk('og_otp_at')] = $_SESSION[og_sk('og_otp_checked')] = time();
    unset($_SESSION[og_sk('og_otp_pending')], $_SESSION[og_sk('og_otp')]);
    otp_trust_set($user);
    fp_audit((int)$user['id'], 'fp_signed_in', ['trusted_hours'=>OTP_TRUST_SECONDS / 3600]);
    return $user;
}

function fp_account_id(string $hid): ?int {
    try { $r = og_one('SELECT id FROM dbo.og_users WHERE hrmis_id=?', [$hid]); return $r ? (int)$r['id'] : null; }
    catch (Throwable $e) { return null; }
}
function fp_audit(?int $uid, string $action, array $detail): void {
    try { og_audit($uid, $uid, $action, null, $detail); } catch (Throwable $e) { error_log('PGR forgot password audit: '.$e->getMessage()); }
}

/** forgot.php (POST: csrf, action=send|verify|cancel, username, email, code, next). */
function fp_handle(): never {
    og_headers();
    og_json_endpoint();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); og_fail('Use the sign-in page.', 405); }
        og_session_start();
        og_installed();
        $data = og_input(4096);
        og_csrf($data);
        $action = og_text($data, 'action', 20, true);
        if ($action === 'cancel') { unset($_SESSION[og_sk('og_fp')]); og_reply(['ok'=>true]); }
        if ($action === 'send') {
            $username = og_text($data, 'username', 150, true);
            $email = og_text($data, 'email', 254, true);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) og_fail('Enter a valid email address.', 422);
            fp_send($username, $email);
            og_reply(['sent'=>true], FP_SENT_MSG);
        }
        if ($action === 'verify') {
            fp_verify(og_text($data, 'code', 12, true));
            $next = og_safe_next(is_string($data['next'] ?? null) ? $data['next'] : '');
            og_release_session();
            og_reply(['redirect'=>$next !== '' ? $next : './'], 'Signed in.');
        }
        og_fail('Unknown action.', 400);
    } catch (Throwable $e) { og_error($e); }
}
