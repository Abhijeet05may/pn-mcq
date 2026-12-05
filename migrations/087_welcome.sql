-- ------------------------------------------------------------------
--  087 — A welcome on the first visit to the dashboard
--
--  Runs after 086, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/087_welcome.sql
--
--  Owner's request of 6 Dec 2026: an institute student or a user who
--  opens their dashboard for the first time is welcomed in a window.
--  lib/Welcome.php is the only reader and writer of the column.
--
--  students.welcomed_at
--    When the account was shown the welcome. Empty: it is shown on the
--    next visit to student/home.php, once, on whichever device.
--
--  Accounts already in use count as welcomed (owner's choice: only new
--  accounts see it). An account made by staff that has never signed in
--  and sat nothing is still new, and is welcomed on its first visit.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE students
  ADD COLUMN IF NOT EXISTS welcomed_at DATETIME NULL AFTER last_login_at;

UPDATE students s
   SET s.welcomed_at = COALESCE(s.last_login_at, s.created_at)
 WHERE s.welcomed_at IS NULL
   AND (s.last_login_at IS NOT NULL
        OR EXISTS (SELECT 1 FROM quiz_attempts a WHERE a.student_id = s.id));
