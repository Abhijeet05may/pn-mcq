-- ------------------------------------------------------------------
--  046 — Teacher extras: profile, dated batch duty, feedback
--
--  Runs after 045, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/046_teacher_extras.sql
--
--  Phase 1.3 of the ERP plan (owner's file institute_teacher_role.md).
--
--  admin_users
--    photo          a staff member's picture, stored by our own name under
--                   uploads/staff/ (rule 8)
--    qualification  "M.Sc. Physics"
--    joined_on      the day they joined the institute
--    staff_code     the institute's own ID for them ("T-014")
--    employment     full_time, part_time or visiting; NULL: not said
--  batch_teachers
--    starts_on / ends_on   a teacher's duty on a batch can be for some days
--                          only (a substitute). Outside them the batch is not
--                          theirs (lib/Teacher.php); NULL: open-ended.
--  teacher_feedback
--    A teacher's note on one of their students. Staff see it; the student
--    sees it only when show_student = 1, as "your teacher". Erased with the
--    student's account.
-- ------------------------------------------------------------------

ALTER TABLE admin_users
  ADD COLUMN IF NOT EXISTS photo         VARCHAR(255) NULL AFTER about,
  ADD COLUMN IF NOT EXISTS qualification VARCHAR(190) NULL AFTER photo,
  ADD COLUMN IF NOT EXISTS joined_on     DATE         NULL AFTER qualification,
  ADD COLUMN IF NOT EXISTS staff_code    VARCHAR(30)  NULL AFTER joined_on,
  ADD COLUMN IF NOT EXISTS employment    ENUM('full_time','part_time','visiting') NULL AFTER staff_code;

ALTER TABLE batch_teachers
  ADD COLUMN IF NOT EXISTS starts_on DATE NULL AFTER subject_id,
  ADD COLUMN IF NOT EXISTS ends_on   DATE NULL AFTER starts_on;

CREATE TABLE IF NOT EXISTS teacher_feedback (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  student_id     INT          NOT NULL,
  admin_user_id  INT          NULL,
  body           TEXT         NOT NULL,
  show_student   TINYINT(1)   NOT NULL DEFAULT 0,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_tf_student (student_id, created_at),
  KEY idx_tf_teacher (admin_user_id, created_at),
  CONSTRAINT fk_tf_student FOREIGN KEY (student_id)    REFERENCES students(id)    ON DELETE CASCADE,
  CONSTRAINT fk_tf_staff   FOREIGN KEY (admin_user_id) REFERENCES admin_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- announcements.created_by_id: who wrote a notice, so a teacher manages only
-- their own batch notices (teacher/notices.php); created_by stays the name.
ALTER TABLE announcements
  ADD COLUMN IF NOT EXISTS created_by_id INT NULL AFTER created_by;
