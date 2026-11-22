-- ------------------------------------------------------------------
--  071 — Conversations inside the app
--
--  Runs after 070, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/071_chat.sql
--
--  Phase 12.1 of the plan (FULL_PLATFORM_PLAN.md, decision F32: teachers
--  talk with their students and those students' parents; students and
--  parents may start; the admin may read every thread; nobody is ever
--  shown a mobile number or an email). lib/Chat.php is the only reader and
--  writer of these three tables.
--
--  chat_threads
--    One conversation: what it is about (a subject line), the student it
--    concerns (for a parent's thread, their child; NULL between staff),
--    'direct' or 'office' (written to the institute's office: every admin
--    of the student's branch sees it, and one who replies joins it), open
--    or closed by an admin.
--  chat_members
--    Who is in it (a staff account, a student or a parent), the last message
--    each has read and the last they were emailed about (by message id, so
--    two messages in one second are never lost), and when that email went.
--  chat_messages
--    What was written, by whom, when, and up to three photos or PDFs (a JSON
--    list; files in uploads/chat/, which denies every request).
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS chat_threads (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  kind             ENUM('direct','office') NOT NULL DEFAULT 'direct',
  subject          VARCHAR(120) NULL,
  student_id       INT          NULL,
  status           ENUM('open','closed') NOT NULL DEFAULT 'open',
  closed_by        INT          NULL,
  closed_at        DATETIME     NULL,
  created_kind     ENUM('staff','student','parent') NOT NULL,
  created_id       INT          NOT NULL,
  last_message_at  DATETIME     NULL,
  created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_ct_student (student_id),
  KEY idx_ct_last (last_message_at),
  CONSTRAINT fk_ct_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_members (
  thread_id     INT NOT NULL,
  member_kind   ENUM('staff','student','parent') NOT NULL,
  member_id     INT NOT NULL,
  last_read_id  INT NOT NULL DEFAULT 0,
  emailed_id    INT NOT NULL DEFAULT 0,
  emailed_at    DATETIME NULL,
  joined_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (thread_id, member_kind, member_id),
  KEY idx_cm_member (member_kind, member_id),
  CONSTRAINT fk_cm_thread FOREIGN KEY (thread_id) REFERENCES chat_threads(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chat_messages (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  thread_id    INT NOT NULL,
  sender_kind  ENUM('staff','student','parent') NOT NULL,
  sender_id    INT NOT NULL,
  body         TEXT NOT NULL,
  files        TEXT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_cmsg_thread (thread_id, id),
  KEY idx_cmsg_sender (sender_kind, sender_id, created_at),
  CONSTRAINT fk_cmsg_thread FOREIGN KEY (thread_id) REFERENCES chat_threads(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
