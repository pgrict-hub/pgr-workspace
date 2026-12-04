/* =====================================================================================================
   OG Workspace v3.9 — JOB ORDERS module tables
   Run once in SQL Server Management Studio on the OG database (the same database as og_users, OGAR_*, OGFB_*).
   Safe to run again: every statement checks first and only adds what is missing. Nothing is dropped or changed.
   ===================================================================================================== */
SET ANSI_NULLS ON;
SET QUOTED_IDENTIFIER ON;
SET ANSI_PADDING ON;
SET ANSI_WARNINGS ON;
SET ARITHABORT ON;
SET CONCAT_NULL_YIELDS_NULL ON;
SET NUMERIC_ROUNDABORT OFF;
GO

IF OBJECT_ID(N'dbo.OGJO_Access', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OGJO_Access (ActorId nvarchar(40) NOT NULL, DisplayName nvarchar(160) NOT NULL, RoleName nvarchar(20) NOT NULL, IsActive bit NOT NULL CONSTRAINT DF_OGJO_Access_Active DEFAULT (1), CONSTRAINT PK_OGJO_Access PRIMARY KEY (ActorId, RoleName));
    PRINT 'Created dbo.OGJO_Access';
END
ELSE PRINT 'dbo.OGJO_Access already exists';
GO

IF OBJECT_ID(N'dbo.OGJO_Settings', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OGJO_Settings (KeyName nvarchar(60) NOT NULL CONSTRAINT PK_OGJO_Settings PRIMARY KEY, Value nvarchar(max) NOT NULL, UpdatedBy nvarchar(40) NULL, UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGJO_Settings_At DEFAULT (SYSUTCDATETIME()));
    PRINT 'Created dbo.OGJO_Settings';
END
ELSE PRINT 'dbo.OGJO_Settings already exists';
GO

IF OBJECT_ID(N'dbo.OGJO_Offices', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OGJO_Offices (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Offices PRIMARY KEY, Code nvarchar(40) NOT NULL, Name nvarchar(200) NOT NULL, SysId int NULL, IsActive bit NOT NULL CONSTRAINT DF_OGJO_Offices_Active DEFAULT (1), SortOrder int NOT NULL CONSTRAINT DF_OGJO_Offices_Sort DEFAULT (100), CONSTRAINT UQ_OGJO_Offices_Code UNIQUE (Code));
    PRINT 'Created dbo.OGJO_Offices';
END
ELSE PRINT 'dbo.OGJO_Offices already exists';
GO

IF OBJECT_ID(N'dbo.OGJO_Stations', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OGJO_Stations (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Stations PRIMARY KEY, OfficeId int NOT NULL, Name nvarchar(160) NOT NULL, IsActive bit NOT NULL CONSTRAINT DF_OGJO_Stations_Active DEFAULT (1), CONSTRAINT UQ_OGJO_Stations UNIQUE (OfficeId, Name));
    PRINT 'Created dbo.OGJO_Stations';
END
ELSE PRINT 'dbo.OGJO_Stations already exists';
GO

IF OBJECT_ID(N'dbo.OGJO_Funds', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OGJO_Funds (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Funds PRIMARY KEY, OfficeId int NOT NULL, Name nvarchar(160) NOT NULL, IsActive bit NOT NULL CONSTRAINT DF_OGJO_Funds_Active DEFAULT (1), CONSTRAINT UQ_OGJO_Funds UNIQUE (OfficeId, Name));
    PRINT 'Created dbo.OGJO_Funds';
END
ELSE PRINT 'dbo.OGJO_Funds already exists';
GO

IF OBJECT_ID(N'dbo.OGJO_Positions', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OGJO_Positions (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Positions PRIMARY KEY, Name nvarchar(120) NOT NULL, UsedCount int NOT NULL CONSTRAINT DF_OGJO_Positions_Used DEFAULT (0), CONSTRAINT UQ_OGJO_Positions UNIQUE (Name));
    PRINT 'Created dbo.OGJO_Positions';
END
ELSE PRINT 'dbo.OGJO_Positions already exists';
GO

IF OBJECT_ID(N'dbo.OGJO_Persons', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OGJO_Persons (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Persons PRIMARY KEY,
    FullName nvarchar(200) NOT NULL, LastName nvarchar(80) NOT NULL CONSTRAINT DF_OGJO_P_Last DEFAULT (N''), FirstName nvarchar(80) NOT NULL CONSTRAINT DF_OGJO_P_First DEFAULT (N''), MiddleName nvarchar(80) NOT NULL CONSTRAINT DF_OGJO_P_Middle DEFAULT (N''), ExtName nvarchar(20) NOT NULL CONSTRAINT DF_OGJO_P_Ext DEFAULT (N''),
    NameKey nvarchar(200) NOT NULL, Sex nvarchar(10) NOT NULL CONSTRAINT DF_OGJO_P_Sex DEFAULT (N''), BirthDate date NULL, Mobile nvarchar(40) NOT NULL CONSTRAINT DF_OGJO_P_Mobile DEFAULT (N''), Email nvarchar(160) NOT NULL CONSTRAINT DF_OGJO_P_Email DEFAULT (N''),
    RegionCode nvarchar(12) NOT NULL CONSTRAINT DF_OGJO_P_Reg DEFAULT (N''), ProvCode nvarchar(12) NOT NULL CONSTRAINT DF_OGJO_P_Prov DEFAULT (N''), CityMunCode nvarchar(12) NOT NULL CONSTRAINT DF_OGJO_P_City DEFAULT (N''), BrgyCode nvarchar(12) NOT NULL CONSTRAINT DF_OGJO_P_Brgy DEFAULT (N''),
    StreetAddress nvarchar(200) NOT NULL CONSTRAINT DF_OGJO_P_Street DEFAULT (N''), AddressText nvarchar(300) NOT NULL CONSTRAINT DF_OGJO_P_Addr DEFAULT (N''),
    Tin nvarchar(30) NOT NULL CONSTRAINT DF_OGJO_P_Tin DEFAULT (N''), PhilHealth nvarchar(30) NOT NULL CONSTRAINT DF_OGJO_P_PH DEFAULT (N''), PagIbig nvarchar(30) NOT NULL CONSTRAINT DF_OGJO_P_PI DEFAULT (N''), Sss nvarchar(30) NOT NULL CONSTRAINT DF_OGJO_P_Sss DEFAULT (N''),
    BankAccountEnc nvarchar(max) NULL, BankLast4 nvarchar(4) NOT NULL CONSTRAINT DF_OGJO_P_Last4 DEFAULT (N''), BankName nvarchar(60) NOT NULL CONSTRAINT DF_OGJO_P_Bank DEFAULT (N'Landbank'),
    EmergencyName nvarchar(120) NOT NULL CONSTRAINT DF_OGJO_P_EmN DEFAULT (N''), EmergencyContact nvarchar(80) NOT NULL CONSTRAINT DF_OGJO_P_EmC DEFAULT (N''),
    Photo varbinary(max) NULL, PhotoType nvarchar(40) NULL, IdScan varbinary(max) NULL, IdScanType nvarchar(40) NULL, IdScanName nvarchar(160) NULL,
    IsOgCharged bit NOT NULL CONSTRAINT DF_OGJO_P_Og DEFAULT (0), Notes nvarchar(1000) NOT NULL CONSTRAINT DF_OGJO_P_Notes DEFAULT (N''),
    CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGJO_P_Created DEFAULT (SYSUTCDATETIME()), UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGJO_P_Updated DEFAULT (SYSUTCDATETIME()), Version int NOT NULL CONSTRAINT DF_OGJO_P_Ver DEFAULT (1));
    PRINT 'Created dbo.OGJO_Persons';
END
ELSE PRINT 'dbo.OGJO_Persons already exists';
GO

IF OBJECT_ID(N'dbo.OGJO_Orders', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OGJO_Orders (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Orders PRIMARY KEY,
    Yr smallint NOT NULL, Seq int NULL, ControlNo nvarchar(20) NULL, TempNo nvarchar(24) NOT NULL,
    PersonId int NOT NULL, Position nvarchar(120) NOT NULL, OfficeId int NOT NULL, Station nvarchar(160) NOT NULL CONSTRAINT DF_OGJO_O_Station DEFAULT (N''),
    FundOfficeId int NOT NULL, FundName nvarchar(200) NOT NULL,
    OrderDate date NOT NULL, EffectiveFrom date NOT NULL, EffectiveTo date NOT NULL,
    Status nvarchar(20) NOT NULL CONSTRAINT DF_OGJO_O_Status DEFAULT (N'draft'), SignatureMode nvarchar(20) NOT NULL CONSTRAINT DF_OGJO_O_Sign DEFAULT (N''),
    Remarks nvarchar(1000) NOT NULL CONSTRAINT DF_OGJO_O_Remarks DEFAULT (N''), ImportRemarks nvarchar(200) NOT NULL CONSTRAINT DF_OGJO_O_ImpRem DEFAULT (N''), RenewalOfId int NULL, IsImported bit NOT NULL CONSTRAINT DF_OGJO_O_Imp DEFAULT (0),
    CreatedBy nvarchar(40) NOT NULL, CreatedByName nvarchar(160) NOT NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGJO_O_Created DEFAULT (SYSUTCDATETIME()),
    SubmittedAt datetime2(0) NULL, ApprovedBy nvarchar(40) NULL, ApprovedByName nvarchar(160) NULL, ApprovedAt datetime2(0) NULL, SignedAt datetime2(0) NULL, SignCertSerial nvarchar(80) NULL,
    EndedAt datetime2(0) NULL, EndedBy nvarchar(40) NULL, EndedByName nvarchar(160) NULL,
    Pdf varbinary(max) NULL, PdfSigned bit NOT NULL CONSTRAINT DF_OGJO_O_PdfSigned DEFAULT (0), Version int NOT NULL CONSTRAINT DF_OGJO_O_Ver DEFAULT (1));
    PRINT 'Created dbo.OGJO_Orders';
END
ELSE PRINT 'dbo.OGJO_Orders already exists';
GO

IF OBJECT_ID(N'dbo.OGJO_Sequences', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OGJO_Sequences (Yr smallint NOT NULL CONSTRAINT PK_OGJO_Sequences PRIMARY KEY, LastSeq int NOT NULL CONSTRAINT DF_OGJO_Seq DEFAULT (0), LastTemp int NOT NULL CONSTRAINT DF_OGJO_Temp DEFAULT (0));
    PRINT 'Created dbo.OGJO_Sequences';
END
ELSE PRINT 'dbo.OGJO_Sequences already exists';
GO

IF OBJECT_ID(N'dbo.OGJO_Compliance', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OGJO_Compliance (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Compliance PRIMARY KEY, PersonId int NOT NULL, OrderId int NULL, Period char(7) NOT NULL,
    DtrAt datetime2(0) NULL, DtrBy nvarchar(160) NULL, ArAt datetime2(0) NULL, ArBy nvarchar(160) NULL, Note nvarchar(300) NOT NULL CONSTRAINT DF_OGJO_C_Note DEFAULT (N''), CONSTRAINT UQ_OGJO_Compliance UNIQUE (PersonId, Period));
    PRINT 'Created dbo.OGJO_Compliance';
END
ELSE PRINT 'dbo.OGJO_Compliance already exists';
GO

IF OBJECT_ID(N'dbo.OGJO_Audit', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OGJO_Audit (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Audit PRIMARY KEY, OrderId int NULL, PersonId int NULL, ActorId nvarchar(40) NOT NULL, ActorName nvarchar(160) NOT NULL, ActionName nvarchar(40) NOT NULL, Summary nvarchar(500) NOT NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGJO_A_At DEFAULT (SYSUTCDATETIME()));
    PRINT 'Created dbo.OGJO_Audit';
END
ELSE PRINT 'dbo.OGJO_Audit already exists';
GO

IF OBJECT_ID(N'dbo.OGJO_Uploads', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OGJO_Uploads (Id char(36) NOT NULL CONSTRAINT PK_OGJO_Uploads PRIMARY KEY, Kind nvarchar(20) NOT NULL, Name nvarchar(200) NOT NULL, Content varbinary(max) NOT NULL, ActorId nvarchar(40) NOT NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGJO_U_At DEFAULT (SYSUTCDATETIME()));
    PRINT 'Created dbo.OGJO_Uploads';
END
ELSE PRINT 'dbo.OGJO_Uploads already exists';
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGJO_Orders_Control')
BEGIN
    CREATE UNIQUE INDEX IX_OGJO_Orders_Control ON dbo.OGJO_Orders(Yr, Seq) WHERE Seq IS NOT NULL;
    PRINT 'Created index IX_OGJO_Orders_Control';
END
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGJO_Orders_Person')
BEGIN
    CREATE INDEX IX_OGJO_Orders_Person ON dbo.OGJO_Orders(PersonId, Status);
    PRINT 'Created index IX_OGJO_Orders_Person';
END
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGJO_Orders_Status')
BEGIN
    CREATE INDEX IX_OGJO_Orders_Status ON dbo.OGJO_Orders(Status, Yr, Seq);
    PRINT 'Created index IX_OGJO_Orders_Status';
END
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGJO_Persons_Key')
BEGIN
    CREATE INDEX IX_OGJO_Persons_Key ON dbo.OGJO_Persons(NameKey);
    PRINT 'Created index IX_OGJO_Persons_Key';
END
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGJO_Audit_Order')
BEGIN
    CREATE INDEX IX_OGJO_Audit_Order ON dbo.OGJO_Audit(OrderId, Id);
    PRINT 'Created index IX_OGJO_Audit_Order';
END
GO

/* -----------------------------------------------------------------------------------------------------
   Check: should list 12 tables.
   ----------------------------------------------------------------------------------------------------- */
SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME LIKE 'OGJO[_]%' ORDER BY TABLE_NAME;
GO

/* -----------------------------------------------------------------------------------------------------
   OPTIONAL — official office list and PSGC addresses.
   Job Orders reads MasterList.dbo.OfficeMainCat (Settings → Sync from MasterList) and the PSGC tables of the
   `philippines` database (address dropdowns) with the SAME SQL login as OG (connection.php → username).
   If setup_check.php says those databases are not reachable, a DBA runs the block below, replacing
   [OG_LOGIN] with that login name. Without it everything still works: offices are typed in Settings and
   addresses are typed as text.
   -----------------------------------------------------------------------------------------------------
USE [MasterList];
IF USER_ID(N'OG_LOGIN') IS NULL CREATE USER [OG_LOGIN] FOR LOGIN [OG_LOGIN];
GRANT SELECT ON dbo.OfficeMainCat TO [OG_LOGIN];
GO
USE [philippines];
IF USER_ID(N'OG_LOGIN') IS NULL CREATE USER [OG_LOGIN] FOR LOGIN [OG_LOGIN];
GRANT SELECT ON dbo.refregion TO [OG_LOGIN];
GRANT SELECT ON dbo.refprovince TO [OG_LOGIN];
GRANT SELECT ON dbo.refcitymun TO [OG_LOGIN];
GRANT SELECT ON dbo.refbrgy TO [OG_LOGIN];
GO
*/
