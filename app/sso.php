<?php
declare(strict_types=1);
/**
 * PGR-WORKSPACE v4.0.7 — one-time sign-in tickets for the Tracking System website (DMTS) and the older OG Workspace.
 *
 * WHY: DMTS (track.romblon.com.ph) and the older OG Workspace are separate systems with their own sessions. Their browser
 * cookies are not shared with PGR-WORKSPACE (a cookie is kept per website name), so a plain link always lands on their sign-in
 * page. The card now hands the signed-in person over with a ONE-TIME TICKET instead:
 *
 *   1. The person presses the card. PGR-WORKSPACE checks, on the server, that they may use that system.
 *   2. It signs a small ticket (who, for which system, valid 60 seconds, used once) with a secret that only PGR-WORKSPACE and
 *      that one system know (HMAC-SHA256), and posts it from the person's own browser to the system's receiver file
 *      (pgr_sso.php). The ticket is never in an address, a log line or a history entry; no password and no session id is sent;
 *      no cookie is shared or widened.
 *   3. The receiver verifies the signature, the system name, the 60 seconds, that the ticket was not used before and that it
 *      was posted by this PGR-WORKSPACE website, finds the person's own account in ITS database, and opens ITS OWN session.
 *      Anything wrong → the system's normal sign-in page (nothing is lost, nothing is opened).
 *
 * v4.2.0: IT Support is the third system ('it_support'; sso_receivers/it_support/pgr_sso.php, script 054 on the IT Support database). IT Support
 * makes or keeps the person's record itself, by its own sign-in rules, so nothing is read here about an IT Support account.
 * The receivers (sso_receivers/dmts/pgr_sso.php, sso_receivers/og/pgr_sso.php, sso_receivers/it_support/pgr_sso.php) carry the same verification code as
 * pgr_sso_verify() below; devtests compare the two and test forged, expired, replayed, wrong-system and cross-site tickets.
 *
 * Settings in connection.php (all optional; see connection.sample.php). SSO for a system is on only when its secret AND 'sso_issuer' are set:
 *   'sso_secrets' => ['dmts' => '<64 hex characters printed by 049_pgr_sso_receiver.sql on the DMTS database>',
 *                     'og'   => '<the value printed by the same script on the OG Workspace database>']
 *   'sso_urls'    => ['dmts' => 'https://track.romblon.com.ph/pgr_sso.php', 'og' => 'https://romblon.com.ph/og/pgr_sso.php']   // default: next to the system's own address
 *   'og_workspace_database' => 'OG'    // database of the older OG Workspace, read only, to know who has an account there
 *   'sso_issuer'  => 'https://romblon.com.ph'   // REQUIRED for the hand-over: the address of THIS website as people type it (scheme + host, no folder). It is written into every ticket; the Host header of a request is never trusted for it.
 */
const PGR_SSO_VERSION = 1;
const PGR_SSO_LIFETIME = 60;     // seconds a ticket is valid
const PGR_SSO_SKEW = 30;         // seconds of clock difference tolerated between the two websites' clocks
const PGR_SSO_TARGETS = ['dmts'=>'DMTS', 'og'=>'OG Workspace', 'it_support'=>'IT Support'];   // v4.2.0: IT Support (receiver sso_receivers/it_support, script 054)
const PGR_SSO_DESTINATIONS = ['dashboard', 'admin'];

function pgr_sso_b64e(string $raw): string { return rtrim(strtr(base64_encode($raw), '+/', '-_'), '='); }
function pgr_sso_b64d(string $s): ?string {
    if ($s === '' || strlen($s) > 4096 || !preg_match('/^[A-Za-z0-9_-]+$/', $s)) return null;
    $r = base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    return $r === false ? null : $r;
}
/** A shared secret: 32 to 200 printable characters, no spaces. Anything else means "not configured". */
function pgr_sso_secret_ok(mixed $s): bool { return is_string($s) && (bool)preg_match('/^[\x21-\x7e]{32,200}\z/', $s); }   // \z, not $: a trailing line break must not pass (it would be part of the key and never match the database's secret)

