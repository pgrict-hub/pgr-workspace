<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.1.1 — the Travel Order's links to the rest of PGR-WORKSPACE, in one place:
 *   - the `philippines` PSGC address tables (read the way Job Orders reads them: lookup login, OG login, then Windows authentication),
 *   - the letterhead and the Governor's PNPKI certificate kept in Job Orders → Settings,
 *   - the mailer (Administration → Outgoing email, or the smtp_* keys of connection.php).
 * joborders.php and mailer.php are loaded only when needed and are never changed by the Travel Order. The files that use these
 * functions load this file only when wf_psgc_conn() is not defined yet (the development test runner defines all of them itself).
 */

/** The `philippines` database connection, or null when it cannot be read (the travel form then takes typed places). */
function wf_psgc_conn(): mixed {
    try {
        if (!function_exists('jo_psgc_db')) require_once __DIR__.'/joborders.php';
        $c = jo_psgc_db();
        return $c ?: null;
    } catch (Throwable $e) { error_log('PGR travel places: '.get_class($e).' '.$e->getMessage()); return null; }
}

/** Whether Job Orders is installed (its settings table exists). Not installed: Job Orders' defaults and no certificate. */
function wf_to_jo_installed(): bool {
    $r = og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.OGJO_Settings', N'U') IS NULL THEN 0 ELSE 1 END AS x");
    return $r !== null && (int)$r['x'] === 1;
}
/**
 * The letterhead lines and the Governor's name kept in Job Orders → Settings (Job Orders' defaults when it has none or is not installed).
 * When Job Orders is installed but its settings cannot be read, this throws: the Travel Order PDF is then not made (it is saved for good
 * once made), and the next open or send tries again.
 */
function wf_to_letterhead(): array {
    $out = WF_TO_LETTERHEAD_DEFAULTS;
    if (!wf_to_jo_installed()) return $out;
    if (!function_exists('jo_settings')) require_once __DIR__.'/joborders.php';
    $s = jo_settings();
    foreach (array_keys($out) as $k) if (trim((string)($s[$k] ?? '')) !== '') $out[$k] = (string)$s[$k];
    return $out;
}
/** The Governor's PNPKI certificate on file in Job Orders → Settings (as jo_cert_material() gives it), null when none; throws as above. */
function wf_to_cert(): ?array {
    if (!wf_to_jo_installed()) return null;
    if (!function_exists('jo_cert_material')) require_once __DIR__.'/joborders.php';
    return jo_cert_material();
}
/** The mail settings for Travel Orders: ['on'=>bool, 'why'=>reason when off, 'config'=>og_mail_config() without Facility Scheduler's BCC]. */
function wf_to_mail_config(): array {
    try {
        if (!function_exists('og_mail_config')) require_once __DIR__.'/mailer.php';
        $c = og_mail_config();
        if (!empty($c['password_unreadable'])) return ['on'=>false, 'why'=>'The stored mail password can no longer be read. Enter it again in Administration → Outgoing email.', 'config'=>null];
        if (!og_mail_enabled()) return ['on'=>false, 'why'=>'Email is switched off (Administration → Outgoing email).', 'config'=>null];
        $c['bcc'] = '';   // Facility Scheduler's copy address is for bookings, not for Travel Orders
        if (($c['source'] ?? '') === 'connection' && trim((string)(og_config()['mail_from_name'] ?? '')) === '') $c['from_name'] = 'Office of the Governor, Romblon';
        return ['on'=>true, 'why'=>'', 'config'=>$c];
    } catch (Throwable $e) { error_log('PGR Travel Order mail settings: '.get_class($e)); return ['on'=>false, 'why'=>'The mail settings could not be read.', 'config'=>null]; }
}
/** Sends one email through the PGR-WORKSPACE mailer (PHPMailer, bundled). ['status'=>'sent'|'failed'|'off', 'error'=>, 'hint'=>]. */
function wf_to_mail_send(string $to, string $subject, string $html, string $text, array $attachments, array $config): array {
    if (!function_exists('og_send_mail')) require_once __DIR__.'/mailer.php';
    return og_send_mail($to, $subject, $html, $text, $attachments, $config);
}
