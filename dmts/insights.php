<?php
declare(strict_types=1);
/*
 * DMTS Insights — JSON for the desktop view (dm-insights) and the phone. All GET, read-only.
 *   init                                        who you are, scope choices, tabs you may open, expected-today count
 *   board    &office=&period=                   turnaround per office (by type)
 *   persons  &office=&period=                   turnaround per person (holder on record)
 *   holds    &office=&period=&at=&type=&holder= the documents behind a board / person number
 *   unusual  &office=                           open documents taking longer than usual
 *   bounced  &office=&period=                   documents received 2+ times by the office, with remarks
 *   payee    &q=&period=&exact=0|1              documents of a payee, with totals (privacy enforced)
 *   money    &office=&period=                   amounts waiting per location and type
 *   money_list &office=&period=&state=&loc=&type=
 *   journey  &code=                             one document's hops, time per office, expected path
 *   expected &office=                           documents sent to the office, not yet received
 *   digest   &week=YYYY-Www                     weekly digest (management list, Super Admins)
 *   workload &office=&period=                   staff workload (office heads)
 *   route_check &code=&dest=&sub=0|1            v4.4.0: always "not unusual" (sending is open to every office; kept for screens opened before the update)
 * office: '' = your office; Super Admins / DMTS administrators may pass an office or '*' (all). period: 30|90|180|365.
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/assistance.php';
require_once dirname(__DIR__).'/app/dmts_insights.php';
require_once dirname(__DIR__).'/app/dmts_route_check.php';
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');

try {
    og_session_start();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); og_fail('Method not allowed.', 405); }
    $d = $_GET;
    $user = og_user();
    og_release_session();
    if (!dmts_enabled()) og_fail('DMTS is not linked to PGR-WORKSPACE (dmts_database in connection.php).', 409);
    $action = (string)($d['action'] ?? '');
    try {
        $v = dmi_viewer($user, $action !== 'digest');   // the digest needs no DMTS account (management list)
        $period = dmi_period($d['period'] ?? 90);
        $scope = fn() => dmi_scope($v, (string)($d['office'] ?? ''));
        switch ($action) {
            case 'init':
                $s = $scope();
                $tabs = DMI_TABS;
                if (!$v['management'] && !$v['super']) unset($tabs['digest']);
                if (!dmi_can_workload($v)) unset($tabs['workload']);
                $exp = null; try { $exp = dmi_expected($s); } catch (DmtsError) { $exp = null; }
                og_reply(['admin'=>$v['admin'], 'super'=>$v['super'], 'management'=>$v['management'], 'office'=>$s['key'], 'officeLabel'=>$s['label'],
                    'hasDmts'=>$v['ctx'] !== null, 'offices'=>$v['admin'] ? dmi_offices() : [], 'periods'=>DMI_PERIODS, 'tabs'=>$tabs, 'expected'=>$exp]);
            case 'board': og_reply(dmi_turnaround($v, $scope(), $period));
            case 'persons': og_reply(dmi_persons($v, $scope(), $period));
            case 'holds': og_reply(dmi_holds($v, $scope(), $period, $d));
            case 'unusual': og_reply(dmi_unusual($v, $scope()));
            case 'bounced': og_reply(dmi_bounced($v, $scope(), $period));
            case 'payee': og_reply(dmi_payee($v, (string)($d['q'] ?? ''), dmi_period($d['period'] ?? 365), !empty($d['exact'])));
            case 'money': og_reply(dmi_money($v, $scope(), $period));
            case 'money_list': og_reply(dmi_money_list($v, $scope(), $period, $d));
            case 'journey': og_reply(dmi_journey($v, (string)($d['code'] ?? '')));
            case 'expected': og_reply(dmi_expected($scope()));
            case 'digest':
                if (!$v['management'] && !$v['super']) og_fail('The weekly digest is for the management list.', 403);
                $w = (string)($d['week'] ?? '');
                og_reply(dmi_digest(preg_match('/^\d{4}-W\d{2}$/', $w) ? $w : null));
            case 'workload': og_reply(dmi_workload($v, $scope(), $period));
            case 'route_check':
                if (!$v['ctx']) og_fail('Documents is not available for this account.', 403);
                og_reply(dmrc_check($v['ctx'], (string)($d['code'] ?? ''), (string)($d['dest'] ?? ''), !empty($d['sub']) && $d['sub'] !== '0'));
        }
        og_fail('Unknown action.', 400);
    } catch (DmtsError $e) { og_fail($e->getMessage(), str_contains($e->getMessage(), 'could not be reached') ? 503 : 409); }
} catch (Throwable $e) { og_error($e); }
