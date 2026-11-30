-- ------------------------------------------------------------------
--  084 — A parent named by the student, and the parent's own agreement
--
--  Runs after 083, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/084_parent_from_student.sql
--
--  Owner's request of 30 Nov 2026: a student under 18 who gives a
--  parent's email when making their account gets that parent an account,
--  and the parent knows to sign in with that email. lib/Guardian.php stays
--  the only reader and writer of parents and parent_students.
--
--  parent_students.source
--    Who joined the two: 'staff' (the institute, as before) or 'student'
--    (the student, at sign-up or from their Profile).
--  parent_students.confirmed_at
--    When the parent said, after signing in with the code sent to that
--    email, that they are this student's parent or guardian and agree.
--    A link the student made shows the parent nothing, and sends them no
--    alert, until then. Links the institute made count as confirmed from
--    the day they were made.
--  consents.context 'parent'
--    The parent's own agreement for the child, kept like every other.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE parent_students
  ADD COLUMN IF NOT EXISTS source       ENUM('staff','student') NOT NULL DEFAULT 'staff' AFTER relation,
  ADD COLUMN IF NOT EXISTS confirmed_at DATETIME NULL AFTER added_by;

-- Every link made before this was the institute's.
UPDATE parent_students SET confirmed_at = created_at WHERE confirmed_at IS NULL AND source = 'staff';

ALTER TABLE consents
  MODIFY COLUMN context ENUM('guest','signup','google','account','tutor','parent') NOT NULL;
