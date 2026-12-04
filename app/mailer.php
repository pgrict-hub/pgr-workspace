<?php
declare(strict_types=1);
/*
 * Outgoing email through an existing mailbox (SMTP) — no server or IIS setting needed.
 *
 * Set it up in the workspace: Administration → Outgoing email (Workspace settings right; v4.4.0 — before: Facility Scheduler → Settings → Email). Those settings are stored in
 * dbo.OGFB_Settings (keys mail_*), the password encrypted, and are used by every module that sends email.
 *
 * Older setups may still have it in connection.php — used only when nothing is saved in the workspace:
 *   'smtp_host' => 'smtp.gmail.com', 'smtp_port' => 587, 'smtp_secure' => 'tls',   // 'ssl' for port 465
 *   'smtp_username' => 'govromblon@gmail.com', 'smtp_password' => 'app password',
 *   'mail_from' => 'govromblon@gmail.com', 'mail_from_name' => 'PGR Facilities Booking System',
 *
 * Uses the bundled PHPMailer 7.0.2 (vendor/phpmailer, LGPL-2.1) and the Mozilla CA bundle (vendor/cacert.pem, MPL-2.0)
 * so TLS works on Windows PHP without an openssl.cafile setting in php.ini.
 */
require_once dirname(__DIR__).'/vendor/phpmailer/src/Exception.php';
require_once dirname(__DIR__).'/vendor/phpmailer/src/PHPMailer.php';
require_once dirname(__DIR__).'/vendor/phpmailer/src/SMTP.php';

const OG_MAIL_KEYS = ['mail_enabled', 'mail_host', 'mail_port', 'mail_secure', 'mail_username', 'mail_password', 'mail_from', 'mail_from_name', 'mail_reply_to', 'mail_bcc'];
const OG_MAIL_PRESETS = [
    'gmail' => ['label'=>'Gmail', 'host'=>'smtp.gmail.com', 'port'=>587, 'secure'=>'tls'],
    'm365'  => ['label'=>'Microsoft 365 / Outlook', 'host'=>'smtp.office365.com', 'port'=>587, 'secure'=>'tls'],
    'other' => ['label'=>'Other mail server', 'host'=>'', 'port'=>587, 'secure'=>'tls'],
];

/* ---------------------------------------------------------------- secrets */
function og_mail_key(): string {
    $c = og_config();
    return hash('sha256', 'OGMAIL|'.($c['server'] ?? '').'|'.($c['database'] ?? '').'|'.($c['password'] ?? '').'|'.($c['app_secret'] ?? ''), true);
}
function og_mail_seal(string $plain): string {
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', og_mail_key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($ct === false) og_fail('Encryption is not available on this server (OpenSSL).', 500);
    return 'v1:'.base64_encode($iv.$tag.$ct);
}
function og_mail_open(string $blob): string {
    if (!str_starts_with($blob, 'v1:')) return '';
    $raw = base64_decode(substr($blob, 3), true);
    if ($raw === false || strlen($raw) < 29) return '';
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', og_mail_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? '' : $plain;
}

