-- ------------------------------------------------------------------
--  005 — recycle bin, question reports, scheduled tests, subjects
--
--  Four additions, one file, because they were built together. Every
--  statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/005_features.sql
-- ------------------------------------------------------------------

SET NAMES utf8mb4;


-- ==================================================================
--  Recycle bin
-- ==================================================================

-- A deleted question is moved here, row and all, instead of being
-- destroyed. A second table rather than a "deleted" flag on purpose:
-- with a flag, every query that reads questions has to remember to
-- skip the flagged ones, and the day one forgets, a deleted question
-- turns up in a student's paper. Here nothing has to remember.
--
-- LIKE copies the columns and indexes but not the foreign keys, which
-- is what is wanted: a chapter may be gone by the time a question is
-- restored, and the restore checks for that itself.
--
-- If `questions` ever gains a column, add it here too. Moving rows
-- between the two uses the columns they have in common, so a missed
-- one is lost on restore rather than raising an error.
CREATE TABLE IF NOT EXISTS questions_trash LIKE questions;

ALTER TABLE questions_trash
  ADD COLUMN IF NOT EXISTS deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ADD COLUMN IF NOT EXISTS deleted_by VARCHAR(120) NULL;


-- ==================================================================
--  "There is a mistake in this question"
-- ==================================================================

-- Raised by a student from the result page, read by whoever looks
-- after the question bank. No name or phone number is stored here:
-- the people who fix questions are exactly the people who must not
-- see who sat the paper. attempt_id is kept so one student cannot
-- report the same question twice, and is never shown.
CREATE TABLE IF NOT EXISTS question_reports (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  question_id INT NOT NULL,
  attempt_id  INT NULL,
  reason      ENUM('answer','question','figure','options','other') NOT NULL DEFAULT 'other',
  note        VARCHAR(300) NULL,
  status      ENUM('open','resolved','dismissed') NOT NULL DEFAULT 'open',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  closed_at   DATETIME NULL,
  closed_by   VARCHAR(120) NULL,

  UNIQUE KEY uq_report_once (attempt_id, question_id),
  KEY idx_report_status (status, created_at),
  KEY idx_report_question (question_id),

  -- A question that is deleted takes its reports with it.
  CONSTRAINT fk_report_question FOREIGN KEY (question_id)
      REFERENCES questions(id) ON DELETE CASCADE,
  CONSTRAINT fk_report_attempt FOREIGN KEY (attempt_id)
      REFERENCES quiz_attempts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ==================================================================
--  Scheduled tests
-- ==================================================================

-- All three are optional. NULL / 0 means "always open, any number of
-- times", which is how every pattern behaved before.
--
-- There is no student login, so "one attempt each" can only be
-- counted by phone number. A pattern with a limit therefore asks for
-- one.
ALTER TABLE exam_patterns
  ADD COLUMN IF NOT EXISTS opens_at     DATETIME NULL,
  ADD COLUMN IF NOT EXISTS closes_at    DATETIME NULL,
  ADD COLUMN IF NOT EXISTS max_attempts INT NOT NULL DEFAULT 0;


-- ==================================================================
--  Subjects
-- ==================================================================

-- Everything was Physics. A chapter now belongs to a subject, and a
-- section of a paper may be tied to one, so a NEET paper can have a
-- Physics section and a Chemistry section drawing from the right
-- chapters. Subjects are added by the super admin only.
CREATE TABLE IF NOT EXISTS subjects (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(80) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_subject_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physics is subject 1, and every existing chapter is Physics.
INSERT IGNORE INTO subjects (id, name, sort_order) VALUES (1, 'Physics', 1);

ALTER TABLE chapters
  ADD COLUMN IF NOT EXISTS subject_id INT NOT NULL DEFAULT 1 AFTER category;

ALTER TABLE chapters
  ADD KEY IF NOT EXISTS idx_chapter_subject (subject_id);

-- RESTRICT: a subject that still holds chapters cannot be removed.
ALTER TABLE chapters
  ADD CONSTRAINT fk_chapter_subject FOREIGN KEY IF NOT EXISTS (subject_id)
      REFERENCES subjects(id) ON DELETE RESTRICT;

-- NULL means the section draws from any subject, as before.
ALTER TABLE exam_sections
  ADD COLUMN IF NOT EXISTS subject_id INT NULL AFTER question_type;

ALTER TABLE exam_sections
  ADD CONSTRAINT fk_section_subject FOREIGN KEY IF NOT EXISTS (subject_id)
      REFERENCES subjects(id) ON DELETE SET NULL;
