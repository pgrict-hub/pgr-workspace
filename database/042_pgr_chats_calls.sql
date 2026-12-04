/*
 * PGR-WORKSPACE v4.0 — 042_pgr_chats_calls.sql                 (phase 3: Chats, calls, attachments, presence)
 * RUN ON: the PGR-WORKSPACE (OG) database — the one that contains dbo.og_users (connection.php 'database', normally [PGR-OG]).
 * SAFE:   re-runnable; adds only what is missing; drops, deletes and truncates nothing. Existing chats are kept as they are.
 *         Nothing is granted to anybody. No data is changed.
 *
 * WHAT IT ADDS
 *   Chats tables that are missing (the same ones Chats made for itself before: OGM_Conversations, OGM_Members,
 *   OGM_Messages, OGM_Reactions, OGM_Prefs, OGM_Pins, OGM_MessageAudit) — so a fresh server needs this script only.
 *   dbo.OGM_Presence           "active now" dot (UserId, SeenAt, Hidden). Its script (026) was never shipped, so the
 *                              dot never worked before. Only yes/no ever leaves the server — never a time.
 *   OGM_Conversations.ListVersion   a counter that moves when the conversation list must be sent again
 *   OGM_Messages.CallId        the one call-history entry of a call (unique)
 *   UX_OGM_Messages_Client     a resent message (same sender, same client id) can never be stored twice
 *   dbo.OGM_Calls, OGM_CallActive, OGM_CallSignals   one-to-one voice / video calls: the call record (history), who is
 *                              in a call right now (one row per person), and the short-lived set-up messages
 *   dbo.OGM_Files              chat attachments (stored in the database, uploaded in small parts)
 *   dbo.OGM_State              turns of the bounded clean-ups (no scheduled task)
 *
 * WRONG DATABASE: the first check stops the script with one STOP line and changes nothing. Statements that name a column
 * this script adds run as dynamic SQL, so they are never compiled on a database where the script stopped.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO

/* ---------------------------------------------------------------- preflight */
IF OBJECT_ID(N'dbo.og_users', N'U') IS NULL OR OBJECT_ID(N'dbo.og_meta', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.ticket_history', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the Tracking System (DMTS) database. Run 042_pgr_chats_calls.sql on the PGR-WORKSPACE (OG) database (connection.php ''database''). Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    ELSE
        RAISERROR(N'STOP: database [%s] is not the PGR-WORKSPACE (OG) database (no dbo.og_users / dbo.og_meta). Select the database in connection.php ''database''. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
PRINT N'042_pgr_chats_calls.sql on database [' + DB_NAME() + N']';
GO

/* ---------------------------------------------------------------- A. Chats tables (as Chats created them before; only what is missing) */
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
IF OBJECT_ID(N'dbo.OGM_Pins', N'U') IS NULL
    CREATE TABLE dbo.OGM_Pins (ConversationId int NOT NULL, MessageId int NOT NULL, PinnedBy int NOT NULL,
        PinnedAt datetime2(0) NOT NULL CONSTRAINT DF_OGM_Pins_At DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_OGM_Pins PRIMARY KEY (ConversationId, MessageId));
GO
IF OBJECT_ID(N'dbo.OGM_MessageAudit', N'U') IS NULL
    CREATE TABLE dbo.OGM_MessageAudit (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGM_MessageAudit PRIMARY KEY,
        MessageId int NOT NULL, ConversationId int NOT NULL, Action nvarchar(10) NOT NULL, ActorId int NOT NULL,
        OldBody nvarchar(4000) NOT NULL, NewBody nvarchar(4000) NULL,
        At datetime2(3) NOT NULL CONSTRAINT DF_OGM_MessageAudit_At DEFAULT (SYSUTCDATETIME()));
GO
IF OBJECT_ID(N'dbo.OGM_Messages', N'U') IS NOT NULL AND COL_LENGTH(N'dbo.OGM_Messages', N'ReplyToId') IS NULL
    ALTER TABLE dbo.OGM_Messages ADD ReplyToId int NULL;
GO
IF OBJECT_ID(N'dbo.OGM_Members', N'U') IS NOT NULL AND COL_LENGTH(N'dbo.OGM_Members', N'DeliveredId') IS NULL
    ALTER TABLE dbo.OGM_Members ADD DeliveredId int NOT NULL CONSTRAINT DF_OGM_Members_DeliveredId DEFAULT (0);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_Messages_Conv' AND object_id = OBJECT_ID(N'dbo.OGM_Messages')) CREATE INDEX IX_OGM_Messages_Conv ON dbo.OGM_Messages (ConversationId, Id);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_Messages_Changed' AND object_id = OBJECT_ID(N'dbo.OGM_Messages')) CREATE INDEX IX_OGM_Messages_Changed ON dbo.OGM_Messages (ConversationId, ChangedAt);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_Members_User' AND object_id = OBJECT_ID(N'dbo.OGM_Members')) CREATE INDEX IX_OGM_Members_User ON dbo.OGM_Members (UserId, LeftAt);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_OGM_Conversations_Direct' AND object_id = OBJECT_ID(N'dbo.OGM_Conversations')) CREATE UNIQUE INDEX UX_OGM_Conversations_Direct ON dbo.OGM_Conversations (DirectKey) WHERE DirectKey IS NOT NULL;
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_MessageAudit_Msg' AND object_id = OBJECT_ID(N'dbo.OGM_MessageAudit')) CREATE INDEX IX_OGM_MessageAudit_Msg ON dbo.OGM_MessageAudit (MessageId, Id);
GO

