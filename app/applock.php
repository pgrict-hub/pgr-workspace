<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE — phone app PIN: REMOVED in v3.29 (the Office decided the phone's own screen lock is enough; the phone
 * app now stays signed in through a remembered phone — app/devices.php). These empty functions remain only so that an
 * older file still on the server that calls them keeps working. The table OG_AppLock is left untouched (unused).
 */
const APPLOCK_ENABLED = false;
function applock_is_phone(): bool { return !empty($_SESSION[og_sk('og_mobile')]); }
function applock_forget_session(): void { foreach (['og_unlocked', 'og_lock_ver', 'og_lock_seen'] as $k) unset($_SESSION[og_sk($k)]); }
function applock_state(int $userId): string { return 'open'; }
function applock_gate(int $userId): void {}
function applock_info(int $userId): array { return ['set'=>false, 'setAt'=>null, 'removed'=>true]; }