/** The secret of one target from connection.php, or null (SSO off for that target). */
function pgr_sso_secret(string $aud): ?string {
    if (!isset(PGR_SSO_TARGETS[$aud])) return null;
    try { $cfg = og_config(); } catch (Throwable $e) { return null; }
    $s = is_array($cfg['sso_secrets'] ?? null) ? ($cfg['sso_secrets'][$aud] ?? null) : null;
    return pgr_sso_secret_ok($s) ? (string)$s : null;
}
/**
 * v4.4.1 — WHY a target has no usable secret, for the installation check (the card silently opens the system's sign-in page when it has none, and "not set"
 * alone sent a field report round in circles: the line was there, the value was not usable). Never returns, shows or logs any part of the value: only the
 * kind of problem and (for an unusable text) its length and what is wrong with its shape.
 * state: ok · no_group (no 'sso_secrets' setting) · not_array · no_entry · not_text · bad · unknown (not a hand-over system) · unreadable (connection.php).
 * 'ok' is true exactly when pgr_sso_secret() returns a secret (the same rule, pgr_sso_secret_ok).
 */
function pgr_sso_secret_state(string $aud, ?array $cfg = null): array {
    $no = static fn(string $state): array => ['state'=>$state, 'len'=>null, 'why'=>[]];
    if (!isset(PGR_SSO_TARGETS[$aud])) return $no('unknown');
    if ($cfg === null) { try { $cfg = og_config(); } catch (Throwable $e) { return $no('unreadable'); } }
    if (!array_key_exists('sso_secrets', $cfg)) return $no('no_group');
    if (!is_array($cfg['sso_secrets'])) return $no('not_array');
    $v = $cfg['sso_secrets'][$aud] ?? null;
    if ($v === null) return $no('no_entry');
    if (!is_string($v)) return $no('not_text');
    if (pgr_sso_secret_ok($v)) return ['state'=>'ok', 'len'=>strlen($v), 'why'=>[]];
    $n = strlen($v); $why = [];
    if ($n < 32) $why[] = 'only '.$n.' character'.($n === 1 ? '' : 's').' (it needs 32 to 200)';
    if ($n > 200) $why[] = $n.' characters (it needs 32 to 200)';
    if (preg_match('/\s/', $v)) $why[] = 'it contains a space or a line break';
    if (preg_match('/[^\x00-\x7f]/', $v)) $why[] = 'it contains a character that is not plain ASCII (for example the … placeholder)';
    if (str_contains($v, '=>') || str_contains($v, "'") || str_contains($v, '"')) $why[] = 'it contains quote marks or "=>": paste only the value, not the whole line';
    if (!$why) $why[] = 'it contains a character that cannot be part of a secret';
    return ['state'=>'bad', 'len'=>$n, 'why'=>$why];
}
/** The reason a state gives for the hand-over being off, in plain words (the "because: …" of the card row). Uses the wording earlier versions had where it still fits. */
function pgr_sso_secret_why(string $aud, array $st): string {
    return match ($st['state']) {
        'no_group'  => "there is no secret for '".$aud."' in connection.php: there is no 'sso_secrets' setting at all",
        'not_array' => "there is no secret for '".$aud."' in connection.php: 'sso_secrets' is not a list like ['".$aud."' => '…']",
        'not_text'  => "the secret for '".$aud."' in 'sso_secrets' in connection.php is not text",
        'bad'       => "the secret for '".$aud."' in 'sso_secrets' in connection.php is not usable: ".implode('; ', $st['why']),
        default     => "there is no secret for '".$aud."' in 'sso_secrets' in connection.php",
    };
}
/**
 * The installation-check row "<system>: secret in connection.php (sso_secrets)" as [ok (true|null), detail, fix]. $st = pgr_sso_secret_state(). Never shows the value.
 */
function pgr_sso_secret_text(string $aud, string $label, array $st): array {
    if ($st['state'] === 'ok') return [true, 'set (never shown here)', ''];
    $script = $aud === 'it_support' ? '054_pgr_sso_receiver_it_support.sql' : '049_pgr_sso_receiver.sql';
    $where = $aud === 'it_support' ? 'IT Support' : $label;
    $line = "'sso_secrets' => ['".$aud."' => 'THE VALUE']";
    $fix = ($st['state'] === 'bad' || $st['state'] === 'not_text'
        ? 'Paste only the value (letters and digits, no spaces, no quote marks inside it) between the quotes, like '.$line.'. '
        : 'Run database/'.$script.' on the '.$where.' database in SSMS (it shows the value again; it never changes it), then add this line to connection.php, inside the list that starts with return [: '.$line.', (the comma at the end belongs to it). ')
        .'If there is already a \'sso_secrets\' line, put the new entry inside it: a second \'sso_secrets\' line replaces the first.';
    return [null, ($st['state'] === 'bad' || $st['state'] === 'not_text' ? 'set, but NOT usable: ' : 'not set: ')
        .match ($st['state']) {
            'no_group'  => "connection.php has no 'sso_secrets' setting at all",
            'not_array' => "'sso_secrets' in connection.php is not a list",
            'no_entry'  => "'sso_secrets' in connection.php has no entry for '".$aud."'",
            'not_text'  => "the entry for '".$aud."' is not text",
            'bad'       => implode('; ', $st['why']),
            default     => 'connection.php could not be read',
        }.'. The '.$label.' card opens that system\'s normal sign-in page (nobody is signed in automatically).', $fix];
}
/**
 * The receiver address of one target: the 'sso_urls' setting, or pgr_sso.php next to the system's own address
 * (DMTS: https://track.romblon.com.ph/pgr_sso.php · OG Workspace: https://romblon.com.ph/og/pgr_sso.php). null when unusable.
 */
