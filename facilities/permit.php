<?php
declare(strict_types=1);
/* Staff print of the permit / approved booking slip (triplicate). */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/facilities_permit.php';
require_once dirname(__DIR__).'/app/auth.php';
og_headers();
try {
    $user = og_user();
    og_release_session();
    fb_installed();
    $roles = fb_roles($user);
    $r = fb_request(og_id($_GET['id'] ?? null));
    fb_require_see($roles, ['Location'=>$r['Location']]);
    if ($r['Kind'] !== 'request') og_fail('Blocked schedules have no permit.', 409);
    fb_audit((int)$r['Id'], ['id'=>(string)$user['id'], 'name'=>(string)$user['full_name']], 'printed', 'Opened the permit for printing');
} catch (Throwable $error) {
    http_response_code($error instanceof OgError ? $error->status : 500);
    header('Content-Type: text/plain; charset=utf-8');
    echo $error instanceof OgError ? $error->getMessage() : 'The permit could not be prepared.';
    exit;
}
fb_permit_render($r);
