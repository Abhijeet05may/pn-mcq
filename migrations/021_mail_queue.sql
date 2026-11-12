-- ------------------------------------------------------------------
--  021 — Emails go through a queue; people can stop the optional ones
--
--  Runs after 020, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/021_mail_queue.sql
--
--  A page that has news for someone (a doubt answered, a result) puts a
--  row in mail_queue and carries on; cron/mail.php sends what is due every
--  few minutes, retries a failure twice, and leaves a page never waiting
--  on the mail server. Sign-in codes are not queued: they go at once.
--
--  (kind, ref, to_email) is unique, so the same news is never queued twice
--  for one address ("mock:12" for the paper that opened, "doubt:40").
--
--  mail_optouts holds who asked to stop which kind ("all" = every optional
--  one). Rows are by address, so a guest or a parent can stop without an
--  account. Lib: lib/Notify.php, the only reader and writer of both.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS mail_queue (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  to_email    VARCHAR(160) NOT NULL,
  kind        VARCHAR(40)  NOT NULL,
  ref         VARCHAR(80)  NULL,
  subject     VARCHAR(200) NOT NULL,
  body_text   MEDIUMTEXT   NOT NULL,
  body_html   MEDIUMTEXT   NULL,
  status      ENUM('queued','sent','failed') NOT NULL DEFAULT 'queued',
  tries       TINYINT      NOT NULL DEFAULT 0,
  last_error  VARCHAR(255) NULL,
  send_after  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at     DATETIME     NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_mail_once (kind, ref, to_email),
  KEY idx_mail_due (status, send_after),
  KEY idx_mail_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mail_optouts (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  email       VARCHAR(160) NOT NULL,
  kind        VARCHAR(40)  NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_optout (email, kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
