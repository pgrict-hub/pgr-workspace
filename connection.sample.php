<?php
declare(strict_types=1);
// Save in C:/inetpub/wwwroot/OG/connection.php. IIS hides this file using web.config.
// Fill in the SQL Server name, login and password, then save as connection.php (same folder).
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
return [
    'server' => '',
    'database' => 'PGR-OG',
    'username' => '',
    'password' => '',
    'hrmis_database' => 'OPAD-HRMIS',
    'trust_certificate' => true,
    'encrypt' => false, // Matches the supplied working portal connection.

    // OG v1.1 uses an explicit allowed-user list managed by Super Admins.
    // pgr.gov.admin becomes the initial Super Admin after HRMIS authentication.
    // Old initial_admin_username / allow_self_registration settings are not used.

    // Uses the portal's existing PHP cookie and server-configured session storage.
    // All OG session values are namespaced. No DMTS/portal PHP files are included.
    'session_name' => 'DMTS_COMPAT',
    'reuse_portal_session' => true,
    // null = detect HTTPS automatically; allows HTTP on localhost/dev servers.
    'cookie_secure' => null,
    'idle_timeout' => 7200,

    // DMTS link: each request gets one DMTS tracking code (OG-DNT-YYMMDD-NNN).
    // Uses the same SQL Server and login as above. Set 'dmts_database' => '' to switch the link off.
    'dmts_database' => 'PGR-DMTS',
    'dmts_url' => '/dmts/',   // DMTS folder on this same web server (C:/inetpub/wwwroot/dmts)
    'dmts_username' => '',    // '' = use the OG login above
    'dmts_password' => '',
    'dmts_cheque_procedure' => '[PTO-DISBURSEMENT].dbo.sp_SearchCheques',

    // v4.0.6 — portal service cards (Home). Every line below is OPTIONAL: leave them out and the supplied addresses are used.
    // The cards open the other system in the same tab. ID, PTO Cheque, IT Support and PTO SMS are plain links (that system's own sign-in decides who gets in).
    // DMTS and the older OG Workspace are opened with a one-time sign-in ticket instead (see v4.0.7 below). No password or session id is ever put in a link.
    // 'og_workspace_url'      => 'https://romblon.com.ph/og/index.php/', // public entry address of OG Workspace (kept here for the record)
    // 'og_workspace_internal' => null,   // null = detect (the address is this installation → open the internal OG Workspace view, no loop) · true = always internal · false = always an external link
    // 'service_urls' => [                // only to change an address; http/https only, no user name or password in it
    //     'id'         => 'https://id.romblon.com.ph',
    //     'dmts'       => 'https://track.romblon.com.ph/',
    //     'pto_cheque' => 'https://romblon.com.ph/pto/index.php/',
    //     'it_support' => 'https://support.romblon.com.ph',
    //     'pto_sms'    => 'https://ptosms.romblon.com.ph/',
    // ],
    // v4.3.1 — write 'service_urls' only ONCE, with every address inside it: when a setting is written twice PHP keeps only the last one
    //          (setup_check.php points it out). Without an 'it_support' address, the IT Support card uses the folder support (or itsupport /
    //          it_support) next to this website when it holds IT Support and its pgr_sso.php: https://romblon.com.ph/support/ for wwwroot\support.

    // v4.0.7 — one-time sign-in to DMTS and to the older OG Workspace (the card lands on that system's dashboard, not on its sign-in page). All OPTIONAL.
    // Needs: (1) database/049_pgr_sso_receiver.sql run in SSMS on the DMTS database AND on the older OG Workspace database; it prints one secret for each;
    //        (2) the file sso_receivers/dmts/pgr_sso.php copied into the DMTS folder and sso_receivers/og/pgr_sso.php into the OG Workspace folder;
    //        (3) the two secrets pasted below, and 'sso_issuer' (this website's address). Without a secret the card simply opens that system's normal sign-in page.
    // v4.2.0 — IT Support too: (1) database/054_pgr_sso_receiver_it_support.sql run in SSMS on the IT SUPPORT database (it prints the secret);
    //        (2) sso_receivers/it_support/pgr_sso.php copied into the IT Support folder (next to its index.php); (3) its secret pasted below as 'it_support'.
    //        IT Support's own rules decide who may enter (any HRMIS employee; blocked or archived records are refused there).
    // 'sso_secrets' => [
    //     'dmts'       => 'PASTE-THE-VALUE-PRINTED-ON-THE-DMTS-DATABASE',
    //     'og'         => 'PASTE-THE-VALUE-PRINTED-ON-THE-OG-WORKSPACE-DATABASE',
    //     'it_support' => 'PASTE-THE-VALUE-PRINTED-BY-054-ON-THE-IT-SUPPORT-DATABASE',
    // ],
    // 'sso_issuer' => 'https://romblon.com.ph',   // REQUIRED for the hand-over: this website's address as people type it (scheme + host, no folder, no path). It is written into every ticket. Without it the IT Support and OG Workspace cards (and Administration → DMTS administration) simply open that system's normal sign-in page.
    // 'sso_urls' => [          // only when the receiver file is NOT next to the system's own address (default: DMTS https://track.romblon.com.ph/pgr_sso.php · OG https://romblon.com.ph/og/pgr_sso.php · IT Support https://support.romblon.com.ph/pgr_sso.php)
    //     'dmts'       => 'https://track.romblon.com.ph/pgr_sso.php',
    //     'og'         => 'https://romblon.com.ph/og/pgr_sso.php',
    //     'it_support' => 'https://support.romblon.com.ph/pgr_sso.php',
    // ],
    // v4.0.8 — EXAMPLE: PGR-WORKSPACE in /workspace/ with a copy of DMTS in /dmts2/ (same database as the live DMTS if you like) next to it. Remove the // from these lines and paste your own secret:
    //     'service_urls'     => ['dmts' => 'https://romblon.com.ph/dmts2/'],    // v4.4.0: used only by Administration → DMTS administration (Home has no DMTS card); the copy, not the live site (default https://track.romblon.com.ph/)
    //     'sso_issuer'       => 'https://romblon.com.ph',
    //     'sso_secrets'      => ['dmts' => 'THE-VALUE-PRINTED-BY-049-ON-THE-DMTS-DATABASE'],
    //   and copy sso_receivers/dmts/pgr_sso.php into the dmts2 folder (the receiver is then https://romblon.com.ph/dmts2/pgr_sso.php, found automatically).
    //   Administration → Installation check shows, for each card, the address it opens, where that address comes from, whether the receiver file is in place and the latest hand-overs with the reason for any refusal.
    // v4.0.7 — My Profile digital certificate (.p12): the stored file is sealed with a key derived from this file's server, database and password values.
    // OPTIONAL: set your own long random text here to make that key independent of the database password. Keep it: if the database password or this value is
    // changed later, certificates already stored cannot be opened and people simply add theirs again (nothing else is affected). Never shown anywhere.
    // 'cert_secret' => 'PASTE-A-LONG-RANDOM-TEXT-HERE',
    // 'og_workspace_database' => 'OG',   // name of the OLDER OG Workspace database on this SQL Server (read only): the OG Workspace card is shown only to people who have an active account there
    // v4.6.0 — users, rights and Projects in their own database: off when this line is absent; read README_v4.6.0.md (steps 5a to 8) before you add it.
    // v4.6.1 — Leave and Travel too, once 063 has copied them: from then on never remove this line (Leave and Travel would use the old copy in PGR-DMTS); to go back, copy back the v4.6.0 files (README_v4.6.1.md).
    // 'workspace_database' => 'PGR-WORKSPACE',
];
