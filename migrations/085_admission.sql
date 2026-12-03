-- ------------------------------------------------------------------
--  085 — Admission: the admin's admission desk and the public form
--
--  Runs after 084, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/085_admission.sql
--
--  Phase 15, release 1.64.0 (FULL_PLATFORM_PLAN.md section 17.2; owner,
--  1 Dec 2026): the admin admits a student at one desk (account, record,
--  photo, documents, parent, fee account and first payment in one press),
--  and may open a form for the public on their Control access page.
--  lib/Admission.php is the only reader and writer of both tables.
--
--  admission_applications
--    One filled-in public form, after its email was proved with a code.
--    Waiting until an admin admits it (student_id) or refuses it (a
--    reason, emailed). Personal data of people who are not students yet:
--    Retention deletes an application, with its files, six months after
--    its last change (Privacy::APPLICATION_MONTHS).
--  application_files
--    Its photo (required) and marksheet (optional), stored by our own
--    name in uploads/applications/ (deny-all). Admitting copies them to
--    the student's photo and documents.
--
--  The switch and the batches the form offers are settings
--  (admission_public, admission_batches); batches gain no column.
--  otp_codes.purpose and consents.context gain 'admission': the applicant
--  proves their email with a code, and their agreement is kept.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS admission_applications (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  ref             CHAR(8)       NOT NULL,
  status          ENUM('waiting','admitted','refused') NOT NULL DEFAULT 'waiting',
  batch_id        INT           NULL,
  branch_id       INT           NULL,
  name            VARCHAR(80)   NOT NULL,
  email           VARCHAR(160)  NOT NULL,
  phone           VARCHAR(15)   NULL,
  dob             DATE          NULL,
  gender          VARCHAR(12)   NULL,
  address         VARCHAR(300)  NULL,
  school          VARCHAR(160)  NULL,
  class_level     VARCHAR(40)   NULL,
  parent_name     VARCHAR(80)   NULL,
  parent_email    VARCHAR(160)  NULL,
  parent_phone    VARCHAR(15)   NULL,
  parent_relation VARCHAR(20)   NULL,
  consent_id      INT           NULL,
  ip_address      VARCHAR(45)   NULL,
  student_id      INT           NULL,
  decided_by      INT           NULL,
  decided_at      DATETIME      NULL,
  refuse_reason   VARCHAR(500)  NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_app_ref (ref),
  KEY idx_app_status (status, created_at),
  KEY idx_app_branch (branch_id),
  KEY idx_app_student (student_id),
  KEY idx_app_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS application_files (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  application_id  INT           NOT NULL,
  kind            ENUM('photo','marksheet') NOT NULL,
  file_path       VARCHAR(255)  NOT NULL,
  file_name       VARCHAR(160)  NOT NULL,
  file_ext        VARCHAR(8)    NOT NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_af_app (application_id),
  CONSTRAINT fk_af_app FOREIGN KEY (application_id) REFERENCES admission_applications (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE otp_codes
  MODIFY purpose ENUM('guest','signup','login','reset','verify','staff','parent','tutor','admission') NOT NULL;

ALTER TABLE consents
  MODIFY COLUMN context ENUM('guest','signup','google','account','tutor','parent','admission') NOT NULL;
