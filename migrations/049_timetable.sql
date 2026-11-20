-- ------------------------------------------------------------------
--  049 — Timetable, classes, live class link, syllabus progress
--
--  Runs after 048, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/049_timetable.sql
--
--  Phase 2.3 of the ERP plan. lib/Timetable.php is the only reader and
--  writer of all three tables.
--
--  class_slots
--    The weekly timetable an admin sets for a batch: a weekday (1 Monday
--    to 7 Sunday), a time, a subject and teacher, a room, a live class
--    link, and the days it holds from and to.
--  class_sessions
--    One class on one day, written only when something is known about it:
--    taught (done, with the chapter and topic), cancelled (with a word for
--    the students), or an extra class a teacher added (slot_id NULL). A
--    slot's class with no row is simply scheduled.
--  syllabus_progress
--    How far a batch has got with each chapter of its course: in progress
--    or done, and when.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS class_slots (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  batch_id       INT           NOT NULL,
  subject_id     INT           NULL,
  teacher_id     INT           NULL,
  weekday        TINYINT       NOT NULL,
  starts_at      TIME          NOT NULL,
  ends_at        TIME          NOT NULL,
  room           VARCHAR(60)   NULL,
  live_link      VARCHAR(500)  NULL,
  valid_from     DATE          NULL,
  valid_to       DATE          NULL,
  is_active      TINYINT(1)    NOT NULL DEFAULT 1,
  created_by_id  INT           NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_slot_batch (batch_id, weekday, starts_at),
  KEY idx_slot_teacher (teacher_id, weekday),
  CONSTRAINT fk_slot_batch FOREIGN KEY (batch_id) REFERENCES batches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS class_sessions (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  slot_id        INT           NULL,
  batch_id       INT           NOT NULL,
  subject_id     INT           NULL,
  teacher_id     INT           NULL,
  class_date     DATE          NOT NULL,
  starts_at      TIME          NOT NULL,
  ends_at        TIME          NOT NULL,
  room           VARCHAR(60)   NULL,
  live_link      VARCHAR(500)  NULL,
  status         ENUM('scheduled','done','cancelled') NOT NULL DEFAULT 'scheduled',
  chapter_id     INT           NULL,
  topic          VARCHAR(255)  NULL,
  note           VARCHAR(500)  NULL,
  marked_by_id   INT           NULL,
  marked_at      DATETIME      NULL,
  created_by_id  INT           NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_session_slot_day (slot_id, class_date),
  KEY idx_session_batch (batch_id, class_date),
  KEY idx_session_teacher (teacher_id, class_date),
  CONSTRAINT fk_session_slot  FOREIGN KEY (slot_id)  REFERENCES class_slots(id) ON DELETE SET NULL,
  CONSTRAINT fk_session_batch FOREIGN KEY (batch_id) REFERENCES batches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS syllabus_progress (
  batch_id       INT           NOT NULL,
  chapter_id     INT           NOT NULL,
  status         ENUM('in_progress','done') NOT NULL DEFAULT 'in_progress',
  started_on     DATE          NULL,
  done_on        DATE          NULL,
  updated_by_id  INT           NULL,
  updated_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (batch_id, chapter_id),
  CONSTRAINT fk_syl_batch   FOREIGN KEY (batch_id)   REFERENCES batches(id)  ON DELETE CASCADE,
  CONSTRAINT fk_syl_chapter FOREIGN KEY (chapter_id) REFERENCES chapters(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
