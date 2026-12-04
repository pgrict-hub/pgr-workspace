<?php
declare(strict_types=1);
/*
 * DMTS tracking slips, printed from OG. The QR code holds the tracking number only — the same content as DMTS's own
 * slips (print_ticket.php), so OG's scanner, DMTS's scanner and USB scanners all read them the same way.
 * dmts/slip.php?codes=CODE1,CODE2,…  (up to 50; only documents the person may see)
 * v3.50: the slips now come from DMTS's own print pages (same design as DMTS): print_ticket.php, print_travel.php and
 * print_other_document.php under dmts_url. OG still checks access first. Without dmts_url, OG's own slip below is used.
 * v4.0 phase 2: a Super User with "Print documents across all offices" may print any active document; codes that were
 * skipped are always listed on screen (never silently dropped).
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/assistance.php';
require_once dirname(__DIR__).'/app/dmts_docs.php';
og_headers();
header('X-Robots-Tag: noindex, nofollow, noarchive');
try {
    og_session_start();
    $user = og_user();
    og_release_session();
    $ctx = dmr_context($user);
    $codes = array_slice(array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', (string)($_GET['codes'] ?? '')) ?: []), fn($c) => preg_match('/^[\w\-]{1,100}$/u', $c)))), 0, 50);
    if (!$codes) og_fail('Choose at least one document.', 422);
    $slips = []; $skipped = [];
    foreach ($codes as $code) {
        $f = dmr_find($code);
        // v4.0 phase 2: the Super User right "print across all offices" opens any document's slip (view_all alone does not)
        if (!$f || !dmd_may_see($ctx, $f['kind'], $f['id'], 'print_all')) { $skipped[] = $code; continue; }
        if ($f['kind'] === 'ticket') {
            $r = dmts_one("SELECT t.tracking_number, t.transaction_type, t.ticket_type, t.payee, CAST(t.purpose AS nvarchar(2000)) AS purpose, t.amount, t.created_at,
                    (SELECT TOP 1 h.office_ab FROM ticket_history h WHERE h.ticket_id=t.id ORDER BY h.entered_at, h.id) AS origin, u.full_name AS creator
                FROM tickets t LEFT JOIN users u ON CAST(u.id AS nvarchar(100))=CAST(t.created_by AS nvarchar(100)) WHERE t.id=?", [$f['id']]);
            $kind = stripos((string)$r['ticket_type'], 'travel') !== false ? 'Travel Reimbursement' : (strtolower((string)$r['ticket_type']) === 'procurement' ? 'Purchase Request' : (string)($r['transaction_type'] ?: 'Document'));
            $slips[] = ['code'=>$r['tracking_number'], 'kind'=>$kind, 'title'=>(string)$r['purpose'], 'who'=>(string)$r['payee'], 'whoLabel'=>'Payee', 'amount'=>$r['amount'], 'at'=>$r['created_at'], 'origin'=>(string)$r['origin'], 'creator'=>(string)$r['creator']];
        } else {
            $r = dmts_one("SELECT tracking_number, document_type, CAST(document_title AS nvarchar(2000)) AS title, contact_person, department, created_by_name, created_at, deadline_date, CAST(requested_action AS nvarchar(500)) AS req
                FROM office_documents WHERE id=?", [$f['id']]);
            $slips[] = ['code'=>$r['tracking_number'], 'kind'=>(string)($r['document_type'] ?: 'Other Document'), 'title'=>(string)$r['title'], 'who'=>(string)$r['contact_person'], 'whoLabel'=>'Contact',
                'amount'=>null, 'at'=>$r['created_at'], 'origin'=>(string)$r['department'], 'creator'=>(string)$r['created_by_name'], 'deadline'=>$r['deadline_date'], 'req'=>(string)$r['req'], 'office'=>true];
        }
    }
    if (!$slips) og_fail('None of these documents is in your office\'s lists.', 403);
    // v3.50: hand the visible codes to DMTS's own print pages, grouped the way DMTS groups them
    $dmtsBase = rtrim(trim((string)(og_config()['dmts_url'] ?? '')), '/');
    if ($dmtsBase !== '') {
        $groups = [];
        foreach ($slips as $sl) {
            $code = (string)$sl['code'];
            if (!empty($sl['office'])) $page = 'print_other_document.php';
            else {
                try { $tr = dmts_one('SELECT TOP (1) 1 AS ok FROM travel_reimbursements WHERE tracking_number=? AND is_active=1', [$code]); }
                catch (Throwable) { $tr = null; }
                $page = $tr ? 'print_travel.php' : 'print_ticket.php';
            }
            $groups[$page][] = $code;
        }
        $urls = [];
        foreach ($groups as $page => $list) $urls[$page] = $dmtsBase.'/'.$page.'?tracking='.rawurlencode(implode(',', $list));
        if (count($urls) === 1 && !$skipped) { header('Location: '.reset($urls), true, 302); exit; }
        $dmtsPages = $urls;
    }
} catch (Throwable $e) {
    http_response_code($e instanceof OgError ? $e->status : ($e instanceof DmtsError ? 409 : 500));
    header('Content-Type: text/plain; charset=utf-8');
    echo $e instanceof OgError || $e instanceof DmtsError ? $e->getMessage() : 'The slips could not be prepared.';
    exit;
}
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
if (!empty($dmtsPages)) {
    $label = ['print_ticket.php'=>'Purchase requests, vouchers and other transactions', 'print_travel.php'=>'Travel reimbursements', 'print_other_document.php'=>'Other documents'];
    ?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>DMTS slips</title><meta name="viewport" content="width=device-width,initial-scale=1">
<style>body{margin:0;font:14px/1.45 "Segoe UI",Arial,sans-serif;color:#1e293b;background:#f0f9f9}.box{max-width:560px;margin:40px auto;padding:22px 24px;background:#fff;border-radius:12px;border-top:6px solid #008080;box-shadow:0 8px 24px rgba(0,0,0,.08)}
h1{margin:0 0 4px;font-size:18px}p{margin:0 0 14px;color:#475569}a.go{display:flex;justify-content:space-between;align-items:center;gap:10px;margin:8px 0;padding:12px 14px;border:2px solid #30d5c8;border-radius:10px;color:#006b6b;font-weight:700;text-decoration:none}a.go:hover{background:#f0f9f9}a.go span{font-weight:400;color:#475569}.skip{color:#8a1c0c;font-size:13px}</style></head><body>
<div class="box"><h1>Print DMTS slips</h1><p>DMTS prints each kind of document on its own page. Open each one below to print.</p>
<?php foreach ($dmtsPages as $page => $url): ?><a class="go" href="<?= $h($url) ?>" target="_blank" rel="noopener"><?= $h($label[$page] ?? $page) ?><span><?= count($groups[$page]) ?> slip<?= count($groups[$page]) === 1 ? '' : 's' ?> ›</span></a>
<?php endforeach; ?>
<?php if ($skipped): ?><p class="skip">Not printed (not found, or not in your office's lists): <?= $h(implode(', ', $skipped)) ?></p><?php endif; ?></div></body></html>
<?php exit; }
$date = fn($v) => $v ? date('M j, Y g:i A', strtotime(substr((string)$v, 0, 19))) : '—';
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>DMTS slips · <?= $h(count($slips) === 1 ? $slips[0]['code'] : count($slips).' documents') ?></title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
  @page { size: letter; margin: 12mm; }
  * { box-sizing: border-box; }
  body { margin: 0; font: 13px/1.4 "Segoe UI", Arial, sans-serif; color: #111; background: #f2f4f4; }
  .bar { position: sticky; top: 0; display: flex; gap: 10px; align-items: center; padding: 10px 16px; background: #0f766e; color: #fff; }
  .bar button { font: inherit; font-weight: 600; padding: 8px 16px; border: 0; border-radius: 6px; background: #fff; color: #0f766e; cursor: pointer; }
  .sheet { max-width: 8in; margin: 16px auto; display: grid; gap: 12px; }
  .slip { background: #fff; border: 1.5px dashed #555; padding: 12px 14px; display: grid; grid-template-columns: 1fr 1.35in; gap: 12px; page-break-inside: avoid; break-inside: avoid; }
  .head { font-size: 10px; letter-spacing: .08em; text-transform: uppercase; color: #444; }
  .code { font: 700 20px/1.2 Consolas, "Courier New", monospace; letter-spacing: .03em; margin: 2px 0 6px; }
  .kind { display: inline-block; font-size: 11px; font-weight: 700; padding: 1px 6px; border: 1px solid #111; border-radius: 3px; margin-bottom: 6px; }
  .title { font-size: 14px; font-weight: 600; margin-bottom: 6px; }
  dl { display: grid; grid-template-columns: auto 1fr; gap: 1px 10px; margin: 0; font-size: 12px; }
  dt { color: #555; } dd { margin: 0; }
  .qr svg { width: 1.35in; height: 1.35in; display: block; }
  .qr small { display: block; text-align: center; font-size: 9px; color: #555; margin-top: 2px; }
  .skip { max-width: 8in; margin: 8px auto; color: #8a1c0c; }
  @media print { body { background: #fff; } .bar, .skip { display: none; } .sheet { margin: 0; max-width: none; } }
</style></head><body>
<div class="bar"><strong><?= count($slips) ?> slip<?= count($slips) === 1 ? '' : 's' ?></strong><span style="flex:1"></span><button onclick="window.print()">Print</button></div>
<?php if ($skipped): ?><p class="skip">Not printed (not found, or not in your office's lists): <?= $h(implode(', ', $skipped)) ?></p><?php endif; ?>
<div class="sheet">
<?php foreach ($slips as $s): ?>
  <div class="slip">
    <div>
      <div class="head">Provincial Government of Romblon · Document Tracking (DMTS)</div>
      <div class="code"><?= $h($s['code']) ?></div>
      <div class="kind"><?= $h($s['kind']) ?></div>
      <?php if ($s['title'] !== ''): ?><div class="title"><?= $h(mb_strimwidth($s['title'], 0, 220, '…')) ?></div><?php endif; ?>
      <dl>
        <?php if ($s['who'] !== ''): ?><dt><?= $h($s['whoLabel']) ?></dt><dd><?= $h($s['who']) ?></dd><?php endif; ?>
        <?php if ($s['amount'] !== null && $s['amount'] !== ''): ?><dt>Amount</dt><dd>₱<?= $h(number_format((float)$s['amount'], 2)) ?></dd><?php endif; ?>
        <?php if (!empty($s['req'])): ?><dt>Requested action</dt><dd><?= $h($s['req']) ?></dd><?php endif; ?>
        <?php if (!empty($s['deadline'])): ?><dt>Deadline</dt><dd><?= $h(substr((string)$s['deadline'], 0, 10)) ?></dd><?php endif; ?>
        <dt>Created</dt><dd><?= $h($date($s['at'])) ?> · <?= $h($s['origin']) ?></dd>
        <?php if ($s['creator'] !== ''): ?><dt>By</dt><dd><?= $h($s['creator']) ?></dd><?php endif; ?>
      </dl>
    </div>
    <div class="qr" data-code="<?= $h($s['code']) ?>"><small>Scan to receive / track</small></div>
  </div>
<?php endforeach; ?>
</div>
<script src="../assets/qrcode.js"></script>
<script>
document.querySelectorAll('.qr').forEach(function (el) {
  var q = qrcode(0, 'M'); q.addData(el.getAttribute('data-code')); q.make();
  el.insertAdjacentHTML('afterbegin', q.createSvgTag({cellSize: 4, margin: 2, scalable: true}));
});
</script>
</body></html>
