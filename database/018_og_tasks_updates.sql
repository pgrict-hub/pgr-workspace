/*
 * OG Workspace v3.29 — TASKS: Updates (what changed since I last looked), @mentions, attachments on comments, "Waiting for".
 *   OGT_Activity  + ActorHrmisId (who did it, to tell "other people's" updates), CommentId / SubtaskId (deep links)
 *   OGT_Seen      the last update each person has seen on each task (opening a task marks it seen)
 *   OGT_Mentions  the people @mentioned in a comment
 *   OGT_Files     photos (JPG/PNG/WebP) and PDFs attached to comments — stored in the database, no folder on the server
 *   OGT_Tasks     + WaitingNote / WaitingSince / WaitingByName ("Waiting for …" — the task stays open and still counts if missed)
 * OG applies this by itself the first time Tasks opens. Run it in SSMS on the OG database only if OG says it could not.
 * Safe to run more than once: each step checks first. Nothing existing is changed or removed.
 */
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF COL_LENGTH(N'dbo.OGT_Activity', N'ActorHrmisId') IS NULL ALTER TABLE dbo.OGT_Activity ADD ActorHrmisId nvarchar(128) NULL;
GO
IF COL_LENGTH(N'dbo.OGT_Activity', N'CommentId') IS NULL ALTER TABLE dbo.OGT_Activity ADD CommentId int NULL;
GO
IF COL_LENGTH(N'dbo.OGT_Activity', N'SubtaskId') IS NULL ALTER TABLE dbo.OGT_Activity ADD SubtaskId int NULL;
GO
IF COL_LENGTH(N'dbo.OGT_Tasks', N'WaitingNote') IS NULL ALTER TABLE dbo.OGT_Tasks ADD WaitingNote nvarchar(300) NULL, WaitingSince datetime2(0) NULL, WaitingByName nvarchar(200) NULL;
GO
IF OBJECT_ID(N'dbo.OGT_Seen', N'U') IS NULL
    CREATE TABLE dbo.OGT_Seen (HrmisId nvarchar(128) NOT NULL, TaskId int NOT NULL, LastActivityId int NOT NULL CONSTRAINT DF_OGT_Seen_Last DEFAULT (0),
        SeenAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_Seen_At DEFAULT (SYSUTCDATETIME()), CONSTRAINT PK_OGT_Seen PRIMARY KEY (HrmisId, TaskId));
GO
IF OBJECT_ID(N'dbo.OGT_Mentions', N'U') IS NULL
    CREATE TABLE dbo.OGT_Mentions (CommentId int NOT NULL, HrmisId nvarchar(128) NOT NULL, FullName nvarchar(200) NOT NULL CONSTRAINT DF_OGT_Mn_Name DEFAULT (N''),
        TaskId int NOT NULL, CONSTRAINT PK_OGT_Mentions PRIMARY KEY (CommentId, HrmisId));
GO
IF OBJECT_ID(N'dbo.OGT_Files', N'U') IS NULL
    CREATE TABLE dbo.OGT_Files (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGT_Files PRIMARY KEY, TaskId int NOT NULL, CommentId int NULL,
        UploadKey nvarchar(36) NOT NULL, FileName nvarchar(200) NOT NULL CONSTRAINT DF_OGT_F_Name DEFAULT (N''), Mime nvarchar(60) NOT NULL CONSTRAINT DF_OGT_F_Mime DEFAULT (N''),
        SizeBytes int NOT NULL CONSTRAINT DF_OGT_F_Size DEFAULT (0), Content varbinary(max) NULL,
        PartsDone int NOT NULL CONSTRAINT DF_OGT_F_Done DEFAULT (0), PartsTotal int NOT NULL CONSTRAINT DF_OGT_F_Total DEFAULT (1),
        IsComplete bit NOT NULL CONSTRAINT DF_OGT_F_Complete DEFAULT (0),
        UploadedByHrmisId nvarchar(128) NOT NULL, UploadedByName nvarchar(200) NOT NULL CONSTRAINT DF_OGT_F_By DEFAULT (N''),
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_F_At DEFAULT (SYSUTCDATETIME()));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Activity_TaskActor') CREATE INDEX IX_OGT_Activity_TaskActor ON dbo.OGT_Activity (TaskId, Id) INCLUDE (ActorHrmisId);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Activity_At') CREATE INDEX IX_OGT_Activity_At ON dbo.OGT_Activity (CreatedAt);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Seen_Task') CREATE INDEX IX_OGT_Seen_Task ON dbo.OGT_Seen (TaskId);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Mentions_Person') CREATE INDEX IX_OGT_Mentions_Person ON dbo.OGT_Mentions (HrmisId, CommentId);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Files_Task') CREATE INDEX IX_OGT_Files_Task ON dbo.OGT_Files (TaskId, CommentId);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Files_Upload') CREATE INDEX IX_OGT_Files_Upload ON dbo.OGT_Files (UploadKey);
GO
-- Updates start from now: older history is not shown as "new" to everyone on the day of the update
IF NOT EXISTS (SELECT 1 FROM dbo.OGT_Settings WHERE KeyName = N'updates_baseline')
    INSERT dbo.OGT_Settings (KeyName, Value) SELECT N'updates_baseline', CAST(ISNULL(MAX(Id), 0) AS nvarchar(20)) FROM dbo.OGT_Activity;
GO
-- Servers where the v3.23–v3.28 Projects script ran on v3.21 data turned the extra people in charge into Monitors.
-- v3.21 rows have AddedAt (only that version had it) from before the Projects tables existed: make them Responsible again. Once.
IF COL_LENGTH(N'dbo.OGT_TaskPeople', N'IsLead') IS NOT NULL AND COL_LENGTH(N'dbo.OGT_TaskPeople', N'AddedAt') IS NOT NULL AND COL_LENGTH(N'dbo.OGT_TaskPeople', N'RoleName') IS NOT NULL
    AND NOT EXISTS (SELECT 1 FROM dbo.OGT_Settings WHERE KeyName = N'v321_roles_checked')
BEGIN
    DECLARE @since datetime2(0);
    SELECT @since = DATEADD(minute, DATEDIFF(minute, GETDATE(), GETUTCDATE()), create_date) FROM sys.tables WHERE name = N'OGT_Projects';
    IF @since IS NOT NULL
        EXEC sp_executesql N'UPDATE dbo.OGT_TaskPeople SET RoleName = N''responsible'' WHERE RoleName = N''monitor'' AND AddedAt < @s AND NOT EXISTS (SELECT 1 FROM dbo.OGT_Activity a WHERE a.TaskId = dbo.OGT_TaskPeople.TaskId AND a.CreatedAt >= @s)', N'@s datetime2(0)', @s = @since;
    INSERT dbo.OGT_Settings (KeyName, Value) VALUES (N'v321_roles_checked', N'1');
END
GO
SELECT name AS created_table FROM sys.tables WHERE name IN (N'OGT_Seen', N'OGT_Mentions', N'OGT_Files') ORDER BY name;
GO
