-- ------------------------------------------------------------------
--  Physics Navigator — full schema, fresh database
--
--  The previous migration only added new tables; `questions` and
--  `chapters` were inherited from the old app and never written down.
--  This file defines everything, so the schema is one readable
--  document rather than half a file plus whatever the old app left
--  behind.
--
--  Run once against an empty database:
--      mysql -u root pn_quiz < migrations/001_schema.sql
-- ------------------------------------------------------------------

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 1;


-- ==================================================================
--  Staff
-- ==================================================================

-- role decides which door the account opens:
--   editor -> qbank/ only, never sees a student's name or marks
--   admin  -> everything
CREATE TABLE admin_users (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(60)  NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  display_name  VARCHAR(120) NULL,
  role          ENUM('editor','admin') NOT NULL DEFAULT 'editor',
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  last_login_at DATETIME     NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_admin_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Failed sign-ins, for throttling. Rows older than a day are noise
-- and can be cleared whenever.
CREATE TABLE login_attempts (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  username   VARCHAR(60)  NOT NULL,
  ip_address VARCHAR(45)  NOT NULL,
  attempted_at DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_login_lookup (username, attempted_at),
  KEY idx_login_ip (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ==================================================================
--  Question bank
-- ==================================================================

-- The unique key is (name, category), not name alone: "Vectors" can
-- legitimately exist under both NEET and IIT-JEE Advanced. It also
-- gives the publish bridge something stable to match on, since local
-- and live ids will never line up.
CREATE TABLE chapters (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(160) NOT NULL,
  category    VARCHAR(60)  NOT NULL,

  -- Off hides the chapter from the student's chapter list without
  -- touching its questions. This is the switch behind "which chapters
  -- students can see".
  is_visible  TINYINT(1)   NOT NULL DEFAULT 1,

  sort_order  INT          NOT NULL DEFAULT 0,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
                           ON UPDATE CURRENT_TIMESTAMP,

  UNIQUE KEY uq_chapter (name, category),
  KEY idx_chapter_visible (is_visible, category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Passage / comprehension stems. A passage is shared by several
-- questions, so the text is stored once.
CREATE TABLE passages (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  chapter_id INT          NULL,
  category   VARCHAR(60)  NULL,
  title      VARCHAR(200) NULL,
  content    TEXT         NOT NULL,
  image      VARCHAR(255) NULL,
  has_latex  TINYINT(1)   NOT NULL DEFAULT 0,
  created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
                          ON UPDATE CURRENT_TIMESTAMP,

  KEY idx_passage_chapter (chapter_id),
  CONSTRAINT fk_passage_chapter FOREIGN KEY (chapter_id)
      REFERENCES chapters(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- All four question types live here. What varies is which columns
-- carry the answer:
--
--   single     correct_options = "3"
--   multiple   correct_options = "1,3"
--   numerical  numerical_answer + numerical_tolerance
--   passage    same as single/multiple, plus passage_id
CREATE TABLE questions (
  id            INT AUTO_INCREMENT PRIMARY KEY,

  chapter_id    INT          NOT NULL,
  category      VARCHAR(60)  NOT NULL,
  question_type ENUM('single','multiple','numerical','passage')
                NOT NULL DEFAULT 'single',

  question      TEXT         NOT NULL,
  image         VARCHAR(255) NULL,

  -- Four are required, five and six exist for multiple-correct
  -- questions and stay NULL otherwise.
  option1       TEXT NULL,
  option2       TEXT NULL,
  option3       TEXT NULL,
  option4       TEXT NULL,
  option5       TEXT NULL,
  option6       TEXT NULL,

  -- Some physics MCQs give the choices as pictures — four graphs, four
  -- circuits, four ray diagrams. Each option then has its own image
  -- and the text column may be empty.
  option1_image VARCHAR(255) NULL,
  option2_image VARCHAR(255) NULL,
  option3_image VARCHAR(255) NULL,
  option4_image VARCHAR(255) NULL,
  option5_image VARCHAR(255) NULL,
  option6_image VARCHAR(255) NULL,

  -- The other shape of the same problem: one composite figure holding
  -- all four choices, labelled (a) to (d) inside the picture. There is
  -- no per-option image and no option text; the student picks a label
  -- against `image` above.
  options_in_figure TINYINT(1) NOT NULL DEFAULT 0,

  -- "3" single, "1,3" multiple. Parsed with parse_options().
  correct_options     VARCHAR(30) NULL,

  numerical_answer    DECIMAL(18,6) NULL,
  numerical_tolerance DECIMAL(18,6) NOT NULL DEFAULT 0,

  passage_id    INT NULL,
  passage_order INT NOT NULL DEFAULT 0,

  difficulty    ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',

  -- Off keeps the question in the bank but out of every paper. Used
  -- for a question whose figure will not display, so a student is
  -- never shown "read the figure" with no figure.
  is_active     TINYINT(1) NOT NULL DEFAULT 1,

  solution       TEXT         NULL,
  solution_image VARCHAR(255) NULL,
  has_latex      TINYINT(1)   NOT NULL DEFAULT 0,

  -- SHA-1 of the normalised question text: lowercase, LaTeX and
  -- punctuation stripped, whitespace collapsed. Two rows sharing one
  -- fingerprint inside a chapter are the same question typed twice.
  -- Indexed, not unique — a duplicate is flagged for a human, never
  -- refused, because the same question can legitimately sit in two
  -- chapters.
  fingerprint    CHAR(40) NULL,

  -- Which import produced this row, for tracing a bad batch.
  batch_id       INT NULL,

  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                          ON UPDATE CURRENT_TIMESTAMP,

  KEY idx_q_chapter (chapter_id, is_active),
  KEY idx_q_category (category),
  KEY idx_q_type (question_type),
  KEY idx_q_passage (passage_id),
  KEY idx_q_fingerprint (chapter_id, fingerprint),
  KEY idx_q_batch (batch_id),

  -- RESTRICT on purpose: deleting a chapter that still holds questions
  -- is what left orphaned rows in the old app.
  CONSTRAINT fk_q_chapter FOREIGN KEY (chapter_id)
      REFERENCES chapters(id) ON DELETE RESTRICT,
  CONSTRAINT fk_q_passage FOREIGN KEY (passage_id)
      REFERENCES passages(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ==================================================================
--  Exam patterns
-- ==================================================================

-- One reusable paper blueprint: "JEE Advanced Paper 2", "Chapter
-- practice (25Q)". Duration and question counts live here, so
-- changing a test's length is an admin screen rather than a code edit.
CREATE TABLE exam_patterns (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  name         VARCHAR(120) NOT NULL,
  code         VARCHAR(40)  NOT NULL,
  mode         ENUM('practice','mock') NOT NULL DEFAULT 'practice',
  duration_min INT          NOT NULL DEFAULT 60,
  description  VARCHAR(255) NULL,

  -- Shown on the instructions page before the test starts.
  instructions TEXT NULL,

  is_active    TINYINT(1)   NOT NULL DEFAULT 1,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
                            ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pattern_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Sections inside a pattern, each with its own marking rule.
CREATE TABLE exam_sections (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  pattern_id     INT NOT NULL,
  section_no     INT NOT NULL,
  name           VARCHAR(120) NOT NULL,
  question_type  ENUM('single','multiple','numerical','passage')
                 NOT NULL DEFAULT 'single',
  question_count INT NOT NULL DEFAULT 10,

  marks_correct     DECIMAL(6,2) NOT NULL DEFAULT 4.00,
  marks_wrong       DECIMAL(6,2) NOT NULL DEFAULT -1.00,
  marks_unattempted DECIMAL(6,2) NOT NULL DEFAULT 0.00,

  -- Named partial-credit rule, resolved in lib/Scorer.php.
  --   none            all or nothing
  --   jee_adv_partial +4/+3/+2/+1 ladder for multiple-correct
  partial_scheme ENUM('none','jee_adv_partial') NOT NULL DEFAULT 'none',

  -- For passage sections: how many questions hang off one passage.
  questions_per_passage INT NOT NULL DEFAULT 2,

  sort_order     INT NOT NULL DEFAULT 0,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

  KEY idx_section_pattern (pattern_id),
  CONSTRAINT fk_section_pattern FOREIGN KEY (pattern_id)
      REFERENCES exam_patterns(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ==================================================================
--  Attempts
-- ==================================================================

CREATE TABLE quiz_attempts (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  student_name    VARCHAR(120) NOT NULL,
  phone           VARCHAR(30)  NULL,
  email           VARCHAR(160) NULL,

  mode            ENUM('practice','mock') NOT NULL DEFAULT 'practice',
  pattern_id      INT NULL,
  chapter_id      INT NULL,
  category        VARCHAR(60) NULL,

  total_questions INT NOT NULL DEFAULT 0,
  max_score       DECIMAL(8,2) NOT NULL DEFAULT 0,

  started_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

  -- The clock lives here, not in the browser. save_answer.php refuses
  -- a late answer and submit closes an expired paper whatever the
  -- client says.
  deadline_at     DATETIME NULL,
  submitted_at    DATETIME NULL,
  status          ENUM('in_progress','submitted','expired')
                  NOT NULL DEFAULT 'in_progress',

  score           DECIMAL(8,2) NOT NULL DEFAULT 0,
  correct_count   INT NOT NULL DEFAULT 0,
  partial_count   INT NOT NULL DEFAULT 0,
  wrong_count     INT NOT NULL DEFAULT 0,
  attempted_count INT NOT NULL DEFAULT 0,

  ip_address      VARCHAR(45) NULL,

  KEY idx_attempt_status (status),
  KEY idx_attempt_email (email),
  KEY idx_attempt_started (started_at),
  CONSTRAINT fk_attempt_pattern FOREIGN KEY (pattern_id)
      REFERENCES exam_patterns(id) ON DELETE SET NULL,
  CONSTRAINT fk_attempt_chapter FOREIGN KEY (chapter_id)
      REFERENCES chapters(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- The exact question set served to one attempt, written the moment
-- the attempt starts. That is what lets a dropped connection resume,
-- stops a refresh dealing a fresh paper, and keeps the paper auditable
-- months later.
CREATE TABLE attempt_questions (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  attempt_id  INT NOT NULL,
  question_id INT NOT NULL,
  section_id  INT NULL,
  q_order     INT NOT NULL DEFAULT 0,

  KEY idx_aq_attempt (attempt_id, q_order),
  UNIQUE KEY uq_aq (attempt_id, question_id),
  CONSTRAINT fk_aq_attempt FOREIGN KEY (attempt_id)
      REFERENCES quiz_attempts(id) ON DELETE CASCADE,
  CONSTRAINT fk_aq_question FOREIGN KEY (question_id)
      REFERENCES questions(id) ON DELETE RESTRICT,
  CONSTRAINT fk_aq_section FOREIGN KEY (section_id)
      REFERENCES exam_sections(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- One row per question the student has touched. Marks are written by
-- the server and never accepted from a request.
CREATE TABLE attempt_answers (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  attempt_id    INT NOT NULL,
  question_id   INT NOT NULL,

  -- "3" single, "1,3" multiple, "4.25" numerical.
  answer_value  VARCHAR(60) NULL,
  is_marked     TINYINT(1) NOT NULL DEFAULT 0,

  -- The real CBT palette has five states, and two of them differ only
  -- by whether the question was ever opened. Without this the app
  -- cannot tell "seen and left blank" from "never reached", which is
  -- the distinction a student uses to decide where to spend the last
  -- ten minutes.
  is_visited    TINYINT(1) NOT NULL DEFAULT 0,

  marks_awarded DECIMAL(6,2) NOT NULL DEFAULT 0,
  result        ENUM('correct','partial','wrong','unattempted')
                NOT NULL DEFAULT 'unattempted',

  answered_at   DATETIME NULL,

  UNIQUE KEY uq_answer (attempt_id, question_id),
  KEY idx_ans_attempt (attempt_id),
  CONSTRAINT fk_ans_attempt FOREIGN KEY (attempt_id)
      REFERENCES quiz_attempts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ==================================================================
--  Import and publish
-- ==================================================================

CREATE TABLE import_batches (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  filename       VARCHAR(255) NOT NULL,
  answer_file    VARCHAR(255) NULL,
  chapter_id     INT NULL,
  category       VARCHAR(60) NULL,
  parsed_count   INT NOT NULL DEFAULT 0,
  imported_count INT NOT NULL DEFAULT 0,
  skipped_count  INT NOT NULL DEFAULT 0,
  notes          TEXT NULL,
  created_by     VARCHAR(60) NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_batch_chapter (chapter_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Log of what the local copy has pushed to live. Only ever written on
-- the machine doing the publishing; on the server it stays empty.
CREATE TABLE publish_log (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  chapter_id   INT NULL,
  question_id  INT NULL,
  fingerprint  CHAR(40) NULL,
  remote_id    INT NULL,
  status       ENUM('sent','skipped','failed') NOT NULL DEFAULT 'sent',
  message      VARCHAR(255) NULL,
  published_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pub_chapter (chapter_id),
  KEY idx_pub_fingerprint (fingerprint)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ==================================================================
--  Settings
-- ==================================================================

-- Small key/value store for the handful of choices that belong to the
-- admin rather than to the code: whether results are shown to the
-- student straight away, the default practice length, and so on.
-- Anything with structure gets its own table instead.
CREATE TABLE app_settings (
  setting_key   VARCHAR(60) PRIMARY KEY,
  setting_value TEXT NULL,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                          ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO app_settings (setting_key, setting_value) VALUES
  ('show_result_to_student', '1'),
  ('show_solutions_after',   '1'),
  ('practice_default_count', '25'),
  ('practice_default_min',   '60'),
  ('institute_name',         'Physics Navigator');


-- ==================================================================
--  Seed
-- ==================================================================

-- Two starting patterns. Chapter practice is what the student gets by
-- default; the JEE Advanced one exists to prove the marking editor
-- handles a real scheme.
INSERT INTO exam_patterns (name, code, mode, duration_min, description) VALUES
  ('Chapter practice', 'practice_25', 'practice', 60,
   'Twenty-five questions from one chapter, +4 and -1.'),
  ('JEE Advanced Paper 2', 'jee_adv_p2', 'mock', 180,
   'Four sections with the real JEE Advanced marking.');

INSERT INTO exam_sections
  (pattern_id, section_no, name, question_type, question_count,
   marks_correct, marks_wrong, marks_unattempted, partial_scheme, sort_order)
VALUES
  (1, 1, 'Physics', 'single', 25, 4.00, -1.00, 0.00, 'none', 1),

  (2, 1, 'Section 1 — Single correct',    'single',    4, 3.00, -1.00, 0.00, 'none', 1),
  (2, 2, 'Section 2 — One or more',       'multiple',  3, 4.00, -2.00, 0.00, 'jee_adv_partial', 2),
  (2, 3, 'Section 3 — Numerical',         'numerical', 6, 4.00,  0.00, 0.00, 'none', 3),
  (2, 4, 'Section 4 — Passage',           'passage',   4, 3.00, -1.00, 0.00, 'none', 4);

-- First sign-in. Change the password immediately; this hash is public
-- knowledge because it is in the repository.
--   username: admin
--   password: changeme
INSERT INTO admin_users (username, password_hash, display_name, role) VALUES
  ('admin',
   '$2y$12$e0NRSDzC8Q9YKmYtT2DrsuJ3EBIVaqjGuMPmzXcCLQZjKPBrGkGCu',
   'Administrator', 'admin');