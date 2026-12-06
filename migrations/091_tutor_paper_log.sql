-- ------------------------------------------------------------------
--  091 — Teacher users' papers counted when made, not while kept
--
--  Runs after 090, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/091_tutor_paper_log.sql
--
--  A teacher user's papers a month were counted from print_papers, so a
--  paper made, printed and deleted gave its place back and the monthly
--  limit could be passed without end. Each paper made is now a line
--  here (lib/Tutor.php is the only reader and writer), kept when the
--  paper is deleted, and the month's papers are counted from it. Gone
--  with the teacher's account.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS tutor_paper_log (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  tutor_id        INT           NOT NULL,
  paper_id        INT           NOT NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_tpl_paper (paper_id),
  KEY idx_tpl_tutor (tutor_id, created_at),
  CONSTRAINT fk_tpl_tutor FOREIGN KEY (tutor_id) REFERENCES tutors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The papers already made, so this month's count does not start again at nought.
INSERT IGNORE INTO tutor_paper_log (tutor_id, paper_id, created_at)
SELECT p.owner_id, p.id, p.created_at
  FROM print_papers p JOIN tutors t ON t.id = p.owner_id
 WHERE p.owner_kind = 'tutor';
