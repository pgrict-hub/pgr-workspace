<?php
/* PURCHASE REQUEST — Standard Form No. 59 (revised May 24, 2004): one font, seal on top, one A4 page. */
$formCode = 'Standard Form No. 59 · Revised on May 24, 2004'; include __DIR__.'/_form_head.php';
$rows = $items ?: [['Description'=>'Assistance as approved — '.mb_strimwidth($r['Purpose'], 0, 160, '…'), 'Unit'=>'lot', 'Qty'=>1, 'UnitCostCents'=>$amount]];
$total = 0; $name = fn($k) => ($s[$k] === '' || str_starts_with($s[$k], '[')) ? '' : $s[$k];
$dmtsNo = (string)($r['DmtsTrackingNo'] ?? '');   // only the DMTS tracking no. is printed on the form
?>
<div class="f-title f-title-plain">PURCHASE REQUEST</div>
<table class="f-grid pr-fields">
  <colgroup><col style="width:52%"><col style="width:28%"><col style="width:20%"></colgroup>
  <tr>
    <td><div class="pr-f"><span>Department:</span><i><?=$e($s['responsibility_center'])?></i></div><div class="pr-f"><span>Section:</span><i></i></div></td>
    <td><div class="pr-f"><span>P.R. No.:</span><i></i></div><div class="pr-f"><span>SAI No.:</span><i></i></div></td>
    <td><div class="pr-f"><span>Date:</span><i></i></div><div class="pr-f"><span>Date:</span><i></i></div></td>
  </tr>
</table>
<table class="f-grid f-items">
  <colgroup><col style="width:7%"><col style="width:9%"><col style="width:42%"><col style="width:9%"><col style="width:15%"><col style="width:18%"></colgroup>
  <tr class="f-colhead"><th>Item No.</th><th>Unit</th><th>Item Description</th><th>Qty</th><th>Unit Cost</th><th>Total Cost</th></tr>
  <?php foreach ($rows as $n => $it): $line = (int)$it['Qty'] * (int)$it['UnitCostCents']; $total += $line; ?>
  <tr><td class="center"><?=$e(($it['ItemNo'] ?? '') !== '' ? $it['ItemNo'] : $n + 1)?></td><td class="center"><?=$e($it['Unit'])?></td><td><?=$e($it['Description'])?></td><td class="num"><?=number_format((int)$it['Qty'])?></td>
    <td class="num"><?=(int)$it['UnitCostCents'] ? $peso($it['UnitCostCents']) : ''?></td><td class="num"><?=$line ? $peso($line) : ''?></td></tr>
  <?php endforeach; for ($i = count($rows); $i < 16; $i++): ?><tr><td>&nbsp;</td><td></td><td></td><td></td><td></td><td></td></tr><?php endfor; ?>
  <tr><td colspan="5" class="right strong">TOTAL</td><td class="num strong"><?=$total ? '₱ '.$peso($total) : ''?></td></tr>
  <tr><td colspan="6" class="f-purpose"><span class="f-inlbl">Purpose/Remarks:</span>
    <?=$r['AssistanceType'] === 'in_kind' ? 'In-kind' : 'Financial'?> assistance to <?=$e($r['Applicant'])?>, <?=$e($r['Municipality'])?> — <?=$e(mb_strimwidth($r['Purpose'], 0, 260, '…'))?>
    <?php $refBits = array_filter([$dmtsNo !== '' ? 'Tracking No. '.$dmtsNo : '', $total && $total !== $amount ? 'approved ceiling ₱'.$peso($amount) : '']); ?>
    <?php if ($refBits): ?><span class="f-ref">(<?=$e(implode(' · ', $refBits))?>)</span><?php endif; ?></td></tr>
</table>
<table class="f-grid">
  <colgroup><col style="width:50%"><col style="width:50%"></colgroup>
  <tr class="f-signrow f-signrow-tall">
    <td><div class="f-inlbl">Requested by:</div><div class="f-signame"><?=$e($name('office_head_name'))?></div><div class="f-sigline2"><?=$e($s['office_head_title'])?></div></td>
    <td><div class="f-inlbl">Approved by:</div><div class="f-signame"><?=$e($name('governor_name'))?></div><div class="f-sigline2">Governor</div></td>
  </tr>
</table>
