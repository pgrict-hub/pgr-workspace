<?php declare(strict_types=1);
// PGR-WORKSPACE v4.12.0 - Meetings page (group video rooms for signed-in employees). Signed out: auth_check.php sends the person to sign in.
// The logic is app/meet.php (JSON endpoint meet_api.php); the screen is assets/meet.js + assets/meet.css (plain JavaScript, no framework).
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Permissions-Policy: camera=(self), microphone=(self), display-capture=(self), fullscreen=(self)');
require_once __DIR__.'/auth_check.php';
$v = '4.12.0';
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="og-csrf" content="<?=og_html($ogCsrf)?>">
<meta name="robots" content="noindex,nofollow">
<title>Meetings - PGR-WORKSPACE</title>
<link rel="icon" href="assets/logo.png">
<link rel="stylesheet" href="assets/tokens.css?v=4.4.0.<?= @filemtime(__DIR__.'/assets/tokens.css') ?>">
<link rel="stylesheet" href="assets/meet.css?v=<?= $v ?>.<?= @filemtime(__DIR__.'/assets/meet.css') ?>">
</head><body class="mt-lobby-page">
<div id="mt-app" class="mt-app" aria-live="polite"><p class="mt-boot">Loading Meetings...</p></div>
<noscript><p class="mt-boot">Meetings need JavaScript.</p></noscript>
<script src="assets/meet.js?v=<?= $v ?>.<?= @filemtime(__DIR__.'/assets/meet.js') ?>"></script>
</body></html>