/* ---------------------------------------------------------------- settings */
/** Raw mail_* rows saved in the workspace (empty when Facility Scheduler is not installed). */
function og_mail_saved(bool $reset = false): array {
    static $cache;
    if ($reset) { $cache = null; return []; }
    if ($cache !== null) return $cache;
    $cache = array_fill_keys(OG_MAIL_KEYS, '');
    try {
        $exists = og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.OGFB_Settings',N'U') IS NULL THEN 0 ELSE 1 END AS x");
        if ($exists && (int)$exists['x'] === 1) {
            $marks = implode(',', array_fill(0, count(OG_MAIL_KEYS), '?'));
            foreach (og_all("SELECT KeyName, Value FROM dbo.OGFB_Settings WHERE KeyName IN ($marks)", OG_MAIL_KEYS) as $r) $cache[$r['KeyName']] = (string)$r['Value'];
        }
    } catch (Throwable $ignored) {}
    return $cache;
}
/** The configuration actually used: the workspace settings when saved, otherwise connection.php. */
function og_mail_config(): array {
    $s = og_mail_saved();
    if (trim($s['mail_host']) !== '') {
        $pw = $s['mail_password'] !== '' ? og_mail_open($s['mail_password']) : '';
        return ['source'=>'workspace', 'enabled'=>$s['mail_enabled'] === '1', 'host'=>trim($s['mail_host']), 'port'=>(int)($s['mail_port'] ?: 587), 'secure'=>$s['mail_secure'] ?: 'tls',
            'username'=>trim($s['mail_username']), 'password'=>$pw, 'password_unreadable'=>$s['mail_password'] !== '' && $pw === '',
            'from'=>trim($s['mail_from'] ?: $s['mail_username']), 'from_name'=>trim($s['mail_from_name']) ?: 'Office of the Governor, Romblon', 'reply_to'=>trim($s['mail_reply_to']), 'bcc'=>trim($s['mail_bcc'])];
    }
    $c = og_config();
    if (trim((string)($c['smtp_host'] ?? '')) !== '') {
        return ['source'=>'connection', 'enabled'=>true, 'host'=>trim((string)$c['smtp_host']), 'port'=>(int)($c['smtp_port'] ?? 587), 'secure'=>strtolower((string)($c['smtp_secure'] ?? 'tls')),
            'username'=>(string)($c['smtp_username'] ?? ''), 'password'=>(string)($c['smtp_password'] ?? ''), 'password_unreadable'=>false,
            'from'=>(string)($c['mail_from'] ?? $c['smtp_username'] ?? ''), 'from_name'=>(string)($c['mail_from_name'] ?? 'PGR Facilities Booking System'), 'reply_to'=>(string)($c['mail_reply_to'] ?? ''), 'bcc'=>(string)($c['mail_bcc'] ?? '')];
    }
    return ['source'=>'none', 'enabled'=>false, 'host'=>'', 'port'=>587, 'secure'=>'tls', 'username'=>'', 'password'=>'', 'password_unreadable'=>false, 'from'=>'', 'from_name'=>'Office of the Governor, Romblon', 'reply_to'=>'', 'bcc'=>''];
}
function og_mail_enabled(): bool { $c = og_mail_config(); return $c['enabled'] && $c['host'] !== '' && $c['from'] !== ''; }
/** What the browser may see — never the password. */
function og_mail_public(): array {
    $c = og_mail_config();
    unset($c['password']);
    $c['has_password'] = og_mail_saved()['mail_password'] !== '' || ($c['source'] === 'connection' && (string)(og_config()['smtp_password'] ?? '') !== '');
    $c['on'] = og_mail_enabled();
    $c['presets'] = OG_MAIL_PRESETS;
    $c['preset'] = $c['host'] === 'smtp.gmail.com' ? 'gmail' : ($c['host'] === 'smtp.office365.com' ? 'm365' : ($c['host'] === '' ? 'gmail' : 'other'));
    return $c;
}
function og_mail_valid_list(string $list, string $label): string {
    $out = [];
    foreach (preg_split('/[\s,;]+/', $list) ?: [] as $a) { if ($a === '') continue; if (!filter_var($a, FILTER_VALIDATE_EMAIL)) og_fail("The $label “{$a}” is not a valid email address.", 422); $out[] = $a; }
    return implode(', ', array_unique($out));
}
/** Saves the mail settings in the workspace. A blank password keeps the stored one. Returns og_mail_public(). */
function og_mail_save(array $actor, array $d): array {
    $str = static fn(string $k, int $max) => mb_substr(trim(is_scalar($d[$k] ?? null) ? (string)$d[$k] : ''), 0, $max);
    $host = $str('host', 200); $port = (int)($d['port'] ?? 587); $secure = in_array($d['secure'] ?? '', ['tls', 'ssl', 'none'], true) ? (string)$d['secure'] : 'tls';
    $user = $str('username', 200); $from = $str('from', 200) ?: $user; $fromName = $str('from_name', 200); $replyTo = $str('reply_to', 400); $bcc = $str('bcc', 400);
    $enabled = !empty($d['enabled']) ? '1' : '0';
    if ($host === '' || !preg_match('/^[A-Za-z0-9.-]+$/', $host)) og_fail('Enter the mail server (for Gmail: smtp.gmail.com).', 422);
    if ($port < 1 || $port > 65535) og_fail('Enter a valid port (587 for Gmail).', 422);
    if ($user !== '' && !filter_var($user, FILTER_VALIDATE_EMAIL) && str_contains($host, 'gmail')) og_fail('For Gmail, the username is the full address, e.g. govromblon@gmail.com.', 422);
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) og_fail('Enter the sender address, e.g. govromblon@gmail.com.', 422);
    $replyTo = og_mail_valid_list($replyTo, 'reply-to address'); $bcc = og_mail_valid_list($bcc, 'copy (BCC) address');
    $vals = ['mail_enabled'=>$enabled, 'mail_host'=>$host, 'mail_port'=>(string)$port, 'mail_secure'=>$secure, 'mail_username'=>$user, 'mail_from'=>$from, 'mail_from_name'=>$fromName, 'mail_reply_to'=>$replyTo, 'mail_bcc'=>$bcc];
    $pw = preg_replace('/\s+/', '', is_scalar($d['password'] ?? null) ? (string)$d['password'] : '') ?? '';   // Gmail shows app passwords in groups of four
    if ($pw !== '') $vals['mail_password'] = og_mail_seal($pw);
    if (!empty($d['clear_password'])) $vals['mail_password'] = '';
    if ($enabled === '1' && $pw === '' && og_mail_saved()['mail_password'] === '' && $user !== '') og_fail('Enter the app password before turning email on.', 422);
    foreach ($vals as $k => $v) {
        og_exec('UPDATE dbo.OGFB_Settings SET Value=?, UpdatedBy=?, UpdatedAt=SYSUTCDATETIME() WHERE KeyName=?', [$v, (string)$actor['id'], $k]);
        og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.OGFB_Settings WHERE KeyName=?) INSERT dbo.OGFB_Settings(KeyName,Value,UpdatedBy) VALUES(?,?,?)', [$k, $k, $v, (string)$actor['id']]);
    }
    og_mail_saved(true);
    return og_mail_public();
}

