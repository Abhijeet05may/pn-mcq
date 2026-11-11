-- Physics Navigator: update the live database from migration 003 to 009.
-- Run once in phpMyAdmin (SQL tab) with the database selected.
-- Every statement is safe to run again.


-- ================================================================
-- 004_superadmin.sql
-- ================================================================
-- ------------------------------------------------------------------
--  004 — super admin
--
--  A third role above admin. An admin reads results and sets marking;
--  the super admin also owns the things that can lock everybody out or
--  take the site down: other admins' passwords, maintenance mode, the
--  app's name and logo, error logs and backups.
--
--  The oldest active admin account becomes the super admin, once, and
--  only if there is not one already — so running this again changes
--  nothing, and an install is never left without one.
--
--      mysql -u root pn_quiz < migrations/004_superadmin.sql
-- ------------------------------------------------------------------

ALTER TABLE admin_users
  MODIFY role ENUM('editor','admin','superadmin') NOT NULL DEFAULT 'editor';

UPDATE admin_users a
  JOIN (SELECT MIN(id) AS id FROM admin_users
         WHERE role = 'admin' AND is_active = 1) first_admin
    ON first_admin.id = a.id
   SET a.role = 'superadmin'
 WHERE NOT EXISTS (
         SELECT 1 FROM (SELECT id FROM admin_users WHERE role = 'superadmin') existing
       );

-- Settings the super admin screens read. INSERT IGNORE keeps whatever
-- is already there.
INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES
  ('brand_short',         'PN'),
  ('brand_tagline',       ''),
  ('brand_logo',          ''),
  ('brand_favicon',       ''),
  ('contact_phone',       ''),
  ('contact_email',       ''),
  ('maintenance_mode',    '0'),
  ('maintenance_message', '');


-- ================================================================
-- 005_features.sql
-- ================================================================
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


-- ================================================================
-- 006_test_engine.sql
-- ================================================================
-- ------------------------------------------------------------------
--  006 — test engine: ordered saves, time per question, tab switches
--
--  Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/006_test_engine.sql
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

-- A phone on bad data keeps unsent answers and sends them when the
-- connection returns, so two saves for one question can arrive in the
-- wrong order. The browser numbers every change; the server keeps the
-- highest number it has seen and ignores anything older.
--
-- time_spent_sec is the browser's running total for the question.
-- It is a study aid on the result page, never an input to marking.
ALTER TABLE attempt_answers
  ADD COLUMN IF NOT EXISTS client_seq     INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS time_spent_sec INT UNSIGNED NOT NULL DEFAULT 0;

-- How often the student left the test screen. Shown to staff only, as
-- something to ask about, not as proof of anything.
ALTER TABLE quiz_attempts
  ADD COLUMN IF NOT EXISTS tab_switches INT UNSIGNED NOT NULL DEFAULT 0;


-- ================================================================
-- 007_pattern_category.sql
-- ================================================================
-- ------------------------------------------------------------------
--  007 — which exam type a mock paper belongs to
--
--  Safe to run again.
--
--      mysql -u root pn_quiz < migrations/007_pattern_category.sql
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

-- The mock list showed every paper under every exam type, so a JEE
-- Advanced paper also appeared under NEET. NULL keeps that behaviour
-- (the paper is offered under every exam type), which is what every
-- existing pattern gets until someone sets it.
ALTER TABLE exam_patterns
  ADD COLUMN IF NOT EXISTS category VARCHAR(60) NULL AFTER mode;


-- ================================================================
-- 008_students.sql
-- ================================================================
-- ------------------------------------------------------------------
--  008 — student accounts and batches
--
--  Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/008_students.sql
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

