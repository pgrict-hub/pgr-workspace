/*
 * OG Workspace v3.10 — Facility Scheduler: payment first (Oct 5, 2026)
 * Private events: staff endorse for payment and type the amount → the requester pays → staff record the OR no. and
 * the amount paid → the EA approves the use. Adds the "paid" status and the payment columns.
 *
 * OG applies this by itself the first time the Facility Scheduler opens. Run it here only if OG says it could not.
 * Safe to run more than once. Run on the OG database in SQL Server Management Studio.
 */
SET NOCOUNT ON;
IF OBJECT_ID(N'dbo.OGFB_Requests', N'U') IS NULL
BEGIN RAISERROR(N'Run database/003_og_facilities.sql first.', 16, 1); RETURN; END
GO
IF NOT EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = N'CK_OGFB_Requests_Status' AND definition LIKE N'%''paid''%')
BEGIN
    IF EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = N'CK_OGFB_Requests_Status')
        ALTER TABLE dbo.OGFB_Requests DROP CONSTRAINT CK_OGFB_Requests_Status;
    ALTER TABLE dbo.OGFB_Requests ADD CONSTRAINT CK_OGFB_Requests_Status
        CHECK (Status IN (N'unverified', N'new', N'awaiting_payment', N'paid', N'confirmed', N'declined', N'expired', N'cancelled', N'lapsed'));
END
GO
IF COL_LENGTH(N'dbo.OGFB_Requests', N'PaidCents') IS NULL      ALTER TABLE dbo.OGFB_Requests ADD PaidCents bigint NULL;
IF COL_LENGTH(N'dbo.OGFB_Requests', N'EndorsedAt') IS NULL     ALTER TABLE dbo.OGFB_Requests ADD EndorsedAt datetime2(0) NULL;
IF COL_LENGTH(N'dbo.OGFB_Requests', N'PaidRecordedBy') IS NULL ALTER TABLE dbo.OGFB_Requests ADD PaidRecordedBy nvarchar(100) NULL, PaidRecordedByName nvarchar(160) NULL, PaidRecordedAt datetime2(0) NULL;
GO
/*
 * Bookings the EA already approved under the old flow (shown as "Endorsed · awaiting payment") are confirmed as soon
 * as staff record their payment — the EA does not need to approve them a second time.
 */
PRINT 'Facility Scheduler payment-first update applied.';
GO
