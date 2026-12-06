-- ------------------------------------------------------------------
--  092 — When a teacher user's paper was last opened to download
--
--  Runs after 091, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/092_tutor_downloads.sql
--
--  print_papers.printed_at: the last time the paper's print page (the
--  paper, Set B or its answer key) was opened to print or save as PDF,
--  shown on its card. tutors.first_print_at: the first time a teacher
--  user did so, the last step of their Home checklist. Both written
--  only by Tutor::notePrint(); nothing else reads them for access.
-- ------------------------------------------------------------------

ALTER TABLE print_papers ADD COLUMN IF NOT EXISTS printed_at DATETIME NULL AFTER updated_at;
ALTER TABLE tutors ADD COLUMN IF NOT EXISTS first_print_at DATETIME NULL;
