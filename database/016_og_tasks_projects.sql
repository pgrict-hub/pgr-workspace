/*
 * OG Workspace v3.23 — Tasks: Projects (with sections, a Responsible person, Monitors and members), task position, monitors.
 * OG applies this by itself the first time Tasks opens. Run in SSMS on the OG database only if OG says it could not. Safe to re-run.
 * Existing tasks stay as they are ("No project"). The assignee stays Responsible. v3.29: on servers that ran the v3.21 scripts (OGT_TaskPeople
 * has IsLead) everyone already in charge of a task stays Responsible (a collaborator), not a Monitor.
 */
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.OGT_Projects', N'U') IS NULL
    CREATE TABLE dbo.OGT_Projects (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGT_Projects PRIMARY KEY, Name nvarchar(160) NOT NULL,
        Description nvarchar(4000) NOT NULL CONSTRAINT DF_OGT_P_Desc DEFAULT (N''), Color nvarchar(12) NOT NULL CONSTRAINT DF_OGT_P_Color DEFAULT (N'teal'),
        DueDate date NULL, IsArchived bit NOT NULL CONSTRAINT DF_OGT_P_Arch DEFAULT (0),
        CreatedByHrmisId nvarchar(128) NOT NULL, CreatedByName nvarchar(200) NOT NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_P_At DEFAULT (SYSUTCDATETIME()), UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_P_Up DEFAULT (SYSUTCDATETIME()));
GO
IF OBJECT_ID(N'dbo.OGT_ProjectMembers', N'U') IS NULL
    CREATE TABLE dbo.OGT_ProjectMembers (ProjectId int NOT NULL, HrmisId nvarchar(128) NOT NULL, FullName nvarchar(200) NOT NULL CONSTRAINT DF_OGT_PM_Name DEFAULT (N''),
        RoleName nvarchar(12) NOT NULL CONSTRAINT DF_OGT_PM_Role DEFAULT (N'member'), CONSTRAINT PK_OGT_ProjectMembers PRIMARY KEY (ProjectId, HrmisId));
GO
IF OBJECT_ID(N'dbo.OGT_Sections', N'U') IS NULL
    CREATE TABLE dbo.OGT_Sections (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGT_Sections PRIMARY KEY, ProjectId int NOT NULL, Name nvarchar(80) NOT NULL,
        SortOrder int NOT NULL CONSTRAINT DF_OGT_Sec_Sort DEFAULT (0));
GO
IF COL_LENGTH(N'dbo.OGT_Tasks', N'ProjectId') IS NULL ALTER TABLE dbo.OGT_Tasks ADD ProjectId int NULL, SectionId int NULL, SortOrder int NOT NULL CONSTRAINT DF_OGT_T_Sort DEFAULT (0);
GO
IF COL_LENGTH(N'dbo.OGT_Recurrences', N'ProjectId') IS NULL ALTER TABLE dbo.OGT_Recurrences ADD ProjectId int NULL, SectionId int NULL;
GO
IF COL_LENGTH(N'dbo.OGT_TaskPeople', N'RoleName') IS NULL
BEGIN
    ALTER TABLE dbo.OGT_TaskPeople ADD RoleName nvarchar(12) NOT NULL CONSTRAINT DF_OGT_TP_Role DEFAULT (N'monitor');
    IF COL_LENGTH(N'dbo.OGT_TaskPeople', N'IsLead') IS NOT NULL
    BEGIN   -- v3.21 table: everyone listed was in charge of the task (v3.29)
        EXEC(N'UPDATE dbo.OGT_TaskPeople SET RoleName = N''responsible''')
    END
    ELSE
    BEGIN
        EXEC(N'UPDATE p SET RoleName = N''responsible'' FROM dbo.OGT_TaskPeople p JOIN dbo.OGT_Tasks t ON t.Id = p.TaskId AND t.AssigneeHrmisId = p.HrmisId')
    END
END
GO
IF COL_LENGTH(N'dbo.OGT_RecurrencePeople', N'RoleName') IS NULL
BEGIN
    ALTER TABLE dbo.OGT_RecurrencePeople ADD RoleName nvarchar(12) NOT NULL CONSTRAINT DF_OGT_RP_Role DEFAULT (N'monitor');
    IF COL_LENGTH(N'dbo.OGT_RecurrencePeople', N'IsLead') IS NOT NULL
    BEGIN   -- v3.21 table (renamed by 014): everyone listed was in charge
        EXEC(N'UPDATE dbo.OGT_RecurrencePeople SET RoleName = N''responsible''')
    END
    ELSE
    BEGIN
        EXEC(N'UPDATE p SET RoleName = N''responsible'' FROM dbo.OGT_RecurrencePeople p JOIN dbo.OGT_Recurrences r ON r.Id = p.RecurrenceId AND r.AssigneeHrmisId = p.HrmisId')
    END
END
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Tasks_Project') CREATE INDEX IX_OGT_Tasks_Project ON dbo.OGT_Tasks (ProjectId, SectionId, SortOrder);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_ProjectMembers_Person') CREATE INDEX IX_OGT_ProjectMembers_Person ON dbo.OGT_ProjectMembers (HrmisId, ProjectId);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Sections_Project') CREATE INDEX IX_OGT_Sections_Project ON dbo.OGT_Sections (ProjectId, SortOrder);
GO
SELECT name AS created_table FROM sys.tables WHERE name IN (N'OGT_Projects', N'OGT_ProjectMembers', N'OGT_Sections') ORDER BY name;
GO
