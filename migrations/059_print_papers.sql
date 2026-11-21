-- ------------------------------------------------------------------
--  059 — Paper builder: papers to print (DPP, practice and test papers)
--
--  Runs after 058, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/059_print_papers.sql
--
--  Phase 4 of the ERP plan. lib/PrintPaper.php is the only reader and
--  writer. One engine for three kinds of people: an editor or admin makes a
--  DPP or practice paper from the bank (qbank/), a teacher makes their own
--  from the bank and their own question pool (teacher/). A paper is printed
--  from the browser (Save as PDF); nothing here is shown to students.
--
--  print_papers
--    Who made it, what kind (dpp, practice, test), its title, the name at its
--    head, its time, instructions, and whether marks are printed beside each
--    question.
--  print_paper_items
--    The questions in order, each from the bank (bank_question_id) or the
--    teacher's own pool (pool_question_id), with its section heading and
--    marks.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS print_papers (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  owner_id       INT           NOT NULL,
  kind           ENUM('dpp','practice','test') NOT NULL DEFAULT 'test',
  title          VARCHAR(160)  NOT NULL,
  header_name    VARCHAR(160)  NULL,
  duration_min   INT           NULL,
  instructions   TEXT          NULL,
  show_marks     TINYINT(1)    NOT NULL DEFAULT 1,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_pp_owner (owner_id, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS print_paper_items (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  paper_id         INT           NOT NULL,
  pos              INT           NOT NULL DEFAULT 0,
  section          VARCHAR(80)   NOT NULL DEFAULT '',
  marks            DECIMAL(6,2)  NULL,
  bank_question_id INT           NULL,
  pool_question_id INT           NULL,
  UNIQUE KEY uq_ppi_bank (paper_id, bank_question_id),
  UNIQUE KEY uq_ppi_pool (paper_id, pool_question_id),
  KEY idx_ppi_paper (paper_id, pos),
  CONSTRAINT fk_ppi_paper FOREIGN KEY (paper_id) REFERENCES print_papers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
