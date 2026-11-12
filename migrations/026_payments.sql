-- ------------------------------------------------------------------
--  026 — Online payments for plans (Razorpay or PayU)
--
--  Runs after 025, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/026_payments.sql
--
--  One row per attempt to pay (lib/Payments.php). order_ref is ours and
--  is what the gateway sends back; the plan starts only when the server
--  itself has checked the gateway's signature, from the student's return
--  or from the gateway's webhook, whichever comes first, and only once
--  (status 'paid' is set in the same transaction that starts the plan).
--  The amount is checked against amount_paise, so a changed amount is
--  never accepted. No card, UPI or bank detail is ever stored.
--
--  The gateway keys are not here: the admin saves them on
--  admin/payment_settings.php, encrypted (lib/Secret.php).
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS payments (
  id                  INT AUTO_INCREMENT PRIMARY KEY,
  order_ref           VARCHAR(40)  NOT NULL,
  student_id          INT          NOT NULL,
  plan_id             INT          NOT NULL,
  list_paise          INT          NOT NULL,
  amount_paise        INT          NOT NULL,
  coupon_id           INT          NULL,
  gateway             ENUM('razorpay','payu') NOT NULL,
  mode                ENUM('test','live') NOT NULL,
  gateway_ref         VARCHAR(80)  NULL,
  gateway_payment_id  VARCHAR(80)  NULL,
  status              ENUM('created','paid','failed','refunded') NOT NULL DEFAULT 'created',
  purchase_id         INT          NULL,
  error               VARCHAR(255) NULL,
  note                VARCHAR(255) NULL,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paid_at             DATETIME     NULL,
  updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_payment_ref (order_ref),
  UNIQUE KEY uq_gateway_payment (gateway, gateway_payment_id),
  KEY idx_payment_student (student_id, created_at),
  KEY idx_payment_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
