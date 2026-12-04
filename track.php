<?php
require_once 'connection.php';
require_once 'office_display_helper.php';

$tracking = isset($_GET['tracking']) ? $_GET['tracking'] : '';
if (!$tracking) {
    header('Location: index.php');
    exit;
}

// ============================================================
// Helper function to check if a user is a sub-office user
// ============================================================
function isUserSubOffice($conn, $userId) {
    if (empty($userId)) return false;
    static $cache = array();
    if (isset($cache[$userId])) return $cache[$userId];
    
    $sql = "SELECT has_sub_office FROM user_sub_office_settings WHERE user_id = ?";
    $stmt = sqlsrv_query($conn, $sql, array($userId));
    if ($stmt !== false && sqlsrv_has_rows($stmt)) {
        $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
        $result = ($row['has_sub_office'] == 1);
        sqlsrv_free_stmt($stmt);
        $cache[$userId] = $result;
        return $result;
    }
    if ($stmt) sqlsrv_free_stmt($stmt);
    $cache[$userId] = false;
    return false;
}

function formatNameWithInitial($fullName) {
    $parts = explode(' ', trim($fullName));
    if (count($parts) < 3) return $fullName;
    $lastName = array_pop($parts);
    $middleName = array_pop($parts);
    $middleInitial = strtoupper(substr($middleName, 0, 1)) . '.';
    $firstNames = implode(' ', $parts);
    return $firstNames . ' ' . $middleInitial . ' ' . $lastName;
}

function getArtaStatus($minutes, $is_live = false) {
    if (!$minutes || $minutes <= 0) return array('text' => '0m', 'class' => 'bg-success-subtle text-success border-success');
    $days = $minutes / 1440;
    if ($days <= 3) $class = 'bg-success-subtle text-success border-success';
    elseif ($days <= 7) $class = 'bg-warning-subtle text-warning-emphasis border-warning';
    else $class = 'bg-danger-subtle text-danger border-danger';
    $d = floor($minutes / 1440);
    $h = floor(($minutes % 1440) / 60);
    $m = $minutes % 60;
    $res = array();
    if ($d > 0) $res[] = $d . 'd';
    if ($h > 0) $res[] = $h . 'h';
    if ($m > 0 || empty($res)) $res[] = $m . 'm';
    return array(
        'text' => implode(' ', $res) . ($is_live ? ' (So far)' : ''),
        'class' => $class
    );
}

// =============================================
// CHECK TICKETS FIRST (PR/Travel)
// =============================================
$ticket_sql = "SELECT tracking_number, transaction_type, payee, purpose, current_status,
                      pr_no, amount, voucher_no, bac_no, po_no, jev_no, cheque_no,
                      created_at, attachment_name, ticket_type,
                      procurement_step, created_by, current_office, is_rejected,
                      'ticket' as source
               FROM tickets WHERE tracking_number = ? AND is_active = 1";
$ticket_stmt = sqlsrv_query($conn, $ticket_sql, array($tracking));

