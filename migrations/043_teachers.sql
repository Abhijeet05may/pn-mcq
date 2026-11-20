-- ------------------------------------------------------------------
--  043 — Institute teachers: a staff role, and who teaches which batch
--
--  Runs after 042, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/043_teachers.sql
--
--  Owner's request (Nov 2026, Phase 1 of the ERP plan; decisions F14,
--  F5, F8): an institute teacher is a staff account the admin makes, like
--  an editor, with the staff side's security (sign-in history, lock,
--  email code). A teacher works on teacher/ and sees only the students of
--  their own batches: name, roll number, batch and marks, never a mobile
--  or an email. What a teacher may do is set under Control access.
--
--  admin_users
--    role    gains 'teacher'
--    phone   the staff member's own mobile, for the institute
--    about   one line: "Physics, 8 years"
--
--  batch_teachers
--    Who teaches in which batch, and which subject (subject_id 0: every
--    subject of the batch). A teacher's students are the students of
--    these batches (lib/Batch.php).
-- ------------------------------------------------------------------

ALTER TABLE admin_users
  MODIFY role ENUM('editor','admin','superadmin','teacher') NOT NULL DEFAULT 'editor';

ALTER TABLE admin_users
  ADD COLUMN IF NOT EXISTS phone VARCHAR(20)  NULL AFTER email,
  ADD COLUMN IF NOT EXISTS about VARCHAR(255) NULL AFTER phone;

CREATE TABLE IF NOT EXISTS batch_teachers (
  batch_id       INT      NOT NULL,
  admin_user_id  INT      NOT NULL,
  subject_id     INT      NOT NULL DEFAULT 0,
  added_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  added_by       INT      NULL,
  PRIMARY KEY (batch_id, admin_user_id, subject_id),
  KEY idx_bt_teacher (admin_user_id),
  CONSTRAINT fk_bt_batch   FOREIGN KEY (batch_id)      REFERENCES batches(id)     ON DELETE CASCADE,
  CONSTRAINT fk_bt_teacher FOREIGN KEY (admin_user_id) REFERENCES admin_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
