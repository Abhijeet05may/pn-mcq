-- ------------------------------------------------------------------
--  081 — Teachers' lectures with review, and how much was watched
--
--  Runs after 080, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/081_lecture_review.sql
--
--  Phase 16 of the ERP plan (decisions F73-F76).
--
--  lectures (lib/Lectures.php)
--    A teacher's lecture waits ('pending') until an admin approves it or
--    sends it back ('rejected', with review_note). duration_sec is the
--    length the first player reported, for staff to read.
--  lecture_views (lib/Lectures.php)
--    One row per student and lecture, made when the student opens it.
--    pieces is one character per ten seconds of the video, '1' once that
--    piece was played through (skipping ahead marks nothing). percent is
--    worked out from it on each save; completed_at is set at 90%.
--    position_sec is where they stopped, for "Continue from". Goes with
--    its lecture or its student's row.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE lectures
  MODIFY COLUMN status ENUM('published','hidden','pending','rejected') NOT NULL DEFAULT 'published';

ALTER TABLE lectures
  ADD COLUMN IF NOT EXISTS duration_sec INT          NULL AFTER video_ref,
  ADD COLUMN IF NOT EXISTS review_note  VARCHAR(500) NULL AFTER status,
  ADD COLUMN IF NOT EXISTS reviewed_by  INT          NULL AFTER review_note,
  ADD COLUMN IF NOT EXISTS reviewed_at  DATETIME     NULL AFTER reviewed_by,
  ADD INDEX IF NOT EXISTS idx_lec_by (created_by, status);

CREATE TABLE IF NOT EXISTS lecture_views (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  lecture_id    INT           NOT NULL,
  student_id    INT           NOT NULL,
  pieces        VARCHAR(2160) CHARACTER SET ascii NOT NULL DEFAULT '',
  duration_sec  INT           NULL,
  seen_sec      INT           NOT NULL DEFAULT 0,
  percent       TINYINT       NOT NULL DEFAULT 0,
  position_sec  INT           NOT NULL DEFAULT 0,
  completed_at  DATETIME      NULL,
  first_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_lv (lecture_id, student_id),
  KEY idx_lv_student (student_id),
  CONSTRAINT fk_lv_lecture FOREIGN KEY (lecture_id) REFERENCES lectures(id) ON DELETE CASCADE,
  CONSTRAINT fk_lv_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
