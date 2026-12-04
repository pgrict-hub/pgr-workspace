<?php
declare(strict_types=1);
/* PGR-WORKSPACE — Administration → Leave & Travel approvers (who holds HR Manager / PBO / Governor / Department Head). Needs the Administration gate and its own management right. */
ini_set('display_errors', '0');
require_once __DIR__.'/app/wf_api.php';
wf_admin_handle();
