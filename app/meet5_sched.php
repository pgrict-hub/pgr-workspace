<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v5.4.0 - Meetings scheduler helpers: recurrence dates, calendar file (.ics), invitation emails. Pure functions (no database).
 * People see Asia/Manila time (UTC+8, no daylight saving); the database and the calendar's RECURRENCE-IDs work from UTC rows.
 * Repeat kinds: 0 none, 1 daily, 2 weekly, 3 monthly. Weekday bitmask: Monday 1, Tuesday 2, Wednesday 4, Thursday 8, Friday 16, Saturday 32, Sunday 64.
 * Mail kinds: 1 invitation, 2 update, 3 cancellation, 4 removed, 5 reminder.
 */
const M5S_MAX_DATES = 50;
const M5S_TZ = 'Asia/Manila';
const M5S_DAYS = [1=>['Monday', 'MO'], 2=>['Tuesday', 'TU'], 4=>['Wednesday', 'WE'], 8=>['Thursday', 'TH'], 16=>['Friday', 'FR'], 32=>['Saturday', 'SA'], 64=>['Sunday', 'SU']];

function m5s_tz(): DateTimeZone { static $z; return $z ??= new DateTimeZone(M5S_TZ); }
function m5s_utc(): DateTimeZone { static $z; return $z ??= new DateTimeZone('UTC'); }
/** A UTC database value ('Y-m-d H:i:s' or ISO) as Manila time. */
function m5s_local(string $utc): DateTimeImmutable { return (new DateTimeImmutable(str_replace('T', ' ', substr($utc, 0, 19)), m5s_utc()))->setTimezone(m5s_tz()); }
function m5s_bit(DateTimeImmutable $d): int { return 1 << ((int)$d->format('N') - 1); }

/** The dates of a meeting: list of ['s'=>UTC start 'Y-m-d\TH:i:s', 'e'=>UTC end, 'local'=>Manila 'Y-m-d H:i'], at most 50, never past one year. */
function m5s_expand(string $firstLocal, int $durationMin, int $kind, ?int $days, ?int $monthDay, ?string $untilLocal, ?int $count): array {
    $first = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $firstLocal, m5s_tz());
    if ($first === false) throw new InvalidArgumentException('Bad start date.');
    $limit = min(M5S_MAX_DATES, $count !== null && $count > 0 ? $count : M5S_MAX_DATES);
    $last = $first->modify('+1 year');
    if ($untilLocal !== null && $untilLocal !== '') {
        $u = DateTimeImmutable::createFromFormat('!Y-m-d', $untilLocal, m5s_tz());
        if ($u !== false && $u->setTime(23, 59, 59) < $last) $last = $u->setTime(23, 59, 59);
    }
    $out = [];
    $add = function (DateTimeImmutable $d) use (&$out, $durationMin): void {
        $s = $d->setTimezone(m5s_utc());
        $out[] = ['s'=>$s->format('Y-m-d\TH:i:s'), 'e'=>$s->modify('+'.$durationMin.' minutes')->format('Y-m-d\TH:i:s'), 'local'=>$d->format('Y-m-d H:i')];
    };
    if ($kind === 0) { $add($first); return $out; }
    if ($kind === 1 || $kind === 2) {
        $mask = $kind === 2 ? (($days ?? 0) & 127 ?: m5s_bit($first)) : 127;
        for ($d = $first; $d <= $last && count($out) < $limit; $d = $d->modify('+1 day')) if ($mask & m5s_bit($d)) $add($d);
        return $out;
    }
    $day = $monthDay ?: (int)$first->format('j');
    for ($m = $first->modify('first day of this month'); $m <= $last && count($out) < $limit; $m = $m->modify('first day of next month')) {
        if ($day > (int)$m->format('t')) continue;   // a month without that day is skipped (as in Zoom)
        $d = $m->setDate((int)$m->format('Y'), (int)$m->format('n'), $day)->setTime((int)$first->format('G'), (int)$first->format('i'));
        if ($d >= $first && $d <= $last) $add($d);
    }
    return $out;
}

