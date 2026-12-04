<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE phone app — DMTS document tracking. Signed-in OG users with an active DMTS account (same HRMIS username).
 *   GET  me                           DMTS account, office and list counts
 *   GET  list&queue=…&q=…&page=…      incoming | received | outgoing | floating | my
 *   GET  track&code=…                 one document: details, route history, what you may do now
 *   GET  offices                      where a document can be sent
 *   POST receive {codes:[…]}          receive at your office          (DMTS batch_receive.php)
 *   POST send    {codes:[…], dest, sub} send to an office / floating  (DMTS batch_transmit.php)
 *   POST remark  {code, text}         remark on a ticket in your office (DMTS add_remark.php)
 *   POST complete {code, note}        mark completed                  (DMTS batch completion rules)
 * v3.29:
 *        list&queue=my&tab=created|processing|completed[&filter=…]   (no tab = all my documents, as before)
 *        The Action Requests and OG Documents lists use dmts/api.php (area, tab, filter) like the web.
 *   GET  search&q=…&page=…            any DMTS document by tracking no. (exact / prefix / part); details only when my office is on its route
 *   GET  lookup&code=…                what a scanned code lets me do now: action receive | send | view | none
 *   POST watch {code} · unwatch {code} · remind {code}
 * v4.4.0: GET route_check always answers "not unusual" (sending is open to every office; kept for screens opened before the update).
 * Nothing is cached (no-store). Every write is checked again inside a DMTS transaction with the document locked.
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/assistance.php';
require_once dirname(__DIR__).'/app/dmts_alerts.php';
require_once dirname(__DIR__).'/app/dmts_route_check.php';
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');

/** Up to 50 distinct tracking numbers. */
function dmr_codes(mixed $v): array {
    if (is_string($v)) $v = preg_split('/[\s,]+/', $v);
    if (!is_array($v)) og_fail('Choose at least one document.', 422);
    $out = [];
    foreach ($v as $c) {
        $c = trim((string)$c);
        if ($c === '') continue;
        if (!preg_match('/^[\w\-]{1,100}$/u', $c)) og_fail('"'.mb_substr($c, 0, 40).'" is not a tracking number.', 422);
        $out[strtoupper($c)] = $c;
    }
    if (!$out) og_fail('Choose at least one document.', 422);
    if (count($out) > 50) og_fail('Choose up to 50 documents at a time.', 422);
    return array_values($out);
}

const DMM_QUEUES = [];   // v3.31: My Actions removed

/** One phone list: the classic DMTS queues (dmr_list) or the v3.29 lists (dmd_list); every row carries move / warn. */
function dmm_list(array $ctx, string $queue, string $tab, string $filter, string $q, int $page): array {
    $label = (DMR_QUEUES + DMM_QUEUES)[$queue] ?? null;
    if ($label === null) og_fail('Unknown list.', 400);
    $r = match (true) {
        $queue === 'my' && $tab !== '' && $tab !== 'all' => dmd_list($ctx, 'my', $tab, $filter, $q, $page),
        default => null,
    };
    if ($r === null) { $r = dmr_list($ctx, $queue, $q, $page); $r['rows'] = dmd_decorate($ctx, $r['rows']); }
    return ['label'=>$label] + $r;
}
function dmm_more_counts(array $ctx): array {
    $one = static function (callable $f) { try { return $f(); } catch (Throwable $e) { error_log('OG DMTS phone count: '.$e->getMessage()); return null; } };
    return ['watching'=>$one(fn() => dma_watch_count($ctx))];
}

