-- ------------------------------------------------------------------
--  022 — A guest's result link
--
--  Runs after 021, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/022_result_links.sql
--
--  A guest has no account, so once the browser closes their result was
--  gone. Each finished guest paper (with an email or a mobile given) now
--  gets a link, emailed and shown on the result page. Opening it asks for
--  the name and the email or mobile used on the paper (lib/ResultLink.php).
--
--  The link's secret is stored twice, neither readable from the database
--  alone: a SHA-256 hash to find the row, and a copy encrypted with
--  APP_KEY so the result page can show the link again. Five wrong answers
--  lock a link for half an hour. A guest with a live link is kept out of
--  the 24-month clean-up (Guest::staleKeys()) until they delete their
--  details from the result page or ask the institute; that revokes it.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS result_links (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  attempt_id     INT          NOT NULL,
  token_hash     CHAR(64)     NOT NULL,
  token_enc      VARCHAR(255) NOT NULL,
  fail_count     TINYINT      NOT NULL DEFAULT 0,
  locked_until   DATETIME     NULL,
  open_count     INT          NOT NULL DEFAULT 0,
  last_opened_at DATETIME     NULL,
  revoked_at     DATETIME     NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_result_link_attempt (attempt_id),
  UNIQUE KEY uq_result_link_token (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
