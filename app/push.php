<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE — phone notifications (Web Push), with no extra library or service.
 *
 *  - VAPID keys (P-256) are made once and kept in OG_PushConfig; the private key is sealed with a key derived from
 *    connection.php (like the PNPKI certificate). Windows PHP may need app/openssl.cnf to make EC keys.
 *  - Messages are encrypted for each phone (RFC 8291, aes128gcm) and signed (RFC 8292, ES256 JWT) with PHP's OpenSSL.
 *  - Every message is a row in a queue (OG_PushDeliveries). It is sent right after the action that caused it (the
 *    browser calls notify/api.php?action=flush), on later requests, or by notify/cron.php from Task Scheduler.
 *  - The server talks to the phone makers' push services over HTTPS (fcm.googleapis.com, web.push.apple.com, …),
 *    with the CA bundle in vendor/cacert.pem. An optional 'push_proxy' in connection.php is used when set.
 *  - Content is always generic (no names, amounts or places); see app/notify.php.
 */
require_once __DIR__.'/core.php';

const PUSH_TABLES = [
    'OG_PushConfig' => "CREATE TABLE dbo.OG_PushConfig (Id int NOT NULL CONSTRAINT PK_OG_PushConfig PRIMARY KEY, PublicKey nvarchar(200) NOT NULL, PrivateKey nvarchar(max) NOT NULL,
        Subject nvarchar(200) NOT NULL, LastTickAt datetime2(0) NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_PushConfig_At DEFAULT (SYSUTCDATETIME()))",
    'OG_PushSubscriptions' => "CREATE TABLE dbo.OG_PushSubscriptions (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OG_PushSubs PRIMARY KEY, UserId int NOT NULL,
        EndpointHash char(64) NOT NULL CONSTRAINT UQ_OG_PushSubs_Endpoint UNIQUE, Endpoint nvarchar(1000) NOT NULL, P256dh nvarchar(200) NOT NULL, AuthSecret nvarchar(100) NOT NULL,
        Platform nvarchar(40) NOT NULL CONSTRAINT DF_OG_PushSubs_Platform DEFAULT (N''), UserAgent nvarchar(300) NOT NULL CONSTRAINT DF_OG_PushSubs_UA DEFAULT (N''),
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_PushSubs_At DEFAULT (SYSUTCDATETIME()), LastSeenAt datetime2(0) NOT NULL CONSTRAINT DF_OG_PushSubs_Seen DEFAULT (SYSUTCDATETIME()),
        LastSuccessAt datetime2(0) NULL, FailCount int NOT NULL CONSTRAINT DF_OG_PushSubs_Fail DEFAULT (0), IsActive bit NOT NULL CONSTRAINT DF_OG_PushSubs_Active DEFAULT (1))",
    'OG_Notifications' => "CREATE TABLE dbo.OG_Notifications (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OG_Notifications PRIMARY KEY, UserId int NOT NULL, EventType nvarchar(40) NOT NULL,
        Module nvarchar(20) NOT NULL, ObjectId int NULL, Route nvarchar(200) NOT NULL CONSTRAINT DF_OG_Notif_Route DEFAULT (N''), NeedRoles nvarchar(200) NOT NULL CONSTRAINT DF_OG_Notif_Need DEFAULT (N''),
        DedupeKey nvarchar(120) NULL, Title nvarchar(120) NOT NULL, Body nvarchar(200) NOT NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_Notif_At DEFAULT (SYSUTCDATETIME()), ReadAt datetime2(0) NULL)",
    'OG_PushDeliveries' => "CREATE TABLE dbo.OG_PushDeliveries (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OG_PushDeliveries PRIMARY KEY, NotificationId int NOT NULL, SubscriptionId int NOT NULL,
        Status nvarchar(12) NOT NULL CONSTRAINT DF_OG_PushDel_Status DEFAULT (N'queued'), Attempts int NOT NULL CONSTRAINT DF_OG_PushDel_Att DEFAULT (0),
        NextAttemptAt datetime2(0) NOT NULL CONSTRAINT DF_OG_PushDel_Next DEFAULT (SYSUTCDATETIME()), LastError nvarchar(300) NOT NULL CONSTRAINT DF_OG_PushDel_Err DEFAULT (N''),
        SentAt datetime2(0) NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_PushDel_At DEFAULT (SYSUTCDATETIME()))",
    'OG_NotifyPrefs' => "CREATE TABLE dbo.OG_NotifyPrefs (UserId int NOT NULL, EventType nvarchar(40) NOT NULL, Enabled bit NOT NULL, CONSTRAINT PK_OG_NotifyPrefs PRIMARY KEY (UserId, EventType))",
];
const PUSH_INDEXES = [
    ['IX_OG_Notif_User', 'OG_Notifications', 'CREATE INDEX IX_OG_Notif_User ON dbo.OG_Notifications(UserId, Id DESC)'],
    ['UX_OG_Notif_Dedupe', 'OG_Notifications', 'CREATE UNIQUE INDEX UX_OG_Notif_Dedupe ON dbo.OG_Notifications(UserId, DedupeKey) WHERE DedupeKey IS NOT NULL'],
    ['IX_OG_PushDel_Queue', 'OG_PushDeliveries', 'CREATE INDEX IX_OG_PushDel_Queue ON dbo.OG_PushDeliveries(Status, NextAttemptAt)'],
    ['IX_OG_PushSubs_User', 'OG_PushSubscriptions', 'CREATE INDEX IX_OG_PushSubs_User ON dbo.OG_PushSubscriptions(UserId, IsActive)'],
];

