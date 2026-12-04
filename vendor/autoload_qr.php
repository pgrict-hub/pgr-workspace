<?php
// Minimal autoloader for the bundled QR code library (chillerlan/php-qrcode 5.0.5, MIT) — no Composer needed.
spl_autoload_register(static function (string $class): void {
    foreach (['chillerlan\\QRCode\\' => __DIR__.'/chillerlan/php-qrcode/src/', 'chillerlan\\Settings\\' => __DIR__.'/chillerlan/php-settings-container/src/'] as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) { $file = $dir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php'; if (is_file($file)) require $file; return; }
    }
});
