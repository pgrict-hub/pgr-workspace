<?php
require_once __DIR__ . '/office_display_helper.php';
require_once __DIR__ . '/compat/track_ui.php';

/*
 * Public tracking page for tickets (PR, travel, assistance / OG-DNT …), called by track.php.
 * Same data and rules as before; only the look changed to match PGR-WORKSPACE.
 */
function display_ticket_page($conn, $tracking, $ticket, $history, $current_step_val, $current_live_minutes, $current_in_time, $real_cheque_status, $is_transaction_complete, $has_cheque) {
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    // Office display names prepared in track.php (sub-offices etc.)
    $display_history = [];
    foreach ($history as $event) {
        $event['office_ab_display'] = $event['office_ab_display'] ?? $event['office_ab'];
        $event['destination_office_display'] = $event['destination_office_display'] ?? ($event['destination_office'] ?? null);
        $display_history[] = $event;
    }

    // Status
    $status_display = $ticket['current_status'] ?? 'IN_OFFICE';
    $is_completed = $is_transaction_complete || $status_display === 'COMPLETED' || $current_step_val >= 4;
    if ($is_completed) $status_display = 'COMPLETED';
    $is_cancelled = in_array($ticket['current_status'] ?? '', ['CANCELLED', 'CANCELED'], true);
    if ($is_cancelled) { $status_display = 'CANCELLED'; $is_completed = false; $current_in_time = null; }
    $status_label = ['COMPLETED'=>'Completed', 'CANCELLED'=>'Cancelled', 'IN_OFFICE'=>'In office', 'RECEIVED'=>'Received', 'OUTGOING'=>'Sent', 'IN_TRANSIT'=>'In transit', 'FLOATING'=>'Floating', 'CREATE'=>'Created', 'SHIPPED'=>'Shipped to another branch'][$status_display] ?? ucwords(strtolower(str_replace('_', ' ', $status_display)));
    $status_tag = $is_completed ? 'ok' : ($is_cancelled ? 'danger' : (in_array($status_display, ['OUTGOING','IN_TRANSIT','FLOATING','SHIPPED'], true) ? 'blue' : 'teal'));
    $status_icon = $is_completed ? 'check' : ($is_cancelled ? 'ban' : (in_array($status_display, ['OUTGOING','IN_TRANSIT','SHIPPED'], true) ? 'send' : ($status_display === 'FLOATING' ? 'cloud' : 'inbox')));

    // Stepper: 1 Created · 2 In process · 3 Cheque · 4 Completed
    $step = (int)$current_step_val;
    $stepClass = function (int $i) use ($step, $is_cancelled): string {
        if ($is_cancelled) return $i === 1 ? 'done' : ($i === 2 ? 'cancelled' : 'todo');
        if ($step >= 4) return 'done';
        return $i < $step ? 'done' : ($i === $step ? 'current' : 'todo');
    };
    $current_office = $ticket['current_office'] ?? '';

    $complete_remarks = '';
    foreach ($display_history as $event) if ($event['action'] === 'COMPLETE') { $complete_remarks = (string)($event['remarks'] ?? ''); break; }
    $current_timestamp = $current_in_time ? (($current_in_time instanceof DateTime) ? $current_in_time->format('Y-m-d H:i:s') : (string)$current_in_time) : null;
    $has_cheque = !empty($ticket['cheque_no']);

    $nameWithInitial = function ($fullName) {
        $parts = preg_split('/\s+/', trim((string)$fullName));
        if (count($parts) < 3) return trim((string)$fullName);
        $last = array_pop($parts); $middle = array_pop($parts);
        return implode(' ', $parts).' '.strtoupper(substr($middle, 0, 1)).'. '.$last;
    };

    dmts_tk_head('Track '.$tracking);
?>
<main class="tk-page">
    <div class="tk-head">
        <div>
            <div class="tk-kicker">Tracking number</div>
            <div class="tk-code"><?= $h($tracking) ?></div>
            <div class="tk-sub">
                <span><?= dmts_tk_icon('user', 'sm') ?><?= $h($ticket['payee'] ?: 'No payee') ?></span>
                <?php if (!empty($ticket['transaction_type'])): ?><span><?= dmts_tk_icon('file', 'sm') ?><?= $h($ticket['transaction_type']) ?></span><?php endif; ?>
            </div>
        </div>
        <span class="tag lg <?= $status_tag ?>"><?= dmts_tk_icon($status_icon, 'sm') ?><?= $h($status_label) ?></span>
    </div>

    <ol class="stepper">
        <li class="<?= $stepClass(1) ?>"><span class="st-dot"><?= dmts_tk_icon('file', 'sm') ?></span><span class="st-label">Created</span></li>
        <li class="<?= $stepClass(2) ?>"><span class="st-dot"><?= dmts_tk_icon($is_cancelled ? 'ban' : 'clock', 'sm') ?></span><span class="st-label"><?= $is_cancelled ? 'Cancelled' : 'In process' ?></span>
            <?php if (!$is_cancelled && $step === 2 && $current_office !== ''): ?><span class="st-sub">at <?= $h($current_office) ?></span><?php endif; ?></li>
        <li class="<?= $stepClass(3) ?>"><span class="st-dot"><?= dmts_tk_icon('wallet', 'sm') ?></span><span class="st-label">Cheque</span>
            <?php if ($has_cheque && !$is_cancelled): ?><span class="st-sub"><?= $h($real_cheque_status ?: 'Cheque '.$ticket['cheque_no']) ?></span><?php endif; ?></li>
        <li class="<?= $stepClass(4) ?>"><span class="st-dot"><?= dmts_tk_icon('check', 'sm') ?></span><span class="st-label">Completed</span></li>
    </ol>

    <div class="tk-grid">
        <section class="card">
            <div class="card-h"><?= dmts_tk_icon('history') ?>Activity</div>
            <div class="card-b">
            <?php if (!$display_history && !$is_completed): ?>
                <p style="color:var(--text-3);margin:0">No history yet for this document.</p>
            <?php else: ?>
                <ol class="tl">
                <?php if ($is_completed): ?>
                    <li class="done">
                        <div class="tl-when"><strong>Done</strong></div><div class="tl-dot"></div>
                        <div class="tl-body">
                            <div class="tl-title"><?= dmts_tk_icon('check', 'sm') ?>Transaction completed</div>
                            <?php if ($complete_remarks !== '' && $complete_remarks !== 'Document completed'): ?><div class="tl-remark"><?= $h($complete_remarks) ?></div><?php endif; ?>
                            <?php if ($has_cheque && $real_cheque_status): ?><div class="tl-meta"><span class="tag ok">Cheque <?= $h($ticket['cheque_no']) ?> · <?= $h($real_cheque_status) ?></span></div><?php endif; ?>
                        </div>
                    </li>
                <?php endif; ?>
                <?php $count = count($display_history);
                foreach ($display_history as $i => $e):
                    $action = strtoupper((string)($e['action'] ?? ''));
                    $isNow = ($action === 'IN' && $current_timestamp !== null && (string)$e['entered_at'] === $current_timestamp && !$is_completed);
                    $isCreation = ($i === $count - 1 && $action === 'IN');
                    $flagged = !empty($e['remarks']) && stripos((string)$e['remarks'], 'rejected') !== false;
                    $office = (string)$e['office_ab_display']; $dest = (string)($e['destination_office_display'] ?? '');
                    try { $dt = new DateTime((string)$e['entered_at']); } catch (Exception $x) { $dt = null; }
                    if ($isCreation)                          { $title = 'Created at '.$office; $icon = 'plus'; $cls = ''; }
                    elseif ($action === 'IN')                 { $title = 'Received at '.$office; $icon = 'inbox'; $cls = ''; }
                    elseif (in_array($action, ['OUT','OUTGOING'], true)) { $title = $dest !== '' ? 'Sent to '.$dest : 'Released for any office to receive'; $icon = 'send'; $cls = ''; }
                    elseif ($action === 'REMARK')             { $title = 'Remark'; $icon = 'note'; $cls = 'note'; }
                    elseif ($action === 'COMPLETE')           { $title = 'Completed at '.$office; $icon = 'check'; $cls = 'done'; }
                    elseif ($action === 'CHEQUE')             { $title = 'Cheque status'; $icon = 'wallet'; $cls = ''; }
                    elseif (in_array($action, ['CANCEL','CANCELLED'], true)) { $title = 'Cancelled'; $icon = 'ban'; $cls = 'stop'; }
                    elseif (str_starts_with($action, 'SHIP')) { $title = dmts_tk_ship_title($action, $office, $dest); $icon = $action === 'SHIPPED' ? 'send' : 'flag'; $cls = $action === 'SHIP_ISSUE' ? 'stop' : ''; }   // v4.6.3: Ship Document
                    else                                       { $title = ucfirst(strtolower($action ?: 'Update')); $icon = 'info'; $cls = 'note'; }
                    if ($isNow) $cls = 'now';
                    $minutes = in_array($action, ['OUT','OUTGOING'], true) ? (int)($e['duration_minutes'] ?? 0) : ($isNow ? (int)$current_live_minutes : -1);
                ?>
                    <li class="<?= $cls ?>">
                        <div class="tl-when"><?php if ($dt): ?><strong><?= $dt->format('M j, Y') ?></strong><span><?= $dt->format('g:i A') ?></span><?php endif; ?></div>
                        <div class="tl-dot"></div>
                        <div class="tl-body">
                            <div class="tl-title"><?= dmts_tk_icon($icon, 'sm') ?><?= $h($title) ?><?php if ($isNow): ?><span class="tag teal">Here now</span><?php endif; ?><?php if ($flagged): ?><span class="tag danger"><?= dmts_tk_icon('flag', 'sm') ?>Flagged</span><?php endif; ?></div>
                            <?php if (in_array($action, ['OUT','OUTGOING'], true)): ?>
                                <div class="tl-route"><?= $h($office) ?> <?= dmts_tk_icon('arrow', 'sm') ?> <?= $dest !== '' ? $h($dest) : 'Floating' ?></div>
                            <?php endif; ?>
                            <div class="tl-meta">
                                <span><?= dmts_tk_icon('user', 'sm') ?><?= $h($nameWithInitial($e['entered_by_name'] ?? 'Unknown')) ?></span>
                                <span class="tag"><?= $h($office) ?></span>
                                <?php if ($minutes >= 0): ?>
                                    <?php if ($isNow): ?><span class="tag <?= dmts_tk_age_class($minutes) ?> live" data-entered="<?= $h($current_timestamp) ?>" title="Time at this office so far"><?= dmts_tk_minutes($minutes) ?> so far</span>
                                    <?php else: ?><span class="tag <?= dmts_tk_age_class($minutes) ?>" title="Time spent at this office"><?= dmts_tk_minutes($minutes) ?></span><?php endif; ?>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($e['remarks']) && $e['remarks'] !== 'Ticket created'): ?><div class="tl-remark<?= $flagged ? ' flag' : '' ?>"><?= $h($e['remarks']) ?></div><?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
                </ol>
            <?php endif; ?>
            </div>
        </section>

        <aside>
            <section class="card">
                <div class="card-h"><?= dmts_tk_icon('info') ?>Document summary</div>
                <div class="card-b">
                    <div class="sum-k">Amount</div>
                    <div class="sum-amt">₱<?= number_format((float)($ticket['amount'] ?? 0), 2) ?></div>
                    <?php if ($current_office !== '' && !$is_completed && !$is_cancelled): ?>
                        <div class="sum-k">Now at</div><div class="sum-v"><strong><?= $h($current_office) ?></strong></div>
                    <?php endif; ?>
                    <div class="sum-k">Purpose / description</div>
                    <div class="sum-text"><?= $h($ticket['purpose'] ?: '—') ?></div>
                    <?php if ($has_cheque): ?>
                        <div class="cheque<?= $is_completed ? ' ok' : '' ?>">
                            <div class="sum-k">Cheque</div>
                            <div class="no"><?= $h($ticket['cheque_no']) ?></div>
                            <span class="tag <?= $is_completed ? 'ok' : 'warn' ?>"><?= $h($real_cheque_status ?: 'Processing') ?></span>
                        </div>
                    <?php endif; ?>
                    <div class="sum-nos">
                        <?php foreach (['voucher_no'=>'DV no.', 'pr_no'=>'PR no.', 'po_no'=>'PO no.', 'jev_no'=>'JEV no.'] as $k => $label):
                            if ($k === 'jev_no' && empty($ticket[$k])) continue; ?>
                            <div class="sum-no"><div class="sum-k"><?= $label ?></div><div class="v<?= empty($ticket[$k]) ? ' none' : '' ?>"><?= $h($ticket[$k] ?: '—') ?></div></div>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!empty($ticket['attachment_name'])): ?>
                        <div class="sum-k" style="margin-top:12px">Attachment</div>
                        <div class="sum-v"><a href="download_attachment.php?tracking=<?= $h(urlencode($tracking)) ?>" target="_blank" rel="noopener"><?= dmts_tk_icon('clip', 'sm') ?> <?= $h($ticket['attachment_name']) ?></a></div>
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
