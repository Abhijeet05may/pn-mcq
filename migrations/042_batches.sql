-- ------------------------------------------------------------------
--  042 — Batches as classes: a course, a session, dates, and a student
--        in more than one batch
--
--  Runs after 041, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/042_batches.sql
--
--  Owner's request (Nov 2026, Phase 0 of the ERP plan, decision F21): a
--  batch is the class everything later hangs on (timetable, attendance,
--  homework, fees), and a student may sit in more than one (a regular
--  batch and a crash course).
--
--  batches
--    category       the course it is for: a courses.name, like every
--                   category column (Course::CATEGORY_TABLES renames it
--                   with the course). NULL: no particular course
--    session_label  "2026-27", "Summer 2027": free text, for lists
--    starts_on / ends_on   optional
--    description    a line for staff
--
--  student_batches
--    Who is in which batch. left_at set means they left on that day; the
--    row is kept so later attendance and fees still know they were there.
--    students.batch_id stays, as the student's main batch: everything
--    written before this migration reads it, and lib/Batch.php keeps it
--    pointing at one of the student's batches.
--    The INSERT below copies every student's batch in. IGNORE makes a
--    second run add nothing and never undo a "left".
-- ------------------------------------------------------------------

ALTER TABLE batches
  ADD COLUMN IF NOT EXISTS category      VARCHAR(60)  NULL AFTER name,
  ADD COLUMN IF NOT EXISTS session_label VARCHAR(40)  NULL AFTER category,
  ADD COLUMN IF NOT EXISTS starts_on     DATE         NULL AFTER session_label,
  ADD COLUMN IF NOT EXISTS ends_on       DATE         NULL AFTER starts_on,
  ADD COLUMN IF NOT EXISTS description   VARCHAR(255) NULL AFTER ends_on,
  ADD KEY IF NOT EXISTS idx_batch_category (category);

CREATE TABLE IF NOT EXISTS student_batches (
  student_id  INT      NOT NULL,
  batch_id    INT      NOT NULL,
  joined_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  left_at     DATETIME NULL,
  added_by    INT      NULL,
  PRIMARY KEY (student_id, batch_id),
  KEY idx_sb_batch (batch_id, left_at),
  CONSTRAINT fk_sb_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
  CONSTRAINT fk_sb_batch   FOREIGN KEY (batch_id)   REFERENCES batches(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO student_batches (student_id, batch_id, joined_at)
SELECT id, batch_id, created_at FROM students WHERE batch_id IS NOT NULL;
