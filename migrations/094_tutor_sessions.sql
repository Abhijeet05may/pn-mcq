-- ------------------------------------------------------------------
--  094 — Teacher users' signed-in devices and sign-in history
--
--  Runs after 093, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/094_tutor_sessions.sql
--
--  tutor_sessions: each device a teacher user is signed in on (a hash of
--  the session id, never the id), its sign-in IP and the IP it was last
--  seen from; at most the setting tutor_devices (2) at once.
--  tutor_logins: each sign-in, with its IP, device and way in, kept for
--  Privacy::LOGIN_RECORD_DAYS. lib/TutorSession.php is the only reader
--  and writer of both; both go with the account.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS tutor_sessions (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  tutor_id        INT           NOT NULL,
  session_hash    CHAR(64)      NOT NULL,
  device          VARCHAR(160)  NULL,
  ip_address      VARCHAR(45)   NULL,
  last_ip         VARCHAR(45)   NULL,
  method          VARCHAR(12)   NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_tutor_session (session_hash),
  KEY idx_tutor_sessions (tutor_id, last_seen_at),
  CONSTRAINT fk_tsess_tutor FOREIGN KEY (tutor_id) REFERENCES tutors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tutor_logins (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  tutor_id        INT           NOT NULL,
  ip_address      VARCHAR(45)   NULL,
  device          VARCHAR(160)  NULL,
  method          VARCHAR(12)   NULL,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_tlogin_tutor (tutor_id, created_at),
  KEY idx_tlogin_created (created_at),
  CONSTRAINT fk_tlogin_tutor FOREIGN KEY (tutor_id) REFERENCES tutors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
