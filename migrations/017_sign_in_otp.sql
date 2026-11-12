-- ------------------------------------------------------------------
--  017 — One-time codes, self sign-up and Sign in with Google
--
--  Runs after 016, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/017_sign_in_otp.sql
--
--  otp_codes holds a hash of each code sent (never the code), what it
--  was for and how many wrong tries it has had; lib/Otp.php is the only
--  reader and writer. A used or expired row is kept a day for the
--  sending limits, then removed by Otp itself.
--
--  students gains when its email and phone were proved, the Google
--  account joined to it (google_sub: Google's own id for the person,
--  which stays the same if their email changes), and how the account
--  was made. quiz_attempts records whether a guest's email or phone was
--  proved by a code or by Google, so a limit counted by phone or email
--  can trust it.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS otp_codes (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  channel     ENUM('email','phone') NOT NULL,
  target      VARCHAR(160) NOT NULL,
  purpose     ENUM('guest','signup','login','reset','verify') NOT NULL,
  code_hash   CHAR(64)     NOT NULL,
  tries       TINYINT UNSIGNED NOT NULL DEFAULT 0,
  expires_at  DATETIME     NOT NULL,
  used_at     DATETIME     NULL,
  ip_address  VARCHAR(45)  NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_otp_target (channel, target, purpose, created_at),
  KEY idx_otp_ip (ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE students
  ADD COLUMN IF NOT EXISTS email_verified_at DATETIME NULL AFTER email,
  ADD COLUMN IF NOT EXISTS phone_verified_at DATETIME NULL AFTER email_verified_at,
  ADD COLUMN IF NOT EXISTS google_sub VARCHAR(64) NULL AFTER phone_verified_at,
  ADD COLUMN IF NOT EXISTS signup_source ENUM('staff','self','google') NOT NULL DEFAULT 'staff' AFTER google_sub,
  ADD UNIQUE KEY IF NOT EXISTS uq_students_google (google_sub),
  ADD KEY IF NOT EXISTS idx_students_email (email);

ALTER TABLE quiz_attempts
  ADD COLUMN IF NOT EXISTS email_verified TINYINT(1) NOT NULL DEFAULT 0 AFTER email,
  ADD COLUMN IF NOT EXISTS phone_verified TINYINT(1) NOT NULL DEFAULT 0 AFTER email_verified;
