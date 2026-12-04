<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.0.7 — My Profile: e-signature image and digital certificate (.p12), and Administration → Signatory Management.
 *
 * E-SIGNATURE IMAGE  The same picture the Leave and Travel forms print (dbo.portal_files, kind 'signature', in the Tracking System
 *                    database; script 045). My Profile is only another place to add, replace or remove it; the checks are those of
 *                    app/wf_files.php (content-sniffed PNG/JPEG, dimensions, 2 MB, parts of at most 48 KB). It is an IMAGE: it is never
 *                    called a digital signature.
 * DIGITAL CERTIFICATE (.p12 / .pfx)  Stored in dbo.PGR_UserCertificates (script 044) in the PGR-WORKSPACE database:
 *                    - the file is opened with the password the person types (a wrong password, an expired or not-yet-valid
 *                      certificate, a certificate that is not a personal one, one without its private key, or one that belongs to
 *                      someone else — the name on it must match the name on the account — is refused and nothing is stored);
 *                    - the file is then kept ONLY as an AES-256-GCM sealed value (like the Job Orders certificate); the password is
 *                      used once, never stored, never written to a log or an audit row, and the browser never receives the file again;
 *                    - at most 8 wrong passwords per person in 15 minutes.
 *                    Signing real PDFs with it is NOT done yet: because the password is not kept, a later signing step will ask the
 *                    person for it at the moment of signing. What is checked is what the certificate says about itself; the chain of
 *                    trust up to the issuing authority (PNPKI) is not verified here.
 * SIGNATORY MANAGEMENT  Administration (right 'signatories'): who has an image or a certificate, its validity, and removal with a
 *                    reason. Never shows, downloads or uses either.
 */
require_once __DIR__.'/auth.php';
require_once __DIR__.'/wf_files.php';

const PGR_CERT_MAX_BYTES = 36864;      // one .p12 / .pfx: sent in ONE request (base64 ≈ 48 KB), under the 64 KB request limit that is not changed
const PGR_CERT_BODY_BYTES = 61440;     // largest JSON body of that request
const PGR_CERT_MAX_FAILS = 8;          // wrong passwords per person within 15 minutes
const PGR_CERT_MAX_TRIES = 12;         // checks of any kind per person within 15 minutes (each one costs the server some work)
const PGR_CERT_MAX_ITER = 1000000;     // largest key-stretching count a file may declare (Windows, Java and OpenSSL write 2,000 to 600,000)
const PGR_CERT_SOON_DAYS = 60;         // "expires soon"
const PGR_CERT_SETUP_SCRIPT = 'database/044_pgr_user_certificates.sql';

/* ====================================================================================== sealing */

