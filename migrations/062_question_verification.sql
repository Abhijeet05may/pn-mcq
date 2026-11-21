-- ------------------------------------------------------------------
--  062 — Checking questions: one person writes, another verifies
--
--  Runs after 061, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/062_question_verification.sql
--
--  Phase 4 of the ERP plan (maker-checker). Question::save() and the other
--  writers of a question's content record who last changed it (edited_by)
--  and take a verification off when the content changes; Question::verify()
--  and sendBack() are the only writers of the rest. A person never verifies
--  a question they changed last. With the setting verified_only on (off by
--  default) students' papers draw only verified questions.
--
--  edited_by     who last changed what a student sees (NULL: before 062,
--                or a change made by no one signed in)
--  verified_at   when it was checked and passed; NULL: not verified
--  verified_by   who checked it
--  verify_note   why it was sent back, until the next change
--  questions_trash gets the columns too.
-- ------------------------------------------------------------------

ALTER TABLE questions ADD COLUMN IF NOT EXISTS edited_by INT NULL;
ALTER TABLE questions ADD COLUMN IF NOT EXISTS verified_at DATETIME NULL;
ALTER TABLE questions ADD COLUMN IF NOT EXISTS verified_by INT NULL;
ALTER TABLE questions ADD COLUMN IF NOT EXISTS verify_note VARCHAR(500) NULL;
ALTER TABLE questions ADD INDEX IF NOT EXISTS idx_q_verified (verified_at);
ALTER TABLE questions_trash ADD COLUMN IF NOT EXISTS edited_by INT NULL;
ALTER TABLE questions_trash ADD COLUMN IF NOT EXISTS verified_at DATETIME NULL;
ALTER TABLE questions_trash ADD COLUMN IF NOT EXISTS verified_by INT NULL;
ALTER TABLE questions_trash ADD COLUMN IF NOT EXISTS verify_note VARCHAR(500) NULL;
