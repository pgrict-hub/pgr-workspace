/*
 * OG Workspace v3.21 — Tasks: one task with several people in charge, and sub-tasks.
 * OG applies this by itself the first time Tasks opens. Run it in SSMS on the OG database only if OG says it could not.
 * Safe to run more than once. Existing tasks keep working: their person is copied into the new "people in charge" list.
 * v3.29: also upgrades servers that ran the v3.21 version of this script (OGT_RecPeople / OGT_RecSubtasks → the names below).
 */
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
-- v3.29: servers that ran the v3.21 version of this script have OGT_RecPeople / OGT_RecSubtasks (and OGT_TaskPeople with IsLead,
-- OGT_Subtasks without DueDate). Bring them to the names and columns used from v3.23 on. Rows are kept; nothing is dropped.
IF OBJECT_ID(N'dbo.OGT_Subtasks', N'U') IS NOT NULL AND COL_LENGTH(N'dbo.OGT_Subtasks', N'DueDate') IS NULL
    ALTER TABLE dbo.OGT_Subtasks ADD DueDate date NULL;
GO
IF OBJECT_ID(N'dbo.OGT_TaskPeople', N'U') IS NOT NULL AND NOT EXISTS (SELECT 1 FROM sys.default_constraints WHERE name = N'DF_OGT_TP_Name')
    ALTER TABLE dbo.OGT_TaskPeople ADD CONSTRAINT DF_OGT_TP_Name DEFAULT (N'') FOR FullName;
