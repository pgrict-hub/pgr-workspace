<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v3.29 — "Remember this phone" (the phone app stays signed in) and per-person settings.
 *
 * Why: the website signs people out after idle_timeout (connection.php), which is right for shared computers. On a
 * phone that means taps on notifications (messages above all) land on the sign-in page. So the PHONE APP — and only it —
 * gets a long-lived sign-in key:
 *  - a random 256-bit key in an HttpOnly cookie (Secure on HTTPS, SameSite=Lax); only its SHA-256 is stored (OG_Devices);
 *  - it is used only by the phone app (mobile.php and requests marked X-OG-App: phone). dashboard.php and the website
 *    keep the idle sign-out even on the same phone;
 *  - valid 30 days from the LAST use (each use moves the expiry forward, at most once an hour);
 *  - the person sees their signed-in phones (My profile / Me) and can sign any of them out; a Super Admin can sign out
 *    all phones of a person (Users & access); signing out on the phone forgets that phone;
 *  - deactivated people, or people whose sign-in was switched off, are refused at once (og_users is checked on every
 *    request, as before) and their phones are forgotten;
 *  - every new phone is recorded in the sign-in history and the person gets a "new phone signed in" notification.
 * The phone's own screen lock protects an unlocked phone (the OG PIN was removed in v3.29 as the Office decided).
 */
require_once __DIR__.'/core.php';

const OGDEV_DAYS = 30;
const OGDEV_TABLES = [
    'OG_Devices' => "CREATE TABLE dbo.OG_Devices (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OG_Devices PRIMARY KEY, UserId int NOT NULL,
        TokenHash char(64) NOT NULL CONSTRAINT UQ_OG_Devices_Token UNIQUE, Label nvarchar(120) NOT NULL CONSTRAINT DF_OG_Dev_Label DEFAULT (N''),
        UserAgent nvarchar(300) NOT NULL CONSTRAINT DF_OG_Dev_UA DEFAULT (N''), Ip nvarchar(64) NOT NULL CONSTRAINT DF_OG_Dev_Ip DEFAULT (N''),
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_Dev_At DEFAULT (SYSUTCDATETIME()), LastUsedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_Dev_Used DEFAULT (SYSUTCDATETIME()),
        ExpiresAt datetime2(0) NOT NULL, RevokedAt datetime2(0) NULL, RevokedByName nvarchar(160) NOT NULL CONSTRAINT DF_OG_Dev_RevBy DEFAULT (N''),
        RevokeReason nvarchar(60) NOT NULL CONSTRAINT DF_OG_Dev_RevWhy DEFAULT (N''))",
    'OG_UserSettings' => "CREATE TABLE dbo.OG_UserSettings (UserId int NOT NULL, KeyName nvarchar(60) NOT NULL, Value nvarchar(400) NOT NULL CONSTRAINT DF_OG_US_Value DEFAULT (N''),
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_US_At DEFAULT (SYSUTCDATETIME()), CONSTRAINT PK_OG_UserSettings PRIMARY KEY (UserId, KeyName))",
];
const OGDEV_INDEXES = [
    ['IX_OG_Devices_User', 'OG_Devices', 'CREATE INDEX IX_OG_Devices_User ON dbo.OG_Devices(UserId, RevokedAt)'],
];

/** Tables exist (created on first use; database/019_og_devices_settings.sql does the same by hand). */
function ogdev_ready(): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    $check = function (): array {
        $names = array_keys(OGDEV_TABLES);
        $have = og_one('SELECT '.implode(',', array_map(fn($t, $i) => "CASE WHEN OBJECT_ID('dbo.$t', 'U') IS NULL THEN 0 ELSE 1 END AS t$i", $names, array_keys($names))));
        $missing = [];
        foreach ($names as $i => $t) if (!(int)($have['t'.$i] ?? 0)) $missing[] = $t;
        return $missing;
    };
    try {
        $missing = $check();
        if (!$missing) return $ready = true;
        foreach ($missing as $t) { $st = @sqlsrv_query(og_db(), OGDEV_TABLES[$t]); if ($st !== false) { sqlsrv_free_stmt($st); error_log('OG schema upgrade applied: '.$t); } }
        foreach (OGDEV_INDEXES as [$ix, $table, $sql]) {
            if (!in_array($table, $missing, true)) continue;
            $st = @sqlsrv_query(og_db(), "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'$ix') $sql"); if ($st !== false) sqlsrv_free_stmt($st);
        }
        return $ready = !$check();
    } catch (Throwable $e) { error_log('OG devices: '.$e->getMessage()); return $ready = false; }
}

