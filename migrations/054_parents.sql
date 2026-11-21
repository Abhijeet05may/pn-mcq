-- ------------------------------------------------------------------
--  054 — Parents and guardians
--
--  Runs after 053, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/054_parents.sql
--
--  Phase 5 of the ERP plan. lib/Guardian.php is the only reader and
--  writer of parents and parent_students ("Parent" is a word PHP keeps
--  for itself, hence the class name).
--
--  parents
--    A parent's or guardian's own account, made by the institute's staff
--    for a student. They sign in with a code sent to their email (no
--    password to forget; SMS waits for a provider, decision F16). Removed
--    when it has no child left.
--  parent_students
--    Which students a parent sees: one parent, several children (brothers
--    and sisters), and a child may have two parents.
--  otp_codes.purpose 'parent'
--    The parent's sign-in code.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS parents (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  name           VARCHAR(80)   NOT NULL,
  email          VARCHAR(160)  NOT NULL,
  phone          VARCHAR(15)   NULL,
  is_active      TINYINT(1)    NOT NULL DEFAULT 1,
  created_by     INT           NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at  DATETIME      NULL,
  UNIQUE KEY uq_parent_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS parent_students (
  parent_id   INT NOT NULL,
  student_id  INT NOT NULL,
  relation    ENUM('mother','father','guardian') NOT NULL DEFAULT 'guardian',
  added_by    INT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (parent_id, student_id),
  KEY idx_ps_student (student_id),
  CONSTRAINT fk_ps_parent FOREIGN KEY (parent_id) REFERENCES parents (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE otp_codes
  MODIFY purpose ENUM('guest','signup','login','reset','verify','staff','parent') NOT NULL;
