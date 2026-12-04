<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.9.12 - "Sign in as" (impersonation) for testing, inside Administration.
 *   An administrator (Administration + Users & Access Rights) can open a session AS another non-administrator account,
 *   without that person's password, to test what they see and do (for example each approver in a Leave / Travel request).
 *   Safety: it NEVER reveals or needs a password; it cannot target another administrator; the real administrator's identity
 *   is kept so a session can always be returned; a banner shows the whole time; every start and end is written to og_audit.
 *   HRMIS stays read-only; no HRMIS password is read anywhere.
 *   Session keys (og_sk): og_imp_by (admin id), og_imp_by_hrmis, og_imp_by_username, og_imp_by_name, og_imp_at.
 */

/** True while this session is acting as someone else. */
function imp_active(): bool { return !empty($_SESSION[og_sk('og_imp_by')]); }

/** The banner state for the app: who you are acting as, and who you really are. */
function imp_state(array $user): array {
    if (!imp_active()) return ['on'=>false];
    return ['on'=>true, 'as_name'=>(string)($user['full_name'] ?? 'this account'), 'as_id'=>(int)($user['id'] ?? 0),
        'by_name'=>(string)($_SESSION[og_sk('og_imp_by_name')] ?? 'an administrator'), 'since'=>(int)($_SESSION[og_sk('og_imp_at')] ?? 0)];
}

/** Accounts the administrator may act as: a name/username search; administrators are shown but cannot be chosen. */
function imp_search(string $q): array {
    $q = trim($q);
    $where = ["status='active'", 'login_allowed=1'];
    $params = [];
    if ($q !== '') { $where[] = '(username LIKE ? OR full_name LIKE ? OR department LIKE ? OR position LIKE ?)'; array_push($params, og_like($q), og_like($q), og_like($q), og_like($q)); }
    $rows = og_all('SELECT TOP(25) * FROM dbo.og_users WHERE '.implode(' AND ', $where).' ORDER BY full_name, id', $params);
    $out = [];
    foreach ($rows as $r) {
        $pub = og_public_user($r);
        $admin = pgr_gate($r);
        $out[] = ['id'=>(int)$pub['id'], 'name'=>(string)$pub['full_name'], 'username'=>(string)$pub['username'],
            'position'=>(string)($pub['position'] ?? ''), 'department'=>(string)($pub['department'] ?? ''), 'admin'=>$admin];
    }
    return ['rows'=>$out, 'more'=>count($rows) === 25];
}

/** Start acting as account $id. The caller ($actor) is the authenticated administrator. */
function imp_start(array $actor, int $id): array {
    if (imp_active()) og_fail('You are already signed in as someone else. Return to your account first.', 409);
    if ($id === (int)$actor['id']) og_fail('That is already your own account.', 422);
    $target = og_one('SELECT * FROM dbo.og_users WHERE id=?', [$id]);
    if (!$target) og_fail('That account was not found.', 404);
    if ($target['status'] !== 'active' || empty($target['login_allowed'])) og_fail('That account cannot sign in, so it cannot be used for testing.', 409);
    if (pgr_gate($target)) og_fail('That account is an administrator. For safety, an administrator account cannot be used here.', 403);

    og_session_start();
    if (!session_regenerate_id(true)) og_fail('PHP could not renew the session. Please try again.', 503);
    // Remember who is really here, so the session can always be returned.
    $_SESSION[og_sk('og_imp_by')] = (int)$actor['id'];
    $_SESSION[og_sk('og_imp_by_hrmis')] = (string)$actor['hrmis_id'];
    $_SESSION[og_sk('og_imp_by_username')] = (string)$actor['username'];
    $_SESSION[og_sk('og_imp_by_name')] = (string)($actor['full_name'] ?? 'Administrator');
    $_SESSION[og_sk('og_imp_at')] = time();
    // Become the target account.
    $_SESSION[og_sk('og_user_id')] = (int)$target['id'];
    $_SESSION[og_sk('og_hrmis_id')] = (string)$target['hrmis_id'];
    $_SESSION[og_sk('og_username')] = (string)$target['username'];
    $_SESSION[og_sk('og_last_active')] = time();
    $_SESSION[og_sk('og_csrf')] = bin2hex(random_bytes(32));
    unset($_SESSION[og_sk('og_signed_out')]);
    // The impersonated session skips the emailed sign-in code (no code is ever sent to the person being tested).
    $_SESSION[og_sk('og_otp_ok')] = (int)$target['id'];
    $_SESSION[og_sk('og_otp_at')] = $_SESSION[og_sk('og_otp_checked')] = time();
    unset($_SESSION[og_sk('og_otp_pending')]);
    og_audit((int)$actor['id'], (int)$target['id'], 'impersonate_start', null, ['username'=>(string)$target['username'], 'name'=>(string)($target['full_name'] ?? '')]);
    return ['redirect'=>'./'];
}

/** Return to the administrator's own account. A no-op (success) if not impersonating. */
function imp_stop(): array {
    og_session_start();
    if (!imp_active()) return ['redirect'=>'./'];
    $adminId = (int)$_SESSION[og_sk('og_imp_by')];
    $asId = (int)($_SESSION[og_sk('og_user_id')] ?? 0);
    $admin = og_one('SELECT * FROM dbo.og_users WHERE id=?', [$adminId]);
    if (!$admin || $admin['status'] !== 'active' || empty($admin['login_allowed'])) {
        // The administrator's own account is gone or disabled: end the whole session safely.
        og_logout();
        foreach (['og_imp_by','og_imp_by_hrmis','og_imp_by_username','og_imp_by_name','og_imp_at'] as $k) unset($_SESSION[og_sk($k)]);
        og_audit($adminId, $asId, 'impersonate_end', null, ['note'=>'administrator account unavailable; session ended']);
        return ['redirect'=>'index.php'];
    }
    if (!session_regenerate_id(true)) og_fail('PHP could not renew the session. Please try again.', 503);
    $_SESSION[og_sk('og_user_id')] = (int)$admin['id'];
    $_SESSION[og_sk('og_hrmis_id')] = (string)$admin['hrmis_id'];
    $_SESSION[og_sk('og_username')] = (string)$admin['username'];
    $_SESSION[og_sk('og_last_active')] = time();
    $_SESSION[og_sk('og_csrf')] = bin2hex(random_bytes(32));
    // The administrator had already passed the sign-in code to be here, so returning does not ask for it again.
    $_SESSION[og_sk('og_otp_ok')] = (int)$admin['id'];
    $_SESSION[og_sk('og_otp_at')] = $_SESSION[og_sk('og_otp_checked')] = time();
    foreach (['og_imp_by','og_imp_by_hrmis','og_imp_by_username','og_imp_by_name','og_imp_at'] as $k) unset($_SESSION[og_sk($k)]);
    og_audit($adminId, $asId, 'impersonate_end', null, ['username'=>(string)$admin['username']]);
    return ['redirect'=>'./'];
}
