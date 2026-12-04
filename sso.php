<?php
declare(strict_types=1);
/**
 * PGR-WORKSPACE v4.0.7 — hands the signed-in person over to DMTS or the older OG Workspace with a one-time ticket
 * (see app/sso.php for the design). Two steps, so the ticket is never in an address or in the browser history:
 *
 *   POST  sso.php   to=dmts|og  [go=dashboard|admin]  csrf=…   checks the person on the server, keeps the ticket in the PGR session, answers 303 → sso.php?send=1
 *   GET   sso.php?send=1                                       page that posts the ticket (once) from the person's own browser to the receiver, then forgets it
 *
 * Anything that is not possible (not set up, no account there, inactive, session ended) ends in the system's normal sign-in
 * page or Home — never in an error screen with details.
 */
ini_set('display_errors', '0');
require_once __DIR__.'/app/auth.php';
require_once __DIR__.'/app/identity.php';
require_once __DIR__.'/app/services.php';
require_once __DIR__.'/app/sso.php';
og_headers();
header('Referrer-Policy: strict-origin-when-cross-origin');   // the receiver compares the Origin header of the post with the ticket's issuer: same-origin would hide it ("null")

function sso_to(string $url): never { header('Location: '.$url, true, 303); exit; }
function sso_page(string $title, string $body, string $csp = ''): never {
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'self'".$csp);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
        .'<title>'.og_html($title).'</title><link rel="icon" href="assets/logo.png"><style>'
        .'body{margin:0;min-height:100vh;display:grid;place-items:center;background:#eef4f7;color:#1c2b36;font:16px/1.5 system-ui,Segoe UI,sans-serif}'
        .'main{max-width:30rem;margin:16px;padding:28px;background:#fff;border-radius:14px;box-shadow:0 6px 24px rgba(20,50,70,.12);text-align:center}'
        .'a.b,button{display:inline-block;margin-top:14px;padding:10px 20px;border:0;border-radius:10px;background:#0b6b8a;color:#fff;font:inherit;text-decoration:none;cursor:pointer}'
        .'.sp{width:28px;height:28px;margin:0 auto 12px;border:3px solid #cfe0e8;border-top-color:#0b6b8a;border-radius:50%;animation:s 1s linear infinite}@keyframes s{to{transform:rotate(360deg)}}'
        .'</style></head><body><main>'.$body.'</main></body></html>';
    exit;
}
function sso_audit(array $user, string $action, array $detail): void {
    try { og_audit((int)$user['id'], (int)$user['id'], $action, null, $detail); } catch (Throwable $e) { /* the hand-over never fails because the log could not be written */ }
}

try {
    $user = og_user(false);
} catch (Throwable $e) {
    og_release_session();
    sso_to('index.php');   // not signed in (or the session ended): the PGR-WORKSPACE sign-in
}
$key = og_sk('sso_pending');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try { og_csrf($_POST); } catch (Throwable $e) {
        og_release_session();
        sso_page('Please try again', '<h1>Please try again</h1><p>Your session changed. Return to Home and press the card again.</p><a class="b" href="dashboard.php">Back to Home</a>');
    }
    // at most 12 hand-overs a minute per sign-in (a card press is one; this only stops a script from hammering the account lookups and the audit trail)
    $rk = og_sk('sso_rate');
    $hits = array_values(array_filter(is_array($_SESSION[$rk] ?? null) ? $_SESSION[$rk] : [], static fn($t) => is_int($t) && $t > time() - 60));
    if (count($hits) >= 12) {
        og_release_session();
        sso_page('Please wait a moment', '<h1>Please wait a moment</h1><p>That was a lot of hand-overs in a short time. Try again in a minute.</p><a class="b" href="dashboard.php">Back to Home</a>');
    }
    $hits[] = time(); $_SESSION[$rk] = $hits;
    $to = (string)($_POST['to'] ?? ''); $go = (string)($_POST['go'] ?? 'dashboard');
    $r = pgr_sso_prepare($user, $to, $go);
    if (!$r['ok']) {
        sso_audit($user, 'sso_refused', ['target'=>mb_substr($to, 0, 20), 'why'=>$r['why']]);
        og_release_session();
        if ($to === 'it_support') sso_page('IT Support sign-in needs attention', '<h1>IT Support could not be opened</h1><p>Your Workspace session is still active. Ask IT to run the Workspace-to-Support setup check, then try the card again.</p><a class="b" href="dashboard.php">Back to Workspace</a>');
        $plain = isset(PGR_SSO_TARGETS[$to]) ? (pgr_service_settings()['urls'][$to] ?? null) : null;   // the system's own sign-in page (validated address from connection.php or the default); an unknown target goes Home
        sso_to(is_string($plain) ? $plain : 'dashboard.php');
    }
    $_SESSION[$key] = ['t'=>$r['ticket'], 'a'=>$r['action'], 'label'=>$r['label'], 'exp'=>time() + 30];
    sso_audit($user, 'sso_handoff', ['target'=>$r['to'], 'to'=>$r['go'], 'jti'=>$r['jti']]);
    og_release_session();
    sso_to('sso.php?send=1');
}

// GET: the page that posts the ticket. The ticket is read once and removed, so Back / reload never sends it again.
$p = $_SESSION[$key] ?? null; unset($_SESSION[$key]);
og_release_session();
if (!is_array($p) || (int)($p['exp'] ?? 0) < time() || !is_string($p['t'] ?? null) || !is_string($p['a'] ?? null) || pgr_service_url($p['a']) === null) sso_to('dashboard.php');
$u = parse_url($p['a']);
$origin = $u['scheme'].'://'.$u['host'].(isset($u['port']) ? ':'.$u['port'] : '');
$label = og_html((string)$p['label']);
sso_page('Opening '.$p['label'], '<div class="sp" aria-hidden="true"></div><h1 style="font-size:1.2rem;margin:.2rem 0">Opening '.$label.'…</h1>'
    .'<p>Signing you in. This takes a moment.</p>'
    .'<form id="go" method="post" action="'.og_html($p['a']).'" autocomplete="off"><input type="hidden" name="t" value="'.og_html($p['t']).'">'
    .'<button id="more" type="submit" hidden>Continue to '.$label.'</button><noscript><button type="submit">Continue to '.$label.'</button></noscript></form>'
    .'<script src="assets/sso_go.js"></script>', "; form-action ".$origin);
