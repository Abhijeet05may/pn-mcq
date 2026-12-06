-- ------------------------------------------------------------------
--  093 — A teacher user's paper design
--
--  Runs after 092, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/093_tutor_paper_design.sql
--
--  tutors.paper_design: how their papers look, as JSON (a line under the
--  name, a footer line, one or two columns, the font size, and the
--  instructions and marks setting new papers start with). Read and
--  written only through Tutor::design() and Tutor::saveDesign(); NULL is
--  the look every paper had before.
-- ------------------------------------------------------------------

ALTER TABLE tutors ADD COLUMN IF NOT EXISTS paper_design TEXT NULL;
