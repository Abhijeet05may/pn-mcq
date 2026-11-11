-- ------------------------------------------------------------------
--  016 — A student chooses the AI teacher's language
--
--  Runs after 015, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/016_student_ai_language.sql
--
--  NULL means "the institute's language" (the setting ai_language, set
--  by the super admin). Only the student helpers read it, through
--  Ai::language(); staff AI tools keep the site's language. Guests have
--  no AI helpers, so there is nothing to store for them.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE students
  ADD COLUMN IF NOT EXISTS ai_language VARCHAR(10) NULL AFTER preferred_ui;