/* ======================================================================= per-person settings (key/value) */

function og_setting_get(int $userId, string $key, string $default = ''): string {
    if (!ogdev_ready()) return $default;
    $r = og_one('SELECT Value FROM dbo.OG_UserSettings WHERE UserId=? AND KeyName=?', [$userId, $key]);
    return $r ? (string)$r['Value'] : $default;
}
function og_setting_set(int $userId, string $key, string $value): void {
    if (!ogdev_ready()) og_fail('OG could not create its settings table. Run database/019_og_devices_settings.sql.', 503);
    og_exec('UPDATE dbo.OG_UserSettings SET Value=?, UpdatedAt=SYSUTCDATETIME() WHERE UserId=? AND KeyName=?', [mb_substr($value, 0, 400), $userId, $key]);
    og_exec('INSERT dbo.OG_UserSettings(UserId, KeyName, Value) SELECT ?,?,? WHERE NOT EXISTS (SELECT 1 FROM dbo.OG_UserSettings WHERE UserId=? AND KeyName=?)',
        [$userId, $key, mb_substr($value, 0, 400), $userId, $key]);
}

/** Quiet hours: notifications still arrive, without sound or vibration. Default on, 21:00–06:00 (Manila). */
function og_quiet_hours(int $userId): array {
    $raw = og_setting_get($userId, 'quiet_hours', '');
    $q = $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($q)) $q = [];
    $ok = fn($t) => is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $t);
    return ['on'=>array_key_exists('on', $q) ? (bool)$q['on'] : true, 'from'=>$ok($q['from'] ?? null) ? $q['from'] : '21:00', 'to'=>$ok($q['to'] ?? null) ? $q['to'] : '06:00'];
}
function og_quiet_save(int $userId, array $d): array {
    $ok = fn($t) => is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $t);
    if (!$ok($d['from'] ?? null) || !$ok($d['to'] ?? null)) og_fail('Choose the start and end time of quiet hours.', 422);
    if ($d['from'] === $d['to']) og_fail('Quiet hours must start and end at different times.', 422);
    og_setting_set($userId, 'quiet_hours', json_encode(['on'=>!empty($d['on']), 'from'=>$d['from'], 'to'=>$d['to']]));
    return og_quiet_hours($userId);
}
/** True when now (Manila) falls inside the person's quiet hours. */
function og_is_quiet(int $userId): bool {
    try {
        $q = og_quiet_hours($userId);
        if (!$q['on']) return false;
        $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('H:i');
        return $q['from'] < $q['to'] ? ($now >= $q['from'] && $now < $q['to']) : ($now >= $q['from'] || $now < $q['to']);
    } catch (Throwable $e) { return false; }
}

/* ======================================================================= the phone's sign-in key */

/** v4.0.4: the phone's key cookie is this installation's own (see og_sk()): the older OG Workspace on the same server
 *  uses <session name>_PHONE, and two systems sharing one cookie kept signing each other's phones out. */
