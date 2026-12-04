<?php
/* Shared pieces of the public tracking page (track.php) in the PGR-WORKSPACE look. Included by ticket_display.php,
   office_document_display.php and track.php — nothing here reads or writes the database. */
if (!function_exists('dmts_tk_icon')) {
    function dmts_tk_icon(string $name, string $class = ''): string {
        $p = [
            'file'   => 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z M14 2v6h6 M8 13h8 M8 17h5',
            'clock'  => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z M12 6v6l4 2',
            'wallet' => 'M3 7h18v13H3z M3 7l3-4h12l3 4 M16 13h2',
            'check'  => 'M20 6 9 17l-5-5',
            'inbox'  => 'M22 12h-6l-2 3h-4l-2-3H2 M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z',
            'send'   => 'M22 2 11 13 M22 2l-7 20-4-9-9-4z',
            'note'   => 'M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z',
            'plus'   => 'M12 5v14 M5 12h14',
            'ban'    => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z M4.9 4.9l14.2 14.2',
            'edit'   => 'M12 20h9 M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z',
            'user'   => 'M20 21v-2a7 7 0 0 0-14 0v2 M17 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0',
            'arrow'  => 'M5 12h14 M13 6l6 6-6 6',
            'back'   => 'M19 12H5 M11 18l-6-6 6-6',
            'search' => 'M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16z M21 21l-4.35-4.35',
            'cloud'  => 'M18 10h-1.26A8 8 0 1 0 9 20h9a5 5 0 0 0 0-10z',
            'info'   => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20z M12 16v-4 M12 8h.01',
            'flag'   => 'M4 22V4 M4 4h13l-2 4 2 4H4',
            'clip'   => 'M21.4 11.1l-9.2 9.2a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5',
            'history'=> 'M3 3v5h5 M3.05 13A9 9 0 1 0 6 5.3L3 8 M12 7v5l4 2',
        ][$name] ?? '';
        return '<svg class="ico '.$class.'" viewBox="0 0 24 24" aria-hidden="true"><path d="'.$p.'"/></svg>';
    }
    /** v4.6.3: the title of a Ship Document line (SHIP_TAG, SHIP_ADD, SHIPPED, SHIP_ISSUE, SHIP_UNTAG) on the public tracking page. */
    function dmts_tk_ship_title(string $action, string $office, string $dest): string {
        return match ($action) {
            'SHIP_TAG' => 'Tagged for shipping at '.$office,
            'SHIP_ADD' => 'Added to a waybill at '.$office,
            'SHIPPED' => 'Shipped'.($dest !== '' ? ' to '.$dest : ' to another branch'),
            'SHIP_ISSUE' => 'Not received on arrival'.($dest !== '' ? ' at '.$dest : ''),
            'SHIP_UNTAG' => 'Removed from shipping',
            default => ucfirst(strtolower(str_replace('_', ' ', $action))),
        };
    }
    function dmts_tk_head(string $title): void { ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title) ?></title>
    <link rel="icon" type="image/x-icon" href="images/favicon.ico">
    <link rel="stylesheet" href="assets/tokens.css?v=3.12.0">
    <link rel="stylesheet" href="compat/track.css?v=2">
</head>
<body>
<header class="tk-top"><div class="tk-top-in">
    <a class="tk-brand" href="index.php"><img src="images/logo.png" alt="Provincial Government of Romblon"><div><strong>PGR-DMTS</strong><span>Document tracking</span></div></a>
    <div class="tk-spacer"></div>
    <a class="btn" href="index.php"><?= dmts_tk_icon('search', 'sm') ?>Track another</a>
</div></header>
<?php }
    function dmts_tk_foot(): void { ?>
<script>
/* "so far" timers on the office currently holding the document */
(function () {
  function fmt(s) { s = Math.max(0, s); var d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60);
    return (d ? d + 'd ' : '') + (d || h ? h + 'h ' : '') + m + 'm so far'; }
  function tick() {
    var els = document.querySelectorAll('.live[data-entered]');
    for (var i = 0; i < els.length; i++) {
      var p = els[i].getAttribute('data-entered').split(/[- :T]/);
      var t = new Date(+p[0], +p[1] - 1, +p[2], +p[3] || 0, +p[4] || 0, +p[5] || 0);
      els[i].textContent = fmt(Math.floor((Date.now() - t.getTime()) / 1000));
    }
  }
  tick(); setInterval(tick, 30000);
})();
</script>
</body>
</html>
<?php }
    /** Time-at-office chip class, same rule as before (≤3 days green, ≤7 amber, more red). */
    function dmts_tk_age_class(int $minutes): string { $d = $minutes / 1440; return $d <= 3 ? 'ok' : ($d <= 7 ? 'warn' : 'danger'); }
    function dmts_tk_minutes(int $minutes): string {
        if ($minutes <= 0) return '0m';
        $d = intdiv($minutes, 1440); $h = intdiv($minutes % 1440, 60); $m = $minutes % 60;
        return trim(($d ? $d.'d ' : '').($h ? $h.'h ' : '').($m || (!$d && !$h) ? $m.'m' : ''));
    }
}
