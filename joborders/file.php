<?php
declare(strict_types=1);
/* Job Orders — serves the signed PDF of an order (inline or download), a person's photo or ID scan. HRMIS sign-in required. */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/joborders.php';
require_once dirname(__DIR__).'/app/auth.php';
og_headers();
header('X-Robots-Tag: noindex, nofollow, noarchive');
try {
    og_session_start();
    $user = og_user();
    og_release_session();
    jo_install();
    $roles = jo_roles($user);
    if (!$roles) og_fail('You have no Job Orders role.', 403);
    $kind = (string)($_GET['kind'] ?? 'pdf');
    $id = og_id($_GET['id'] ?? null);
    if ($kind === 'pdf') {
        $o = jo_order($id);
        $bytes = jo_blob('SELECT Pdf FROM dbo.OGJO_Orders WHERE Id=?', [$id]);
        if ($bytes === null || $bytes === '') { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'No document yet for this order.'; exit; }
        $name = 'JO-'.preg_replace('/[^0-9A-Za-z-]/', '', (string)($o['ControlNo'] ?: $o['TempNo'])).'-'.preg_replace('/[^A-Za-z0-9]+/', '_', (string)$o['FullName']).'.pdf';
        header('Content-Type: application/pdf');
        header('Content-Disposition: '.(($_GET['view'] ?? '') === '1' ? 'inline' : 'attachment').'; filename="'.$name.'"');
        header('Content-Length: '.strlen($bytes)); header('Cache-Control: private, no-store');
        echo $bytes; exit;
    }
    if ($kind === 'photo' || $kind === 'idscan') {
        $p = og_one('SELECT PhotoType, IdScanType, IdScanName FROM dbo.OGJO_Persons WHERE Id=?', [$id]);
        if (!$p) og_fail('Person not found.', 404);
        $bytes = jo_blob($kind === 'photo' ? 'SELECT Photo FROM dbo.OGJO_Persons WHERE Id=?' : 'SELECT IdScan FROM dbo.OGJO_Persons WHERE Id=?', [$id]);
        if ($bytes === null || $bytes === '') { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'No file.'; exit; }
        $type = (string)($kind === 'photo' ? $p['PhotoType'] : $p['IdScanType']) ?: 'application/octet-stream';
        header('Content-Type: '.$type); header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="'.($kind === 'photo' ? 'photo-'.$id : preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($p['IdScanName'] ?: 'id-'.$id))).'"');
        header('Content-Length: '.strlen($bytes)); header('Cache-Control: private, no-store');
        echo $bytes; exit;
    }
    og_fail('Unknown file.', 400);
} catch (Throwable $e) {
    http_response_code($e instanceof OgError ? $e->status : 500);
    header('Content-Type: text/plain; charset=utf-8');
    echo $e instanceof OgError ? $e->getMessage() : 'The file could not be served.';
}