function ogdev_cookie_name(): string { return ogdev_legacy_cookie_name().'_'.substr(og_sk(''), 4, 12); }
function ogdev_legacy_cookie_name(): string { return preg_replace('/[^A-Za-z0-9_]/', '', (string)(og_config()['session_name'] ?? 'OG')).'_PHONE'; }
/** The phone app marks its requests with X-OG-App: phone; mobile.php itself is the phone app. */
function ogdev_is_phone_request(): bool {
    if (($_SERVER['HTTP_X_OG_APP'] ?? '') === 'phone') return true;
    return basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'mobile.php';
}
function ogdev_secure(): bool {
    $c = og_config();
    $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    return ($c['cookie_secure'] ?? null) === null ? $https : (bool)$c['cookie_secure'];
}
function ogdev_set_cookie(string $value, int $expires): void {
    if (headers_sent() || PHP_SAPI === 'cli') return;
    setcookie(ogdev_cookie_name(), $value, ['expires'=>$expires, 'path'=>'/', 'secure'=>ogdev_secure(), 'httponly'=>true, 'samesite'=>'Lax']);
}
function ogdev_hash(string $token): string { return hash('sha256', 'OGDEV|'.$token); }
/** The device row of this browser's cookie when it is still valid. */
function ogdev_current(): ?array {
    $token = (string)($_COOKIE[ogdev_cookie_name()] ?? '');
    $legacy = false;
    if ($token === '') { $token = (string)($_COOKIE[ogdev_legacy_cookie_name()] ?? ''); $legacy = true; }   // a phone remembered before v4.0.4
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) || !ogdev_ready()) return null;
    $row = og_one('SELECT Id, UserId, LastUsedAt, CASE WHEN LastUsedAt<DATEADD(hour,-1,SYSUTCDATETIME()) THEN 1 ELSE 0 END AS stale FROM dbo.OG_Devices WHERE TokenHash=? AND RevokedAt IS NULL AND ExpiresAt>SYSUTCDATETIME()', [ogdev_hash($token)]);
    if (!$row) return null;   // (an old cookie of the other system is left alone: it is not this system's)
    if ($legacy) { $_COOKIE[ogdev_cookie_name()] = $token; ogdev_set_cookie($token, time() + OGDEV_DAYS * 86400); }   // moved to this installation's own cookie
    return $row;
}
function ogdev_label(string $ua): string {
    $os = preg_match('/iPhone|iPad/i', $ua) ? (preg_match('/iPad/i', $ua) ? 'iPad' : 'iPhone') : (preg_match('/Android/i', $ua) ? 'Android phone' : (preg_match('/Windows/i', $ua) ? 'Windows computer' : (preg_match('/Mac OS/i', $ua) ? 'Mac' : 'Device')));
    if (preg_match('/Android [\d.]+; ([^;)]+)/', $ua, $m) && !preg_match('/^K$|Build/i', trim($m[1]))) $os = trim($m[1]);
    $br = preg_match('/EdgA?\//', $ua) ? 'Edge' : (preg_match('/SamsungBrowser/', $ua) ? 'Samsung Internet' : (preg_match('/CriOS|Chrome\//', $ua) ? 'Chrome' : (preg_match('/FxiOS|Firefox\//', $ua) ? 'Firefox' : (preg_match('/Safari\//', $ua) ? 'Safari' : 'browser'))));
    return mb_substr($os.' · '.$br, 0, 120);
}
/** Gives this phone a sign-in key for the signed-in person (called when the phone app page opens). */
function ogdev_remember(array $user): void {
    try {
        if (!ogdev_ready()) return;
        $cur = ogdev_current();
        if ($cur && (int)$cur['UserId'] === (int)$user['id']) { ogdev_slide($cur); return; }
        if ($cur) og_exec("UPDATE dbo.OG_Devices SET RevokedAt=SYSUTCDATETIME(), RevokeReason=N'another account' WHERE Id=? AND RevokedAt IS NULL", [(int)$cur['Id']]);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300);
        $id = (int)(og_one('INSERT dbo.OG_Devices(UserId, TokenHash, Label, UserAgent, Ip, ExpiresAt) OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?,DATEADD(day,'.OGDEV_DAYS.',SYSUTCDATETIME()))',
            [(int)$user['id'], ogdev_hash($token), ogdev_label($ua), $ua, substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64)])['id'] ?? 0);
        ogdev_set_cookie($token, time() + OGDEV_DAYS * 86400);
        if (session_status() === PHP_SESSION_ACTIVE) $_SESSION[og_sk('og_device_id')] = $id;
        og_audit((int)$user['id'], (int)$user['id'], 'phone_remembered', null, ['device'=>$id, 'label'=>ogdev_label($ua)]);
        if (is_file(__DIR__.'/notify.php')) { require_once __DIR__.'/notify.php'; notify_event('new_device', [['users', [(int)$user['id']]]], null, 'me'); }
    } catch (Throwable $e) { error_log('OG remember phone: '.$e->getMessage()); }
}
/** Moves the 30 days forward (at most once an hour, to keep writes low). */
function ogdev_slide(array $dev): void {
    if (!(int)($dev['stale'] ?? 0)) return;
    og_exec('UPDATE dbo.OG_Devices SET LastUsedAt=SYSUTCDATETIME(), ExpiresAt=DATEADD(day,'.OGDEV_DAYS.',SYSUTCDATETIME()), Ip=? WHERE Id=? AND RevokedAt IS NULL',
        [substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64), (int)$dev['Id']]);
    $token = (string)($_COOKIE[ogdev_cookie_name()] ?? '');
    if ($token !== '') ogdev_set_cookie($token, time() + OGDEV_DAYS * 86400);
}
/**
 * Called by og_user() for phone-app requests, before the idle check. Signs the remembered person back in when the
 * session was lost or went idle, and keeps a phone session from idling out. Returns true when the phone key applied.
 */
