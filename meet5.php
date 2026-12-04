<?php declare(strict_types=1);
// PGR-WORKSPACE v5.0.0 - Meetings for up to 100 people (employees). Signed out: auth_check.php sends the person to sign in.
// Logic: app/meet5.php (meet5_api.php). Screen: assets/meet5.js + assets/meet5.css (Vue 3) on the LiveKit browser library.
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Permissions-Policy: camera=(self), microphone=(self), display-capture=(self), fullscreen=(self)');
require_once __DIR__.'/auth_check.php';
$v = '5.0.0';
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/').'/';
$code = preg_replace('/[^A-Za-z0-9-]/', '', (string)($_GET['c'] ?? '')) ?? '';
$embed = ($_GET['embed'] ?? '') === '1';   // v5.1.0: shown inside the Workspace (assets/meetings.js)
$meName = (string)($ogUser['full_name'] ?? ($ogUser['username'] ?? ''));
$m = fn(string $f) => @filemtime(__DIR__.'/'.$f);
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title>Meetings - PGR-WORKSPACE</title>
<link rel="icon" href="assets/logo.png">
<link rel="stylesheet" href="assets/tokens.css?v=<?= $v ?>.<?= $m('assets/tokens.css') ?>">
<link rel="stylesheet" href="assets/meet5.css?v=<?= $v ?>.<?= $m('assets/meet5.css') ?>">
</head><body class="m5-page<?= $embed ? ' m5-embed' : '' ?>">
<div id="m5-app" class="m5-app" aria-live="polite"><p class="m5-boot">Loading Meetings...</p></div>
<noscript><p class="m5-boot">Meetings need JavaScript.</p></noscript>
<script>window.M5 = <?= json_encode(['mode'=>'employee', 'csrf'=>$ogCsrf, 'code'=>$code, 'me'=>$meName, 'base'=>$base, 'embed'=>$embed], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="assets/vue.global.prod.js?v=<?= $m('assets/vue.global.prod.js') ?>"></script>
<script src="assets/vendor/livekit-client.umd.js?v=2.26.2"></script>
<script src="assets/meet5.js?v=<?= $v ?>.<?= $m('assets/meet5.js') ?>"></script>
</body></html>
