<?php
declare(strict_types=1);
/*
 * Job Orders — spreadsheet export (CSV, opens in Excel).
 *   kind=orders : every order matching the list filters (or the ticked ones, ids=…)
 *   kind=dtr    : the month's DTR / accomplishment report list with the screen's filters
 * HRMIS sign-in required.
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/joborders.php';
require_once dirname(__DIR__).'/app/auth.php';
og_headers();
header('X-Robots-Tag: noindex, nofollow, noarchive');
try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $data = $method === 'POST' ? $_POST : $_GET;
    if ($method === 'POST') og_csrf($data);
    $user = og_user();
    og_release_session();
    jo_install();
    if (!jo_roles($user)) og_fail('You have no Job Orders role.', 403);
    @set_time_limit(300);
    $kind = (string)($data['kind'] ?? 'orders');
    $local = fn($v) => $v ? (new DateTimeImmutable(substr((string)$v, 0, 19), new DateTimeZone('UTC')))->setTimezone(jo_tz())->format('Y-m-d H:i') : '';
    if ($kind === 'orders') {
        $rows = jo_list_all($data, 5000);
        $head = ['Number', 'Surname', 'Full name', 'Position', 'Report to', 'Station', 'Charged to', 'Fund', 'Order date', 'From', 'To', 'Status', 'Signature', 'OG-charged', 'Drafted by', 'Sent', 'Approved by', 'Approved'];
        $out = [];
        foreach ($rows as $r) {
            $status = $r['Status'] === 'signed' ? ($r['Active'] ? 'Active' : 'Ended') : $r['StatusLabel'];
            $out[] = [$r['Number'], $r['LastName'], $r['FullName'], $r['Position'], $r['OfficeName'], $r['Station'], $r['FundOffice'], $r['FundName'], $r['OrderDate'], $r['EffectiveFrom'], $r['EffectiveTo'],
                $status, JO_SIGN[$r['SignatureMode']] ?? '', $r['IsOgCharged'] ? 'Yes' : '', $r['CreatedByName'], $local($r['SubmittedAt']), (string)$r['ApprovedByName'], $local($r['ApprovedAt'])];
        }
        $file = 'Job-orders-'.($data['tab'] ?? 'all').'-'.jo_today().'.csv';
    } elseif ($kind === 'dtr') {
        $period = (string)($data['period'] ?? jo_now()->format('Y-m'));
        $rows = jo_compliance_filter(jo_compliance($period)['rows'], $data);
        $head = ['Month', 'Surname', 'Full name', 'Order no.', 'Position', 'Report to', 'Station', 'Charged to', 'Order from', 'Order to', 'DTR received', 'DTR by', 'Acc. report received', 'Acc. report by', 'Earlier months missing', 'Note', 'Mobile'];
        $out = [];
        foreach ($rows as $r) $out[] = [$period, $r['LastName'], $r['FullName'], $r['ControlNo'], $r['Position'], $r['OfficeName'], $r['Station'], $r['FundOffice'], $r['EffectiveFrom'], $r['EffectiveTo'],
            $local($r['DtrAt']), (string)$r['DtrBy'], $local($r['ArAt']), (string)$r['ArBy'], $r['EarlierMissing'] ?: '', $r['Note'], $r['Mobile']];
        $file = 'DTR-AR-'.$period.'.csv';
    } else og_fail('Unknown export.', 400);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$file.'"');
    header('Cache-Control: private, no-store');
    $h = fopen('php://output', 'w');
    fwrite($h, "\xEF\xBB\xBF");                                  // so Excel reads Ñ and other letters correctly
    fputcsv($h, $head, ',', '"', '');
    foreach ($out as $line) fputcsv($h, array_map(fn($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, $line), ',', '"', '');   // no formulas from typed text
    fclose($h); exit;
} catch (Throwable $e) {
    http_response_code($e instanceof OgError ? $e->status : 500);
    header('Content-Type: text/plain; charset=utf-8');
    echo $e instanceof OgError ? $e->getMessage() : 'The export could not be made.';
}
