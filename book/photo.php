<?php
declare(strict_types=1);
/* Facility photo for the booking page and PGR-WORKSPACE (?id=…&v=…). Photos are public. */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/facilities.php';
try {
    $f = og_one('SELECT Id, PhotoMime FROM dbo.OGFB_Facilities WHERE Id=? AND Photo IS NOT NULL', [og_id($_GET['id'] ?? null)]);
    if (!$f) og_fail('No photo.', 404);
    $bytes = fb_blob('SELECT Photo FROM dbo.OGFB_Facilities WHERE Id=?', [(int)$f['Id']]);
    if (!$bytes) og_fail('No photo.', 404);
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: '.(in_array($f['PhotoMime'], ['image/jpeg', 'image/png'], true) ? $f['PhotoMime'] : 'application/octet-stream'));
    header('Content-Length: '.strlen($bytes));
    header('Cache-Control: public, max-age='.(isset($_GET['v']) ? '604800' : '300'));
    echo $bytes;
} catch (Throwable $error) {
    http_response_code($error instanceof OgError ? $error->status : 500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'No photo.';
}