/* ---------------------------------------------------------------- B. presence (the missing 026): a yes/no "active now" dot */
IF OBJECT_ID(N'dbo.OGM_Presence', N'U') IS NULL
    CREATE TABLE dbo.OGM_Presence (UserId int NOT NULL CONSTRAINT PK_OGM_Presence PRIMARY KEY,
        SeenAt datetime2(0) NOT NULL CONSTRAINT DF_OGM_Presence_Seen DEFAULT (SYSUTCDATETIME()),
        Hidden bit NOT NULL CONSTRAINT DF_OGM_Presence_Hidden DEFAULT (0));
GO

/* ---------------------------------------------------------------- C. list-change counter and the call-history link */
IF COL_LENGTH(N'dbo.OGM_Conversations', N'ListVersion') IS NULL
    ALTER TABLE dbo.OGM_Conversations ADD ListVersion int NOT NULL CONSTRAINT DF_OGM_C_ListVersion DEFAULT (0);
GO
IF COL_LENGTH(N'dbo.OGM_Messages', N'CallId') IS NULL
    ALTER TABLE dbo.OGM_Messages ADD CallId int NULL;
GO
/* one history entry per call (the column was added in the batch above, so the index is made in dynamic SQL) */
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_OGM_Messages_Call' AND object_id = OBJECT_ID(N'dbo.OGM_Messages'))
BEGIN
    EXEC sys.sp_executesql N'CREATE UNIQUE INDEX UX_OGM_Messages_Call ON dbo.OGM_Messages (CallId) WHERE CallId IS NOT NULL;';
END
GO
/* a resent message can never be stored twice: unique (SenderId, ClientId). If old rows already hold duplicates, the index is
   NOT made (nothing is deleted); the script prints which, and Chats keeps its own check meanwhile. */
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_OGM_Messages_Client' AND object_id = OBJECT_ID(N'dbo.OGM_Messages'))
BEGIN
    DECLARE @dup int = (SELECT COUNT(*) FROM (SELECT SenderId, ClientId FROM dbo.OGM_Messages WHERE ClientId IS NOT NULL GROUP BY SenderId, ClientId HAVING COUNT(*) > 1) AS d);
    IF @dup > 0 PRINT N'WARNING: unique index UX_OGM_Messages_Client NOT created: ' + CAST(@dup AS nvarchar(20)) + N' duplicated (SenderId, ClientId) pair(s) in dbo.OGM_Messages. Nothing was deleted; Chats keeps checking duplicates itself. Ask the developer to review those rows.';
    ELSE BEGIN CREATE UNIQUE INDEX UX_OGM_Messages_Client ON dbo.OGM_Messages (SenderId, ClientId) WHERE ClientId IS NOT NULL; PRINT N'Added unique index UX_OGM_Messages_Client.'; END;
