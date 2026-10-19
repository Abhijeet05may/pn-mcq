-- ------------------------------------------------------------------
--  006 — test engine: ordered saves, time per question, tab switches
--
--  Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/006_test_engine.sql
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

-- A phone on bad data keeps unsent answers and sends them when the
-- connection returns, so two saves for one question can arrive in the
-- wrong order. The browser numbers every change; the server keeps the
-- highest number it has seen and ignores anything older.
--
-- time_spent_sec is the browser's running total for the question.
-- It is a study aid on the result page, never an input to marking.
ALTER TABLE attempt_answers
  ADD COLUMN IF NOT EXISTS client_seq     INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS time_spent_sec INT UNSIGNED NOT NULL DEFAULT 0;

-- How often the student left the test screen. Shown to staff only, as
-- something to ask about, not as proof of anything.
ALTER TABLE quiz_attempts
  ADD COLUMN IF NOT EXISTS tab_switches INT UNSIGNED NOT NULL DEFAULT 0;
