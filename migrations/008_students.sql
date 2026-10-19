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
