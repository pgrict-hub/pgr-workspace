/* =====================================================================================================
   OG Workspace v3.36 — Document transfers (My Documents > Transferred, My Actions > Incoming / Transferred).
   Run on the OG database (the one with og_users) — NOT on PGR-DMTS.
   OG creates this table by itself on first use when its login may CREATE TABLE; run this script when it may not.
   SAFE: creates the missing table and indexes only; idempotent; no change to existing tables or data.
   Nothing is written to DMTS until the receiver accepts; then one new route line is added there.
   ===================================================================================================== */
SET NOCOUNT ON;
GO

IF OBJECT_ID(N'dbo.OGD_Transfers', N'U') IS NULL
    CREATE TABLE dbo.OGD_Transfers (
        Id             int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGD_Transfers PRIMARY KEY,
        Kind           nvarchar(20)  NOT NULL,                                   -- ticket | office_document
        DocId          int           NOT NULL,                                   -- DMTS tickets.id / office_documents.id
        TrackingNumber nvarchar(100) NOT NULL,
        FromId         nvarchar(100) NOT NULL,                                   -- DMTS users.id of the sender
        FromName       nvarchar(300) NOT NULL CONSTRAINT DF_OGD_Transfers_FromName DEFAULT (N''),
        ToId           nvarchar(100) NOT NULL,                                   -- DMTS users.id of the co-worker
        ToName         nvarchar(300) NOT NULL CONSTRAINT DF_OGD_Transfers_ToName DEFAULT (N''),
        Status         nvarchar(12)  NOT NULL CONSTRAINT DF_OGD_Transfers_Status DEFAULT (N'PENDING'),   -- PENDING | ACCEPTED | CANCELLED
        Note           nvarchar(400) NOT NULL CONSTRAINT DF_OGD_Transfers_Note DEFAULT (N''),
        CreatedAt      datetime2(0)  NOT NULL CONSTRAINT DF_OGD_Transfers_CreatedAt DEFAULT (SYSDATETIME()),
        DecidedAt      datetime2(0)  NULL);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGD_Transfers_To' AND object_id = OBJECT_ID(N'dbo.OGD_Transfers'))
    CREATE INDEX IX_OGD_Transfers_To ON dbo.OGD_Transfers (ToId, Status);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGD_Transfers_From' AND object_id = OBJECT_ID(N'dbo.OGD_Transfers'))
    CREATE INDEX IX_OGD_Transfers_From ON dbo.OGD_Transfers (FromId, Status);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGD_Transfers_Doc' AND object_id = OBJECT_ID(N'dbo.OGD_Transfers'))
    CREATE INDEX IX_OGD_Transfers_Doc ON dbo.OGD_Transfers (Kind, DocId, Status);
GO
