-- ------------------------------------------------------------------
--  031 — Contact messages and the blog
--
--  Runs after 030, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/031_contact_and_blog.sql
--
--  contact_messages: what someone sent from the public Contact page
--  (lib/ContactMessage.php). Personal data: read and answered in admin/
--  only (admin/messages.php), never under qbank/. Deleted by Retention
--  after Privacy::CONTACT_MONTHS. ip_address is kept for abuse checks and
--  cleared with the message. student_id is set when the sender was
--  signed in.
--
--  blog_posts: articles on the public blog (lib/Blog.php), written by
--  an admin in admin/blog.php. body is the blog's own small Markdown
--  (headings, lists, links, pictures, quotes, maths), turned into HTML
--  only by Blog::render(), which escapes everything else. A draft is
--  never shown outside admin/. slug is the post's address: blog/<slug>.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS contact_messages (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  topic        VARCHAR(30)  NOT NULL DEFAULT 'general',
  name         VARCHAR(80)  NOT NULL,
  email        VARCHAR(160) NULL,
  phone        VARCHAR(10)  NULL,
  message      TEXT         NOT NULL,
  status       ENUM('new','read','replied') NOT NULL DEFAULT 'new',
  student_id   INT          NULL,
  ip_address   VARCHAR(45)  NULL,
  staff_note   VARCHAR(500) NULL,
  handled_by   VARCHAR(120) NULL,
  handled_at   DATETIME     NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_contact_status (status, created_at),
  KEY idx_contact_ip (ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS blog_posts (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  slug          VARCHAR(120) NOT NULL,
  title         VARCHAR(160) NOT NULL,
  summary       VARCHAR(300) NOT NULL DEFAULT '',
  body          MEDIUMTEXT   NOT NULL,
  category      VARCHAR(60)  NOT NULL DEFAULT '',
  cover_image   VARCHAR(255) NULL,
  author_name   VARCHAR(120) NOT NULL DEFAULT '',
  status        ENUM('draft','published') NOT NULL DEFAULT 'draft',
  published_at  DATETIME     NULL,
  created_by    VARCHAR(120) NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_blog_slug (slug),
  KEY idx_blog_list (status, published_at),
  KEY idx_blog_category (category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
