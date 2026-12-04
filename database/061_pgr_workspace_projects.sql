/*
 * PGR-WORKSPACE v4.6.0 - 061_pgr_workspace_projects.sql      (Projects: the 19 PRJ_ tables of the new database, filled once from the Tasks tables of PGR-OG)
 * RUN ON: the PGR-WORKSPACE database that script 059 made - select it in SSMS before you press Execute - with an administrator login, the same one as for 060.
 *         The application's own login is not used here. The name of the database is set in the first DECLARE line of the script, as in 060.
 * NEEDS:  060_pgr_workspace_users_rights.sql run first (it records 060.tables), and the 19 OGT_ tables in PGR-OG (the Tasks tables of scripts 011-018 and 027). PGR-OG is only READ.
 * SAFE:   re-runnable. It creates the tables that are missing and copies the rows ONCE: the copy runs in one transaction, so either every table is copied or none, and it is recorded as
 *         061.projects_copied in dbo.WS_Migrations. A second run creates nothing, copies nothing and says when the copy was made (a second copy would collide on ids).
 *         Nothing in PGR-OG is changed or removed, and nothing in this database is overwritten or removed.
 *
 * WHAT IT DOES
 *   1. Stops on the wrong database, when the OG database is not named PGR-OG on this server, when script 060 has not been run, or when a Tasks table of PGR-OG is missing or has another
 *      number of columns than the live one (it would copy too little).
 *   2. Creates the 19 PRJ_ tables, each exactly like the live OGT_ table of PGR-OG: the same columns, types, defaults, keys and indexes, the names changed from OGT_ to PRJ_, no foreign key.
 *      Records 061.tables.
 *   3. Copies the rows of every OGT_ table into its PRJ_ table with the same ids (SET IDENTITY_INSERT ON and OFF for the 12 tables that have an identity column; the counters then
 *      go on after the highest copied id). Records 061.projects_copied with the UTC time at which the copy began: the application uses that time to leave the Tasks notifications that
 *      the older OG writes after the copy with the older OG.
 *   4. Shows, per table, the rows in PGR-OG and the rows here (062 compares them in detail).
 * Run it in a quiet moment (it takes seconds): the older OG keeps writing to its OGT_ tables, and what it writes after the copy does not reach the new tables.
 * If PGR-OG is not named PGR-OG on this server: use Find and Replace on [PGR-OG] in this script (every use of the name has the brackets). The first message then says so; SSMS may add
 * "Database ... does not exist" for the batches after it (SQL Server reads every database name of a batch before it runs the batch): the same fact, nothing was changed.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;   -- PRJ_Tasks has a filtered unique index: it needs these
GO
DECLARE @WorkspaceDatabase sysname = N'PGR-WORKSPACE';   -- the database script 059 made; change the name here only if you gave it another name there (it is the same name as 'workspace_database' in connection.php)
DECLARE @og sysname = REPLACE(REPLACE(N'[PGR-OG]', N'[', N''), N']', N'');   -- the OG database
DECLARE @db sysname = DB_NAME();
IF DB_ID() <= 4 OR @db IN (@og, N'PGR-DMTS', N'OPAD-HRMIS')
BEGIN
    RAISERROR(N'STOP: [%s] is not the PGR-WORKSPACE database (it is a system database, PGR-OG, the Tracking System database PGR-DMTS or the HRMIS database OPAD-HRMIS). In SSMS select the database [%s] and run this script again. Nothing was changed.', 16, 1, @db, @WorkspaceDatabase) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
IF DB_NAME() <> @WorkspaceDatabase
BEGIN
    RAISERROR(N'STOP: this script is running in [%s], but @WorkspaceDatabase in the first DECLARE line says [%s]. Select that database in SSMS, or change the name in that line if you gave the database another name in script 059. Nothing was changed.', 16, 1, @db, @WorkspaceDatabase) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
IF DB_ID(@og) IS NULL
BEGIN
    RAISERROR(N'STOP: the OG database is not named PGR-OG on this server: use Find and Replace on [PGR-OG] in this script, then run it again. Nothing was changed.', 16, 1) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
IF OBJECT_ID(N'dbo.WS_Migrations', N'U') IS NULL
BEGIN
    RAISERROR(N'STOP: script 060_pgr_workspace_users_rights.sql has not been run on [%s] yet (there is no dbo.WS_Migrations). Run 060 first, then this script. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
ELSE IF NOT EXISTS (SELECT 1 FROM dbo.WS_Migrations WHERE KeyName = N'060.tables')
BEGIN
    RAISERROR(N'STOP: script 060 has not recorded 060.tables on [%s]. Run 060_pgr_workspace_users_rights.sql first (and read its messages), then this script. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
GO
-- every Tasks table must be in PGR-OG with the number of columns of the live one: a table with more columns would be copied without them
-- (a batch of its own: SQL Server reads every database name of a batch before it runs the batch, so the message about a missing PGR-OG above comes first)
DECLARE @bad nvarchar(1000);
SELECT @bad = ISNULL(@bad + N', ', N'') + e.table_name
FROM (VALUES
    (N'OGT_Activity', 10), (N'OGT_Comments', 6), (N'OGT_DivisionMembers', 4), (N'OGT_Divisions', 4),
    (N'OGT_Files', 14), (N'OGT_Mentions', 4), (N'OGT_ProjectMembers', 4), (N'OGT_Projects', 10),
    (N'OGT_ProjectStatus', 7), (N'OGT_RecurrencePeople', 4), (N'OGT_Recurrences', 23), (N'OGT_RecurrenceSubtasks', 6),
    (N'OGT_Sections', 4), (N'OGT_Seen', 4), (N'OGT_Settings', 3), (N'OGT_Subtasks', 11),
    (N'OGT_TaskItems', 13), (N'OGT_TaskPeople', 4), (N'OGT_Tasks', 27)) AS e(table_name, column_count)
LEFT JOIN (SELECT t.name, COUNT(*) AS column_count
           FROM [PGR-OG].sys.tables t
           JOIN [PGR-OG].sys.schemas sc ON sc.schema_id = t.schema_id AND sc.name = N'dbo'
           JOIN [PGR-OG].sys.columns c ON c.object_id = t.object_id
           GROUP BY t.name) x ON x.name = e.table_name
WHERE x.column_count IS NULL OR x.column_count <> e.column_count;
IF @bad IS NOT NULL
BEGIN
    RAISERROR(N'STOP: PGR-OG does not have these Tasks tables as expected (missing, or another number of columns than the live ones): %s. Nothing was changed. Tell the developer.', 16, 1, @bad) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
PRINT N'061_pgr_workspace_projects.sql on database [' + DB_NAME() + N']';
GO
IF OBJECT_ID(N'dbo.PRJ_Activity', N'U') IS NULL
    CREATE TABLE dbo.PRJ_Activity (
        Id int IDENTITY(1,1) NOT NULL,
        TaskId int NULL,
        RecurrenceId int NULL,
        ActorName nvarchar(200) NOT NULL,
        ActionName nvarchar(40) NOT NULL,
        Summary nvarchar(500) NOT NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_Activity_CreatedAt DEFAULT (SYSUTCDATETIME()),
        ActorHrmisId nvarchar(128) NULL,
        CommentId int NULL,
        SubtaskId int NULL,
        CONSTRAINT PK_PRJ_Activity PRIMARY KEY CLUSTERED (Id));
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Activity_At' AND object_id = OBJECT_ID(N'dbo.PRJ_Activity'))
    CREATE INDEX IX_PRJ_Activity_At ON dbo.PRJ_Activity (CreatedAt);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Activity_Task' AND object_id = OBJECT_ID(N'dbo.PRJ_Activity'))
    CREATE INDEX IX_PRJ_Activity_Task ON dbo.PRJ_Activity (TaskId, Id);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Activity_TaskActor' AND object_id = OBJECT_ID(N'dbo.PRJ_Activity'))
    CREATE INDEX IX_PRJ_Activity_TaskActor ON dbo.PRJ_Activity (TaskId, Id) INCLUDE (ActorHrmisId);
GO
IF OBJECT_ID(N'dbo.PRJ_Comments', N'U') IS NULL
    CREATE TABLE dbo.PRJ_Comments (
        Id int IDENTITY(1,1) NOT NULL,
        TaskId int NOT NULL,
        AuthorHrmisId nvarchar(128) NOT NULL,
        AuthorName nvarchar(200) NOT NULL,
        Body nvarchar(2000) NOT NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_Comments_CreatedAt DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PRJ_Comments PRIMARY KEY (Id));
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Comments_Task' AND object_id = OBJECT_ID(N'dbo.PRJ_Comments'))
    CREATE INDEX IX_PRJ_Comments_Task ON dbo.PRJ_Comments (TaskId, Id);
GO
IF OBJECT_ID(N'dbo.PRJ_DivisionMembers', N'U') IS NULL
    CREATE TABLE dbo.PRJ_DivisionMembers (
        DivisionId int NOT NULL,
        HrmisId nvarchar(128) NOT NULL,
        FullName nvarchar(200) NOT NULL CONSTRAINT DF_PRJ_DivisionMembers_FullName DEFAULT (N''),
        IsHead bit NOT NULL CONSTRAINT DF_PRJ_DivisionMembers_IsHead DEFAULT (0),
        CONSTRAINT PK_PRJ_DivisionMembers PRIMARY KEY (DivisionId, HrmisId));
GO
IF OBJECT_ID(N'dbo.PRJ_Divisions', N'U') IS NULL
    CREATE TABLE dbo.PRJ_Divisions (
        Id int IDENTITY(1,1) NOT NULL,
        Name nvarchar(160) NOT NULL,
        IsActive bit NOT NULL CONSTRAINT DF_PRJ_Divisions_IsActive DEFAULT (1),
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_Divisions_CreatedAt DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PRJ_Divisions PRIMARY KEY (Id),
        CONSTRAINT UQ_PRJ_Divisions_Name UNIQUE (Name));
GO
IF OBJECT_ID(N'dbo.PRJ_Files', N'U') IS NULL
    CREATE TABLE dbo.PRJ_Files (
        Id int IDENTITY(1,1) NOT NULL,
        TaskId int NOT NULL,
        CommentId int NULL,
        UploadKey nvarchar(36) NOT NULL,
        FileName nvarchar(200) NOT NULL CONSTRAINT DF_PRJ_Files_FileName DEFAULT (N''),
        Mime nvarchar(60) NOT NULL CONSTRAINT DF_PRJ_Files_Mime DEFAULT (N''),
        SizeBytes int NOT NULL CONSTRAINT DF_PRJ_Files_SizeBytes DEFAULT (0),
        Content varbinary(max) NULL,
        PartsDone int NOT NULL CONSTRAINT DF_PRJ_Files_PartsDone DEFAULT (0),
        PartsTotal int NOT NULL CONSTRAINT DF_PRJ_Files_PartsTotal DEFAULT (1),
        IsComplete bit NOT NULL CONSTRAINT DF_PRJ_Files_IsComplete DEFAULT (0),
        UploadedByHrmisId nvarchar(128) NOT NULL,
        UploadedByName nvarchar(200) NOT NULL CONSTRAINT DF_PRJ_Files_UploadedByName DEFAULT (N''),
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_Files_CreatedAt DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PRJ_Files PRIMARY KEY (Id));
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Files_Task' AND object_id = OBJECT_ID(N'dbo.PRJ_Files'))
    CREATE INDEX IX_PRJ_Files_Task ON dbo.PRJ_Files (TaskId, CommentId);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Files_Upload' AND object_id = OBJECT_ID(N'dbo.PRJ_Files'))
    CREATE INDEX IX_PRJ_Files_Upload ON dbo.PRJ_Files (UploadKey);
GO
IF OBJECT_ID(N'dbo.PRJ_Mentions', N'U') IS NULL
    CREATE TABLE dbo.PRJ_Mentions (
        CommentId int NOT NULL,
        HrmisId nvarchar(128) NOT NULL,
        FullName nvarchar(200) NOT NULL CONSTRAINT DF_PRJ_Mentions_FullName DEFAULT (N''),
        TaskId int NOT NULL,
        CONSTRAINT PK_PRJ_Mentions PRIMARY KEY (CommentId, HrmisId));
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Mentions_Person' AND object_id = OBJECT_ID(N'dbo.PRJ_Mentions'))
    CREATE INDEX IX_PRJ_Mentions_Person ON dbo.PRJ_Mentions (HrmisId, CommentId);
GO
IF OBJECT_ID(N'dbo.PRJ_ProjectMembers', N'U') IS NULL
    CREATE TABLE dbo.PRJ_ProjectMembers (
        ProjectId int NOT NULL,
        HrmisId nvarchar(128) NOT NULL,
        FullName nvarchar(200) NOT NULL CONSTRAINT DF_PRJ_ProjectMembers_FullName DEFAULT (N''),
        RoleName nvarchar(12) NOT NULL CONSTRAINT DF_PRJ_ProjectMembers_RoleName DEFAULT (N'member'),
        CONSTRAINT PK_PRJ_ProjectMembers PRIMARY KEY (ProjectId, HrmisId));
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_ProjectMembers_Person' AND object_id = OBJECT_ID(N'dbo.PRJ_ProjectMembers'))
    CREATE INDEX IX_PRJ_ProjectMembers_Person ON dbo.PRJ_ProjectMembers (HrmisId, ProjectId);
GO
IF OBJECT_ID(N'dbo.PRJ_Projects', N'U') IS NULL
    CREATE TABLE dbo.PRJ_Projects (
        Id int IDENTITY(1,1) NOT NULL,
        Name nvarchar(160) NOT NULL,
        Description nvarchar(4000) NOT NULL CONSTRAINT DF_PRJ_Projects_Description DEFAULT (N''),
        Color nvarchar(12) NOT NULL CONSTRAINT DF_PRJ_Projects_Color DEFAULT (N'teal'),
        DueDate date NULL,
        IsArchived bit NOT NULL CONSTRAINT DF_PRJ_Projects_IsArchived DEFAULT (0),
        CreatedByHrmisId nvarchar(128) NOT NULL,
        CreatedByName nvarchar(200) NOT NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_Projects_CreatedAt DEFAULT (SYSUTCDATETIME()),
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_Projects_UpdatedAt DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PRJ_Projects PRIMARY KEY (Id));
GO
IF OBJECT_ID(N'dbo.PRJ_ProjectStatus', N'U') IS NULL
    CREATE TABLE dbo.PRJ_ProjectStatus (
        Id int IDENTITY(1,1) NOT NULL,
        ProjectId int NOT NULL,
        StatusKind nvarchar(12) NOT NULL,
        Note nvarchar(1000) NOT NULL CONSTRAINT DF_PRJ_ProjectStatus_Note DEFAULT (N''),
        ByHrmisId nvarchar(128) NOT NULL,
        ByName nvarchar(200) NOT NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_ProjectStatus_CreatedAt DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PRJ_ProjectStatus PRIMARY KEY (Id));
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_ProjectStatus_Project' AND object_id = OBJECT_ID(N'dbo.PRJ_ProjectStatus'))
    CREATE INDEX IX_PRJ_ProjectStatus_Project ON dbo.PRJ_ProjectStatus (ProjectId, Id);
GO
IF OBJECT_ID(N'dbo.PRJ_RecurrencePeople', N'U') IS NULL
    CREATE TABLE dbo.PRJ_RecurrencePeople (
        RecurrenceId int NOT NULL,
        HrmisId nvarchar(128) NOT NULL,
        FullName nvarchar(200) NOT NULL CONSTRAINT DF_PRJ_RecurrencePeople_FullName DEFAULT (N''),
        RoleName nvarchar(12) NOT NULL CONSTRAINT DF_PRJ_RecurrencePeople_RoleName DEFAULT (N'monitor'),
        CONSTRAINT PK_PRJ_RecurrencePeople PRIMARY KEY (RecurrenceId, HrmisId));
GO
IF OBJECT_ID(N'dbo.PRJ_Recurrences', N'U') IS NULL
    CREATE TABLE dbo.PRJ_Recurrences (
        Id int IDENTITY(1,1) NOT NULL,
        Title nvarchar(300) NOT NULL,
        Notes nvarchar(4000) NOT NULL CONSTRAINT DF_PRJ_Recurrences_Notes DEFAULT (N''),
        LinkUrl nvarchar(500) NOT NULL CONSTRAINT DF_PRJ_Recurrences_LinkUrl DEFAULT (N''),
        AssigneeHrmisId nvarchar(128) NOT NULL,
        AssigneeName nvarchar(200) NOT NULL,
        AssignerHrmisId nvarchar(128) NOT NULL,
        AssignerName nvarchar(200) NOT NULL,
        AssignerUserId int NULL,
        Priority tinyint NOT NULL CONSTRAINT DF_PRJ_Recurrences_Priority DEFAULT (2),
        RuleKind nvarchar(20) NOT NULL,
        Weekdays nvarchar(20) NOT NULL CONSTRAINT DF_PRJ_Recurrences_Weekdays DEFAULT (N''),
        DayOfMonth tinyint NULL,
        MonthOfYear tinyint NULL,
        DueTime nvarchar(5) NULL,
        StartDate date NOT NULL,
        EndDate date NULL,
        IsActive bit NOT NULL CONSTRAINT DF_PRJ_Recurrences_IsActive DEFAULT (1),
        GeneratedThrough date NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_Recurrences_CreatedAt DEFAULT (SYSUTCDATETIME()),
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_Recurrences_UpdatedAt DEFAULT (SYSUTCDATETIME()),
        ProjectId int NULL,
        SectionId int NULL,
        CONSTRAINT PK_PRJ_Recurrences PRIMARY KEY (Id));
GO
IF OBJECT_ID(N'dbo.PRJ_RecurrenceSubtasks', N'U') IS NULL
    CREATE TABLE dbo.PRJ_RecurrenceSubtasks (
        Id int IDENTITY(1,1) NOT NULL,
        RecurrenceId int NOT NULL,
        Title nvarchar(300) NOT NULL,
        AssigneeHrmisId nvarchar(128) NULL,
        AssigneeName nvarchar(200) NULL,
        SortOrder int NOT NULL CONSTRAINT DF_PRJ_RecurrenceSubtasks_SortOrder DEFAULT (0),
        CONSTRAINT PK_PRJ_RecurrenceSubtasks PRIMARY KEY (Id));
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_RecurrenceSubtasks_Rec' AND object_id = OBJECT_ID(N'dbo.PRJ_RecurrenceSubtasks'))
    CREATE INDEX IX_PRJ_RecurrenceSubtasks_Rec ON dbo.PRJ_RecurrenceSubtasks (RecurrenceId, SortOrder);
GO
IF OBJECT_ID(N'dbo.PRJ_Sections', N'U') IS NULL
    CREATE TABLE dbo.PRJ_Sections (
        Id int IDENTITY(1,1) NOT NULL,
        ProjectId int NOT NULL,
        Name nvarchar(80) NOT NULL,
        SortOrder int NOT NULL CONSTRAINT DF_PRJ_Sections_SortOrder DEFAULT (0),
        CONSTRAINT PK_PRJ_Sections PRIMARY KEY (Id));
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Sections_Project' AND object_id = OBJECT_ID(N'dbo.PRJ_Sections'))
    CREATE INDEX IX_PRJ_Sections_Project ON dbo.PRJ_Sections (ProjectId, SortOrder);
GO
IF OBJECT_ID(N'dbo.PRJ_Seen', N'U') IS NULL
    CREATE TABLE dbo.PRJ_Seen (
        HrmisId nvarchar(128) NOT NULL,
        TaskId int NOT NULL,
        LastActivityId int NOT NULL CONSTRAINT DF_PRJ_Seen_LastActivityId DEFAULT (0),
        SeenAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_Seen_SeenAt DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PRJ_Seen PRIMARY KEY (HrmisId, TaskId));
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Seen_Task' AND object_id = OBJECT_ID(N'dbo.PRJ_Seen'))
    CREATE INDEX IX_PRJ_Seen_Task ON dbo.PRJ_Seen (TaskId);
GO
IF OBJECT_ID(N'dbo.PRJ_Settings', N'U') IS NULL
    CREATE TABLE dbo.PRJ_Settings (
        KeyName nvarchar(60) NOT NULL,
        Value nvarchar(1000) NOT NULL CONSTRAINT DF_PRJ_Settings_Value DEFAULT (N''),
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_Settings_UpdatedAt DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PRJ_Settings PRIMARY KEY (KeyName));
GO
IF OBJECT_ID(N'dbo.PRJ_Subtasks', N'U') IS NULL
    CREATE TABLE dbo.PRJ_Subtasks (
        Id int IDENTITY(1,1) NOT NULL,
        TaskId int NOT NULL,
        Title nvarchar(300) NOT NULL,
        AssigneeHrmisId nvarchar(128) NULL,
        AssigneeName nvarchar(200) NULL,
        DueDate date NULL,
        IsDone bit NOT NULL CONSTRAINT DF_PRJ_Subtasks_IsDone DEFAULT (0),
        DoneAt datetime2(0) NULL,
        DoneByName nvarchar(200) NULL,
        SortOrder int NOT NULL CONSTRAINT DF_PRJ_Subtasks_SortOrder DEFAULT (0),
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_Subtasks_CreatedAt DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PRJ_Subtasks PRIMARY KEY (Id));
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Subtasks_Person' AND object_id = OBJECT_ID(N'dbo.PRJ_Subtasks'))
    CREATE INDEX IX_PRJ_Subtasks_Person ON dbo.PRJ_Subtasks (AssigneeHrmisId, IsDone);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Subtasks_Task' AND object_id = OBJECT_ID(N'dbo.PRJ_Subtasks'))
    CREATE INDEX IX_PRJ_Subtasks_Task ON dbo.PRJ_Subtasks (TaskId, SortOrder);
GO
IF OBJECT_ID(N'dbo.PRJ_TaskItems', N'U') IS NULL
    CREATE TABLE dbo.PRJ_TaskItems (
        Id int IDENTITY(1,1) NOT NULL,
        TaskId int NOT NULL,
        SubtaskId int NULL,
        Source nvarchar(12) NOT NULL,
        ItemKey nvarchar(100) NOT NULL,
        Label nvarchar(300) NOT NULL CONSTRAINT DF_PRJ_TaskItems_Label DEFAULT (N''),
        Route nvarchar(200) NOT NULL CONSTRAINT DF_PRJ_TaskItems_Route DEFAULT (N''),
        StartSig nvarchar(200) NOT NULL CONSTRAINT DF_PRJ_TaskItems_StartSig DEFAULT (N''),
        AssigneeHrmisId nvarchar(256) NOT NULL,
        DoneAt datetime2(0) NULL,
        DoneNote nvarchar(300) NULL,
        CheckedAt datetime2(0) NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_TaskItems_CreatedAt DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PRJ_TaskItems PRIMARY KEY (Id));
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_TaskItems_Item' AND object_id = OBJECT_ID(N'dbo.PRJ_TaskItems'))
    CREATE INDEX IX_PRJ_TaskItems_Item ON dbo.PRJ_TaskItems (Source, ItemKey, DoneAt);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_TaskItems_Task' AND object_id = OBJECT_ID(N'dbo.PRJ_TaskItems'))
    CREATE INDEX IX_PRJ_TaskItems_Task ON dbo.PRJ_TaskItems (TaskId, DoneAt);
GO
IF OBJECT_ID(N'dbo.PRJ_TaskPeople', N'U') IS NULL
    CREATE TABLE dbo.PRJ_TaskPeople (
        TaskId int NOT NULL,
        HrmisId nvarchar(128) NOT NULL,
        FullName nvarchar(200) NOT NULL CONSTRAINT DF_PRJ_TaskPeople_FullName DEFAULT (N''),
        RoleName nvarchar(12) NOT NULL CONSTRAINT DF_PRJ_TaskPeople_RoleName DEFAULT (N'monitor'),
        CONSTRAINT PK_PRJ_TaskPeople PRIMARY KEY (TaskId, HrmisId));
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_TaskPeople_Person' AND object_id = OBJECT_ID(N'dbo.PRJ_TaskPeople'))
    CREATE INDEX IX_PRJ_TaskPeople_Person ON dbo.PRJ_TaskPeople (HrmisId, TaskId);
GO
IF OBJECT_ID(N'dbo.PRJ_Tasks', N'U') IS NULL
    CREATE TABLE dbo.PRJ_Tasks (
        Id int IDENTITY(1,1) NOT NULL,
        Title nvarchar(300) NOT NULL,
        Notes nvarchar(4000) NOT NULL CONSTRAINT DF_PRJ_Tasks_Notes DEFAULT (N''),
        LinkUrl nvarchar(500) NOT NULL CONSTRAINT DF_PRJ_Tasks_LinkUrl DEFAULT (N''),
        AssigneeHrmisId nvarchar(128) NOT NULL,
        AssigneeName nvarchar(200) NOT NULL,
        AssignerHrmisId nvarchar(128) NOT NULL,
        AssignerName nvarchar(200) NOT NULL,
        AssignerUserId int NULL,
        Priority tinyint NOT NULL CONSTRAINT DF_PRJ_Tasks_Priority DEFAULT (2),
        DueDate date NOT NULL,
        DueTime nvarchar(5) NULL,
        Status nvarchar(12) NOT NULL CONSTRAINT DF_PRJ_Tasks_Status DEFAULT (N'open'),
        IsLate bit NOT NULL CONSTRAINT DF_PRJ_Tasks_IsLate DEFAULT (0),
        CompletedAt datetime2(0) NULL,
        CompletedByName nvarchar(200) NULL,
        MissedAt datetime2(0) NULL,
        RecurrenceId int NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_Tasks_CreatedAt DEFAULT (SYSUTCDATETIME()),
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_PRJ_Tasks_UpdatedAt DEFAULT (SYSUTCDATETIME()),
        Version int NOT NULL CONSTRAINT DF_PRJ_Tasks_Version DEFAULT (1),
        ProjectId int NULL,
        SectionId int NULL,
        SortOrder int NOT NULL CONSTRAINT DF_PRJ_Tasks_SortOrder DEFAULT (0),
        WaitingNote nvarchar(300) NULL,
        WaitingSince datetime2(0) NULL,
        WaitingByName nvarchar(200) NULL,
        CONSTRAINT PK_PRJ_Tasks PRIMARY KEY (Id));
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Tasks_Assignee' AND object_id = OBJECT_ID(N'dbo.PRJ_Tasks'))
    CREATE INDEX IX_PRJ_Tasks_Assignee ON dbo.PRJ_Tasks (AssigneeHrmisId, Status, DueDate);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Tasks_Assigner' AND object_id = OBJECT_ID(N'dbo.PRJ_Tasks'))
    CREATE INDEX IX_PRJ_Tasks_Assigner ON dbo.PRJ_Tasks (AssignerHrmisId, Status, DueDate);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Tasks_Due' AND object_id = OBJECT_ID(N'dbo.PRJ_Tasks'))
    CREATE INDEX IX_PRJ_Tasks_Due ON dbo.PRJ_Tasks (Status, DueDate);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PRJ_Tasks_Project' AND object_id = OBJECT_ID(N'dbo.PRJ_Tasks'))
    CREATE INDEX IX_PRJ_Tasks_Project ON dbo.PRJ_Tasks (ProjectId, SectionId, SortOrder);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_PRJ_Tasks_Occurrence' AND object_id = OBJECT_ID(N'dbo.PRJ_Tasks'))
    CREATE UNIQUE INDEX UX_PRJ_Tasks_Occurrence ON dbo.PRJ_Tasks (RecurrenceId, DueDate) WHERE RecurrenceId IS NOT NULL;
GO
DECLARE @db sysname = DB_NAME();
DECLARE @found int = (SELECT COUNT(*) FROM sys.tables WHERE schema_id = SCHEMA_ID(N'dbo') AND name IN (N'PRJ_Activity', N'PRJ_Comments', N'PRJ_DivisionMembers', N'PRJ_Divisions', N'PRJ_Files', N'PRJ_Mentions', N'PRJ_ProjectMembers',
        N'PRJ_Projects', N'PRJ_ProjectStatus', N'PRJ_RecurrencePeople', N'PRJ_Recurrences', N'PRJ_RecurrenceSubtasks', N'PRJ_Sections',
        N'PRJ_Seen', N'PRJ_Settings', N'PRJ_Subtasks', N'PRJ_TaskItems', N'PRJ_TaskPeople', N'PRJ_Tasks'));
IF @found <> 19
BEGIN
    RAISERROR(N'STOP: not all 19 PRJ_ tables exist in [%s]. Read the messages above (a table that could not be created), then run the script again. Nothing was copied.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
ELSE IF NOT EXISTS (SELECT 1 FROM dbo.WS_Migrations WHERE KeyName = N'061.tables')
    INSERT dbo.WS_Migrations (KeyName, Note) VALUES (N'061.tables', N'The 19 PRJ_ tables exist, built like the live OGT_ tables of PGR-OG.');
GO
-- the copy: once, in one transaction. A marker row 061.projects_copied says it was made; with that row the batch copies nothing.
SET XACT_ABORT ON;
DECLARE @done datetime2(3) = (SELECT AppliedAt FROM dbo.WS_Migrations WHERE KeyName = N'061.projects_copied');
DECLARE @held bigint = (SELECT ISNULL(SUM(p.rows), 0) FROM sys.partitions p JOIN sys.tables t ON t.object_id = p.object_id WHERE t.schema_id = SCHEMA_ID(N'dbo') AND t.name LIKE N'PRJ[_]%' AND p.index_id IN (0, 1));   -- rows the PRJ_ tables hold now
IF @done IS NOT NULL
    PRINT N'already copied on ' + CONVERT(nvarchar(30), @done, 121) + N'; a second copy would collide on ids. Nothing was copied.';
ELSE IF @held > 0
BEGIN
    RAISERROR(N'STOP: the PRJ_ tables already hold rows, but 061.projects_copied is not recorded. A copy now would collide with them or mix two sets of data. Nothing was copied. Tell the developer.', 16, 1) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
ELSE
BEGIN
    DECLARE @copy_start datetime2(3) = SYSUTCDATETIME();   -- the moment the copy begins: what the older OG writes later stays with the older OG
    DECLARE @total bigint = 0;
    BEGIN TRY
        BEGIN TRANSACTION;
        SET IDENTITY_INSERT dbo.PRJ_Activity ON;
        INSERT dbo.PRJ_Activity (Id, TaskId, RecurrenceId, ActorName, ActionName, Summary, CreatedAt, ActorHrmisId, CommentId, SubtaskId)
        SELECT s.Id, s.TaskId, s.RecurrenceId, s.ActorName, s.ActionName, s.Summary, s.CreatedAt, s.ActorHrmisId, s.CommentId, s.SubtaskId FROM [PGR-OG].dbo.OGT_Activity s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Activity OFF;
        SET IDENTITY_INSERT dbo.PRJ_Comments ON;
        INSERT dbo.PRJ_Comments (Id, TaskId, AuthorHrmisId, AuthorName, Body, CreatedAt)
        SELECT s.Id, s.TaskId, s.AuthorHrmisId, s.AuthorName, s.Body, s.CreatedAt FROM [PGR-OG].dbo.OGT_Comments s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Comments OFF;
        INSERT dbo.PRJ_DivisionMembers (DivisionId, HrmisId, FullName, IsHead)
        SELECT s.DivisionId, s.HrmisId, s.FullName, s.IsHead FROM [PGR-OG].dbo.OGT_DivisionMembers s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Divisions ON;
        INSERT dbo.PRJ_Divisions (Id, Name, IsActive, CreatedAt)
        SELECT s.Id, s.Name, s.IsActive, s.CreatedAt FROM [PGR-OG].dbo.OGT_Divisions s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Divisions OFF;
        SET IDENTITY_INSERT dbo.PRJ_Files ON;
        INSERT dbo.PRJ_Files (Id, TaskId, CommentId, UploadKey, FileName, Mime, SizeBytes, Content, PartsDone, PartsTotal, IsComplete,
            UploadedByHrmisId, UploadedByName, CreatedAt)
        SELECT s.Id, s.TaskId, s.CommentId, s.UploadKey, s.FileName, s.Mime, s.SizeBytes, s.Content, s.PartsDone, s.PartsTotal, s.IsComplete,
            s.UploadedByHrmisId, s.UploadedByName, s.CreatedAt FROM [PGR-OG].dbo.OGT_Files s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Files OFF;
        INSERT dbo.PRJ_Mentions (CommentId, HrmisId, FullName, TaskId)
        SELECT s.CommentId, s.HrmisId, s.FullName, s.TaskId FROM [PGR-OG].dbo.OGT_Mentions s;
        SET @total = @total + @@ROWCOUNT;
        INSERT dbo.PRJ_ProjectMembers (ProjectId, HrmisId, FullName, RoleName)
        SELECT s.ProjectId, s.HrmisId, s.FullName, s.RoleName FROM [PGR-OG].dbo.OGT_ProjectMembers s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Projects ON;
        INSERT dbo.PRJ_Projects (Id, Name, Description, Color, DueDate, IsArchived, CreatedByHrmisId, CreatedByName, CreatedAt, UpdatedAt)
        SELECT s.Id, s.Name, s.Description, s.Color, s.DueDate, s.IsArchived, s.CreatedByHrmisId, s.CreatedByName, s.CreatedAt, s.UpdatedAt FROM [PGR-OG].dbo.OGT_Projects s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Projects OFF;
        SET IDENTITY_INSERT dbo.PRJ_ProjectStatus ON;
        INSERT dbo.PRJ_ProjectStatus (Id, ProjectId, StatusKind, Note, ByHrmisId, ByName, CreatedAt)
        SELECT s.Id, s.ProjectId, s.StatusKind, s.Note, s.ByHrmisId, s.ByName, s.CreatedAt FROM [PGR-OG].dbo.OGT_ProjectStatus s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_ProjectStatus OFF;
        INSERT dbo.PRJ_RecurrencePeople (RecurrenceId, HrmisId, FullName, RoleName)
        SELECT s.RecurrenceId, s.HrmisId, s.FullName, s.RoleName FROM [PGR-OG].dbo.OGT_RecurrencePeople s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Recurrences ON;
        INSERT dbo.PRJ_Recurrences (Id, Title, Notes, LinkUrl, AssigneeHrmisId, AssigneeName, AssignerHrmisId, AssignerName, AssignerUserId, Priority,
            RuleKind, Weekdays, DayOfMonth, MonthOfYear, DueTime, StartDate, EndDate, IsActive, GeneratedThrough, CreatedAt, UpdatedAt, ProjectId,
            SectionId)
        SELECT s.Id, s.Title, s.Notes, s.LinkUrl, s.AssigneeHrmisId, s.AssigneeName, s.AssignerHrmisId, s.AssignerName, s.AssignerUserId, s.Priority,
            s.RuleKind, s.Weekdays, s.DayOfMonth, s.MonthOfYear, s.DueTime, s.StartDate, s.EndDate, s.IsActive, s.GeneratedThrough, s.CreatedAt,
            s.UpdatedAt, s.ProjectId, s.SectionId FROM [PGR-OG].dbo.OGT_Recurrences s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Recurrences OFF;
        SET IDENTITY_INSERT dbo.PRJ_RecurrenceSubtasks ON;
        INSERT dbo.PRJ_RecurrenceSubtasks (Id, RecurrenceId, Title, AssigneeHrmisId, AssigneeName, SortOrder)
        SELECT s.Id, s.RecurrenceId, s.Title, s.AssigneeHrmisId, s.AssigneeName, s.SortOrder FROM [PGR-OG].dbo.OGT_RecurrenceSubtasks s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_RecurrenceSubtasks OFF;
        SET IDENTITY_INSERT dbo.PRJ_Sections ON;
        INSERT dbo.PRJ_Sections (Id, ProjectId, Name, SortOrder)
        SELECT s.Id, s.ProjectId, s.Name, s.SortOrder FROM [PGR-OG].dbo.OGT_Sections s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Sections OFF;
        INSERT dbo.PRJ_Seen (HrmisId, TaskId, LastActivityId, SeenAt)
        SELECT s.HrmisId, s.TaskId, s.LastActivityId, s.SeenAt FROM [PGR-OG].dbo.OGT_Seen s;
        SET @total = @total + @@ROWCOUNT;
        INSERT dbo.PRJ_Settings (KeyName, Value, UpdatedAt)
        SELECT s.KeyName, s.Value, s.UpdatedAt FROM [PGR-OG].dbo.OGT_Settings s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Subtasks ON;
        INSERT dbo.PRJ_Subtasks (Id, TaskId, Title, AssigneeHrmisId, AssigneeName, DueDate, IsDone, DoneAt, DoneByName, SortOrder, CreatedAt)
        SELECT s.Id, s.TaskId, s.Title, s.AssigneeHrmisId, s.AssigneeName, s.DueDate, s.IsDone, s.DoneAt, s.DoneByName, s.SortOrder, s.CreatedAt FROM [PGR-OG].dbo.OGT_Subtasks s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Subtasks OFF;
        SET IDENTITY_INSERT dbo.PRJ_TaskItems ON;
        INSERT dbo.PRJ_TaskItems (Id, TaskId, SubtaskId, Source, ItemKey, Label, Route, StartSig, AssigneeHrmisId, DoneAt, DoneNote, CheckedAt,
            CreatedAt)
        SELECT s.Id, s.TaskId, s.SubtaskId, s.Source, s.ItemKey, s.Label, s.Route, s.StartSig, s.AssigneeHrmisId, s.DoneAt, s.DoneNote, s.CheckedAt,
            s.CreatedAt FROM [PGR-OG].dbo.OGT_TaskItems s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_TaskItems OFF;
        INSERT dbo.PRJ_TaskPeople (TaskId, HrmisId, FullName, RoleName)
        SELECT s.TaskId, s.HrmisId, s.FullName, s.RoleName FROM [PGR-OG].dbo.OGT_TaskPeople s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Tasks ON;
        INSERT dbo.PRJ_Tasks (Id, Title, Notes, LinkUrl, AssigneeHrmisId, AssigneeName, AssignerHrmisId, AssignerName, AssignerUserId, Priority,
            DueDate, DueTime, Status, IsLate, CompletedAt, CompletedByName, MissedAt, RecurrenceId, CreatedAt, UpdatedAt, Version, ProjectId,
            SectionId, SortOrder, WaitingNote, WaitingSince, WaitingByName)
        SELECT s.Id, s.Title, s.Notes, s.LinkUrl, s.AssigneeHrmisId, s.AssigneeName, s.AssignerHrmisId, s.AssignerName, s.AssignerUserId, s.Priority,
            s.DueDate, s.DueTime, s.Status, s.IsLate, s.CompletedAt, s.CompletedByName, s.MissedAt, s.RecurrenceId, s.CreatedAt, s.UpdatedAt,
            s.Version, s.ProjectId, s.SectionId, s.SortOrder, s.WaitingNote, s.WaitingSince, s.WaitingByName FROM [PGR-OG].dbo.OGT_Tasks s;
        SET @total = @total + @@ROWCOUNT;
        SET IDENTITY_INSERT dbo.PRJ_Tasks OFF;
        INSERT dbo.WS_Migrations (KeyName, AppliedAt, Note)
        VALUES (N'061.projects_copied', @copy_start, N'Projects tables copied once from PGR-OG (OGT_ to PRJ_, same ids): ' + CONVERT(nvarchar(20), @total) + N' rows in 19 tables.');
        COMMIT TRANSACTION;
        PRINT N'Copied ' + CONVERT(nvarchar(20), @total) + N' rows into the 19 PRJ_ tables (recorded as 061.projects_copied, ' + CONVERT(nvarchar(30), @copy_start, 121) + N' UTC).';
    END TRY
    BEGIN CATCH
        IF XACT_STATE() <> 0 ROLLBACK TRANSACTION;
        SET IDENTITY_INSERT dbo.PRJ_Activity OFF;
        SET IDENTITY_INSERT dbo.PRJ_Comments OFF;
        SET IDENTITY_INSERT dbo.PRJ_Divisions OFF;
        SET IDENTITY_INSERT dbo.PRJ_Files OFF;
        SET IDENTITY_INSERT dbo.PRJ_Projects OFF;
        SET IDENTITY_INSERT dbo.PRJ_ProjectStatus OFF;
        SET IDENTITY_INSERT dbo.PRJ_Recurrences OFF;
        SET IDENTITY_INSERT dbo.PRJ_RecurrenceSubtasks OFF;
        SET IDENTITY_INSERT dbo.PRJ_Sections OFF;
        SET IDENTITY_INSERT dbo.PRJ_Subtasks OFF;
        SET IDENTITY_INSERT dbo.PRJ_TaskItems OFF;
        SET IDENTITY_INSERT dbo.PRJ_Tasks OFF;
        DECLARE @err nvarchar(2000) = ERROR_MESSAGE(), @num int = ERROR_NUMBER(), @line int = ERROR_LINE();
        RAISERROR(N'STOP: the copy failed and was rolled back, so nothing was copied (and nothing in PGR-OG was touched). SQL Server error %d at line %d: %s. Fix the cause and run the script again.', 16, 1, @num, @line, @err);
        SET NOEXEC ON;
    END CATCH
END
GO
IF EXISTS (SELECT 1 FROM dbo.WS_Migrations WHERE KeyName = N'061.projects_copied')
    PRINT N'061 finished: the Projects tables are in place and filled. Next: run 062_check_pgr_workspace.sql (it only reads).';
ELSE
    PRINT N'061 did NOT record 061.projects_copied: the copy has not been made. Read the messages above, then run the script again.';
GO
SELECT N'Activity' AS projects_table, (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_Activity) AS rows_in_PGR_OG, (SELECT COUNT_BIG(*) FROM dbo.PRJ_Activity) AS rows_here
UNION ALL
SELECT N'Comments', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_Comments), (SELECT COUNT_BIG(*) FROM dbo.PRJ_Comments)
UNION ALL
SELECT N'DivisionMembers', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_DivisionMembers), (SELECT COUNT_BIG(*) FROM dbo.PRJ_DivisionMembers)
UNION ALL
SELECT N'Divisions', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_Divisions), (SELECT COUNT_BIG(*) FROM dbo.PRJ_Divisions)
UNION ALL
SELECT N'Files', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_Files), (SELECT COUNT_BIG(*) FROM dbo.PRJ_Files)
UNION ALL
SELECT N'Mentions', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_Mentions), (SELECT COUNT_BIG(*) FROM dbo.PRJ_Mentions)
UNION ALL
SELECT N'ProjectMembers', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_ProjectMembers), (SELECT COUNT_BIG(*) FROM dbo.PRJ_ProjectMembers)
UNION ALL
SELECT N'Projects', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_Projects), (SELECT COUNT_BIG(*) FROM dbo.PRJ_Projects)
UNION ALL
SELECT N'ProjectStatus', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_ProjectStatus), (SELECT COUNT_BIG(*) FROM dbo.PRJ_ProjectStatus)
UNION ALL
SELECT N'RecurrencePeople', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_RecurrencePeople), (SELECT COUNT_BIG(*) FROM dbo.PRJ_RecurrencePeople)
UNION ALL
SELECT N'Recurrences', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_Recurrences), (SELECT COUNT_BIG(*) FROM dbo.PRJ_Recurrences)
UNION ALL
SELECT N'RecurrenceSubtasks', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_RecurrenceSubtasks), (SELECT COUNT_BIG(*) FROM dbo.PRJ_RecurrenceSubtasks)
UNION ALL
SELECT N'Sections', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_Sections), (SELECT COUNT_BIG(*) FROM dbo.PRJ_Sections)
UNION ALL
SELECT N'Seen', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_Seen), (SELECT COUNT_BIG(*) FROM dbo.PRJ_Seen)
UNION ALL
SELECT N'Settings', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_Settings), (SELECT COUNT_BIG(*) FROM dbo.PRJ_Settings)
UNION ALL
SELECT N'Subtasks', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_Subtasks), (SELECT COUNT_BIG(*) FROM dbo.PRJ_Subtasks)
UNION ALL
SELECT N'TaskItems', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_TaskItems), (SELECT COUNT_BIG(*) FROM dbo.PRJ_TaskItems)
UNION ALL
SELECT N'TaskPeople', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_TaskPeople), (SELECT COUNT_BIG(*) FROM dbo.PRJ_TaskPeople)
UNION ALL
SELECT N'Tasks', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.OGT_Tasks), (SELECT COUNT_BIG(*) FROM dbo.PRJ_Tasks);
GO
GO
SET NOEXEC OFF;   -- after a STOP above this frees the SSMS window for the next script (harmless otherwise)
