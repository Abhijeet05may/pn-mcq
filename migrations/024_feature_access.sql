-- ------------------------------------------------------------------
--  024 — Which features each kind of student gets, set by the admin
--
--  Runs after 023, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/024_feature_access.sql
--
--  feature_access: one value per audience and feature, edited on
--  admin/access.php (and, for one student, on admin/student_edit.php).
--  Audiences: "guest", "user", "student", "plan:<id>" (paid plans, later),
--  "person:<student id>" (one student, with an optional end date). A
--  missing row means the default in lib/Access.php; value NULL means no
--  limit; for an on/off feature 1 is on and 0 off. Read only through
--  lib/Access.php.
--
--  student_sessions: the devices an account is signed in on, so a plan
--  can allow, say, two at once. Only a hash of the session id is kept.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS feature_access (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  audience    VARCHAR(40) NOT NULL,
  feature     VARCHAR(40) NOT NULL,
  value       INT         NULL,
  expires_at  DATETIME    NULL,
  updated_by  VARCHAR(120) NULL,
  updated_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_feature_access (audience, feature)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_sessions (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  student_id    INT          NOT NULL,
  session_hash  CHAR(64)     NOT NULL,
  device        VARCHAR(160) NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_student_session (session_hash),
  KEY idx_student_sessions (student_id, last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
