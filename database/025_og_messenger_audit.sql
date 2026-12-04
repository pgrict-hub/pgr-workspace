/*
 * OG Workspace v3.61 — MESSENGER audit trail (OG database). Safe to re-run; changes nothing that exists.
 * OG creates this table by itself the first time a message is edited or unsent. Run this in SSMS only if OG says it could not.
 *   - OGM_MessageAudit: one row each time a message is edited or unsent, keeping the ORIGINAL text, who did it and when.
 *     Chats only show "edited" / "Message unsent"; the original wording stays here, so official communication is never silently erased.
 * Nothing is ever deleted from this table by the application.
 */
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.OGM_MessageAudit', N'U') IS NULL
    CREATE TABLE dbo.OGM_MessageAudit (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGM_MessageAudit PRIMARY KEY,
        MessageId int NOT NULL, ConversationId int NOT NULL, Action nvarchar(10) NOT NULL, ActorId int NOT NULL,
        OldBody nvarchar(4000) NOT NULL, NewBody nvarchar(4000) NULL,
        At datetime2(3) NOT NULL CONSTRAINT DF_OGM_MessageAudit_At DEFAULT (SYSUTCDATETIME()));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGM_MessageAudit_Msg') CREATE INDEX IX_OGM_MessageAudit_Msg ON dbo.OGM_MessageAudit (MessageId, Id);
GO
SELECT name AS created_table FROM sys.tables WHERE name = N'OGM_MessageAudit';
GO