function pgr_sso_receiver_url(string $aud): ?string {
    if (!isset(PGR_SSO_TARGETS[$aud])) return null;
    try { $cfg = og_config(); } catch (Throwable $e) { $cfg = []; }
    $set = is_array($cfg['sso_urls'] ?? null) ? ($cfg['sso_urls'][$aud] ?? null) : null;
    if ($set !== null) return pgr_service_url($set);
    $s = pgr_service_settings()['urls'][$aud] ?? null;
    $p = is_string($s) ? parse_url($s) : false;
    if (!is_array($p) || empty($p['host'])) return null;
    $base = pgr_service_base((string)($p['path'] ?? '/'));   // folder of the entry address ("/og/index.php/" → "/og")
    return pgr_service_url($p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '').$base.'/pgr_sso.php');
}
/**
 * v4.0.8 — what the installation check says about one hand-over card: the address the card opens and where that address comes from, the receiver address,
 * and every reason the hand-over is OFF (then the card opens the system's own sign-in page). Never throws and never returns a secret.
 */
function pgr_sso_diagnosis(string $aud): array {
    $label = PGR_SSO_TARGETS[$aud] ?? $aud;
    try { $cfg = og_config(); } catch (Throwable $e) { $cfg = []; }
    $card = (string)(pgr_service_settings()['urls'][$aud] ?? ''); $src = pgr_service_url_source($aud);
    $issuer = pgr_sso_issuer_setting(); $secret = pgr_sso_secret($aud) !== null; $recv = pgr_sso_receiver_url($aud);
    $why = [];
    if ($issuer === null) $why[] = "'sso_issuer' is not set in connection.php";
    elseif ($issuer === '') $why[] = "'sso_issuer' in connection.php is not usable (scheme and host only, like https://romblon.com.ph)";
    $secretState = pgr_sso_secret_state($aud);
    if (!$secret) $why[] = pgr_sso_secret_why($aud, $secretState);
    if ($recv === null) $why[] = 'the receiver address cannot be worked out';
    // the OG Workspace card is only shown to people who have an account there: that needs 'og_workspace_database' (a different database from this one)
    $ogDb = $aud === 'og' ? pgr_og_workspace_db($cfg) : null;
    $shownTo = $aud !== 'og' || $ogDb !== null;
    return ['aud'=>$aud, 'label'=>$label, 'card'=>$card, 'card_source'=>$src, 'card_default'=>$src === 'the built-in default', 'receiver'=>$recv,
        'receiver_source'=>is_array($cfg['sso_urls'] ?? null) && ($cfg['sso_urls'][$aud] ?? null) !== null ? "'sso_urls' in connection.php" : 'next to the card address',
        'secret'=>$secret, 'secret_state'=>$secretState, 'issuer'=>$issuer, 'enabled'=>pgr_sso_enabled($aud), 'why_off'=>$why, 'shown'=>$shownTo,
        'not_shown_why'=>$shownTo ? '' : "'og_workspace_database' in connection.php is not set (or names the PGR-WORKSPACE database itself), so nobody is recognised as an OG Workspace account holder"];
}
/** Port of an address or Host value for comparing two websites: null = the default port (80 / 443 / none). */
function pgr_sso_port_of(string $hostOrUrl): ?int {
    $p = str_contains($hostOrUrl, '://') ? parse_url($hostOrUrl, PHP_URL_PORT) : (preg_match('/:(\d{1,5})$/', trim($hostOrUrl), $m) ? (int)$m[1] : null);
    return is_int($p) && $p !== 80 && $p !== 443 ? $p : null;
}
/** May PHP look at this path? False when open_basedir is set and the path is outside it (a missing file could then not be told from a forbidden one, so nothing is claimed). */
function pgr_sso_can_look(string $path): bool {
    $ob = trim((string)ini_get('open_basedir'));
    if ($ob === '') return true;
    $norm = static fn(string $x): string => strtolower(rtrim(str_replace('\\', '/', $x), '/')).'/';
    $p = $norm($path);
    foreach (explode(PATH_SEPARATOR, $ob) as $d) { $d = trim($d); if ($d !== '' && str_starts_with($p, $norm($d))) return true; }
    return false;
}
/**
 * The website's root folder, worked out from where this installation really is (not from DOCUMENT_ROOT alone, which a virtual directory can make wrong):
 * this installation's folder minus its address folder ("/workspace/setup_check.php" in c:\inetpub\wwwroot\workspace gives c:\inetpub\wwwroot). '' = cannot be worked out
 * (then nothing about neighbouring folders is claimed).
 */
