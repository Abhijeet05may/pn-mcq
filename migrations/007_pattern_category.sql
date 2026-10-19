-- ------------------------------------------------------------------
--  007 — which exam type a mock paper belongs to
--
--  Safe to run again.
--
--      mysql -u root pn_quiz < migrations/007_pattern_category.sql
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

-- The mock list showed every paper under every exam type, so a JEE
-- Advanced paper also appeared under NEET. NULL keeps that behaviour
-- (the paper is offered under every exam type), which is what every
-- existing pattern gets until someone sets it.
ALTER TABLE exam_patterns
  ADD COLUMN IF NOT EXISTS category VARCHAR(60) NULL AFTER mode;
