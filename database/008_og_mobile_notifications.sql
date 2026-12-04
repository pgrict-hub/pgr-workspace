/* OG Workspace v3.14 — phone notifications (OG_Push* / OG_Notifications).
   OG creates these tables by itself the first time it is used. Run this script by hand ONLY if the OG database login
   is not allowed to create tables. Safe to run more than once. */
SET NOCOUNT ON;
GO
IF OBJECT_ID(N'dbo.OG_PushConfig', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OG_PushConfig (Id int NOT NULL CONSTRAINT PK_OG_PushConfig PRIMARY KEY, PublicKey nvarchar(200) NOT NULL, PrivateKey nvarchar(max) NOT NULL,
        Subject nvarchar(200) NOT NULL, LastTickAt datetime2(0) NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_PushConfig_At DEFAULT (SYSUTCDATETIME()));
    PRINT 'Created dbo.OG_PushConfig';
END
GO
IF OBJECT_ID(N'dbo.OG_PushSubscriptions', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OG_PushSubscriptions (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OG_PushSubs PRIMARY KEY, UserId int NOT NULL,
        EndpointHash char(64) NOT NULL CONSTRAINT UQ_OG_PushSubs_Endpoint UNIQUE, Endpoint nvarchar(1000) NOT NULL, P256dh nvarchar(200) NOT NULL, AuthSecret nvarchar(100) NOT NULL,
        Platform nvarchar(40) NOT NULL CONSTRAINT DF_OG_PushSubs_Platform DEFAULT (N''), UserAgent nvarchar(300) NOT NULL CONSTRAINT DF_OG_PushSubs_UA DEFAULT (N''),
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_PushSubs_At DEFAULT (SYSUTCDATETIME()), LastSeenAt datetime2(0) NOT NULL CONSTRAINT DF_OG_PushSubs_Seen DEFAULT (SYSUTCDATETIME()),
        LastSuccessAt datetime2(0) NULL, FailCount int NOT NULL CONSTRAINT DF_OG_PushSubs_Fail DEFAULT (0), IsActive bit NOT NULL CONSTRAINT DF_OG_PushSubs_Active DEFAULT (1));
    PRINT 'Created dbo.OG_PushSubscriptions';
END
GO
IF OBJECT_ID(N'dbo.OG_Notifications', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OG_Notifications (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OG_Notifications PRIMARY KEY, UserId int NOT NULL, EventType nvarchar(40) NOT NULL,
        Module nvarchar(20) NOT NULL, ObjectId int NULL, Route nvarchar(200) NOT NULL CONSTRAINT DF_OG_Notif_Route DEFAULT (N''), NeedRoles nvarchar(200) NOT NULL CONSTRAINT DF_OG_Notif_Need DEFAULT (N''),
        DedupeKey nvarchar(120) NULL, Title nvarchar(120) NOT NULL, Body nvarchar(200) NOT NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_Notif_At DEFAULT (SYSUTCDATETIME()), ReadAt datetime2(0) NULL);
    PRINT 'Created dbo.OG_Notifications';
END
GO
IF OBJECT_ID(N'dbo.OG_PushDeliveries', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OG_PushDeliveries (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OG_PushDeliveries PRIMARY KEY, NotificationId int NOT NULL, SubscriptionId int NOT NULL,
        Status nvarchar(12) NOT NULL CONSTRAINT DF_OG_PushDel_Status DEFAULT (N'queued'), Attempts int NOT NULL CONSTRAINT DF_OG_PushDel_Att DEFAULT (0),
        NextAttemptAt datetime2(0) NOT NULL CONSTRAINT DF_OG_PushDel_Next DEFAULT (SYSUTCDATETIME()), LastError nvarchar(300) NOT NULL CONSTRAINT DF_OG_PushDel_Err DEFAULT (N''),
        SentAt datetime2(0) NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_PushDel_At DEFAULT (SYSUTCDATETIME()));
    PRINT 'Created dbo.OG_PushDeliveries';
END
GO
IF OBJECT_ID(N'dbo.OG_NotifyPrefs', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.OG_NotifyPrefs (UserId int NOT NULL, EventType nvarchar(40) NOT NULL, Enabled bit NOT NULL, CONSTRAINT PK_OG_NotifyPrefs PRIMARY KEY (UserId, EventType));
    PRINT 'Created dbo.OG_NotifyPrefs';
END
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'IX_OG_Notif_User' AND object_id=OBJECT_ID(N'dbo.OG_Notifications'))
    CREATE INDEX IX_OG_Notif_User ON dbo.OG_Notifications(UserId, Id DESC);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'UX_OG_Notif_Dedupe' AND object_id=OBJECT_ID(N'dbo.OG_Notifications'))
    CREATE UNIQUE INDEX UX_OG_Notif_Dedupe ON dbo.OG_Notifications(UserId, DedupeKey) WHERE DedupeKey IS NOT NULL;
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'IX_OG_PushDel_Queue' AND object_id=OBJECT_ID(N'dbo.OG_PushDeliveries'))
    CREATE INDEX IX_OG_PushDel_Queue ON dbo.OG_PushDeliveries(Status, NextAttemptAt);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'IX_OG_PushSubs_User' AND object_id=OBJECT_ID(N'dbo.OG_PushSubscriptions'))
    CREATE INDEX IX_OG_PushSubs_User ON dbo.OG_PushSubscriptions(UserId, IsActive);
GO
PRINT 'OG phone notifications: tables ready.';
GO
