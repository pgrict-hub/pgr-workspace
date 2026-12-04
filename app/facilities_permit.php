<?php
declare(strict_types=1);
/*
 * The office's "Permit for the Use of …" form, filled in by the system for any facility.
 * Letter paper, two copies per page, printed in triplicate: Requesting Entity · Governor's Office · Facility Personnel.
 * Used by facilities/permit.php (staff) and book/slip.php (requester, from the emailed link).
 */
require_once __DIR__.'/facilities.php';
require_once dirname(__DIR__).'/vendor/autoload_qr.php';

function fb_permit_dates(array $r): array {
    $a = new DateTimeImmutable((string)$r['StartAt'], fb_tz()); $b = new DateTimeImmutable((string)$r['EndAt'], fb_tz());
    if ($a->format('Y-m-d') === $b->format('Y-m-d')) return [$a->format('F j, Y (l)'), $a->format('g:i A').' – '.$b->format('g:i A')];
    $date = $a->format('Y-m') === $b->format('Y-m') ? $a->format('F j').'–'.$b->format('j, Y') : ($a->format('Y') === $b->format('Y') ? $a->format('M j').' – '.$b->format('M j, Y') : $a->format('M j, Y').' – '.$b->format('M j, Y'));
    return [$date, $a->format('g:i A').' ('.$a->format('M j').') – '.$b->format('g:i A').' ('.$b->format('M j').')'];
}