/** True when the notification tables exist (created automatically the first time; database/008 does the same by hand). */
function push_ready(bool $install = true): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    $names = array_keys(PUSH_TABLES);
    $have = og_one('SELECT '.implode(',', array_map(fn($t, $i) => "CASE WHEN OBJECT_ID('dbo.$t', 'U') IS NULL THEN 0 ELSE 1 END AS t$i", $names, array_keys($names))));
    $missing = [];
    foreach ($names as $i => $t) if (!(int)($have['t'.$i] ?? 0)) $missing[] = $t;
    if ($missing && ws_enabled()) return $ready = false; // Install Workspace tables with migration 065; never create them in OG.
    if ($missing && $install) {
        foreach ($missing as $t) { $st = @sqlsrv_query(og_db(), PUSH_TABLES[$t]); if ($st !== false) { sqlsrv_free_stmt($st); error_log('OG schema upgrade applied: '.$t); } }
        foreach (PUSH_INDEXES as [$ix, $table, $sql]) {
            if (!in_array($table, $missing, true)) continue;
            $st = @sqlsrv_query(og_db(), "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'$ix') $sql"); if ($st !== false) sqlsrv_free_stmt($st);
        }
        return $ready = push_ready_recheck();
    }
    return $ready = !$missing;
}
function push_ready_recheck(): bool {
    $names = array_keys(PUSH_TABLES);
    $have = og_one('SELECT '.implode(',', array_map(fn($t, $i) => "CASE WHEN OBJECT_ID('dbo.$t', 'U') IS NULL THEN 0 ELSE 1 END AS t$i", $names, array_keys($names))));
    foreach (array_keys($names) as $i) if (!(int)($have['t'.$i] ?? 0)) return false;
    return true;
}

/* ======================================================================= small helpers */

/** Runs a statement and returns how many rows it changed (og_exec returns nothing). */
function push_exec_n(string $sql, array $params = []): int {
    $st = og_query($sql, $params);
    $n = sqlsrv_rows_affected($st);
    og_finish($st);
    return is_int($n) && $n > 0 ? $n : 0;
}
function push_b64u(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }
function push_unb64u(string $s): string { $r = base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4), true); return $r === false ? '' : $r; }
function push_seal_key(): string {
    $c = og_config();
    return hash('sha256', 'OGPUSH|'.($c['server'] ?? '').'|'.($c['database'] ?? '').'|'.($c['password'] ?? '').'|'.($c['app_secret'] ?? ''), true);
}
function push_seal(string $plain): string {
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', push_seal_key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($ct === false) og_fail('Encryption is not available on this server (OpenSSL).', 500);
    return 'v1:'.base64_encode($iv.$tag.$ct);
}
function push_open(string $blob): string {
    if (!str_starts_with($blob, 'v1:')) return '';
    $raw = base64_decode(substr($blob, 3), true);
    if ($raw === false || strlen($raw) < 29) return '';
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', push_seal_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $p === false ? '' : $p;
}
/** OpenSSL options for making EC keys. Windows PHP often needs an openssl.cnf; app/openssl.cnf is a minimal one. */
function push_ssl_args(): array {
    $args = ['curve_name'=>'prime256v1', 'private_key_type'=>OPENSSL_KEYTYPE_EC];
    if (is_file(__DIR__.'/openssl.cnf')) $args['config'] = __DIR__.'/openssl.cnf';
    return $args;
}
function push_new_ec_key(): array {
    while (openssl_error_string() !== false) {}
    $k = @openssl_pkey_new(push_ssl_args());
    if ($k === false) $k = @openssl_pkey_new(['curve_name'=>'prime256v1', 'private_key_type'=>OPENSSL_KEYTYPE_EC]);
    if ($k === false) og_fail('This server cannot make the keys for phone notifications (OpenSSL EC). '.trim((string)openssl_error_string()), 500);
    $d = openssl_pkey_get_details($k);
    $pub = "\x04".str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    $pem = '';
    if (!openssl_pkey_export($k, $pem, null, push_ssl_args())) openssl_pkey_export($k, $pem);
    return ['key'=>$k, 'public'=>$pub, 'pem'=>$pem];
}
/** P-256 public key (65-byte uncompressed point) → OpenSSL key. */
function push_pub_key(string $point) {
    if (strlen($point) !== 65 || $point[0] !== "\x04") return false;
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$point;
    return openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n");
}

