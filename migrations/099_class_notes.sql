-- ------------------------------------------------------------------
--  099 — Class notes: what a teacher leaves on a class
--
--  Runs after 098, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/099_class_notes.sql
--
--  After a class the teacher who ran it (Timetable::mayRun(), a
--  substitute or an admin who teaches too) leaves a short note and up
--  to five photos or PDFs: the board, the sheet, what to do next. The
--  students of the batch see it on their Classes page at once; parents
--  never do (owner's choice). One note a class, changed later as needed.
--  Files live in uploads/class_notes/ (deny-all) and are read only
--  through the class_note_file.php pages. lib/ClassNotes.php is the
--  only reader and writer.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS class_notes (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  session_id  INT           NOT NULL,
  batch_id    INT           NOT NULL,
  teacher_id  INT           NULL,
  body        VARCHAR(2000) NULL,
  files       TEXT          NULL,
  created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_class_note_session (session_id),
  KEY idx_class_note_batch (batch_id, created_at),
  CONSTRAINT fk_class_note_session FOREIGN KEY (session_id) REFERENCES class_sessions(id) ON DELETE CASCADE,
  CONSTRAINT fk_class_note_batch   FOREIGN KEY (batch_id)   REFERENCES batches(id)        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