/** "Every Monday and Thursday, until Jan 31, 2027" ('' for a one-time meeting). */
function m5s_rule_text(int $kind, ?int $days, ?int $monthDay, ?string $untilLocal, ?int $count): string {
    if ($kind === 0) return '';
    if ($kind === 1) $t = 'Every day';
    elseif ($kind === 2) {
        $names = []; foreach (M5S_DAYS as $bit => [$name]) if ((($days ?? 0) & $bit) !== 0) $names[] = $name;
        $last = array_pop($names);
        $t = 'Every '.($names ? implode(', ', $names).' and ' : '').($last ?? 'week');
    } else $t = 'Every month on day '.(int)$monthDay;
    if ($untilLocal) { $u = DateTimeImmutable::createFromFormat('!Y-m-d', $untilLocal, m5s_tz()); if ($u) return $t.', until '.$u->format('M j, Y'); }
    if ($count) return $t.', '.$count.' times';
    return $t;
}

/* ------------------------------------------------------------------------------------------------ calendar file */
function m5s_ics_text(string $v): string { return str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ["\\\\", '\;', '\,', '\n', '\n', '\n'], $v); }
function m5s_ics_fold(string $line): string {
    if (strlen($line) <= 75) return $line;
    $out = []; $first = true;
    while ($line !== '') { $n = $first ? 75 : 74; $chunk = mb_strcut($line, 0, $n, 'UTF-8'); $out[] = ($first ? '' : ' ').$chunk; $line = substr($line, strlen($chunk)); $first = false; }
    return implode("\r\n", $out);
}
function m5s_ics_time(string $utc): string { return m5s_local($utc)->format('Ymd\THis'); }

/** The calendar file of a meeting. $method REQUEST or CANCEL; $onlyOccurrence = one date (its own VEVENT, with RECURRENCE-ID for a series). */
function m5s_ics(array $room, array $occurrences, string $method, ?array $onlyOccurrence, string $joinUrl, string $organizerEmail, string $hostName): string {
    $cancel = strtoupper($method) === 'CANCEL';
    $series = (int)($room['RepeatKind'] ?? 0) > 0;
    $common = [
        'UID:'.$room['IcsUid'].'@workspace.romblon.com.ph',
        'SEQUENCE:'.(int)($room['IcsSeq'] ?? 0),
        'DTSTAMP:'.gmdate('Ymd\THis\Z'),
        'SUMMARY:'.m5s_ics_text((string)$room['Title']),
        'DESCRIPTION:'.m5s_ics_text('Join: '.$joinUrl."\nMeeting code: ".$room['Code'].(trim((string)($room['Agenda'] ?? '')) !== '' ? "\n\n".$room['Agenda'] : '')),
        'LOCATION:'.m5s_ics_text($joinUrl),
        'URL:'.$joinUrl,
        'ORGANIZER;CN='.str_replace(['"', ';', ':', ','], '', $hostName).':mailto:'.$organizerEmail,
        'STATUS:'.($cancel ? 'CANCELLED' : 'CONFIRMED'),
    ];
    $ev = function (array $extra) use ($common): array { return array_merge(['BEGIN:VEVENT'], $common, $extra, ['END:VEVENT']); };
    $lines = ['BEGIN:VCALENDAR', 'PRODID:-//Provincial Government of Romblon//PGR-WORKSPACE Meetings//EN', 'VERSION:2.0', 'CALSCALE:GREGORIAN', 'METHOD:'.($cancel ? 'CANCEL' : 'REQUEST'),
        'BEGIN:VTIMEZONE', 'TZID:Asia/Manila', 'BEGIN:STANDARD', 'DTSTART:19700101T000000', 'TZOFFSETFROM:+0800', 'TZOFFSETTO:+0800', 'TZNAME:PST', 'END:STANDARD', 'END:VTIMEZONE'];
    $tz = ';TZID=Asia/Manila:';
    if ($onlyOccurrence !== null) {
        $x = ['DTSTART'.$tz.m5s_ics_time((string)$onlyOccurrence['StartsAt']), 'DTEND'.$tz.m5s_ics_time((string)$onlyOccurrence['EndsAt'])];
        if ($series) $x[] = 'RECURRENCE-ID'.$tz.m5s_ics_time((string)$onlyOccurrence['OriginalStart']);
        $lines = array_merge($lines, $ev($x));
    } elseif (!$series) {
        $o = $occurrences[0] ?? null;
        $x = $o ? ['DTSTART'.$tz.m5s_ics_time((string)$o['StartsAt']), 'DTEND'.$tz.m5s_ics_time((string)$o['EndsAt'])] : [];
        $lines = array_merge($lines, $ev($x));
    } else {
        $o = $occurrences[0] ?? null;
        $start = $o ? (string)$o['OriginalStart'] : gmdate('Y-m-d H:i:s');
        $end = gmdate('Y-m-d H:i:s', strtotime(substr($start, 0, 19).' UTC') + 60 * (int)($room['DurationMin'] ?? 60));
        $kind = (int)$room['RepeatKind'];
        $rule = 'RRULE:FREQ='.($kind === 1 ? 'DAILY' : ($kind === 2 ? 'WEEKLY' : 'MONTHLY'));
        if ($kind === 2) { $by = []; foreach (M5S_DAYS as $bit => [, $two]) if (((int)$room['RepeatDays'] & $bit) !== 0) $by[] = $two; $rule .= ';BYDAY='.implode(',', $by); }
        if ($kind === 3) $rule .= ';BYMONTHDAY='.(int)$room['RepeatMonthDay'];
        if (!empty($room['RepeatUntil'])) $rule .= ';UNTIL='.(new DateTimeImmutable($room['RepeatUntil'].' 23:59:59', m5s_tz()))->setTimezone(m5s_utc())->format('Ymd\THis\Z');
        elseif (!empty($room['RepeatCount'])) $rule .= ';COUNT='.(int)$room['RepeatCount'];
        $x = ['DTSTART'.$tz.m5s_ics_time($start), 'DTEND'.$tz.m5s_ics_time($end), $rule];
        if (!$cancel) foreach ($occurrences as $oc) if ((int)$oc['State'] === 1) $x[] = 'EXDATE'.$tz.m5s_ics_time((string)$oc['OriginalStart']);
        $lines = array_merge($lines, $ev($x));
        if (!$cancel) foreach ($occurrences as $oc) {
            if ((int)$oc['State'] === 1 || substr((string)$oc['StartsAt'], 0, 19) === substr((string)$oc['OriginalStart'], 0, 19)) continue;
            $lines = array_merge($lines, $ev(['RECURRENCE-ID'.$tz.m5s_ics_time((string)$oc['OriginalStart']),
                'DTSTART'.$tz.m5s_ics_time((string)$oc['StartsAt']), 'DTEND'.$tz.m5s_ics_time((string)$oc['EndsAt'])]));
        }
    }
    $lines[] = 'END:VCALENDAR';
    return implode("\r\n", array_map('m5s_ics_fold', $lines))."\r\n";
}

