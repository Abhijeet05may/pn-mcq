-- ------------------------------------------------------------------
--  068 — A student's full record, and who opened it
--
--  Runs after 067, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/068_student_record.sql
--
--  Phase 11.1 of the plan (FULL_PLATFORM_PLAN.md, decision F29).
--  lib/StudentRecord.php is the only writer of the new student columns
--  and the only reader and writer of staff_data_views.
--
--  students: dob, gender, address, school, class_level, admission_no
--  (unique when set), admitted_on, emergency_name / relation / phone, and
--  photo (a file in uploads/students/, which denies every request). No
--  Aadhaar or other identity number is ever kept.
--  staff_data_views
--    One line each time a staff member opens a student's record (the
--    admin's student pages, a teacher's student page, a student's paper):
--    who, which student, which page, when, from where. Read by the super
--    admin only; deleted after Privacy::DATA_VIEW_MONTHS by Retention.
-- ------------------------------------------------------------------

ALTER TABLE students ADD COLUMN IF NOT EXISTS dob                DATE          NULL AFTER email;
ALTER TABLE students ADD COLUMN IF NOT EXISTS gender             ENUM('female','male','other','undisclosed') NULL AFTER dob;
ALTER TABLE students ADD COLUMN IF NOT EXISTS address            VARCHAR(300)  NULL AFTER gender;
ALTER TABLE students ADD COLUMN IF NOT EXISTS school             VARCHAR(160)  NULL AFTER address;
ALTER TABLE students ADD COLUMN IF NOT EXISTS class_level        VARCHAR(40)   NULL AFTER school;
ALTER TABLE students ADD COLUMN IF NOT EXISTS admission_no       VARCHAR(30)   NULL AFTER class_level;
ALTER TABLE students ADD COLUMN IF NOT EXISTS admitted_on        DATE          NULL AFTER admission_no;
ALTER TABLE students ADD COLUMN IF NOT EXISTS emergency_name     VARCHAR(80)   NULL AFTER admitted_on;
ALTER TABLE students ADD COLUMN IF NOT EXISTS emergency_relation VARCHAR(40)   NULL AFTER emergency_name;
ALTER TABLE students ADD COLUMN IF NOT EXISTS emergency_phone    VARCHAR(15)   NULL AFTER emergency_relation;
ALTER TABLE students ADD COLUMN IF NOT EXISTS photo              VARCHAR(255)  NULL AFTER emergency_phone;
CREATE UNIQUE INDEX IF NOT EXISTS uq_student_admission ON students (admission_no);

CREATE TABLE IF NOT EXISTS staff_data_views (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  staff_id    INT          NOT NULL,
  student_id  INT          NOT NULL,
  page        VARCHAR(60)  NOT NULL,
  viewed_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ip_address  VARCHAR(45)  NULL,
  KEY idx_dv_student (student_id, viewed_at),
  KEY idx_dv_staff (staff_id, viewed_at),
  KEY idx_dv_when (viewed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
