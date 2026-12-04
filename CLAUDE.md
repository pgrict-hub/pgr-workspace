# PGR-WORKSPACE - project notes for Claude Code

PGR-WORKSPACE (https://workspace.romblon.com.ph) is the employees' app of the Provincial Government of Romblon: Leave and Travel requests, approvals, My DTR, My Profile, Tracking System, Projects, Chats, Certificate of Attendance, PTO Cheque Inquiry, and one-click sign-in to IT Support and the older OG Workspace. It also runs as an installed phone app (mobile.php). DMTS2 and DMTS are separate systems that are still maintained.

- Overview diagram: https://claude.ai/artifact/Cb2UmjkhahJvLApej7wdE1
- Release notes and rollback guide (Nov 27-28, 2026): https://claude.ai/artifact/92TSRowuaHPqv6VBXWkD7w

## Never

- Never read, print or edit connection.php (credentials). connection.sample.php shows the setting names.
- Never write to OPAD-HRMIS, OPAD-DTR, OPAD-FINGERPRINT or any PTO database. Workspace's own data is in [PGR-WORKSPACE] and [PGR-OG] (OGFB_ tables, e.g. the email settings, live in PGR-OG and are shared with the older OG app).
- Never put a .claude folder, .json, .sql or other plain files in this folder: it is the live web root, and IIS serves .json files to anyone. (.md files are not served.)
- Never deploy without a backup of every file you change.

## Layout

- index.php: sign-in page (HRMIS password + emailed code, Forgot password); when signed in it serves dashboard.php at the site's own address (no page names in the address bar, screens are #routes).
- dashboard.php + assets/og.js: the desktop shell (Vue 3, components registered through window.OG_PLUGINS). Routing: og.js go(), allowed(), VIEW_MODULE(), moduleOf(), pageTitle.
- mobile.php + assets/mobile.js: the phone app; sw.php the service worker, manifest.php the app manifest.
- app/core.php: database (og_db 'main' | 'hrmis', og_one/og_all/og_exec, og_tx), og_fail / og_reply / og_error, session, CSRF (og_csrf), og_audit (account history table og_audit).
- app/auth.php: og_user() (every signed-in request; also the emailed-code gate via app/otp.php), HRMIS login (UsersProfileLoad_AssemblyLogin1, read only), og_sync_login.
- app/services.php: the Home cards (PGR_SERVICE_CARDS); api.php?action=services returns them (desktop Home and phone Services both use it).
- app/access.php: module rights (PGR_ModuleAccess, PGR_SCRIPT_MODULES gates folders); root .php endpoints are not module-gated.
- Leave/Travel: assets/workflow.js (og-workflow), app/wf_*.php; travel itinerary app/wf_itinerary.php, wf_itin_print.php, wf_itin_pdf.php (TCPDF, P12 signing).
- Others: app/otp.php (emailed code), app/password.php (change password), app/forgot.php, app/cheques.php + cheques/api.php (PTO cheque search, read only), app/sso.php (one-time sign-in tickets), app/mailer.php (outgoing email, settings in OGFB_Settings).

## Conventions

- Version comments: each change is tagged in comments (v4.9.x). Keep the style: a short header comment saying what and why.
- Several files contain non-ASCII characters. Edit them byte-safely: when patching with a script, read and write as latin1 and keep inserted text ASCII; keep the existing line endings (some files are CRLF, some LF); after a change compare the count of bytes above 127 before and after, and check that PHP files still start with "<?p" (no BOM).
- JSON endpoints: og_headers(); og_json_endpoint(); og_session_start(); og_input(); og_csrf($data); og_user(); og_release_session(); then og_reply(...) inside try / catch og_error().
- Script tags use ?v=<version>.<filemtime> cache busting; the phone app's files are versioned by app/pwa.php og_pwa_asset().

## Deploy routine

1. Copy the files to change into C:\dev-backups\build\<task>\ and edit them there.
2. Check: C:\php\php.exe -l on each PHP file, node --check on each JS file; offline tests with stubs; never run HRMIS / PTO procedures that change data.
3. Back up the live files to C:\dev-backups\prod-originals-<yyyymmdd>\workspace\before-<task>\ (same relative paths).
4. Copy the build files to Z:\workspace, run php -l on the live copies, and check the site answers (curl the page / endpoint; unauthenticated requests should get 401 / 419, not 500).
5. Test UI changes on a local copy under C:\inetpub\wwwroot\dmts2\<testdir>\ (http://localhost/dmts2/<testdir>/index.html) with mocked fetch, then delete the test folder.
6. Record the change (files, backup folder, rollback) in the release notes doc.
