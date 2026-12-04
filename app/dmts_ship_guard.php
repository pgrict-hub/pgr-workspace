<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.6.3 — Ship Document's routing guard (dmts1's compat/shipping_guard.php, the same reasons). A document that is tagged for shipping, packed in a waybill, shipped, or not confirmed
 * on arrival may not be sent, received, completed, transferred or cancelled through normal routing. Unlike dmts1's, it blocks only while that is still TRUE (spec §8): classic DMTS and dmts2 do not
 * know about shipping and may have moved the document since, and a document frozen where another system put it helps nobody. So a For Shipping / packed item holds the document only while it is
 * still in the office that tagged it (dmts1's own "in office" rule: received, not completed, not deleted); a shipped / missing / other item only while the document's status is still SHIPPED.
 * Read-only: a stale item is never "fixed" here (Ship Document shows it as moved outside). Without the OGS_ tables (Ship Document not installed) nothing can be shipping.
 * dmts_ship_holds() is that rule; app/dmts_ship.php applies the same one to the items it lists, packs, ships and receives.
 */
require_once __DIR__.'/dmts.php';

const DMTS_SHIP_IN_OFFICE = ['IN_OFFICE', 'RECEIVED', 'CREATED', 'CREATE'];
/** The document's columns read with an OGS_Items row i, joined by DMTS_SHIP_DOC_JOIN (aliases t = tickets, od = office_documents). DocStatus NULL = the document row is gone. */
const DMTS_SHIP_DOC_COLS = "COALESCE(t.current_status, od.status) AS DocStatus, COALESCE(t.current_office, od.current_office) AS DocOffice,
    CASE WHEN t.id IS NOT NULL AND (ISNULL(t.completed, 0) = 1 OR t.is_active = 0) THEN 1
         WHEN od.id IS NOT NULL AND EXISTS (SELECT 1 FROM office_documents_history h WHERE h.doc_id = od.id AND h.action IN ('COMPLETE', 'COMPLETED')) THEN 1 ELSE 0 END AS DocDone";
const DMTS_SHIP_DOC_JOIN = "LEFT JOIN tickets t ON i.Kind = N'ticket' AND t.id = i.DocId LEFT JOIN office_documents od ON i.Kind = N'office_document' AND od.id = i.DocId";

/** Is the shipping step of an item in $state still true for the document as it is now? (For Shipping / packed: still in the tagging office; shipped / missing / other: still SHIPPED.) */
function dmts_ship_holds(string $state, string $taggedOffice, ?string $docStatus, ?string $docOffice, bool $docDone): bool {
    $status = strtoupper(trim((string)$docStatus)); $office = trim((string)$docOffice);
    return match ($state) {
        'FOR_SHIPPING', 'ADDED' => !$docDone && in_array($status, DMTS_SHIP_IN_OFFICE, true) && $office !== '' && strcasecmp($office, trim($taggedOffice)) === 0,
        'SHIPPED', 'MISSING', 'OTHER' => $status === 'SHIPPED',
        default => false,
    };
}

/** '' = free to route; otherwise the reason (for the person) why normal routing waits. $conn = the Tracking System connection (dmts_db()); $kind 'ticket' or 'office_document'. */
function dmts_ship_guard($conn, string $kind, int $id): string {
    if (!$conn || $id <= 0) return '';
    $st = @sqlsrv_query($conn, "SELECT TOP (1) i.State, i.TaggedOffice, w.WaybillNo, ".DMTS_SHIP_DOC_COLS."
        FROM dbo.OGS_Items i LEFT JOIN dbo.OGS_Waybills w ON w.Id = i.WaybillId ".DMTS_SHIP_DOC_JOIN."
        WHERE i.Kind = ? AND i.DocId = ? AND i.State IN (N'FOR_SHIPPING', N'ADDED', N'SHIPPED', N'MISSING', N'OTHER') ORDER BY i.Id DESC", [$kind, $id], ['QueryTimeout' => 15]);
    if ($st === false) {
        foreach (sqlsrv_errors(SQLSRV_ERR_ERRORS) ?: [] as $e) if ((int)($e['code'] ?? 0) === 208) return '';   // invalid object name: Ship Document is not installed here
        dmts_log('ship guard');
        return 'The shipping status of this document cannot be checked just now. Try again in a moment.';
    }
    $r = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC);
    sqlsrv_free_stmt($st);
    if (!$r || !dmts_ship_holds((string)$r['State'], (string)$r['TaggedOffice'], $r['DocStatus'], $r['DocOffice'], (int)$r['DocDone'] === 1)) return '';
    $wb = trim((string)($r['WaybillNo'] ?? ''));
    return match ((string)$r['State']) {
        'FOR_SHIPPING' => 'This document is tagged For Shipping. Remove it from shipping (Ship Document › Prepare shipment) before routing it normally.',
        'ADDED' => 'This document is packed in waybill '.$wb.'. The liaison officer must take it out of the waybill before it can be routed normally.',
        'SHIPPED' => 'This document is being shipped under waybill '.$wb.'. It is received through Ship Document › Receive shipment.',
        default => 'This document was not confirmed on arrival (waybill '.$wb.'). The receiving branch confirms it through Ship Document › Waybills.',
    };
}
