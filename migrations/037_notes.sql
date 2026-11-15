-- ------------------------------------------------------------------
--  037 — Study notes
--
--  Runs after 036, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/037_notes.sql
--
--  Staff (editors and admins) upload notes, filed in a tree of their
--  own: section (Physics) > category (NEET, Class 11) > chapter > note.
--  The tree is separate from the question bank's subjects, courses and
--  chapters because staff, not only the super admin, shape it; a notes
--  chapter may point at a bank chapter (chapter_id) so a note can offer
--  practice of the same chapter. lib/Notes.php is the only reader and
--  writer of these tables.
--
--  A note's file sits in uploads/notes/, which is never served directly:
--  every read goes through PHP, which checks the setting notes_enabled
--  (super admin, off until switched on) and the Feature access value
--  "notes" (institute students and paid plans; this gives every existing
--  plan its column, as a plan made later gets from an institute student).
--
--  note_views keeps who opened which note and when, for "recently
--  viewed" and the count on the staff list. It names a student, so
--  erasing an account deletes its rows.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS note_sections (
  id          INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(80)  NOT NULL,
  colour      VARCHAR(20)  NOT NULL DEFAULT 'blue',
  sort_order  INT          NOT NULL DEFAULT 0,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_note_section_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS note_categories (
  id          INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
  section_id  INT          NOT NULL,
  name        VARCHAR(80)  NOT NULL,
  sort_order  INT          NOT NULL DEFAULT 0,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_note_category_name (section_id, name),
  CONSTRAINT fk_note_category_section FOREIGN KEY (section_id) REFERENCES note_sections(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS note_chapters (
  id          INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
  category_id INT          NOT NULL,
  name        VARCHAR(120) NOT NULL,
  chapter_id  INT          NULL,
  sort_order  INT          NOT NULL DEFAULT 0,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_note_chapter_name (category_id, name),
  KEY idx_note_chapter_bank (chapter_id),
  CONSTRAINT fk_note_chapter_category FOREIGN KEY (category_id) REFERENCES note_categories(id),
  CONSTRAINT fk_note_chapter_bank FOREIGN KEY (chapter_id) REFERENCES chapters(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notes (
  id              INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
  note_chapter_id INT          NOT NULL,
  title           VARCHAR(160) NOT NULL,
  description     VARCHAR(500) NOT NULL DEFAULT '',
  file_path       VARCHAR(255) NOT NULL,
  file_name       VARCHAR(160) NOT NULL,
  file_ext        VARCHAR(8)   NOT NULL,
  file_bytes      INT UNSIGNED NOT NULL DEFAULT 0,
  thumb_path      VARCHAR(255) NULL,
  thumb_source    ENUM('upload','pdf','ai') NULL,
  allow_download  TINYINT(1)   NOT NULL DEFAULT 0,
  is_active       TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order      INT          NOT NULL DEFAULT 0,
  views           INT UNSIGNED NOT NULL DEFAULT 0,
  created_by      VARCHAR(120) NULL,
  updated_by      VARCHAR(120) NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_note_chapter (note_chapter_id, is_active, sort_order),
  CONSTRAINT fk_note_note_chapter FOREIGN KEY (note_chapter_id) REFERENCES note_chapters(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS note_views (
  id          INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
  note_id     INT          NOT NULL,
  student_id  INT          NOT NULL,
  viewed_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_note_view (note_id, student_id),
  KEY idx_note_view_student (student_id, viewed_at),
  CONSTRAINT fk_note_view_note FOREIGN KEY (note_id) REFERENCES notes(id) ON DELETE CASCADE,
  CONSTRAINT fk_note_view_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO feature_access (audience, feature, value, updated_by)
SELECT CONCAT('plan:', p.id), 'notes', 1, 'migration 037'
  FROM plans p
 WHERE NOT EXISTS (SELECT 1 FROM feature_access f WHERE f.audience = CONCAT('plan:', p.id) AND f.feature = 'notes');
