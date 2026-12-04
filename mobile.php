<?php declare(strict_types=1);
/*
 * PGR-WORKSPACE — phone app (installable). Same sign-in, roles, database and audit history as the desktop workspace;
 * its own screens for a small touch screen. The page itself holds no records: everything is fetched after sign-in,
 * kept in memory only, and never stored on the phone (the service worker keeps only the static frame).
 */
header('X-Robots-Tag: noindex, nofollow, noarchive');
require_once __DIR__.'/auth_check.php';
require_once __DIR__.'/app/pwa.php';
$pdfjs = is_file(__DIR__.'/assets/pdfjs/pdf.min.js') && is_file(__DIR__.'/assets/pdfjs/pdf.worker.min.js');
?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="color-scheme" content="light">
<meta name="viewport" content="width=device-width,initial-scale=1,minimum-scale=1,maximum-scale=1,user-scalable=no,viewport-fit=cover">
<meta name="og-csrf" content="<?=og_html($ogCsrf)?>">
<?= og_pwa_head() ?>
<title>PGR-WORKSPACE</title>
<link rel="icon" href="assets/logo.png">
<link rel="stylesheet" href="<?=og_html(og_pwa_asset('assets/tokens.css'))?>">
<link rel="stylesheet" href="<?=og_html(og_pwa_asset('assets/mobile.css'))?>">
<link rel="stylesheet" href="<?=og_html(og_pwa_asset('assets/css329/m-core.css'))?>">
<link rel="stylesheet" href="<?=og_html(og_pwa_asset('assets/css329/m-tasks.css'))?>">
<link rel="stylesheet" href="<?=og_html(og_pwa_asset('assets/css329/m-dmts.css'))?>">
<link rel="stylesheet" href="<?=og_html(og_pwa_asset('assets/css329/m-chat.css'))?>">
<link rel="stylesheet" href="<?=og_html(og_pwa_asset('assets/css329/birthdays.css'))?>">
<script>window.OG_VERSION = <?= json_encode(OG_VERSION) ?>;</script>
<script>window.OG_JSQR = <?= json_encode(og_pwa_asset('assets/jsqr.js'), JSON_UNESCAPED_SLASHES) ?>;</script>
<script>window.OG_PDFJS = <?= $pdfjs ? json_encode(['lib'=>og_pwa_asset('assets/pdfjs/pdf.min.js'), 'worker'=>og_pwa_asset('assets/pdfjs/pdf.worker.min.js'), 'fonts'=>'assets/pdfjs/fonts.php?f='], JSON_UNESCAPED_SLASHES) : 'null' ?>;</script>
<script defer src="<?=og_html(og_pwa_asset('assets/vue.global.prod.js'))?>"></script>
<script defer src="<?=og_html(og_pwa_asset('assets/og-push.js'))?>"></script>
<script defer src="<?=og_html(og_pwa_asset('assets/account-once.js'))?>"></script>
<script defer src="<?=og_html(og_pwa_asset('assets/mobile.js'))?>"></script>
<script defer src="<?=og_html(og_pwa_asset('assets/m-chatfloat.js'))?>"></script>
</head>
<body>
<div id="m-app" aria-busy="true">
  <div class="m-boot-view" role="status"><img src="assets/icons/icon-192.png" alt=""><h1>PGR-WORKSPACE</h1><div class="m-boot-spin" aria-hidden="true"></div><p>Opening your workspace…</p></div>
</div>
<noscript><p style="padding:24px;font-family:system-ui,sans-serif">PGR-WORKSPACE needs JavaScript. <a href="dashboard.php">Open the full workspace</a>.</p></noscript>
</body></html>
