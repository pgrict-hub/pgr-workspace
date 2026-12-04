<?php
declare(strict_types=1);
/* A file attached to a booking (request letter, signed permit, OR scan). Staff only. */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/facilities.php';
require_once dirname(__DIR__).'/app/auth.php';
og_headers();
try {
    $user = og_user();
    og_release_session();
    fb_installed();
    $roles = fb_roles($user);
    $a = og_one('SELECT a.Id, a.OriginalName, a.MimeType, f.Location FROM dbo.OGFB_Attachments a JOIN dbo.OGFB_Requests r ON r.Id=a.RequestId
        JOIN dbo.OGFB_Facilities f ON f.Id=r.FacilityId WHERE a.Id=?', [og_id($_GET['id'] ?? null)]);
    if (!$a) og_fail('File not found.', 404);
    fb_require_see($roles, ['Location'=>$a['Location']]);
    $bytes = fb_blob('SELECT Content FROM dbo.OGFB_Attachments WHERE Id=?', [(int)$a['Id']]);
    if ($bytes === null || $bytes === '') og_fail('The file content is missing.', 404);
    $ext = ['application/pdf'=>'pdf', 'image/png'=>'png', 'image/jpeg'=>'jpg'][$a['MimeType']] ?? 'bin';
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'");
    header('Content-Type: '.$a['MimeType']);
    header('Content-Disposition: '.(($_GET['view'] ?? '') === '1' ? 'inline' : 'attachment').'; filename="booking-file-'.(int)$a['Id'].'.'.$ext.'"; filename*=UTF-8\'\''.rawurlencode($a['OriginalName']));
    header('Content-Length: '.strlen($bytes));
    header('Cache-Control: private, no-store');
    echo $bytes;
} catch (Throwable $error) {
    http_response_code($error instanceof OgError ? $error->status : 500);
    header('Content-Type: text/plain; charset=utf-8');
    echo $error instanceof OgError ? $error->getMessage() : 'The file could not be opened.';
}
