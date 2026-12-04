<?php
declare(strict_types=1);
/*
 * Downloads a CSV file that opens directly in Excel (UTF-8 with BOM, so ₱ and ñ show correctly).
 * ?kind=requests (one row per request, same filters as the Requests page) or ?kind=vouchers (one row per voucher).
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/assistance.php';
og_headers();
try {
    $user = og_user();
    og_release_session();
    ar_installed();
    ar_roles($user);   // any Assistance role may export
    $kind = ($_GET['kind'] ?? 'requests') === 'vouchers' ? 'vouchers' : 'requests';
    $rows = ar_export_rows($kind, $_GET);
    ar_audit(ar_actor($user), null, 'exported', 'Exported '.(count($rows) - 1).' '.($kind === 'vouchers' ? 'voucher' : 'request').(count($rows) === 2 ? '' : 's').' to Excel (CSV)');
    $name = 'OG-Assistance-'.($kind === 'vouchers' ? 'Vouchers' : 'Requests').'-'.ar_manila_today()->format('Y-m-d').'.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$name.'"');
    header('Cache-Control: private, no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    foreach ($rows as $row) {
        // Keep leading zeros / long numbers as text in Excel, and neutralise cells that look like formulas.
        $row = array_map(static function ($v) {
            $v = (string)$v;
            if ($v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) && !is_numeric($v)) $v = "'".$v;
            // Numbers with a leading zero (tracking no., phone) or very long digit strings: keep them as text in Excel.
            if (preg_match('/^(0\d+|\d{12,})$/', $v)) $v = '="'.$v.'"';
            return $v;
        }, $row);
        fputcsv($out, $row, ',', '"', '');
    }
    fclose($out);
} catch (Throwable $error) {
    http_response_code($error instanceof OgError ? $error->status : 500);
    header('Content-Type: text/plain; charset=utf-8');
    echo $error instanceof OgError ? $error->getMessage() : 'The export could not be prepared.';
}
