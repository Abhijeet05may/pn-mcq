-- ------------------------------------------------------------------
--  044 — Who answered a doubt, by account
--
--  Runs after 043, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/044_doubt_answerer.sql
--
--  Owner's request (Phase 1.2 of the ERP plan): teachers answer the doubts
--  of their own batches, and the admin sees who answered each and how
--  quickly. The name is for staff only: students see "Teacher" and the
--  reply email no longer names anyone.
--
--  doubts
--    replied_by_id   the admin_users.id who wrote the reply (lib/Doubts.php).
--                    replied_by, the name as text, stays for replies written
--                    before this migration.
-- ------------------------------------------------------------------

ALTER TABLE doubts
  ADD COLUMN IF NOT EXISTS replied_by_id INT NULL AFTER replied_by,
  ADD KEY IF NOT EXISTS idx_doubt_replier (replied_by_id, replied_at);
