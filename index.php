<?php
declare(strict_types=1);
ini_set('display_errors','0');
require_once __DIR__.'/app/auth.php';
require_once __DIR__.'/app/pwa.php';
og_headers();
/** v4.9.1: the signed-in person gets PGR-WORKSPACE at the site's own address - no page name in the address bar. */
function ws_open_app(string $next): never {
    if (str_starts_with($next, 'mobile.php')) { header('Location: '.$next); exit; }
    $hash = str_starts_with($next, '#') ? $next : (str_starts_with($next, 'dashboard.php#') ? substr($next, 13) : '');
    if ($next !== '') { header('Location: ./'.$hash, true, 302); header('Cache-Control: no-store'); exit; }   // drops ?next= from the address
    require __DIR__.'/dashboard.php';
    exit;
}
$pageError=''; $token=''; $otp=[];   // v4.9.0: $otp = the sign-in code step
$next = og_safe_next(is_string($_GET['next'] ?? null) ? $_GET['next'] : '');   // return to this screen after signing in (OG's own pages only; a non-text value is simply ignored)
// An address such as https://romblon.com.ph/og/index.php/ (a slash or more after the script) makes every relative link, script and redirect resolve BELOW index.php.
// Go to the clean address first; the own-script name is checked, nothing from the query is copied except the already-validated return screen.
$uriPath = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH); $scriptName = (string)($_SERVER['SCRIPT_NAME'] ?? '');
if (preg_match('#^/[A-Za-z0-9_./~-]*index\.php$#', $scriptName) && strncasecmp($uriPath, $scriptName.'/', strlen($scriptName) + 1) === 0) {
    header('Location: '.$scriptName.($next !== '' ? '?next='.rawurlencode($next) : ''), true, 302); header('Cache-Control: no-store'); exit;
}
// v4.9.1: ".../index.php" typed or bookmarked: the same page at the folder's own address
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && $scriptName !== '' && strcasecmp($uriPath, $scriptName) === 0) {
    $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ./'.($qs !== '' ? '?'.$qs : ''), true, 302); header('Cache-Control: no-store'); exit;
}
try {
    og_session_start();
    // A remembered phone (v3.29) goes straight back to the phone app, which signs it in again.
    if (str_starts_with($next, 'mobile.php') && empty($_SESSION[og_sk('og_user_id')]) && ogdev_current()) { og_release_session(); header('Location: '.$next); exit; }
    if (!empty($_SESSION[og_sk('og_user_id')]) || og_portal_identity()) {
        try { og_user(); og_release_session(); ws_open_app($next); }
        catch (OgError $error) {
            if ($error->status !== 401) $pageError=$error->getMessage();
        }
    }
    $otpUser = otp_pending_user();   // v4.9.0: signed in with HRMIS (or by the portal), waiting for the emailed code
    if ($otpUser) {
        $otp = otp_page_state($otpUser);
        if (!$otp) { og_release_session(); ws_open_app($next); }   // trusted meanwhile
    }
    $token=$_SESSION[og_sk('og_csrf')];
} catch (Throwable $error) { $pageError=$error instanceof OgError ? $error->getMessage() : 'PGR-WORKSPACE could not start. Check the private PHP log.'; }
og_release_session();
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Sign in · PGR-WORKSPACE</title><link rel="icon" href="assets/logo.png"><?=og_pwa_head()?><link rel="stylesheet" href="assets/tokens.css?v=4.4.0.<?= @filemtime(__DIR__.'/assets/tokens.css') ?>"><link rel="stylesheet" href="assets/workspace.css?v=4.4.0.<?= @filemtime(__DIR__.'/assets/workspace.css') ?>"><script>(function(){try{var d=document.documentElement,s=localStorage;var t=s.getItem("og.textSize"),f=s.getItem("og.font");if(t==="comfortable")d.setAttribute("data-text","comfortable");if(f==="segoe"||f==="system")d.setAttribute("data-font",f);}catch(e){}})();</script><script defer src="assets/login.js?v=4.4.0.<?= @filemtime(__DIR__.'/assets/login.js') ?>"></script></head>
<body><main class="login"><section class="login-card">
<div class="login-brand"><img src="assets/logo.png" alt="Provincial seal"><div><strong>PGR-WORKSPACE</strong><span>Office of the Governor · Province of Romblon</span></div></div>
<?php if ($otp): ?>
<h1>Enter the sign-in code</h1><p class="muted">We emailed a 6-digit code to <b><?=og_html($otp['to'])?></b>. It works for 10 minutes. After you enter it, this device will not ask again for 24 hours.</p>
<form id="otpForm">
<label class="field">Sign-in code<input id="otpCode" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" required autofocus></label>
<input type="hidden" name="csrf" value="<?=og_html($token)?>">
<input type="hidden" name="next" id="next" value="<?=og_html($next)?>">
<button class="btn primary lg" id="otpGo" type="submit">Verify and continue</button>
<p class="form-error" id="otpError" role="alert"><?=og_html($otp['error'] ?: $pageError)?></p>
<p class="muted" id="otpNote" role="status">Check your Spam folder if it is not in your inbox.</p>
<p class="otp-links"><button type="button" class="btn ghost" id="otpResend">Send a new code</button> <button type="button" class="btn ghost" id="otpCancel">Use another account</button></p>
</form>
<script defer src="assets/otp.js?v=4.9.0.<?= @filemtime(__DIR__.'/assets/otp.js') ?>"></script>
<?php else: ?>
<div id="loginBox"><h1>Sign in</h1><p class="muted">Use your HRMIS account — the same one you use in the employee portal.</p>
<form id="loginForm">
<label class="field">HRMIS username<input name="username" autocomplete="username" required maxlength="150" autofocus></label>
<label class="field">Password<span class="password-field"><input id="password" aria-label="Password" name="password" type="password" autocomplete="current-password" required maxlength="1024"><button type="button" id="showPassword" aria-label="Show password" aria-pressed="false">Show</button></span></label>
<p class="login-forgot"><button type="button" class="link-btn" id="forgotOpen">Forgot password?</button></p>
<input type="hidden" name="csrf" value="<?=og_html($token)?>">
<input type="hidden" name="next" id="next" value="<?=og_html($next)?>">
<button class="btn primary lg" id="signIn" type="submit" <?=$token===''?'disabled':''?>>Continue</button>
<p class="form-error" id="loginError" role="alert"><?=og_html($pageError)?></p>
</form></div>
<div id="forgotBox" hidden>
<h1>Forgot password</h1><p class="muted">Enter your HRMIS username and the email address saved in HRMIS. We will email a code that signs you in. Your password stays the same; to get a new one, ask the HR or ICT office.</p>
<form id="forgotForm" novalidate>
<label class="field">HRMIS username<input id="fpUser" name="username" autocomplete="username" required maxlength="150"></label>
<label class="field">Email address in HRMIS<input id="fpEmail" name="email" type="email" autocomplete="email" required maxlength="254"></label>
<button class="btn primary lg" id="fpSend" type="submit" <?=$token===''?'disabled':''?>>Email me a code</button>
<p class="form-error" id="fpError" role="alert"></p>
</form>
<form id="forgotCodeForm" hidden novalidate>
<p class="muted" id="fpSent" role="status"></p>
<label class="field">Code from the email<input id="fpCode" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]*" maxlength="6" required></label>
<button class="btn primary lg" id="fpGo" type="submit">Verify and sign in</button>
<p class="form-error" id="fpCodeError" role="alert"></p>
<p class="otp-links"><button type="button" class="btn ghost" id="fpResend">Send a new code</button></p>
</form>
<p class="login-forgot"><button type="button" class="link-btn" id="forgotBack">Back to sign in with a password</button></p>
</div>
<script defer src="assets/forgot.js?v=4.9.3.<?= @filemtime(__DIR__.'/assets/forgot.js') ?>"></script>
<?php endif; ?>
<p class="foot">A PGR-WORKSPACE administrator must give your account access before you can sign in.<br>Serbisyong may puso.</p>
</section></main><noscript>Enable JavaScript to sign in.</noscript></body></html>
