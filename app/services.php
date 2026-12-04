<?php
declare(strict_types=1);
/**
 * PGR-WORKSPACE v4.0.7 — the portal's service cards (Home). Home has no side menu: this is the whole menu.
 *
 *   external   plain same-tab links to systems that have their own sign-in: ID Request, PTO Online Cheque Inquiry, PTO SMS.
 *   handoff    DMTS, IT Support (v4.2.0) and the older OG Workspace. When the one-time sign-in is set up (app/sso.php: secret in connection.php + the receiver
 *              file on that website) the card is a small form that posts to sso.php, which signs the person in over there and opens
 *              that system's dashboard; otherwise (or when the person has no account there) it is the plain link to that system's
 *              sign-in page. OG Workspace (the OLDER separate system) is shown only to a person whose account exists, is Active and may
 *              sign in there (read from the database named in 'og_workspace_database'; nothing is ever written there). When
 *              'og_workspace_url' is this very installation there is no separate OG Workspace and the card is not shown.
 *   internal   this application's own modules, each opening its own screen and its own menu: Leave Request, Travel Request,
 *              My Profile, Today, Chats, Projects, Directory, Donations, Facility Scheduler, Job Orders, Tracking System and
 *              Administration. They follow the module rights; the server enforces the same rights on every call whether the
 *              card is shown or not.
 * A visible card grants nothing. PGR-WORKSPACE never puts a password or session id in a link and never widens a cookie.
 *
 * Optional settings in connection.php (all optional; see connection.sample.php):
 *   'og_workspace_url'      => 'https://romblon.com.ph/og/index.php/'   the public entry address of the OLDER OG Workspace
 *   'og_workspace_database' => 'OG'                                      its database (read only) — who has an account there
 *   'service_urls'          => ['id'=>…, 'dmts'=>…, 'pto_cheque'=>…, 'it_support'=>…, 'pto_sms'=>…]   overrides
 * An invalid address (not http/https, no host, credentials in it, control characters) is ignored: the default stays.
 */
require_once __DIR__.'/sso.php';

const PGR_SERVICE_DEFAULTS = [
    'id'         => 'https://id.romblon.com.ph',
    'dmts'       => 'https://track.romblon.com.ph/',
    'pto_cheque' => 'https://romblon.com.ph/pto/index.php/',
    'it_support' => 'https://support.romblon.com.ph',
    'og'         => 'https://romblon.com.ph/og/index.php/',
    'pto_sms'    => 'https://ptosms.romblon.com.ph/',
];

/**
 * The cards in display order. kind: external = same-tab link · handoff = DMTS / OG Workspace (one-time sign-in) · internal = a screen of this application.
 * 'module' = the module right it follows ('' = every signed-in person); 'admin' = the Administration gate.
 */
