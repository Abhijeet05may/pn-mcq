-- ------------------------------------------------------------------
--  066 — A punch for each class, and teachers' requests to move a class
--        or have a substitute
--
--  Runs after 065, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/066_class_punch.sql
--
--  Phase 10.1 of the plan (FULL_PLATFORM_PLAN.md, decisions F38-F42).
--  lib/Attendance.php stays the only reader and writer of staff_punches;
--  lib/ClassChange.php is the only reader and writer of class_requests;
--  class_sessions stays lib/Timetable.php's.
--
--  staff_punches.session_id
--    NULL: the day's punch in or out, as before. Set: the start (in) or
--    end (out) of one class, with the location taken at that press. Never
--    a foreign key: a punch is never deleted, whatever happens to the
--    class's row.
--  class_requests
--    A teacher asks to move one of their classes (a new day, time and
--    room) or for a substitute (one they suggest, or none); an admin
--    approves (and the change is made) or refuses with a word.
--    new_session_id is the class made when a move is approved.
-- ------------------------------------------------------------------

ALTER TABLE staff_punches ADD COLUMN IF NOT EXISTS session_id INT NULL AFTER kind;
CREATE INDEX IF NOT EXISTS idx_punch_session ON staff_punches (session_id, kind);

CREATE TABLE IF NOT EXISTS class_requests (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  staff_id        INT           NOT NULL,
  session_id      INT           NOT NULL,
  kind            ENUM('reschedule','substitute') NOT NULL,
  new_date        DATE          NULL,
  new_starts_at   TIME          NULL,
  new_ends_at     TIME          NULL,
  new_room        VARCHAR(60)   NULL,
  cover_id        INT           NULL,
  reason          VARCHAR(500)  NOT NULL,
  status          ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  decided_by_id   INT           NULL,
  decided_at      DATETIME      NULL,
  decision_note   VARCHAR(255)  NULL,
  new_session_id  INT           NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_creq_staff (staff_id, created_at),
  KEY idx_creq_status (status, created_at),
  KEY idx_creq_session (session_id),
  CONSTRAINT fk_creq_session FOREIGN KEY (session_id) REFERENCES class_sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