/** Prints the whole page and exits. $back = link for the toolbar ("" for none). */
function fb_permit_render(array $r, string $back = ''): never {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $s = fb_settings();
    $status = (string)$r['Status'];
    $gov = (int)$r['IsGovernment'] === 1;
    // Payment first: staff endorse (schedule available + amount) → the requester pays → the EA approves (APPROVED).
    $approved = in_array($status, ['awaiting_payment', 'paid', 'confirmed'], true);   // schedule checked and available
    $final = $status === 'confirmed';                                                // approved by the EA
    $paid = in_array($status, ['paid', 'confirmed'], true) && (string)$r['OrNo'] !== '';
    [$date, $time] = fb_permit_dates($r);
    $applied = (new DateTimeImmutable((string)$r['CreatedAt'], new DateTimeZone('UTC')))->setTimezone(fb_tz())->format('M j, Y');
    $checkedAt = $gov ? ($r['DecidedAt'] ?? null) : ($r['EndorsedAt'] ?? ($r['DecidedAt'] ?? null));
    $checked = $approved && $checkedAt ? (new DateTimeImmutable((string)$checkedAt, new DateTimeZone('UTC')))->setTimezone(fb_tz())->format('M j, Y') : '';
    $approvedOn = $final && $r['DecidedAt'] ? (new DateTimeImmutable((string)$r['DecidedAt'], new DateTimeZone('UTC')))->setTimezone(fb_tz())->format('M j, Y') : '';
    $paidAmount = (int)($r['PaidCents'] ?? 0) > 0 ? (int)$r['PaidCents'] : (int)$r['AmountCents'];
    $orDate = $r['OrDate'] ? (new DateTimeImmutable((string)$r['OrDate']))->format('M j, Y') : '';
    $no = (string)$r['TrackingNo'];
    $qr = '';
    if ($no !== '') {
        $qr = (new chillerlan\QRCode\QRCode(new chillerlan\QRCode\QROptions(['outputType'=>chillerlan\QRCode\QRCode::OUTPUT_MARKUP_SVG, 'eccLevel'=>chillerlan\QRCode\QRCode::ECC_M,
            'outputBase64'=>false, 'addQuietzone'=>false, 'svgUseFillAttributes'=>true])))->render($no);
        $qr = preg_replace('/^<\?xml[^>]*>\s*/', '', $qr);
    }
    $box = fn(bool $on) => '<span class="box">'.($on ? '✓' : '').'</span>';
    // What this sheet is, in one line above the form
    if ($status === 'paid') $banner = ['draft', 'PAID — FOR APPROVAL', 'Paid '.fb_peso($paidAmount).' · OR No. '.$r['OrNo'].'. Not valid as a permit until approved by the Office of the Governor.'];
    elseif ($status === 'awaiting_payment') $banner = ['pay', 'BOOKING SLIP — ENDORSED FOR PAYMENT', 'Pay '.fb_peso((int)$r['AmountCents']).' at the '.$s['pay_where'].' on or before '.fb_fmt_local($r['PayDueAt']).'. Not yet approved: after payment, the Office of the Governor approves the use. Unpaid bookings are released.'];
    elseif ($status === 'confirmed') $banner = ['ok', 'APPROVED', ($gov ? 'Government function — no payment required.' : 'Paid '.fb_peso($paidAmount).' · OR No. '.$r['OrNo'].($orDate ? ' · '.$orDate : '')).($approvedOn ? ' · approved '.$approvedOn : '')];
    elseif ($status === 'new') $banner = ['draft', 'FOR REVIEW — NOT YET APPROVED', 'This copy is for checking only.'];
    else $banner = ['void', 'NOT VALID — '.mb_strtoupper(FB_STATUS[$status] ?? $status), ''];
    $title = 'PERMIT FOR THE USE OF '.mb_strtoupper((string)$r['FacilityName']);
    $copies = ['Requesting Entity', 'Governor\'s Office', 'Facility Personnel'];
    $act = (string)$r['ActivityType'];
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; script-src 'unsafe-inline'; frame-ancestors 'self'");
    ?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title><?=$e($no ?: 'Permit')?> · <?=$e($r['FacilityName'])?></title>
<style>
@page { size: 8.5in 11in; margin: 0; }
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font: 9.5pt/1.3 Arial, Helvetica, sans-serif; color: #111; background: #e9ecef; }
.toolbar { position: sticky; top: 0; z-index: 2; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding: 10px 20px; background: #fff;
  border-bottom: 1px solid #e5e5e3; font: 14px/1.4 ui-sans-serif, -apple-system, "Segoe UI", sans-serif; }
.toolbar .btns { display: flex; gap: 8px; }
.toolbar a, .toolbar button { display: inline-flex; align-items: center; padding: 8px 14px; border: 1px solid #dcdcd9; border-radius: 6px; background: #fff; color: #37352f; font: inherit; font-weight: 600; cursor: pointer; min-height: 40px; text-decoration: none; }
.toolbar button.primary { background: #1a5fb4; border-color: #1a5fb4; color: #fff; }
.sheet { width: 8.5in; height: 11in; margin: 20px auto; background: #fff; box-shadow: 0 8px 24px rgba(0,0,0,.08); display: grid; grid-template-rows: 1fr 1fr; }
.copy { padding: .32in .45in .2in; border-bottom: 1px dashed #bbb; overflow: hidden; }
.copy:last-child { border-bottom: 0; }
.p-head { display: grid; grid-template-columns: .72in 1fr 1in; align-items: center; gap: 8px; }
.p-head img { width: .68in; height: .68in; object-fit: contain; }
.p-head .t div:first-child { font-size: 8.5pt; }
.p-head .lgu { font-weight: 700; font-size: 10pt; }
.p-head .og { font-weight: 700; font-size: 13pt; letter-spacing: .3px; }
.qr { text-align: center; }
.qr svg { width: .7in; height: .7in; display: block; margin: 0 auto 2px; }
.qr div { font: 700 7pt ui-monospace, Consolas, monospace; }
.banner { margin: 6px 0 0; padding: 3px 8px; border: 1.5px solid #111; font-size: 8pt; display: flex; gap: 8px; align-items: baseline; }
.banner b { white-space: nowrap; }
.banner.draft, .banner.void { border-style: dashed; color: #6e1d14; border-color: #c4402f; }
.p-title { text-align: center; font-weight: 700; font-size: 13pt; margin: 6px 0 5px; letter-spacing: .2px; }
.pt { width: 100%; border-collapse: collapse; table-layout: fixed; }
.pt td { border: 1px solid #222; padding: 3px 6px; vertical-align: top; overflow-wrap: anywhere; }
.pt .k { font-weight: 700; }
.pt .dark { background: #222; color: #fff; font-weight: 700; padding: 2px 6px; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.pt .grey { background: #d9d9d9; font-weight: 700; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.pt small { font-size: 7.5pt; font-weight: 400; }
.box { display: inline-block; width: 10px; height: 10px; border: 1px solid #111; margin-right: 3px; vertical-align: -1px; text-align: center; line-height: 9px; font-size: 9px; font-weight: 700; }
.acts { display: grid; grid-template-columns: 1fr 1fr; gap: 2px 8px; font-style: italic; }
.fill { font-weight: 400; }
.sig { text-align: center; vertical-align: bottom !important; }
.sig .who { font-weight: 700; font-size: 8.5pt; margin-top: 2px; }
.sig .pos { font-size: 7.5pt; }
.copies { font-size: 8pt; margin-top: 4px; }
.small { font-size: 8pt; }
@media print { body { background: #fff; } .toolbar { display: none; } .sheet { margin: 0; box-shadow: none; page-break-after: always; } .sheet:last-child { page-break-after: auto; } }
@media screen and (max-width: 8.8in) { .sheet { zoom: .5; } }
</style></head><body>
<div class="toolbar"><div><strong><?=$e($title)?></strong><div style="font-size:12.5px;color:#6b6a66">Prints in triplicate on letter paper (two copies per sheet).</div></div>
  <div class="btns"><?php if ($back !== ''): ?><a href="<?=$e($back)?>">Back</a><?php endif; ?><button class="primary" onclick="window.print()">Print</button></div></div>
<?php foreach (array_chunk($copies, 2) as $pair): ?>
<div class="sheet">
<?php foreach ($pair as $copy): ?>
  <div class="copy">
    <div class="p-head"><img src="../assets/logo.png" alt=""><div class="t"><div>Republic of the Philippines</div><div class="lgu">PROVINCIAL GOVERNMENT OF ROMBLON</div><div class="og">OFFICE OF THE GOVERNOR</div></div>
      <div class="qr"><?php if ($qr !== ''): ?><?=$qr?><div><?=$e($no)?></div><?php endif; ?></div></div>
    <div class="banner <?=$banner[0]?>"><b><?=$e($banner[1])?></b><span><?=$e($banner[2])?></span></div>
    <div class="p-title"><?=$e($title)?></div>
    <table class="pt">
      <colgroup><col style="width:30%"><col style="width:22%"><col style="width:17%"><col style="width:31%"></colgroup>
      <tr><td colspan="3"><span class="k">PERMIT FOR:</span> <?=$box(true)?>Use of <?=$e($r['FacilityName'])?> <small>(<?=$e(FB_LOCATIONS[$r['Location']] ?? '')?>)</small></td><td><span class="k">Application Date:</span> <span class="fill"><?=$e($applied)?></span></td></tr>
      <tr><td colspan="4"><span class="k">Name of Event:</span> <span class="fill"><?=$e($r['EventName'])?></span></td></tr>
      <tr><td colspan="4"><span class="k">Name of Organization:</span> <span class="fill"><?=$e($r['Organization'])?></span></td></tr>
      <tr><td colspan="2"><span class="k">Date Requested:</span> <span class="fill"><?=$e($date)?></span></td><td colspan="2"><span class="k">Time:</span> <span class="fill"><?=$e($time)?></span></td></tr>
      <tr><td colspan="2" class="grey">Type of Activity</td><td class="k">Size of Gathering:</td><td><?=$r['Attendees'] !== null ? $e(number_format((int)$r['Attendees'])) : ''?></td></tr>
      <tr><td colspan="2" rowspan="2"><div class="acts">
          <span><?=$box($act==='civic')?>General/Civic Organization</span><span><?=$box($act==='religious')?>Religious Activity</span>
          <span><?=$box($act==='lgu')?>Local Government Function</span><span><?=$box($act==='sports')?>Sports Activity</span>
          <span><?=$box($act==='national')?>National Government Function</span></div></td>
        <td colspan="2"><span class="k">Requested by:</span> <span class="fill"><?=$e($r['RequestedBy'])?></span></td></tr>
      <tr><td colspan="2"><span class="k">Contact Number:</span> <span class="fill"><?=$e($r['ContactNo'])?></span></td></tr>
      <tr><td colspan="4" class="dark">FOR PGR USE</td></tr>
      <tr><td><span class="k">Requested schedule available?</span><br><?=$box($approved)?>YES &nbsp;<?=$box(in_array($status, ['declined'], true))?>NO</td>
        <td colspan="2"><span class="k">Endorsement For Payment</span><br><?=$box($approved && !$gov)?>YES <?=($approved && !$gov) ? '<span class="fill">'.$e(fb_peso((int)$r['AmountCents'])).'</span>' : ''?> &nbsp;<?=$box($approved && $gov)?>NO<?=($approved && $gov) ? ' <small>(government function)</small>' : ''?></td>
        <td rowspan="2" class="sig"><div class="k" style="text-align:left">APPROVED:</div><div style="height:22px;font-size:7.5pt;text-align:left"><?=$final ? '<span class="box">✓</span>'.$e($approvedOn) : ''?></div><div class="who"><?=$e(mb_strtoupper($s['approver_name']))?></div><div class="pos"><?=$e($s['approver_title'])?></div></td></tr>
      <tr><td><span class="k">Checked by</span> <small>(Governor's Office)</small>:<br><span class="fill"><?=$e($approved ? (string)($r['CheckedByName'] ?? '') : '')?></span><?=$checked ? ' <small>· '.$e($checked).'</small>' : ''?></td>
        <td colspan="2"><span class="k">Payment Received</span> <small>(Treasurer's Office)</small>:<br><?php if ($paid): ?><span class="fill">OR No. <?=$e($r['OrNo'])?><?=$orDate ? ' · '.$e($orDate) : ''?> · <?=$e(fb_peso($paidAmount))?></span><?php elseif ($gov): ?><small>Not applicable</small><?php else: ?>OR No. ____________ Date ________<?php endif; ?></td></tr>
    </table>
    <div class="copies">Please print this form in triplicate copy. <?php foreach ($copies as $c): ?><?=$box($c === $copy)?><?=$e($c)?> &nbsp;<?php endforeach; ?></div>
  </div>
<?php endforeach; ?>
</div>
<?php endforeach; ?>
</body></html>
<?php
    exit;
}
