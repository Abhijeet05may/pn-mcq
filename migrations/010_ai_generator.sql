-- ------------------------------------------------------------------
--  010 — AI question generator, AI reviewer, review of the bank
--
--  Runs after 006–009; it needs ai_usage and the settings from 009.
--  On the live database run 006, 007, 008 and 009 first, in order.
--  Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/010_ai_generator.sql
--
--  The staging table is ai_gen_questions, not ai_questions: that name
--  already belongs to the students' AI practice questions (009).
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

-- One press of "Generate". The page then calls the step endpoint
-- until the run is done, so no single request runs for minutes, and a
-- closed tab leaves a run that can be resumed from where it stopped.
CREATE TABLE IF NOT EXISTS ai_generation_runs (
  id                   INT AUTO_INCREMENT PRIMARY KEY,
  chapter_id           INT NOT NULL,
  question_type        ENUM('single','multiple') NOT NULL DEFAULT 'single',
  difficulty           ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
  requested_count      INT NOT NULL,
  saved_count          INT NOT NULL DEFAULT 0,
  duplicate_count      INT NOT NULL DEFAULT 0,
  failed_count         INT NOT NULL DEFAULT 0,
  allow_figures        TINYINT(1) NOT NULL DEFAULT 1,
  extra_instruction    VARCHAR(500) NULL,
  gen_provider         VARCHAR(20) NULL,
  gen_model            VARCHAR(60) NULL,
  review_provider      VARCHAR(20) NULL,
  review_model         VARCHAR(60) NULL,
  -- Generator and reviewer are priced differently, so their tokens are
  -- kept apart for the cost shown on the runs list.
  input_tokens         INT NOT NULL DEFAULT 0,
  output_tokens        INT NOT NULL DEFAULT 0,
  review_input_tokens  INT NOT NULL DEFAULT 0,
  review_output_tokens INT NOT NULL DEFAULT 0,
  status               ENUM('running','done','failed','cancelled') NOT NULL DEFAULT 'running',
  error_message        TEXT NULL,
  created_by           INT NULL,
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at          DATETIME NULL,
  KEY idx_run_chapter (chapter_id),
  KEY idx_run_status (status, created_at),
  CONSTRAINT fk_run_chapter FOREIGN KEY (chapter_id) REFERENCES chapters(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every question the generator wrote, kept apart from `questions`: no
-- teacher has checked it. Rejected rows are kept on purpose, so the
-- generator is not allowed to write the same question again.
CREATE TABLE IF NOT EXISTS ai_gen_questions (
  id                          INT AUTO_INCREMENT PRIMARY KEY,
  run_id                      INT NULL,
  chapter_id                  INT NOT NULL,
  category                    VARCHAR(60) NOT NULL,
  question_type               ENUM('single','multiple') NOT NULL DEFAULT 'single',
  question                    TEXT NOT NULL,
  question_svg                MEDIUMTEXT NULL,
  option1                     TEXT NULL,
  option2                     TEXT NULL,
  option3                     TEXT NULL,
  option4                     TEXT NULL,
  correct_options             VARCHAR(30) NULL,
  difficulty                  ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
  solution                    TEXT NULL,
  solution_svg                MEDIUMTEXT NULL,
  has_latex                   TINYINT(1) NOT NULL DEFAULT 1,
  fingerprint                 CHAR(40) NULL,
  skeleton_fingerprint        CHAR(40) NULL,
  similar_question_id         INT NULL,
  similar_source              ENUM('questions','ai_gen_questions') NULL,
  similarity                  DECIMAL(5,2) NULL,
  -- Why the generator side wants a person to look ("figure removed").
  notes                       TEXT NULL,
  raw_json                    MEDIUMTEXT NULL,
  review_status               ENUM('pending','pass','fixed','problem','error') NOT NULL DEFAULT 'pending',
  review_answer               VARCHAR(30) NULL,
  review_agrees               TINYINT(1) NULL,
  review_issues               TEXT NULL,
  review_fixes                TEXT NULL,
  review_suggested_difficulty ENUM('easy','medium','hard') NULL,
  review_model                VARCHAR(60) NULL,
  status                      ENUM('draft','needs_attention','approved','rejected') NOT NULL DEFAULT 'draft',
  approved_question_id        INT NULL,
  auto_approved               TINYINT(1) NOT NULL DEFAULT 0,
  audited_at                  DATETIME NULL,
  audit_result                ENUM('ok','wrong') NULL,
  reviewed_by                 INT NULL,
  reviewed_at                 DATETIME NULL,
  created_at                  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at                  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_agq_chapter_status (chapter_id, status),
  KEY idx_agq_review (review_status),
  KEY idx_agq_skeleton (skeleton_fingerprint),
  KEY idx_agq_fp (fingerprint),
  KEY idx_agq_run (run_id),
  KEY idx_agq_audit (auto_approved, audited_at),
  CONSTRAINT fk_agq_chapter FOREIGN KEY (chapter_id) REFERENCES chapters(id),
  CONSTRAINT fk_agq_run FOREIGN KEY (run_id) REFERENCES ai_generation_runs(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The reviewer's opinion of a question already in the bank. Flags only:
-- nothing here ever changes the question itself.
CREATE TABLE IF NOT EXISTS ai_bank_reviews (
  id                  INT AUTO_INCREMENT PRIMARY KEY,
  question_id         INT NOT NULL,
  review_status       ENUM('pass','problem','error') NOT NULL,
  review_answer       VARCHAR(30) NULL,
  review_agrees       TINYINT(1) NULL,
  review_issues       TEXT NULL,
  suggested_fixes     TEXT NULL,
  review_model        VARCHAR(60) NULL,
  -- The question's updated_at when it was reviewed. A question edited
  -- since is reviewed again; one that is unchanged is skipped.
  question_updated_at DATETIME NULL,
  resolved            TINYINT(1) NOT NULL DEFAULT 0,
  resolved_by         INT NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_abr_question (question_id),
  KEY idx_abr_status (review_status, resolved),
  CONSTRAINT fk_abr_question FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The question text with every number replaced by #: two questions that
-- differ only in their numbers share it. `source` says where a row came
-- from; NULL for everything that was there before this migration.
ALTER TABLE questions
  ADD COLUMN IF NOT EXISTS skeleton_fingerprint CHAR(40) NULL,
  ADD COLUMN IF NOT EXISTS source ENUM('manual','docx','ai') NULL;

ALTER TABLE questions
  ADD KEY IF NOT EXISTS idx_q_skeleton (skeleton_fingerprint);

-- The recycle bin carries every column of questions (see 005).
ALTER TABLE questions_trash
  ADD COLUMN IF NOT EXISTS skeleton_fingerprint CHAR(40) NULL,
  ADD COLUMN IF NOT EXISTS source ENUM('manual','docx','ai') NULL;

-- Model names are only defaults; the super admin changes them in
-- super/ai.php. Prices are USD per million tokens and change often.
INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES
  ('aigen_enabled', '0'),
  ('aigen_provider', 'claude'),
  ('aigen_model', 'claude-haiku-4-5'),
  ('aireview_provider', 'gemini'),
  ('aireview_model', 'gemini-3.8-flash'),
  ('aigen_daily_limit', '200'),
  ('aigen_max_per_run', '50'),
  ('aigen_auto_approve', '0'),
  ('aigen_approved_active', '0'),
  ('aigen_audit_daily', '15'),
  ('aigen_similarity_reject', '80'),
  ('aigen_similarity_warn', '60'),
  ('aibank_daily_limit', '2000'),
  ('aibank_cost_per_question', '0.002'),
  ('aiprice_claude_in', '1.00'),
  ('aiprice_claude_out', '5.00'),
  ('aiprice_gemini_in', '0.75'),
  ('aiprice_gemini_out', '3.75'),
  ('aiprice_openai_in', '0.25'),
  ('aiprice_openai_out', '2.00');
