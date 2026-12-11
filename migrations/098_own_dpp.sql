-- ------------------------------------------------------------------
--  098 — A student's own DPP, written with the AI
--
--  Runs after 097, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/098_own_dpp.sql
--
--  A student asks the AI for a DPP of a chapter (lib/OwnDpp.php). Its
--  questions are written and each one solved again by a second model;
--  the ones both agree on become the student's own private copies in
--  questions (source 'dpp', is_active 0, so Question::bankSql() leaves
--  them out of every bank page and no picker deals them), and the
--  student sits them at once as a paper of mode 'dpp'. Nothing the AI
--  writes for a student ever reaches the bank.
-- ------------------------------------------------------------------

ALTER TABLE quiz_attempts
    MODIFY mode ENUM('practice','mock','daily','group','teacher','dpp') NOT NULL DEFAULT 'practice';

ALTER TABLE questions
    MODIFY source ENUM('manual','docx','ai','teacher','mock','dpp') NULL DEFAULT NULL;

ALTER TABLE questions_trash
    MODIFY source ENUM('manual','docx','ai','teacher','mock','dpp') NULL DEFAULT NULL;
