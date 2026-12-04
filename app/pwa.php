<?php
declare(strict_types=1);
/* PGR-WORKSPACE — installable app helpers shared by mobile.php, sw.php and the page heads. */

/** Static file address with a version taken from the file itself, so a new copy is fetched after each update. */
function og_pwa_asset(string $path): string {
    $file = dirname(__DIR__).'/'.$path;
    return $path.'?v='.(is_file($file) ? substr(md5((string)filemtime($file).':'.(string)filesize($file)), 0, 10) : '0');
}
/** The only files the phone keeps: page frame, styles, scripts, icons, the offline page. Never data, pages or documents. */
function og_pwa_shell(): array {
    $list = ['offline.html', 'assets/vue.global.prod.js', 'assets/tokens.css', 'assets/mobile.css', 'assets/css329/m-core.css', 'assets/css329/m-tasks.css', 'assets/css329/m-dmts.css', 'assets/css329/m-chat.css', 'assets/css329/birthdays.css', 'assets/mobile.js', 'assets/m-chatfloat.js', 'assets/og-push.js',
        'assets/icons/icon-192.png', 'assets/icons/badge-96.png', 'assets/icons/apple-touch-icon.png', 'assets/logo.png'];
    if (is_file(dirname(__DIR__).'/assets/pdfjs/pdf.min.js')) array_push($list, 'assets/pdfjs/pdf.min.js', 'assets/pdfjs/pdf.worker.min.js');
    return array_map('og_pwa_asset', array_values(array_filter($list, fn($p) => is_file(dirname(__DIR__).'/'.$p))));
}
/** Head tags that make a page installable (manifest, icons, iPhone home-screen settings). */
function og_pwa_head(string $themeColor = '#F6F7F9'): string {
    return '<link rel="manifest" href="manifest.php">'
        .'<meta name="theme-color" content="'.htmlspecialchars($themeColor, ENT_QUOTES).'">'
        .'<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">'
        .'<meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes">'
        .'<meta name="apple-mobile-web-app-status-bar-style" content="default"><meta name="apple-mobile-web-app-title" content="PGR-WORKSPACE"><meta name="application-name" content="PGR-WORKSPACE">'
        .'<meta name="format-detection" content="telephone=no">';
}
/** "Return here after signing in": only OG's own two app pages with a simple # route are accepted. */
function og_safe_next(?string $next): string {
    $next = (string)$next;
    if (preg_match('~^#[A-Za-z0-9/_-]{1,80}$~D', $next)) return $next;   // v4.9.1: a screen of PGR-WORKSPACE at the site's own address
    return preg_match('~^(mobile|dashboard)\.php(#[A-Za-z0-9/_-]{0,80})?$~D', $next) ? $next : '';
}
