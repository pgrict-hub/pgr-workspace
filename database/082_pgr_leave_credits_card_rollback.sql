-- Rollback of 082_pgr_leave_credits_card.sql: removes the one procedure it added (put the v5.4.x files back first).
IF OBJECT_ID(N'dbo.usp_Leave_NoBalanceList', N'P') IS NOT NULL DROP PROCEDURE dbo.usp_Leave_NoBalanceList;
