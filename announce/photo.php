<?php
declare(strict_types=1);
/*
 * ANNOUNCEMENT PHOTOS (v4.10.0)
 *   GET  photo.php?id=<photo id>   the photo (signed-in accounts; a draft only to its owner)
 *   POST photo.php                 raw JPEG / PNG / WebP body, header X-CSRF-Token: keeps it as a draft of the poster -> {id, w, h}
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/announce.php';
og_headers();
try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'POST') {
        og_json_endpoint();
        og_csrf(['csrf'=>(string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')]);
        $user = og_user(); og_release_session();
        $raw = (string)file_get_contents('php://input', false, null, 0, ANN_PHOTO_BYTES_MAX + 1);
        og_reply(ann_photo_upload($user, $raw), 'Photo added.');
    }
    if ($method !== 'GET') { header('Allow: GET, POST'); http_response_code(405); exit; }
    $user = og_user(); og_release_session();
    $id = (string)($_GET['id'] ?? '');
    if (!preg_match('/^[1-9][0-9]{0,9}$/', $id)) { http_response_code(404); exit; }
    $p = ann_photo_get($user, (int)$id);
    if ($p === null) { http_response_code(404); exit; }
    header('Cache-Control: private, no-store'); header("Content-Security-Policy: default-src 'none'; sandbox"); header('Content-Disposition: inline; filename="photo"');
    header('Content-Type: '.$p['mime']); header('Content-Length: '.strlen($p['bytes']));
    echo $p['bytes'];
} catch (Throwable $e) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') og_error($e);
    http_response_code($e instanceof OgError ? $e->status : 404); exit;
}
