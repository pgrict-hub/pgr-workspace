<?php
declare(strict_types=1);
/*
 * DIRECTORY — JSON for the desktop view ('directory').
 *   GET  list                        {rows, categories, updated, canEdit}   (any signed-in user)
 *   POST save {id?, cat, section, name, sub, address, person, designation, landline, mobile, email, notes, csrf}   (Super Admin)
 *   POST delete {id, csrf}                                                                                          (Super Admin)
 *   POST committee_save {id?, name, members:[{entry, role}], csrf}  ·  committee_delete {id, csrf}                  (Super Admin)
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/directory.php';
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');

try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
    $d = $method === 'POST' ? og_input() : $_GET;
    if ($method === 'POST') og_csrf($d);
    $user = og_user();
    og_release_session();
    if (!ogd_ready()) og_fail('The Directory is not installed yet. Run database/028_og_directory.sql in SQL Server Management Studio on the OG database.', 503);
    $action = (string)($d['action'] ?? 'list');
    if ($method === 'GET') {
        if ($action === 'list') { $list = ogd_list(); og_reply($list + ['canEdit'=>pgr_admin_can($user, 'settings'), 'workplace'=>ogd_people($user, $list['rows'])]); }   // v4.0: Workspace settings right; phase 3: Workspace people + online dot
        og_fail('Unknown request.', 404);
    }
    switch ($action) {
        case 'save': og_reply(ogd_save($user, $d), 'Saved.');
        case 'committee_save': og_reply(ogd_committee_save($user, $d), 'Committee saved.');
        case 'committee_delete': ogd_committee_delete($user, (int)($d['id'] ?? 0)); og_reply(null, 'Committee removed.');
        case 'delete': ogd_delete($user, (int)($d['id'] ?? 0)); og_reply(null, 'Removed.');
    }
    og_fail('Unknown request.', 404);
} catch (Throwable $e) { og_error($e); }
