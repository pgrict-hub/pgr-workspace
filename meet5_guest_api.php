<?php
declare(strict_types=1);
/* PGR-WORKSPACE v5.0.0 - Meetings JSON endpoint for guests without an account (POST JSON: info, knock, status, leave). Opens no Workspace session. See app/meet5.php. */
ini_set('display_errors', '0');
require_once __DIR__.'/app/meet5.php';
m5_guest_handle();
