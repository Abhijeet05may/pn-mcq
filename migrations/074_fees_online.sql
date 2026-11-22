-- ------------------------------------------------------------------
--  074 — Institute fees paid online
--
--  Runs after 073, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/074_fees_online.sql
--
--  Phase 13.1 of the plan (FULL_PLATFORM_PLAN.md, decisions F46, F47). A
--  student or a parent pays an instalment through the same gateway and the
--  same payments table as a plan (lib/Payments.php). The money is recorded
--  as an ordinary fee payment (lib/Fees.php) only after the gateway's
--  signature and the amount are checked, with the next receipt number of
--  the same series.
--
--  payments.student_fee_id, payer_kind, payer_id
--    A fee payment's row: which fee account, and who paid (the student, or
--    a parent of theirs). student_id and plan_id stay NULL on it, so every
--    page that reads plan payments leaves it out.
--  fee_payments.payment_id
--    The online payment a fee payment came from; unique, so one gateway
--    payment can never give two receipts.
--  fee_payments.method gains 'online'.
-- ------------------------------------------------------------------

ALTER TABLE payments
  ADD COLUMN IF NOT EXISTS student_fee_id INT NULL AFTER product_id,
  ADD COLUMN IF NOT EXISTS payer_kind ENUM('student','parent') NULL AFTER student_fee_id,
  ADD COLUMN IF NOT EXISTS payer_id INT NULL AFTER payer_kind,
  ADD KEY IF NOT EXISTS idx_pay_fee (student_fee_id);

ALTER TABLE fee_payments
  ADD COLUMN IF NOT EXISTS payment_id INT NULL AFTER reverses_id,
  ADD UNIQUE KEY IF NOT EXISTS uq_fp_payment (payment_id),
  MODIFY method ENUM('cash','upi','cheque','bank','card','other','online') NOT NULL DEFAULT 'cash';