END
GO
IF EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_Messages_Client' AND object_id = OBJECT_ID(N'dbo.OGM_Messages'))
   AND EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_OGM_Messages_Client' AND object_id = OBJECT_ID(N'dbo.OGM_Messages'))
    PRINT N'Note: the older index IX_OGM_Messages_Client is now redundant (UX_OGM_Messages_Client covers it). It is left in place; IT may drop it later.';
GO

/* ---------------------------------------------------------------- D. calls (one-to-one voice, optional video; WebRTC in the browser)
   The server never carries audio or video. OGM_Calls = one row per call (kept as history); OGM_CallActive = who is in a call
   right now (primary key UserId: a second active call is impossible); OGM_CallSignals = connection set-up messages, removed a
   few minutes after the call ends. */
IF OBJECT_ID(N'dbo.OGM_Calls', N'U') IS NULL
    CREATE TABLE dbo.OGM_Calls (
        Id             int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGM_Calls PRIMARY KEY,
        ConversationId int           NOT NULL CONSTRAINT FK_OGM_Calls_Conv REFERENCES dbo.OGM_Conversations (Id),
        CallerId       int           NOT NULL,                -- og_users.id (who called)
        CalleeId       int           NOT NULL,                -- og_users.id (who was called)
        Kind           nvarchar(10)  NOT NULL CONSTRAINT DF_OGM_Calls_Kind DEFAULT (N'voice'),      -- voice | video (as started)
        Upgraded       bit           NOT NULL CONSTRAINT DF_OGM_Calls_Upgraded DEFAULT (0),        -- a voice call both agreed to turn into video
        UpgradeBy      int           NULL,                    -- a pending "switch to video?" request
        State          nvarchar(10)  NOT NULL CONSTRAINT DF_OGM_Calls_State DEFAULT (N'ringing'),  -- ringing > accepted > connected > ended
        EndReason      nvarchar(12)  NULL,                    -- completed, cancelled, declined, missed, busy, failed, lost, nomedia, removed
        Version        int           NOT NULL CONSTRAINT DF_OGM_Calls_Version DEFAULT (1),        -- row token: +1 on every change
        ClientId       nvarchar(40)  NULL,                    -- the caller's request id (a retried "Call" never rings twice)
        CallerTab      nvarchar(40)  NOT NULL,                -- the caller's browser tab that owns the call
        OwnerTab       nvarchar(40)  NULL,                    -- the callee's tab that answered (only one can)
        CreatedAt      datetime2(3)  NOT NULL CONSTRAINT DF_OGM_Calls_Created DEFAULT (SYSUTCDATETIME()),
        RingUntil      datetime2(3)  NOT NULL,                -- CreatedAt + 30 seconds (SQL Server clock)
        AnsweredAt     datetime2(3)  NULL,
        ConnectedAt    datetime2(3)  NULL,                    -- media flowing (only then is a call "completed", with a duration)
        EndedAt        datetime2(3)  NULL,
        EndedBy        int           NULL,
        CallerSeenAt   datetime2(3)  NOT NULL CONSTRAINT DF_OGM_Calls_CallerSeen DEFAULT (SYSUTCDATETIME()),   -- heartbeats
        CalleeSeenAt   datetime2(3)  NULL,
        CONSTRAINT CK_OGM_Calls_Kind CHECK (Kind IN (N'voice', N'video')),
        CONSTRAINT CK_OGM_Calls_State CHECK (State IN (N'ringing', N'accepted', N'connected', N'ended')),
        CONSTRAINT CK_OGM_Calls_Reason CHECK (EndReason IS NULL OR EndReason IN (N'completed', N'cancelled', N'declined', N'missed', N'busy', N'failed', N'lost', N'nomedia', N'removed')),
        CONSTRAINT CK_OGM_Calls_Ended CHECK ((State = N'ended' AND EndReason IS NOT NULL AND EndedAt IS NOT NULL) OR (State <> N'ended' AND EndReason IS NULL)),
        CONSTRAINT CK_OGM_Calls_People CHECK (CallerId <> CalleeId));
