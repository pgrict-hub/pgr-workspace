<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v3.29 — working hours for the Documents (DMTS) "not received" alert.
 * Rule (agreed with the user): a document that was released (sent) and has not been received after 48 WORKING hours
 * triggers an alert. Working time = Monday to Friday, 08:00 to 17:00, Asia/Manila. Weekends, holidays and the hours
 * outside 08:00–17:00 do not count. (Public holidays are NOT excluded — a DBA/admin can add them to DMH_HOLIDAYS later.)
 *
 * DMTS stores its times as local Manila wall-clock time (GETDATE() on the DMTS server); the current time comes from
 * PHP's UTC clock and is converted to Manila here. Pure functions — no database access in this file.
 */

const DMH_TZ = 'Asia/Manila';
const DMH_WORK_START = '08:00';
const DMH_WORK_END = '17:00';
const DMH_WORK_DAYS = [1, 2, 3, 4, 5];                 // ISO-8601 weekday numbers: Monday … Friday
const DMH_WAIT_HOURS = 48;                              // working hours before "not yet received" is alerted
const DMH_WAIT_MINUTES = DMH_WAIT_HOURS * 60;
const DMH_HOLIDAYS = [];                                // 'YYYY-MM-DD' dates to exclude (empty until the office lists them)

/** Working minutes between two instants (UTC or any zone; both are converted to Manila). Zero when $to is not after $from. */
function dmh_working_minutes(DateTimeInterface $from, DateTimeInterface $to): int {
    $tz = new DateTimeZone(DMH_TZ);
    $a = (new DateTimeImmutable('@'.$from->getTimestamp()))->setTimezone($tz);
    $b = (new DateTimeImmutable('@'.$to->getTimestamp()))->setTimezone($tz);
    if ($b <= $a) return 0;
    $total = 0;
    $day = $a->setTime(0, 0);
    while ($day < $b) {
        $key = $day->format('Y-m-d');
        if (in_array((int)$day->format('N'), DMH_WORK_DAYS, true) && !in_array($key, DMH_HOLIDAYS, true)) {
            $start = $day->setTime(8, 0)->getTimestamp();
            $end = $day->setTime(17, 0)->getTimestamp();
            $s = max($start, $a->getTimestamp());
            $e = min($end, $b->getTimestamp());
            if ($e > $s) $total += intdiv($e - $s, 60);
        }
        $day = $day->modify('+1 day');
    }
    return $total;
}

/** A DMTS timestamp (local Manila wall-clock text, e.g. "2026-10-07 14:22:10") as a DateTimeImmutable in Manila. */
function dmh_dmts_time(string $local): ?DateTimeImmutable {
    $s = substr(trim($local), 0, 19);
    if ($s === '') return null;
    try { return new DateTimeImmutable($s, new DateTimeZone(DMH_TZ)); } catch (Throwable) { return null; }
}

/**
 * Has a release waited 48 working hours? $releasedLocal = the DMTS release time (Manila wall clock); $now = instant (UTC by default).
 * Returns ['minutes' => working minutes, 'due' => bool].
 */
function dmh_waiting(string $releasedLocal, ?DateTimeInterface $now = null): array {
    $at = dmh_dmts_time($releasedLocal);
    if ($at === null) return ['minutes' => 0, 'due' => false];
    $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $m = dmh_working_minutes($at, $now);
    return ['minutes' => $m, 'due' => $m >= DMH_WAIT_MINUTES];
}

/** Manila calendar day of "now" as Ymd — the daily bucket for alert dedupe. */
function dmh_day_key(?DateTimeInterface $now = null): string {
    $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
    return (new DateTimeImmutable('@'.$now->getTimestamp()))->setTimezone(new DateTimeZone(DMH_TZ))->format('Ymd');
}
