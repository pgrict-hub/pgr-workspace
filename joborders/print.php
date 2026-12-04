<?php
declare(strict_types=1);
/*
 * Job Orders — print copies (PDF, opened in a new tab; print from the browser's PDF viewer).
 *   kind=orders : approved orders, one per page — the ticked ones (POST ids) or every order matching the list filters (GET).
 *                 A print copy: the signed originals keep their own PNPKI signature (signatures cannot be merged).
 *   kind=dtr    : the month's DTR / accomplishment report checklist, grouped by office, with the screen's filters.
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
    $roles = jo_roles($user);
    if (!$roles) og_fail('You have no Job Orders role.', 403);
    $actor = ['id'=>(string)$user['id'], 'name'=>(string)$user['full_name']];
    @set_time_limit(300);
    $kind = (string)($data['kind'] ?? 'orders');

    if ($kind === 'orders') {
        $q = $data;
        if (empty($q['ids'])) $q['tab'] = in_array($q['tab'] ?? '', ['approved', 'active', 'ending', 'ended', 'all'], true) ? $q['tab'] : 'approved';
        $orders = array_values(array_filter(jo_list_all($q, 500), fn($o) => $o['ControlNo'] && in_array($o['Status'], ['signed', 'ended'], true) && !$o['IsImported']));
        if (!$orders) og_fail('None of these orders has been approved yet, so there is nothing to print.', 422);
        $pdf = jo_pdf_print($orders);
        jo_audit(null, null, $actor, 'orders_printed', 'Print copy of '.count($orders).' approved job order'.(count($orders) === 1 ? '' : 's').' ('.$orders[0]['ControlNo'].(count($orders) > 1 ? ' … '.end($orders)['ControlNo'] : '').')');
        $name = count($orders) === 1 ? 'JO-'.$orders[0]['ControlNo'].'-print.pdf' : 'Job-orders-'.count($orders).'-print-'.jo_today().'.pdf';
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="'.$name.'"');
        header('Content-Length: '.strlen($pdf)); header('Cache-Control: private, no-store');
        echo $pdf; exit;
    }

    if ($kind === 'dtr') {
        $period = (string)($data['period'] ?? jo_now()->format('Y-m'));
        $list = jo_compliance($period);
        $rows = jo_compliance_filter($list['rows'], $data);
        $pdf = jo_compliance_pdf($period, $rows, $data);
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="DTR-AR-'.$period.'.pdf"');
        header('Content-Length: '.strlen($pdf)); header('Cache-Control: private, no-store');
        echo $pdf; exit;
    }
    og_fail('Unknown print.', 400);
} catch (Throwable $e) {
    http_response_code($e instanceof OgError ? $e->status : 500);
    header('Content-Type: text/html; charset=utf-8');
    if (!$e instanceof OgError) error_log('OG print: '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
    echo '<!doctype html><meta charset="utf-8"><title>Print</title><body style="font:15px system-ui,sans-serif;padding:32px;color:#37352f"><h2 style="font-weight:600">Nothing to print</h2><p>'
        .htmlspecialchars($e instanceof OgError ? $e->getMessage() : 'The print copy could not be made. Try fewer orders, or tell IT.', ENT_QUOTES).'</p><p><a href="javascript:window.close()">Close this tab</a></p>';
}
