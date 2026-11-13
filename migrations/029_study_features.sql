-- ------------------------------------------------------------------
--  029 — Daily revision, mistake types, course, leaderboard name,
--        notifications
--
--  Runs after 028, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/029_study_features.sql
--
--  quiz_attempts.mode 'daily': the day's revision set of ten questions
--  (lib/DailySet.php), each marked and explained the moment it is
--  answered. It is not a test: it does not count against "tests".
--
--  attempt_answers.mistake_type: what the student says went wrong with
--  a wrong answer (careless, concept, calculation, time). Never read by
--  marking.
--
--  students.course: the exam the student is preparing for, for the
--  countdown and the pace meter. students.show_on_leaderboard: 1 when
--  the student agrees to their first name, initial and city being shown
--  in the top ten; 0 shows "A student".
--
--  notifications: news for one account, shown under the bell and as a
--  popup once (shown_at), read when opened (read_at). (kind, ref) is
--  unique per student so a piece of news is never added twice. Read
--  through lib/Notices.php.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE quiz_attempts
  MODIFY mode ENUM('practice','mock','daily') NOT NULL DEFAULT 'practice';

ALTER TABLE attempt_answers
  ADD COLUMN IF NOT EXISTS mistake_type ENUM('careless','concept','calculation','time') NULL AFTER confidence;

ALTER TABLE students
  ADD COLUMN IF NOT EXISTS course VARCHAR(60) NULL,
  ADD COLUMN IF NOT EXISTS show_on_leaderboard TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS notifications (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  student_id  INT          NOT NULL,
  kind        VARCHAR(30)  NOT NULL,
  ref         VARCHAR(60)  NOT NULL,
  title       VARCHAR(160) NOT NULL,
  body        VARCHAR(400) NULL,
  link        VARCHAR(255) NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  shown_at    DATETIME     NULL,
  read_at     DATETIME     NULL,
  UNIQUE KEY uq_notice (student_id, kind, ref),
  KEY idx_notice_student (student_id, read_at, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
