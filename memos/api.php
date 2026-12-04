<?php
declare(strict_types=1);
/*
 * OFFICE MEMOS (v4.15.0) - JSON for the Home card and the Memos page. Any signed-in account reads the memos addressed to it; see app/memos.php
 * for who may post, correct, withdraw and see the read report.
 *   GET  card                                   {available, canPost, items, unreadCount}
 *   GET  list [q, type, year, office, unread, page]   {available, canPost, myOffice, isAdmin, types, years, issuers, items, total, page, pageSize}
 *   GET  get id                                 one memo (details, targets, file, readAt, canManage)
 *   GET  report id                              {addressed, read, offices:[{office, addressed, read, people:[{id, name, readAt}]}]}
 *   GET  offices                                {types, offices:[{ab, name}], myOffice}   (people who may post)
 *   POST file_part (raw body of at most 48 KB; uploadId, index, total, name in the address; CSRF token in the X-CSRF-Token header)
 *   POST create {type, no, subject, summary, signedBy, issuedOn, effectiveOn, dueOn, expiresOn, pinned, forAll, offices[], fileId}
 *   POST update {id, subject, summary, signedBy, issuedOn, effectiveOn, dueOn, expiresOn, pinned}  -  withdraw {id}  -  read {id}
 * The PDF itself: memos/file.php?id=<file id>[&dl=1].
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/memos.php';
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');

try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
    $raw = null;
    if ($method === 'POST' && ($_GET['action'] ?? '') === 'file_part') {
        $d = $_GET;
        $raw = file_get_contents('php://input', false, null, 0, MEMO_PART_BYTES + 1);
        if ($raw === false || $raw === '') og_fail('The file did not arrive. Try again.', 413);
    } else {
        $d = $method === 'POST' ? og_input(16384) : $_GET;
    }
    if ($method === 'POST') og_csrf($d);
    $user = og_user();
    og_release_session();
    $action = (string)($d['action'] ?? ($method === 'GET' ? 'card' : ''));
    if ($method === 'GET') {
        switch ($action) {
            case 'card': og_reply(memo_card($user));
            case 'list': og_reply(memo_list($user, $d));
            case 'get': og_reply(memo_get($user, memo_id($d['id'] ?? '')));
            case 'report': og_reply(memo_report($user, memo_id($d['id'] ?? '')));
            case 'offices':
                memo_require_ready();
                if (!memo_can_post($user)) og_fail('Posting office issuances is turned off for your account.', 403);
                og_reply(['types'=>array_map(fn($k, $l) => ['key'=>$k, 'label'=>$l], array_keys(MEMO_TYPES), MEMO_TYPES), 'offices'=>memo_offices(), 'myOffice'=>memo_office($user),
                    'partBytes'=>MEMO_PART_BYTES, 'fileLimit'=>MEMO_FILE_LIMIT, 'today'=>memo_today()]);
        }
        og_fail('Unknown request.', 404);
    }
    switch ($action) {
        case 'file_part': og_reply(memo_file_part($user, $d, (string)$raw));
        case 'create': og_reply(memo_create($user, $d), 'Issuance posted.');
        case 'update': og_reply(memo_update($user, memo_id($d['id'] ?? ''), $d), 'Issuance updated.');
        case 'withdraw': memo_withdraw($user, memo_id($d['id'] ?? '')); og_reply(null, 'Issuance withdrawn. Employees no longer see it.');
        case 'read': og_reply(memo_read($user, memo_id($d['id'] ?? '')), 'Marked as read.');
    }
    og_fail('Unknown request.', 404);
} catch (Throwable $e) { og_error($e); }
