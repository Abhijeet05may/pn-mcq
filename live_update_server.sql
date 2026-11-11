-- Physics Navigator: live database update (migrations 004 to 009 + admin account)
-- Run once in phpMyAdmin > SQL with the database selected. Safe to run again.
-- Take an Export (backup) of the database first.

SET NAMES utf8mb4;

-- ---- 004 ----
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

INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES
  ('brand_short',         'PN'),
  ('brand_tagline',       ''),
  ('brand_logo',          ''),
  ('brand_favicon',       ''),
  ('contact_phone',       ''),
  ('contact_email',       ''),
  ('maintenance_mode',    '0'),
  ('maintenance_message', '');

-- ---- 005 ----
CREATE TABLE IF NOT EXISTS questions_trash LIKE questions;

ALTER TABLE questions_trash
  ADD COLUMN IF NOT EXISTS deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ADD COLUMN IF NOT EXISTS deleted_by VARCHAR(120) NULL;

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

  CONSTRAINT fk_report_question FOREIGN KEY (question_id)
      REFERENCES questions(id) ON DELETE CASCADE,
  CONSTRAINT fk_report_attempt FOREIGN KEY (attempt_id)
      REFERENCES quiz_attempts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE exam_patterns
  ADD COLUMN IF NOT EXISTS opens_at     DATETIME NULL,
  ADD COLUMN IF NOT EXISTS closes_at    DATETIME NULL,
  ADD COLUMN IF NOT EXISTS max_attempts INT NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS subjects (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(80) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_subject_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO subjects (id, name, sort_order) VALUES (1, 'Physics', 1);

ALTER TABLE chapters
  ADD COLUMN IF NOT EXISTS subject_id INT NOT NULL DEFAULT 1 AFTER category;

ALTER TABLE chapters
  ADD KEY IF NOT EXISTS idx_chapter_subject (subject_id);

ALTER TABLE chapters
  ADD CONSTRAINT fk_chapter_subject FOREIGN KEY IF NOT EXISTS (subject_id)
      REFERENCES subjects(id) ON DELETE RESTRICT;

ALTER TABLE exam_sections
  ADD COLUMN IF NOT EXISTS subject_id INT NULL AFTER question_type;

ALTER TABLE exam_sections
  ADD CONSTRAINT fk_section_subject FOREIGN KEY IF NOT EXISTS (subject_id)
      REFERENCES subjects(id) ON DELETE SET NULL;

-- ---- 006 ----
ALTER TABLE attempt_answers
  ADD COLUMN IF NOT EXISTS client_seq     INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS time_spent_sec INT UNSIGNED NOT NULL DEFAULT 0;

ALTER TABLE quiz_attempts
  ADD COLUMN IF NOT EXISTS tab_switches INT UNSIGNED NOT NULL DEFAULT 0;

-- ---- 007 ----
ALTER TABLE exam_patterns
  ADD COLUMN IF NOT EXISTS category VARCHAR(60) NULL AFTER mode;

-- ---- 008 ----
CREATE TABLE IF NOT EXISTS batches (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(80) NOT NULL,
  is_active  TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_batch_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

  CONSTRAINT fk_student_batch FOREIGN KEY (batch_id)
      REFERENCES batches(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE quiz_attempts
  ADD COLUMN IF NOT EXISTS student_id INT NULL AFTER id;

ALTER TABLE quiz_attempts
  ADD KEY IF NOT EXISTS idx_attempt_student (student_id, started_at);

ALTER TABLE quiz_attempts
  ADD CONSTRAINT fk_attempt_student FOREIGN KEY IF NOT EXISTS (student_id)
      REFERENCES students(id) ON DELETE SET NULL;

INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('student_login', 'optional');

-- ---- 009 ----
ALTER TABLE attempt_answers
  ADD COLUMN IF NOT EXISTS confidence ENUM('sure','unsure','guess') NULL;

ALTER TABLE students
  ADD COLUMN IF NOT EXISTS daily_goal INT UNSIGNED NOT NULL DEFAULT 20;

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

CREATE TABLE IF NOT EXISTS pattern_batches (
  pattern_id INT NOT NULL,
  batch_id   INT NOT NULL,
  due_at     DATETIME NULL,
  PRIMARY KEY (pattern_id, batch_id),
  KEY idx_pb_batch (batch_id),
  CONSTRAINT fk_pb_pattern FOREIGN KEY (pattern_id) REFERENCES exam_patterns(id) ON DELETE CASCADE,
  CONSTRAINT fk_pb_batch   FOREIGN KEY (batch_id)   REFERENCES batches(id)       ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS ai_usage (
  who           VARCHAR(40) NOT NULL,
  day           DATE NOT NULL,
  calls         INT UNSIGNED NOT NULL DEFAULT 0,
  input_tokens  INT UNSIGNED NOT NULL DEFAULT 0,
  output_tokens INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (who, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

-- ---- admin account sanjeev@pn.com (password 123456; change it after the first sign-in) ----
INSERT IGNORE INTO admin_users (username, password_hash, display_name, role, is_active)
VALUES ('sanjeev@pn.com', '$2y$10$ZNsCrOfICTqocdP2JX81r.DDXBDD6Ku8LyW7D6Kr.9WRwf36Ya4Kq', 'Sanjeev', 'admin', 1);