/* ---------------------------------------------------------------- v4.4.0: Administration → Outgoing email */
/** Saves the settings (og_mail_save: validated, the password sealed) and records the change without any password. */
function og_mail_admin_save(array $actor, array $d): array {
    $before = og_mail_public();
    $after = og_mail_save($actor, $d);
    og_audit((int)$actor['id'], null, 'mail_settings_saved', ['host'=>$before['host'], 'from'=>$before['from'], 'on'=>$before['on'], 'source'=>$before['source']],
        ['host'=>$after['host'], 'from'=>$after['from'], 'on'=>$after['on'], 'password_replaced'=>trim(is_scalar($d['password'] ?? null) ? (string)$d['password'] : '') !== '']);
    return $after;
}
/** Sends a test message with the settings as saved (even while email is switched off), and records the result. */
function og_mail_admin_test(array $actor, string $to): array {
    $to = trim($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) og_fail('Enter the address that should receive the test email.', 422);
    $c = og_mail_config();
    if ($c['source'] === 'none') og_fail('Save the email settings first.', 422);
    $when = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('F j, Y g:i A');
    $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#22302e"><p>This is a test from <strong>PGR-WORKSPACE</strong>, Province of Romblon.</p>'
        .'<p>If you are reading this, Travel Orders and the other emails of PGR-WORKSPACE from <strong>'.og_html($c['from']).'</strong> will be delivered.</p>'
        .'<p style="color:#5f6f6d;font-size:13px">Sent '.og_html($when).' by '.og_html((string)($actor['full_name'] ?? '')).'.</p></div>';
    $text = "This is a test from PGR-WORKSPACE, Province of Romblon.\nIf you are reading this, Travel Orders and the other emails of PGR-WORKSPACE from {$c['from']} will be delivered.\nSent $when by ".(string)($actor['full_name'] ?? '').'.';
    $res = og_send_mail($to, 'Test email — PGR-WORKSPACE', $html, $text, [], $c);
    og_audit((int)$actor['id'], null, 'mail_test', null, ['to'=>$to, 'status'=>$res['status']]);
    return $res + ['to'=>$to];
}

/* ---------------------------------------------------------------- sending */
/** v5.3.2: the Capitol seal and the name of the Province at the top of every email. The seal travels inside the email (cid:pgr-seal),
 * so it shows even where outside images are blocked. A missing or unreadable seal file leaves the text header only; never stops a send. */