GO
IF OBJECT_ID(N'dbo.OGM_CallActive', N'U') IS NULL
    CREATE TABLE dbo.OGM_CallActive (
        UserId    int          NOT NULL CONSTRAINT PK_OGM_CallActive PRIMARY KEY,   -- one active call per person
        CallId    int          NOT NULL CONSTRAINT FK_OGM_CallActive_Call REFERENCES dbo.OGM_Calls (Id),
        CreatedAt datetime2(3) NOT NULL CONSTRAINT DF_OGM_CallActive_At DEFAULT (SYSUTCDATETIME()));
GO
IF OBJECT_ID(N'dbo.OGM_CallSignals', N'U') IS NULL
    CREATE TABLE dbo.OGM_CallSignals (
        Id         bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGM_CallSignals PRIMARY KEY,
        CallId     int           NOT NULL CONSTRAINT FK_OGM_CallSignals_Call REFERENCES dbo.OGM_Calls (Id),
        FromUserId int           NOT NULL,
        ToUserId   int           NOT NULL,
        Kind       nvarchar(10)  NOT NULL,                    -- offer | answer | ice | media
        Payload    nvarchar(max) NOT NULL,                    -- bounded by the application (an SDP up to 30,000 characters)
        CreatedAt  datetime2(3)  NOT NULL CONSTRAINT DF_OGM_CallSignals_At DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT CK_OGM_CallSignals_Kind CHECK (Kind IN (N'offer', N'answer', N'ice', N'media')));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_OGM_Calls_Client' AND object_id = OBJECT_ID(N'dbo.OGM_Calls')) CREATE UNIQUE INDEX UX_OGM_Calls_Client ON dbo.OGM_Calls (CallerId, ClientId) WHERE ClientId IS NOT NULL;
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_Calls_State' AND object_id = OBJECT_ID(N'dbo.OGM_Calls')) CREATE INDEX IX_OGM_Calls_State ON dbo.OGM_Calls (State, Id) INCLUDE (RingUntil, CallerSeenAt, CalleeSeenAt, AnsweredAt);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_Calls_Conv' AND object_id = OBJECT_ID(N'dbo.OGM_Calls')) CREATE INDEX IX_OGM_Calls_Conv ON dbo.OGM_Calls (ConversationId, Id);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_CallActive_Call' AND object_id = OBJECT_ID(N'dbo.OGM_CallActive')) CREATE INDEX IX_OGM_CallActive_Call ON dbo.OGM_CallActive (CallId);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_CallSignals_To' AND object_id = OBJECT_ID(N'dbo.OGM_CallSignals')) CREATE INDEX IX_OGM_CallSignals_To ON dbo.OGM_CallSignals (CallId, ToUserId, Id);
GO

