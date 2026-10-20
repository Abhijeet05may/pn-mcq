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
