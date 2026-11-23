-- ------------------------------------------------------------------
--  079 — A key put right, papers marked again, and a window to challenge
--
--  Runs after 078, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/079_key_fixes.sql
--
--  Phase 14, release 1.54.0 (FULL_PLATFORM_PLAN.md 16.3, decisions F56–F59).
--  lib/Rescore.php is the only writer of attempt_rescores and of
--  attempt_answers.marked_key after a paper closed; lib/KeyChallenge.php is
--  the only reader and writer of key_challenges.
--
--  attempt_answers.marked_key
--    The key a paper's answer was marked with: "2", "1,3", "4.5|0.01" for a
--    number and its tolerance, "either:1,3" when either option was accepted
--    for that paper, "bonus" when everyone was given full marks. A result
--    shows this key, not today's; NULL for a written answer and for papers
--    closed before this migration (they show today's key, as before).
--  attempt_rescores
--    Every change a re-marking made to one answer: the old and new marks,
--    result and key, the decision, the reason, who and when. Never changed.
--  key_challenges
--    A student's challenge of one question's key on one paper, inside the
--    test's window (written text only, decision F59), and the staff's answer.
--    No name is stored here: the paper says whose it is, and staff who read
--    challenges are not shown it.
--  exam_patterns.challenge_hours, teacher_tests.challenge_hours
--    How long after a scheduled mock paper closes (a class test: after its
--    results are published) its keys may be challenged; 0 is no window.
-- ------------------------------------------------------------------

ALTER TABLE attempt_answers
  ADD COLUMN IF NOT EXISTS marked_key VARCHAR(60) NULL AFTER result;

CREATE TABLE IF NOT EXISTS attempt_rescores (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  attempt_id   INT          NOT NULL,
  question_id  INT          NOT NULL,
  old_marks    DECIMAL(6,2) NOT NULL,
  new_marks    DECIMAL(6,2) NOT NULL,
  old_result   VARCHAR(12)  NOT NULL,
  new_result   VARCHAR(12)  NOT NULL,
  old_key      VARCHAR(60)  NULL,
  new_key      VARCHAR(60)  NULL,
  decision     ENUM('key','either','bonus') NOT NULL,
  reason       VARCHAR(300) NOT NULL,
  staff_id     INT          NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,

  KEY idx_rs_attempt (attempt_id),
  KEY idx_rs_question (question_id, created_at),
  CONSTRAINT fk_rs_attempt FOREIGN KEY (attempt_id)
      REFERENCES quiz_attempts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS key_challenges (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  attempt_id      INT          NOT NULL,
  question_id     INT          NOT NULL,
  pattern_id      INT          NULL,
  teacher_test_id INT          NULL,
  reason          ENUM('key','two','question','other') NOT NULL,
  note            VARCHAR(500) NOT NULL,
  status          ENUM('open','accepted','rejected') NOT NULL DEFAULT 'open',
  reply           VARCHAR(500) NULL,
  decided_by      INT          NULL,
  decided_at      DATETIME     NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,

  UNIQUE KEY uq_kc_once (attempt_id, question_id),
  KEY idx_kc_open (status, question_id),
  KEY idx_kc_pattern (pattern_id, question_id),
  KEY idx_kc_test (teacher_test_id, question_id),
  CONSTRAINT fk_kc_attempt FOREIGN KEY (attempt_id)
      REFERENCES quiz_attempts(id) ON DELETE CASCADE,
  CONSTRAINT fk_kc_question FOREIGN KEY (question_id)
      REFERENCES questions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE exam_patterns
  ADD COLUMN IF NOT EXISTS challenge_hours SMALLINT UNSIGNED NOT NULL DEFAULT 0;

ALTER TABLE teacher_tests
  ADD COLUMN IF NOT EXISTS challenge_hours SMALLINT UNSIGNED NOT NULL DEFAULT 0;