function pgr_sso_site_root(string $scriptName, string $ownDir, string $docRoot = ''): string {
    $own = rtrim(str_replace('\\', '/', $ownDir), '/');
    $dir = rtrim(str_replace('\\', '/', (string)dirname($scriptName === '' ? '/' : $scriptName)), '/');
    if ($own === '') return '';
    if ($dir === '' || $dir === '.') return $own;   // installed at the website's root
    if (strlen($own) > strlen($dir) && strcasecmp(substr($own, -strlen($dir)), $dir) === 0) return substr($own, 0, -strlen($dir));
    $dr = rtrim(str_replace('\\', '/', $docRoot), '/');   // fallback: the document root, when it leads to this very folder
    if ($dr !== '' && @realpath($dr.$dir) !== false && @realpath($dr.$dir) === @realpath($ownDir)) return $dr;
    return '';
}
/**
 * Is the receiver file where the receiver address says, when that address is on THIS website? Returns ['path'=>'dmts2/pgr_sso.php' (under the website's root folder), 'exists'=>bool],
 * or null when the receiver is on another website or another port (it cannot be looked at from here), the address is not a plain .php path, or PHP may not look there (open_basedir). Only a file's existence is read.
 */
function pgr_sso_receiver_local(string $receiverUrl, string $host, string $docRoot): ?array {
    $p = parse_url($receiverUrl);
    if (!is_array($p) || empty($p['host']) || pgr_service_host_key($host) === '' || pgr_service_host_key((string)$p['host']) !== pgr_service_host_key($host)) return null;
    if (pgr_sso_port_of($receiverUrl) !== pgr_sso_port_of($host)) return null;   // another port is another website in IIS: its folder is not known here
    $path = rawurldecode((string)($p['path'] ?? ''));
    $root = rtrim(str_replace('\\', '/', $docRoot), '/');
    if ($root === '' || $path === '' || $path[0] !== '/' || str_contains($path, '..') || str_contains($path, "\0") || str_contains($path, '\\') || strtolower(substr($path, -4)) !== '.php') return null;
    if (!pgr_sso_can_look($root.$path)) return null;
    return ['path'=>ltrim($path, '/'), 'exists'=>@is_file($root.$path)];
}
/**
 * Folders next to this website's own folder that look like the system a card opens (DMTS: login.php · older OG Workspace: index.php), and whether the receiver
 * file is already in them. Only a few well-known folder names are looked at; nothing is read except whether a file exists.
 */
function pgr_sso_find_siblings(string $aud, string $docRoot, string $ownDir): array {
    $names = ['dmts'=>['dmts2', 'dmts', 'track'], 'og'=>['OG1', 'og'], 'it_support'=>['support', 'itsupport', 'it_support']][$aud] ?? [];
    $marker = ['dmts'=>'login.php', 'og'=>'index.php', 'it_support'=>'index.php'][$aud] ?? '';
    $root = rtrim(str_replace('\\', '/', $docRoot), '/');
    if ($root === '' || $marker === '') return [];
    $own = strtolower(rtrim(str_replace('\\', '/', (string)(@realpath($ownDir) ?: $ownDir)), '/')); $out = []; $seen = [];
    foreach ($names as $n) {
        $dir = $root.'/'.$n;
        if (isset($seen[strtolower($n)]) || !pgr_sso_can_look($dir.'/'.$marker) || !@is_file($dir.'/'.$marker)) continue;
        if (strtolower(rtrim(str_replace('\\', '/', (string)(@realpath($dir) ?: $dir)), '/')) === $own) continue;   // this website itself
        $seen[strtolower($n)] = 1; $out[] = ['folder'=>$n, 'receiver'=>@is_file($dir.'/pgr_sso.php')];
    }
    return $out;
}
/**
 * The rows the installation check shows for one card: [label, ok(true|false|null = check), detail, fix]. Read only; no secret is shown.
 * $hint = this website's address as typed (https://romblon.com.ph), $host = the Host the page was opened with, $docRoot = the website's root folder, $ownDir = this installation's folder.
 */