try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
    $data = $method === 'POST' ? og_input() : $_GET;
    if ($method === 'POST') og_csrf($data);
    $user = og_user();
    og_release_session();
    $action = (string)($data['action'] ?? '');
    if (!dmts_enabled()) og_fail('DMTS is not linked to PGR-WORKSPACE (dmts_database in connection.php).', 409);
    try { $ctx = dmr_context($user); }
    catch (DmtsError $e) { og_fail($e->getMessage(), str_contains($e->getMessage(), 'could not be reached') ? 503 : 403); }

    try {
        if ($method === 'GET') {
            switch ($action) {
                case 'me':
                    og_reply(['name'=>$ctx['name'], 'office'=>$ctx['office'], 'display'=>$ctx['display'], 'officeName'=>$ctx['officeName'], 'officeLabel'=>dmr_office_label($ctx), 'isSub'=>$ctx['isSub'],
                        'admin'=>$ctx['admin'], 'accountAdmin'=>$ctx['admin'] && pgr_admin_can($user, 'tracking'), 'counts'=>dmr_counts($ctx) + dmm_more_counts($ctx), 'queues'=>DMR_QUEUES + DMM_QUEUES, 'myTabs'=>DMD_MY_TABS,
                        'handledTabs'=>DMD_HANDLED_TABS, 'watchMax'=>DMA_WATCH_MAX, 'trackUrl'=>dmts_track_base()]);
                case 'list':
                    og_reply(dmm_list($ctx, (string)($data['queue'] ?? ''), (string)($data['tab'] ?? ''), (string)($data['filter'] ?? ''), (string)($data['q'] ?? ''), max(1, min(400, (int)($data['page'] ?? 1)))));
                case 'track':
                    og_reply(dmd_track_full($ctx, (string)($data['code'] ?? '')));
                case 'search':
                    og_reply(dmd_search($ctx, $user, (string)($data['q'] ?? ''), (int)($data['page'] ?? 1)));
                case 'lookup':
                    og_reply(dmd_lookup($ctx, (string)($data['code'] ?? '')));
                case 'route_check':
                    og_reply(dmrc_check($ctx, (string)($data['code'] ?? ''), (string)($data['dest'] ?? ''), !empty($data['sub']) && $data['sub'] !== '0'));
                case 'offices':
                    og_reply(dmr_offices($ctx));
            }
            og_fail('Unknown action.', 400);
        }

        switch ($action) {
            case 'receive':
            case 'send':
                $codes = dmr_codes($data['codes'] ?? []);
                $dest = $action === 'send' ? dmr_destination((string)($data['dest'] ?? ''), !empty($data['sub'])) : '';
                // v4.4.0: a document may be sent to any office (the v3.29 "usual next office" check is gone)
                $done = []; $failed = [];
                foreach ($codes as $code) {
                    try { [$ok, $msg] = $action === 'receive' ? dmr_receive_one($ctx, $code) : dmr_send_one($ctx, $code, $dest); }
                    catch (OgError $e) { [$ok, $msg] = [false, $code.': '.$e->getMessage()]; }
                    catch (DmtsError $e) { [$ok, $msg] = [false, $code.': '.$e->getMessage()]; }
                    if ($ok) $done[] = ['code'=>$code, 'message'=>$msg]; else $failed[] = ['code'=>$code, 'message'=>$msg];
                }
                $verb = $action === 'receive' ? 'received' : 'sent';
                if (!$done) og_fail(count($failed) === 1 ? $failed[0]['message'] : 'Nothing was '.$verb.': '.implode(' ', array_column($failed, 'message')), 409);
                og_reply(['done'=>$done, 'failed'=>$failed, 'dest'=>$dest],
                    count($done).' document'.(count($done) === 1 ? '' : 's').' '.$verb.($action === 'send' ? ' to '.($dest !== '' ? $dest : 'any office (floating)') : ' at '.$ctx['display']).'.'
                    .($failed ? ' Not '.$verb.': '.implode(' ', array_column($failed, 'message')) : ''));
            case 'remark':
                dmr_remark($ctx, (string)($data['code'] ?? ''), (string)($data['text'] ?? ''));
                og_reply(['code'=>(string)$data['code']], 'Remark added.');
            case 'complete':
                og_reply(['code'=>(string)($data['code'] ?? '')], dmr_complete($ctx, (string)($data['code'] ?? ''), trim((string)($data['note'] ?? ''))));
            case 'watch': og_reply(dma_watch($ctx, (string)($data['code'] ?? '')), 'Watching. You will be notified when it moves.');
            case 'unwatch': og_reply(dma_unwatch($ctx, (string)($data['code'] ?? '')), 'No longer watching.');
            case 'remind': $r = dma_remind($ctx, (string)($data['code'] ?? '')); og_reply($r, $r['message']);
        }
        og_fail('Unknown action.', 400);
    } catch (DmtsError $e) { og_fail($e->getMessage(), str_contains($e->getMessage(), 'could not be reached') ? 503 : 409); }
} catch (Throwable $e) { og_error($e); }
