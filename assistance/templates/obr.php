<?php
/* OBLIGATION REQUEST — office format (Annex A), redrawn: one font, one A4 page, seal on top. */
$formCode = 'Annex A'; include __DIR__.'/_form_head.php';
$o = $fv['OBR'];
$dmtsNo = (string)($r['DmtsTrackingNo'] ?? '');   // only the DMTS tracking no. is printed on the form
?>
<table class="f-grid">
  <colgroup><col style="width:17%"><col style="width:45%"><col style="width:9%"><col style="width:13%"><col style="width:16%"></colgroup>
  <tr>
    <td colspan="3" rowspan="2" class="f-title">OBLIGATION REQUEST</td>
    <th class="f-lbl">No.</th><td class="f-fill"></td>
  </tr>
  <tr><th class="f-lbl">Date</th><td class="f-fill"></td></tr>
  <tr><th class="f-lbl">Payee</th><td colspan="4"><?=$e($o['payee'])?></td></tr>
  <tr><th class="f-lbl">Office</th><td colspan="4"><?=$e($o['office'])?></td></tr>
  <tr><th class="f-lbl">Address</th><td colspan="4"><?=$e($o['address'])?></td></tr>
  <tr class="f-colhead">
    <th>Responsibility<br>Center</th><th>Particulars</th><th>F.P.P.</th><th>Account Code</th><th>Amount</th>
  </tr>
  <tr class="f-body">
    <td class="f-top"><?=$e($s['responsibility_center'])?></td>
    <td class="f-top">
      <?=$e($o['prefix'])?> <?=$e($o['particulars'])?>
      <?php if ($dmtsNo !== ''): ?><div class="f-ref">Tracking No. <?=$e($dmtsNo)?></div><?php endif; ?>
    </td>
    <td></td><td></td>
    <td class="f-top num"><?=$peso($amount)?></td>
  </tr>
  <tr><td colspan="4" class="right strong">TOTAL</td><td class="num strong">₱ <?=$peso($amount)?></td></tr>
</table>

<table class="f-grid f-cert">
  <colgroup><col style="width:50%"><col style="width:50%"></colgroup>
  <tr>
    <td class="f-top">
      <div class="f-certhead"><span class="f-box">A</span> Certified</div>
      <div class="f-check"><span class="f-tick"></span> Charges to appropriation/allotment necessary, lawful and under my direct supervision</div>
      <div class="f-check"><span class="f-tick"></span> Supporting documents valid, proper and legal</div>
    </td>
    <td class="f-top">
      <div class="f-certhead"><span class="f-box">B</span> Certified</div>
      <div class="f-check">Existence of available appropriation</div>
    </td>
  </tr>
</table>
<?php $nm = fn($k) => ($s[$k] === '' || str_starts_with($s[$k], '[')) ? '' : $s[$k]; ?>
<table class="f-grid f-sig4">
  <colgroup><col style="width:13%"><col style="width:37%"><col style="width:13%"><col style="width:37%"></colgroup>
  <tr class="f-sigline"><th>Signature</th><td></td><th>Signature</th><td></td></tr>
  <tr><th>Printed Name</th><td class="strong upper"><?=$e($nm('governor_name'))?></td><th>Printed Name</th><td class="strong upper"><?=$e($nm('budget_name'))?></td></tr>
  <tr><th>Position</th><td class="f-pos"><?=$e($s['governor_title'])?><div class="f-caption">Head, Requesting Office / Authorized Representative</div></td>
      <th>Position</th><td class="f-pos"><?=$e($s['budget_title'])?><div class="f-caption">Head, Budget Unit / Authorized Representative</div></td></tr>
  <tr><th>Date</th><td></td><th>Date</th><td></td></tr>
</table>
