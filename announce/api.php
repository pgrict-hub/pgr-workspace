<?php
declare(strict_types=1);
/*
 * ANNOUNCEMENTS (v4.10.0; v4.13.0 reactions and replies) - JSON for the feed in Home's right column. Any signed-in account reads; see app/announce.php for who may write.
 *   GET  list [before]                      {available, canPost, canModerate, readOnly, colors, posts, more, setup}
 *   GET  comments id                        [comment]
 *   GET  people q                           [{id, name, office}]   HRMIS employees to tag (people who may post only)
 *   POST create {body, bg, photos[], tags[]}   the new post
 *   POST react {id, reaction}               reaction = like|love|haha|sad|angry, or empty to take it back (v4.13.0); like {id, on} still works
 *   POST comment_react {id, reaction}       the same for a comment or reply (v4.13.0); comment {id, body, parent?} parent = a comment id (a reply)
 *   POST delete {id} · pin {id, on} · like {id, on} · comment {id, body} · comment_delete {id} · discard_photo {id}
 * Photos are uploaded by announce/photo.php (raw image body) and shown by announce/photo.php?id=.
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/announce.php';
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');

try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
    $d = $method === 'POST' ? og_input(16384) : $_GET;
    if ($method === 'POST') og_csrf($d);
    $user = og_user();
    og_release_session();
    $action = (string)($d['action'] ?? 'list');
    if ($method === 'GET') {
        if ($action === 'list') og_reply(ann_list($user, isset($d['before']) && $d['before'] !== '' ? ann_post_id($d['before']) : null));
        if ($action === 'comments') og_reply(ann_comments($user, ann_post_id($d['id'] ?? '')));
        if ($action === 'people') og_reply(ann_people($user, is_string($d['q'] ?? null) ? $d['q'] : ''));
        og_fail('Unknown request.', 404);
    }
    switch ($action) {
        case 'create': og_reply(ann_create($user, $d), 'Announcement posted.');
        case 'delete': ann_delete($user, ann_post_id($d['id'] ?? '')); og_reply(null, 'Announcement removed.');
        case 'pin': $on = !empty($d['on']); ann_pin($user, ann_post_id($d['id'] ?? ''), $on); og_reply(null, $on ? 'Announcement pinned to the top.' : 'Announcement unpinned.');
        case 'like': og_reply(ann_like($user, ann_post_id($d['id'] ?? ''), !empty($d['on'])));
        case 'react': og_reply(ann_react($user, ann_post_id($d['id'] ?? ''), ann_reaction($d['reaction'] ?? null)));
        case 'comment_react': og_reply(ann_comment_react($user, ann_post_id($d['id'] ?? ''), ann_reaction($d['reaction'] ?? null)));
        case 'comment': og_reply(ann_comment_add($user, ann_post_id($d['id'] ?? ''), $d['body'] ?? '', isset($d['parent']) && $d['parent'] !== '' && $d['parent'] !== null ? ann_post_id($d['parent']) : null), 'Comment added.');
        case 'comment_delete': og_reply(ann_comment_delete($user, ann_post_id($d['id'] ?? '')), 'Comment removed.');
        case 'discard_photo': ann_photo_discard($user, ann_post_id($d['id'] ?? '')); og_reply(null);
    }
    og_fail('Unknown request.', 404);
} catch (Throwable $e) { og_error($e); }
