-- ------------------------------------------------------------------
--  055 — Institute fees
--
--  Runs after 054, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/055_fees.sql
--
--  Phase 6 of the ERP plan. lib/Fees.php is the only reader and writer of
--  these tables. Money is paise everywhere, as for plans. Paid plans
--  (users, lib/Plans.php) and institute fees stay apart.
--
--  fee_structures
--    A batch's fees: a title, a total and its instalments (JSON: label, due
--    date, paise). Applied to the batch, it makes each student's account.
--  student_fees, fee_installments
--    One student's account: what they owe, in instalments, and any
--    discount (taken off the last instalments first).
--  fee_payments
--    Money received, recorded by staff (cash, UPI, cheque, bank, card).
--    Never changed and never deleted: a mistake is put right by a reversal
--    (a row with the negative amount and reverses_id), with its own
--    receipt number. receipt_no is unique and numbered in order.
--  fee_counters
--    The next receipt number, taken under a lock.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS fee_structures (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  batch_id      INT           NOT NULL,
  title         VARCHAR(120)  NOT NULL,
  total_paise   INT           NOT NULL,
  installments  TEXT          NOT NULL,
  is_active     TINYINT(1)    NOT NULL DEFAULT 1,
  created_by    INT           NULL,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_fs_batch (batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS student_fees (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  student_id      INT           NOT NULL,
  structure_id    INT           NULL,
  batch_id        INT           NULL,
  title           VARCHAR(120)  NOT NULL,
  total_paise     INT           NOT NULL,
  discount_paise  INT           NOT NULL DEFAULT 0,
  discount_note   VARCHAR(200)  NULL,
  status          ENUM('open','closed') NOT NULL DEFAULT 'open',
  created_by      INT           NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_sf_student (student_id),
  UNIQUE KEY uq_sf_structure (student_id, structure_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fee_installments (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  student_fee_id  INT          NOT NULL,
  label           VARCHAR(80)  NOT NULL,
  due_on          DATE         NOT NULL,
  amount_paise    INT          NOT NULL,
  KEY idx_fi_fee (student_fee_id, due_on),
  KEY idx_fi_due (due_on),
  CONSTRAINT fk_fi_fee FOREIGN KEY (student_fee_id) REFERENCES student_fees (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fee_payments (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  student_fee_id  INT           NOT NULL,
  student_id      INT           NOT NULL,
  receipt_no      VARCHAR(24)   NOT NULL,
  amount_paise    INT           NOT NULL,
  method          ENUM('cash','upi','cheque','bank','card','other') NOT NULL DEFAULT 'cash',
  reference       VARCHAR(80)   NULL,
  paid_on         DATE          NOT NULL,
  note            VARCHAR(255)  NULL,
  reverses_id     INT           NULL,
  recorded_by     INT           NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_fp_receipt (receipt_no),
  UNIQUE KEY uq_fp_reverses (reverses_id),
  KEY idx_fp_fee (student_fee_id),
  KEY idx_fp_student (student_id, paid_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fee_counters (
  name   VARCHAR(20) NOT NULL PRIMARY KEY,
  value  INT         NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
