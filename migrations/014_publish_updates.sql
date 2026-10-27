-- ------------------------------------------------------------------
--  014 — Publishing updates questions on live instead of adding copies
--
--  Runs after 013, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/014_publish_updates.sql
--
--  On the live site a published question now remembers which question it
--  came from on the publishing machine (origin_id, that machine's id) and
--  what it looked like when sent (origin_hash). Publishing again updates
--  the same row, so students' papers keep pointing at it. Both columns
--  stay NULL on the publishing machine and for questions made on live.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE questions
  ADD COLUMN IF NOT EXISTS origin_id   INT      NULL AFTER source,
  ADD COLUMN IF NOT EXISTS origin_hash CHAR(40) NULL AFTER origin_id;

ALTER TABLE questions
  ADD UNIQUE KEY IF NOT EXISTS uq_q_origin (origin_id);

-- The recycle bin keeps every column a question has (AGENTS.md).
ALTER TABLE questions_trash
  ADD COLUMN IF NOT EXISTS origin_id   INT      NULL,
  ADD COLUMN IF NOT EXISTS origin_hash CHAR(40) NULL;
