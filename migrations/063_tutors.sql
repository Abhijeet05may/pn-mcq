-- ------------------------------------------------------------------
--  063 — Teacher users: teachers outside the institute who buy
--
--  Runs after 062, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--  Phase 9 of the ERP plan (decisions F13: they only buy the paper builder
--  and content, never run students here; F7: the same email may also be a
--  student's, with its own sign-in). lib/Tutor.php is the only reader and
--  writer of tutors. A teacher user is not a staff account (an institute
--  teacher is, migration 043) and never sees a student's data.
--
--  tutors
--    One teacher user: name, email (their sign-in, by a code sent to it),
--    mobile, the institute name and logo printed on their papers, a line
--    about them, active or blocked (with the super admin's note), the
--    Privacy Policy version they agreed to, and their last sign-in.
--  otp_codes.purpose and consents.context gain 'tutor'.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS tutors (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(120)  NOT NULL,
  email           VARCHAR(160)  NOT NULL,
  phone           VARCHAR(20)   NULL,
  institute_name  VARCHAR(160)  NULL,
  logo_path       VARCHAR(255)  NULL,
  about           VARCHAR(500)  NULL,
  status          ENUM('active','blocked') NOT NULL DEFAULT 'active',
  blocked_note    VARCHAR(500)  NULL,
  consent_version VARCHAR(20)   NULL,
  consent_at      DATETIME      NULL,
  last_login_at   DATETIME      NULL,
  last_login_ip   VARCHAR(45)   NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_tutor_email (email),
  KEY idx_tutor_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE otp_codes MODIFY purpose ENUM('guest','signup','login','reset','verify','staff','parent','tutor') NOT NULL;
ALTER TABLE consents MODIFY context ENUM('guest','signup','google','account','tutor') NOT NULL;
