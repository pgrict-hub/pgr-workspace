<?php
declare(strict_types=1);
/* PGR-WORKSPACE — printable Travel request: ?id=<request>[&doc=request|order][&instructions=1]. Only people who may read the request; every print is audited; nothing prints by itself. */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/wf_api.php';
wf_print_handle('travel');