function pgr_sso_check_rows(string $aud, string $hint, string $host, string $docRoot, string $ownDir): array {
    $dg = pgr_sso_diagnosis($aud); $label = $dg['label']; $rows = [];
    $card = $aud === 'dmts' ? 'DMTS administration shortcut' : $label.' card';   // v4.4.0: Home has no DMTS card; only Administration → DMTS administration uses this hand-over
    // what the card does now: only what can be known from this side (the other system's acceptance is shown by the latest hand-overs below)
    if (!$dg['enabled']) $rows[] = [$card.': what it does now', null, 'opens '.$dg['card'].' — that system\'s own sign-in page, because: '.implode('; ', $dg['why_off']),
        'Finish the items below (connection.php settings, script '.($aud === 'it_support' ? '054' : '049').' and the receiver file). Until all are in place the card opens the sign-in page.'];
    elseif (!$dg['shown']) $rows[] = [$card.': what it does now', null, 'the hand-over is set up on this side, but the card is not shown to anyone: '.$dg['not_shown_why'], 'Add \'og_workspace_database\' => \'NAME-OF-THE-OLD-OG-DATABASE\' to connection.php (see the last item of this group).'];
    else $rows[] = [$card.': what it does now', true, 'switched on from this side: it posts a one-time ticket to '.$dg['receiver'].' and the person reaches their '.$label.' dashboard when that system accepts the ticket (the latest hand-overs below show what happened)',
        'If it still lands on the sign-in page, read the latest hand-overs below: they give the reason.'];
    $rows[] = [$card.': address it opens', true, $dg['card'].' (from '.$dg['card_source'].')', ''];
    $cardBase = pgr_service_base((string)(parse_url($dg['card'], PHP_URL_PATH) ?? '/'));
    $site = $hint !== '' ? $hint : 'https://<this website\'s address>';
    if ($docRoot === '') $rows[] = [$label.': folders next to this website', null, 'not looked at: this website\'s root folder cannot be worked out from here', 'Check by hand that the '.$label.' copy has pgr_sso.php next to '.($aud === 'dmts' ? 'login.php' : 'index.php').'.'];
    foreach (pgr_sso_find_siblings($aud, $docRoot, $ownDir) as $sf) {
        $want = $site.'/'.$sf['folder'].'/';
        $points = pgr_service_host_key((string)(parse_url($dg['card'], PHP_URL_HOST) ?? '')) === pgr_service_host_key($host) && pgr_sso_port_of($dg['card']) === pgr_sso_port_of($host) && strcasecmp($cardBase, '/'.$sf['folder']) === 0;
        $rows[] = [$label.': a folder named "'.$sf['folder'].'" next to this website', $points && $sf['receiver'] ? true : null,
            ($points ? 'the card opens it' : 'the card does NOT open it (it opens '.$dg['card'].')').'; receiver file pgr_sso.php '.($sf['receiver'] ? 'is in it' : 'is NOT in it'),
            ($points ? '' : 'To use it, add to connection.php: '.($aud === 'og' ? "'og_workspace_url' => '".$want."index.php/'" : "'service_urls' => ['".$aud."' => '".$want."']").'. ')
            .($sf['receiver'] ? '' : 'Copy sso_receivers/'.$aud.'/pgr_sso.php into that folder (next to '.($aud === 'dmts' ? 'login.php' : 'index.php').').')];
    }
    if ($dg['receiver'] !== null && $docRoot !== '' && ($loc = pgr_sso_receiver_local($dg['receiver'], $host, $docRoot)) !== null)
        $rows[] = [$label.': receiver file at the receiver address', $loc['exists'], $loc['path'].($loc['exists'] ? ' is there' : ' is NOT there under this website\'s root folder'),
            'Copy sso_receivers/'.$aud.'/pgr_sso.php to that place, or set the right address in connection.php (sso_urls).'];
    return $rows;
}
/**
 * The latest hand-overs, for the installation check: the ones this website made (its audit trail) and the ones DMTS received (its login log).
 * $q = function ($conn, string $sql, array $params = []): array|false · $main / $dm = the connections (null = not readable). Only names, times and reason words are returned.
 * Times are shown exactly as each database stores them (not converted): the two systems do not necessarily keep the same clock or time zone.
 * A refusal because the system name was unknown ('target': a tampered request, not an installation problem) is left out.
 */
