-- ------------------------------------------------------------------
--  080 — Strict mode on the test screen
--
--  Runs after 079, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/080_strict_mode.sql
--
--  Phase 14, release 1.55.0 (FULL_PLATFORM_PLAN.md 16.4, decision F60).
--
--  exam_patterns.strict_mode
--    The paper is sat in full screen: leaving it covers the paper until the
--    student returns, and is counted; right-click and copying are off.
--    Nothing is submitted for it (F60): a phone call or a notification
--    leaves full screen too, and an iPhone cannot enter it at all.
--  quiz_attempts.fullscreen_exits
--    How often the student left full screen, as the browser counted it,
--    for staff to read beside tab_switches. Marking never reads it.
-- ------------------------------------------------------------------

ALTER TABLE exam_patterns
  ADD COLUMN IF NOT EXISTS strict_mode TINYINT(1) NOT NULL DEFAULT 0;

ALTER TABLE quiz_attempts
  ADD COLUMN IF NOT EXISTS fullscreen_exits INT UNSIGNED NOT NULL DEFAULT 0 AFTER tab_switches;
