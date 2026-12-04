<?php
declare(strict_types=1);
ini_set('display_errors','0');
require_once __DIR__.'/app/auth.php';
og_headers();
$ogPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'dashboard.php'));
try {
    $ogUser = og_user();
    if ($ogPage === 'mobile.php') { $_SESSION[og_sk('og_mobile')] = true; ogdev_remember($ogUser); }   // v3.29: the phone app stays signed in on this phone
    $ogCsrf = $_SESSION[og_sk('og_csrf')];
    og_release_session();
} catch (Throwable $error) {
    og_release_session();
    og_login_redirect($ogPage);
}
