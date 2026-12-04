<?php
declare(strict_types=1);
/* PGR-WORKSPACE — the phone PIN was removed in v3.29. Kept so an older phone app still open answers "open". */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
og_headers();
og_json_endpoint();
try {
    og_session_start();
    $user = og_user();
    og_release_session();
    og_reply(['state'=>'open', 'idle'=>0, 'length'=>6, 'user'=>['name'=>(string)$user['full_name'], 'position'=>(string)($user['position'] ?? '')]]);
} catch (Throwable $e) { og_error($e); }
