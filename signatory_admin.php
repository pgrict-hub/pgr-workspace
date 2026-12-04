<?php
declare(strict_types=1);
/* PGR-WORKSPACE — Administration → Signatory Management (who has an e-signature image or a certificate; remove with a reason). Needs the Administration gate and its own management right. */
ini_set('display_errors', '0');
require_once __DIR__.'/app/signatures.php';
pgr_signatory_admin_handle();
