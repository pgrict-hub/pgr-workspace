<?php
/* DISBURSEMENT VOUCHER — the Office's own layout (Appendix 31), kept as designed; only the font is unified. */
$o = $fv['DV'];
$dmtsNo = (string)($r['DmtsTrackingNo'] ?? '');   // only the DMTS tracking no. is printed on the form
$name = fn($k) => ($s[$k] === '' || str_starts_with($s[$k], '[')) ? '' : $s[$k];
?>
<div class="f-dv">
<div class="f-code">Appendix 31</div>
<table class="f-grid dv">
  <colgroup><col style="width:39%"><col style="width:7.5%"><col style="width:23.5%"><col style="width:30%"></colgroup>
  <!-- header: seal + title, with Fund / DV No. / Date at the right -->
  <tr>
    <td colspan="3" class="dv-head">
      <img class="dv-seal" src="../assets/logo.png" alt="Seal of the Province of Romblon">
      <div class="dv-title">DISBURSEMENT VOUCHER</div>
      <div class="dv-lgu">PROVINCIAL GOVERNMENT OF ROMBLON</div>
      <div class="dv-lgu-label">LGU</div>
    </td>
    <td class="f-top dv-meta">
      <div><b>Fund:</b> <?=$e($s['fund'])?></div>
      <div><b>DV No.:</b> <?=$voucher && $voucher['VoucherNo'] !== '' ? $e($voucher['VoucherNo']) : ''?></div>
      <div><b>Date:</b></div>
    </td>
  </tr>
  <tr><td colspan="4" class="dv-gap"></td></tr>
  <tr>
    <td colspan="3" class="dv-lbl">Payee: <strong><?=$e($o['payee'])?></strong></td>
    <td class="dv-meta"><div>ID No./TIN:</div><div>CAFOA No.:</div></td>
  </tr>
  <tr>
    <td colspan="3" class="dv-lbl">Address: <?=$e($o['address'])?></td>
    <td class="dv-meta"><div>Responsibility Center: <?=$e($s['responsibility_center'])?></div></td>
  </tr>
  <tr class="f-colhead"><th colspan="3">Particulars</th><th>Amount</th></tr>
  <tr class="dv-body">
    <td colspan="3" class="f-top">
      <?=$e($o['prefix'])?> <?=$e($o['particulars'])?>
      <?php if ($dmtsNo !== ''): ?><div class="f-ref">Tracking No. <?=$e($dmtsNo)?></div><?php endif; ?>
    </td>
    <td class="f-top num"><?=$peso($amount)?></td>
  </tr>
  <tr><td colspan="3" class="right strong">Amount Due &nbsp; ₱</td><td class="num strong"><?=$peso($amount)?></td></tr>

  <!-- A B C certifications -->
  <tr class="dv-cert">
    <td class="f-top"><div class="f-certhead">Certified:</div><div class="dv-certline"><span class="f-box">A</span><p>Expenses/Cash Advances necessary, valid, proper, lawful and incurred under my direct supervision.</p></div></td>
    <td colspan="2" class="f-top"><div class="f-certhead">Certified:</div><div class="dv-certline"><span class="f-box">B</span><p>Completeness and propriety of supporting documents/previous cash advance liquidated/existence of funds held in trust.</p></div></td>
    <td class="f-top"><div class="f-certhead">Certified:</div><div class="dv-certline"><span class="f-box">C</span><p>Funds available for the purpose.</p></div></td>
  </tr>
  <tr class="f-signrow">
    <td><div class="f-signame"><?=$e($name('governor_name'))?></div><div class="f-sigline2">Signature Over Printed Name/Position</div><div class="f-caption"><?=$e($s['governor_title'])?></div></td>
    <td colspan="2"><div class="f-signame"><?=$e($name('accountant_name'))?></div><div class="f-sigline2">Signature Over Printed Name/Position</div><div class="f-caption">Head of Accounting Department/Office</div></td>
    <td><div class="f-signame"><?=$e($name('treasurer_name'))?></div><div class="f-sigline2">Signature Over Printed Name/Position</div><div class="f-caption">Head of Treasury Department/Office</div></td>
  </tr>

  <!-- D approval · arrow · payment · E received -->
  <tr class="dv-pay">
    <td class="f-top"><div class="f-certhead">Approved For Payment:</div><div class="dv-approve"><span class="f-box">D</span><span>₱</span><span class="dv-fill"><?=$peso($amount)?></span></div></td>
    <td class="dv-arrow-cell" rowspan="2"><span class="dv-arrow" aria-hidden="true"></span></td>
    <td class="f-top dv-payment" rowspan="2">
      <div class="f-certhead">Payment:</div>
      <div><span>Check No.</span><i></i></div><div><span>Bank Name</span><i></i></div><div><span>Date</span><i></i></div>
    </td>
    <td class="f-top"><div class="f-certhead">Received Payment:</div><span class="f-box">E</span></td>
  </tr>
  <tr class="f-signrow">
    <td><div class="f-signame"><?=$e($name('governor_name'))?></div><div class="f-sigline2">Signature Over Printed Name/Position</div><div class="f-caption">Local Chief Executive</div></td>
    <td><div class="f-signame">&nbsp;</div><div class="f-sigline2">Signature Over Printed Name/Position</div><div class="dv-date">Date: <i></i></div></td>
  </tr>
</table>

<!-- F accounting entries -->
<table class="f-grid">
  <colgroup><col style="width:43%"><col style="width:17%"><col style="width:20%"><col style="width:20%"></colgroup>
  <tr><td colspan="4"><div class="f-certhead" style="margin:0"><span class="f-box">F</span> Accounting Entries</div></td></tr>
  <tr class="f-colhead"><th>Particulars</th><th>Account Code</th><th>Debit</th><th>Credit</th></tr>
  <tr class="f-entry"><td></td><td></td><td></td><td></td></tr>
  <tr class="f-entry"><td></td><td></td><td></td><td></td></tr>
  <tr class="f-entry"><td></td><td></td><td></td><td></td></tr>
</table>
<table class="f-grid">
  <colgroup><col style="width:43%"><col style="width:57%"></colgroup>
  <tr class="f-signrow">
    <td><div class="f-inlbl">Prepared by:</div><div class="f-signame"></div><div class="f-sigline2">Accounting Personnel</div></td>
    <td><div class="f-inlbl">Certified Correct:</div><div class="f-signame"></div><div class="f-sigline2">Head, Accounting Division/Unit</div></td>
  </tr>
</table>
</div>
