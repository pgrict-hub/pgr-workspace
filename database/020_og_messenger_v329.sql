/*
 * OG Workspace v3.29 — MESSENGER additions (OG database). Safe to re-run; changes nothing that exists.
 * OG adds these by itself the first time Chats opens. Run this in SSMS only if OG says it could not.
 *   - OGM_Messages.ReplyToId (reply to a specific message; already present on servers that ran 012 from v3.20+)
 *   - OGM_Pins: pinned messages (up to 10 per conversation)
 * Lock-screen previews: from v3.29 a person with NO row in OGM_Prefs gets hidden previews ("New message from …").
 * Rows already saved keep their choice (HidePreview=0 = the person chose to show the text).
 */
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.OGM_Messages', N'U') IS NOT NULL AND COL_LENGTH(N'dbo.OGM_Messages', N'ReplyToId') IS NULL
    ALTER TABLE dbo.OGM_Messages ADD ReplyToId int NULL;
GO
IF OBJECT_ID(N'dbo.OGM_Pins', N'U') IS NULL
    CREATE TABLE dbo.OGM_Pins (ConversationId int NOT NULL, MessageId int NOT NULL, PinnedBy int NOT NULL,
        PinnedAt datetime2(0) NOT NULL CONSTRAINT DF_OGM_Pins_At DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_OGM_Pins PRIMARY KEY (ConversationId, MessageId));
GO
SELECT name AS created_table FROM sys.tables WHERE name IN (N'OGM_Pins') ORDER BY name;
GO
