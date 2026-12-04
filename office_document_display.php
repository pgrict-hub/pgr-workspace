<?php
require_once __DIR__ . '/office_display_helper.php';
require_once __DIR__ . '/compat/track_ui.php';

/*
 * Public tracking page for "Other Documents", called by track.php.
 * Same data as before; only the look changed to match PGR-WORKSPACE.
 */
function display_office_document_page($conn, $tracking, $doc, $history) {
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $display_history = [];
    foreach ($history as $event) {
        $event['office_ab_display'] = $event['office_ab_display'] ?? getOfficeDisplay($conn, $event['office_ab']);
        $event['destination_office_display'] = $event['destination_office_display'] ?? getOfficeDisplay($conn, $event['destination_office']);
        $display_history[] = $event;
    }

    $status = (string)($doc['status'] ?? 'CREATED');
    $cancelled = in_array($status, ['CANCELLED', 'CANCELED'], true);
    $completed = $status === 'COMPLETED';
    $status_label = ['CREATED'=>'Created', 'RECEIVED'=>'Received', 'IN_TRANSIT'=>'In transit', 'FLOATING'=>'Floating', 'COMPLETED'=>'Completed', 'CANCELLED'=>'Cancelled', 'CANCELED'=>'Cancelled', 'SHIPPED'=>'Shipped to another branch'][$status] ?? ucwords(strtolower(str_replace('_', ' ', $status)));
    $status_tag = $completed ? 'ok' : ($cancelled ? 'danger' : (in_array($status, ['IN_TRANSIT','FLOATING','SHIPPED'], true) ? 'blue' : 'teal'));
    $status_icon = $completed ? 'check' : ($cancelled ? 'ban' : (in_array($status, ['IN_TRANSIT','SHIPPED'], true) ? 'send' : ($status === 'FLOATING' ? 'cloud' : 'inbox')));
    // Stepper: Created · In process · Completed (other documents have no cheque step)
    $stage = $completed ? 4 : ($status === 'CREATED' && count($display_history) <= 1 ? 1 : 2);
    $cls = fn(int $i) => $cancelled ? ($i === 1 ? 'done' : ($i === 2 ? 'cancelled' : 'todo')) : ($stage >= 4 ? 'done' : ($i < $stage ? 'done' : ($i === $stage ? 'current' : 'todo')));

    dmts_tk_head('Track '.$tracking);
?>
<main class="tk-page">
    <div class="tk-head">
        <div>
            <div class="tk-kicker">Tracking number</div>
            <div class="tk-code"><?= $h($tracking) ?></div>
            <div class="tk-sub">
                <span><?= dmts_tk_icon('file', 'sm') ?><?= $h($doc['document_title'] ?: ($doc['document_type'] ?: 'Other document')) ?></span>
                <?php if (!empty($doc['department'])): ?><span><?= dmts_tk_icon('user', 'sm') ?><?= $h($doc['department']) ?></span><?php endif; ?>
            </div>
        </div>
        <span class="tag lg <?= $status_tag ?>"><?= dmts_tk_icon($status_icon, 'sm') ?><?= $h($status_label) ?></span>
    </div>

    <ol class="stepper" style="grid-template-columns:repeat(3,1fr)">
        <li class="<?= $cls(1) ?>"><span class="st-dot"><?= dmts_tk_icon('file', 'sm') ?></span><span class="st-label">Created</span></li>
        <li class="<?= $cls(2) ?>"><span class="st-dot"><?= dmts_tk_icon($cancelled ? 'ban' : 'clock', 'sm') ?></span><span class="st-label"><?= $cancelled ? 'Cancelled' : 'In process' ?></span>
            <?php if (!$cancelled && $stage === 2 && !empty($doc['current_office'])): ?><span class="st-sub">at <?= $h($doc['current_office']) ?></span><?php endif; ?></li>
        <li class="<?= $cls(4) ?>"><span class="st-dot"><?= dmts_tk_icon('check', 'sm') ?></span><span class="st-label">Completed</span></li>
    </ol>

    <div class="tk-grid">
        <section class="card">
            <div class="card-h"><?= dmts_tk_icon('history') ?>Activity</div>
            <div class="card-b">
            <?php if (!$display_history): ?>
                <p style="color:var(--text-3);margin:0">No history yet for this document.</p>
            <?php else: ?>
                <ol class="tl">
                <?php foreach ($display_history as $i => $e):
                    $action = strtoupper((string)($e['action'] ?? ''));
                    $office = (string)$e['office_ab_display']; $dest = (string)($e['destination_office_display'] ?? '');
                    try { $dt = new DateTime((string)$e['entered_at']); } catch (Exception $x) { $dt = null; }
                    $c = '';
                    if (in_array($action, ['RECEIVE','IN'], true))            { $title = 'Received at '.$office; $icon = 'inbox'; }
                    elseif (in_array($action, ['OUTGOING','OUT'], true))      { $title = $dest !== '' ? 'Sent to '.$dest : 'Released for any office to receive'; $icon = 'send'; }
                    elseif (in_array($action, ['CREATE','CREATED'], true))    { $title = 'Created at '.$office; $icon = 'plus'; }
                    elseif ($action === 'EDIT')                               { $title = 'Edited'; $icon = 'edit'; $c = 'note'; }
                    elseif ($action === 'REMARK')                             { $title = 'Remark'; $icon = 'note'; $c = 'note'; }
                    elseif (in_array($action, ['COMPLETE','COMPLETED'], true)){ $title = 'Completed at '.$office; $icon = 'check'; $c = 'done'; }
                    elseif (in_array($action, ['CANCEL','DELETE'], true))     { $title = $action === 'CANCEL' ? 'Cancelled' : 'Deleted'; $icon = 'ban'; $c = 'stop'; }
                    elseif (str_starts_with($action, 'SHIP'))                 { $title = dmts_tk_ship_title($action, $office, $dest); $icon = $action === 'SHIPPED' ? 'send' : 'flag'; $c = $action === 'SHIP_ISSUE' ? 'stop' : ''; }   // v4.6.3: Ship Document
                    else                                                      { $title = ucfirst(strtolower($action ?: 'Update')); $icon = 'info'; $c = 'note'; }
                    if ($i === 0 && $c === '') $c = 'now';
                ?>
                    <li class="<?= $c ?>">
                        <div class="tl-when"><?php if ($dt): ?><strong><?= $dt->format('M j, Y') ?></strong><span><?= $dt->format('g:i A') ?></span><?php endif; ?></div>
                        <div class="tl-dot"></div>
                        <div class="tl-body">
                            <div class="tl-title"><?= dmts_tk_icon($icon, 'sm') ?><?= $h($title) ?><?php if ($c === 'now'): ?><span class="tag teal">Latest</span><?php endif; ?></div>
                            <?php if (in_array($action, ['OUTGOING','OUT'], true)): ?><div class="tl-route"><?= $h($office) ?> <?= dmts_tk_icon('arrow', 'sm') ?> <?= $dest !== '' ? $h($dest) : 'Floating' ?></div><?php endif; ?>
                            <div class="tl-meta"><span><?= dmts_tk_icon('user', 'sm') ?><?= $h($e['entered_by_name'] ?? 'Unknown') ?></span><span class="tag"><?= $h($office) ?></span></div>
                            <?php if (!empty($e['remarks'])): ?><div class="tl-remark"><?= $h($e['remarks']) ?></div><?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
                </ol>
            <?php endif; ?>
            </div>
        </section>

        <aside>
            <section class="card">
                <div class="card-h"><?= dmts_tk_icon('info') ?>Document info</div>
                <div class="card-b">
                    <?php if (!$completed && !$cancelled && !empty($doc['current_office'])): ?><div class="sum-k">Now at</div><div class="sum-v"><strong><?= $h($doc['current_office']) ?></strong></div><?php endif; ?>
                    <div class="sum-nos" style="margin-bottom:16px">
                        <div class="sum-no"><div class="sum-k">Type</div><div class="v<?= empty($doc['document_type']) ? ' none' : '' ?>"><?= $h($doc['document_type'] ?: '—') ?></div></div>
                        <div class="sum-no"><div class="sum-k">Document no.</div><div class="v<?= empty($doc['document_number']) ? ' none' : '' ?>"><?= $h($doc['document_number'] ?: '—') ?></div></div>
                    </div>
                    <div class="sum-k">Description</div><div class="sum-text"><?= $h($doc['description'] ?: '—') ?></div>
                    <?php foreach (['requested_action'=>'Requested action', 'deadline_date'=>'Deadline', 'contact_person'=>'Contact person', 'contact_number'=>'Contact number', 'created_by_name'=>'Created by'] as $k => $label):
                        if (empty($doc[$k])) continue; ?>
                        <div class="sum-k"><?= $label ?></div><div class="sum-v"><?= $h($doc[$k]) ?></div>
                    <?php endforeach; ?>
                    <div class="sum-k">Created</div><div class="sum-v"><?= $h($doc['created_at_formatted'] ?? $doc['created_at'] ?? '—') ?></div>
                    <?php if (!empty($doc['remarks'])): ?><div class="sum-k">Remarks</div><div class="sum-text"><?= $h($doc['remarks']) ?></div><?php endif; ?>
                    <?php if (!empty($doc['file_name'])): ?>
                        <div class="sum-k">Attachment</div>
                        <div class="sum-v"><a href="download_document.php?id=<?= (int)$doc['id'] ?>" target="_blank" rel="noopener"><?= dmts_tk_icon('clip', 'sm') ?> <?= $h($doc['file_name']) ?></a></div>
                    <?php endif; ?>
                </div>
            </section>
            <div class="tk-foot"><img src="images/serbisyo.png" alt="">Provincial Government of Romblon</div>
        </aside>
    </div>
</main>
<?php
    dmts_tk_foot();
}
