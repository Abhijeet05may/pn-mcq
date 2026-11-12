-- ------------------------------------------------------------------
--  019 — The JEE Advanced part marks are set per section
--
--  Runs after 018, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/019_partial_ladder.sql
--
--  Until now +3 / +2 / +1 lived in Scorer::PARTIAL_LADDER. They are now
--  numbers on each section (admin/pattern_edit.php), read only when
--  partial_scheme = 'jee_adv_partial'. The defaults are the old fixed
--  values, so every existing section marks exactly as before, and a paper
--  already submitted keeps its marks (they are stored per answer).
--
--    partial_marks_3   four options right, three chosen, all right
--    partial_marks_2   three or more right, two chosen, both right
--    partial_marks_1   two or more right, one chosen, and it is right
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE exam_sections
  ADD COLUMN IF NOT EXISTS partial_marks_3 DECIMAL(6,2) NOT NULL DEFAULT 3.00 AFTER partial_scheme,
  ADD COLUMN IF NOT EXISTS partial_marks_2 DECIMAL(6,2) NOT NULL DEFAULT 2.00 AFTER partial_marks_3,
  ADD COLUMN IF NOT EXISTS partial_marks_1 DECIMAL(6,2) NOT NULL DEFAULT 1.00 AFTER partial_marks_2;
