-- ------------------------------------------------------------------
--  078 — What students' answers say about each question
--
--  Runs after 077, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/078_question_stats.sql
--
--  Phase 14, release 1.53.0 (FULL_PLATFORM_PLAN.md 16.2, decision F55).
--  lib/ItemStats.php is the only reader and writer of question_stats. It is
--  worked out again each night from the closed papers (cron/backup.php), or
--  on a staff member's press; nothing else writes it, and marking never
--  reads it.
--
--  question_stats
--    One row per question that has been sat: how many sat it (a student's
--    first paper with it only), answered it, got it right, partly right or
--    wrong, the time spent, how often each answer was picked, how much
--    better the strongest students did on it than the weakest
--    (discrimination), and the two signals staff act on: the strongest
--    students mostly picking another answer than the key (key_doubt), and
--    the level the results suggest (level_hint). Counts only, never a name.
--
--  attempt_answers gains an index on question_id, so the figures are read
--  a few hundred questions at a time.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS question_stats (
  question_id     INT          NOT NULL PRIMARY KEY,
  sitters         INT UNSIGNED NOT NULL DEFAULT 0,
  answered        INT UNSIGNED NOT NULL DEFAULT 0,
  correct         INT UNSIGNED NOT NULL DEFAULT 0,
  partial         INT UNSIGNED NOT NULL DEFAULT 0,
  wrong           INT UNSIGNED NOT NULL DEFAULT 0,
  avg_time_sec    INT UNSIGNED NULL,
  -- {"1": 12, "3": 40} for options; {"4.5": 9} for the commonest numbers.
  picks           TEXT         NULL,
  -- What the strongest students picked most, and their share of it.
  top_pick        VARCHAR(60)  NULL,
  top_share       DECIMAL(5,2) NULL,
  -- Right share of the top 27% minus that of the bottom 27%, -1 to 1.
  discrimination  DECIMAL(4,2) NULL,
  key_doubt       TINYINT(1)   NOT NULL DEFAULT 0,
  level_hint      ENUM('easy','medium','hard') NULL,
  updated_at      DATETIME     NOT NULL,

  KEY idx_qs_doubt (key_doubt),
  CONSTRAINT fk_qs_question FOREIGN KEY (question_id)
      REFERENCES questions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE attempt_answers
  ADD INDEX IF NOT EXISTS idx_ans_question (question_id);
