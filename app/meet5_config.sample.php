<?php
/*
 * PGR-WORKSPACE v5.0.0 Meetings - copy this file to app/meet5_config.php on the server and fill it in. Never commit the real file.
 * livekit_url  the address browsers connect to: wss:// + the meeting hostname (DNS only in Cloudflare, not proxied), e.g. wss://meet.romblon.com.ph
 * api_url      where PHP reaches LiveKit's server API on the same machine: http://127.0.0.1:7880
 * api_key      the key name in livekit.yaml (keys:)
 * api_secret   the secret for that key, at least 32 characters (make one with: php -r "echo bin2hex(random_bytes(32));")
 * total_max    people in all meetings together; above it nobody new gets in (100 per meeting is fixed in the database)
 */
return [
    'livekit_url' => 'wss://meet.example.gov.ph',
    'api_url'     => 'http://127.0.0.1:7880',
    'api_key'     => 'pgr-workspace',
    'api_secret'  => 'CHANGE-ME-64-hex-characters',
    'total_max'   => 150,
];
