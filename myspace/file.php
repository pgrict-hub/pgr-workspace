<?php
declare(strict_types=1);
/* PGR-WORKSPACE — the signed-in person's own e-signature image: ?id=<file>. Checked again on every request. */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/signatures.php';
pgr_myspace_file_handle();
