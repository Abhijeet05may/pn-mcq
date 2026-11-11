-- ------------------------------------------------------------------
--  015 — Blocking guest students
--
--  Runs after 014, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/015_guest_blocks.sql
--
--  A guest has no account: only the name, phone and email typed into the
--  welcome form, copied onto each attempt. A block is therefore kept by
--  phone (its last ten digits, as Pattern::phoneKey() counts a guest) and
--  by email, and checked when a guest gives their details and when a test
--  starts (lib/Guest.php). A row may carry either or both. Signed-in
--  students are never blocked here; their account is switched off
--  instead.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS guest_blocks (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  phone_key   CHAR(10)     NULL,
  email       VARCHAR(160) NULL,

  -- The name the guest used, only so staff recognise the row later.
  name        VARCHAR(120) NOT NULL DEFAULT '',
  blocked_by  VARCHAR(60)  NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,

  UNIQUE KEY uq_gb_phone (phone_key),
  UNIQUE KEY uq_gb_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