/* ======================================================================= VAPID keys */

/** The server's VAPID keys, made the first time. Returns ['public'=>b64url, 'pem'=>private PEM, 'subject'=>…]. */
function push_vapid(): array {
    static $v = null;
    if ($v) return $v;
    $row = og_one('SELECT PublicKey, PrivateKey, Subject FROM dbo.OG_PushConfig WHERE Id=1');
    if (!$row) {
        $k = push_new_ec_key();
        $subject = push_subject();
        og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.OG_PushConfig WHERE Id=1) INSERT dbo.OG_PushConfig(Id,PublicKey,PrivateKey,Subject) VALUES(1,?,?,?)', [push_b64u($k['public']), push_seal($k['pem']), $subject]);
        $row = og_one('SELECT PublicKey, PrivateKey, Subject FROM dbo.OG_PushConfig WHERE Id=1');
    }
    $pem = push_open((string)$row['PrivateKey']);
    if ($pem === '') og_fail('The phone-notification key cannot be opened (connection.php changed?). A Super Admin can reset it in setup_check.php.', 500);
    return $v = ['public'=>(string)$row['PublicKey'], 'pem'=>$pem, 'subject'=>(string)$row['Subject']];
}
/** Contact sent to the push services (required by Apple): the office mailbox, else this site's address. */
function push_subject(): string {
    $from = '';
    if (function_exists('og_mail_config')) { try { $from = (string)(og_mail_config()['from'] ?? ''); } catch (Throwable $e) {} }
    if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL)) return 'mailto:'.$from;
    $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return 'https://'.$host.'/';
}
function push_jwt(string $audience): string {
    $v = push_vapid();
    $h = push_b64u(json_encode(['typ'=>'JWT', 'alg'=>'ES256']));
    $c = push_b64u(json_encode(['aud'=>$audience, 'exp'=>time() + 12 * 3600, 'sub'=>$v['subject']], JSON_UNESCAPED_SLASHES));
    $sig = '';
    if (!openssl_sign("$h.$c", $sig, $v['pem'], OPENSSL_ALGO_SHA256)) og_fail('Signing the notification failed (OpenSSL).', 500);
    return "$h.$c.".push_b64u(push_der_to_raw($sig));
}
/** ECDSA signature: DER SEQUENCE{INTEGER r, INTEGER s} → 64 bytes r||s (JOSE format). */
function push_der_to_raw(string $der): string {
    $p = 2; if (ord($der[1]) & 0x80) $p += ord($der[1]) & 0x7f;
    $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$p + 1]); $int = substr($der, $p + 2, $len); $p += 2 + $len;
        $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
    }
    return $out;
}

/* ======================================================================= message encryption (RFC 8291) */

