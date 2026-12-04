<?php
declare(strict_types=1);
/*
 * Chats API — PGR-WORKSPACE users only (the Chats module, app/access.php). Every call checks that the person is a
 * CURRENT member of the conversation (404 otherwise — administrators included: nobody reads other people's chats).
 * Every POST needs the page token (og_csrf: "csrf" in the body or the X-CSRF-Token header).
 *   GET  init · unread · conversations&q= · open&id=&before= · sync&id=&after=&since= · people&q= · info&id= · search&q=
 *        search_in&id=&q= · pins&id= · seen&messageId= · people_status
 *        poll&c=[{"id":7,"after":120,"since":"2026-10-13 01:02:03"},…]&watch=<newest known message id>[&lsig=<list signature>]
 *             [&po=1][&cw=1&cc=<call id>&cs=<signal cursor>&ct=<tab id>]
 *             the ONE request of the page (window.wsChatPoll): badge, buzz, open chats, chat boxes, typing, the
 *             conversation list when lsig is given and it changed, the online people (po=1), "uid" (the signed-in
 *             person), and with cw=1 the calls part (app/calls.php ogc_poll: incoming / open call, the followed call, its
 *             set-up messages)
 *        sync_many&c=…&watch=…  (older name, same answer as poll without list — the phone app)
 *   POST direct {userId} · group {title?, ids[]} · send {id, text, replyTo, clientId, mentions[], files[]} · buzz {id}
 *        edit {messageId, text} · unsend {messageId} · react {messageId, emoji} · read {id, lastId} · typing {id}
 *        group_change {id, what: rename|add|remove|admin|leave, …} · flag {id, flag: mute|pin, on} · pin {messageId, on}
 *        prefs {hidePreview} · presence {show} · file_discard {fileId}
 *        file_part?id=&uploadId=&index=&total=&name=   (body = the raw bytes of one part, up to 64 KB; token in the header)
 *        file_thumb?fileId=                             (body = a small JPEG preview the page made, up to 60 KB)
 *   v4.5.0: "people" also offers employees who never signed in, with the id "h:<HRMIS id>" and an "office" code; direct {userId}, group {ids[]} and group_change add {ids[]} take it
 *        (a string, never a number) and make the person's PGR-WORKSPACE account when she is chosen. No username or e-mail is returned.
 *   vis=1 (GET poll / sync / conversations / open / unread / sync_many / people_status): the page has Chats, a chat box or
 *        the people list on screen (updates the "active now" dot).
 *   "since" must always be the "now" the server returned last (SQL Server clock) — never the device clock.
 * Errors are JSON {success:false, message} with an HTTP status (401 signed out, 403 not allowed, 404 not found or not
 * a member, 409 not possible now, 413 too large, 419 page token, 422 check the input, 429 limit, 503 not installed).
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/messenger.php';
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store');
try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
    $raw = $method === 'POST' && in_array($_GET['action'] ?? '', ['file_part', 'file_thumb'], true);   // the body is the file part itself
    $data = $method === 'POST' ? ($raw ? $_GET : og_input()) : $_GET;
    $user = og_user();                    // an ended session is 401 (for POST too), before the token check
    if ($method === 'POST') og_csrf($raw ? [] : $data);   // a raw upload carries the token in the X-CSRF-Token header only (never in the address)
    og_release_session();                 // nothing below needs the session: parallel requests never queue on it
    ogm_install();
    $me = ogm_me($user);
    $action = is_string($data['action'] ?? null) ? $data['action'] : '';
    $id = ogm_int($data['id'] ?? 0);
    $q = fn() => og_text(['q'=>mb_substr(is_string($data['q'] ?? null) ? $data['q'] : '', 0, 100)], 'q', 100);   // a longer search is cut, not refused
    if ($method === 'GET') {
        if (!empty($data['vis']) && in_array($action, ['poll', 'sync_many', 'sync', 'conversations', 'open', 'unread', 'people_status'], true)) ogm_touch($me);   // only while Chats / a chat box / the people list is on screen
        if (in_array($action, ['init', 'unread', 'conversations', 'open', 'sync', 'sync_many', 'poll'], true)) ogm_delivered($me);   // v3.73: this page has now received the newest messages
        switch ($action) {
            case 'init':
                ogm_state_key('files-cleanup');   // the clean-up turn's row (once per page load, never per poll)
                og_reply(['me'=>$me + ['admin'=>pgr_is_admin($user)], 'available'=>true, 'unread'=>ogm_unread_total($me), 'buzz'=>ogm_latest_buzz($me), 'reactions'=>OGM_REACTIONS,
                    'editMinutes'=>OGM_EDIT_MINUTES, 'max'=>OGM_MAX, 'pinMax'=>OGM_PIN_MAX, 'groupMax'=>OGM_GROUP_MAX, 'prefs'=>ogm_prefs($me), 'photos'=>(object)ogp_versions(),
                    'features'=>ogm_features(), 'files'=>['maxBytes'=>OGM_FILE_MAX, 'partBytes'=>48 * 1024, 'perMessage'=>OGM_FILES_PER_MESSAGE, 'types'=>array_keys(OGM_FILE_TYPES), 'words'=>OGM_FILE_WORDS]]);
            case 'unread': og_reply(['unread'=>ogm_unread_total($me), 'buzz'=>ogm_latest_buzz($me)]);
            case 'conversations':
                $text = $q(); $unread = ogm_unread_total($me);
                og_reply(['rows'=>ogm_conversations($me, $text), 'unread'=>$unread, 'photos'=>(object)ogp_versions(), 'sig'=>$text === '' ? ogm_list_state($me)['sig'].':'.$unread : null]);
            case 'open': og_reply(ogm_open($me, $id, ogm_int($data['before'] ?? 0)));
            case 'sync': og_reply(ogm_sync($me, $id, ogm_int($data['after'] ?? 0), is_string($data['since'] ?? null) ? $data['since'] : ''));
            case 'people': og_reply(ogm_people($me, $q()));
            case 'people_status': og_reply(ogm_people_status($me));
            case 'info': og_reply(ogm_info($me, $id));
            case 'search': og_reply(ogm_search($me, $q()));
            case 'search_in': og_reply(ogm_search_in($me, $id, $q()));
            case 'pins': ogm_member($me, $id); og_reply(['pins'=>ogm_pins($me, $id)]);
            case 'seen': og_reply(ogm_seen_by($me, ogm_int($data['messageId'] ?? 0)));
            case 'poll':
                $lsig = $data['lsig'] ?? null;
                $res = ogm_poll($me, ogm_poll_list($data['c'] ?? null), ogm_int($data['watch'] ?? 0), is_string($lsig) ? mb_substr($lsig, 0, 120) : null, !empty($data['po']));
                $res['uid'] = $me['id'];   // the page checks it is still the person it was opened for (another sign-in in this browser)
                if (!empty($data['cw'])) {   // calls: incoming / my open call, the call this tab follows (cc) and its set-up messages after cs
                    require_once dirname(__DIR__).'/app/calls.php';
                    $tab = is_string($data['ct'] ?? null) && preg_match('/^[A-Za-z0-9_-]{8,40}$/D', $data['ct']) ? $data['ct'] : '';
                    $res['calls'] = ogc_poll($me, ogm_int($data['cc'] ?? 0), max(0, (int)(is_numeric($data['cs'] ?? null) ? $data['cs'] : 0)), $tab);
                }
                og_reply($res);
            case 'sync_many':
                $r = ogm_poll($me, ogm_poll_list($data['c'] ?? null), ogm_int($data['watch'] ?? 0));
                unset($r['buzz']);
                og_reply($r);
        }
        og_fail('Unknown action.', 400);
    }
    switch ($action) {
        case 'direct': og_reply(ogm_direct($me, ogm_person_ids([$data['userId'] ?? 0], 1, $me['id'])[0] ?? 0));   // v4.5.0: an account id, or h:<HRMIS id> of a person who never signed in (her account is made now)
        case 'group':
            $ids = $data['ids'] ?? [];
            if (!is_array($ids) || count($ids) > 500) og_fail('Choose the people again.', 422);
            og_reply(ogm_group_create($me, ogm_title($data, false), ogm_person_ids($ids, OGM_GROUP_MAX - 1, $me['id'])), 'Group created.');   // account ids or h:<HRMIS id>; the creator is one of the OGM_GROUP_MAX people, so a list of more than OGM_GROUP_MAX - 1 comes back cut for ogm_group_create to refuse, and makes no account
        case 'send':
            $mentions = ogm_ids($data['mentions'] ?? [], OGM_GROUP_MAX);
            og_reply(ogm_send($me, $id, $data['text'] ?? '', ogm_int($data['replyTo'] ?? 0), $data['clientId'] ?? '', $mentions, ogm_ids($data['files'] ?? [], OGM_FILES_PER_MESSAGE + 1)));
        case 'buzz': og_reply(ogm_buzz($me, $id));
        case 'edit': og_reply(ogm_edit($me, ogm_int($data['messageId'] ?? 0), $data['text'] ?? ''));
        case 'unsend': og_reply(ogm_unsend($me, ogm_int($data['messageId'] ?? 0)));
        case 'react': og_reply(ogm_react($me, ogm_int($data['messageId'] ?? 0), $data['emoji'] ?? ''));
        case 'read': ogm_read($me, $id, ogm_int($data['lastId'] ?? 0)); og_reply(['unread'=>ogm_unread_total($me)]);
        case 'typing': ogm_typing($me, $id); og_reply(['ok'=>true]);
        case 'group_change': og_reply(ogm_group_change($me, $id, is_string($data['what'] ?? null) ? $data['what'] : '', $data));
        case 'flag': og_reply(ogm_flag($me, $id, is_string($data['flag'] ?? null) ? $data['flag'] : '', !empty($data['on'])));
        case 'pin': og_reply(ogm_pin($me, ogm_int($data['messageId'] ?? 0), !empty($data['on'])), !empty($data['on']) ? 'Pinned.' : 'Unpinned.');
        case 'presence': og_reply(ogm_presence_set($me, !empty($data['show'])), 'Saved.');
        case 'prefs': og_reply(ogm_prefs_save($me, !empty($data['hidePreview'])), 'Saved.');
        case 'file_part':
            $bytes = file_get_contents('php://input', false, null, 0, OGM_FILE_PART + 1);
            og_reply(ogm_file_part($me, $id, $data, $bytes === false ? '' : $bytes));
        case 'file_thumb':
            $bytes = file_get_contents('php://input', false, null, 0, OGM_THUMB_MAX + 1);
            og_reply(ogm_file_thumb($me, ogm_int($data['fileId'] ?? 0), $bytes === false ? '' : $bytes));
        case 'file_discard': og_reply(ogm_file_discard($me, ogm_int($data['fileId'] ?? 0)));
    }
    og_fail('Unknown action.', 400);
} catch (Throwable $e) { og_error($e); }