function pgr_cert_installed(bool $fresh = false): bool {
    static $ok = null;
    if ($ok !== null && !$fresh) return $ok;
    return $ok = !empty(og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.PGR_UserCertificates', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ok")['ok']);
}
function pgr_cert_setup_message(): string {
    return 'The digital certificate part of My Profile is not set up yet. Ask IT to run '.PGR_CERT_SETUP_SCRIPT.' on the PGR-WORKSPACE database in SQL Server Management Studio.';
}
/** Key for the sealed file: derived from values in connection.php (the same way the Job Orders certificate is protected), so a copy of the
 *  database alone cannot open it. 'cert_secret' (optional, connection.sample.php) makes the key independent of the database password. */
function pgr_cert_key(): string {
    $c = og_config();
    return hash('sha256', 'PGRUC1|'.($c['server'] ?? '').'|'.($c['database'] ?? '').'|'.($c['password'] ?? '').'|'.($c['cert_secret'] ?? $c['jo_secret'] ?? ''), true);
}
/** The sealed value is tied to its owner (the account id is authenticated data): a sealed file copied onto another person's row does not open. */
function pgr_cert_seal(string $plain, int $uid): string {
    if (!in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) og_fail('Encryption (AES-256-GCM) is not available on this server, so a certificate cannot be stored safely. Tell IT.', 500);
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', pgr_cert_key(), OPENSSL_RAW_DATA, $iv, $tag, 'PGRUC2|'.$uid, 16);
    if ($ct === false || strlen($tag) !== 16) og_fail('The certificate could not be sealed. Tell IT.', 500);
    return 'v2:'.base64_encode($iv.$tag.$ct);
}
/** The opposite of pgr_cert_seal(); '' when the value is damaged, the key changed or it belongs to another account. (Used by tests and by the future signing step.) */
function pgr_cert_unseal(?string $blob, int $uid): string {
    if ($blob === null || !str_starts_with($blob, 'v2:')) return '';
    $raw = base64_decode(substr($blob, 3), true);
    if ($raw === false || strlen($raw) < 29) return '';
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', pgr_cert_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'PGRUC2|'.$uid);
    return $plain === false ? '' : $plain;
}

/* ====================================================================================== owner check */

/** Upper-case letters of a name, one word each: accents folded, initials, titles, suffixes and name particles left out. */
function pgr_name_tokens(string $name): array {
    $s = strtr($name, ['ñ'=>'n','Ñ'=>'N','á'=>'a','à'=>'a','â'=>'a','ä'=>'a','Á'=>'A','À'=>'A','Â'=>'A','Ä'=>'A','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','É'=>'E','È'=>'E','Ê'=>'E','Ë'=>'E',
        'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','Í'=>'I','Ì'=>'I','Î'=>'I','Ï'=>'I','ó'=>'o','ò'=>'o','ô'=>'o','ö'=>'o','Ó'=>'O','Ò'=>'O','Ô'=>'O','Ö'=>'O','ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','Ú'=>'U','Ù'=>'U','Û'=>'U','Ü'=>'U']);
    $s = strtoupper((string)preg_replace('/[^A-Za-z]+/', ' ', $s));
    $skip = ['JR', 'SR', 'II', 'III', 'IV', 'ENGR', 'ATTY', 'DR', 'HON', 'MR', 'MS', 'MRS', 'ARCH', 'DE', 'DEL', 'DELA', 'DELAS', 'DELOS', 'LA', 'LAS', 'LOS', 'SAN', 'SANTA', 'VAN', 'VON', 'DI', 'DA', 'DO', 'EL'];
    $out = [];
    foreach (preg_split('/\s+/', trim($s)) ?: [] as $t) if (strlen($t) >= 2 && !in_array($t, $skip, true)) $out[] = $t;
    return array_values(array_unique($out));
}
function pgr_name_token_match(string $a, string $b): bool {
    return $a === $b || ($a === 'MA' && $b === 'MARIA') || ($b === 'MA' && $a === 'MARIA');   // words must be the same; only "Ma." = "Maria" is accepted as an abbreviation
}
/** Does the name on the certificate belong to the account's name? Every word of the shorter name must be found in the other; at least two words. */
function pgr_cert_owner_match(string $accountName, string $certName): bool {
    $a = pgr_name_tokens($accountName); $c = pgr_name_tokens($certName);
    if (count($a) < 2 || count($c) < 2) return false;
    [$short, $long] = count($a) <= count($c) ? [$a, $c] : [$c, $a];
    foreach ($short as $t) {
        $found = false;
        foreach ($long as $u) if (pgr_name_token_match($t, $u)) { $found = true; break; }
        if (!$found) return false;
    }
    return true;
}

/* ====================================================================================== inspecting a .p12 */

/**
 * Reads the outer structure of a .p12 (nothing is decrypted) and returns the largest key-stretching count it declares in plain view:
 * the MAC, the encrypted-data block and a shrouded key bag each carry "salt, iterations". A file that declares millions of rounds
 * would keep the server busy for minutes when its password is tried, so such a file is refused before it is opened.
 * Tolerant by design: a part that cannot be read is skipped (the server-wide one-at-a-time lock and the per-person limit still apply).
 */
function pgr_der_scan(string $d, int $o, int $end, int $depth, bool $stopAtEoc, array &$st): ?int {
    $prev = null;   // the previous primitive sibling: [tag, value]
    while ($o < $end) {
        if (++$st['nodes'] > 4000) return null;
        if ($stopAtEoc && $o + 1 < $end && $d[$o] === "\0" && $d[$o + 1] === "\0") return $o + 2;
        $tag = ord($d[$o++]);
        if (($tag & 0x1F) === 0x1F || $o >= $end) return null;
        $len = ord($d[$o++]);
        $constructed = ($tag & 0x20) !== 0;
        if ($len === 0x80) {   // BER, length not known in advance: the content runs to a 00 00 marker
            if (!$constructed || $depth >= 24) return null;
            $o = pgr_der_scan($d, $o, $end, $depth + 1, true, $st);
            if ($o === null) return null;
            $prev = null;
            continue;
        }
        if ($len & 0x80) {
            $k = $len & 0x7F;
            if ($k < 1 || $k > 4 || $o + $k > $end) return null;
            $len = 0;
            for ($i = 0; $i < $k; $i++) $len = ($len << 8) | ord($d[$o + $i]);
            $o += $k;
        }
        if ($len < 0 || $o + $len > $end) return null;
        if ($constructed) {
            if ($depth >= 24 || pgr_der_scan($d, $o, $o + $len, $depth + 1, false, $st) === null) return null;
            $prev = null;
        } else {
            $val = substr($d, $o, $len);
            if ($tag === 0x02 && $prev !== null && $prev[0] === 0x04 && strlen($prev[1]) <= 64) {   // "salt, iterations"
                $int = ltrim($val, "\0");
                $st['max'] = max($st['max'], strlen($int) > 6 ? PHP_INT_MAX : (int)hexdec(bin2hex($int) ?: '0'));
            } elseif ($tag === 0x04 && $len > 3 && $val[0] === "\x30" && $depth < 24) {
                // an OCTET STRING can hold more DER (the authenticated safe, the safe contents); ciphertext does not parse, and its result is dropped
                $inner = ['nodes'=>$st['nodes'], 'max'=>0];
                if (pgr_der_scan($d, $o, $o + $len, $depth + 1, false, $inner) !== null) { $st['max'] = max($st['max'], $inner['max']); $st['nodes'] = $inner['nodes']; }
            }
            $prev = [$tag, $val];
        }
        $o += $len;
    }
    return $stopAtEoc ? null : $o;
}
function pgr_cert_max_iterations(string $bytes): int {
    $st = ['nodes'=>0, 'max'=>0];
    pgr_der_scan($bytes, 0, strlen($bytes), 0, false, $st);
    return (int)$st['max'];
}

/**
 * Opens a .p12 with its password and checks it. Returns the certificate's public facts, or fails with the reason (nothing is stored here).
 * $why (out) = a short code for the audit trail: 'format' | 'heavy' | 'password' | 'legacy' | 'key' | 'expired' | 'notyet' | 'ca' | 'owner' | 'unreadable'.
 */
function pgr_cert_inspect(string $bytes, string $password, string $accountName, ?string &$why = null, ?int $now = null): array {
    $now ??= time();
    $why = 'format';
    if (strlen($bytes) < 100 || $bytes[0] !== "\x30" || str_contains(substr($bytes, 0, 64), '-----BEGIN'))
        og_fail('This does not look like a .p12 / .pfx certificate file. Choose the file you exported with its private key (it ends in .p12 or .pfx).', 422);
    if (pgr_cert_max_iterations($bytes) > PGR_CERT_MAX_ITER) {
        $why = 'heavy';
        og_fail('This file uses an unusually heavy password protection, so it was not opened. Export the certificate again with the standard settings (Windows: TripleDES-SHA1 or AES256-SHA256).', 422);
    }
    $certs = [];
    while (openssl_error_string() !== false) { /* clear old errors so only this call's are read below */ }
    if (!@openssl_pkcs12_read($bytes, $certs, $password)) {
        $err = ''; while (($e = openssl_error_string()) !== false) $err .= $e.' ';
        if (stripos($err, 'unsupported') !== false || stripos($err, 'digital envelope') !== false || stripos($err, 'rc2') !== false) {
            $why = 'legacy';
            og_fail('This .p12 was packed with an old cipher (RC2-40 / 3DES) that this server\'s OpenSSL no longer opens. Export it again from Windows (certmgr → your certificate → Export → “Yes, export the private key” → TripleDES-SHA1 or AES256-SHA256) and add the new file.', 422);
        }
        $why = 'password';
        og_fail('The certificate could not be opened. Check the password and the file.', 422);
    }
    if (empty($certs['cert']) || empty($certs['pkey'])) { $why = 'key'; og_fail('The file has no certificate with its private key.', 422); }
    if (!@openssl_x509_check_private_key($certs['cert'], $certs['pkey'])) { $why = 'key'; og_fail('The private key in the file does not belong to its certificate.', 422); }
    $x = @openssl_x509_parse($certs['cert']);
    if (!is_array($x)) { $why = 'unreadable'; og_fail('The certificate inside the file could not be read.', 422); }
    $from = (int)($x['validFrom_time_t'] ?? 0); $to = (int)($x['validTo_time_t'] ?? 0);
    if ($to < $now) { $why = 'expired'; og_fail('This certificate expired on '.gmdate('F j, Y', $to).'. Add the renewed certificate.', 422); }
    if ($from > $now + 86400) { $why = 'notyet'; og_fail('This certificate is not valid until '.gmdate('F j, Y', $from).'.', 422); }
    if (stripos((string)($x['extensions']['basicConstraints'] ?? ''), 'CA:TRUE') !== false) { $why = 'ca'; og_fail('This is a certificate authority certificate, not a personal one. Add your own certificate.', 422); }
    $cn = $x['subject']['CN'] ?? '';
    if (is_array($cn)) $cn = (string)($cn[0] ?? '');
    $cn = trim((string)$cn);
    if ($cn === '') { $why = 'owner'; og_fail('The certificate does not carry a name, so it cannot be matched to your account.', 422); }
    if (!pgr_cert_owner_match($accountName, $cn)) {
        $why = 'owner';
        og_fail('This certificate is issued to “'.mb_substr($cn, 0, 80).'”, which does not match the name on your account (“'.mb_substr($accountName, 0, 80).'”). A certificate can only be added to its owner’s profile. If your name is written differently in HRMIS, ask HR to correct it.', 422);
    }
    $issuer = $x['issuer']['CN'] ?? ($x['issuer']['O'] ?? '');
    if (is_array($issuer)) $issuer = (string)($issuer[0] ?? '');
    $why = '';
    return ['subject'=>mb_substr($cn, 0, 300), 'issuer'=>mb_substr(trim((string)$issuer), 0, 300), 'serial'=>mb_substr((string)($x['serialNumberHex'] ?? ''), 0, 80),
        'fingerprint'=>(string)(@openssl_x509_fingerprint($certs['cert'], 'sha256') ?: hash('sha256', $certs['cert'])), 'validFrom'=>gmdate('Y-m-d', max(0, $from)), 'validTo'=>gmdate('Y-m-d', $to)];
}

/** What the screens may show about a certificate row (never the sealed file). */
function pgr_cert_public(array $r, ?int $now = null): array {
    $now ??= time();
    $to = strtotime((string)$r['ValidTo'].' 23:59:59 UTC') ?: 0;
    $days = (int)floor(($to - $now) / 86400);
    return ['subject'=>(string)$r['Subject'], 'issuer'=>(string)$r['Issuer'], 'validFrom'=>substr((string)$r['ValidFrom'], 0, 10), 'validTo'=>substr((string)$r['ValidTo'], 0, 10), 'daysLeft'=>$days,
        'state'=>$to < $now ? 'expired' : ($days <= PGR_CERT_SOON_DAYS ? 'soon' : 'valid'), 'fingerprint'=>strtoupper(implode(':', str_split(substr((string)$r['Fingerprint'], 0, 16), 2))).'…',
        'file'=>(string)$r['FileName'], 'bytes'=>(int)$r['ByteSize'], 'at'=>(string)$r['UploadedAt']];
}
function pgr_cert_status(array $user): array {
    if (!pgr_cert_installed()) return ['installed'=>false, 'has'=>false, 'message'=>pgr_cert_setup_message(), 'max_bytes'=>PGR_CERT_MAX_BYTES];
    $r = og_one('SELECT UserId, Subject, Issuer, Fingerprint, ValidFrom, ValidTo, FileName, ByteSize, UploadedAt FROM dbo.PGR_UserCertificates WHERE UserId=?', [(int)$user['id']]);
    return ['installed'=>true, 'has'=>(bool)$r, 'max_bytes'=>PGR_CERT_MAX_BYTES, 'certificate'=>$r ? pgr_cert_public($r) : null,
        'note'=>'Kept sealed. The password is used once to check the file and is never stored; signing documents with it is not switched on yet.'];
}
/** How many audit rows of this kind the person has within 15 minutes of their newest check. "Now" is the newest cert_try row itself, so the window does not depend on the database clock or its time zone. */
function pgr_cert_recent(int $userId, string $action): int {
    return (int)(og_one("SELECT COUNT(*) AS n FROM dbo.og_audit a CROSS JOIN (SELECT MAX(created_at) AS mx FROM dbo.og_audit WHERE actor_id=? AND action=N'cert_try') m
        WHERE a.actor_id=? AND a.action=? AND DATEDIFF(SECOND, a.created_at, m.mx) < 900", [$userId, $userId, $action])['n'] ?? 0);
}
/** Call after this check's own cert_try row is written. */
function pgr_cert_throttle(int $userId): void {
    if (pgr_cert_recent($userId, 'cert_failed') >= PGR_CERT_MAX_FAILS || pgr_cert_recent($userId, 'cert_try') > PGR_CERT_MAX_TRIES)
        og_fail('Too many tries. Wait about 15 minutes and try again.', 429);
}
function pgr_cert_audit(?int $actor, ?int $target, string $action, array $detail): void {
    try { og_audit($actor, $target, $action, null, $detail); } catch (Throwable $e) { error_log('PGR certificate audit: '.$e->getMessage()); }   // the log never decides the outcome
}

/** Adds or replaces the signed-in person's certificate. $d = ['name', 'data' (base64 of the file), 'password']. */
function pgr_cert_upload(array $user, array $d): array {
    if (!pgr_cert_installed()) og_fail(pgr_cert_setup_message(), 503);
    $uid = (int)$user['id'];
    $name = trim(basename(str_replace('\\', '/', is_string($d['name'] ?? null) ? $d['name'] : '')));
    if ($name === '' || mb_strlen($name) > 200 || preg_match('/[\x00-\x1F]/', $name)) og_fail('Check the file name (maximum 200 characters).');
    if (!preg_match('/\.(p12|pfx)$/i', $name)) og_fail('Choose a .p12 or .pfx file.');
    $password = $d['password'] ?? '';
    if (!is_string($password) || strlen($password) > 256) og_fail('Check the password (maximum 256 characters).');
    $b64 = $d['data'] ?? '';
    if (!is_string($b64) || $b64 === '' || strlen($b64) > (int)ceil(PGR_CERT_MAX_BYTES * 4 / 3) + 8) og_fail('The file is too large. A certificate file is normally under 10 KB; the limit is '.intdiv(PGR_CERT_MAX_BYTES, 1024).' KB. Export it again without the extra certificates in the chain.', 413);
    $bytes = base64_decode($b64, true);
    if ($bytes === false || $bytes === '' || strlen($bytes) > PGR_CERT_MAX_BYTES) og_fail('The file did not arrive intact. Choose it again.', 400);
    // Opening a .p12 costs the server real work (the password is stretched thousands of times), so: one check at a time on the whole server,
    // every check counted BEFORE the file is opened, and the reason of a refusal kept even though the refusal itself ends the request.
    $why = ''; $info = null; $refused = null;
    og_tx(function () use ($uid, $user, $bytes, $password, &$why, &$info, &$refused) {
        try { og_applock('pgr-cert-check', 4000); }
        catch (OgError $e) { og_fail('The certificate checker is busy with another upload. Try again in a moment.', 429); }
        pgr_cert_audit($uid, $uid, 'cert_try', []);
        pgr_cert_throttle($uid);
        try { $info = pgr_cert_inspect($bytes, $password, (string)($user['full_name'] ?? ''), $why); }
        catch (OgError $e) {
            pgr_cert_audit($uid, $uid, 'cert_failed', ['why'=>$why]);   // only the reason: never the password, the file or the certificate
            $refused = $e;
        }
    });
    if ($refused !== null) throw $refused;
    $sealed = pgr_cert_seal($bytes, $uid);
    og_tx(function () use ($uid, $sealed, $info, $name, $bytes) {
        og_exec('DELETE FROM dbo.PGR_UserCertificates WHERE UserId=?', [$uid]);   // replaces this person's own certificate
        og_exec('INSERT dbo.PGR_UserCertificates(UserId, Sealed, Subject, Issuer, SerialHex, Fingerprint, ValidFrom, ValidTo, FileName, ByteSize) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$uid, $sealed, $info['subject'], $info['issuer'], $info['serial'], strtolower((string)preg_replace('/[^0-9A-Fa-f]/', '', $info['fingerprint'])), $info['validFrom'], $info['validTo'], $name, strlen($bytes)]);
        og_audit($uid, $uid, 'cert_uploaded', null, ['subject'=>$info['subject'], 'validTo'=>$info['validTo'], 'file'=>$name]);
    });
    return pgr_cert_status($user);
}
/** The person removes their own certificate. */
function pgr_cert_remove_own(array $user): array {
    if (!pgr_cert_installed()) og_fail(pgr_cert_setup_message(), 503);
    $uid = (int)$user['id'];
    og_tx(function () use ($uid) {
        og_exec('DELETE FROM dbo.PGR_UserCertificates WHERE UserId=?', [$uid]);
        og_audit($uid, $uid, 'cert_removed', null, ['by'=>'owner']);
    });
    return pgr_cert_status($user);
}

/* ====================================================================================== e-signature image (shared with Leave / Travel) */

function pgr_signature_state(array $user): array {
    try {
        $actor = wf_actor($user);
        return ['available'=>true] + wf_signature_status($actor) + ['limits'=>['part_bytes'=>WF_PART_BYTES, 'bytes'=>WF_SIGNATURE_LIMIT]];
    } catch (OgError $e) {
        return ['available'=>false, 'has'=>false, 'reason'=>$e->getMessage(), 'limits'=>['part_bytes'=>WF_PART_BYTES, 'bytes'=>WF_SIGNATURE_LIMIT]];
    }
}
/** The caller's own current signature image (bytes + headers), or a 404 that says nothing else. */
function pgr_signature_own_open(array $actor, string $id): array {
    if (!preg_match('/^[a-f0-9-]{36}$/i', $id)) og_fail('File not found.', 404);
    $f = wf_one("SELECT mime, file_name, data FROM dbo.portal_files WHERE id=? AND employee_id=? AND kind='signature' AND deleted=0 AND is_complete=1", [$id, (string)$actor['id']]);
    if (!$f) og_fail('File not found.', 404);
    $raw = base64_decode((string)$f['data'], true);
    if ($raw === false) og_fail('File not found.', 404);
    return ['bytes'=>$raw, 'mime'=>(string)$f['mime'], 'name'=>(string)$f['file_name']];
}

/* ====================================================================================== Administration → Signatory Management */

/** Who has an e-signature image and/or a certificate (metadata only — never the image data, the sealed file or a password). */
function pgr_signatory_overview(array $q): array {
    $rows = [];
    $installed = ['certificate'=>pgr_cert_installed(), 'signature'=>false];
    if ($installed['certificate']) {
        $ofc = !function_exists('pgr_office_column') || pgr_office_column();   // og_users.office_ab exists only after script 048; without it the office column is simply empty
        foreach (og_all('SELECT c.UserId, c.Subject, c.Issuer, c.Fingerprint, c.ValidFrom, c.ValidTo, c.FileName, c.ByteSize, c.UploadedAt, u.full_name, u.hrmis_id, u.position, u.department, '.($ofc ? 'u.office_ab' : "'' AS office_ab").', u.status
            FROM dbo.PGR_UserCertificates c JOIN dbo.og_users u ON u.id=c.UserId') as $r) {
            $key = 'U:'.(string)$r['hrmis_id'];
            $rows[$key] = ['key'=>$key, 'userId'=>(int)$r['UserId'], 'name'=>(string)$r['full_name'], 'position'=>(string)$r['position'], 'office'=>(string)($r['office_ab'] ?? ''), 'department'=>(string)$r['department'],
                'active'=>(string)$r['status'] === 'active', 'signature'=>null, 'certificate'=>pgr_cert_public($r)];
        }
    }
    $sigError = '';
    try {
        wf_installed();
        foreach (wf_all("SELECT f.employee_id, f.file_name, f.byte_size, f.created_at, e.full_name, e.office_ab, e.position, e.department
            FROM dbo.portal_files f JOIN (SELECT employee_id, MAX(created_at) AS m FROM dbo.portal_files WHERE kind='signature' AND deleted=0 AND is_complete=1 GROUP BY employee_id) x ON x.employee_id=f.employee_id AND x.m=f.created_at
            LEFT JOIN dbo.portal_employees e ON e.id=f.employee_id WHERE f.kind='signature' AND f.deleted=0 AND f.is_complete=1") as $r) {
            $key = (string)$r['employee_id'];
            $sig = ['file'=>(string)$r['file_name'], 'bytes'=>(int)$r['byte_size'], 'at'=>(string)$r['created_at']];
            if (isset($rows[$key])) { $rows[$key]['signature'] = $sig; continue; }
            $rows[$key] = ['key'=>$key, 'userId'=>null, 'name'=>(string)($r['full_name'] ?? $key), 'position'=>(string)($r['position'] ?? ''), 'office'=>(string)($r['office_ab'] ?? ''), 'department'=>(string)($r['department'] ?? ''),
                'active'=>true, 'signature'=>$sig, 'certificate'=>null];
        }
        /* A person with an image but no certificate is not in the first query: look up their account (if they have signed in to PGR-WORKSPACE) so an archived or blocked account is marked, not shown as active. */
        $open = [];
        foreach ($rows as $k => $r) if ($r['userId'] === null && preg_match('/^U:(.{1,78})$/s', (string)$k, $m)) $open[(string)$k] = $m[1];
        foreach (array_chunk($open, 200, true) as $chunk) {
            $ids = array_values(array_map('strval', $chunk));
            $ofc2 = !function_exists('pgr_office_column') || pgr_office_column();
            foreach (og_all('SELECT id, hrmis_id, status, full_name, position, department, '.($ofc2 ? 'office_ab' : "'' AS office_ab").' FROM dbo.og_users WHERE hrmis_id IN ('.implode(',', array_fill(0, count($ids), '?')).')', $ids) as $u) {
                $k = 'U:'.(string)$u['hrmis_id'];
                if (!isset($rows[$k])) continue;
                $rows[$k]['userId'] = (int)$u['id']; $rows[$k]['active'] = (string)$u['status'] === 'active';
                if ($rows[$k]['name'] === '' || $rows[$k]['name'] === $k) $rows[$k]['name'] = (string)$u['full_name'];
                if ($rows[$k]['position'] === '') $rows[$k]['position'] = (string)$u['position'];
                if ($rows[$k]['department'] === '') $rows[$k]['department'] = (string)$u['department'];
                if ($rows[$k]['office'] === '') $rows[$k]['office'] = (string)($u['office_ab'] ?? '');
            }
        }
        $installed['signature'] = true;
    } catch (OgError $e) {
        /* "Not set up" (the script that makes the tables was not run: the messages name it, 045 on the Tracking System or, v4.6.1 with the switch on, 063 on PGR-WORKSPACE) is a normal state and the page says so.
           Anything else is a real read failure: say that, do not pretend the list is complete. */
        if (!preg_match('/045_pgr_leave_travel_dmts\.sql|063_pgr_workspace_leave_travel\.sql/', $e->getMessage())) $sigError = $e->getMessage();
    }
    $list = array_values($rows);
    usort($list, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    $counts = ['signatures'=>0, 'certificates'=>0, 'soon'=>0, 'expired'=>0, 'both'=>0];
    foreach ($list as $r) {
        if ($r['signature']) $counts['signatures']++;
        if ($r['certificate']) { $counts['certificates']++; if ($r['certificate']['state'] === 'soon') $counts['soon']++; if ($r['certificate']['state'] === 'expired') $counts['expired']++; }
        if ($r['signature'] && $r['certificate']) $counts['both']++;
    }
    $needle = mb_strtolower(trim((string)($q['q'] ?? '')));
    $filter = (string)($q['filter'] ?? '');
    if ($needle !== '') $list = array_values(array_filter($list, fn($r) => str_contains(mb_strtolower($r['name'].' '.$r['position'].' '.$r['office'].' '.$r['department']), $needle)));
    if ($filter === 'signature') $list = array_values(array_filter($list, fn($r) => $r['signature'] !== null));
    elseif ($filter === 'certificate') $list = array_values(array_filter($list, fn($r) => $r['certificate'] !== null));
    elseif ($filter === 'attention') $list = array_values(array_filter($list, fn($r) => $r['certificate'] !== null && $r['certificate']['state'] !== 'valid'));
    $total = count($list);
    $page = max(1, min((int)($q['page'] ?? 1), max(1, (int)ceil($total / 25))));
    $db = ws_db();   // v4.6.1: the "not set up" sentence of the images names where Leave and Travel are set up
    return ['installed'=>$installed, 'counts'=>$counts, 'rows'=>array_slice($list, ($page - 1) * 25, 25), 'total'=>$total, 'page'=>$page, 'signatureError'=>$sigError,
        'setup'=>$installed['certificate'] ? '' : pgr_cert_setup_message(),
        'signatureSetup'=>$db === null ? 'Leave and Travel are not set up on the Tracking System database yet (database/045_pgr_leave_travel_dmts.sql), so e-signature images cannot be listed.'
            : 'Leave and Travel are not set up in '.$db.' yet (database/063_pgr_workspace_leave_travel.sql), so e-signature images cannot be listed.'];
}
function pgr_signatory_reason(array $d): string {
    $r = trim(is_string($d['reason'] ?? null) ? $d['reason'] : '');
    if ($r === '') return 'Removed by an administrator';   // v4.18.0: the dialog asks for a plain confirmation; a reason is optional
    if (mb_strlen($r) < 3 || mb_strlen($r) > 300 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $r)) og_fail('Enter the reason (3 to 300 characters).');
    return $r;
}
function pgr_signatory_remove_signature(array $admin, array $d): void {
    $key = is_string($d['key'] ?? null) ? $d['key'] : '';
    if (!preg_match('/^U:[^\x00-\x1F]{1,78}$/', $key)) og_fail('Choose a person from the list.', 404);
    $reason = pgr_signatory_reason($d);
    $n = 0;
    wf_tx(function () use ($admin, $key, $reason, &$n) {
        $n = wf_exec_n("UPDATE dbo.portal_files SET deleted=1 WHERE employee_id=? AND kind='signature' AND deleted=0", [$key]);
        if ($n > 0) wf_audit('U:'.trim((string)($admin['hrmis_id'] ?? '')), 'files', $key, 'signature_admin_removed', null, ['reason'=>$reason]);
    });
    if ($n === 0) og_fail('That person has no e-signature image.', 404);
    $t = og_one('SELECT id FROM dbo.og_users WHERE hrmis_id=?', [substr($key, 2)]);
    pgr_cert_audit((int)$admin['id'], $t ? (int)$t['id'] : null, 'signature_removed', ['reason'=>$reason]);
}
function pgr_signatory_remove_certificate(array $admin, array $d): void {
    if (!pgr_cert_installed()) og_fail(pgr_cert_setup_message(), 503);
    $id = isset($d['user_id']) && (is_int($d['user_id']) || (is_string($d['user_id']) && ctype_digit($d['user_id']))) ? (int)$d['user_id'] : 0;
    if ($id < 1) og_fail('Choose a person from the list.', 404);
    $reason = pgr_signatory_reason($d);
    $subject = '';
    og_tx(function () use ($admin, $id, $reason, &$subject) {
        $r = og_one('SELECT Subject FROM dbo.PGR_UserCertificates WITH (UPDLOCK, HOLDLOCK) WHERE UserId=?', [$id]);
        if (!$r) og_fail('That person has no certificate on file.', 404);
        $subject = (string)$r['Subject'];
        og_exec('DELETE FROM dbo.PGR_UserCertificates WHERE UserId=?', [$id]);
        og_audit((int)$admin['id'], $id, 'cert_removed', null, ['by'=>'administrator', 'subject'=>$subject, 'reason'=>$reason]);
    });
}

/* ====================================================================================== endpoints */

function pgr_read_json(int $max): array {
    $raw = file_get_contents('php://input', false, null, 0, $max + 1);
    if ($raw === false || $raw === '') og_fail('The request is empty.');
    if (strlen($raw) > $max) og_fail('This request is too large.', 413);
    try { $d = json_decode($raw, true, 8, JSON_THROW_ON_ERROR); } catch (JsonException $e) { og_fail('The request is not valid JSON.'); }
    if (!is_array($d) || ($d !== [] && array_is_list($d))) og_fail('The request must be an object.');   // {} decodes to an empty array: allowed
    return $d;
}

/** myspace/api.php — My Profile: e-signature image and certificate of the signed-in person only. */
function pgr_myspace_handle(): never {
    og_headers();
    og_json_endpoint();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    try {
        og_session_start();
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
        $action = (string)($_GET['action'] ?? '');
        $raw = null; $data = $_GET;
        if ($method === 'POST') {
            if (in_array($action, ['signature_part', 'file_part'], true)) {   // 'file_part' = the name Leave and Travel use for the same raw upload
                $raw = file_get_contents('php://input', false, null, 0, WF_PART_BYTES + 1);
                if ($raw === false || $raw === '') og_fail('The file did not arrive. Try again.', 413);
            } else {
                $data = pgr_read_json($action === 'cert_upload' ? PGR_CERT_BODY_BYTES : 4096);
                $action = (string)($data['action'] ?? $action);
            }
            og_csrf($data);
        }
        $user = og_user();          // refuses the whole script when My Profile is turned off for the account
        og_release_session();
        if ($method === 'GET') {
            if ($action === 'init') og_reply(['signature'=>pgr_signature_state($user), 'certificate'=>pgr_cert_status($user)]);
            og_fail('Unknown action.', 400);
        }
        switch ($action) {
            case 'signature_part': case 'file_part': {
                $actor = wf_actor($user);
                $q = $data; $q['kind'] = 'signature';
                og_reply(wf_file_part($actor, 'leave', $q, (string)$raw));
            }
            case 'signature_delete': { wf_signature_delete(wf_actor($user)); og_reply(pgr_signature_state($user), 'Your e-signature image was removed.'); }
            case 'cert_upload': og_reply(pgr_cert_upload($user, $data), 'Your certificate was checked and saved.');
            case 'cert_remove': og_reply(pgr_cert_remove_own($user), 'Your certificate was removed.');
        }
        og_fail('Unknown action.', 400);
    } catch (Throwable $e) { og_error($e); }
    exit;
}
/** myspace/file.php?id=<file> — the signed-in person's own e-signature image. */
function pgr_myspace_file_handle(): never {
    og_headers();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    try {
        og_session_start();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); og_fail('Method not allowed.', 405); }
        $user = og_user();
        og_release_session();
        $f = pgr_signature_own_open(wf_actor($user), (string)($_GET['id'] ?? ''));
        header('Content-Type: '.$f['mime']);
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="signature"');
        header('Content-Length: '.strlen($f['bytes']));
        header('Cache-Control: private, no-store');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
        header('Cross-Origin-Resource-Policy: same-origin');
        echo $f['bytes'];
    } catch (Throwable $e) {
        http_response_code($e instanceof OgError ? $e->status : 500);
        header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store');
        echo $e instanceof OgError ? $e->getMessage() : 'The file could not be opened.';
        if (!($e instanceof OgError)) error_log('PGR signature file: '.$e->getMessage());
    }
    exit;
}
/** signatory_admin.php — Administration → Signatory Management (a script outside every module folder; needs the Administration gate and the 'signatories' right). */
function pgr_signatory_admin_handle(): never {
    og_headers();
    og_json_endpoint();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    try {
        og_session_start();
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
        $data = $method === 'POST' ? og_input() : $_GET;
        if ($method === 'POST') og_csrf($data);
        $user = og_user();
        og_release_session();
        og_admin($user, 'signatories');
        $action = (string)($data['action'] ?? '');
        if ($method === 'GET') {
            if ($action === 'overview') og_reply(pgr_signatory_overview($data));
            og_fail('Unknown action.', 400);
        }
        switch ($action) {
            case 'remove_signature': pgr_signatory_remove_signature($user, $data); og_reply(pgr_signatory_overview($data), 'The e-signature image was removed.');
            case 'remove_certificate': pgr_signatory_remove_certificate($user, $data); og_reply(pgr_signatory_overview($data), 'The certificate was removed.');
        }
        og_fail('Unknown action.', 400);
    } catch (Throwable $e) { og_error($e); }
    exit;
}