function pgr_sso_recent_rows(callable $q, mixed $main, mixed $dm): array {
    $rows = []; $when = static fn($v): string => $v instanceof DateTimeInterface ? $v->format('Y-m-d H:i:s') : (string)$v;
    $t1 = 'Latest hand-overs (this website\'s audit trail)';
    $rec = $main ? $q($main, "SELECT TOP (30) a.created_at, a.action, a.after_json, u.full_name FROM dbo.og_audit a LEFT JOIN dbo.og_users u ON u.id = a.actor_id WHERE a.action IN (N'sso_handoff', N'sso_refused') ORDER BY a.id DESC") : false;
    if ($rec === false) $rows[] = [$t1, null, 'cannot be read just now', ''];
    else {
        $shown = 0;
        foreach ($rec as $r) {
            $d = json_decode((string)($r['after_json'] ?? ''), true); $d = is_array($d) ? $d : []; $t = (string)($d['target'] ?? '');
            if ($r['action'] === 'sso_refused' && (string)($d['why'] ?? '') === 'target') continue;
            if (++$shown > 8) break;
            $rows[] = ['Hand-over '.$when($r['created_at'] ?? '').' (stored time)', $r['action'] === 'sso_handoff',
                (string)($r['full_name'] ?? 'someone').' → '.(PGR_SSO_TARGETS[$t] ?? ($t !== '' ? $t : 'a system')).': '.($r['action'] === 'sso_handoff' ? 'a ticket was issued here and the browser was sent to the receiver (whether that system accepted it shows in its own list below)' : 'REFUSED here — '.pgr_sso_why_text((string)($d['why'] ?? ''))),
                'The card then opened that system\'s own sign-in page. Fix the reason shown.'];
        }
        if ($shown === 0) $rows[] = [$t1, null, 'none yet: press the DMTS card once, then reload this page', ''];
    }
    if ($dm) {
        $t2 = 'Latest hand-overs received by DMTS (its login log)';
        $dl = $q($dm, "SELECT TOP (8) username, success, failure_reason, created_at FROM dbo.login_logs WHERE failure_reason LIKE N'PGR Workplace%' OR failure_reason LIKE N'PGR-WORKSPACE%' ORDER BY created_at DESC");   // name_check: allow — DMTS lines written before v4.2.0 keep the old words
        if ($dl === false) $rows[] = [$t2, null, 'this login cannot read dbo.login_logs (that is fine)', ''];
        elseif (!$dl) $rows[] = [$t2, null, 'none: DMTS has not received a ticket yet (the receiver file is missing, its address is wrong, or the ticket was refused before it could be logged)', 'Check the items above for DMTS: address, receiver file, secret.'];
        else foreach ($dl as $r) $rows[] = ['DMTS received '.$when($r['created_at'] ?? '').' (stored time)', (int)($r['success'] ?? 0) === 1, (string)($r['username'] ?? '').': '.((int)($r['success'] ?? 0) === 1 ? 'signed in' : (string)($r['failure_reason'] ?? '')), 'DMTS refused the ticket; the reason is shown.'];
    }
    return $rows;
}
/** The reason code of a refused hand-over in plain words (for the installation check; the audit trail keeps the code). */
function pgr_sso_why_text(string $why): string {
    return ['not_configured'=>'the hand-over is not set up (secret, receiver address or sso_issuer missing in connection.php)', 'no_account'=>'the person has no account in that system', 'inactive'=>'the person\'s account in that system is inactive',
        'identity'=>'the account is not linked to HRMIS', 'target'=>'unknown system'][$why] ?? ($why !== '' ? 'reason code: '.$why : 'no reason recorded');
}
/** Is SSO switched on for this target (secret + usable receiver address + this website's pinned address)? */
function pgr_sso_enabled(string $aud): bool { return pgr_sso_secret($aud) !== null && pgr_sso_receiver_url($aud) !== null && pgr_sso_origin() !== ''; }

/**
 * The 'sso_issuer' setting of connection.php: the address of THIS website as browsers write it in an Origin header ("https://romblon.com.ph", scheme and host
 * only, no path; one closing slash is forgiven). null = not set; '' = set but not usable (then no hand-over is made). A default port (:443 / :80) is dropped and the host is lower-cased.
 * The ticket's issuer never depends on the Host header of the request (a server answering for several names, a proxy, an address typed with an IP).
 */
