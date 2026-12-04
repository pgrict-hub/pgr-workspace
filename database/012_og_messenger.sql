/*
 * OG Workspace v3.20 — MESSENGER tables (OG database). Text and links only; kept permanently.
 * OG creates these by itself the first time Messages opens. Run this in SSMS only if OG says it could not. Safe to re-run.
 */
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.OGM_Conversations', N'U') IS NULL
    CREATE TABLE dbo.OGM_Conversations (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGM_Conversations PRIMARY KEY,
        Kind nvarchar(10) NOT NULL CONSTRAINT DF_OGM_C_Kind DEFAULT (N'direct'), Title nvarchar(120) NOT NULL CONSTRAINT DF_OGM_C_Title DEFAULT (N''),
        DirectKey nvarchar(40) NULL, CreatedBy int NOT NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGM_C_At DEFAULT (SYSUTCDATETIME()),
        LastMessageId int NULL, LastMessageAt datetime2(3) NULL);
GO
IF OBJECT_ID(N'dbo.OGM_Members', N'U') IS NULL
    CREATE TABLE dbo.OGM_Members (ConversationId int NOT NULL, UserId int NOT NULL, RoleName nvarchar(10) NOT NULL CONSTRAINT DF_OGM_M_Role DEFAULT (N'member'),
        JoinedAt datetime2(0) NOT NULL CONSTRAINT DF_OGM_M_Joined DEFAULT (SYSUTCDATETIME()), LeftAt datetime2(0) NULL,
        LastReadId int NOT NULL CONSTRAINT DF_OGM_M_Read DEFAULT (0), IsMuted bit NOT NULL CONSTRAINT DF_OGM_M_Mute DEFAULT (0),
        IsPinned bit NOT NULL CONSTRAINT DF_OGM_M_Pin DEFAULT (0), TypingUntil datetime2(0) NULL,
        CONSTRAINT PK_OGM_Members PRIMARY KEY (ConversationId, UserId));
GO
IF OBJECT_ID(N'dbo.OGM_Messages', N'U') IS NULL
    CREATE TABLE dbo.OGM_Messages (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGM_Messages PRIMARY KEY, ConversationId int NOT NULL, SenderId int NOT NULL,
        Body nvarchar(4000) NOT NULL, Kind nvarchar(10) NOT NULL CONSTRAINT DF_OGM_Msg_Kind DEFAULT (N'text'), ReplyToId int NULL, ClientId nvarchar(40) NULL,
        CreatedAt datetime2(3) NOT NULL CONSTRAINT DF_OGM_Msg_At DEFAULT (SYSUTCDATETIME()), EditedAt datetime2(0) NULL, DeletedAt datetime2(0) NULL,
        ChangedAt datetime2(3) NOT NULL CONSTRAINT DF_OGM_Msg_Changed DEFAULT (SYSUTCDATETIME()));
GO
IF OBJECT_ID(N'dbo.OGM_Reactions', N'U') IS NULL
    CREATE TABLE dbo.OGM_Reactions (MessageId int NOT NULL, UserId int NOT NULL, Emoji nvarchar(8) NOT NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGM_R_At DEFAULT (SYSUTCDATETIME()), CONSTRAINT PK_OGM_Reactions PRIMARY KEY (MessageId, UserId));
GO
IF OBJECT_ID(N'dbo.OGM_Prefs', N'U') IS NULL
    CREATE TABLE dbo.OGM_Prefs (UserId int NOT NULL CONSTRAINT PK_OGM_Prefs PRIMARY KEY, HidePreview bit NOT NULL CONSTRAINT DF_OGM_P_Hide DEFAULT (0));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_Messages_Conv') CREATE INDEX IX_OGM_Messages_Conv ON dbo.OGM_Messages (ConversationId, Id);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_Messages_Changed') CREATE INDEX IX_OGM_Messages_Changed ON dbo.OGM_Messages (ConversationId, ChangedAt);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_Messages_Client') CREATE INDEX IX_OGM_Messages_Client ON dbo.OGM_Messages (SenderId, ClientId);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_Members_User') CREATE INDEX IX_OGM_Members_User ON dbo.OGM_Members (UserId, LeftAt);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_OGM_Conversations_Direct') CREATE UNIQUE INDEX UX_OGM_Conversations_Direct ON dbo.OGM_Conversations (DirectKey) WHERE DirectKey IS NOT NULL;
GO
SELECT name AS created_table FROM sys.tables WHERE name LIKE N'OGM[_]%' ORDER BY name;
GO