if ($ticket_stmt !== false && sqlsrv_has_rows($ticket_stmt)) {
    $ticket = sqlsrv_fetch_array($ticket_stmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($ticket_stmt);
    
    // Get cheque status
    $real_cheque_status = '';
    $is_transaction_complete = false;
    $has_cheque = !empty($ticket['cheque_no']);
    if ($has_cheque) {
        $sp_sql = "{call [PTO-DISBURSEMENT].dbo.sp_SearchCheques(?, ?)}";
        $sp_stmt = sqlsrv_query($conn, $sp_sql, array($ticket['cheque_no'], null));
        if ($sp_stmt !== false && sqlsrv_has_rows($sp_stmt)) {
            $cheque_data = sqlsrv_fetch_array($sp_stmt, SQLSRV_FETCH_ASSOC);
            $real_cheque_status = isset($cheque_data['ChequeStatusDisplay']) ? $cheque_data['ChequeStatusDisplay'] : 'Unknown';
            if (trim($real_cheque_status) === 'Check Released') $is_transaction_complete = true;
            sqlsrv_free_stmt($sp_stmt);
        }
    }

    // Check if manually completed (current_status = 'COMPLETED')
    if ($ticket['current_status'] === 'COMPLETED') {
        $is_transaction_complete = true;
    }

    // Get history - include entered_by to check user's sub-office status
    $history_sql = "SELECT h.office_ab, h.action, h.entered_at, h.remarks, h.entered_by_name, 
                           h.entered_by, h.duration_minutes, h.destination_office
                    FROM ticket_history h
                    WHERE h.ticket_id = (SELECT id FROM tickets WHERE tracking_number = ?)
                    ORDER BY h.entered_at DESC";
    $history_stmt = sqlsrv_query($conn, $history_sql, array($tracking));
    $history = array();
    $has_complete_action = false;
    if ($history_stmt !== false) {
        while ($row = sqlsrv_fetch_array($history_stmt, SQLSRV_FETCH_ASSOC)) {
            if ($row['entered_at'] instanceof DateTime) {
                $row['entered_at'] = $row['entered_at']->format('Y-m-d H:i:s');
            }
            // Check if there's a COMPLETE action in history
            if ($row['action'] === 'COMPLETE') {
                $has_complete_action = true;
            }
            
            // ============================================================
            // FIX: Check if the user who performed this action is a sub-office user
            // ============================================================
            $isUserSubOffice = false;
            if (!empty($row['entered_by'])) {
                $isUserSubOffice = isUserSubOffice($conn, $row['entered_by']);
            }
            
            // Get display name with the user's sub-office status
            $row['office_ab_display'] = getOfficeDisplay($conn, $row['office_ab'], $isUserSubOffice);
            if (!empty($row['destination_office'])) {
                $row['destination_office_display'] = getOfficeDisplay($conn, $row['destination_office'], $isUserSubOffice);
            } else {
                $row['destination_office_display'] = null;
            }
            
            $history[] = $row;
        }
        sqlsrv_free_stmt($history_stmt);
    }

    // If there's a COMPLETE action in history, mark as completed
    if ($has_complete_action) {
        $is_transaction_complete = true;
    }

    // Get current in time
    $current_in_time = null;
    $current_live_minutes = 0;
    if (!$is_transaction_complete) {
        $current_in_sql = "SELECT TOP 1 entered_at FROM ticket_history 
                           WHERE ticket_id = (SELECT id FROM tickets WHERE tracking_number = ?)
                             AND action = 'IN' AND out_time IS NULL
                           ORDER BY entered_at DESC";
        $current_stmt = sqlsrv_query($conn, $current_in_sql, array($tracking));
        if ($current_stmt && sqlsrv_has_rows($current_stmt)) {
            $current_row = sqlsrv_fetch_array($current_stmt, SQLSRV_FETCH_ASSOC);
            $current_in_time = $current_row['entered_at'];
        }
        if ($current_stmt) sqlsrv_free_stmt($current_stmt);

        if ($current_in_time) {
            if ($current_in_time instanceof DateTime) {
                $now = new DateTime();
                $interval = $now->diff($current_in_time);
                $current_live_minutes = ($interval->days * 1440) + ($interval->h * 60) + $interval->i;
            } else {
                try {
                    $dt = new DateTime($current_in_time);
                    $now = new DateTime();
                    $interval = $now->diff($dt);
                    $current_live_minutes = ($interval->days * 1440) + ($interval->h * 60) + $interval->i;
                } catch (Exception $e) {
                    $current_live_minutes = 0;
                }
            }
        }
    }

    // Calculate current step value - COMPLETED should be step 4
    $current_step_val = 2;
    if ($ticket['current_status'] === 'CREATE') $current_step_val = 1;
    if ($has_cheque) $current_step_val = 3;
    // Check if completed via status OR history OR cheque release
    if ($is_transaction_complete || $ticket['current_status'] === 'COMPLETED' || $has_complete_action) {
        $current_step_val = 4;
    }

    // Display ticket page
    include 'ticket_display.php';
    display_ticket_page($conn, $tracking, $ticket, $history, $current_step_val, $current_live_minutes, $current_in_time, $real_cheque_status, $is_transaction_complete, $has_cheque);
    exit;
}
if ($ticket_stmt) sqlsrv_free_stmt($ticket_stmt);

// =============================================
// CHECK OFFICE DOCUMENTS (Other Document Routing)
// =============================================
$office_sql = "SELECT 
                    od.*,
                    'office_document' as source,
                    FORMAT(od.created_at, 'yyyy-MM-dd HH:mm') as created_at_formatted
                FROM office_documents od
                WHERE od.tracking_number = ? AND od.status != 'DELETED'";

$office_stmt = sqlsrv_query($conn, $office_sql, array($tracking));

if ($office_stmt !== false && sqlsrv_has_rows($office_stmt)) {
    $doc = sqlsrv_fetch_array($office_stmt, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($office_stmt);
    
    // Get history for office document - include entered_by
    $history_sql = "SELECT 
                        h.office_ab, 
                        h.action, 
                        h.entered_at, 
                        h.remarks, 
                        h.destination_office,
                        h.entered_by,
                        u.full_name as entered_by_name
                    FROM office_documents_history h
                    LEFT JOIN users u ON h.entered_by = u.id
                    WHERE h.doc_id = ?
                    ORDER BY h.entered_at DESC";
    $history_stmt = sqlsrv_query($conn, $history_sql, array($doc['id']));
    $history = array();
    if ($history_stmt !== false) {
        while ($row = sqlsrv_fetch_array($history_stmt, SQLSRV_FETCH_ASSOC)) {
            if ($row['entered_at'] instanceof DateTime) {
                $row['entered_at'] = $row['entered_at']->format('Y-m-d H:i:s');
            }
            $row['entered_by_name'] = isset($row['entered_by_name']) ? $row['entered_by_name'] : 'Unknown';
            
            // ============================================================
            // FIX: Check if the user who performed this action is a sub-office user
            // ============================================================
            $isUserSubOffice = false;
            if (!empty($row['entered_by'])) {
                $isUserSubOffice = isUserSubOffice($conn, $row['entered_by']);
            }
            
            $row['office_ab_display'] = getOfficeDisplay($conn, $row['office_ab'], $isUserSubOffice);
            if (!empty($row['destination_office'])) {
                $row['destination_office_display'] = getOfficeDisplay($conn, $row['destination_office'], $isUserSubOffice);
            } else {
                $row['destination_office_display'] = null;
            }
            
            $history[] = $row;
        }
        sqlsrv_free_stmt($history_stmt);
    }

    // Display office document page
    include 'office_document_display.php';
    display_office_document_page($conn, $tracking, $doc, $history);
    exit;
}
if ($office_stmt) sqlsrv_free_stmt($office_stmt);

// If no document found — same look as the tracking page (PGR-WORKSPACE design)
require_once __DIR__ . '/compat/track_ui.php';
http_response_code(404);
dmts_tk_head('Document not found');
?>
<main class="tk-page">
    <div class="nf card card-b">
        <div class="ico-big"><?= dmts_tk_icon('file') ?></div>
        <h1>Document not found</h1>
        <p>No document has the tracking number <strong><?= htmlspecialchars($tracking, ENT_QUOTES, 'UTF-8') ?></strong>. Check the number on the slip and try again.</p>
        <a class="btn primary" href="index.php"><?= dmts_tk_icon('search', 'sm') ?>Track another document</a>
    </div>
</main>
<?php
dmts_tk_foot();
exit;
