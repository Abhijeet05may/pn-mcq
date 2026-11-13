-- ------------------------------------------------------------------
--  028 — Posters for the students' carousel
--
--  Runs after 027, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/028_posters.sql
--
--  posters: a picture at the top of the students' dashboard and their
--  practice and mock pages, set by staff in admin/posters.php. A wide
--  picture (4:1) and, if given, a phone picture (2:1); a title, which is
--  the picture's text for screen readers; where a tap goes; who sees it
--  (institute students, users with their own account, guests); and
--  between which dates. Pictures are stored under uploads/posters/ with
--  names we make. Read through lib/Posters.php.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS posters (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  title         VARCHAR(120) NOT NULL,
  image         VARCHAR(255) NOT NULL,
  image_mobile  VARCHAR(255) NULL,
  link_url      VARCHAR(500) NULL,
  audience      SET('student','user','guest') NOT NULL DEFAULT 'student,user,guest',
  starts_at     DATETIME     NULL,
  ends_at       DATETIME     NULL,
  sort_order    INT          NOT NULL DEFAULT 0,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_by    VARCHAR(120) NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_poster_show (is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
