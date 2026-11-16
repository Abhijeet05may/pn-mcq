-- ------------------------------------------------------------------
--  038 — The AI fixer: wrong content, figures, chosen questions and a
--        cheaper chapter check
--
--  Runs after 037, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/038_ai_fix_more.sql
--
--  Owner's request (Nov 2026): the fixer also finds a wrong solution, a
--  wrong option, a wrong key and a missing or wrong figure; staff tick
--  the questions they doubt and send them all at once; editors and
--  admins check a whole chapter, spending tokens only where needed.
--
--  ai_fixes
--    fix_types       two more kinds: 'figure' (missing, wrong or
--                    unreadable) and 'wrong' (a solution or option whose
--                    content is wrong, not only its wording)
--    depth           'screen' when only the cheap many-at-once check
--                    looked at the question and found nothing
--    figure_*        what the AI said about a figure; figure_new is the
--                    one drawn when a person pressed "Draw new figure"
--    parts_done      'key', 'figure', 'old_figure' once a person used
--                    that part of the fix
--
--  ai_fix_runs
--    mode            'smart' (cheap screen first, then a full look at
--                    the questions it doubts) and 'selected' (questions
--                    ticked in the Questions list)
--    question_ids    the ticked questions of a 'selected' run
--    note            the teacher's note sent with each of them
--    screened, screen_calls   for the cost shown on the page
-- ------------------------------------------------------------------

ALTER TABLE ai_fixes
  MODIFY fix_types SET('latex','grammar','format','incomplete','ambiguous','answer_suspect','figure','wrong') DEFAULT NULL;

ALTER TABLE ai_fixes
  ADD COLUMN IF NOT EXISTS depth ENUM('full','screen') NOT NULL DEFAULT 'full' AFTER run_id,
  ADD COLUMN IF NOT EXISTS figure_problem ENUM('missing','wrong') NULL AFTER guard_notes,
  ADD COLUMN IF NOT EXISTS figure_for ENUM('question','solution') NULL AFTER figure_problem,
  ADD COLUMN IF NOT EXISTS figure_old VARCHAR(255) NULL AFTER figure_for,
  ADD COLUMN IF NOT EXISTS figure_detail VARCHAR(500) NULL AFTER figure_old,
  ADD COLUMN IF NOT EXISTS figure_new VARCHAR(255) NULL AFTER figure_detail,
  ADD COLUMN IF NOT EXISTS parts_done VARCHAR(60) NULL AFTER figure_new;

ALTER TABLE ai_fix_runs
  MODIFY mode ENUM('errors_only','full','smart','selected') NOT NULL DEFAULT 'errors_only';

ALTER TABLE ai_fix_runs
  ADD COLUMN IF NOT EXISTS question_ids TEXT NULL AFTER chapter_ids,
  ADD COLUMN IF NOT EXISTS note VARCHAR(500) NULL AFTER question_ids,
  ADD COLUMN IF NOT EXISTS screened INT NOT NULL DEFAULT 0 AFTER with_fixes,
  ADD COLUMN IF NOT EXISTS screen_calls INT NOT NULL DEFAULT 0 AFTER screened;
