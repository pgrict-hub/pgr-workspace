<?php
declare(strict_types=1);
/* PGR-WORKSPACE — web app manifest (served by PHP so IIS needs no new file type). No personal data. */
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
echo json_encode([
    'id'=>'./mobile.php',
    'name'=>'PGR-WORKSPACE',
    'short_name'=>'PGR-WORKSPACE',
    'description'=>'Office of the Governor, Province of Romblon — work on the go.',
    'lang'=>'en-PH',
    'start_url'=>'./mobile.php#work',
    'scope'=>'./',
    'display'=>'standalone',
    'orientation'=>'portrait',
    'background_color'=>'#F6F7F9',
    'theme_color'=>'#F6F7F9',
    'icons'=>[
        ['src'=>'assets/icons/icon-192.png', 'sizes'=>'192x192', 'type'=>'image/png', 'purpose'=>'any'],
        ['src'=>'assets/icons/icon-512.png', 'sizes'=>'512x512', 'type'=>'image/png', 'purpose'=>'any'],
        ['src'=>'assets/icons/maskable-512.png', 'sizes'=>'512x512', 'type'=>'image/png', 'purpose'=>'maskable'],
    ],
    'shortcuts'=>[
        ['name'=>'My work', 'url'=>'./mobile.php#work', 'icons'=>[['src'=>'assets/icons/icon-192.png', 'sizes'=>'192x192']]],
        ['name'=>'Alerts', 'url'=>'./mobile.php#alerts', 'icons'=>[['src'=>'assets/icons/icon-192.png', 'sizes'=>'192x192']]],
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
