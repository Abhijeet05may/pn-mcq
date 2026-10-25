-- ------------------------------------------------------------------
--  011 — AI fixer, and a revision history for every question
--
--  Runs after 006, 007, 008, 009 and 010, in that order.
--  Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/011_rich_content_ai_fixer.sql
--
--  Pictures and tables inside question and solution text need no new
--  column: they are markers inside the existing text ([[img:...]] and
--  [[table]]...[[/table]]), read by lib/RichText.php.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

-- One press of "Start" on the fixer page, run a few questions per request.
CREATE TABLE IF NOT EXISTS ai_fix_runs (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  mode          ENUM('errors_only','full') NOT NULL DEFAULT 'errors_only',
  chapter_ids   VARCHAR(500) NULL,
  total         INT NOT NULL DEFAULT 0,
  processed     INT NOT NULL DEFAULT 0,
  with_fixes    INT NOT NULL DEFAULT 0,
  provider      VARCHAR(20) NULL,
  model         VARCHAR(60) NULL,
  input_tokens  INT NOT NULL DEFAULT 0,
  output_tokens INT NOT NULL DEFAULT 0,
  status        ENUM('running','done','cancelled','failed') NOT NULL DEFAULT 'running',
  created_by    INT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at   DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What the AI found in one question and what it would change. original,
-- fixed and proposal are JSON of the fields concerned; the question
-- itself changes only when a fix is applied, after a revision is saved.
CREATE TABLE IF NOT EXISTS ai_fixes (
  id                  INT AUTO_INCREMENT PRIMARY KEY,
  run_id              INT NULL,
  question_id         INT NOT NULL,
  question_updated_at DATETIME NULL,
  issues              TEXT NULL,
  original            MEDIUMTEXT NOT NULL,
  fixed               MEDIUMTEXT NULL,
  proposal            MEDIUMTEXT NULL,
  fix_types           SET('latex','grammar','format','incomplete','ambiguous','answer_suspect') NULL,
  ai_answer           VARCHAR(30) NULL,
  answer_agrees       TINYINT(1) NULL,
  confidence          ENUM('high','medium','low') NULL,
  guard_notes         TEXT NULL,
  status              ENUM('pending','auto_applied','accepted','edited','rejected','reverted','stale') NOT NULL DEFAULT 'pending',
  -- For auto-applied fixes: a person has looked and agrees.
  verified            TINYINT(1) NOT NULL DEFAULT 0,
  -- The revision saved just before this fix was applied, for Revert.
  revision_id         INT NULL,
  reviewed_by         INT NULL,
  reviewed_at         DATETIME NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_fix_status (status),
  KEY idx_fix_question (question_id),
  KEY idx_fix_run (run_id),
  CONSTRAINT fk_fix_question FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A copy of a question taken just before any change to it, by a person
-- or by the AI, so every change can be undone.
CREATE TABLE IF NOT EXISTS question_revisions (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  question_id INT NOT NULL,
  snapshot    MEDIUMTEXT NOT NULL,
  reason      VARCHAR(60) NOT NULL,
  ai_fix_id   INT NULL,
  changed_by  INT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_rev_question (question_id, created_at),
  CONSTRAINT fk_rev_question FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES
  ('aifix_enabled', '0'),
  ('aifix_provider', 'gemini'),
  ('aifix_model', 'gemini-3.8-flash'),
  ('aifix_daily_limit', '1000'),
  ('aifix_auto_apply_safe', '0');
