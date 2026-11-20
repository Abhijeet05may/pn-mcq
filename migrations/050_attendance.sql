-- ------------------------------------------------------------------
--  050 — Attendance: teachers' punch (GPS), students' attendance,
--        correction requests
--
--  Runs after 049, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/050_attendance.sql
--
--  Phase 3 of the ERP plan (decision F24: the punch takes the phone's
--  location). lib/Attendance.php is the only reader and writer.
--
--  staff_punches
--    A staff member's punch in or out. The location (latitude, longitude,
--    accuracy) is kept Privacy::PUNCH_LOCATION_MONTHS, then cleared by
--    Retention; the place stays: inside the branch's radius, outside it,
--    no location given (allowed, and shown to the admin), no branch with a
--    location to check against, or added by an approved correction.
--  student_attendance
--    One row per class (class_sessions) and student: present, absent,
--    late or excused, and who marked it.
--  attendance_requests
--    A teacher asks the admin to put right what they can no longer
--    change: a punch they forgot, or a student's attendance past the
--    days a teacher may change it. Approved, it is applied.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS staff_punches (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  staff_id       INT           NOT NULL,
  kind           ENUM('in','out') NOT NULL,
  punched_at     DATETIME      NOT NULL,
  latitude       DECIMAL(9,6)  NULL,
  longitude      DECIMAL(9,6)  NULL,
  accuracy_m     INT           NULL,
  branch_id      INT           NULL,
  distance_m     INT           NULL,
  place          ENUM('inside','outside','no_location','no_branch','correction') NOT NULL,
  note           VARCHAR(255)  NULL,
  ip_address     VARCHAR(45)   NULL,
  user_agent     VARCHAR(255)  NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_punch_staff (staff_id, punched_at),
  KEY idx_punch_day (punched_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_attendance (
  session_id     INT           NOT NULL,
  student_id     INT           NOT NULL,
  status         ENUM('present','absent','late','excused') NOT NULL,
  marked_by_id   INT           NULL,
  marked_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (session_id, student_id),
  KEY idx_att_student (student_id),
  CONSTRAINT fk_att_session FOREIGN KEY (session_id) REFERENCES class_sessions(id) ON DELETE CASCADE,
  CONSTRAINT fk_att_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance_requests (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  staff_id       INT           NOT NULL,
  kind           ENUM('punch','student') NOT NULL,
  punch_kind     ENUM('in','out') NULL,
  punch_at       DATETIME      NULL,
  session_id     INT           NULL,
  student_id     INT           NULL,
  new_status     ENUM('present','absent','late','excused') NULL,
  reason         VARCHAR(500)  NOT NULL,
  status         ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  decided_by_id  INT           NULL,
  decided_at     DATETIME      NULL,
  decision_note  VARCHAR(255)  NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_req_status (status, created_at),
  KEY idx_req_staff (staff_id, created_at),
  CONSTRAINT fk_req_session FOREIGN KEY (session_id) REFERENCES class_sessions(id) ON DELETE CASCADE,
  CONSTRAINT fk_req_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
