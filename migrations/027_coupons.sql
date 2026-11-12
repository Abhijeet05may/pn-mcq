-- ------------------------------------------------------------------
--  027 — Coupon codes and redeem codes for plans
--
--  Runs after 026, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/027_coupons.sql
--
--  coupons: an offer code typed at checkout: a percentage or an amount
--  off, for some plans or all, between two dates, a number of times in
--  all and per student. A use is counted only when its payment is paid
--  (coupon_uses). A coupon that brings the price to nothing starts the
--  plan with no payment.
--
--  redeem_codes: one code, one plan, once, for a gift or a scholarship.
--  Only a SHA-256 hash of the code is kept, and its last four characters
--  to tell codes apart; the codes themselves are shown once, when made.
--  Read through lib/Coupons.php.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS coupons (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  code         VARCHAR(30)  NOT NULL,
  kind         ENUM('percent','flat') NOT NULL,
  value        INT          NOT NULL,
  plan_ids     VARCHAR(255) NULL,
  starts_at    DATETIME     NULL,
  ends_at      DATETIME     NULL,
  max_uses     INT          NULL,
  per_student  INT          NOT NULL DEFAULT 1,
  is_active    TINYINT(1)   NOT NULL DEFAULT 1,
  note         VARCHAR(255) NULL,
  created_by   VARCHAR(120) NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_coupon_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS coupon_uses (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  coupon_id    INT      NOT NULL,
  student_id   INT      NOT NULL,
  payment_id   INT      NULL,
  purchase_id  INT      NULL,
  saved_paise  INT      NOT NULL DEFAULT 0,
  used_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_coupon_use (coupon_id, student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS redeem_codes (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  code_hash    CHAR(64)     NOT NULL,
  code_hint    VARCHAR(8)   NOT NULL,
  plan_id      INT          NOT NULL,
  days         INT          NULL,
  batch_label  VARCHAR(80)  NULL,
  expires_at   DATETIME     NULL,
  used_by      INT          NULL,
  used_at      DATETIME     NULL,
  revoked_at   DATETIME     NULL,
  created_by   VARCHAR(120) NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_redeem_hash (code_hash),
  KEY idx_redeem_batch (batch_label)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