const PGR_SERVICE_CARDS = [
    ['key'=>'id',         'label'=>'ID Request',                'desc'=>'Request your employee ID and follow it',           'icon'=>'idcard',  'kind'=>'internal', 'view'=>'idreq', 'module'=>''],   // v4.9.9: inside the Workspace (assets/idreq.js); ID staff get the dashboard
    // v4.4.0: the Tracking System (this system's own screens) takes the place of the DMTS card (a hand-over to the separate DMTS website). DMTS administrators
    // still reach DMTS's own administration from Administration. Donations, Facility Scheduler and Job Orders stay in the older OG Workspace (PGR_OG_ONLY_MODULES).
    ['key'=>'attendance', 'label'=>'Certificate of Attendance', 'desc'=>'Manage events, attendees and certificates', 'icon'=>'file', 'kind'=>'internal', 'view'=>'attendance', 'module'=>'attendance'],
    ['key'=>'tracking',   'label'=>'Document Tracking System',           'desc'=>'Create, scan, receive and release documents',     'icon'=>'inbox',   'kind'=>'internal','view'=>'dm-home','module'=>'tracking'],
    ['key'=>'pto_cheque', 'label'=>'PTO Online Cheque Inquiry', 'desc'=>'Check the status of a cheque',                     'icon'=>'coins',   'kind'=>'internal', 'view'=>'cheques', 'module'=>''],   // v4.9.4: the search inside the Workspace (assets/cheques.js; the PTO page's sign-in is not brought over)
    ['key'=>'it_support', 'label'=>'IT Support',                'desc'=>'Ask the ICT office for help',                      'icon'=>'headset', 'kind'=>'handoff'],   // v4.2.0: one-time sign-in
    ['key'=>'og',         'label'=>'OG Workspace',              'desc'=>'The Office of the Governor’s workspace',           'icon'=>'grid',    'kind'=>'handoff'],
    ['key'=>'pto_sms',    'label'=>'PTO SMS',                   'desc'=>'Open the PTO SMS system',                          'icon'=>'sms',     'kind'=>'external'],
    ['key'=>'leave',      'label'=>'Leave Request',             'desc'=>'File and follow your leave requests',              'icon'=>'calendar','kind'=>'internal', 'view'=>'leave',      'module'=>'leave'],
    ['key'=>'travel',     'label'=>'Travel Request',            'desc'=>'File and follow your travel requests',             'icon'=>'send',    'kind'=>'internal', 'view'=>'travel',     'module'=>'travel'],
    ['key'=>'profile',    'label'=>'My Profile',                'desc'=>'Your details, picture, e-signature and certificate','icon'=>'user',   'kind'=>'internal', 'view'=>'profile',    'module'=>'myspace'],
    ['key'=>'today',      'label'=>'Today',                     'desc'=>'Your tasks, documents and approvals for today',    'icon'=>'clock',   'kind'=>'internal', 'view'=>'today',      'module'=>'today'],
    ['key'=>'projects',   'label'=>'Projects',                  'desc'=>'Your projects, tasks and team',                    'icon'=>'check',   'kind'=>'internal', 'view'=>'prj-mine',   'module'=>'projects'],   // v4.6.0: was Tasks
    ['key'=>'directory',  'label'=>'Directory',                 'desc'=>'Find a colleague or an office',                    'icon'=>'users',   'kind'=>'internal', 'view'=>'directory',  'module'=>'directory'],
    ['key'=>'meet',       'label'=>'Meetings',                  'desc'=>'Video meetings for up to 100 people, with guest links',    'icon'=>'users',   'kind'=>'internal', 'view'=>'meetings', 'module'=>''],   // v5.1.0: opens inside the Workspace (assets/meetings.js, a frame of meet5.php); module '' = every signed-in person; was a link to meet5.php (v5.0.2) and meet.php (v4.12.0)
    ['key'=>'admin',      'label'=>'Administration',            'desc'=>'Accounts and access rights, signatories and every setting','icon'=>'shield','kind'=>'internal','view'=>'admin',   'admin'=>true],
];

