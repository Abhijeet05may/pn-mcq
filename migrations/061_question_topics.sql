-- ------------------------------------------------------------------
--  061 — A topic on each question of the bank
--
--  Runs after 060, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/061_question_topics.sql
--
--  Phase 4 of the ERP plan. Topics (migration 012) were the generator's
--  only; a question of the bank now names one topic of its own chapter, so
--  results can say which topic is weak. NULL: no topic yet.
--  Question::save() writes it only when the form or import sends it, and
--  clears it when the chapter changes; Topic::delete() clears it.
--  questions_trash gets the column too (AGENTS.md: a column on questions is
--  a column on questions_trash).
-- ------------------------------------------------------------------

ALTER TABLE questions ADD COLUMN IF NOT EXISTS topic_id INT NULL AFTER chapter_id;
ALTER TABLE questions ADD INDEX IF NOT EXISTS idx_q_topic (topic_id);
ALTER TABLE questions_trash ADD COLUMN IF NOT EXISTS topic_id INT NULL AFTER chapter_id;
