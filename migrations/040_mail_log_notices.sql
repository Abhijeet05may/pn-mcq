-- ------------------------------------------------------------------
--  040 — Email log and staff notifications
--
--  Runs after 039, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/040_mail_log_notices.sql
--
--  Owner's request (Nov 2026): the super admin sees every email that
--  goes out, waits or fails (super/mail_log.php), and staff get a bell
--  in the top bar with what is new for their role.
--
--  mail_queue
--    via              'queue' for the emails cron/mail.php sends, as
--                     before; 'direct' for those sent at once (sign-in
--                     codes, staff alerts, tests, a parent's copy) and
--                     kept here only as a record (Notify::sendNow). A
--                     sign-in code is never kept: its subject and body
--                     are replaced. Deleted after Privacy::MAIL_DAYS like
--                     every other copy.
--  admin_users
--    notices_seen_at  when this staff member last opened the bell;
--                     anything newer counts as unread (lib/Notices.php)
-- ------------------------------------------------------------------

ALTER TABLE mail_queue
  ADD COLUMN IF NOT EXISTS via ENUM('queue','direct') NOT NULL DEFAULT 'queue' AFTER kind,
  ADD KEY IF NOT EXISTS idx_mail_kind (kind, created_at);

ALTER TABLE admin_users
  ADD COLUMN IF NOT EXISTS notices_seen_at DATETIME NULL AFTER locked_until;
