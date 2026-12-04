/*
 * OG Workspace v3.73 — DIRECTORY (OG database). Safe to re-run; changes nothing that exists.
 * OG creates this table by itself the first time the Directory is opened, and fills it once from directory/seed.json
 * (the "Romblon Provincial Directory" workbook, updated August 19, 2025; the Odiongan sheets are not part of OG). Run this in SSMS only if OG says it could not.
 *   - OGD_Entries: one row per office, person, hospital, agency or committee seat.
 *     Category = provincial · council · hospital · national · mayor
 *   - OGD_Committees: one row per Sangguniang Panlalawigan committee.
 *   - OGD_Seats: one row per seat — which member (OGD_Entries.Id) sits on which committee, as Chairman, Vice Chairman or Member.
 *     Everybody who can sign in may read it. Only Super Admins add, change or remove entries (kept in the audit log).
 */
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.OGD_Entries', N'U') IS NULL
    CREATE TABLE dbo.OGD_Entries (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGD_Entries PRIMARY KEY,
        Category nvarchar(20) NOT NULL,
        Section nvarchar(160) NOT NULL CONSTRAINT DF_OGD_Section DEFAULT (N''),
        Name nvarchar(250) NOT NULL,
        Sub nvarchar(200) NOT NULL CONSTRAINT DF_OGD_Sub DEFAULT (N''),
        Address nvarchar(300) NOT NULL CONSTRAINT DF_OGD_Address DEFAULT (N''),
        Person nvarchar(200) NOT NULL CONSTRAINT DF_OGD_Person DEFAULT (N''),
        Designation nvarchar(250) NOT NULL CONSTRAINT DF_OGD_Desig DEFAULT (N''),
        Landline nvarchar(200) NOT NULL CONSTRAINT DF_OGD_Landline DEFAULT (N''),
        Mobile nvarchar(200) NOT NULL CONSTRAINT DF_OGD_Mobile DEFAULT (N''),
        Email nvarchar(400) NOT NULL CONSTRAINT DF_OGD_Email DEFAULT (N''),
        Notes nvarchar(600) NOT NULL CONSTRAINT DF_OGD_Notes DEFAULT (N''),
        SortOrder int NOT NULL CONSTRAINT DF_OGD_Sort DEFAULT (0),
        IsActive bit NOT NULL CONSTRAINT DF_OGD_Active DEFAULT (1),
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGD_Updated DEFAULT (SYSUTCDATETIME()),
        UpdatedBy int NULL);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGD_Entries_Cat') CREATE INDEX IX_OGD_Entries_Cat ON dbo.OGD_Entries (Category, SortOrder);
GO
IF OBJECT_ID(N'dbo.OGD_Committees', N'U') IS NULL
    CREATE TABLE dbo.OGD_Committees (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGD_Committees PRIMARY KEY,
        Name nvarchar(200) NOT NULL,
        SortOrder int NOT NULL CONSTRAINT DF_OGD_Com_Sort DEFAULT (0),
        IsActive bit NOT NULL CONSTRAINT DF_OGD_Com_Active DEFAULT (1),
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGD_Com_Updated DEFAULT (SYSUTCDATETIME()));
GO
IF OBJECT_ID(N'dbo.OGD_Seats', N'U') IS NULL
    CREATE TABLE dbo.OGD_Seats (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGD_Seats PRIMARY KEY,
        CommitteeId int NOT NULL, EntryId int NOT NULL,
        Role nvarchar(12) NOT NULL,                    -- Chairman · Vice Chairman · Member
        SortOrder int NOT NULL CONSTRAINT DF_OGD_Seat_Sort DEFAULT (0));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGD_Seats_Committee') CREATE INDEX IX_OGD_Seats_Committee ON dbo.OGD_Seats (CommitteeId, SortOrder);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGD_Seats_Entry') CREATE INDEX IX_OGD_Seats_Entry ON dbo.OGD_Seats (EntryId);
GO
SELECT name AS created_table FROM sys.tables WHERE name IN (N'OGD_Entries', N'OGD_Committees', N'OGD_Seats');
GO
