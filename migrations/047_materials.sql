-- ------------------------------------------------------------------
--  047 — Study material: kinds, batches, a release time, and review
--
--  Runs after 046, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/047_materials.sql
--
--  Phase 2.1 of the ERP plan; owner's decision F26 (a teacher's upload is
--  seen by students only after an admin or an editor approves it). The
--  notes library becomes the study library: notes, DPPs, worksheets,
--  syllabus, answer keys and references, in the same folders.
--  lib/Notes.php stays the only reader and writer.
--
--  notes
--    kind            note, dpp, worksheet, syllabus, answer_key, reference
--    batch_id        for one batch's students only; NULL: everyone who may read notes
--    opens_at        not shown before this time (an answer key after the test); NULL: at once
--    status          published (students may see it), pending (waiting for
--                    review), rejected (with review_note). Everything already
--                    here is published.
--    uploaded_by_id  the staff account that uploaded it (a teacher's own list)
--    reviewed_by_id / reviewed_at / review_note   who decided, when, and why not
-- ------------------------------------------------------------------

ALTER TABLE notes
  ADD COLUMN IF NOT EXISTS kind ENUM('note','dpp','worksheet','syllabus','answer_key','reference') NOT NULL DEFAULT 'note' AFTER note_chapter_id,
  ADD COLUMN IF NOT EXISTS batch_id INT NULL AFTER kind,
  ADD COLUMN IF NOT EXISTS opens_at DATETIME NULL AFTER batch_id,
  ADD COLUMN IF NOT EXISTS status ENUM('published','pending','rejected') NOT NULL DEFAULT 'published' AFTER is_active,
  ADD COLUMN IF NOT EXISTS uploaded_by_id INT NULL AFTER created_by,
  ADD COLUMN IF NOT EXISTS reviewed_by_id INT NULL AFTER uploaded_by_id,
  ADD COLUMN IF NOT EXISTS reviewed_at DATETIME NULL AFTER reviewed_by_id,
  ADD COLUMN IF NOT EXISTS review_note VARCHAR(255) NULL AFTER reviewed_at,
  ADD KEY IF NOT EXISTS idx_note_status (status, created_at),
  ADD KEY IF NOT EXISTS idx_note_uploader (uploaded_by_id, created_at),
  ADD KEY IF NOT EXISTS idx_note_batch (batch_id);
