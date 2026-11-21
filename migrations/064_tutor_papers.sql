-- ------------------------------------------------------------------
--  064 — Teacher users' papers: the chapters sold, and their access
--
--  Runs after 063, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--  Phase 9 of the ERP plan (decision F4: the owner chooses which chapters
--  teachers may use, because only chapters that are wholly the institute's
--  own may be sold).
--
--  chapters.tutor_open        1: teacher users may take its questions. Off
--                             for every chapter until the super admin opens it.
--  print_papers.owner_kind    'staff' (owner_id is admin_users) or 'tutor'
--                             (owner_id is tutors): one paper engine, two kinds
--                             of maker who never see each other's papers.
--  tutors.access_until        the last day they may build papers (NULL: none);
--                             set by the super admin now, by a purchase later.
--  tutors.papers_month,       their own limits; NULL takes the site's setting
--  tutors.paper_questions     (tutor_papers_month, tutor_paper_questions).
-- ------------------------------------------------------------------

ALTER TABLE chapters ADD COLUMN IF NOT EXISTS tutor_open TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE print_papers ADD COLUMN IF NOT EXISTS owner_kind ENUM('staff','tutor') NOT NULL DEFAULT 'staff' AFTER owner_id;
ALTER TABLE print_papers ADD INDEX IF NOT EXISTS idx_pp_kind (owner_kind, owner_id);
ALTER TABLE tutors ADD COLUMN IF NOT EXISTS access_until DATE NULL;
ALTER TABLE tutors ADD COLUMN IF NOT EXISTS papers_month INT NULL;
ALTER TABLE tutors ADD COLUMN IF NOT EXISTS paper_questions INT NULL;
