<?php
declare(strict_types=1);
/*
 * Profile pictures.  GET photo.php?u=<user id>[&v=<version>][&s=l]  — the photo (signed-in PGR-WORKSPACE users only):
 *                        the picture the person added here, otherwise their HRMIS picture (taken from the HRMIS login result at their
 *                        last sign-in; s=l = the larger one)
 *                    POST photo.php?action=save  (raw JPEG body)  — my photo   ·   POST photo.php?action=remove — remove mine
 */
ini_set('display_errors', '0');
require_once __DIR__.'/app/auth.php';
require_once __DIR__.'/app/photos.php';
og_headers();
try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'POST') {
        og_json_endpoint();
        og_csrf(['csrf'=>(string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')]);
        $user = og_user(); og_release_session();
        $action = (string)($_GET['action'] ?? 'save');
        if ($action === 'remove') { ogp_remove((int)$user['id']); og_reply(['version'=>ogp_mine((int)$user['id'])['version']], 'Profile picture removed.'); }
        if ($action !== 'save') og_fail('Unknown action.', 400);
        $raw = (string)file_get_contents('php://input', false, null, 0, OGP_MAX_BYTES + 1);
        og_reply(['version'=>ogp_save((int)$user['id'], $raw)], 'Profile picture saved.');
    }
    og_user(); og_release_session();
    $id = (int)($_GET['u'] ?? 0);
    $large = ($_GET['s'] ?? '') === 'l';
    $bytes = null; $mime = 'image/jpeg';
    $own = $id > 0 ? og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.OG_UserPhotos', N'U') IS NULL THEN 0 ELSE 1 END AS t") : null;
    if ($own && (int)$own['t'] && og_one('SELECT 1 AS x FROM dbo.OG_UserPhotos WHERE UserId=?', [$id])) {
        $st = og_query('SELECT Photo FROM dbo.OG_UserPhotos WHERE UserId=?', [$id]);
        if (sqlsrv_fetch($st) === true) $bytes = (string)sqlsrv_get_field($st, 0, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY));
        sqlsrv_free_stmt($st);
    } elseif ($id > 0 && ($h = pgrh_picture($id, $large))) { $bytes = $h['bytes']; $mime = $h['mime']; }
    if ($bytes === null || $bytes === '') { http_response_code(404); exit; }
    // v3.29: personal data is never stored on the device (PWA rule) — og_headers() already sent no-store; keep it.
    header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header("Content-Security-Policy: default-src 'none'"); header('Content-Disposition: inline; filename="photo"');
    header('Content-Type: '.$mime); header('Content-Length: '.strlen($bytes));
    echo $bytes;
} catch (Throwable $e) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') og_error($e);
    http_response_code($e instanceof OgError ? $e->status : 404); exit;
}
