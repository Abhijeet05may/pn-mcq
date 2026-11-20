-- ------------------------------------------------------------------
--  052 — Teachers' own questions and class tests
--
--  Runs after 051, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/052_teacher_tests.sql
--
--  Phase 4 of the ERP plan (decision F25). lib/TeacherTest.php is the
--  only reader and writer of these tables.
--
--  teacher_questions
--    A teacher's own pool, never the bank: no practice, mock paper, daily
--    set or other teacher's test reads it. The row stays when the teacher
--    leaves (the institute's, not the person's).
--  teacher_tests, teacher_test_batches, teacher_test_items
--    A paper a teacher builds from their pool and from the bank, for their
--    own batches, open between two times. Sent, it gets its own hidden
--    pattern (exam_patterns.mode 'teacher') for its marking, and each pool
--    question a frozen copy in questions (source 'teacher', is_active 0),
--    so the test screen, Scorer, the result page, doubts and the AI teacher
--    work unchanged and a later edit to the pool never changes a sat paper.
--    is_active 0 keeps the copies out of everything a student is dealt.
--  quiz_attempts.mode 'teacher', teacher_test_id
--    A student's paper for one class test.
--  quiz_attempts.result_hidden
--    1 while the test's results wait for the teacher to publish them:
--    every student page that shows marks, mistakes or answers skips it.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS teacher_questions (
  id                   INT AUTO_INCREMENT PRIMARY KEY,
  owner_id             INT            NOT NULL,
  chapter_id           INT            NOT NULL,
  question_type        ENUM('single','multiple','numerical') NOT NULL,
  question             TEXT           NOT NULL,
  image                VARCHAR(255)   NULL,
  options_in_figure    TINYINT(1)     NOT NULL DEFAULT 0,
  option1              TEXT           NULL,
  option2              TEXT           NULL,
  option3              TEXT           NULL,
  option4              TEXT           NULL,
  correct_options      VARCHAR(30)    NULL,
  numerical_answer     DECIMAL(18,6)  NULL,
  numerical_tolerance  DECIMAL(18,6)  NOT NULL DEFAULT 0,
  solution             TEXT           NULL,
  solution_image       VARCHAR(255)   NULL,
  difficulty           ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
  created_at           DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_tq_owner (owner_id, chapter_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teacher_tests (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  teacher_id       INT            NOT NULL,
  title            VARCHAR(160)   NOT NULL,
  instructions     TEXT           NULL,
  opens_at         DATETIME       NOT NULL,
  closes_at        DATETIME       NOT NULL,
  duration_min     INT            NOT NULL,
  marks_single_c   DECIMAL(6,2)   NOT NULL DEFAULT 4,
  marks_single_w   DECIMAL(6,2)   NOT NULL DEFAULT -1,
  marks_multi_c    DECIMAL(6,2)   NOT NULL DEFAULT 4,
  marks_multi_w    DECIMAL(6,2)   NOT NULL DEFAULT -2,
  multi_partial    TINYINT(1)     NOT NULL DEFAULT 1,
  marks_num_c      DECIMAL(6,2)   NOT NULL DEFAULT 4,
  marks_num_w      DECIMAL(6,2)   NOT NULL DEFAULT 0,
  shuffle          TINYINT(1)     NOT NULL DEFAULT 1,
  status           ENUM('draft','sent','cancelled') NOT NULL DEFAULT 'draft',
  pattern_id       INT            NULL,
  sent_at          DATETIME       NULL,
  results_at       DATETIME       NULL,
  results_by       INT            NULL,
  created_at       DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_tt_teacher (teacher_id, status),
  KEY idx_tt_open (status, opens_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teacher_test_batches (
  test_id   INT NOT NULL,
  batch_id  INT NOT NULL,
  PRIMARY KEY (test_id, batch_id),
  KEY idx_ttb_batch (batch_id),
  CONSTRAINT fk_ttb_test FOREIGN KEY (test_id) REFERENCES teacher_tests (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teacher_test_items (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  test_id           INT NOT NULL,
  pos               INT NOT NULL DEFAULT 0,
  pool_question_id  INT NULL,
  bank_question_id  INT NULL,
  question_id       INT NULL,
  UNIQUE KEY uq_tti_pool (test_id, pool_question_id),
  UNIQUE KEY uq_tti_bank (test_id, bank_question_id),
  KEY idx_tti_order (test_id, pos),
  CONSTRAINT fk_tti_test FOREIGN KEY (test_id) REFERENCES teacher_tests (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE quiz_attempts
  MODIFY mode ENUM('practice','mock','daily','group','teacher') NOT NULL DEFAULT 'practice',
  ADD COLUMN IF NOT EXISTS teacher_test_id INT NULL AFTER group_test_id,
  ADD COLUMN IF NOT EXISTS result_hidden TINYINT(1) NOT NULL DEFAULT 0,
  ADD INDEX IF NOT EXISTS idx_attempt_tt (teacher_test_id);

ALTER TABLE exam_patterns
  MODIFY mode ENUM('practice','mock','teacher') NOT NULL DEFAULT 'practice';

ALTER TABLE questions
  MODIFY source ENUM('manual','docx','ai','teacher') NULL;

ALTER TABLE questions_trash
  MODIFY source ENUM('manual','docx','ai','teacher') NULL;
