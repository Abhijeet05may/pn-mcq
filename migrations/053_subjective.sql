-- ------------------------------------------------------------------
--  053 — Written (subjective) answers in class tests
--
--  Runs after 052, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/053_subjective.sql
--
--  Decision F27. Only a class test (lib/TeacherTest.php) carries a written
--  question: a person must check it, and practice papers and mock papers
--  have nobody to. lib/TeacherTest.php is the only reader and writer of
--  answer_files and answer_checks.
--
--  question_type 'subjective' (teacher_questions, questions and its bin,
--  exam_sections), teacher_questions.marks
--    A written question and the marks it is worth. Sent, each mark value
--    gets a section of its own, so a paper's full marks add up as before.
--  teacher_test_items.section_id
--    The section a sent question sits in.
--  attempt_answers.answer_value VARCHAR(4000)
--    Room for a typed answer (was 60, enough for "1,3" or "4.25").
--  attempt_answers.result 'pending'
--    Written and not yet checked: no marks until the teacher gives them.
--  answer_files
--    Photos of the student's working for one written question (at most
--    three), in uploads/answers/ (deny-all), names made by us.
--  answer_checks
--    The teacher's marks and word on one written answer, and who checked.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE teacher_questions
  MODIFY question_type ENUM('single','multiple','numerical','subjective') NOT NULL,
  ADD COLUMN IF NOT EXISTS marks DECIMAL(6,2) NULL AFTER numerical_tolerance;

ALTER TABLE questions
  MODIFY question_type ENUM('single','multiple','numerical','passage','subjective') NOT NULL DEFAULT 'single';

ALTER TABLE questions_trash
  MODIFY question_type ENUM('single','multiple','numerical','passage','subjective') NOT NULL DEFAULT 'single';

ALTER TABLE exam_sections
  MODIFY question_type ENUM('single','multiple','numerical','passage','subjective') NOT NULL DEFAULT 'single';

ALTER TABLE teacher_test_items
  ADD COLUMN IF NOT EXISTS section_id INT NULL AFTER question_id;

ALTER TABLE attempt_answers
  MODIFY answer_value VARCHAR(4000) NULL,
  MODIFY result ENUM('correct','partial','wrong','unattempted','pending') NOT NULL DEFAULT 'unattempted';

CREATE TABLE IF NOT EXISTS answer_files (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  attempt_id   INT          NOT NULL,
  question_id  INT          NOT NULL,
  path         VARCHAR(255) NOT NULL,
  bytes        INT          NOT NULL DEFAULT 0,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_af_answer (attempt_id, question_id),
  CONSTRAINT fk_af_attempt FOREIGN KEY (attempt_id) REFERENCES quiz_attempts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS answer_checks (
  attempt_id   INT           NOT NULL,
  question_id  INT           NOT NULL,
  marks        DECIMAL(6,2)  NOT NULL,
  feedback     VARCHAR(2000) NULL,
  checked_by   INT           NULL,
  checked_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (attempt_id, question_id),
  CONSTRAINT fk_ac_attempt FOREIGN KEY (attempt_id) REFERENCES quiz_attempts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
