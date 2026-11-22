-- ------------------------------------------------------------------
--  072 — Students' and parents' inbox, and messages to many at once
--
--  Runs after 071, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/072_inbox_bulk.sql
--
--  Phase 12.2 of the plan (FULL_PLATFORM_PLAN.md). lib/Inbox.php reads
--  what is new for a student or a parent from the tables that already hold
--  it (nothing is written on the event, so nothing is missed) and is the
--  only writer of notices_seen_at. lib/Bulk.php is the only reader and
--  writer of bulk_messages.
--
--  students.notices_seen_at, parents.notices_seen_at
--    When the person last opened their inbox: what came after is new.
--  bulk_messages
--    One message an admin sent to many at once: to whom (a batch's
--    students or parents, every student or parent, or enquiries in a
--    state), how (a notice in the app, an email, or both), the words, how
--    many it reached, who sent it and when. The emails themselves go
--    through mail_queue (kind bulk, with a stop link).
-- ------------------------------------------------------------------

ALTER TABLE students ADD COLUMN IF NOT EXISTS notices_seen_at DATETIME NULL;
ALTER TABLE parents  ADD COLUMN IF NOT EXISTS notices_seen_at DATETIME NULL;

CREATE TABLE IF NOT EXISTS bulk_messages (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  audience        ENUM('batch_students','batch_parents','all_students','all_parents','leads') NOT NULL,
  batch_id        INT          NULL,
  lead_status     VARCHAR(20)  NULL,
  as_notice       TINYINT(1)   NOT NULL DEFAULT 0,
  as_email        TINYINT(1)   NOT NULL DEFAULT 0,
  subject         VARCHAR(150) NOT NULL,
  body            TEXT         NOT NULL,
  recipients      INT          NOT NULL DEFAULT 0,
  emailed         INT          NOT NULL DEFAULT 0,
  announcement_id INT          NULL,
  sent_by         INT          NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_bulk_when (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
