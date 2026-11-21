-- ------------------------------------------------------------------
--  060 — Report cards: a batch's term and a teacher's remark on each card
--
--  Runs after 059, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/060_report_cards.sql
--
--  Phase 4 of the ERP plan. lib/ReportCard.php is the only reader and
--  writer. A card itself is never stored: it is worked out on read from the
--  term's published class tests and offline tests, attendance and homework,
--  so a mark corrected at its source shows on the card.
--
--  report_terms
--    One term of one batch: its name, first and last day, a note printed on
--    every card, and when and by whom it was published (NULL: students and
--    parents see nothing yet).
--  report_remarks
--    A teacher's remark on one student's card for one term.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS report_terms (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  batch_id       INT           NOT NULL,
  title          VARCHAR(120)  NOT NULL,
  starts_on      DATE          NOT NULL,
  ends_on        DATE          NOT NULL,
  note           TEXT          NULL,
  created_by_id  INT           NULL,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  published_at   DATETIME      NULL,
  published_by   INT           NULL,
  KEY idx_rt_batch (batch_id, ends_on),
  CONSTRAINT fk_rt_batch FOREIGN KEY (batch_id) REFERENCES batches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS report_remarks (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  term_id        INT           NOT NULL,
  student_id     INT           NOT NULL,
  body           VARCHAR(1000) NOT NULL,
  written_by_id  INT           NULL,
  updated_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_rr_student (term_id, student_id),
  KEY idx_rr_student (student_id),
  CONSTRAINT fk_rr_term FOREIGN KEY (term_id) REFERENCES report_terms(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
