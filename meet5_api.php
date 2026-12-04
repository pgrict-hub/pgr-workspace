<?php
declare(strict_types=1);
/* PGR-WORKSPACE v5.0.0 - Meetings JSON endpoint for signed-in employees (GET: my meetings; POST JSON: create, join, beat, leave, lobby, admit, deny, remove, mute, lock, cohost, end). See app/meet5.php. */
ini_set('display_errors', '0');
require_once __DIR__.'/app/meet5.php';
m5_handle();
