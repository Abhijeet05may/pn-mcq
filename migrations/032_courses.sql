-- ------------------------------------------------------------------
--  032 — Courses: the exams and classes, in the database
--
--  Runs after 031, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/032_courses.sql
--
--  Until now the four exams (NEET, JEE Mains, JEE Advanced, BITSAT) were
--  written in config.php (CATEGORIES) and their badges in lib/Exams.php,
--  so a client teaching Class 10 or SSC needed a code change. A course
--  is any of these: an exam, a class, a govt exam. The super admin keeps
--  the list on super/courses.php; read through lib/Course.php.
--
--  courses.name is the value already stored in every "category" column
--  (chapters, questions, passages, exam_patterns, quiz_attempts,
--  group_tests, ai_gen_questions, import_batches, questions_trash), so no
--  row elsewhere is rewritten. Renaming a course updates those columns
--  in one transaction (Course::rename()).
--
--  course_subjects: which subjects a course teaches (Class 10: Science,
--  Maths, Social Science). A subject such as Physics may belong to
--  several courses.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS courses (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  name         VARCHAR(60)  NOT NULL,
  short_name   VARCHAR(30)  NOT NULL,
  badge        VARCHAR(3)   NOT NULL,
  colour       VARCHAR(12)  NOT NULL DEFAULT 'grey',
  group_label  VARCHAR(60)  NULL,
  description  VARCHAR(255) NULL,
  sort_order   INT          NOT NULL DEFAULT 0,
  is_active    TINYINT(1)   NOT NULL DEFAULT 1,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME     NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_course_name (name),
  KEY idx_course_order (is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_subjects (
  course_id   INT NOT NULL,
  subject_id  INT NOT NULL,
  sort_order  INT NOT NULL DEFAULT 0,
  PRIMARY KEY (course_id, subject_id),
  KEY idx_cs_subject (subject_id),
  CONSTRAINT fk_cs_course  FOREIGN KEY (course_id)  REFERENCES courses (id)  ON DELETE CASCADE,
  CONSTRAINT fk_cs_subject FOREIGN KEY (subject_id) REFERENCES subjects (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The four exams the app was built with, as they were shown, only into
-- an empty table: a course the super admin deleted is not brought back
-- by running this again.
INSERT INTO courses (name, short_name, badge, colour, group_label, sort_order)
SELECT * FROM (
  SELECT 'NEET' AS name, 'NEET' AS short_name, 'NE' AS badge, 'green' AS colour, 'Medical' AS group_label, 1 AS sort_order
  UNION ALL SELECT 'IIT-JEE Mains',    'JEE Mains',    'JM', 'blue',   'Engineering', 2
  UNION ALL SELECT 'IIT-JEE Advanced', 'JEE Advanced', 'JA', 'purple', 'Engineering', 3
  UNION ALL SELECT 'BITSAT',           'BITSAT',       'BI', 'orange', 'Engineering', 4
) seed
WHERE NOT EXISTS (SELECT 1 FROM courses);

-- Any other exam name already in use gets a course too, so nothing in
-- the bank or in old papers is left without one.
INSERT IGNORE INTO courses (name, short_name, badge, colour, sort_order)
SELECT used.name, LEFT(used.name, 30),
       COALESCE(NULLIF(UPPER(LEFT(REGEXP_REPLACE(used.name, '[^A-Za-z]', ''), 2)), ''), 'C'),
       'grey', 100
  FROM (
        SELECT category AS name FROM chapters      WHERE category IS NOT NULL AND category <> ''
  UNION SELECT category        FROM exam_patterns WHERE category IS NOT NULL AND category <> ''
  UNION SELECT category        FROM questions     WHERE category IS NOT NULL AND category <> ''
  UNION SELECT category        FROM quiz_attempts WHERE category IS NOT NULL AND category <> ''
  ) used;

-- Every course teaches the subjects there are now (Physics), again only
-- into an empty table.
INSERT INTO course_subjects (course_id, subject_id, sort_order)
SELECT c.id, s.id, s.sort_order
  FROM courses c CROSS JOIN subjects s
 WHERE NOT EXISTS (SELECT 1 FROM course_subjects);
