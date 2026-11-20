-- ------------------------------------------------------------------
--  048 — Homework: set by a teacher, handed in, checked
--
--  Runs after 047, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/048_homework.sql
--
--  Phase 2.2 of the ERP plan (decision F19 taken as recommended: the
--  student hands in a photo or a PDF, or writes the answer). lib/Homework.php
--  is the only reader and writer. Files live in uploads/homework/, which the
--  web server refuses to serve; every read is checked (the student who
--  handed it in, a teacher of the batch, an admin).
--
--  homework
--    One piece of work for one batch, due at a time; an optional sheet
--    (file_*), optional marks out of max_marks. allow_late: handed in
--    after due_at is kept and marked late; off: refused.
--  homework_submissions
--    One per student and homework (handed in again replaces it until it is
--    checked). files: JSON list of {path, name, ext}. status submitted,
--    checked (marks and feedback), or redo (sent back to do again).
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS homework (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  batch_id       INT           NOT NULL,
  subject_id     INT           NULL,
  title          VARCHAR(160)  NOT NULL,
  instructions   TEXT          NULL,
  file_path      VARCHAR(255)  NULL,
  file_name      VARCHAR(160)  NULL,
  file_ext       VARCHAR(8)    NULL,
  due_at         DATETIME      NOT NULL,
  allow_late     TINYINT(1)    NOT NULL DEFAULT 1,
  max_marks      DECIMAL(6,2)  NULL,
  is_active      TINYINT(1)    NOT NULL DEFAULT 1,
  created_by_id  INT           NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_hw_batch (batch_id, due_at),
  KEY idx_hw_teacher (created_by_id, created_at),
  CONSTRAINT fk_hw_batch FOREIGN KEY (batch_id) REFERENCES batches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS homework_submissions (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  homework_id    INT           NOT NULL,
  student_id     INT           NOT NULL,
  body           TEXT          NULL,
  files          TEXT          NULL,
  submitted_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  is_late        TINYINT(1)    NOT NULL DEFAULT 0,
  status         ENUM('submitted','checked','redo') NOT NULL DEFAULT 'submitted',
  marks          DECIMAL(6,2)  NULL,
  feedback       TEXT          NULL,
  checked_by_id  INT           NULL,
  checked_at     DATETIME      NULL,
  UNIQUE KEY uq_hw_student (homework_id, student_id),
  KEY idx_hws_student (student_id, submitted_at),
  CONSTRAINT fk_hws_homework FOREIGN KEY (homework_id) REFERENCES homework(id) ON DELETE CASCADE,
  CONSTRAINT fk_hws_student  FOREIGN KEY (student_id)  REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
