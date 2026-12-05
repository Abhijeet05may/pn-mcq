-- ------------------------------------------------------------------
--  089 — Full mock tests uploaded from a file
--
--  Runs after 088, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/089_mock_uploads.sql
--
--  An uploaded mock paper (lib/MockPaper.php is the only reader and
--  writer) is a fixed paper: every student gets the same questions in
--  the same order. Its exam_patterns row (mode 'mock') carries the name,
--  course, time, schedule and sections, so the student lists, the test
--  screen, marking, results and challenges work as for any mock.
--
--  Each question is a private copy in questions (source 'mock',
--  is_active 0) that belongs to one paper only: never in the bank's
--  pages, never dealt to practice or another paper, and two papers never
--  share one, even when the same file is uploaded twice (owner's choice,
--  6 Dec 2026). mock_paper_questions holds the order.
-- ------------------------------------------------------------------

ALTER TABLE questions
  MODIFY source ENUM('manual','docx','ai','teacher','mock') NULL;

ALTER TABLE questions_trash
  MODIFY source ENUM('manual','docx','ai','teacher','mock') NULL;

CREATE TABLE IF NOT EXISTS mock_papers (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  pattern_id      INT           NOT NULL,
  created_by      INT           NULL,
  published_at    DATETIME      NULL,
  published_by    INT           NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_mock_pattern (pattern_id),
  CONSTRAINT fk_mock_pattern FOREIGN KEY (pattern_id) REFERENCES exam_patterns(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per file added to a paper: its subject and where it came from.
CREATE TABLE IF NOT EXISTS mock_paper_files (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  mock_paper_id   INT           NOT NULL,
  subject_id      INT           NULL,
  filename        VARCHAR(255)  NOT NULL DEFAULT '',
  question_count  INT           NOT NULL DEFAULT 0,
  sort_order      INT           NOT NULL DEFAULT 0,
  uploaded_by     INT           NULL,
  uploaded_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_mpf_paper (mock_paper_id, sort_order),
  CONSTRAINT fk_mpf_paper FOREIGN KEY (mock_paper_id) REFERENCES mock_papers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The paper's questions, in order. A question belongs to one paper only.
CREATE TABLE IF NOT EXISTS mock_paper_questions (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  mock_paper_id   INT           NOT NULL,
  file_id         INT           NOT NULL,
  section_id      INT           NOT NULL,
  question_id     INT           NOT NULL,
  position        INT           NOT NULL DEFAULT 0,
  UNIQUE KEY uq_mpq_question (question_id),
  KEY idx_mpq_paper (mock_paper_id, position),
  CONSTRAINT fk_mpq_paper FOREIGN KEY (mock_paper_id) REFERENCES mock_papers(id) ON DELETE CASCADE,
  CONSTRAINT fk_mpq_file FOREIGN KEY (file_id) REFERENCES mock_paper_files(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