function ogdev_session_guard(): bool {
    if (!ogdev_is_phone_request() || session_status() !== PHP_SESSION_ACTIVE) return false;
    try {
        $dev = ogdev_current();
        $had = (int)($_SESSION[og_sk('og_device_id')] ?? 0);
        if ($had && (!$dev || (int)$dev['Id'] !== $had)) {
            // this phone was signed out (by the person or a Super Admin) or expired: end its session at once
            $r = og_one('SELECT CASE WHEN RevokedAt IS NULL AND ExpiresAt>SYSUTCDATETIME() THEN 0 ELSE 1 END AS gone FROM dbo.OG_Devices WHERE Id=?', [$had]);
            if (!$r || (int)$r['gone']) {
                unset($_SESSION[og_sk('og_user_id')], $_SESSION[og_sk('og_hrmis_id')], $_SESSION[og_sk('og_username')], $_SESSION[og_sk('og_device_id')]);
                $_SESSION[og_sk('og_signed_out')] = true;
                return false;
            }
        }
        if (!$dev) return false;
        $uid = (int)$dev['UserId'];
        if (!empty($_SESSION[og_sk('og_user_id')]) && (int)$_SESSION[og_sk('og_user_id')] !== $uid) return false;   // signed in as someone else in this browser
        $u = og_one('SELECT * FROM dbo.og_users WHERE id=?', [$uid]);
        if (!$u || $u['status'] !== 'active' || empty($u['login_allowed'])) {
            og_exec("UPDATE dbo.OG_Devices SET RevokedAt=SYSUTCDATETIME(), RevokeReason=N'access removed' WHERE Id=? AND RevokedAt IS NULL", [(int)$dev['Id']]);
            ogdev_set_cookie('', time() - 3600);
            return false;
        }
        if (empty($_SESSION[og_sk('og_user_id')])) {                     // session lost (app closed, phone restarted): sign back in
            $csrf = $_SESSION[og_sk('og_csrf')] ?? null;
            @session_regenerate_id(true);
            $_SESSION[og_sk('og_user_id')] = $uid; $_SESSION[og_sk('og_hrmis_id')] = $u['hrmis_id']; $_SESSION[og_sk('og_username')] = $u['username'];
            $_SESSION[og_sk('og_csrf')] = $csrf ?: bin2hex(random_bytes(32));
            unset($_SESSION[og_sk('og_signed_out')]);
            og_audit($uid, $uid, 'sign_in', null, ['method'=>'phone', 'device'=>(int)$dev['Id']]);
        }
        $_SESSION[og_sk('og_last_active')] = time();
        $_SESSION[og_sk('og_device_id')] = (int)$dev['Id'];
        $_SESSION[og_sk('og_mobile')] = true;
        ogdev_slide($dev);
        return true;
    } catch (Throwable $e) { error_log('OG phone sign-in: '.$e->getMessage()); return false; }
}
/** Sign-out on this phone: forget its key. */
function ogdev_forget_this(): void {
    $token = (string)($_COOKIE[ogdev_cookie_name()] ?? '');
    $legacy = (string)($_COOKIE[ogdev_legacy_cookie_name()] ?? '');   // a pre-4.0.4 key of this system is revoked too (only a key of THIS database matches)
    try {
        if ($token !== '' && ogdev_ready()) og_exec("UPDATE dbo.OG_Devices SET RevokedAt=SYSUTCDATETIME(), RevokeReason=N'signed out' WHERE TokenHash=? AND RevokedAt IS NULL", [ogdev_hash($token)]);
        if ($legacy !== '' && $legacy !== $token && preg_match('/^[A-Za-z0-9_-]{43}$/D', $legacy) && ogdev_ready()) og_exec("UPDATE dbo.OG_Devices SET RevokedAt=SYSUTCDATETIME(), RevokeReason=N'signed out' WHERE TokenHash=? AND RevokedAt IS NULL", [ogdev_hash($legacy)]);
    } catch (Throwable $e) { error_log('OG phone sign-out: '.$e->getMessage()); }
    if ($token !== '') ogdev_set_cookie('', time() - 3600);
    unset($_SESSION[og_sk('og_device_id')]);
}
function ogdev_list(int $userId): array {
    if (!ogdev_ready()) return [];
    $cur = ogdev_current();
    return array_map(fn($r) => ['id'=>(int)$r['Id'], 'label'=>(string)$r['Label'], 'createdAt'=>$r['CreatedAt'], 'lastUsedAt'=>$r['LastUsedAt'], 'expiresAt'=>$r['ExpiresAt'],
            'ip'=>(string)$r['Ip'], 'thisDevice'=>$cur && (int)$cur['Id'] === (int)$r['Id']],
        og_all('SELECT TOP (30) Id, Label, Ip, CreatedAt, LastUsedAt, ExpiresAt FROM dbo.OG_Devices WHERE UserId=? AND RevokedAt IS NULL AND ExpiresAt>SYSUTCDATETIME() ORDER BY LastUsedAt DESC', [$userId]));
}
/** Signs out one phone ($id) or all phones ($id = null) of $targetId. Own phones, or anyone's by a Super Admin. */
function ogdev_revoke(array $actor, int $targetId, ?int $id): array {
    if ((int)$actor['id'] !== $targetId) og_admin($actor, 'users');   // v4.0: another person's phones — Administration with Users & Access Rights
    if (!ogdev_ready()) og_fail('OG could not create its devices table. Run database/019_og_devices_settings.sql.', 503);
    $who = mb_substr((string)$actor['full_name'], 0, 160);
    $why = (int)$actor['id'] === $targetId ? 'signed out by the person' : 'signed out by a Super Admin';
    $sql = 'UPDATE dbo.OG_Devices SET RevokedAt=SYSUTCDATETIME(), RevokedByName=?, RevokeReason=? OUTPUT INSERTED.Id AS id WHERE UserId=? AND RevokedAt IS NULL'.($id ? ' AND Id=?' : '');
    $done = og_all($sql, $id ? [$who, $why, $targetId, $id] : [$who, $why, $targetId]);
    if ($id && !$done) og_fail('That phone is already signed out.', 404);
    // the phones also stop receiving notifications for this account
    try { if (function_exists('push_ready') && push_ready(false) && !$id) og_exec('UPDATE dbo.OG_PushSubscriptions SET IsActive=0 WHERE UserId=? AND IsActive=1', [$targetId]); } catch (Throwable $e) {}
    og_audit((int)$actor['id'], $targetId, 'phones_signed_out', null, ['devices'=>array_map(fn($r) => (int)$r['id'], $done), 'all'=>$id === null, 'by'=>$why]);
    return ['devices'=>ogdev_list($targetId), 'signedOut'=>count($done)];
}
/** "Where and when my account was used": sign-ins, phones remembered / signed out, from the audit history. */
function ogdev_history(int $userId, int $page = 1): array {
    $size = 30; $page = max(1, min(100, $page));
    $rows = og_all("SELECT id, actor_id, action, after_json, ip_address, created_at FROM dbo.og_audit
        WHERE target_id=? AND action IN (N'sign_in', N'super_admin_initialized', N'phone_remembered', N'phones_signed_out', N'push_enabled', N'push_disabled', N'phone_pin_reset')
        ORDER BY id DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", [$userId, ($page - 1) * $size, $size + 1]);
    $more = count($rows) > $size; $rows = array_slice($rows, 0, $size);
    return ['rows'=>array_map(function ($r) {
        $a = json_decode((string)($r['after_json'] ?? ''), true) ?: [];
        $what = match ((string)$r['action']) {
            'sign_in', 'super_admin_initialized' => match ((string)($a['method'] ?? '')) { 'phone' => 'Phone app opened (remembered phone)', 'portal_session' => 'Signed in through the portal', default => 'Signed in with HRMIS password' },
            'phone_remembered' => 'New phone remembered: '.(string)($a['label'] ?? ''),
            'phones_signed_out' => !empty($a['all']) ? 'All phones signed out ('.(string)($a['by'] ?? '').')' : 'A phone was signed out ('.(string)($a['by'] ?? '').')',
            'push_enabled' => 'Notifications turned on for a device', 'push_disabled' => 'Notifications turned off for a device',
            default => (string)$r['action'],
        };
        return ['id'=>(int)$r['id'], 'what'=>$what, 'ip'=>(string)$r['ip_address'], 'at'=>$r['created_at']];
    }, $rows), 'page'=>$page, 'more'=>$more];
}
