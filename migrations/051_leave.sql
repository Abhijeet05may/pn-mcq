-- ------------------------------------------------------------------
--  051 — Teachers' leave and substitute classes
--
--  Runs after 050, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/051_leave.sql
--
--  Phase 3.5 of the ERP plan (decision F28). lib/Leave.php is the only
--  reader and writer of staff_leaves; class_sessions stays
--  lib/Timetable.php's.
--
--  staff_leaves
--    A staff member asks for leave (kind, days, half a day, reason); an
--    admin approves or refuses it with a word. The teacher may withdraw a
--    request still waiting, or an approved leave not yet begun.
--  class_sessions.cover_id
--    The substitute for one class: while set, that teacher runs the class
--    (marks it, takes attendance) and the class's own teacher does not.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS staff_leaves (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  staff_id       INT           NOT NULL,
  kind           ENUM('casual','sick','earned','unpaid','other') NOT NULL DEFAULT 'casual',
  starts_on      DATE          NOT NULL,
  ends_on        DATE          NOT NULL,
  half_day       TINYINT(1)    NOT NULL DEFAULT 0,
  reason         VARCHAR(500)  NOT NULL,
  status         ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  decided_by_id  INT           NULL,
  decided_at     DATETIME      NULL,
  decision_note  VARCHAR(255)  NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_leave_staff (staff_id, starts_on),
  KEY idx_leave_status (status, starts_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE class_sessions ADD COLUMN IF NOT EXISTS cover_id INT NULL AFTER teacher_id;
CREATE INDEX IF NOT EXISTS idx_session_cover ON class_sessions (cover_id, class_date);