/* ------------------------------------------------------------------------------------------------ emails */
function m5s_when(array $o): string {
    $s = m5s_local((string)$o['StartsAt']); $e = m5s_local((string)$o['EndsAt']);
    return $s->format('D, M j, Y, g:i A').' - '.$e->format('g:i A');
}

/** One email of the queue: ['subject','html','text','ics'|null]. Outside invitees get the guest link and the passcode; employees the Workspace link. */
function m5s_mail(array $room, array $invitee, int $kind, ?array $occurrence, array $ctx): array {
    $title = (string)$room['Title'];
    $host = (string)($ctx['host'] ?? '');
    $outside = (int)($invitee['Kind'] ?? 1) === 1;
    $link = rtrim((string)$ctx['base'], '/').'/'.($outside ? 'join.php?c=' : '#meetings/').rawurlencode((string)$room['Code']);
    $occs = $ctx['occurrences'] ?? [];
    $series = (int)($room['RepeatKind'] ?? 0) > 0;
    $shown = $occurrence;
    if ($shown === null) foreach ($occs as $o) if ((int)$o['State'] === 0 && strtotime(substr((string)$o['EndsAt'], 0, 19).' UTC') >= time()) { $shown = $o; break; }
    if ($shown === null) $shown = $occs[0] ?? null;
    $when = $shown ? m5s_when($shown) : '';
    $changed = array_flip($ctx['changed'] ?? []);
    $subject = match ($kind) {
        1 => $host.' invited you: '.$title,
        2 => 'Updated: '.$title,
        3 => 'Cancelled: '.$title.($occurrence ? ' ('.m5s_local((string)$occurrence['StartsAt'])->format('M j, Y').')' : ''),
        4 => 'Removed from: '.$title,
        default => 'Starts in 15 minutes: '.$title,
    };
    $intro = match ($kind) {
        1 => $host.' invited you to a meeting on PGR-WORKSPACE.',
        2 => $host.' changed this meeting.',
        3 => $occurrence ? 'This date of the meeting was cancelled.' : 'This meeting was cancelled.',
        4 => 'You are no longer invited to this meeting.',
        default => 'Your meeting starts in about 15 minutes.',
    };
    $rows = [['Meeting', $title, 'Title']];
    if ($when !== '') $rows[] = ['When', $when, 'Time'];
    if ($series && $occurrence === null) $rows[] = ['Repeats', m5s_rule_text((int)$room['RepeatKind'], $room['RepeatDays'] !== null ? (int)$room['RepeatDays'] : null, $room['RepeatMonthDay'] !== null ? (int)$room['RepeatMonthDay'] : null, $room['RepeatUntil'] ? substr((string)$room['RepeatUntil'], 0, 10) : null, $room['RepeatCount'] !== null ? (int)$room['RepeatCount'] : null), 'Repeat'];
    $rows[] = ['Host', $host, ''];
    if (trim((string)($room['Agenda'] ?? '')) !== '') $rows[] = ['Agenda', (string)$room['Agenda'], 'Agenda'];
    $rows[] = ['Meeting code', (string)$room['Code'], ''];
    if ($outside && (string)($ctx['passcode'] ?? '') !== '') $rows[] = ['Passcode', (string)$ctx['passcode'], 'Passcode'];
    $details = !in_array($kind, [3, 4], true) || $kind === 3;   // a cancellation still says what was cancelled
    $join = in_array($kind, [1, 2, 5], true);

    $font = 'font-family:Arial,Helvetica,sans-serif;color:#1f2a37;font-size:15px;line-height:1.5';
    $h = '<div style="'.$font.'"><p style="margin:0 0 12px">Hello '.og_html((string)($invitee['Name'] ?? '')).',</p><p style="margin:0 0 16px">'.og_html($intro).'</p>';
    $t = 'Hello '.($invitee['Name'] ?? '').",\n\n".$intro."\n\n";
    if ($details && $kind !== 4) {
        $h .= '<div style="border:1px solid #e2e7ee;border-radius:6px;padding:14px 16px;margin:0 0 16px">';
        foreach ($rows as [$label, $value, $key]) {
            $mark = $kind === 2 && $key !== '' && isset($changed[$key]);
            $h .= '<div style="margin:0 0 6px"><span style="color:#4b5768;display:inline-block;min-width:110px">'.og_html($label).'</span> <strong>'.nl2br(og_html($value)).'</strong>'
                .($mark ? ' <span style="background:#fbf3db;color:#6b4a00;border-radius:3px;padding:0 6px;font-size:12px">Changed</span>' : '').'</div>';
            $t .= $label.': '.$value.($mark ? '  (Changed)' : '')."\n";
        }
        if (!$outside) { $h .= '<div style="margin:8px 0 0;color:#4b5768;font-size:13px">No passcode needed when you are signed in to Workspace.</div>'; $t .= "No passcode needed when you are signed in to Workspace.\n"; }
        $h .= '</div>';
        $t .= "\n";
    }
    if ($join) {
        $h .= '<p style="margin:0 0 8px"><a href="'.og_html($link).'" style="background:#1a5fb4;color:#fff;padding:10px 18px;border-radius:5px;text-decoration:none;display:inline-block;font-weight:bold">Join meeting</a></p>'
            .'<p style="margin:0 0 16px;font-size:13px;color:#4b5768">Or open this link: <a href="'.og_html($link).'" style="color:#1a5fb4">'.og_html($link).'</a></p>';
        $t .= 'Join meeting: '.$link."\n\n";
    }
    $h .= '<p style="margin:16px 0 0;font-size:12px;color:#596577">Sent by PGR-WORKSPACE for '.og_html($host).'.</p></div>';
    $t .= 'Sent by PGR-WORKSPACE for '.$host.".\n";

    $organizer = (string)($ctx['organizer'] ?? '');
    $ics = match ($kind) {
        1, 2 => m5s_ics($room, $occs, 'REQUEST', null, $link, $organizer, $host),
        3 => m5s_ics($room, $occs, 'CANCEL', $occurrence, $link, $organizer, $host),
        4 => m5s_ics($room, $occs, 'CANCEL', null, $link, $organizer, $host),
        default => null,
    };
    return ['subject'=>$subject, 'html'=>$h, 'text'=>$t, 'ics'=>$ics];
}
