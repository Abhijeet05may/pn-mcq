-- ------------------------------------------------------------------
--  023 — Two kinds of account: an institute Student and a User
--
--  Runs after 022, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/023_account_type.sql
--
--  A Student is one the institute assigns (made by staff, or a User a
--  teacher has made a Student): no free-plan limits, no plan needed. A
--  User made their own account (sign-up, Google): free limits or a paid
--  plan. Owner's choice: a Student stays one until a teacher changes it.
--
--  NULL means "as the account was made": made by staff is a Student,
--  self or Google a User. So no row has to be rewritten, and running
--  this again never undoes a teacher's choice. Read only through
--  Student::type().
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE students
  ADD COLUMN IF NOT EXISTS account_type ENUM('student','user') NULL AFTER signup_source;
