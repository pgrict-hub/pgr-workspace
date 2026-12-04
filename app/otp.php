<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.9.0 — a one-time sign-in code sent by email (decisions of 2026-11-27).
 *   - Everyone, on every way into PGR-WORKSPACE (sign-in page, the shared portal/DMTS session, the remembered phone app): og_user() asks
 *     for the code before any page or API answers.
 *   - The code: 6 digits, valid 10 minutes, 5 wrong tries, at most 5 codes in 15 minutes (one a minute). Kept only as a keyed hash in the
 *     PHP session; never stored in the database or written to a log.
 *   - After the right code this browser / phone is trusted for 24 hours (a signed, HTTP-only cookie tied to the account): no code again
 *     until then. Signing out keeps the day's trust for the same person on the same device; another person still needs their own code.
 *   - v4.19.0: the addresses are read from HRMIS (UsersProfile.EmailAddress AND the personal data sheet's Email) — read only.
 *   - No email address in HRMIS: the person signs in without a code and "otp_no_email" is written to the account history for the
 *     administrators (decision: let in, flag). Outgoing email switched off: no code can be sent, so none is asked (logged).
 * No database change: the account history (og_audit) holds otp_sent / otp_verified / otp_failed / otp_no_email.
 */

const OTP_ON = true;
const OTP_CODE_SECONDS = 600;
const OTP_TRIES = 5;
const OTP_TRUST_SECONDS = 86400;
const OTP_OFF_KEY = 'ws_otp_off_until';   // v4.9.10: dbo.OGFB_Settings row; 0 or missing = codes on
const OTP_FOREVER = 4102444800;           // "until an administrator turns it on" (year 2100)

/* ------------------------------------------------------------------ v4.9.10: Administration switch */
/** When the code was switched off until (unix time); 0 = on. A missing or unreadable setting means ON. */
function otp_off_until(bool $fresh = false): int {
    static $v = null;
    if ($v !== null && !$fresh) return $v;
    $v = 0;
    try { $r = og_one('SELECT Value FROM dbo.OGFB_Settings WHERE KeyName=?', [OTP_OFF_KEY]); $v = max(0, (int)($r['Value'] ?? 0)); }
    catch (Throwable $e) { error_log('PGR OTP switch: '.$e->getMessage()); $v = 0; }
    return $v;
}
/** True when the emailed sign-in code is asked (the constant and the Administration switch both on). */
function otp_on(): bool { return OTP_ON && otp_off_until() <= time(); }
function otp_switch_state(): array {
    $u = otp_off_until(true); $on = OTP_ON && $u <= time();
    return ['on'=>$on, 'until'=>(!$on && OTP_ON && $u < OTP_FOREVER) ? gmdate('c', $u) : null, 'forever'=>OTP_ON && !$on && $u >= OTP_FOREVER, 'codeOff'=>!OTP_ON, 'mail'=>otp_mail_ready()];
}
/** Turns the code on, or off for 1, 8 or 24 hours or until turned on (hours 0). Recorded in og_audit. */
function otp_switch(array $actor, array $d): array {
    $on = !empty($d['on']); $hours = (int)($d['hours'] ?? 8);
    if (!$on && !in_array($hours, [0, 1, 8, 24], true)) og_fail('Choose when the code turns back on.', 422);
    $until = $on ? 0 : ($hours === 0 ? OTP_FOREVER : time() + $hours * 3600);
    $before = otp_switch_state();
    og_exec('UPDATE dbo.OGFB_Settings SET Value=?, UpdatedBy=?, UpdatedAt=SYSUTCDATETIME() WHERE KeyName=?', [(string)$until, (string)$actor['id'], OTP_OFF_KEY]);
    og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.OGFB_Settings WHERE KeyName=?) INSERT dbo.OGFB_Settings(KeyName,Value,UpdatedBy) VALUES(?,?,?)', [OTP_OFF_KEY, OTP_OFF_KEY, (string)$until, (string)$actor['id']]);
    $after = otp_switch_state();
    og_audit((int)$actor['id'], null, 'otp_switched', ['on'=>$before['on'], 'until'=>$before['until']], ['on'=>$after['on'], 'until'=>$after['until'], 'forever'=>$after['forever']]);
    return $after;
}
const OTP_RESEND_GAP = 60;
const OTP_SENDS_PER_15 = 5;

