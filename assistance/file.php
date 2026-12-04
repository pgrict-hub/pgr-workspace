<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/assistance.php';
og_headers();
try {
    $user = og_user();
    og_release_session();
    ar_installed();
    $roles = ar_roles($user);
    if (!$roles) og_fail('You have no access to Donations.', 403);
    $id = og_id($_GET['id'] ?? null);
    $a = og_one('SELECT Id,OriginalName,MimeType,SizeBytes,Sha256 FROM dbo.OGAR_Attachments WHERE Id=?', [$id]);
    if (!$a) og_fail('File not found.', 404);
    $bytes = ar_blob('SELECT Content FROM dbo.OGAR_Attachments WHERE Id=?', [$id]);
    if ($bytes === null || $bytes === '') og_fail('The file content is missing. Contact the administrator.', 404);
    if (!hash_equals($a['Sha256'], hash('sha256', $bytes))) og_fail('The stored file failed its integrity check. Contact the administrator.', 409);
    $inline = ($_GET['view'] ?? '') === '1';
    $ext = ['application/pdf'=>'pdf', 'image/png'=>'png', 'image/jpeg'=>'jpg'][$a['MimeType']] ?? 'bin';
    // No CSP sandbox: Chrome/Edge refuse to render PDFs inside a sandboxed document, and the letter preview needs it.
    // Only verified PDF/JPEG/PNG bytes are ever stored (checked on upload), served with nosniff.
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'");
    header('Content-Type: '.$a['MimeType']);
    header('Content-Disposition: '.($inline ? 'inline' : 'attachment').'; filename="letter-'.(int)$a['Id'].'.'.$ext.'"; filename*=UTF-8\'\''.rawurlencode($a['OriginalName']));
    header('Content-Length: '.strlen($bytes));
    header('Cache-Control: private, no-store');
    echo $bytes;
} catch (Throwable $error) {
    $status = $error instanceof OgError ? $error->status : 500;
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $error instanceof OgError ? $error->getMessage() : 'The file could not be opened.';
}
