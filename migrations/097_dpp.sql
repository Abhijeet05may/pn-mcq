-- ------------------------------------------------------------------
--  097 — DPP from teachers, written with the AI
--
--  Runs after 096, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/097_dpp.sql
--
--  A teacher's DPP (daily practice problems) is a class test of kind
--  'dpp' (teacher_tests.kind): the same paper, batches, chosen students
--  and marking, but its result shows the moment a student hands it in,
--  a time limit is optional, and it is never on a report card.
--
--  The AI writes its questions from what the teacher explains or the
--  notes they give (text, or pictures of the pages); a second model
--  solves each without the key. They wait in dpp_drafts and
--  dpp_draft_items until the teacher has read, changed and kept them;
--  only then do they go to the teacher's own pool (teacher_questions,
--  source 'ai'), never the bank. Read and written only through
--  lib/Dpp.php (drafts) and lib/TeacherTest.php (tests and the pool).
-- ------------------------------------------------------------------

ALTER TABLE teacher_tests
    ADD COLUMN IF NOT EXISTS kind ENUM('test','dpp') NOT NULL DEFAULT 'test' AFTER teacher_id;

ALTER TABLE teacher_questions
    ADD COLUMN IF NOT EXISTS source ENUM('teacher','ai') NOT NULL DEFAULT 'teacher' AFTER difficulty;

CREATE TABLE IF NOT EXISTS dpp_drafts (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  teacher_id     INT            NOT NULL,
  chapter_id     INT            NOT NULL,
  topic_id       INT            NULL,
  level          ENUM('easy','medium','hard','mix') NOT NULL DEFAULT 'mix',
  want_count     TINYINT UNSIGNED NOT NULL,
  types          VARCHAR(40)    NOT NULL,
  batch_ids      VARCHAR(255)   NULL,
  notes          MEDIUMTEXT     NULL,
  pictures       TEXT           NULL,
  stage          VARCHAR(40)    NULL,
  status         ENUM('writing','ready','used') NOT NULL DEFAULT 'writing',
  test_id        INT            NULL,
  calls          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  error_message  VARCHAR(255)   NULL,
  input_tokens   INT UNSIGNED   NOT NULL DEFAULT 0,
  output_tokens  INT UNSIGNED   NOT NULL DEFAULT 0,
  created_at     DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_dd_teacher (teacher_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dpp_draft_items (
  id                   INT AUTO_INCREMENT PRIMARY KEY,
  draft_id             INT            NOT NULL,
  pos                  SMALLINT UNSIGNED NOT NULL,
  question_type        ENUM('single','multiple','numerical') NOT NULL,
  question             TEXT           NOT NULL,
  option1              TEXT           NULL,
  option2              TEXT           NULL,
  option3              TEXT           NULL,
  option4              TEXT           NULL,
  correct_options      VARCHAR(30)    NULL,
  numerical_answer     DECIMAL(18,6)  NULL,
  numerical_tolerance  DECIMAL(18,6)  NOT NULL DEFAULT 0,
  solution             TEXT           NULL,
  difficulty           ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
  review_status        ENUM('waiting','agree','check','error') NOT NULL DEFAULT 'waiting',
  review_answer        VARCHAR(40)    NULL,
  review_note          VARCHAR(600)   NULL,
  edited               TINYINT(1)     NOT NULL DEFAULT 0,
  created_at           DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ddi_draft (draft_id, pos),
  CONSTRAINT fk_ddi_draft FOREIGN KEY (draft_id) REFERENCES dpp_drafts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
