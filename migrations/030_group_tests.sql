-- ------------------------------------------------------------------
--  030 — Group tests
--
--  Runs after 029, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/030_group_tests.sql
--
--  group_tests: one paper sat together at a set time (lib/GroupTest.php).
--  A student makes one and shares its link with friends; staff make one
--  for chosen institute students and email them the link. Everyone gets
--  the same questions in their own order, and everyone's paper ends at
--  ends_at. "code" is the part of the link that names it. status "draft"
--  is a staff test not yet sent: nobody but staff can see it.
--
--  group_test_questions: the paper, picked when the test is made, so it
--  can be checked by staff and is the same for every member. Shown to no
--  student before starts_at.
--
--  group_test_members: who is in it. owner made it (a student), invited
--  was asked by staff, joined came through the link. attempt_id is their
--  paper once they start.
--
--  quiz_attempts.mode 'group' and group_test_id: a member's paper. It is
--  a test like any other for "tests a day".
--
--  feature_access "group_tests": how many group tests one may make a
--  day. Existing paid plans start with no limit, as the owner asked.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE quiz_attempts
  MODIFY mode ENUM('practice','mock','daily','group') NOT NULL DEFAULT 'practice',
  ADD COLUMN IF NOT EXISTS group_test_id INT NULL AFTER pattern_id,
  ADD INDEX IF NOT EXISTS idx_attempt_group (group_test_id);

CREATE TABLE IF NOT EXISTS group_tests (
  id                  INT AUTO_INCREMENT PRIMARY KEY,
  code                VARCHAR(16)  NOT NULL,
  title               VARCHAR(120) NOT NULL,
  made_by             ENUM('student','staff') NOT NULL,
  owner_student_id    INT          NULL,
  staff_id            INT          NULL,
  category            VARCHAR(60)  NOT NULL,
  pattern_id          INT          NOT NULL,
  chapter_ids         VARCHAR(400) NULL,
  level               ENUM('easy','medium','hard','mixed') NULL,
  question_count      INT          NOT NULL,
  starts_at           DATETIME     NOT NULL,
  duration_min        INT          NOT NULL,
  ends_at             DATETIME     NOT NULL,
  status              ENUM('draft','scheduled','cancelled') NOT NULL DEFAULT 'scheduled',
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_group_code (code),
  KEY idx_group_starts (status, starts_at),
  KEY idx_group_owner (owner_student_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS group_test_questions (
  group_test_id  INT NOT NULL,
  question_id    INT NOT NULL,
  section_id     INT NULL,
  q_order        INT NOT NULL DEFAULT 0,
  PRIMARY KEY (group_test_id, question_id),
  KEY idx_gtq_order (group_test_id, q_order),
  CONSTRAINT fk_gtq_group FOREIGN KEY (group_test_id) REFERENCES group_tests (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS group_test_members (
  group_test_id  INT NOT NULL,
  student_id     INT NOT NULL,
  role           ENUM('owner','invited','joined') NOT NULL,
  added_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  attempt_id     INT NULL,
  PRIMARY KEY (group_test_id, student_id),
  KEY idx_gtm_student (student_id),
  CONSTRAINT fk_gtm_group FOREIGN KEY (group_test_id) REFERENCES group_tests (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO feature_access (audience, feature, value, updated_by)
SELECT CONCAT('plan:', p.id), 'group_tests', NULL, 'migration 030'
  FROM plans p
 WHERE NOT EXISTS (SELECT 1 FROM feature_access f WHERE f.audience = CONCAT('plan:', p.id) AND f.feature = 'group_tests');
