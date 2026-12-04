/*
 * OG Workspace v3.29 — remembered phones (the phone app stays signed in) and per-person settings (quiet hours).
 * OG creates these by itself the first time they are needed. Run this in SSMS on the OG database ONLY if the OG
 * database login is not allowed to create tables. Safe to run more than once; nothing existing is changed.
 */
SET NOCOUNT ON;
GO
IF OBJECT_ID(N'dbo.OG_Devices', N'U') IS NULL
    CREATE TABLE dbo.OG_Devices (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OG_Devices PRIMARY KEY, UserId int NOT NULL,
        TokenHash char(64) NOT NULL CONSTRAINT UQ_OG_Devices_Token UNIQUE, Label nvarchar(120) NOT NULL CONSTRAINT DF_OG_Dev_Label DEFAULT (N''),
        UserAgent nvarchar(300) NOT NULL CONSTRAINT DF_OG_Dev_UA DEFAULT (N''), Ip nvarchar(64) NOT NULL CONSTRAINT DF_OG_Dev_Ip DEFAULT (N''),
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_Dev_At DEFAULT (SYSUTCDATETIME()), LastUsedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_Dev_Used DEFAULT (SYSUTCDATETIME()),
        ExpiresAt datetime2(0) NOT NULL, RevokedAt datetime2(0) NULL, RevokedByName nvarchar(160) NOT NULL CONSTRAINT DF_OG_Dev_RevBy DEFAULT (N''),
        RevokeReason nvarchar(60) NOT NULL CONSTRAINT DF_OG_Dev_RevWhy DEFAULT (N''));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OG_Devices_User') CREATE INDEX IX_OG_Devices_User ON dbo.OG_Devices(UserId, RevokedAt);
GO
IF OBJECT_ID(N'dbo.OG_UserSettings', N'U') IS NULL
    CREATE TABLE dbo.OG_UserSettings (UserId int NOT NULL, KeyName nvarchar(60) NOT NULL, Value nvarchar(400) NOT NULL CONSTRAINT DF_OG_US_Value DEFAULT (N''),
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_US_At DEFAULT (SYSUTCDATETIME()), CONSTRAINT PK_OG_UserSettings PRIMARY KEY (UserId, KeyName));
GO
SELECT name AS created_table FROM sys.tables WHERE name IN (N'OG_Devices', N'OG_UserSettings') ORDER BY name;
GO
