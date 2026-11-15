-- ------------------------------------------------------------------
--  035 — Time for each section
--
--  Runs after 034, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/035_section_time.sql
--
--  Some exams give each section its own time (IBPS PO prelims: 20
--  minutes each for English, Quant and Reasoning). A pattern whose every
--  section has time_limit_min is sat section by section, in the pattern's
--  order: when a section's time is up the next one opens and the last is
--  closed for good. exam_patterns.section_early_next lets a student end a
--  section early and move on; otherwise each section runs its full time.
--
--  attempt_sections is each paper's own clock per section, written when
--  the paper starts (lib/SectionClock.php, the only reader and writer).
--  The server keeps it, as it keeps the paper's deadline: a section ends
--  at its deadline whether or not the phone is awake, and the next one
--  starts at that moment. quiz_attempts.deadline_at stays the end of the
--  whole paper, so everything that reads it works unchanged.
--
--  A pattern with no section times, a practice paper of another length,
--  and a group test keep one clock for the paper, as before.
-- ------------------------------------------------------------------

ALTER TABLE exam_sections
  ADD COLUMN IF NOT EXISTS time_limit_min INT NULL AFTER question_count;

ALTER TABLE exam_patterns
  ADD COLUMN IF NOT EXISTS section_early_next TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS attempt_sections (
  attempt_id   INT      NOT NULL,
  section_id   INT      NOT NULL,
  position     INT      NOT NULL,
  seconds      INT      NOT NULL,
  started_at   DATETIME NULL,
  deadline_at  DATETIME NULL,
  closed_at    DATETIME NULL,
  PRIMARY KEY (attempt_id, section_id),
  KEY idx_attempt_section_pos (attempt_id, position),
  CONSTRAINT fk_attempt_section_attempt FOREIGN KEY (attempt_id) REFERENCES quiz_attempts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
