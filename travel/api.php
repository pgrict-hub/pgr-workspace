<?php
declare(strict_types=1);
/* PGR-WORKSPACE — Travel Request API. All behaviour is in app/wf_api.php (shared with the other request kind). */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/wf_api.php';
wf_api_handle('travel');
