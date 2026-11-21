-- ------------------------------------------------------------------
--  067 — Work and tests for chosen students, and doubts with pictures
--
--  Runs after 066, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/067_assign_and_doubt_files.sql
--
--  Phase 10.2 of the plan (FULL_PLATFORM_PLAN.md, decisions F43, F44).
--  lib/Homework.php stays the only reader and writer of homework_students,
--  lib/TeacherTest.php of teacher_test_students, lib/Doubts.php of the new
--  doubt columns.
--
--  homework_students, teacher_test_students
--    No row: the work or test is for every student of its batch(es), as
--    before. Rows: only those students (each in one of its batches).
--  doubts.question_id NULL
--    A doubt not about a test question: the student names the subject
--    (and a chapter if they like) instead.
--  doubts.files, reply_files
--    Up to three photos or PDFs with the doubt, and with the teacher's
--    reply (JSON lists, files in uploads/doubts/, which denies every
--    request). reply_link: a video the teacher points to (http(s) only;
--    no video is ever stored here). resolved_at: the student marked it
--    clear (status closed).
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS homework_students (
  homework_id  INT NOT NULL,
  student_id   INT NOT NULL,
  PRIMARY KEY (homework_id, student_id),
  KEY idx_hws_one (student_id),
  CONSTRAINT fk_hwa_homework FOREIGN KEY (homework_id) REFERENCES homework(id) ON DELETE CASCADE,
  CONSTRAINT fk_hwa_student  FOREIGN KEY (student_id)  REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teacher_test_students (
  test_id     INT NOT NULL,
  student_id  INT NOT NULL,
  PRIMARY KEY (test_id, student_id),
  KEY idx_tts_student (student_id),
  CONSTRAINT fk_tts_test    FOREIGN KEY (test_id)    REFERENCES teacher_tests(id) ON DELETE CASCADE,
  CONSTRAINT fk_tts_student FOREIGN KEY (student_id) REFERENCES students(id)      ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE doubts MODIFY question_id INT NULL;
ALTER TABLE doubts ADD COLUMN IF NOT EXISTS subject_id  INT NULL AFTER question_id;
ALTER TABLE doubts ADD COLUMN IF NOT EXISTS chapter_id  INT NULL AFTER subject_id;
ALTER TABLE doubts ADD COLUMN IF NOT EXISTS files       TEXT NULL AFTER body;
ALTER TABLE doubts ADD COLUMN IF NOT EXISTS reply_files TEXT NULL AFTER reply;
ALTER TABLE doubts ADD COLUMN IF NOT EXISTS reply_link  VARCHAR(500) NULL AFTER reply_files;
ALTER TABLE doubts ADD COLUMN IF NOT EXISTS resolved_at DATETIME NULL AFTER replied_at;
