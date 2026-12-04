/* =====================================================================================================
   OG Workspace v3.29 — Documents (DMTS) alerts: watched documents, "Remind the next office", search rate limit,
   and the time-based check markers. Run on the OG database (the one with og_users) — NOT on PGR-DMTS.
   OG creates these by itself on first use when its login may CREATE TABLE; run this script when it may not.
   SAFE: creates missing tables/indexes only; idempotent; no change to existing data. Nothing is written to DMTS.
   ===================================================================================================== */
SET NOCOUNT ON;
GO

IF OBJECT_ID(N'dbo.OGD_Watch', N'U') IS NULL
    CREATE TABLE dbo.OGD_Watch (
        Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGD_Watch PRIMARY KEY,
        UserId int NOT NULL,                                   -- og_users.id
        TrackingNumber nvarchar(100) NOT NULL,                 -- DMTS tracking number
        Kind nvarchar(20) NOT NULL CONSTRAINT DF_OGD_Watch_Kind DEFAULT (N''),            -- ticket | office_document
        LastRouteId bigint NULL,                               -- id of the latest DMTS route row seen (ticket_history / office_documents_history)
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGD_Watch_CreatedAt DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT UQ_OGD_Watch_User_Code UNIQUE (UserId, TrackingNumber));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGD_Watch_Code' AND object_id = OBJECT_ID(N'dbo.OGD_Watch'))
    CREATE INDEX IX_OGD_Watch_Code ON dbo.OGD_Watch (TrackingNumber);
GO

IF OBJECT_ID(N'dbo.OGD_Reminders', N'U') IS NULL
    CREATE TABLE dbo.OGD_Reminders (
        Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGD_Reminders PRIMARY KEY,
        TrackingNumber nvarchar(100) NOT NULL,
        DayKey date NOT NULL,                                  -- Manila calendar day: one reminder per document per day
        Destination nvarchar(400) NOT NULL CONSTRAINT DF_OGD_Reminders_Dest DEFAULT (N''),
        SentBy int NOT NULL,                                   -- og_users.id
        SentByName nvarchar(250) NOT NULL CONSTRAINT DF_OGD_Reminders_Name DEFAULT (N''),
        SentAt datetime2(0) NOT NULL CONSTRAINT DF_OGD_Reminders_SentAt DEFAULT (SYSUTCDATETIME()),
        Recipients int NOT NULL CONSTRAINT DF_OGD_Reminders_Rcpt DEFAULT (0),
        CONSTRAINT UQ_OGD_Reminders_Code_Day UNIQUE (TrackingNumber, DayKey));
GO

IF OBJECT_ID(N'dbo.OGD_RateLimit', N'U') IS NULL
    CREATE TABLE dbo.OGD_RateLimit (
        UserId int NOT NULL, Kind nvarchar(20) NOT NULL, WindowStart datetime NOT NULL,
        Hits int NOT NULL CONSTRAINT DF_OGD_RateLimit_Hits DEFAULT (0),
        CONSTRAINT PK_OGD_RateLimit PRIMARY KEY (UserId, Kind, WindowStart));
GO

IF OBJECT_ID(N'dbo.OGD_State', N'U') IS NULL
    CREATE TABLE dbo.OGD_State (
        KeyName nvarchar(60) NOT NULL CONSTRAINT PK_OGD_State PRIMARY KEY,
        At datetime2(0) NOT NULL CONSTRAINT DF_OGD_State_At DEFAULT (SYSUTCDATETIME()));
GO
