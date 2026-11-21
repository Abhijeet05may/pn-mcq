-- ------------------------------------------------------------------
--  070 — Moving a batch's students on to the next batch (a new year)
--
--  Runs after 069, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/070_batch_promotions.sql
--
--  Phase 11.3 of the plan (FULL_PLATFORM_PLAN.md). lib/Batch.php stays the
--  only writer of batches and student_batches, and is the only reader and
--  writer of batch_promotions.
--
--  batch_promotions
--    One line each time an admin moved students from one batch to another:
--    the two batches, how many and which students (JSON), whether the old
--    batch was switched off, who and when. Memberships themselves keep their
--    history in student_batches (left_at on the old, a new row on the new),
--    so attendance, marks, fees and report cards of the old batch stay as
--    they were. Fees are never moved: the new batch's fee structure is
--    applied on its own.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS batch_promotions (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  from_batch_id  INT          NOT NULL,
  to_batch_id    INT          NOT NULL,
  students       INT          NOT NULL DEFAULT 0,
  student_ids    TEXT         NULL,
  closed_old     TINYINT(1)   NOT NULL DEFAULT 0,
  done_by        INT          NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_bp_from (from_batch_id),
  KEY idx_bp_to (to_batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
