-- ------------------------------------------------------------------
--  096 — Saved AI answers given again, and reported
--
--  Runs after 095, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/096_ai_cache_reuse.sql
--
--  ai_cache keeps an answer the AI helpers wrote, so the next student
--  who asks the same thing gets it without a model call (migration 009).
--  These columns say how often each one was given again and when
--  (hits, last_used_at), what the first answer cost in tokens
--  (tokens_in, tokens_out: what each reuse saved), how many students
--  said it looks wrong (flags, flagged_at), and, for "Explain with AI",
--  which answer and language it was written for (given, lang), so staff
--  can read them in the question bank. Read and written only through
--  lib/Ai.php. No student is named in any of them.
-- ------------------------------------------------------------------

ALTER TABLE ai_cache
    ADD COLUMN IF NOT EXISTS hits INT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS last_used_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS tokens_in INT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS tokens_out INT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS flags TINYINT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS flagged_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS given VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS lang VARCHAR(16) NULL;
