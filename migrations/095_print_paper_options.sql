-- ------------------------------------------------------------------
--  095 — How a printed paper is laid out
--
--  Runs after 094, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/095_print_paper_options.sql
--
--  print_papers.options: one paper's print choices, as JSON (the date of
--  the test, room to work after each question, each section on a new
--  page, the answer key with or without the solutions, and per section
--  the marks lost for a wrong answer and a line under its heading). Read
--  and written only through PrintPaper::options() and setOptions(); NULL
--  prints as every paper did before.
-- ------------------------------------------------------------------

ALTER TABLE print_papers ADD COLUMN IF NOT EXISTS options TEXT NULL;
