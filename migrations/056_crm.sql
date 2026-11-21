-- ------------------------------------------------------------------
--  056 — Enquiries, follow-up and admission (CRM)
--
--  Runs after 055, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/056_crm.sql
--
--  Phase 7 of the ERP plan. lib/Enquiry.php is the only reader and writer
--  of enquiries and enquiry_notes.
--
--  enquiries
--    Someone who asked about joining: walk-in, phone, the Contact page, a
--    referral. Their state (new, contacted, follow-up, demo class booked,
--    admitted, lost with a reason), the next follow-up day, a demo class,
--    who looks after them, and, once admitted, the student account made
--    from it. Personal data of people who are not students: one not
--    admitted is deleted after Privacy::ENQUIRY_MONTHS (Retention).
--  enquiry_notes
--    The story of an enquiry: notes, calls, and each change of state.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS enquiries (
  id                  INT AUTO_INCREMENT PRIMARY KEY,
  name                VARCHAR(80)   NOT NULL,
  phone               VARCHAR(15)   NULL,
  email               VARCHAR(160)  NULL,
  parent_name         VARCHAR(80)   NULL,
  course              VARCHAR(60)   NULL,
  batch_id            INT           NULL,
  source              ENUM('walk_in','phone','website','contact_form','referral','social','other') NOT NULL DEFAULT 'walk_in',
  status              ENUM('new','contacted','follow_up','demo','admitted','lost') NOT NULL DEFAULT 'new',
  next_follow_up      DATE          NULL,
  demo_at             DATETIME      NULL,
  lost_reason         VARCHAR(200)  NULL,
  branch_id           INT           NULL,
  assigned_to         INT           NULL,
  student_id          INT           NULL,
  contact_message_id  INT           NULL,
  created_by          INT           NULL,
  created_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_enq_status (status, next_follow_up),
  KEY idx_enq_branch (branch_id),
  KEY idx_enq_student (student_id),
  UNIQUE KEY uq_enq_message (contact_message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS enquiry_notes (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  enquiry_id  INT           NOT NULL,
  kind        ENUM('note','call','status') NOT NULL DEFAULT 'note',
  body        VARCHAR(2000) NOT NULL,
  staff_id    INT           NULL,
  created_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_en_enquiry (enquiry_id, id),
  CONSTRAINT fk_en_enquiry FOREIGN KEY (enquiry_id) REFERENCES enquiries (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
