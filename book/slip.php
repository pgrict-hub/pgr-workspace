<?php
declare(strict_types=1);
/*
 * PGR Facilities Booking System — v3.77: the public can no longer open or print the booking slip / permit.
 * The slip and the permit (with its QR code) are issued by the Office of the Governor and the Provincial Treasurer's Office.
 * Old emailed links land here and see only this notice. Staff print the forms from inside OG (facilities/ and app/facilities_permit.php).
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/core.php';
og_headers();
http_response_code(410);
header('Content-Type: text/html; charset=utf-8');
$no = preg_match('/^[A-Za-z0-9-]{1,40}$/D', (string)($_GET['no'] ?? '')) ? (string)$_GET['no'] : '';
$k = preg_match('/^[a-f0-9]{16,64}$/D', (string)($_GET['k'] ?? '')) ? (string)$_GET['k'] : '';
$back = './'.($no !== '' && $k !== '' ? '#track/'.rawurlencode($no).'/'.$k : '');
echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Booking details</title>'
    .'<body style="font:15px/1.5 system-ui,sans-serif;color:#37352f;background:#f7f7f5;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px">'
    .'<div style="max-width:460px;background:#fff;border:1px solid #e9e9e7;border-radius:10px;padding:22px"><b>PGR Facilities Booking System</b>'
    .'<p style="margin:10px 0 16px">The booking slip and permit are no longer printed online. Please check the details and the status of your request on the tracking page, and claim your slip or permit from the Office of the Governor.</p>'
    .'<a href="'.htmlspecialchars($back, ENT_QUOTES, 'UTF-8').'" style="color:#1a5fb4;font-weight:600">View my request</a></div></body>';