/** Encrypts $payload for one subscription. Returns the request body (aes128gcm). */
function push_encrypt(string $payload, string $uaPublic, string $authSecret): string {
    $peer = push_pub_key($uaPublic);
    if (!$peer || strlen($authSecret) < 16) throw new RuntimeException('Bad subscription keys');
    $local = push_new_ec_key();
    $secret = openssl_pkey_derive($peer, $local['key'], 32);
    if ($secret === false || strlen($secret) !== 32) throw new RuntimeException('ECDH failed');
    $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0".$uaPublic.$local['public'], $authSecret);
    $salt = random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $tag = '';
    $ct = openssl_encrypt($payload."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($ct === false) throw new RuntimeException('AES-GCM failed');
    return $salt.pack('N', 4096).chr(65).$local['public'].$ct.$tag;
}

/* ======================================================================= sending */

/**
 * Sends one push. Returns ['code'=>HTTP status (0 = network error), 'error'=>text].
 * $urgency: 'high' for things waiting on the person, 'normal' otherwise. $topic collapses older ones of the same kind.
 */
function push_send(array $sub, string $payload, string $urgency = 'normal', string $topic = ''): array {
    $endpoint = (string)$sub['Endpoint'];
    $u = parse_url($endpoint);
    if (!$u || ($u['scheme'] ?? '') !== 'https' || empty($u['host'])) return ['code'=>410, 'error'=>'Not an https endpoint'];
    try { $body = push_encrypt($payload, push_unb64u((string)$sub['P256dh']), push_unb64u((string)$sub['AuthSecret'])); }
    catch (Throwable $e) { return ['code'=>400, 'error'=>'Encryption: '.$e->getMessage()]; }
    $aud = 'https://'.$u['host'].(isset($u['port']) ? ':'.$u['port'] : '');
    $headers = ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400', 'Urgency: '.$urgency,
        'Authorization: vapid t='.push_jwt($aud).', k='.push_vapid()['public'], 'Content-Length: '.strlen($body)];
    if ($topic !== '') $headers[] = 'Topic: '.substr(preg_replace('/[^A-Za-z0-9_-]/', '', $topic), 0, 32);
    return push_http_post($endpoint, $headers, $body);
}
function push_http_post(string $url, array $headers, string $body): array {
    $ca = (string)(og_config()['push_cafile'] ?? '') ?: dirname(__DIR__).'/vendor/cacert.pem';   // push_cafile: only for networks that inspect HTTPS
    $proxy = (string)(og_config()['push_proxy'] ?? '');
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$body, CURLOPT_HTTPHEADER=>$headers, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>10, CURLOPT_CONNECTTIMEOUT=>5,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2];
        if (is_file($ca)) $opts[CURLOPT_CAINFO] = $ca;
        if ($proxy !== '') $opts[CURLOPT_PROXY] = preg_replace('#^tcp://#', '', $proxy);
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $resp === false ? curl_error($ch) : ($code >= 300 ? mb_substr((string)$resp, 0, 200) : '');
        curl_close($ch);
        return ['code'=>$resp === false ? 0 : $code, 'error'=>$err];
    }
    $ctx = ['http'=>['method'=>'POST', 'header'=>implode("\r\n", $headers), 'content'=>$body, 'timeout'=>10, 'ignore_errors'=>true, 'protocol_version'=>1.1],
        'ssl'=>['verify_peer'=>true, 'verify_peer_name'=>true] + (is_file($ca) ? ['cafile'=>$ca] : [])];
    if ($proxy !== '') { $ctx['http']['proxy'] = str_contains($proxy, '://') ? $proxy : 'tcp://'.$proxy; $ctx['http']['request_fulluri'] = true; }
    $http_response_header = [];
    $resp = @file_get_contents($url, false, stream_context_create($ctx));
    $code = 0;
    foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
    $err = $resp === false && !$code ? (string)(error_get_last()['message'] ?? 'network error') : ($code >= 300 ? mb_substr((string)$resp, 0, 200) : '');
    return ['code'=>$code, 'error'=>$err];
}

/**
 * Sends what is waiting in the queue, for at most $seconds. Safe to call from several requests at once: each delivery is
 * claimed with an UPDATE before it is sent. Re-checks, just before sending, that the person may still see it.
 */
