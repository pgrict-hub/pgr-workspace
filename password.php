<?php
declare(strict_types=1);
/* PGR-WORKSPACE v4.9.2 - My Profile: change your own HRMIS password (POST JSON: csrf, current, new, confirm). See app/password.php. */
ini_set('display_errors', '0');
require_once __DIR__.'/app/auth.php';
require_once __DIR__.'/app/password.php';
pw_handle();
