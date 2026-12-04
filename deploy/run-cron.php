<?php
// PGR-WORKSPACE scheduled run of notify\cron.php (Windows Task Scheduler, every 5 minutes).
// Runs in the PHP CLI so the cron key never appears in a URL, a task argument or a web log.
$root = 'C:/inetpub/wwwroot/workspace';
$log  = 'C:/pgr-tasks/workspace-cron.log';
chdir($root . '/notify');
ob_start();
$code = 0;
try {
    require_once $root . '/app/notify.php';
    $_GET['key'] = notify_cron_key();
    require $root . '/notify/cron.php';
} catch (Throwable $e) {
    echo 'Runner error: ' . $e->getMessage();
    $code = 1;
}
$out = trim((string)ob_get_clean());
if (is_file($log) && filesize($log) > 262144) { @rename($log, $log . '.old'); }
@file_put_contents($log, date('Y-m-d H:i:s') . ' ' . $out . PHP_EOL, FILE_APPEND);
echo $out . PHP_EOL;
exit($code);