function pgr_sso_issuer_setting(?array $cfg = null): ?string {
    if ($cfg === null) { try { $cfg = og_config(); } catch (Throwable $e) { return null; } }
    $v = $cfg['sso_issuer'] ?? null;
    if ($v === null || $v === '') return null;
    if (!is_string($v) || !preg_match('#^(https?)://([a-z0-9]([a-z0-9.-]*[a-z0-9])?)(?::(\d{1,5}))?$#i', rtrim(trim($v), '/'), $m)) return '';
    $scheme = strtolower($m[1]); $host = strtolower($m[2]); $port = $m[4] ?? '';
    if ($port !== '' && ((int)$port < 1 || (int)$port > 65535)) return '';
    if (($scheme === 'https' && $port === '443') || ($scheme === 'http' && $port === '80')) $port = '';
    return $scheme.'://'.$host.($port !== '' ? ':'.(int)$port : '');
}

/**
 * The address written into every ticket as its issuer: ONLY the 'sso_issuer' setting. '' when it is not set or not usable (then no hand-over is made).
 * The Host header of the request is deliberately never used: a server that answers for several names would otherwise let a signed-in person obtain a ticket
 * issued by an address of their choosing, and the receivers' Origin check would then accept a post from that address.
 */
function pgr_sso_origin(?array $cfg = null): string {
    $pinned = pgr_sso_issuer_setting($cfg);
    return $pinned === null ? '' : $pinned;
}
/** For the setup check page only: the address this very page was opened with (the value to put in 'sso_issuer'). Never used for a ticket. */
function pgr_sso_host_hint(): string {
    $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if (!preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:\d{1,5})?$/', $host)) return '';
    $host = preg_replace($https ? '/:443$/' : '/:80$/', '', $host);
    return ($https ? 'https' : 'http').'://'.$host;
}

