<?php declare(strict_types=1);
// PGR-WORKSPACE v5.0.0 - public page for guests invited to a meeting (join.php?c=ABCD-EFGH-JKMN). No sign-in and no Workspace session:
// the guest gives a name, waits in the lobby, and a host admits them. Everything the guest can do is in meet5_guest_api.php.
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Permissions-Policy: camera=(self), microphone=(self), display-capture=(self), fullscreen=(self)');
header('Cache-Control: no-store');
$v = '5.0.0';
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/').'/';
$code = preg_replace('/[^A-Za-z0-9-]/', '', (string)($_GET['c'] ?? '')) ?? '';
$m = fn(string $f) => @filemtime(__DIR__.'/'.$f);
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title>Join a meeting - Provincial Government of Romblon</title>
<link rel="icon" href="assets/logo.png">
<link rel="stylesheet" href="assets/tokens.css?v=<?= $v ?>.<?= $m('assets/tokens.css') ?>">
<link rel="stylesheet" href="assets/meet5.css?v=<?= $v ?>.<?= $m('assets/meet5.css') ?>">
</head><body class="m5-page">
<div id="m5-app" class="m5-app" aria-live="polite"><p class="m5-boot">Loading the meeting...</p></div>
<noscript><p class="m5-boot">Joining a meeting needs JavaScript.</p></noscript>
<script>window.M5 = <?= json_encode(['mode'=>'guest', 'csrf'=>'', 'code'=>$code, 'me'=>'', 'base'=>$base], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="assets/vue.global.prod.js?v=<?= $m('assets/vue.global.prod.js') ?>"></script>
<script src="assets/vendor/livekit-client.umd.js?v=2.26.2"></script>
<script src="assets/meet5.js?v=<?= $v ?>.<?= $m('assets/meet5.js') ?>"></script>
</body></html>
