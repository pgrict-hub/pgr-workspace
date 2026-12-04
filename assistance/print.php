<?php
declare(strict_types=1);
/*
 * Printable forms for wet signature. Numbers (ObR, DV, PR) are left blank on purpose.
 * Each form is its own file in templates/ — replace the layout there with the official format.
 * Variables available to every template:
 *   $r (request row), $items (in-kind items), $s (signatories/settings), $amount (centavos),
 *   $fv (per-form payee/office/address/prefix/particulars), $payee, $voucher (row or null), $today (d F Y), $e() escape, $peso() format, $words() amount in words.
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/assistance.php';
og_headers();
try {
    $user = og_user();
    og_release_session();
    ar_installed();
    $roles = ar_roles($user);
    $r = ar_request(og_id($_GET['id'] ?? null));
    if (!in_array($r['Status'], ['approved','processing','completed'], true)) og_fail('Forms can be printed only after the request is approved.', 409);
    $docs = array_values(array_intersect(array_keys(AR_DOCUMENTS), explode(',', (string)($_GET['docs'] ?? ''))));   // only the forms still offered
    if (!$docs) $docs = AR_DEFAULT_DOCUMENTS[$r['AssistanceType']];
    $voucher = null;
    if (!empty($_GET['voucher'])) {
        $voucher = og_one("SELECT * FROM dbo.OGAR_Vouchers WHERE Id=? AND RequestId=? AND Status='issued'", [og_id($_GET['voucher']), (int)$r['Id']]);
        if (!$voucher) og_fail('Voucher not found for this request.', 404);
    }
    $items = og_all('SELECT * FROM dbo.OGAR_Items WHERE RequestId=? ORDER BY Id', [(int)$r['Id']]);
    $s = ar_settings();
    $amount = $voucher ? (int)$voucher['AmountCents'] : (int)$r['ApprovedCents'];
    // Payee on the forms: the voucher's payee, else the request's Payee / recipient, else the requesting party.
    $fv = ar_form_values($r, $voucher, $s);   // per-form values: defaults + staff edits
    $payee = $fv['DV']['payee'];
    ar_audit(ar_actor($user), (int)$r['Id'], 'printed', 'Printed '.implode(', ', $docs).' for '.$r['ReferenceNo'].($voucher ? ' (voucher '.ar_peso($amount).')' : ''));
} catch (Throwable $error) {
    http_response_code($error instanceof OgError ? $error->status : 500);
    header('Content-Type: text/plain; charset=utf-8');
    echo $error instanceof OgError ? $error->getMessage() : 'The forms could not be prepared.';
    exit;
}
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$peso = fn($c) => number_format(((int)$c) / 100, 2);
$words = fn($c) => ar_peso_words((int)$c);
$today = ar_manila_today()->format('F j, Y');
$titles = AR_DOCUMENTS;
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow">
<title><?=$e($r['ReferenceNo'])?> · Forms</title>
<link rel="stylesheet" href="templates/forms.css?v=5">
</head><body>
<div class="toolbar no-print">
  <div><strong><?=$e($r['ReferenceNo'])?></strong> · <?=$e($r['Applicant'])?> · <?=count($docs)?> form<?=count($docs) === 1 ? '' : 's'?></div>
  <div><span class="hint">Generic layout — for wet signature. Paper: A4.</span><button type="button" onclick="window.print()">Print / Save as PDF</button></div>
</div>
<?php foreach ($docs as $kind): ?>
<section class="page">
<?php include __DIR__.'/templates/'.strtolower($kind).'.php'; ?>
<footer class="page-foot"><?=($r['DmtsTrackingNo'] ?? '') !== '' ? 'DMTS Tracking No. '.$e($r['DmtsTrackingNo']) : '&nbsp;'?></footer>
</section>
<?php endforeach; ?>
</body></html>