/** The signed ticket: base64url(json) . '.' . base64url(HMAC-SHA256(base64url(json), secret)). */
function pgr_sso_sign(array $claims, string $secret): string {
    $body = pgr_sso_b64e(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    return $body.'.'.pgr_sso_b64e(hash_hmac('sha256', $body, $secret, true));
}
/**
 * Verifies a ticket exactly like the receivers do (kept identical; devtests compare the code). Returns ['ok'=>true, 'claims'=>…]
 * or ['ok'=>false, 'why'=>'format'|'signature'|'claims'|'version'|'audience'|'time']. The signature is checked BEFORE anything in the body is read.
 */
function pgr_sso_verify(string $token, string $secret, string $aud, int $now): array {
    if (strlen($token) > 1800 || substr_count($token, '.') !== 1) return ['ok'=>false, 'why'=>'format'];
    [$body, $sig] = explode('.', $token, 2);
    $got = pgr_sso_b64d($sig);
    if ($got === null || pgr_sso_b64d($body) === null) return ['ok'=>false, 'why'=>'format'];
    if (!hash_equals(hash_hmac('sha256', $body, $secret, true), $got)) return ['ok'=>false, 'why'=>'signature'];
    $c = json_decode((string)pgr_sso_b64d($body), true);
    if (!is_array($c)) return ['ok'=>false, 'why'=>'claims'];
    if (($c['v'] ?? null) !== 1) return ['ok'=>false, 'why'=>'version'];
    if (($c['aud'] ?? null) !== $aud) return ['ok'=>false, 'why'=>'audience'];
    if (!is_int($c['iat'] ?? null) || !is_int($c['exp'] ?? null) || $c['exp'] - $c['iat'] > 120 || $c['exp'] <= $c['iat']
        || $now > $c['exp'] + PGR_SSO_SKEW || $now < $c['iat'] - PGR_SSO_SKEW) return ['ok'=>false, 'why'=>'time'];
    foreach (['jti', 'iss', 'u', 'h', 'd', 'to'] as $k) if (!is_string($c[$k] ?? null)) return ['ok'=>false, 'why'=>'claims'];
    if (!preg_match('/^[a-f0-9]{32}$/', $c['jti']) || strlen($c['u']) > 150 || strlen($c['h']) > 150 || strlen($c['d']) > 40 || strlen($c['iss']) > 200) return ['ok'=>false, 'why'=>'claims'];
    return ['ok'=>true, 'claims'=>$c];
}

/**
 * The account of the older OG Workspace for a PGR-WORKSPACE person, read-only: ['id', 'username', 'role'] when the account exists, is
 * Active and may sign in there; null when not (or when 'og_workspace_database' is not set / not readable: $why says which).
 * The database name must be a plain identifier (letters, digits, _ - and space, up to 128) and is bracket-quoted.
 */
function pgr_og_workspace_db(?array $cfg = null): ?string {
    if ($cfg === null) { try { $cfg = og_config(); } catch (Throwable $e) { return null; } }
    $d = $cfg['og_workspace_database'] ?? null;
    if (!is_string($d) || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_ -]{0,127}$/', $d)) return null;
    // the PGR-WORKSPACE database is not the older OG Workspace: pointing at it would show the card to every account (they all "exist" there)
    if (is_string($cfg['database'] ?? null) && strcasecmp(trim($d), trim($cfg['database'])) === 0) return null;
    return $d;
}
function pgr_og_account(array $user, ?string &$why = null): ?array {
    $db = pgr_og_workspace_db();
    if ($db === null) { $why = 'not_configured'; return null; }
    $hid = trim((string)($user['hrmis_id'] ?? ''));
    if ($hid === '') { $why = 'no_hrmis_id'; return null; }
    try {
        $r = og_one('SELECT TOP (1) id, username, role, status, login_allowed FROM ['.str_replace(']', ']]', $db).'].dbo.og_users WHERE hrmis_id=?', [$hid]);
    } catch (Throwable $e) { $why = 'unreadable'; return null; }
    if (!$r) { $why = 'no_account'; return null; }
    if (($r['status'] ?? '') !== 'active' || empty($r['login_allowed'])) { $why = 'inactive'; return null; }
    $why = null;
    return ['id'=>(int)$r['id'], 'username'=>(string)$r['username'], 'role'=>(string)($r['role'] ?? '')];
}

/**
 * Prepares one hand-over for the signed-in person. Server-side checks come first; nothing is trusted from the browser except the
 * target and the destination name (both from fixed lists). Returns ['ok'=>true, 'action'=>receiver address, 'ticket'=>…, 'jti'=>…, 'label'=>…]
 * or ['ok'=>false, 'why'=>code, 'message'=>text] — the caller then sends the person to the system's normal sign-in page.
 */
function pgr_sso_prepare(array $user, string $to, string $go = 'dashboard', ?int $now = null): array {
    $no = static fn(string $why, string $msg): array => ['ok'=>false, 'why'=>$why, 'message'=>$msg];
    if (!isset(PGR_SSO_TARGETS[$to])) return $no('target', 'Unknown system.');
    if (!in_array($go, PGR_SSO_DESTINATIONS, true)) $go = 'dashboard';
    $secret = pgr_sso_secret($to); $url = pgr_sso_receiver_url($to);
    if ($secret === null || $url === null) return $no('not_configured', PGR_SSO_TARGETS[$to].' sign-in from PGR-WORKSPACE is not set up yet.');
    $origin = pgr_sso_origin();
    if ($origin === '') return $no('not_configured', 'Sign-in hand-over is not set up on this server yet.');
    $hid = trim((string)($user['hrmis_id'] ?? ''));
    if ($hid === '') return $no('identity', 'Your account is not linked to HRMIS.');
    if ($to === 'dmts') {
        [$status, $row] = pgr_dmts_candidate($user);
        if (!in_array($status, ['linked', 'pinned'], true) || !$row) return $no('no_account', 'No Tracking System account is linked to yours yet.');
        if ((int)($row['is_active'] ?? 0) !== 1) return $no('inactive', 'Your Tracking System account is inactive.');
        $u = (string)$row['username']; $d = (string)$row['id'];
        if ($go === 'admin' && empty($row['is_admin'])) $go = 'dashboard';
    } elseif ($to === 'og') {
        $acct = pgr_og_account($user, $why);
        if ($acct === null) return $no((string)$why, 'You do not have an OG Workspace account.');
        $u = $acct['username']; $d = (string)$acct['id'];
        $go = 'dashboard';
    } else {   // v4.2.0 IT Support: no account is read here — IT Support makes or keeps the record itself, by its own sign-in rules (blocked / archived are refused there)
        $u = trim((string)($user['username'] ?? ''));
        if ($u === '') return $no('identity', 'Your account has no HRMIS username.');
        $d = ''; $go = 'dashboard';
    }
    $now ??= time();
    $claims = ['v'=>PGR_SSO_VERSION, 'aud'=>$to, 'jti'=>bin2hex(random_bytes(16)), 'iat'=>$now, 'exp'=>$now + PGR_SSO_LIFETIME, 'iss'=>$origin, 'u'=>$u, 'h'=>$hid, 'd'=>$d, 'to'=>$go];
    return ['ok'=>true, 'action'=>$url, 'ticket'=>pgr_sso_sign($claims, $secret), 'jti'=>$claims['jti'], 'label'=>PGR_SSO_TARGETS[$to], 'to'=>$to, 'go'=>$go];
}
