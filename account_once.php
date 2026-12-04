<?php
declare(strict_types=1);
/* PGR-WORKSPACE v4.11.0 - one-time account check after a password sign-in (GET: due?; POST JSON: save). See app/account_once.php. */
ini_set('display_errors', '0');
require_once __DIR__.'/app/auth.php';
require_once __DIR__.'/app/account_once.php';
ao_handle();
