-- ------------------------------------------------------------------
--  075 — Late fees
--
--  Runs after 074, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/075_late_fees.sql
--
--  Phase 13.2 of the plan (FULL_PLATFORM_PLAN.md, decision F48). A fixed
--  late fee, once per instalment, a set number of days after its due date
--  while money is still owed on it, up to a most per account. lib/Fees.php
--  stays the only reader and writer of these tables.
--
--  fee_structures / student_fees: late_grace_days, late_fee_paise,
--  late_cap_paise
--    The rule. A structure's is copied to each account made from it, so
--    changing the structure changes no account already made (as with the
--    amounts); an account's own rule can be changed on its page. NULL or 0
--    late_fee_paise: no late fee. NULL cap: no most.
--  fee_charges
--    A late fee charged on an instalment (kind 'late', once per instalment)
--    and its waiver (kind 'waiver', the same amount negative, once, with a
--    reason). Never changed or deleted, like payments.
-- ------------------------------------------------------------------

ALTER TABLE fee_structures
  ADD COLUMN IF NOT EXISTS late_grace_days SMALLINT NULL,
  ADD COLUMN IF NOT EXISTS late_fee_paise  INT      NULL,
  ADD COLUMN IF NOT EXISTS late_cap_paise  INT      NULL;

ALTER TABLE student_fees
  ADD COLUMN IF NOT EXISTS late_grace_days SMALLINT NULL,
  ADD COLUMN IF NOT EXISTS late_fee_paise  INT      NULL,
  ADD COLUMN IF NOT EXISTS late_cap_paise  INT      NULL;

CREATE TABLE IF NOT EXISTS fee_charges (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  student_fee_id  INT          NOT NULL,
  installment_id  INT          NOT NULL,
  kind            ENUM('late','waiver') NOT NULL,
  amount_paise    INT          NOT NULL,
  reason          VARCHAR(255) NULL,
  charged_on      DATE         NOT NULL,
  created_by      INT          NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_fc_installment (installment_id, kind),
  KEY idx_fc_fee (student_fee_id),
  CONSTRAINT fk_fc_fee FOREIGN KEY (student_fee_id) REFERENCES student_fees (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
