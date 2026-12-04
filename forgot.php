<?php
declare(strict_types=1);
/* PGR-WORKSPACE v4.9.3 - Forgot password: sign in with a code sent to the HRMIS email (POST: csrf, action=send|verify|cancel). See app/forgot.php. */
ini_set('display_errors', '0');
require_once __DIR__.'/app/auth.php';
require_once __DIR__.'/app/pwa.php';
require_once __DIR__.'/app/forgot.php';
fp_handle();
