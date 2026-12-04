<?php
declare(strict_types=1);
/*
 * Calls API — one-to-one voice calls with optional video inside Chats (app/calls.php). Signed-in PGR-WORKSPACE users
 * with the Chats module only; a call is visible to its two people only (404 for anybody else, administrators
 * included). Every POST needs the page token (og_csrf: X-CSRF-Token header or "csrf" in the body; the goodbye beacon
 * of a closing page sends it in a form body). Discovery of incoming calls, call state and the set-up messages come
 * with the page's ONE poll (messenger/api.php?action=poll&cw=1&cc=&cs=&ct=), not from here.
 *   GET  config                        → {available, message, relay, stun, ringSeconds, limits}
 *        state&callId=                 → {call}
 *        ice&callId=&tab=              → {ice}  (fresh STUN/TURN for an ICE restart; the owner tab of a participant only)
 *   POST invite {id (conversation), kind voice|video, clientId, tab}       → {call, ice} | {incoming: call}
 *        accept {callId, tab}          → {call, signals, ice}      decline {callId}  → {call}
 *        hangup {callId, reason: hangup|failed|lost|nomedia|logout|unload} → {call}   (cancel = hangup)
 *        connected {callId, tab}       signal {callId, tab, kind offer|answer|ice|media, payload}
 *        upgrade {callId, tab, on}     upgrade_answer {callId, tab, accept}
 * Errors: JSON {success:false, message} with 401 signed out · 404 not found / not one of the two people · 409 not
 * possible now (busy, already answered elsewhere, ended …) · 413/422 bad or too large input · 419 page token ·
 * 429 too many calls / messages · 503 not installed or switched off.
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/calls.php';
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store');
try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
    $data = $method === 'POST' ? ogc_input() : $_GET;
    $user = og_user();                    // an ended session is 401 (for POST too), before the token check
    if ($method === 'POST') og_csrf($data);
    og_release_session();                 // nothing below needs the session: parallel requests never queue on it
    ogm_install();
    $me = ogm_me($user);
    $action = is_string($data['action'] ?? null) ? $data['action'] : '';
    $callId = ogm_int($data['callId'] ?? 0);
    if ($method === 'GET') {
        switch ($action) {
            case 'config':
                if (!ogc_ready()) og_reply(['available'=>false, 'message'=>OGC_NOT_INSTALLED]);
                $cfg = ogc_config();
                if (!$cfg['enabled']) og_reply(['available'=>false, 'message'=>'Calls are switched off on this server.']);
                ogc_claim_key('calls-cleanup');
                og_reply(['available'=>true, 'message'=>'', 'relay'=>$cfg['turn']['mode'] !== 'off', 'stun'=>(bool)$cfg['stun'], 'ringSeconds'=>OGC_RING_SECONDS,
                    'limits'=>['sdp'=>OGC_SDP_MAX, 'candidates'=>OGC_CANDS_PER_SIGNAL]]);
            case 'state': ogc_require(); og_reply(['call'=>ogc_state(ogc_settled_for($me, $callId), $me, is_string($data['tab'] ?? null) ? (string)$data['tab'] : '')]);
            case 'ice':
                ogc_require();
                $tab = ogc_tab($data['tab'] ?? null);
                $r = ogc_settled_for($me, $callId);
                if ($r['State'] === 'ended' || !ogc_owns($r, $me, $tab)) og_fail('This call is not open on this page.', 409);
                og_reply(['ice'=>ogc_ice($me, $r)]);
        }
        og_fail('Unknown action.', 400);
    }
    switch ($action) {
        case 'invite': og_reply(ogc_invite($me, ogm_int($data['id'] ?? 0), $data['kind'] ?? '', $data['clientId'] ?? '', $data['tab'] ?? ''));
        case 'accept': og_reply(ogc_accept($me, $callId, $data['tab'] ?? ''));
        case 'decline': og_reply(ogc_decline($me, $callId));
        case 'cancel':
        case 'hangup':
            $why = is_string($data['reason'] ?? null) && in_array($data['reason'], ['hangup', 'failed', 'lost', 'nomedia', 'logout', 'unload'], true) ? $data['reason'] : 'hangup';
            og_reply(ogc_hangup($me, $callId, $why));
        case 'connected': og_reply(ogc_connected($me, $callId, $data['tab'] ?? ''));
        case 'signal': og_reply(ogc_signal($me, $callId, $data['tab'] ?? '', $data['kind'] ?? '', $data['payload'] ?? null));
        case 'upgrade': og_reply(ogc_upgrade($me, $callId, $data['tab'] ?? '', !empty($data['on'])));
        case 'upgrade_answer': og_reply(ogc_upgrade_answer($me, $callId, $data['tab'] ?? '', !empty($data['accept'])));
    }
    og_fail('Unknown action.', 400);
} catch (Throwable $e) { og_error($e); }
