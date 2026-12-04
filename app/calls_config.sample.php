<?php
/*
 * PGR-WORKSPACE — calls (voice / video inside Chats): STUN / TURN settings.  SAMPLE — not read by the application.
 *
 * HOW TO USE: copy this file to  app/calls_config.php  (same folder) and edit the copy. The application reads
 * app/calls_config.php only if it exists. That file is never part of an update package, so installing a new version
 * never overwrites your settings. Keep it private (it may hold a TURN secret): the app folder is hidden from the web
 * by web.config, the file is PHP (the web server runs it and never shows its text), and it prints nothing.
 *
 * WITHOUT app/calls_config.php: calls are ON and use direct connections only (no STUN, no TURN). That works between
 * computers that can reach each other directly (the same office network / VPN). When the two computers cannot reach
 * each other, the call ends with "The call could not connect" (never endless ringing). To make calls work across
 * networks (home internet, mobile data, strict firewalls) IT must provide a TURN relay (for example coturn on a server
 * the Provincial Government controls) and fill in the "turn" part below. Nothing public is built in.
 *
 * Media never passes through the PGR-WORKSPACE server. With a TURN relay it passes through the relay (encrypted end
 * to end by WebRTC, DTLS-SRTP); without one it goes directly between the two browsers.
 *
 * The browser needs a secure page (https://) for the microphone and camera; http://localhost works for testing.
 */
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

return [
    // false switches calls off for everyone (the call buttons say so); chats keep working.
    'enabled' => true,

    // STUN: lets a browser learn its public address (helps when both sides are behind simple NAT routers).
    // Example: ['stun:turn.example.gov.ph:3478'] — leave empty for direct connections only.
    'stun' => [],

    'turn' => [
        // 'off'       no relay (default)
        // 'static'    one fixed username / password for the relay (simple; the password reaches the browsers of the
        //             two people in a call, so prefer 'turn-rest')
        // 'turn-rest' short-lived credentials: the server and the relay share a secret (coturn: use-auth-secret,
        //             static-auth-secret=<secret>); PGR-WORKSPACE gives each person in a call a username
        //             "<expiry>:pgr-<user>-c<call>" and an HMAC-SHA1 password valid for 'ttl' seconds. The secret never
        //             leaves this server.
        'mode' => 'off',
        // Examples: ['turn:turn.example.gov.ph:3478?transport=udp', 'turn:turn.example.gov.ph:3478?transport=tcp',
        //            'turns:turn.example.gov.ph:5349?transport=tcp']
        'urls' => [],
        'username' => '',      // 'static' only
        'credential' => '',    // 'static' only
        'secret' => '',        // 'turn-rest' only: the relay's static-auth-secret (at least 16 characters)
        'ttl' => 3600,         // 'turn-rest' only: seconds a credential stays valid (600 … 86400)
    ],

    // true = always go through the TURN relay (hides each person's network address from the other); needs 'turn'.
    'relay_only' => false,
];
