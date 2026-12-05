-- ------------------------------------------------------------------
--  088 — The AI teacher's own page: a student asks anything
--
--  Runs after 087, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/088_ai_teacher.sql
--
--  A student's conversations with the AI teacher (lib/AiTutor.php is
--  the only reader and writer). A photo sent with a question goes to
--  the AI and is never kept: had_photo only records that there was one.
--  Kept for Privacy::AI_CHAT_MONTHS after the last message, then
--  deleted by Retention; erased with the account.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS ai_chats (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  student_id      INT           NOT NULL,
  title           VARCHAR(120)  NOT NULL DEFAULT '',
  subject_id      INT           NULL,
  chapter_id      INT           NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_aichat_student (student_id, updated_at),
  KEY idx_aichat_updated (updated_at),
  CONSTRAINT fk_aichat_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_chat_messages (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  chat_id         INT           NOT NULL,
  role            ENUM('student','ai') NOT NULL,
  body            TEXT          NOT NULL,
  had_photo       TINYINT(1)    NOT NULL DEFAULT 0,
  doubt_id        INT           NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_aichatmsg_chat (chat_id, id),
  CONSTRAINT fk_aichatmsg_chat FOREIGN KEY (chat_id) REFERENCES ai_chats(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
