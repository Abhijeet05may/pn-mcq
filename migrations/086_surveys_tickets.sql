-- ------------------------------------------------------------------
--  086 — Feedback surveys and tickets
--
--  Runs after 085, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/086_surveys_tickets.sql
--
--  Phase 15, release 1.66.0 (FULL_PLATFORM_PLAN.md section 17.4;
--  decisions F71: a survey is anonymous, no name ever reaches staff; F72:
--  a ticket is its own thing, not an office conversation).
--  lib/Survey.php is the only reader and writer of the survey tables,
--  lib/Ticket.php of the ticket tables.
--
--  surveys
--    One survey for a batch's students, parents or both (a batch of NULL:
--    every batch, made only by an admin of every branch). A draft, then
--    open until closed or its closing time.
--  survey_questions
--    Its questions: a teacher of the batch rated 1 to 5, the 0 to 10
--    "would you recommend us", a question rated 1 to 5, or a written one.
--  survey_responses
--    One set of answers (JSON), with whether a student or a parent gave
--    it and nothing else: no person and no time, so an answer is never
--    joined to who gave it.
--  survey_takers
--    Who has answered ('s:<student>', 'p:<parent>'), so nobody answers
--    twice. No time and no link to the answers.
--  tickets
--    A complaint or request a student, or a parent about their child,
--    raises: a category, a subject, open / answered / resolved, the admin
--    it is given to, and when it was first answered and resolved (for the
--    times). Personal data: Retention deletes a resolved ticket
--    Privacy::TICKET_MONTHS after its last change; erasing the account
--    deletes it.
--  ticket_messages
--    The ticket's messages, with up to three photos or PDFs each, stored
--    by our own name in uploads/tickets/ (deny-all).
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS surveys (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  title         VARCHAR(150)  NOT NULL,
  intro         TEXT          NULL,
  audience      ENUM('students','parents','both') NOT NULL DEFAULT 'students',
  batch_id      INT           NULL,
  status        ENUM('draft','open','closed') NOT NULL DEFAULT 'draft',
  closes_at     DATETIME      NULL,
  opened_at     DATETIME      NULL,
  created_by    INT           NULL,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_survey_status (status, closes_at),
  KEY idx_survey_batch (batch_id),
  CONSTRAINT fk_survey_batch FOREIGN KEY (batch_id) REFERENCES batches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS survey_questions (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  survey_id     INT           NOT NULL,
  kind          ENUM('teacher','nps','rating','text') NOT NULL,
  prompt        VARCHAR(255)  NOT NULL,
  teacher_id    INT           NULL,
  sort_order    SMALLINT      NOT NULL DEFAULT 0,
  KEY idx_sq_survey (survey_id, sort_order),
  KEY idx_sq_teacher (teacher_id),
  CONSTRAINT fk_sq_survey FOREIGN KEY (survey_id) REFERENCES surveys(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS survey_responses (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  survey_id     INT           NOT NULL,
  role          ENUM('student','parent') NOT NULL,
  answers       TEXT          NOT NULL,
  KEY idx_sr_survey (survey_id),
  CONSTRAINT fk_sr_survey FOREIGN KEY (survey_id) REFERENCES surveys(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS survey_takers (
  survey_id     INT           NOT NULL,
  taker         VARCHAR(24)   NOT NULL,
  PRIMARY KEY (survey_id, taker),
  CONSTRAINT fk_st_survey FOREIGN KEY (survey_id) REFERENCES surveys(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tickets (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  student_id      INT           NOT NULL,
  raised_by       ENUM('student','parent') NOT NULL,
  parent_id       INT           NULL,
  branch_id       INT           NULL,
  category        ENUM('academic','fees','technical','facilities','staff','other') NOT NULL,
  subject         VARCHAR(150)  NOT NULL,
  status          ENUM('open','answered','resolved') NOT NULL DEFAULT 'open',
  assigned_to     INT           NULL,
  first_reply_at  DATETIME      NULL,
  resolved_at     DATETIME      NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_ticket_status (status, updated_at),
  KEY idx_ticket_student (student_id),
  KEY idx_ticket_parent (parent_id),
  KEY idx_ticket_assigned (assigned_to, status),
  CONSTRAINT fk_ticket_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ticket_messages (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  ticket_id       INT           NOT NULL,
  author_kind     ENUM('student','parent','staff') NOT NULL,
  author_id       INT           NULL,
  body            TEXT          NOT NULL,
  files           TEXT          NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_tm_ticket (ticket_id, id),
  CONSTRAINT fk_tm_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
