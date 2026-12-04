<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE — the "usual next office" check before a document is sent (v3.29) was REMOVED in v4.4.0 (field request: "remove the
 * restrictions of sending to designated next office, it should be open in sending to all different office").
 *
 * A document can be sent to any office from Scan Document → Send outgoing, the Send dialog and the phone app: nothing warns, asks for a
 * confirmation or refuses it. GET dmts/insights.php?action=route_check and mobile/dmts.php?action=route_check stay only for a screen that
 * was opened before the update; they always answer "not unusual". The routing rules of the Tracking System itself (where a document is,
 * who may receive it) are unchanged (app/dmts_route.php).
 */
require_once __DIR__.'/dmts_insights.php';

/** Always "not unusual" (kept for screens opened before v4.4.0). $ctx, $sub: as before; nothing is read from the database. */
function dmrc_check(array $ctx, string $code, string $dest, bool $sub): array {
    return ['usual'=>null, 'samples'=>0, 'unusual'=>false, 'message'=>'', 'dest'=>mb_substr(trim($dest), 0, 60), 'code'=>mb_substr(trim($code), 0, 100)];
}
