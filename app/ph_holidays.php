<?php
declare(strict_types=1);
/*
 * Philippine national holidays (v4.7.4) for My DTR and anything else that needs them.
 *   ph_holidays($year) -> ['YYYY-MM-DD' => ['name'=>..., 'type'=>'regular'|'special'|'special_working', 'source'=>...]], plus ph_holiday_basis($year).
 *
 * Years with an official list (the yearly proclamation and the separate Eid / one-time proclamations) are written out below exactly as
 * proclaimed. Any other year falls back to the holidays FIXED BY LAW (RA 9492 / EO 292 as amended; RA 10966 for 8 December), with
 * Holy Week worked out from Easter; one-time declarations of those years (Chinese New Year, Black Saturday, Eid, elections, ...) are not known.
 * To add a year or a later proclamation (for example Eid'l Fitr / Eid'l Adha 2027, or a local Romblon holiday), add its lines to PH_HOLIDAYS_OFFICIAL.
 */

const PH_HOLIDAYS_OFFICIAL = [
    2025 => [
        'source' => 'Proclamation No. 727, s. 2024 (and Nos. 729, 839, 878, 911)',
        'days' => [
            '2025-01-01' => ['New Year\'s Day', 'regular'],
            '2025-01-29' => ['Chinese New Year', 'special'],
            '2025-02-25' => ['EDSA People Power Revolution Anniversary', 'special_working'],
            '2025-04-01' => ['Eid\'l Fitr', 'regular', 'Proclamation No. 839, s. 2025'],
            '2025-04-09' => ['Araw ng Kagitingan', 'regular'],
            '2025-04-17' => ['Maundy Thursday', 'regular'],
            '2025-04-18' => ['Good Friday', 'regular'],
            '2025-04-19' => ['Black Saturday', 'special'],
            '2025-05-01' => ['Labor Day', 'regular'],
            '2025-05-12' => ['National and Local Elections', 'special', 'Proclamation No. 878, s. 2025'],
            '2025-06-06' => ['Eid\'l Adha', 'regular', 'Proclamation No. 911, s. 2025'],
            '2025-06-12' => ['Independence Day', 'regular'],
            '2025-07-27' => ['Iglesia ni Cristo Founding Anniversary', 'special', 'Proclamation No. 729, s. 2024'],
            '2025-08-21' => ['Ninoy Aquino Day', 'special'],
            '2025-08-25' => ['National Heroes Day', 'regular'],
            '2025-10-31' => ['All Saints\' Day Eve', 'special'],
            '2025-11-01' => ['All Saints\' Day', 'special'],
            '2025-11-30' => ['Bonifacio Day', 'regular'],
            '2025-12-08' => ['Feast of the Immaculate Conception of Mary', 'special'],
            '2025-12-24' => ['Christmas Eve', 'special'],
            '2025-12-25' => ['Christmas Day', 'regular'],
            '2025-12-30' => ['Rizal Day', 'regular'],
            '2025-12-31' => ['Last Day of the Year', 'special'],
        ],
    ],
    2026 => [
        'source' => 'Proclamation No. 1006, s. 2025 (and Nos. 1189, 1264, s. 2026)',
        'days' => [
            '2026-01-01' => ['New Year\'s Day', 'regular'],
            '2026-02-17' => ['Chinese New Year', 'special'],
            '2026-02-25' => ['EDSA People Power Revolution Anniversary', 'special_working'],
            '2026-03-20' => ['Eid\'l Fitr', 'regular', 'Proclamation No. 1189, s. 2026'],
            '2026-04-02' => ['Maundy Thursday', 'regular'],
            '2026-04-03' => ['Good Friday', 'regular'],
            '2026-04-04' => ['Black Saturday', 'special'],
            '2026-04-09' => ['Araw ng Kagitingan', 'regular'],
            '2026-05-01' => ['Labor Day', 'regular'],
            '2026-05-27' => ['Eid\'l Adha', 'regular', 'Proclamation No. 1264, s. 2026'],
            '2026-06-12' => ['Independence Day', 'regular'],
            '2026-08-21' => ['Ninoy Aquino Day', 'special'],
            '2026-08-31' => ['National Heroes Day', 'regular'],
            '2026-11-01' => ['All Saints\' Day', 'special'],
            '2026-11-02' => ['All Souls\' Day', 'special'],
            '2026-11-30' => ['Bonifacio Day', 'regular'],
            '2026-12-08' => ['Feast of the Immaculate Conception of Mary', 'special'],
            '2026-12-24' => ['Christmas Eve', 'special'],
            '2026-12-25' => ['Christmas Day', 'regular'],
            '2026-12-30' => ['Rizal Day', 'regular'],
            '2026-12-31' => ['Last Day of the Year', 'special'],
        ],
    ],
    2027 => [   // Eid'l Fitr and Eid'l Adha 2027 are proclaimed separately later in the year: add them here when they are
        'source' => 'Proclamation No. 1427, s. 2026',
        'days' => [
            '2027-01-01' => ['New Year\'s Day', 'regular'],
            '2027-02-06' => ['Chinese New Year', 'special'],
            '2027-02-25' => ['EDSA People Power Revolution Anniversary', 'special_working'],
            '2027-03-25' => ['Maundy Thursday', 'regular'],
            '2027-03-26' => ['Good Friday', 'regular'],
            '2027-03-27' => ['Black Saturday', 'special'],
            '2027-04-09' => ['Araw ng Kagitingan', 'regular'],
            '2027-05-01' => ['Labor Day', 'regular'],
            '2027-06-12' => ['Independence Day', 'regular'],
            '2027-08-21' => ['Ninoy Aquino Day', 'special'],
            '2027-08-30' => ['National Heroes Day', 'regular'],
            '2027-11-01' => ['All Saints\' Day', 'special'],
            '2027-11-02' => ['All Souls\' Day', 'special'],
            '2027-11-30' => ['Bonifacio Day', 'regular'],
            '2027-12-08' => ['Feast of the Immaculate Conception of Mary', 'special'],
            '2027-12-24' => ['Christmas Eve', 'special'],
            '2027-12-25' => ['Christmas Day', 'regular'],
            '2027-12-30' => ['Rizal Day', 'regular'],
            '2027-12-31' => ['Last Day of the Year', 'special'],
        ],
    ],
];

