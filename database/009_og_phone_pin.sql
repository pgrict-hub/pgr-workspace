/* OG Workspace v3.15 — phone app PIN (OG_AppLock).
   OG creates this table by itself the first time the phone app is used. Run this script by hand ONLY if the OG
   database login is not allowed to create tables. Safe to run more than once. */
SET NOCOUNT ON;
GO
IF OBJECT_ID(N'dbo.OG_AppLock', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OG_AppLock (UserId int NOT NULL CONSTRAINT PK_OG_AppLock PRIMARY KEY, PinHash nvarchar(255) NULL,
        PinVersion int NOT NULL CONSTRAINT DF_OG_AppLock_Ver DEFAULT (1), FailCount int NOT NULL CONSTRAINT DF_OG_AppLock_Fail DEFAULT (0),
        SetAt datetime2(0) NULL, ResetAt datetime2(0) NULL, ResetByName nvarchar(160) NOT NULL CONSTRAINT DF_OG_AppLock_ResetBy DEFAULT (N''));
    PRINT 'Created dbo.OG_AppLock';
END
GO