/** An http(s) address with a host and nothing hidden in it; null when it is not safe to use as a link. */
function pgr_service_url(mixed $value): ?string {
    if (!is_string($value)) return null;
    $u = trim($value);
    if ($u === '' || strlen($u) > 300 || preg_match('/[\x00-\x20\x7f"\'<>\\\\]/', $u)) return null;
    $p = parse_url($u);
    if (!is_array($p) || !isset($p['scheme'], $p['host'])) return null;
    if (!in_array(strtolower((string)$p['scheme']), ['http', 'https'], true)) return null;
    if (isset($p['user']) || isset($p['pass'])) return null;
    if (!preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', (string)$p['host'])) return null;
    return $u;
}

/** The folder part of an entry address: "/og/index.php/" → "/og", "/og/" → "/og", "/" → "". Lower case (IIS paths are not case-sensitive). */
function pgr_service_base(string $path): string {
    $p = strtolower(rawurldecode($path));
    if (($i = strpos($p, '.php')) !== false) { $p = substr($p, 0, $i); $j = strrpos($p, '/'); $p = $j === false ? '' : substr($p, 0, $j); }   // cut at the script: "/og/index.php/" → "/og"
    return rtrim($p, '/');
}

/** A host name as compared for "the same website": case, port, a trailing dot and a leading "www." do not make it another website. */
function pgr_service_host_key(string $h): string {
    $h = rtrim((string)preg_replace('/:\d+$/', '', strtolower(trim($h))), '.');
    return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
}
/** v4.0.8 — where a card's address comes from (for the installation check): connection.php, the folder found next to this website (v4.3.1, IT Support only), or the built-in default. */
function pgr_service_url_source(string $key): string {
    try { $cfg = og_config(); } catch (Throwable $e) { $cfg = []; }
    if ($key === 'og') return pgr_service_url($cfg['og_workspace_url'] ?? null) !== null ? "'og_workspace_url' in connection.php" : 'the built-in default';
    $set = is_array($cfg['service_urls'] ?? null) ? ($cfg['service_urls'][$key] ?? null) : null;
    if ($set !== null && pgr_service_url($set) !== null) return "'service_urls' in connection.php";
    if ($key === 'it_support' && ($f = pgr_service_found_it_support()) !== null) return 'found next to this website: the folder “'.$f['folder'].'” holds IT Support and its pgr_sso.php (connection.php names no address)';
    return 'the built-in default';
}
/**
 * v4.3.1 — the IT Support folder next to this website, used when connection.php names no address for the IT Support card (field report: the card
 * opened support.romblon.com.ph although IT Support lives in wwwroot\support). Taken only when all of these hold: this website's address is known
 * ('sso_issuer', or — v4.4.0, for the link only — the address this page was opened with); the website's root folder can be worked out from where this installation really is (pgr_sso_site_root); a folder named support,
 * itsupport or it_support directly under it holds index.php AND IT Support's pgr_sso.php (its first lines say "pgr_sso.php for the IT SUPPORT
 * website"); and that folder is not this installation. The address is then this website's address + "/<folder>/". Only whether the files exist
 * and the first 1 KB of the receiver are read. ['url'=>…, 'folder'=>…] or null. Nothing is guessed for DMTS or the older OG Workspace.
 */
function pgr_service_found_it_support(?array $server = null): ?array {
    static $memo = [];
    $sv = $server ?? $_SERVER;
    $name = (string)($sv['SCRIPT_NAME'] ?? ''); $file = (string)($sv['SCRIPT_FILENAME'] ?? ''); $docRoot = (string)($sv['DOCUMENT_ROOT'] ?? '');
    $key = $name."\n".$file."\n".$docRoot;
    if (array_key_exists($key, $memo)) return $memo[$key];
    $origin = function_exists('pgr_sso_origin') ? pgr_sso_origin() : '';
    // v4.4.0: without 'sso_issuer' the card still opens the folder on this same website: the address this page was opened with is used for the LINK only
    // (pgr_sso_host_hint: scheme + a plain host name; never written into a ticket, and the one-time sign-in stays off until sso_issuer is set)
    if ($origin === '' && function_exists('pgr_sso_host_hint')) $origin = pgr_sso_host_hint();
    if ($origin === '' || $name === '' || $file === '') return $memo[$key] = null;
    $root = pgr_sso_site_root($name, dirname($file), $docRoot);
    if ($root === '') return $memo[$key] = null;
    $norm = static fn(string $d): string => strtolower(rtrim(str_replace('\\', '/', (string)(@realpath($d) ?: $d)), '/'));
    $own = $norm(dirname(__DIR__));
    foreach (['support', 'itsupport', 'it_support'] as $n) {
        $dir = $root.'/'.$n; $recv = $dir.'/pgr_sso.php';
        if (!pgr_sso_can_look($recv) || !@is_file($dir.'/index.php') || !@is_file($recv) || $norm($dir) === $own) continue;
        $head = @file_get_contents($recv, false, null, 0, 1024);
        if (!is_string($head) || !str_contains($head, 'pgr_sso.php for the IT SUPPORT website')) continue;
        if (($url = pgr_service_url($origin.'/'.$n.'/')) !== null) return $memo[$key] = ['url'=>$url, 'folder'=>$n];
    }
    return $memo[$key] = null;
}

/** Does $url point at this very installation ($host = the host the browser used, $script = this request's SCRIPT_NAME)? */
function pgr_service_is_here(string $url, string $host, string $script): bool {
    $p = parse_url($url);
    if (!is_array($p) || empty($p['host'])) return false;
    if (pgr_service_host_key((string)$p['host']) !== pgr_service_host_key($host) || pgr_service_host_key($host) === '') return false;
    return pgr_service_base((string)($p['path'] ?? '/')) === pgr_service_base($script);
}

/** Settings from connection.php, validated. Never throws (a missing or odd setting means the default). */
function pgr_service_settings(): array {
    $cfg = [];
    try { $cfg = og_config(); } catch (Throwable $e) { $cfg = []; }
    $urls = PGR_SERVICE_DEFAULTS; $given = [];
    if (isset($cfg['service_urls']) && is_array($cfg['service_urls'])) {
        foreach ($cfg['service_urls'] as $k => $v) if (isset($urls[$k]) && $k !== 'og' && ($ok = pgr_service_url($v)) !== null) { $urls[$k] = $ok; $given[$k] = true; }
    }
    if (empty($given['it_support']) && ($f = pgr_service_found_it_support()) !== null) $urls['it_support'] = $f['url'];   // v4.3.1: IT Support's folder next to this website
    if (($ok = pgr_service_url($cfg['og_workspace_url'] ?? null)) !== null) $urls['og'] = $ok;
    $force = $cfg['og_workspace_internal'] ?? null;
    return ['urls'=>$urls, 'internal'=>is_bool($force) ? $force : null];
}

/**
 * The cards this person sees. Internal cards follow the module rights (the server enforces the same rights on every call whether the
 * card is shown or not); Administration needs the Administration gate; external cards are shown to every signed-in person.
 * $look = ['og'=>account array|null, 'sso'=>['dmts'=>bool,'og'=>bool]] — null reads them (the OG Workspace database, connection.php); tests pass them.
 * Every card has: key, label, desc, icon, kind. external: url. handoff: to, url (the system's own sign-in page), post (true = a form that posts to sso.php).
 * internal: view. The OG Workspace card also has role (the role of the person's OWN OG Workspace account).
 */
function pgr_services_for(array $user, ?string $host = null, ?string $script = null, ?array $settings = null, ?array $look = null): array {
    $s = $settings ?? pgr_service_settings();
    $host = $host ?? (string)($_SERVER['HTTP_HOST'] ?? '');
    $script = $script ?? (string)($_SERVER['SCRIPT_NAME'] ?? '');
    $rights = pgr_rights($user);
    $mods = $rights['modules'] ?? [];
    $here = $s['internal'] ?? pgr_service_is_here($s['urls']['og'], $host, $script);   // the "OG Workspace" address is this very installation: there is no separate older system
    $sso = $look['sso'] ?? ['dmts'=>pgr_sso_enabled('dmts'), 'og'=>pgr_sso_enabled('og'), 'it_support'=>pgr_sso_enabled('it_support')];
    $ogAcct = null;
    if (!$here) { if ($look !== null && array_key_exists('og', $look)) $ogAcct = $look['og']; else { try { $ogAcct = pgr_og_account($user); } catch (Throwable $e) { $ogAcct = null; } } }
    $cards = [];
    foreach (PGR_SERVICE_CARDS as $c) {
        $card = ['key'=>$c['key'], 'label'=>$c['label'], 'desc'=>$c['desc'], 'icon'=>$c['icon']];
        if ($c['kind'] === 'external') {
            $card += ['kind'=>'external', 'url'=>$c['key'] === 'meet' ? 'meet5.php' : $s['urls'][$c['key']]];   // v5.0.2: Meetings is meet5.php (LiveKit); the old meet.php stays for links already shared. A page of this website, not an address from connection.php
        } elseif ($c['kind'] === 'handoff') {
            if ($c['key'] === 'og') {                          // only people who have an account in the older OG Workspace (and only when that is a different installation)
                if ($here || $ogAcct === null) continue;
                $card += ['role'=>(string)($ogAcct['role'] ?? '')];
            }
            $card += ['kind'=>'handoff', 'to'=>$c['key'], 'url'=>$s['urls'][$c['key']], 'post'=>$c['key'] === 'it_support' || !empty($sso[$c['key']])];
        } else {
            if (!empty($c['admin'])) { if (empty($rights['administration'])) continue; }
            elseif (($c['module'] ?? '') !== '' && empty($mods[$c['module']])) continue;   // v4.9.4: module '' = every signed-in person (PTO Cheque Inquiry)
            $card += ['kind'=>'internal', 'view'=>$c['view']];
        }
        $cards[] = $card;
    }
    return ['cards'=>$cards, 'sso'=>['dmts'=>!empty($sso['dmts']), 'og'=>!empty($sso['og']), 'it_support'=>!empty($sso['it_support'])], 'ogWorkspace'=>['shown'=>$ogAcct !== null && !$here, 'here'=>$here]];
}
