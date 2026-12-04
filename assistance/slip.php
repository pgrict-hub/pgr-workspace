<?php
declare(strict_types=1);
/*
 * Printable DMTS tracking slip (A6, on the top-left quarter of an A4 sheet — same size and content as DMTS's own slip).
 * The QR code holds the tracking number itself, exactly like DMTS slips, so DMTS scanners can receive / transmit it.
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/assistance.php';
require_once dirname(__DIR__).'/vendor/autoload_qr.php';
use chillerlan\QRCode\{QRCode, QROptions};
og_headers();
try {
    $user = og_user();
    og_release_session();
    ar_installed();
    ar_roles($user);
    $r = ar_request(og_id($_GET['id'] ?? null));
    if ($r['DmtsTrackingNo'] === '') og_fail('This request has no DMTS tracking code yet. Use "Issue tracking code" first.', 409);
    $qr = (new QRCode(new QROptions(['outputType'=>QRCode::OUTPUT_MARKUP_SVG, 'eccLevel'=>QRCode::ECC_M, 'outputBase64'=>false, 'addQuietzone'=>false, 'svgUseFillAttributes'=>true])))
        ->render($r['DmtsTrackingNo']);
    $qr = preg_replace('/^<\?xml[^>]*>\s*/', '', $qr);   // inline SVG: drop the XML declaration
    ar_audit(ar_actor($user), (int)$r['Id'], 'printed', 'Printed the DMTS tracking slip '.$r['DmtsTrackingNo'].' for '.$r['ReferenceNo']);
} catch (Throwable $error) {
    http_response_code($error instanceof OgError ? $error->status : 500);
    header('Content-Type: text/plain; charset=utf-8');
    echo $error instanceof OgError ? $error->getMessage() : 'The tracking slip could not be prepared.';
    exit;
}
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$issued = $r['DmtsIssuedAt'] ? (new DateTimeImmutable((string)$r['DmtsIssuedAt'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Manila')) : ar_manila_today();
$type = $r['AssistanceType'] === 'in_kind' ? 'Donation — in-kind assistance' : 'Donation — financial assistance';
$purpose = ar_dmts_purpose($r);   // same full DV sentence as the DMTS description
$inKind = $r['AssistanceType'] === 'in_kind';   // in-kind: no payee — the slip shows the requesting party instead
$payee = $inKind ? $r['Applicant'] : (trim((string)($r['Payee'] ?? '')) !== '' ? $r['Payee'] : $r['Applicant']);
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow">
<title><?=$e($r['DmtsTrackingNo'])?> · Tracking slip</title>
<style>
@page { size: A4; margin: 0; }
* { box-sizing: border-box; margin: 0; padding: 0; }
:root { --teal: #1a5fb4; --teal2: #4f8ad6; --ink: #1e293b; }
body { font: 10pt/1.35 Arial, "Helvetica Neue", Helvetica, sans-serif; color: var(--ink); background: #e9ecef; }
.toolbar { position: sticky; top: 0; display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 10px 20px; background: #fff; border-bottom: 1px solid #e5e5e3;
  font: 14px/1.4 ui-sans-serif, -apple-system, "Segoe UI", sans-serif; }
.toolbar button { padding: 8px 14px; border: 0; border-radius: 6px; background: var(--teal); color: #fff; font: inherit; font-weight: 600; cursor: pointer; min-height: 40px; }
.sheet { width: 210mm; height: 297mm; margin: 20px auto; background: #fff; position: relative; box-shadow: 0 8px 24px rgba(0,0,0,.08); }
.slip { position: absolute; left: 0; top: 0; width: 105mm; height: 148.5mm; padding: 9mm 9mm 8mm 11mm; display: flex; flex-direction: column;
  border-right: 1px dashed var(--teal2); border-bottom: 1px dashed var(--teal2); background: linear-gradient(135deg, #fff 0%, #f0f9f8 100%); overflow: hidden; }
.slip::before { content: ''; position: absolute; left: 0; top: 0; bottom: 0; width: 2.2mm; background: linear-gradient(to bottom, var(--teal), var(--teal2)); }
.head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 4mm; }
.brand { display: flex; align-items: center; gap: 2.5mm; }
.brand img { height: 11mm; width: auto; }
.brand div { font-size: 7pt; font-weight: 800; color: var(--teal); text-transform: uppercase; line-height: 1.15; }
.slogan { height: 12mm; width: auto; }
.code { background: #fff; border: 2px solid var(--teal2); border-radius: 3mm; text-align: center; padding: 2.5mm 2mm; margin-bottom: 4mm; }
.code .k { font-size: 6.5pt; letter-spacing: .6px; text-transform: uppercase; color: #64748b; font-weight: 700; }
.code .v { font-size: 17pt; font-weight: 800; letter-spacing: .5px; color: var(--teal); font-variant-numeric: tabular-nums; white-space: nowrap; }
.k { font-size: 6.5pt; text-transform: uppercase; letter-spacing: .5px; color: #64748b; font-weight: 700; }
.v { font-size: 9pt; font-weight: 700; margin-bottom: 2.5mm; overflow-wrap: anywhere; }
.purpose { font-size: 8pt; font-weight: 600; max-height: 26mm; overflow: hidden; }
.grow { flex: 1; }
.foot { display: flex; justify-content: space-between; align-items: flex-end; gap: 3mm; border-top: 1px solid #d7ebe8; padding-top: 3mm; }
.foot .when { font-size: 7.5pt; line-height: 1.5; }
.qr { width: 27mm; height: 27mm; background: #fff; padding: 1.2mm; border-radius: 1.5mm; }
.qr svg { width: 100%; height: 100%; display: block; }
.ref { font-size: 6.5pt; color: #64748b; margin-top: 1mm; }
@media print {
  body { background: #fff; } .toolbar { display: none; }
  .sheet { margin: 0; box-shadow: none; }
  * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
}
</style></head><body>
<div class="toolbar"><div><strong><?=$e($r['DmtsTrackingNo'])?></strong> · <?=$e($r['Applicant'])?> · A6 slip on the top-left of an A4 sheet — cut along the dashed line.</div><button type="button" onclick="window.print()">Print tracking slip</button></div>
<div class="sheet"><div class="slip">
  <div class="head">
    <div class="brand"><img src="../assets/logo.png" alt="Seal of the Province of Romblon"><div>Provincial Government<br>of Romblon</div></div>
    <img class="slogan" src="../assets/serbisyo.png" alt="" onerror="this.style.display='none'">
  </div>
  <div class="code"><div class="k">Tracking Number</div><div class="v"><?=$e($r['DmtsTrackingNo'])?></div></div>
  <div class="k">Transaction Type</div><div class="v" style="color:var(--teal)"><?=$e($type)?></div>
  <div class="k"><?=$inKind ? 'Requesting Party' : 'Payee / Recipient'?></div><div class="v"><?=$e($payee)?> <span style="font-weight:400">· <?=$e($r['Municipality'])?></span></div>
  <div class="k">Purpose</div><div class="v purpose"><?=nl2br($e($purpose))?></div>
  <div class="grow"></div>
  <div class="k">Prepared By</div><div class="v" style="margin-bottom:0"><?=$e($r['DmtsIssuedBy'] !== '' ? $r['DmtsIssuedBy'] : $user['full_name'])?></div>
  <div class="ref" style="margin-bottom:3mm">Office of the Governor · <?=$e($r['ReferenceNo'])?></div>
  <div class="foot">
    <div class="when"><strong>Issued:</strong> <?=$e($issued->format('M d, Y'))?><br><strong>Time:</strong> <?=$e($issued->format('h:i A'))?></div>
    <div class="qr"><?=$qr?></div>
  </div>
</div></div>
</body></html>
