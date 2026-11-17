-- ------------------------------------------------------------------
--  039 — Staff security: every sign-in kept, a lock, an email code
--
--  Runs after 038, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/039_staff_security.sql
--
--  Owner's request (Nov 2026): the super admin sees every staff sign-in
--  and every failed try with its IP, a tab per account; five wrong tries
--  lock an account for thirty minutes, opened sooner only by the super
--  admin; the super admin is emailed at every sign-in; staff sign in
--  with a code sent to their own email.
--
--  staff_logins       one row per try, and per lock and unlock. Never
--                     emptied by a schedule: only the super admin
--                     deletes it (lib/StaffLogin.php). No password is
--                     ever stored, right or wrong.
--  staff_log_purges   who deleted which history, when, how many rows.
--                     Nothing in the app deletes from it.
--  staff_recovery_codes  a super admin's one-time codes for when the
--                     email code does not arrive; a hash only.
--  admin_users
--    email            where the account's sign-in code goes
--    locked_until     set at five wrong tries (editors and admins)
--  otp_codes.purpose  'staff', the staff sign-in code
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS staff_logins (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  admin_user_id  INT          NULL,
  username_tried VARCHAR(60)  NOT NULL,
  result         ENUM('ok','code_sent','wrong_password','wrong_code','no_account','disabled',
                      'wrong_door','locked','lock_set','unlocked','no_email') NOT NULL,
  door           ENUM('staff','super') NULL,
  ip_address     VARCHAR(45)  NOT NULL DEFAULT '',
  user_agent     VARCHAR(255) NULL,
  new_ip         TINYINT(1)   NOT NULL DEFAULT 0,
  note           VARCHAR(160) NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_slog_user (admin_user_id, created_at),
  KEY idx_slog_created (created_at),
  KEY idx_slog_ip (ip_address, created_at),
  KEY idx_slog_result (result, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_log_purges (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  by_admin_id   INT          NULL,
  by_name       VARCHAR(120) NOT NULL,
  scope         VARCHAR(255) NOT NULL,
  rows_deleted  INT          NOT NULL DEFAULT 0,
  ip_address    VARCHAR(45)  NOT NULL DEFAULT '',
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_spurge_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_recovery_codes (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  admin_user_id INT          NOT NULL,
  code_hash     CHAR(64)     NOT NULL,
  used_at       DATETIME     NULL,
  used_ip       VARCHAR(45)  NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_srec_user (admin_user_id, used_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE admin_users
  ADD COLUMN IF NOT EXISTS email        VARCHAR(190) NULL AFTER display_name,
  ADD COLUMN IF NOT EXISTS locked_until DATETIME     NULL AFTER last_login_at;

ALTER TABLE otp_codes
  MODIFY purpose ENUM('guest','signup','login','reset','verify','staff') NOT NULL;
