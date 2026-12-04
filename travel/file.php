<?php
declare(strict_types=1);
/* PGR-WORKSPACE — one attachment or signature image of a Travel request: ?id=<file>[&dl=1]. Checked again on every download. */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/wf_api.php';
wf_file_handle('travel');
