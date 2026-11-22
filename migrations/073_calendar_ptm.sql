-- ------------------------------------------------------------------
--  073 — The institute calendar, and parent-teacher meetings
--
--  Runs after 072, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/073_calendar_ptm.sql
--
--  Phase 12.3 of the plan (FULL_PLATFORM_PLAN.md). lib/Calendar.php is
--  the only reader and writer of calendar_events; lib/Ptm.php of
--  ptm_days, ptm_teachers and ptm_bookings.
--
--  calendar_events
--    A holiday, an exam or an event, from one day to another, for the
--    whole institute, a branch, a course (category, a course name, so it
--    renames with the course) or one batch. On a holiday the batch's
--    classes are off (lib/Timetable.php works it out on read; no class
--    row is written).
--  ptm_days
--    A parent-teacher meeting day: for every batch or one, every branch
--    or one, in person or online, the length of a meeting, and until when
--    parents may book or cancel. Draft until opened; cancelled with a word.
--  ptm_teachers
--    Each teacher at the meeting and their hours (and room or online
--    link): the times parents may book are worked out from these.
--  ptm_bookings
--    A parent's time with a teacher about one child: one per teacher and
--    child, one per teacher and time.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS calendar_events (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  kind        ENUM('holiday','exam','event') NOT NULL,
  title       VARCHAR(150) NOT NULL,
  details     TEXT         NULL,
  starts_on   DATE         NOT NULL,
  ends_on     DATE         NOT NULL,
  branch_id   INT          NULL,
  category    VARCHAR(100) NULL,
  batch_id    INT          NULL,
  created_by  INT          NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_cal_days (starts_on, ends_on),
  KEY idx_cal_batch (batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ptm_days (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  title        VARCHAR(150) NOT NULL,
  held_on      DATE         NOT NULL,
  branch_id    INT          NULL,
  batch_id     INT          NULL,
  slot_min     SMALLINT     NOT NULL DEFAULT 10,
  mode         ENUM('in_person','online') NOT NULL DEFAULT 'in_person',
  place        VARCHAR(150) NULL,
  link         VARCHAR(500) NULL,
  instructions TEXT         NULL,
  book_until   DATETIME     NOT NULL,
  status       ENUM('draft','open','cancelled') NOT NULL DEFAULT 'draft',
  cancel_note  VARCHAR(500) NULL,
  opened_at    DATETIME     NULL,
  created_by   INT          NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ptm_day (held_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ptm_teachers (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  ptm_id      INT          NOT NULL,
  teacher_id  INT          NOT NULL,
  starts_at   TIME         NOT NULL,
  ends_at     TIME         NOT NULL,
  room        VARCHAR(60)  NULL,
  link        VARCHAR(500) NULL,
  UNIQUE KEY uq_ptm_teacher (ptm_id, teacher_id),
  KEY idx_ptm_teacher (teacher_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ptm_bookings (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  ptm_id      INT          NOT NULL,
  teacher_id  INT          NOT NULL,
  slot_at     TIME         NOT NULL,
  student_id  INT          NOT NULL,
  parent_id   INT          NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ptm_slot (ptm_id, teacher_id, slot_at),
  UNIQUE KEY uq_ptm_child (ptm_id, teacher_id, student_id),
  KEY idx_ptm_parent (parent_id),
  KEY idx_ptm_student (student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