-- A class group: "JEE 2027 Morning", "NEET Dropper". Used to file and
-- filter students; nothing about marking depends on it.
CREATE TABLE IF NOT EXISTS batches (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(80) NOT NULL,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_batch_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Accounts are made by staff (one at a time or from a CSV); there is
-- no self sign-up until phone verification exists. The roll number is
-- what the student types to sign in.
CREATE TABLE IF NOT EXISTS students (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  roll_no       VARCHAR(30)  NOT NULL,
  name          VARCHAR(120) NOT NULL,
  phone         VARCHAR(30)  NULL,
  email         VARCHAR(160) NULL,
  password_hash VARCHAR(255) NOT NULL,
  batch_id      INT NULL,
  is_active     TINYINT(1) NOT NULL DEFAULT 1,
  last_login_at DATETIME NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  UNIQUE KEY uq_student_roll (roll_no),
  KEY idx_student_batch (batch_id),
  KEY idx_student_name (name),

  -- Deleting a batch leaves its students unfiled, not deleted.
  CONSTRAINT fk_student_batch FOREIGN KEY (batch_id)
      REFERENCES batches(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which account sat the paper. NULL for a guest sitting (name and
-- phone typed in), which is how every attempt before this was made.
-- Name, phone and email stay copied onto the attempt as before, so a
-- deleted account does not take its results' names with it.
ALTER TABLE quiz_attempts
  ADD COLUMN IF NOT EXISTS student_id INT NULL AFTER id;

ALTER TABLE quiz_attempts
  ADD KEY IF NOT EXISTS idx_attempt_student (student_id, started_at);

ALTER TABLE quiz_attempts
  ADD CONSTRAINT fk_attempt_student FOREIGN KEY IF NOT EXISTS (student_id)
      REFERENCES students(id) ON DELETE SET NULL;

-- off:      no sign-in; name and phone as before
-- optional: guests as before, or sign in with a roll number
-- required: sign-in only
INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('student_login', 'optional');


-- ================================================================
-- 009_study_tools.sql
-- ================================================================
-- ------------------------------------------------------------------
--  009 — study tools: notebook, bookmarks, confidence, goals, batch
--        assignments, announcements, doubts, and the AI helpers
--
--  Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/009_study_tools.sql
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

-- How sure the student was when answering. Never read by marking; it
-- is what lets the result page tell a guess from a misunderstanding.
ALTER TABLE attempt_answers
  ADD COLUMN IF NOT EXISTS confidence ENUM('sure','unsure','guess') NULL;

-- Questions a day the student aims for. Shown on the dashboard.
ALTER TABLE students
  ADD COLUMN IF NOT EXISTS daily_goal INT UNSIGNED NOT NULL DEFAULT 20;

-- One row per student per question they have touched in the notebook:
-- bookmarked, or ticked off as understood. Mistakes themselves are not
-- copied here; they are read from the marked attempts.
CREATE TABLE IF NOT EXISTS student_questions (
  student_id    INT NOT NULL,
  question_id   INT NOT NULL,
  bookmarked    TINYINT(1) NOT NULL DEFAULT 0,
  understood_at DATETIME NULL,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (student_id, question_id),
  KEY idx_sq_question (question_id),
  CONSTRAINT fk_sq_student  FOREIGN KEY (student_id)  REFERENCES students(id)  ON DELETE CASCADE,
  CONSTRAINT fk_sq_question FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A test set for a batch, with an optional due date. A pattern with
-- any rows here is open only to those batches (Pattern::closedReason).
CREATE TABLE IF NOT EXISTS pattern_batches (
  pattern_id INT NOT NULL,
  batch_id   INT NOT NULL,
  due_at     DATETIME NULL,
  PRIMARY KEY (pattern_id, batch_id),
  KEY idx_pb_batch (batch_id),
  CONSTRAINT fk_pb_pattern FOREIGN KEY (pattern_id) REFERENCES exam_patterns(id) ON DELETE CASCADE,
  CONSTRAINT fk_pb_batch   FOREIGN KEY (batch_id)   REFERENCES batches(id)       ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Notices on the student dashboard. batch_id NULL means everyone; a
-- notice for a batch that is deleted goes with it rather than turning
-- into a notice for everyone.
CREATE TABLE IF NOT EXISTS announcements (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  title      VARCHAR(150) NOT NULL,
  body       TEXT NULL,
  batch_id   INT NULL,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  expires_at DATETIME NULL,
  created_by VARCHAR(120) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ann_active (is_active, created_at),
  CONSTRAINT fk_ann_batch FOREIGN KEY (batch_id) REFERENCES batches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A student's question about a question, answered by staff in admin/
-- (it names the student, so never in qbank/). ai_reply is the AI's
-- first answer, when the AI helpers are on.
CREATE TABLE IF NOT EXISTS doubts (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  student_id  INT NOT NULL,
  question_id INT NOT NULL,
  attempt_id  INT NULL,
  body        TEXT NOT NULL,
  ai_reply    TEXT NULL,
  reply       TEXT NULL,
  status      ENUM('open','answered','closed') NOT NULL DEFAULT 'open',
  replied_by  VARCHAR(120) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  replied_at  DATETIME NULL,
  KEY idx_doubt_status (status, created_at),
  KEY idx_doubt_student (student_id, created_at),
  CONSTRAINT fk_doubt_student  FOREIGN KEY (student_id)  REFERENCES students(id)      ON DELETE CASCADE,
  CONSTRAINT fk_doubt_question FOREIGN KEY (question_id) REFERENCES questions(id)     ON DELETE CASCADE,
  CONSTRAINT fk_doubt_attempt  FOREIGN KEY (attempt_id)  REFERENCES quiz_attempts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- AI answers are kept and reused: the second student who asks why
-- option (b) is wrong on question 812 reads the first one's answer,
-- and the institute pays once.
CREATE TABLE IF NOT EXISTS ai_cache (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  kind        VARCHAR(30) NOT NULL,
  cache_key   CHAR(64) NOT NULL,
  question_id INT NULL,
  content     MEDIUMTEXT NOT NULL,
  model       VARCHAR(60) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ai_cache (kind, cache_key),
  KEY idx_ai_cache_q (question_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Calls made, per person per day, for the daily limit and the bill.
-- who is 'student:<id>' or 'staff:<id>'; no names are stored.
CREATE TABLE IF NOT EXISTS ai_usage (
  who           VARCHAR(40) NOT NULL,
  day           DATE NOT NULL,
  calls         INT UNSIGNED NOT NULL DEFAULT 0,
  input_tokens  INT UNSIGNED NOT NULL DEFAULT 0,
  output_tokens INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (who, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A practice question the AI wrote for one student, modelled on one
-- they got wrong. Kept apart from the question bank on purpose: no
-- teacher has checked it, so it never enters a paper or a score.
CREATE TABLE IF NOT EXISTS ai_questions (
  id                 INT AUTO_INCREMENT PRIMARY KEY,
  source_question_id INT NOT NULL,
  student_id         INT NOT NULL,
  payload            MEDIUMTEXT NOT NULL,
  chosen             TINYINT NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_aiq_student (student_id, created_at),
  CONSTRAINT fk_aiq_question FOREIGN KEY (source_question_id) REFERENCES questions(id) ON DELETE CASCADE,
  CONSTRAINT fk_aiq_student  FOREIGN KEY (student_id)         REFERENCES students(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES
  ('leaderboard_enabled', '1'),
  ('ai_enabled', '0'),
  ('ai_model_fast', 'claude-haiku-5-5'),
  ('ai_model_smart', 'claude-sonnet-5-5'),
  ('ai_daily_limit', '20');

