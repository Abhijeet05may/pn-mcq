-- ------------------------------------------------------------------
--  012 — Topics inside a chapter, and every question type for the
--        AI question generator
--
--  Runs after 010 and 011. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/012_topics_generator_types.sql
--
--  Topics are the generator's target only: a question in the bank does
--  not carry one. An AI draft remembers the topic it was written for.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

-- The topics a chapter is taught in, edited on the chapter's Topics page.
CREATE TABLE IF NOT EXISTS topics (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  chapter_id  INT          NOT NULL,
  name        VARCHAR(160) NOT NULL,
  sort_order  INT          NOT NULL DEFAULT 0,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_topic (chapter_id, name),
  CONSTRAINT fk_topic_chapter FOREIGN KEY (chapter_id) REFERENCES chapters(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A run may cover several chapters and topics, and mix levels and types.
-- chapter_id stays as the first chapter, so older pages keep working.
-- 'table' and 'mix' are choices for a run; a draft itself is single,
-- multiple, numerical or passage (a table question is single correct).
ALTER TABLE ai_generation_runs
  MODIFY question_type ENUM('single','multiple','numerical','passage','table','mix') NOT NULL DEFAULT 'single',
  MODIFY difficulty    ENUM('easy','medium','hard','mix') NOT NULL DEFAULT 'medium',
  ADD COLUMN IF NOT EXISTS chapter_ids VARCHAR(500)  NULL AFTER chapter_id,
  ADD COLUMN IF NOT EXISTS topic_ids   VARCHAR(1000) NULL AFTER chapter_ids,
  -- Generator calls that got an answer: what Mix takes turns by. The
  -- question counts cannot be used, since a passage adds three at once.
  ADD COLUMN IF NOT EXISTS gen_calls   INT NOT NULL DEFAULT 0 AFTER failed_count;

-- Numerical answers and passages on a draft. The questions of one
-- passage share passage_group (the id of the first of them) and each
-- carries the passage text, so any one of them can be read on its own.
ALTER TABLE ai_gen_questions
  MODIFY question_type ENUM('single','multiple','numerical','passage') NOT NULL DEFAULT 'single',
  ADD COLUMN IF NOT EXISTS topic_id            INT           NULL AFTER chapter_id,
  ADD COLUMN IF NOT EXISTS numerical_answer    DECIMAL(18,6) NULL AFTER correct_options,
  ADD COLUMN IF NOT EXISTS numerical_tolerance DECIMAL(18,6) NOT NULL DEFAULT 0 AFTER numerical_answer,
  ADD COLUMN IF NOT EXISTS passage_group       INT           NULL AFTER numerical_tolerance,
  ADD COLUMN IF NOT EXISTS passage             TEXT          NULL AFTER passage_group;

ALTER TABLE ai_gen_questions
  ADD KEY IF NOT EXISTS idx_agq_passage (passage_group),
  ADD KEY IF NOT EXISTS idx_agq_topic (topic_id);

ALTER TABLE ai_gen_questions
  ADD CONSTRAINT fk_agq_topic FOREIGN KEY IF NOT EXISTS (topic_id) REFERENCES topics(id) ON DELETE SET NULL;

-- The owner asked for the generator to run on Gemini for now. Claude and
-- OpenAI stay available; the super admin can switch back under AI helpers.
UPDATE app_settings SET setting_value = 'gemini-3.8-flash'
 WHERE setting_key = 'aigen_model' AND setting_value NOT LIKE 'gemini%';
UPDATE app_settings SET setting_value = 'gemini'
 WHERE setting_key = 'aigen_provider';
