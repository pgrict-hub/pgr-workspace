<?php
declare(strict_types=1);
/* PGR-WORKSPACE v4.9.0 - the emailed sign-in code (POST: csrf, action=send|verify|cancel, code, next). See app/otp.php. */
ini_set('display_errors', '0');
require_once __DIR__.'/app/auth.php';
require_once __DIR__.'/app/pwa.php';
otp_handle();