function otp_key(): string {
    $c = og_config();
    return hash('sha256', 'PGROTP1|'.($c['server'] ?? '').'|'.($c['database'] ?? '').'|'.($c['password'] ?? '').'|'.($c['otp_secret'] ?? $c['cert_secret'] ?? $c['jo_secret'] ?? ''), true);
}
function otp_b64(string $raw): string { return rtrim(strtr(base64_encode($raw), '+/', '-_'), '='); }
function otp_unb64(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/'), true); }
function otp_cookie_name(): string { return preg_replace('/[^A-Za-z0-9_]/', '', (string)(og_config()['session_name'] ?? 'OG')).'_TRUST_'.substr(og_sk(''), 4, 12); }
function otp_secure(): bool { return function_exists('ogdev_secure') ? ogdev_secure() : (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off'); }
function otp_audit(int $uid, string $action, array $detail = []): void { try { og_audit($uid, $uid, $action, null, $detail); } catch (Throwable $e) { error_log('PGR OTP audit: '.$e->getMessage()); } }

/* ------------------------------------------------------------------ the day's trust of this device */
function otp_trust_value(int $uid, string $hrmis, int $exp, string $nonce, ?int $issued = null): string {
    $body = otp_b64((string)json_encode(['u'=>$uid, 'h'=>$hrmis, 'e'=>$exp, 'n'=>$nonce, 'i'=>$issued ?? time()]));
    return $body.'.'.otp_b64(hash_hmac('sha256', 'TRUST|'.$body, otp_key(), true));
}
function otp_trusted(array $user): bool {
    $v = (string)($_COOKIE[otp_cookie_name()] ?? '');
    if ($v === '' || strlen($v) > 600 || !str_contains($v, '.')) return false;
    [$body, $sig] = explode('.', $v, 2);
    if (!hash_equals(otp_b64(hash_hmac('sha256', 'TRUST|'.$body, otp_key(), true)), $sig)) return false;
    $d = json_decode(otp_unb64($body), true);
    if (!is_array($d) || (int)($d['u'] ?? 0) !== (int)$user['id'] || (string)($d['h'] ?? '') !== (string)$user['hrmis_id'] || (int)($d['e'] ?? 0) <= time()) return false;
    // v4.9.2: a device trusted before the latest password change must enter a new code (older cookies have no 'i': issued = expiry - a day)
    $issued = isset($d['i']) ? (int)$d['i'] : (int)$d['e'] - OTP_TRUST_SECONDS;
    return $issued >= otp_pw_changed_at((int)$user['id']);
}
/** v4.9.2: Unix time of the person's latest password change made in PGR-WORKSPACE (0 when none). Read from the account history. */
function otp_pw_changed_at(int $uid): int {
    static $cache = [];
    if (array_key_exists($uid, $cache)) return $cache[$uid];
    try {
        $r = og_one("SELECT TOP (1) after_json FROM dbo.og_audit WHERE actor_id=? AND action=N'pw_changed' ORDER BY created_at DESC", [$uid]);
        $d = $r ? json_decode((string)$r['after_json'], true) : null;
        return $cache[$uid] = is_array($d) ? (int)($d['at'] ?? 0) : 0;
    } catch (Throwable $e) { error_log('PGR OTP password check: '.$e->getMessage()); return 0; }
}
/** v4.9.2: after the person changed their password here: this device stays signed in and trusted for a new day; every other
 *  browser or phone (an open session or a day's trust cookie from before the change) must enter a new emailed code. */
function otp_after_password_change(array $user, int $at): void {
    $uid = (int)$user['id'];
    $_SESSION[og_sk('og_otp_ok')] = $uid;
    $_SESSION[og_sk('og_otp_at')] = $at;
    $_SESSION[og_sk('og_otp_checked')] = $at;
    if (headers_sent() || PHP_SAPI === 'cli') return;
    $exp = $at + OTP_TRUST_SECONDS;
    setcookie(otp_cookie_name(), otp_trust_value($uid, (string)$user['hrmis_id'], $exp, otp_b64(random_bytes(9)), $at), ['expires'=>$exp, 'path'=>'/', 'secure'=>otp_secure(), 'httponly'=>true, 'samesite'=>'Lax']);
}
function otp_trust_set(array $user): void {
    if (headers_sent() || PHP_SAPI === 'cli') return;
    $exp = time() + OTP_TRUST_SECONDS;
    setcookie(otp_cookie_name(), otp_trust_value((int)$user['id'], (string)$user['hrmis_id'], $exp, otp_b64(random_bytes(9))), ['expires'=>$exp, 'path'=>'/', 'secure'=>otp_secure(), 'httponly'=>true, 'samesite'=>'Lax']);
}

/* ------------------------------------------------------------------ the address and the mail */
/**
 * v4.19.0: every distinct valid email address HRMIS holds for the person ([] when none), at most 3: UsersProfile.EmailAddress first, then the
 * personal data sheet's Email (dbo.PDS_PersonalInfo, linked by UseUsersProfileID). A value holding several addresses ("a@x.com; b@y.com")
 * counts each one. Read only. The sign-in code is sent to each of them.
 */
function otp_emails(array $user): array {
    $hid = trim((string)($user['hrmis_id'] ?? ''));
    if ($hid === '') return [];
    $raw = [];
    foreach (['SELECT TOP (1) LTRIM(RTRIM(EmailAddress)) AS e FROM dbo.UsersProfile WHERE UsersProfileId=?',
              'SELECT LTRIM(RTRIM(Email)) AS e FROM dbo.PDS_PersonalInfo WHERE UseUsersProfileID=? AND NULLIF(LTRIM(RTRIM(Email)), \'\') IS NOT NULL ORDER BY PersonalInfoId'] as $sql) {
        try { foreach (og_all($sql, [$hid], 'hrmis') as $r) $raw[] = (string)($r['e'] ?? ''); } catch (Throwable $ex) { /* this source cannot be read: the other one is still used */ }
    }
    $out = [];
    foreach ($raw as $v) {
        foreach (preg_split('/[;,]+/u', $v) ?: [] as $piece) {
            $a = trim($piece);
            if ($a === '' || !filter_var($a, FILTER_VALIDATE_EMAIL)) continue;
            $out[strtolower($a)] ??= $a;
            if (count($out) >= 3) break 2;
        }
    }
    return array_values($out);
}
/** The first address ('' when none): what "the person has an email" is judged on. */
function otp_email(array $user): string { return otp_emails($user)[0] ?? ''; }
/** "ab***@x.com" or "ab***@x.com and cd***@y.com" (three: "a, b and c"): every address a code went to, each masked. */
function otp_mask_all(array $emails): string {
    $m = array_map('otp_mask', array_values($emails));
    return count($m) > 1 ? implode(', ', array_slice($m, 0, -1)).' and '.end($m) : (string)($m[0] ?? '');
}
function otp_mask(string $email): string {
    [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
    $keep = mb_substr($name, 0, min(2, max(1, mb_strlen($name) - 1)));
    return $keep.str_repeat('*', max(3, mb_strlen($name) - mb_strlen($keep))).'@'.$domain;
}
function otp_mail_ready(): bool {
    try { if (!function_exists('og_mail_enabled')) require_once __DIR__.'/mailer.php'; return og_mail_enabled(); }
    catch (Throwable $e) { error_log('PGR OTP mail settings: '.$e->getMessage()); return false; }
}

/* ------------------------------------------------------------------ the gate (og_user) */
/** Called by og_user() for every signed-in request. Returns when the person may continue; otherwise asks for the code (401). */
function otp_gate(array $user): void {
    if (!empty($_SESSION[og_sk('og_imp_by')])) return;   // v4.9.12: an impersonation session never asks the person being tested for a code
    if (!otp_on()) return;   // v4.9.10: also the Administration switch; the session is not marked, so the code is asked again once it is back on
    $uid = (int)$user['id'];
    if ((int)($_SESSION[og_sk('og_otp_ok')] ?? 0) === $uid) {
        // v4.9.2: every 5 minutes, a session signed in before a password change made on another device loses its sign-in code
        $now = time();
        if ((int)($_SESSION[og_sk('og_otp_checked')] ?? 0) > $now - 300) return;
        $_SESSION[og_sk('og_otp_checked')] = $now;
        if (!isset($_SESSION[og_sk('og_otp_at')])) { $_SESSION[og_sk('og_otp_at')] = $now; return; }   // sessions from before v4.9.2
        if (otp_pw_changed_at($uid) <= (int)$_SESSION[og_sk('og_otp_at')]) return;
        unset($_SESSION[og_sk('og_otp_ok')], $_SESSION[og_sk('og_otp_at')]);
    }
    if (otp_needed($user) === '') return;
    $_SESSION[og_sk('og_otp_pending')] = $uid;
    og_fail('Enter the sign-in code sent to your email.', 401);
}
/** '' when no code is needed now (the session is then marked), else the address the code goes to. */
function otp_needed(array $user): string {
    $uid = (int)$user['id'];
    $ok = function () use ($uid): string { $_SESSION[og_sk('og_otp_ok')] = $uid; $_SESSION[og_sk('og_otp_at')] = $_SESSION[og_sk('og_otp_checked')] = time(); unset($_SESSION[og_sk('og_otp_pending')], $_SESSION[og_sk('og_otp')]); return ''; };
    if (!otp_on()) return '';   // v4.9.10: switched off in Administration (the session is not marked)
    if (otp_trusted($user)) return $ok();
    if (!otp_mail_ready()) { error_log('PGR OTP: outgoing email is switched off, so no sign-in code is asked.'); return $ok(); }
    $email = otp_email($user);
    if ($email === '') { otp_audit($uid, 'otp_no_email', ['note'=>'No email address in HRMIS: signed in without a code.']); return $ok(); }
    return $email;
}
/** The account waiting for its code in this session, or null. */
function otp_pending_user(): ?array {
    $uid = (int)($_SESSION[og_sk('og_user_id')] ?? 0);
    if (!$uid || (int)($_SESSION[og_sk('og_otp_pending')] ?? 0) !== $uid) return null;
    $u = og_one('SELECT * FROM dbo.og_users WHERE id=?', [$uid]);
    if (!$u || $u['hrmis_id'] !== ($_SESSION[og_sk('og_hrmis_id')] ?? '') || $u['status'] !== 'active' || empty($u['login_allowed'])) return null;
    return $u;
}

/* ------------------------------------------------------------------ sending and checking */
/** A live code is already waiting (not expired, tries left). */
function otp_live(int $uid): bool {
    $c = $_SESSION[og_sk('og_otp')] ?? null;
    return is_array($c) && (int)$c['uid'] === $uid && (int)$c['exp'] > time() && (int)$c['tries'] < OTP_TRIES;
}
/** Sends a new code to every address HRMIS has for the person (v4.19.0). Returns the masked addresses it reached. */
function otp_send(array $user, string $email): string {
    $uid = (int)$user['id'];
    $last = (int)($_SESSION[og_sk('og_otp_sent_at')] ?? 0);
    if ($last > time() - OTP_RESEND_GAP) og_fail('A code was sent less than a minute ago. Check your email (also Spam), or wait a moment before asking for another.', 429);
    $recent = (int)(og_one("SELECT COUNT(*) AS n FROM dbo.og_audit WHERE actor_id=? AND action=N'otp_sent' AND created_at > DATEADD(minute, -15, SYSUTCDATETIME())", [$uid])['n'] ?? 0);
    if ($recent >= OTP_SENDS_PER_15) og_fail('Too many codes were sent. Wait 15 minutes, then try again.', 429);
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    if (!function_exists('og_send_mail')) require_once __DIR__.'/mailer.php';
    $name = trim((string)($user['full_name'] ?? ''));
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1f2a33;line-height:1.5">'
        .'<p>Good day'.($name !== '' ? ', '.htmlspecialchars($name, ENT_QUOTES, 'UTF-8') : '').'.</p>'
        .'<p>Your PGR-WORKSPACE sign-in code is:</p>'
        .'<p style="font-size:28px;font-weight:700;letter-spacing:6px;margin:12px 0">'.$code.'</p>'
        .'<p>It works for 10 minutes. After you enter it, this device will not ask again for 24 hours.</p>'
        .'<p style="color:#5b6770">If you did not try to sign in, do not share this code. Someone may know your HRMIS password: change it and tell the ICT office.</p>'
        .'<p style="color:#5b6770">Provincial Government of Romblon - PGR-WORKSPACE</p></div>';
    $text = "Your PGR-WORKSPACE sign-in code is $code\nIt works for 10 minutes. After you enter it, this device will not ask again for 24 hours.\nIf you did not try to sign in, do not share this code and change your HRMIS password.";
    $emails = otp_emails($user) ?: [$email];   // v4.19.0: the same code goes to every address HRMIS has (UsersProfile and the personal data sheet)
    $sent = [];
    foreach ($emails as $to) {
        $r = og_send_mail($to, 'PGR-WORKSPACE sign-in code', $html, $text);
        if (($r['status'] ?? '') === 'sent') $sent[] = $to;
        else error_log('PGR OTP mail: '.(string)($r['error'] ?? $r['status'] ?? 'failed'));
    }
    if (!$sent) og_fail('The sign-in code could not be emailed right now. Try again in a moment, or tell the ICT office.', 503);
    $_SESSION[og_sk('og_otp')] = ['uid'=>$uid, 'hash'=>hash_hmac('sha256', $uid.'|'.$code, otp_key()), 'exp'=>time() + OTP_CODE_SECONDS, 'tries'=>0];
    $_SESSION[og_sk('og_otp_sent_at')] = time();
    otp_audit($uid, 'otp_sent', ['to'=>otp_mask_all($sent)]);
    return otp_mask_all($sent);
}
/** Checks a typed code. True = signed in (the session is renewed and the device trusted for a day). */
function otp_verify(array $user, string $code): bool {
    $uid = (int)$user['id'];
    $c = $_SESSION[og_sk('og_otp')] ?? null;
    if (!is_array($c) || (int)$c['uid'] !== $uid) og_fail('Send a new code first.', 410);
    if ((int)$c['exp'] <= time()) { unset($_SESSION[og_sk('og_otp')]); og_fail('This code has expired. Send a new code.', 410); }
    if ((int)$c['tries'] >= OTP_TRIES) { unset($_SESSION[og_sk('og_otp')]); og_fail('Too many wrong codes. Send a new code.', 429); }
    $code = (string)preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6 || !hash_equals((string)$c['hash'], hash_hmac('sha256', $uid.'|'.$code, otp_key()))) {
        $c['tries'] = (int)$c['tries'] + 1; $_SESSION[og_sk('og_otp')] = $c;
        otp_audit($uid, 'otp_failed', ['tries'=>$c['tries']]);
        $left = OTP_TRIES - $c['tries'];
        if ($left <= 0) { unset($_SESSION[og_sk('og_otp')]); og_fail('Too many wrong codes. Send a new code.', 429); }
        og_fail('That code is not right. '.$left.' '.($left === 1 ? 'try' : 'tries').' left.', 422);
    }
    unset($_SESSION[og_sk('og_otp')], $_SESSION[og_sk('og_otp_pending')], $_SESSION[og_sk('og_otp_sent_at')]);
    if (!session_regenerate_id(true)) og_fail('PHP could not renew the session. Please try again.', 503);
    $_SESSION[og_sk('og_otp_ok')] = $uid;
    $_SESSION[og_sk('og_otp_at')] = $_SESSION[og_sk('og_otp_checked')] = time();
    $_SESSION[og_sk('og_last_active')] = time();
    otp_trust_set($user);
    otp_audit($uid, 'otp_verified', ['trusted_hours'=>OTP_TRUST_SECONDS / 3600]);
    return true;
}
/** Sign-out: the code state of this session goes (the day's trust cookie stays: it is tied to this person only). */
function otp_forget_session(): void {
    unset($_SESSION[og_sk('og_otp')], $_SESSION[og_sk('og_otp_pending')], $_SESSION[og_sk('og_otp_ok')], $_SESSION[og_sk('og_otp_sent_at')], $_SESSION[og_sk('og_otp_at')], $_SESSION[og_sk('og_otp_checked')]);
}
/** The sign-in page's code step: ['to'=>masked address, 'error'=>''] — a code is sent when none is waiting. Call with the session open. */
function otp_page_state(array $user): array {
    $email = otp_needed($user);
    if ($email === '') return [];
    $_SESSION[og_sk('og_otp_pending')] = (int)$user['id'];
    if (otp_live((int)$user['id'])) return ['to'=>otp_mask_all(otp_emails($user) ?: [$email]), 'error'=>'', 'sent'=>false];
    try { return ['to'=>otp_send($user, $email), 'error'=>'', 'sent'=>true]; }
    catch (OgError $e) { return ['to'=>otp_mask_all(otp_emails($user) ?: [$email]), 'error'=>$e->getMessage(), 'sent'=>false]; }
}

/* ------------------------------------------------------------------ otp.php */
function otp_handle(): never {
    og_headers();
    og_json_endpoint();
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); og_fail('Use the sign-in page.', 405); }
        og_session_start();
        $data = og_input();
        og_csrf($data);
        $action = og_text($data, 'action', 20, true);
        if ($action === 'cancel') { og_logout(); og_reply(['redirect'=>'index.php'], 'Signed out.'); }
        $user = otp_pending_user();
        if (!$user) og_fail('Sign in again to receive a code.', 401);
        if ($action === 'send') {
            $email = otp_needed($user);
            if ($email === '') og_reply(['redirect'=>'./'], 'Signed in.');
            og_reply(['to'=>otp_send($user, $email)], 'A new code was sent.');
        }
        if ($action === 'verify') {
            otp_verify($user, og_text($data, 'code', 12, true));
            $next = og_safe_next(is_string($data['next'] ?? null) ? $data['next'] : '');
            og_reply(['redirect'=>$next !== '' ? $next : './'], 'Signed in.');
        }
        og_fail('Unknown action.', 400);
    } catch (Throwable $e) { og_error($e); }
}
