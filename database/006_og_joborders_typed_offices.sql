/*
 * OG Workspace v3.10 — Job Orders: "Charged to (fund office)" and "Report to (office)" typed by hand (Oct 5, 2026)
 * Adds OfficeText / FundOfficeText (what prints) and makes the office link optional (kept when the text matches an office).
 *
 * OG applies this by itself the first time Job Orders opens. Run it here only if OG says it could not.
 * Safe to run more than once. Run on the OG database in SQL Server Management Studio.
 */
SET NOCOUNT ON;
IF OBJECT_ID(N'dbo.OGJO_Orders', N'U') IS NULL
BEGIN RAISERROR(N'Run database/004_og_joborders.sql first.', 16, 1); RETURN; END
GO
IF COL_LENGTH(N'dbo.OGJO_Orders', N'OfficeText') IS NULL
    ALTER TABLE dbo.OGJO_Orders ADD OfficeText nvarchar(200) NOT NULL CONSTRAINT DF_OGJO_O_OfficeText DEFAULT (N''),
                                    FundOfficeText nvarchar(200) NOT NULL CONSTRAINT DF_OGJO_O_FundText DEFAULT (N'');
GO
IF COLUMNPROPERTY(OBJECT_ID(N'dbo.OGJO_Orders'), N'OfficeId', 'AllowsNull') = 0     ALTER TABLE dbo.OGJO_Orders ALTER COLUMN OfficeId int NULL;
IF COLUMNPROPERTY(OBJECT_ID(N'dbo.OGJO_Orders'), N'FundOfficeId', 'AllowsNull') = 0 ALTER TABLE dbo.OGJO_Orders ALTER COLUMN FundOfficeId int NULL;
GO
-- Existing orders need nothing: a blank typed text shows and prints the linked office's name, exactly as before.
PRINT 'Job Orders typed-office update applied.';
GO
