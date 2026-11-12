-- ------------------------------------------------------------------
--  018 — Consent records, sign-in records, account deletion (DPDP Act)
--
--  Runs after 017, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/018_consent_privacy.sql
--
--  consents is the proof of each agreement to the Privacy Policy and
--  Terms (lib/Consent.php): who, which version of the notice, on what
--  basis of age (18 or over, or a parent or guardian agreeing, with
--  their contact), from which IP, and when it was withdrawn. A withdrawn
--  or erased person's row keeps the fact and the date, not their name.
--
--  students gains the version of the notice the account last agreed to
--  (an older one sends the student to agree again) and when the student
--  deleted it. quiz_attempts gains the consent a guest gave for that
--  sitting. student_logins keeps each sign-in's IP and device for the
--  security the Terms describe, for Privacy::LOGIN_RECORD_DAYS.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS consents (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  student_id       INT          NULL,
  name             VARCHAR(120) NULL,
  email            VARCHAR(160) NULL,
  phone            VARCHAR(30)  NULL,
  context          ENUM('guest','signup','google','account') NOT NULL,
  version          VARCHAR(20)  NOT NULL,
  age_basis        ENUM('adult','guardian') NOT NULL,
  guardian_contact VARCHAR(160) NULL,
  ip_address       VARCHAR(45)  NOT NULL,
  user_agent       VARCHAR(255) NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  withdrawn_at     DATETIME     NULL,
  PRIMARY KEY (id),
  KEY idx_consents_student (student_id),
  KEY idx_consents_email (email),
  KEY idx_consents_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_logins (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  student_id  INT          NOT NULL,
  method      ENUM('password','code','google') NOT NULL,
  ip_address  VARCHAR(45)  NOT NULL,
  user_agent  VARCHAR(255) NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_logins_student (student_id, created_at),
  KEY idx_logins_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE students
  ADD COLUMN IF NOT EXISTS consent_version VARCHAR(20) NULL AFTER signup_source,
  ADD COLUMN IF NOT EXISTS consent_at DATETIME NULL AFTER consent_version,
  ADD COLUMN IF NOT EXISTS deleted_at DATETIME NULL AFTER consent_at;

ALTER TABLE quiz_attempts
  ADD COLUMN IF NOT EXISTS consent_id INT UNSIGNED NULL AFTER phone_verified;
