-- ------------------------------------------------------------------
--  058 — Offline (pen-and-paper) tests: marks typed in by staff
--
--  Runs after 057, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/058_offline_tests.sql
--
--  Phase 4 of the ERP plan. lib/OfflineTest.php is the only reader and
--  writer. A test sat on paper in the classroom: a teacher of the batch (or
--  an admin) types each student's marks, and students and parents see them
--  only once the results are published.
--
--  offline_tests
--    One test for one batch: subject, title, the day it was held and the
--    marks it was out of. results_at / results_by: published, and by whom;
--    NULL means students see nothing yet.
--  offline_marks
--    One row per student and test: marks, or absent; a short remark the
--    student sees. A row with neither marks nor absent is never kept.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS offline_tests (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  batch_id       INT           NOT NULL,
  subject_id     INT           NULL,
  title          VARCHAR(160)  NOT NULL,
  held_on        DATE          NOT NULL,
  max_marks      DECIMAL(7,2)  NOT NULL,
  note           TEXT          NULL,
  created_by_id  INT           NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  results_at     DATETIME      NULL,
  results_by     INT           NULL,
  KEY idx_ot_batch (batch_id, held_on),
  KEY idx_ot_teacher (created_by_id, held_on),
  CONSTRAINT fk_ot_batch FOREIGN KEY (batch_id) REFERENCES batches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS offline_marks (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  test_id        INT           NOT NULL,
  student_id     INT           NOT NULL,
  marks          DECIMAL(7,2)  NULL,
  absent         TINYINT(1)    NOT NULL DEFAULT 0,
  remark         VARCHAR(500)  NULL,
  entered_by_id  INT           NULL,
  entered_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_om_student (test_id, student_id),
  KEY idx_om_student (student_id),
  CONSTRAINT fk_om_test FOREIGN KEY (test_id) REFERENCES offline_tests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
