<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.9.4 - PTO Cheque Inquiry inside the Workspace (decision of 2026-11-28).
 *   The same public search as the PTO Online Cheque Inquiry page (romblon.com.ph/pto): cheques of the last 15 days by cheque number,
 *   payee or particulars, then every cheque of one payee. Only the search; the PTO page's sign-in (its search log) is not brought over.
 *   Read only: it calls PTO's own procedure [PTO-DISBURSEMENT].dbo.sp_SearchCheques through PGR-WORKSPACE's database login; nothing is
 *   written to any PTO database (the PTO page's visitor log in PTO-TRACKING is not written either).
 */

const CHQ_MIN = 2;          // characters before a search runs
const CHQ_MAX_ROWS = 100;   // rows shown for one search / one payee

function chq_rows(?string $term, ?string $payee): array {
    $rows = og_all('{CALL [PTO-DISBURSEMENT].[dbo].[sp_SearchCheques](?, ?)}', [$term, $payee], 'hrmis');
    $out = [];
    foreach (array_slice($rows, 0, CHQ_MAX_ROWS) as $r) {
        $out[] = ['no'=>trim((string)($r['CheckNo'] ?? '')), 'payee'=>trim((string)($r['Payee'] ?? '')), 'particulars'=>trim((string)($r['Particulars'] ?? '')),
            'date'=>substr((string)($r['Date'] ?? ''), 0, 10), 'status'=>strtoupper(trim((string)($r['ChequeStatusRaw'] ?? 'ON PROCESS'))),
            'label'=>trim((string)($r['ChequeStatusDisplay'] ?? '')) ?: 'On Process'];
    }
    return ['rows'=>$out, 'more'=>count($rows) > CHQ_MAX_ROWS, 'days'=>15];
}
function chq_text(mixed $v, int $min, int $max, string $what): string {
    if (!is_string($v)) og_fail('Enter '.$what.'.', 422);
    $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
    if (preg_match('/[\x00-\x1F]/', $v)) og_fail('Check the '.$what.'.', 422);
    $n = mb_strlen($v);
    if ($n < $min) og_fail('Type at least '.$min.' characters.', 422);
    if ($n > $max) og_fail(ucfirst($what).' is too long.', 422);
    return $v;
}

/** cheques/api.php  GET ?action=search&q=...  |  GET ?action=payee&name=... */
function chq_handle(): never {
    og_headers();
    og_json_endpoint();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); og_fail('Method not allowed.', 405); }
        og_session_start();
        og_user();   // signed in to PGR-WORKSPACE (the search itself is public on the PTO page)
        og_release_session();
        $action = (string)($_GET['action'] ?? '');
        if ($action === 'search') og_reply(chq_rows(chq_text($_GET['q'] ?? null, CHQ_MIN, 100, 'a cheque number, payee or particulars'), null));
        if ($action === 'payee') og_reply(chq_rows(null, chq_text($_GET['name'] ?? null, 1, 255, 'the payee')));
        og_fail('Unknown request.', 404);
    } catch (Throwable $e) { og_error($e); }
}
