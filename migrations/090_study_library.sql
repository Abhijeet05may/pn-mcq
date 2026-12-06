-- ------------------------------------------------------------------
--  090 — The study library by class: class or exam > subject > chapter
--
--  Runs after 089, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/090_study_library.sql
--
--  Owner's request of 6 Dec 2026. lib/Notes.php stays the only reader
--  and writer of these tables.
--
--  The tree turns round. Until now it was subject > class or exam >
--  chapter (Physics > NEET > Gravitation). From here:
--    note_sections    a class or exam (Class 8, NEET), the top
--    note_categories  a subject inside it (Physics), with the colour
--                     its notes' covers wear (note_categories.colour)
--    note_chapters    a chapter inside the subject, as before
--  Every existing category becomes the same folder the other way up:
--  "Physics > NEET" becomes "NEET > Physics", keeping its id, so its
--  chapters and files stay where they are. A teacher product's notes
--  sections move to the classes their subjects were filed under.
--  Guarded by the setting notes_tree_090, so a second run turns nothing.
--
--  note_class_batches  the batches a class is for. A class with none is
--                      for everyone who may read notes; with some, only
--                      the students of those batches see it. Every batch
--                      of Class 8 sees the same files.
--
--  notes
--    category_id   the subject a file is in (every file; the chapter's
--                  subject when it has one)
--    note_chapter_id  now NULL for a syllabus or reference filed under
--                  the subject alone
--    key_file_*    a worksheet's answer key, uploaded and shown with it
-- ------------------------------------------------------------------

ALTER TABLE note_categories
  ADD COLUMN IF NOT EXISTS colour VARCHAR(20) NOT NULL DEFAULT 'blue' AFTER name;

ALTER TABLE notes
  MODIFY note_chapter_id INT NULL,
  ADD COLUMN IF NOT EXISTS category_id INT NULL AFTER note_chapter_id,
  ADD COLUMN IF NOT EXISTS key_file_path VARCHAR(255) NULL AFTER file_bytes,
  ADD COLUMN IF NOT EXISTS key_file_name VARCHAR(160) NULL AFTER key_file_path,
  ADD COLUMN IF NOT EXISTS key_file_ext VARCHAR(8) NULL AFTER key_file_name,
  ADD COLUMN IF NOT EXISTS key_file_bytes INT UNSIGNED NULL AFTER key_file_ext,
  ADD INDEX IF NOT EXISTS idx_note_category (category_id, kind, is_active);

ALTER TABLE notes
  ADD CONSTRAINT fk_note_category FOREIGN KEY IF NOT EXISTS (category_id) REFERENCES note_categories(id);

CREATE TABLE IF NOT EXISTS note_class_batches (
  section_id  INT NOT NULL,
  batch_id    INT NOT NULL,
  PRIMARY KEY (section_id, batch_id),
  KEY idx_ncb_batch (batch_id),
  CONSTRAINT fk_ncb_section FOREIGN KEY (section_id) REFERENCES note_sections(id) ON DELETE CASCADE,
  CONSTRAINT fk_ncb_batch FOREIGN KEY (batch_id) REFERENCES batches(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- turning the tree round, once ---------------------------------

CREATE TEMPORARY TABLE IF NOT EXISTS nt090 AS
SELECT c.id AS old_c, c.name AS cls, s.id AS old_s, s.name AS subj, s.colour AS colour,
       s.sort_order AS s_sort, c.sort_order AS c_sort, s.is_active AS s_act, c.is_active AS c_act
  FROM note_categories c JOIN note_sections s ON s.id = c.section_id
 WHERE NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = 'notes_tree_090');

UPDATE note_sections SET name = CONCAT('~090~', id)
 WHERE NOT EXISTS (SELECT 1 FROM app_settings WHERE setting_key = 'notes_tree_090');

INSERT INTO note_sections (name, colour, sort_order, is_active)
SELECT cls, 'blue', MIN(c_sort), MAX(c_act) FROM nt090 GROUP BY cls;

UPDATE note_categories c
  JOIN nt090 t ON t.old_c = c.id
  JOIN note_sections ns ON ns.name = t.cls
   SET c.section_id = ns.id, c.name = t.subj, c.colour = t.colour, c.sort_order = t.s_sort, c.is_active = t.s_act;

INSERT IGNORE INTO tutor_product_note_sections (product_id, section_id)
SELECT DISTINCT p.product_id, ns.id
  FROM tutor_product_note_sections p
  JOIN nt090 t ON t.old_s = p.section_id
  JOIN note_sections ns ON ns.name = t.cls;

DELETE p FROM tutor_product_note_sections p
  JOIN note_sections s ON s.id = p.section_id
 WHERE s.name LIKE '~090~%';

DELETE FROM note_sections WHERE name LIKE '~090~%';

DROP TEMPORARY TABLE IF EXISTS nt090;

INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('notes_tree_090', '1');

-- ---- every file knows its subject ---------------------------------

UPDATE notes n JOIN note_chapters h ON h.id = n.note_chapter_id
   SET n.category_id = h.category_id, n.updated_at = n.updated_at
 WHERE n.category_id IS NULL OR n.category_id <> h.category_id;
