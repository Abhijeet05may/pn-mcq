-- ------------------------------------------------------------------
--  082 — Badges
--
--  Runs after 081, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/082_badges.sql
--
--  Phase 16 of the ERP plan (decisions F77, F78).
--
--  student_badges (lib/Badges.php)
--    A badge a student earned by rule (the list is Badges::LIST in code):
--    once each, with the time and, for a test badge, the test it came from.
--    Nothing to buy or win; marking never reads it.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS student_badges (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  student_id  INT          NOT NULL,
  badge       VARCHAR(40)  NOT NULL,
  ref         VARCHAR(80)  NULL,
  earned_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_sbadge (student_id, badge),
  KEY idx_sbadge_at (earned_at),
  CONSTRAINT fk_sbadge_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
