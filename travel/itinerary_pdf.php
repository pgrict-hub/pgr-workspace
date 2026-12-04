<?php
declare(strict_types=1);
/* PGR-WORKSPACE v4.8.2 — the Itinerary of Travel signed with the person's P12 certificate (POST: csrf, id, password). See app/wf_itin_pdf.php. */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/wf_api.php';
require_once dirname(__DIR__).'/app/wf_itin_pdf.php';
wf_itin_pdf_handle();
