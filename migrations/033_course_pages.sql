-- ------------------------------------------------------------------
--  033 — Course pages: one public page per course
--
--  Runs after 032, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/033_course_pages.sql
--
--  Each course (032) may have one page on the public site, at
--  courses/<slug>, written by an admin or the super admin
--  (admin/course_pages.php). It is what a copy installed for another
--  institute shows in place of the original exam-pattern pages. Read and
--  written only through lib/CoursePage.php.
--
--  Joined to the course by id, so renaming a course keeps its page.
--  Deleting a course (allowed only when nothing uses it) deletes its page.
--
--  body is the blog's own Markdown (Blog::render()). facts and faq are
--  JSON lists of [label, value] and [question, answer]. A page is
--  published only with checked_on set: whoever publishes it says the
--  exam facts on it were checked that day, and the page prints it.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS course_pages (
  course_id     INT          NOT NULL PRIMARY KEY,
  slug          VARCHAR(100) NOT NULL,
  headline      VARCHAR(160) NOT NULL,
  summary       VARCHAR(300) NOT NULL DEFAULT '',
  body          MEDIUMTEXT   NOT NULL,
  facts         TEXT         NULL,
  faq           TEXT         NULL,
  official_url  VARCHAR(255) NULL,
  checked_on    DATE         NULL,
  status        ENUM('draft','published') NOT NULL DEFAULT 'draft',
  updated_by    VARCHAR(120) NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_course_page_slug (slug),
  KEY idx_course_page_status (status),
  CONSTRAINT fk_course_page_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