function og_mail_branded(string $html, ?PHPMailer\PHPMailer\PHPMailer $m = null): string {
    $seal = __DIR__.'/mail_seal.png'; $img = '';
    if ($m !== null && is_file($seal)) {
        try { if ($m->addEmbeddedImage($seal, 'pgr-seal', 'seal.png', PHPMailer\PHPMailer\PHPMailer::ENCODING_BASE64, 'image/png'))
            $img = '<td style="padding:0 12px 0 0;vertical-align:middle;width:56px"><img src="cid:pgr-seal" width="56" height="56" alt="Seal of the Province of Romblon" style="display:block;width:56px;height:56px;border:0"></td>'; }
        catch (Throwable) { $img = ''; }
    }
    $head = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 18px 0;border-collapse:collapse"><tr>'.$img
        .'<td style="vertical-align:middle;font-family:Arial,Helvetica,sans-serif;color:#1f2a37;line-height:1.3">'
        .'<div style="font-size:12px;color:#4b5768">Republic of the Philippines</div>'
        .'<div style="font-size:15px;font-weight:bold;letter-spacing:.02em">PROVINCIAL GOVERNMENT OF ROMBLON</div>'
        .'<div style="font-size:12px;color:#4b5768">Romblon, Romblon</div></td></tr></table>';
    if (preg_match('/<body\b[^>]*>/i', $html, $mm, PREG_OFFSET_CAPTURE)) { $at = $mm[0][1] + strlen($mm[0][0]); return substr($html, 0, $at).$head.substr($html, $at); }
    return $head.$html;
}
/** Sends one email. Returns ['status'=>'sent'|'failed'|'off', 'error'=>string, 'hint'=>string]. Never throws. */
function og_send_mail(string $to, string $subject, string $html, string $text, array $attachments = [], ?array $config = null): array {
    $c = $config ?? og_mail_config();
    if ($config === null && !og_mail_enabled()) return ['status'=>'off', 'error'=>'Email is not switched on (Administration → Outgoing email).', 'hint'=>''];
    if ($c['password_unreadable']) return ['status'=>'failed', 'error'=>'The stored mail password can no longer be read (connection.php changed). Enter the app password again in Administration → Outgoing email.', 'hint'=>''];
    try {
        $m = new PHPMailer\PHPMailer\PHPMailer(true);
        $m->isSMTP();
        $m->Host = $c['host'];
        $m->Port = (int)$c['port'];
        $secure = strtolower((string)$c['secure']);
        $m->SMTPSecure = $secure === 'ssl' ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : ($secure === 'none' ? '' : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS);
        if ($secure === 'none') $m->SMTPAutoTLS = false;
        $bundle = dirname(__DIR__).'/vendor/cacert.pem';
        if (is_file($bundle)) $m->SMTPOptions = ['ssl'=>['cafile'=>$bundle, 'verify_peer'=>true, 'verify_peer_name'=>true]];
        $m->SMTPAuth = $c['username'] !== '';
        $m->Username = $c['username'];
        $m->Password = $c['password'];
        $m->Timeout = 10;
        $m->CharSet = 'UTF-8';
        $m->setFrom($c['from'] ?: $c['username'], $c['from_name']);
        $m->addAddress($to);
        foreach (preg_split('/[\s,;]+/', (string)$c['reply_to']) ?: [] as $a) if ($a !== '') $m->addReplyTo($a);
        foreach (preg_split('/[\s,;]+/', (string)$c['bcc']) ?: [] as $a) if ($a !== '' && strcasecmp($a, $to) !== 0) $m->addBCC($a);
        $m->Subject = $subject;
        $m->isHTML(true);
        $m->Body = og_mail_branded($html, $m);   // v5.3.2: Capitol seal header on every email
        $m->AltBody = $text;
        foreach ($attachments as $a) $m->addStringAttachment($a['bytes'], $a['name'], PHPMailer\PHPMailer\PHPMailer::ENCODING_BASE64, $a['mime']);
        $m->send();
        return ['status'=>'sent', 'error'=>'', 'hint'=>''];
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        error_log('OG mail to '.$to.' failed: '.$msg);
        return ['status'=>'failed', 'error'=>mb_substr($msg, 0, 480), 'hint'=>og_mail_explain($msg, $c)];
    }
}
/** Turns an SMTP error into a plain instruction for the person setting it up. */
function og_mail_explain(string $error, array $c): string {
    $e = strtolower($error); $gmail = str_contains((string)$c['host'], 'gmail');
    if (str_contains($e, 'could not authenticate') || str_contains($e, '535') || str_contains($e, 'username and password not accepted') || str_contains($e, 'authentication'))
        return $gmail ? 'Gmail refused the sign-in. Use the 16-letter App Password (not the normal Gmail password), and check that 2-Step Verification is on for '.$c['username'].'.'
                      : 'The mail server refused the username or password.';
    if (str_contains($e, 'certificate') || str_contains($e, 'ssl operation failed') || str_contains($e, 'crypto'))
        return 'The secure connection could not be verified. Make sure vendor/cacert.pem is on the server; if the office network inspects HTTPS traffic, IT must allow '.$c['host'].' through.';
    if (str_contains($e, 'connect') || str_contains($e, 'timed out') || str_contains($e, 'unreachable') || str_contains($e, 'refused'))
        return 'The server could not reach '.$c['host'].' on port '.$c['port'].'. The office firewall is probably blocking outgoing email — ask IT to allow the web server to connect to '.$c['host'].' port '.$c['port'].' (or try port 465 with SSL).';
    if (str_contains($e, 'daily') || str_contains($e, 'limit'))
        return 'The mailbox reached its sending limit for today (Gmail: about 500 recipients a day). Sending works again tomorrow.';
    if (str_contains($e, 'invalid address') || str_contains($e, 'recipient'))
        return 'The recipient address was refused. Check the email address on the booking.';
    return '';
}