/** Easter Sunday (Gregorian, anonymous algorithm) as Y-m-d. */
function ph_easter(int $y): string {
    $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $d = intdiv($b, 4); $e = $b % 4; $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3);
    $h = (19 * $a + $b - $d - $g + 15) % 30; $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $month = intdiv($h + $l - 7 * $m + 114, 31); $day = (($h + $l - 7 * $m + 114) % 31) + 1;
    return sprintf('%04d-%02d-%02d', $y, $month, $day);
}

/** 'proclamation' when the year's official list is written out above, otherwise 'law'. */
function ph_holiday_basis(int $y): string { return isset(PH_HOLIDAYS_OFFICIAL[$y]) ? 'proclamation' : 'law'; }

function ph_holidays(int $y): array {
    $out = [];
    if (isset(PH_HOLIDAYS_OFFICIAL[$y])) {
        $src = PH_HOLIDAYS_OFFICIAL[$y]['source'];
        foreach (PH_HOLIDAYS_OFFICIAL[$y]['days'] as $date => $h) $out[$date] = ['name'=>$h[0], 'type'=>$h[1], 'source'=>$h[2] ?? $src];
        return $out;
    }
    $law = 'Set by law (RA 9492)';
    $e = new DateTimeImmutable(ph_easter($y));
    $lastMonAug = (new DateTimeImmutable(sprintf('%04d-08-31', $y)))->modify('last monday of this month');
    if ((int)(new DateTimeImmutable(sprintf('%04d-08-31', $y)))->format('N') === 1) $lastMonAug = new DateTimeImmutable(sprintf('%04d-08-31', $y));
    $fixed = [
        "$y-01-01" => ['New Year\'s Day', 'regular'], "$y-04-09" => ['Araw ng Kagitingan', 'regular'],
        $e->modify('-3 days')->format('Y-m-d') => ['Maundy Thursday', 'regular'], $e->modify('-2 days')->format('Y-m-d') => ['Good Friday', 'regular'],
        "$y-05-01" => ['Labor Day', 'regular'], "$y-06-12" => ['Independence Day', 'regular'], $lastMonAug->format('Y-m-d') => ['National Heroes Day', 'regular'],
        "$y-08-21" => ['Ninoy Aquino Day', 'special'], "$y-11-01" => ['All Saints\' Day', 'special'], "$y-11-30" => ['Bonifacio Day', 'regular'],
        "$y-12-08" => ['Feast of the Immaculate Conception of Mary', 'special'], "$y-12-25" => ['Christmas Day', 'regular'],
        "$y-12-30" => ['Rizal Day', 'regular'], "$y-12-31" => ['Last Day of the Year', 'special'],
    ];
    foreach ($fixed as $date => $h) $out[$date] = ['name'=>$h[0], 'type'=>$h[1], 'source'=>$h[0] === 'Feast of the Immaculate Conception of Mary' ? 'Set by law (RA 10966)' : $law];
    ksort($out);
    return $out;
}
