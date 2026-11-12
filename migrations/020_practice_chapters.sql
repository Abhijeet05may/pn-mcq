-- ------------------------------------------------------------------
--  020 — A practice paper from several chapters
--
--  Runs after 019, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/020_practice_chapters.sql
--
--  chapter_id stays the first chapter, so every page and report that
--  joins on it keeps working. chapter_ids holds the whole list ("12,15,18")
--  only when there is more than one; NULL means chapter_id alone (every
--  attempt from before 020). Read through Attempt::chapterIds().
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE quiz_attempts
  ADD COLUMN IF NOT EXISTS chapter_ids VARCHAR(255) NULL AFTER chapter_id;
