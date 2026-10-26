-- ------------------------------------------------------------------
--  013 — A second test screen: the Exam Center UI
--
--  Runs after 008 (it adds a column to `students`, which 008 creates)
--  and after every migration before it, in number order: on a database
--  that has not had 006 to 012 yet, run those first. Every statement is
--  safe to run again.
--
--      mysql -u root pn_quiz < migrations/013_exam_center_ui.sql
--
--  The Modern screen stays the default everywhere. Nothing here changes
--  an existing pattern, attempt or student.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

-- The screen a paper was sat on. Locked when the paper starts, so a
-- resume opens the same one, and shown to staff with the result.
ALTER TABLE quiz_attempts
  ADD COLUMN IF NOT EXISTS ui_mode ENUM('modern','exam_center') NOT NULL DEFAULT 'modern' AFTER status;

-- Per test: which screens a student may pick, and the one preselected.
ALTER TABLE exam_patterns
  ADD COLUMN IF NOT EXISTS ui_allowed ENUM('both','modern','exam_center') NOT NULL DEFAULT 'both',
  ADD COLUMN IF NOT EXISTS ui_default ENUM('modern','exam_center') NOT NULL DEFAULT 'modern';

-- A signed-in student's own choice. NULL: no preference yet.
ALTER TABLE students
  ADD COLUMN IF NOT EXISTS preferred_ui ENUM('modern','exam_center') NULL DEFAULT NULL;

-- exam_ui_default        the screen preselected when nothing else decides
-- exam_ui_strict_save    1: as in the real exam, only Save & Next and
--                        Mark for Review & Next save an answer
-- exam_ui_keypad_only    1: the physical keyboard cannot type a number
-- exam_ui_show_confidence 1: the Sure / 50-50 / Guess tags appear there too
INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES
  ('exam_ui_default', 'modern'),
  ('exam_ui_strict_save', '1'),
  ('exam_ui_keypad_only', '0'),
  ('exam_ui_show_confidence', '0');
