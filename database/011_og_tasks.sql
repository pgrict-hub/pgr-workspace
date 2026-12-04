/*
 * OG Workspace v3.19 (v3.29: employee ids nvarchar(128)) — TASKS module tables (OG database, the same one as og_users / OGAR_* / OGJO_*)
 * OG creates these by itself the first time Tasks opens. Run this in SSMS only if OG says it could not.
 * Safe to run more than once: each statement checks first. Nothing existing is changed.
 */
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.OGT_Settings', N'U') IS NULL
    CREATE TABLE dbo.OGT_Settings (KeyName nvarchar(60) NOT NULL CONSTRAINT PK_OGT_Settings PRIMARY KEY, Value nvarchar(1000) NOT NULL CONSTRAINT DF_OGT_Settings_Value DEFAULT (N''),
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_Settings_At DEFAULT (SYSUTCDATETIME()));
GO
IF OBJECT_ID(N'dbo.OGT_Divisions', N'U') IS NULL
    CREATE TABLE dbo.OGT_Divisions (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGT_Divisions PRIMARY KEY, Name nvarchar(160) NOT NULL,
        IsActive bit NOT NULL CONSTRAINT DF_OGT_Div_Active DEFAULT (1), CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_Div_At DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT UQ_OGT_Divisions_Name UNIQUE (Name));
GO
IF OBJECT_ID(N'dbo.OGT_DivisionMembers', N'U') IS NULL
    CREATE TABLE dbo.OGT_DivisionMembers (DivisionId int NOT NULL, HrmisId nvarchar(128) NOT NULL, FullName nvarchar(200) NOT NULL CONSTRAINT DF_OGT_DM_Name DEFAULT (N''),
        IsHead bit NOT NULL CONSTRAINT DF_OGT_DM_Head DEFAULT (0), CONSTRAINT PK_OGT_DivisionMembers PRIMARY KEY (DivisionId, HrmisId));
GO
IF OBJECT_ID(N'dbo.OGT_Recurrences', N'U') IS NULL
    CREATE TABLE dbo.OGT_Recurrences (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGT_Recurrences PRIMARY KEY,
        Title nvarchar(300) NOT NULL, Notes nvarchar(4000) NOT NULL CONSTRAINT DF_OGT_R_Notes DEFAULT (N''), LinkUrl nvarchar(500) NOT NULL CONSTRAINT DF_OGT_R_Link DEFAULT (N''),
        AssigneeHrmisId nvarchar(128) NOT NULL, AssigneeName nvarchar(200) NOT NULL, AssignerHrmisId nvarchar(128) NOT NULL, AssignerName nvarchar(200) NOT NULL, AssignerUserId int NULL,
        Priority tinyint NOT NULL CONSTRAINT DF_OGT_R_Prio DEFAULT (2), RuleKind nvarchar(20) NOT NULL, Weekdays nvarchar(20) NOT NULL CONSTRAINT DF_OGT_R_Wd DEFAULT (N''),
        DayOfMonth tinyint NULL, MonthOfYear tinyint NULL, DueTime nvarchar(5) NULL, StartDate date NOT NULL, EndDate date NULL,
        IsActive bit NOT NULL CONSTRAINT DF_OGT_R_Active DEFAULT (1), GeneratedThrough date NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_R_Created DEFAULT (SYSUTCDATETIME()), UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_R_Updated DEFAULT (SYSUTCDATETIME()));
GO
IF OBJECT_ID(N'dbo.OGT_Tasks', N'U') IS NULL
    CREATE TABLE dbo.OGT_Tasks (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGT_Tasks PRIMARY KEY,
        Title nvarchar(300) NOT NULL, Notes nvarchar(4000) NOT NULL CONSTRAINT DF_OGT_T_Notes DEFAULT (N''), LinkUrl nvarchar(500) NOT NULL CONSTRAINT DF_OGT_T_Link DEFAULT (N''),
        AssigneeHrmisId nvarchar(128) NOT NULL, AssigneeName nvarchar(200) NOT NULL, AssignerHrmisId nvarchar(128) NOT NULL, AssignerName nvarchar(200) NOT NULL, AssignerUserId int NULL,
        Priority tinyint NOT NULL CONSTRAINT DF_OGT_T_Prio DEFAULT (2), DueDate date NOT NULL, DueTime nvarchar(5) NULL,
        Status nvarchar(12) NOT NULL CONSTRAINT DF_OGT_T_Status DEFAULT (N'open'), IsLate bit NOT NULL CONSTRAINT DF_OGT_T_Late DEFAULT (0),
        CompletedAt datetime2(0) NULL, CompletedByName nvarchar(200) NULL, MissedAt datetime2(0) NULL, RecurrenceId int NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_T_Created DEFAULT (SYSUTCDATETIME()), UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_T_Updated DEFAULT (SYSUTCDATETIME()),
        Version int NOT NULL CONSTRAINT DF_OGT_T_Ver DEFAULT (1));
GO
IF OBJECT_ID(N'dbo.OGT_Comments', N'U') IS NULL
    CREATE TABLE dbo.OGT_Comments (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGT_Comments PRIMARY KEY, TaskId int NOT NULL, AuthorHrmisId nvarchar(128) NOT NULL,
        AuthorName nvarchar(200) NOT NULL, Body nvarchar(2000) NOT NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_C_At DEFAULT (SYSUTCDATETIME()));
GO
IF OBJECT_ID(N'dbo.OGT_Activity', N'U') IS NULL
    CREATE TABLE dbo.OGT_Activity (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGT_Activity PRIMARY KEY, TaskId int NULL, RecurrenceId int NULL,
        ActorName nvarchar(200) NOT NULL, ActionName nvarchar(128) NOT NULL, Summary nvarchar(500) NOT NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_A_At DEFAULT (SYSUTCDATETIME()));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Tasks_Assignee') CREATE INDEX IX_OGT_Tasks_Assignee ON dbo.OGT_Tasks (AssigneeHrmisId, Status, DueDate);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Tasks_Assigner') CREATE INDEX IX_OGT_Tasks_Assigner ON dbo.OGT_Tasks (AssignerHrmisId, Status, DueDate);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Tasks_Due') CREATE INDEX IX_OGT_Tasks_Due ON dbo.OGT_Tasks (Status, DueDate);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_OGT_Tasks_Occurrence') CREATE UNIQUE INDEX UX_OGT_Tasks_Occurrence ON dbo.OGT_Tasks (RecurrenceId, DueDate) WHERE RecurrenceId IS NOT NULL;
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Comments_Task') CREATE INDEX IX_OGT_Comments_Task ON dbo.OGT_Comments (TaskId, Id);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Activity_Task') CREATE INDEX IX_OGT_Activity_Task ON dbo.OGT_Activity (TaskId, Id);
GO
SELECT name AS created_table FROM sys.tables WHERE name LIKE N'OGT[_]%' ORDER BY name;
GO