/* ---------------------------------------------------------------- E. attachments (stored in the database; uploaded in parts smaller than the request limit) */
IF OBJECT_ID(N'dbo.OGM_Files', N'U') IS NULL
    CREATE TABLE dbo.OGM_Files (
        Id             int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGM_Files PRIMARY KEY,
        ConversationId int            NOT NULL,
        MessageId      int            NULL,                   -- set when the message is sent; NULL = still being uploaded / not posted
        UploadKey      nvarchar(40)   NOT NULL,               -- the upload id made by the browser (parts arrive in order)
        UploaderId     int            NOT NULL,               -- og_users.id
        FileName       nvarchar(200)  NOT NULL,
        Mime           nvarchar(100)  NOT NULL,
        SizeBytes      int            NOT NULL CONSTRAINT DF_OGM_Files_Size DEFAULT (0),
        Content        varbinary(max) NOT NULL,
        Thumb          varbinary(max) NULL,                   -- small JPEG preview of a photo, made by the browser
        Width          int            NULL,
        Height         int            NULL,
        Sha256         char(64)       NULL,
        PartsDone      int            NOT NULL CONSTRAINT DF_OGM_Files_Done DEFAULT (0),
        PartsTotal     int            NOT NULL CONSTRAINT DF_OGM_Files_Total DEFAULT (1),
        IsComplete     bit            NOT NULL CONSTRAINT DF_OGM_Files_Complete DEFAULT (0),
        CreatedAt      datetime2(0)   NOT NULL CONSTRAINT DF_OGM_Files_At DEFAULT (SYSUTCDATETIME()));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_Files_Msg' AND object_id = OBJECT_ID(N'dbo.OGM_Files')) CREATE INDEX IX_OGM_Files_Msg ON dbo.OGM_Files (MessageId) INCLUDE (ConversationId, FileName, Mime, SizeBytes, Width, Height);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_Files_Upload' AND object_id = OBJECT_ID(N'dbo.OGM_Files')) CREATE INDEX IX_OGM_Files_Upload ON dbo.OGM_Files (UploaderId, UploadKey);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_Files_Conv' AND object_id = OBJECT_ID(N'dbo.OGM_Files')) CREATE INDEX IX_OGM_Files_Conv ON dbo.OGM_Files (ConversationId, Id);
GO

/* ---------------------------------------------------------------- F. clean-up turns (one row per job; no scheduled task) */
IF OBJECT_ID(N'dbo.OGM_State', N'U') IS NULL
    CREATE TABLE dbo.OGM_State (KeyName nvarchar(60) NOT NULL CONSTRAINT PK_OGM_State PRIMARY KEY,
        StampedAt datetime2(3) NOT NULL CONSTRAINT DF_OGM_State_At DEFAULT (SYSUTCDATETIME()));
GO

/* ---------------------------------------------------------------- G. record and summary */
IF OBJECT_ID(N'dbo.PGR_Migrations', N'U') IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dbo.PGR_Migrations WHERE KeyName = N'042.installed')
    INSERT dbo.PGR_Migrations (KeyName, Detail) VALUES (N'042.installed', N'Chats presence, calls, attachments and list counters added. No data changed.');
GO
SELECT N'Chats tables present (of 8)' AS [check], (SELECT COUNT(*) FROM sys.tables WHERE name IN (N'OGM_Conversations', N'OGM_Members', N'OGM_Messages', N'OGM_Reactions', N'OGM_Prefs', N'OGM_Pins', N'OGM_MessageAudit', N'OGM_Presence')) AS [count]
UNION ALL SELECT N'Call tables present (of 3)', (SELECT COUNT(*) FROM sys.tables WHERE name IN (N'OGM_Calls', N'OGM_CallActive', N'OGM_CallSignals'))
UNION ALL SELECT N'Attachment and state tables present (of 2)', (SELECT COUNT(*) FROM sys.tables WHERE name IN (N'OGM_Files', N'OGM_State'))
UNION ALL SELECT N'Conversations', (SELECT COUNT(*) FROM dbo.OGM_Conversations)
UNION ALL SELECT N'Unique client-id index present (1 = yes)', (SELECT COUNT(*) FROM sys.indexes WHERE name = N'UX_OGM_Messages_Client' AND object_id = OBJECT_ID(N'dbo.OGM_Messages'));
GO
SET NOEXEC OFF;
GO