function push_flush(float $seconds = 4.0, int $max = 40): array {
    if (!push_ready(false)) return ['sent'=>0, 'failed'=>0, 'waiting'=>0];
    $stop = microtime(true) + $seconds; $sent = 0; $failed = 0;
    // v4.4.0: deliveries of the modules kept in the older OG Workspace (same tables) are left queued for that system to send (notify_hidden_modules_sql); v4.6.0: and those of its Tasks notifications written after the copy (notify_old_tasks_sql).
    // With no copy rule the statement is the one of v4.4.0 word for word; with it, a delivery is left alone when its notification exists and is not one of those shown here (notify_shown_sql)
    $hidden = notify_hidden_modules_sql('n.Module'); $old = notify_old_tasks_sql('n.Module');
    if ($old !== '') $mine = "NOT EXISTS (SELECT 1 FROM dbo.OG_Notifications n WHERE n.Id=d.NotificationId AND NOT (1=1".$hidden.$old."))";
    else $mine = $hidden === '' ? '1=1' : "NOT EXISTS (SELECT 1 FROM dbo.OG_Notifications n WHERE n.Id=d.NotificationId".str_replace(' NOT IN (', ' IN (', $hidden).")";
    $rows = og_all("SELECT TOP ($max) d.Id, d.Attempts, d.NotificationId, d.SubscriptionId FROM dbo.OG_PushDeliveries d
        WHERE d.Status=N'queued' AND d.NextAttemptAt<=SYSUTCDATETIME() AND $mine ORDER BY d.Id");
    foreach ($rows as $d) {
        if (microtime(true) > $stop) break;
        $claimed = push_exec_n("UPDATE dbo.OG_PushDeliveries SET Status=N'sending', Attempts=Attempts+1 WHERE Id=? AND Status=N'queued'", [(int)$d['Id']]);
        if (!$claimed) continue;
        $n = og_one('SELECT * FROM dbo.OG_Notifications WHERE Id=?', [(int)$d['NotificationId']]);
        $s = og_one('SELECT * FROM dbo.OG_PushSubscriptions WHERE Id=?', [(int)$d['SubscriptionId']]);
        if (!$n || !$s || !(int)$s['IsActive'] || (int)$s['UserId'] !== (int)$n['UserId'] || !notify_still_allowed($n)) {
            og_exec("UPDATE dbo.OG_PushDeliveries SET Status=N'dropped', LastError=N'recipient no longer allowed or device removed' WHERE Id=?", [(int)$d['Id']]);
            continue;
        }
        $payload = json_encode(notify_push_payload($n), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $r = push_send($s, $payload, notify_urgency((string)$n['EventType']), (string)$n['EventType']);
        if ($r['code'] >= 200 && $r['code'] < 300) {
            og_exec("UPDATE dbo.OG_PushDeliveries SET Status=N'sent', SentAt=SYSUTCDATETIME(), LastError=N'' WHERE Id=?", [(int)$d['Id']]);
            og_exec('UPDATE dbo.OG_PushSubscriptions SET LastSuccessAt=SYSUTCDATETIME(), FailCount=0 WHERE Id=?', [(int)$s['Id']]);
            $sent++;
        } elseif (in_array($r['code'], [404, 410], true)) {           // the phone unsubscribed or the app was removed
            og_exec("UPDATE dbo.OG_PushDeliveries SET Status=N'gone', LastError=? WHERE Id=?", [mb_substr('HTTP '.$r['code'].' '.$r['error'], 0, 300), (int)$d['Id']]);
            og_exec('UPDATE dbo.OG_PushSubscriptions SET IsActive=0 WHERE Id=?', [(int)$s['Id']]);
            $failed++;
        } else {
            $att = (int)$d['Attempts'] + 1;
            $final = $att >= 6 || in_array($r['code'], [400, 401, 403, 413], true);
            $wait = [1, 5, 30, 120, 360][min($att - 1, 4)];
            og_exec("UPDATE dbo.OG_PushDeliveries SET Status=?, NextAttemptAt=DATEADD(minute, ?, SYSUTCDATETIME()), LastError=? WHERE Id=?",
                [$final ? 'failed' : 'queued', $wait, mb_substr(($r['code'] ? 'HTTP '.$r['code'].' ' : 'Network: ').$r['error'], 0, 300), (int)$d['Id']]);
            og_exec('UPDATE dbo.OG_PushSubscriptions SET FailCount=FailCount+1 WHERE Id=?', [(int)$s['Id']]);
            $failed++;
        }
    }
    $waiting = (int)(og_one("SELECT COUNT(*) AS n FROM dbo.OG_PushDeliveries d WHERE d.Status=N'queued' AND $mine")['n'] ?? 0);
    // deliveries stuck in "sending" (the request died half-way) go back to the queue after 10 minutes
    og_exec("UPDATE dbo.OG_PushDeliveries SET Status=N'queued' WHERE Status=N'sending' AND CreatedAt<DATEADD(minute,-10,SYSUTCDATETIME()) AND Attempts<6");
    return ['sent'=>$sent, 'failed'=>$failed, 'waiting'=>$waiting];
}

/* ======================================================================= subscriptions */

function push_subscribe(array $user, array $d): array {
    $endpoint = trim((string)($d['endpoint'] ?? ''));
    $p256 = (string)($d['keys']['p256dh'] ?? ''); $auth = (string)($d['keys']['auth'] ?? '');
    $u = parse_url($endpoint);
    if (!$u || ($u['scheme'] ?? '') !== 'https' || empty($u['host']) || strlen($endpoint) > 1000) og_fail('This browser gave an invalid notification address.', 422);
    if (strlen(push_unb64u($p256)) !== 65 || strlen(push_unb64u($auth)) < 16) og_fail('This browser gave invalid notification keys.', 422);
    $hash = hash('sha256', $endpoint);
    $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300);
    $platform = preg_match('/iPhone|iPad|iPod/i', $ua) ? 'iPhone / iPad' : (preg_match('/Android/i', $ua) ? 'Android' : (preg_match('/Macintosh/i', $ua) ? 'Mac' : (preg_match('/Windows/i', $ua) ? 'Windows' : 'Other')));
    $old = og_one('SELECT Id, UserId FROM dbo.OG_PushSubscriptions WHERE EndpointHash=?', [$hash]);
    if ($old) og_exec('UPDATE dbo.OG_PushSubscriptions SET UserId=?, Endpoint=?, P256dh=?, AuthSecret=?, UserAgent=?, Platform=?, IsActive=1, FailCount=0, LastSeenAt=SYSUTCDATETIME() WHERE Id=?',
        [(int)$user['id'], $endpoint, $p256, $auth, $ua, $platform, (int)$old['Id']]);
    else og_exec('INSERT dbo.OG_PushSubscriptions(UserId,EndpointHash,Endpoint,P256dh,AuthSecret,UserAgent,Platform) VALUES(?,?,?,?,?,?,?)', [(int)$user['id'], $hash, $endpoint, $p256, $auth, $ua, $platform]);
    // a device moved from another account stops receiving that account's messages
    if ($old && (int)$old['UserId'] !== (int)$user['id']) og_exec("UPDATE dbo.OG_PushDeliveries SET Status=N'dropped' WHERE SubscriptionId=? AND Status=N'queued'", [(int)$old['Id']]);
    og_audit((int)$user['id'], (int)$user['id'], 'push_enabled', null, ['device'=>$platform]);
    return ['endpointHash'=>$hash, 'platform'=>$platform];
}
function push_unsubscribe(int $userId, string $endpoint): bool {
    if ($endpoint === '') return false;
    $hash = hash('sha256', $endpoint);
    $n = push_exec_n('UPDATE dbo.OG_PushSubscriptions SET IsActive=0 WHERE EndpointHash=? AND UserId=? AND IsActive=1', [$hash, $userId]);
    if ($n) og_audit($userId, $userId, 'push_disabled', null, ['reason'=>'turned off on the device or signed out']);
    return (bool)$n;
}
/** Turns off every device of a person (archived, sign-in blocked, all module roles removed). */
function push_disable_user(int $userId, string $reason): void {
    if (!push_ready(false)) return;
    $n = push_exec_n('UPDATE dbo.OG_PushSubscriptions SET IsActive=0 WHERE UserId=? AND IsActive=1', [$userId]);
    og_exec("UPDATE dbo.OG_PushDeliveries SET Status=N'dropped' WHERE Status=N'queued' AND SubscriptionId IN (SELECT Id FROM dbo.OG_PushSubscriptions WHERE UserId=?)", [$userId]);
    if ($n) og_audit(null, $userId, 'push_disabled', null, ['reason'=>$reason, 'devices'=>$n]);
}
function push_devices(int $userId): array {
    return og_all('SELECT Id, Platform, CreatedAt, LastSeenAt, LastSuccessAt, FailCount, EndpointHash FROM dbo.OG_PushSubscriptions WHERE UserId=? AND IsActive=1 ORDER BY LastSeenAt DESC', [$userId]);
}
