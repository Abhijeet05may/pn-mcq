-- ------------------------------------------------------------------
--  002 — difficulty level on an attempt
--
--  Chapter practice lets the student pick easy, medium, hard or mixed.
--  The choice is kept on the attempt so the paper can be explained
--  later: "why were these all hard?" has an answer in the row.
--  NULL for mock papers, which take their mix from the pattern.
--
--  Safe to run on a database that already has the column.
--      mysql -u root pn_quiz < migrations/002_attempt_difficulty_level.sql
-- ------------------------------------------------------------------

ALTER TABLE quiz_attempts
  ADD COLUMN IF NOT EXISTS difficulty_level VARCHAR(10) NULL;
