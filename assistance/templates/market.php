<?php
/* Market Scoping Checklist (RA 12009, Sec. 10). Two A4 pages: sections 1–3 on the first; notes, results and signatures on the second.
   Project name, period, delivery, checklist and results come from ar_form_values() (editable by staff); the budget is the approved or voucher amount.
   Representative / Prepared by: the "Market scoping representative" in Forms & signatories (default: the Executive Assistant IV). */
$m = $fv['MARKET'];
$prepName = trim((string)($s['market_name'] ?? ''));
if ($prepName === '' || str_contains($prepName, '[')) $prepName = 'MA. HAZELLE F. GARCIA-MAGANTE';
$prepTitle = trim((string)($s['market_title'] ?? '')) ?: 'Executive Assistant IV';
$activities = AR_MARKET_ACTIVITIES;
$params = AR_MARKET_PARAMS;
$checked = array_flip($m['activities']);
$formCode = '';
?>
<div class="ms">
<?php include __DIR__.'/_form_head.php'; ?>
<h1 class="ms-title">MARKET SCOPING CHECKLIST</h1>

<h2 class="ms-h"><span>1.</span>AGENCY INFORMATION</h2>
<table class="ms-kv">
  <tr><th>Name of Procuring Entity</th><td>Provincial Government of Romblon</td></tr>
  <tr><th>End-User/Implementing Unit</th><td><?=$e($s['responsibility_center'] ?: 'Office of the Governor')?></td></tr>
  <tr><th>Name &amp; Designation of Representative</th><td><?=$e(mb_convert_case($prepName, MB_CASE_TITLE))?><?=$prepTitle !== '' ? ', '.$e($prepTitle) : ''?></td></tr>
</table>

<h2 class="ms-h"><span>2.</span>PROJECT OVERVIEW</h2>
<table class="ms-kv">
  <tr><th>Project Name</th><td><?=$e($m['project'])?></td></tr>
  <tr><th>Estimated Budget</th><td>Php <?=$peso($amount)?></td></tr>
  <tr><th>Period of Market Scoping<br><span class="ms-sub">[From (mm/yyyy) To (mm/yyyy)]</span></th><td><?=$e($m['period'])?></td></tr>
  <tr><th>Expected Date of Delivery <i>(mm/yyyy)</i></th><td><?=$e($m['delivery'])?></td></tr>
</table>

<h2 class="ms-h"><span>3.</span>MARKET SCOPING ACTIVITY/IES CONDUCTED <span class="ms-normal">(<i>Check all that apply</i>)</span></h2>
<p class="ms-p">This confirms that market scoping activities were conducted in accordance with Section 10 of Republic Act No. 12009 and its Implementing Rules and Regulations (IRR), and considered in the Project Procurement Management Plan, consistent with the Principle of Proportionality.</p>
<table class="ms-grid">
  <colgroup><col style="width:10%"><col style="width:41%"><col style="width:49%"></colgroup>
  <thead><tr><th class="c">Check<br>(✓)</th><th class="c">Activity/ies Conducted</th><th class="c">Documentation<br><span class="ms-normal">(as may be applicable)</span></th></tr></thead>
  <tbody>
  <?php foreach ($activities as $n => $a): ?>
    <tr><td class="c"><span class="ms-box"><?=isset($checked[$n]) ? '✓' : ''?></span></td><td><?=$e($a[0])?></td><td><?=$e($a[1])?></td></tr>
  <?php endforeach; ?>
    <tr><td class="c"><span class="ms-box"><?=$m['other'] !== '' ? '✓' : ''?></span></td><td>Other analogous market scoping activity/ies undertaken:<div class="ms-line"><?=$e($m['other'])?></div></td><td></td></tr>
  </tbody>
</table>
</div>
</section>
<section class="page">
<div class="ms">
<div class="ms-notes">
  <i>Notes:</i>
  <ol type="i">
    <li>The market scoping activities shall be identified and undertaken at the option of the End-User or Implementing Unit based on its needs and objectives.</li>
    <li>The list of supporting documents in the Documentation column is not exclusive and may include other documents that may be gathered by the End-User or Implementing Unit pertinent to the activity/ies conducted.</li>
  </ol>
</div>

<h2 class="ms-h"><span>4.</span>MARKET SCOPING RESULTS</h2>
<p class="ms-p">Indicate recommendations in the column provided based on the results of the market scoping activities undertaken. These recommendations shall be considered in the development of a comprehensive and realistic PPMP, taking into account the parameters outlined under Section 10.4 of the IRR of RA 12009, as may be applicable.</p>
<table class="ms-grid ms-results">
  <colgroup><col style="width:36%"><col style="width:17%"><col style="width:47%"></colgroup>
  <thead><tr><th class="c">Parameters</th><th class="c">Considered?<br><span class="ms-normal"><i>(Yes/No/ Not Applicable)</i></span></th><th class="c">Recommendations<br>based on the Market Scoping<br><span class="ms-normal">(<i>Attach additional documents if necessary</i>)</span></th></tr></thead>
  <tbody>
  <?php foreach ($params as $n => $x): $res = $m['results'][$n]; ?>
    <tr><td><div class="ms-param"><span><?=$x[0]?></span><div><b><?=$e($x[1])?></b><br>[<?=$e($x[2])?>]</div></div></td>
      <td class="c ms-considered"><?=$e(mb_strtoupper($res['considered']))?></td><td class="ms-rec"><?=nl2br($e($res['recommendation']))?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
<div class="ms-signs">
  <div><div>Prepared by:</div><div class="ms-name"><?=$prepName !== '' ? $e($prepName) : '&nbsp;'?></div><div class="ms-pos"><?=$e($prepTitle)?></div></div>
  <div><div>Approved by:</div><div class="ms-name"><?=$e($s['governor_name'])?></div><div class="ms-pos"><?=$e($s['governor_title'] === 'Provincial Governor' ? 'Governor' : $s['governor_title'])?></div></div>
</div>
</div>
