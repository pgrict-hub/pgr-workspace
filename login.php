<?php
declare(strict_types=1);
ini_set('display_errors','0');
require_once __DIR__.'/app/auth.php';
og_headers();
og_json_endpoint();
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); og_fail('Use the OG sign-in page.',405); }
    og_session_start();
    $data = og_input();
    og_csrf($data);
    og_reply(og_login($data),'Login successful.');
} catch (Throwable $error) { og_error($error); }