GO
-- v3.21 repeating-task people: rename the table (and its primary key) to the v3.23 names
IF OBJECT_ID(N'dbo.OGT_RecPeople', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.OGT_RecurrencePeople', N'U') IS NULL
BEGIN
    EXEC sp_rename N'dbo.OGT_RecPeople', N'OGT_RecurrencePeople';
    IF EXISTS (SELECT 1 FROM sys.key_constraints WHERE name = N'PK_OGT_RecPeople') AND NOT EXISTS (SELECT 1 FROM sys.objects WHERE name = N'PK_OGT_RecurrencePeople')
        EXEC sp_rename N'dbo.PK_OGT_RecPeople', N'PK_OGT_RecurrencePeople', N'OBJECT';
    IF NOT EXISTS (SELECT 1 FROM sys.default_constraints WHERE name = N'DF_OGT_RP_Name')
        ALTER TABLE dbo.OGT_RecurrencePeople ADD CONSTRAINT DF_OGT_RP_Name DEFAULT (N'') FOR FullName;
END
GO
-- both exist (an earlier attempt of the v3.23+ script created an incomplete OGT_RecurrencePeople): every v3.21 person was in charge
IF OBJECT_ID(N'dbo.OGT_RecPeople', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.OGT_RecurrencePeople', N'U') IS NOT NULL
BEGIN
    DECLARE @fresh bit = 0;
    IF COL_LENGTH(N'dbo.OGT_RecurrencePeople', N'RoleName') IS NULL
    BEGIN
        ALTER TABLE dbo.OGT_RecurrencePeople ADD RoleName nvarchar(12) NOT NULL CONSTRAINT DF_OGT_RP_Role DEFAULT (N'monitor');
        SET @fresh = 1;
    END
    IF @fresh = 1
    BEGIN
        EXEC (N'UPDATE dbo.OGT_RecurrencePeople SET RoleName = N''responsible''');
    END
    ELSE
    BEGIN
        EXEC (N'UPDATE n SET RoleName = N''responsible'' FROM dbo.OGT_RecurrencePeople n
            WHERE EXISTS (SELECT 1 FROM dbo.OGT_RecPeople o WHERE o.RecurrenceId = n.RecurrenceId AND o.HrmisId = n.HrmisId)
               OR EXISTS (SELECT 1 FROM dbo.OGT_Recurrences r WHERE r.Id = n.RecurrenceId AND r.AssigneeHrmisId = n.HrmisId)');
    END
    EXEC (N'INSERT dbo.OGT_RecurrencePeople (RecurrenceId, HrmisId, FullName, RoleName)
        SELECT o.RecurrenceId, o.HrmisId, o.FullName, N''responsible'' FROM dbo.OGT_RecPeople o
        WHERE NOT EXISTS (SELECT 1 FROM dbo.OGT_RecurrencePeople n WHERE n.RecurrenceId = o.RecurrenceId AND n.HrmisId = o.HrmisId)');
    EXEC sp_rename N'dbo.OGT_RecPeople', N'OGT_RecPeople_v321';      -- kept (not dropped), out of the way
END
GO
-- v3.21 repeating-task sub-tasks: rename the table, its primary key and its index (DF_OGT_RS_Sort already has the v3.23 name)
IF OBJECT_ID(N'dbo.OGT_RecSubtasks', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.OGT_RecurrenceSubtasks', N'U') IS NULL
BEGIN
    EXEC sp_rename N'dbo.OGT_RecSubtasks', N'OGT_RecurrenceSubtasks';
    IF EXISTS (SELECT 1 FROM sys.key_constraints WHERE name = N'PK_OGT_RecSubtasks') AND NOT EXISTS (SELECT 1 FROM sys.objects WHERE name = N'PK_OGT_RecurrenceSubtasks')
        EXEC sp_rename N'dbo.PK_OGT_RecSubtasks', N'PK_OGT_RecurrenceSubtasks', N'OBJECT';
    IF EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_RecSubtasks_Rec' AND object_id = OBJECT_ID(N'dbo.OGT_RecurrenceSubtasks'))
        AND NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_RecurrenceSubtasks_Rec')
        EXEC sp_rename N'dbo.OGT_RecurrenceSubtasks.IX_OGT_RecSubtasks_Rec', N'IX_OGT_RecurrenceSubtasks_Rec', N'INDEX';
END
GO
IF OBJECT_ID(N'dbo.OGT_RecSubtasks', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.OGT_RecurrenceSubtasks', N'U') IS NOT NULL
BEGIN
    EXEC (N'INSERT dbo.OGT_RecurrenceSubtasks (RecurrenceId, Title, AssigneeHrmisId, AssigneeName, SortOrder)
        SELECT o.RecurrenceId, o.Title, o.AssigneeHrmisId, o.AssigneeName, o.SortOrder FROM dbo.OGT_RecSubtasks o
        WHERE NOT EXISTS (SELECT 1 FROM dbo.OGT_RecurrenceSubtasks n WHERE n.RecurrenceId = o.RecurrenceId AND n.Title = o.Title)');
    EXEC sp_rename N'dbo.OGT_RecSubtasks', N'OGT_RecSubtasks_v321';
END
GO
IF OBJECT_ID(N'dbo.OGT_TaskPeople', N'U') IS NULL
    CREATE TABLE dbo.OGT_TaskPeople (TaskId int NOT NULL, HrmisId nvarchar(128) NOT NULL, FullName nvarchar(200) NOT NULL CONSTRAINT DF_OGT_TP_Name DEFAULT (N''),
        CONSTRAINT PK_OGT_TaskPeople PRIMARY KEY (TaskId, HrmisId));
GO
IF OBJECT_ID(N'dbo.OGT_Subtasks', N'U') IS NULL
    CREATE TABLE dbo.OGT_Subtasks (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGT_Subtasks PRIMARY KEY, TaskId int NOT NULL, Title nvarchar(300) NOT NULL,
        AssigneeHrmisId nvarchar(128) NULL, AssigneeName nvarchar(200) NULL, DueDate date NULL,
        IsDone bit NOT NULL CONSTRAINT DF_OGT_S_Done DEFAULT (0), DoneAt datetime2(0) NULL, DoneByName nvarchar(200) NULL,
        SortOrder int NOT NULL CONSTRAINT DF_OGT_S_Sort DEFAULT (0), CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_S_At DEFAULT (SYSUTCDATETIME()));
GO
IF OBJECT_ID(N'dbo.OGT_RecurrencePeople', N'U') IS NULL
    CREATE TABLE dbo.OGT_RecurrencePeople (RecurrenceId int NOT NULL, HrmisId nvarchar(128) NOT NULL, FullName nvarchar(200) NOT NULL CONSTRAINT DF_OGT_RP_Name DEFAULT (N''),
        CONSTRAINT PK_OGT_RecurrencePeople PRIMARY KEY (RecurrenceId, HrmisId));
GO
IF OBJECT_ID(N'dbo.OGT_RecurrenceSubtasks', N'U') IS NULL
    CREATE TABLE dbo.OGT_RecurrenceSubtasks (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGT_RecurrenceSubtasks PRIMARY KEY, RecurrenceId int NOT NULL, Title nvarchar(300) NOT NULL,
        AssigneeHrmisId nvarchar(128) NULL, AssigneeName nvarchar(200) NULL, SortOrder int NOT NULL CONSTRAINT DF_OGT_RS_Sort DEFAULT (0));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_TaskPeople_Person') CREATE INDEX IX_OGT_TaskPeople_Person ON dbo.OGT_TaskPeople (HrmisId, TaskId);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Subtasks_Task') CREATE INDEX IX_OGT_Subtasks_Task ON dbo.OGT_Subtasks (TaskId, SortOrder);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Subtasks_Person') CREATE INDEX IX_OGT_Subtasks_Person ON dbo.OGT_Subtasks (AssigneeHrmisId, IsDone);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_RecurrenceSubtasks_Rec') CREATE INDEX IX_OGT_RecurrenceSubtasks_Rec ON dbo.OGT_RecurrenceSubtasks (RecurrenceId, SortOrder);
GO
-- existing tasks and recurring tasks: their one person becomes the first person in charge
INSERT dbo.OGT_TaskPeople (TaskId, HrmisId, FullName)
    SELECT t.Id, t.AssigneeHrmisId, t.AssigneeName FROM dbo.OGT_Tasks t WHERE NOT EXISTS (SELECT 1 FROM dbo.OGT_TaskPeople p WHERE p.TaskId = t.Id);
INSERT dbo.OGT_RecurrencePeople (RecurrenceId, HrmisId, FullName)
    SELECT r.Id, r.AssigneeHrmisId, r.AssigneeName FROM dbo.OGT_Recurrences r WHERE NOT EXISTS (SELECT 1 FROM dbo.OGT_RecurrencePeople p WHERE p.RecurrenceId = r.Id);
GO
SELECT name AS created_table FROM sys.tables WHERE name IN (N'OGT_TaskPeople', N'OGT_Subtasks', N'OGT_RecurrencePeople', N'OGT_RecurrenceSubtasks') ORDER BY name;
GO
