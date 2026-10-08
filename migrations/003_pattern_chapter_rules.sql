-- ------------------------------------------------------------------
--  003 — which chapters a mock section draws from
--
--  A section with no rows here draws from every visible chapter in
--  the category. With rows, it takes exactly the stated number from
--  each listed chapter.
--
--  Safe to run on a database that already has the table.
--      mysql -u root pn_quiz < migrations/003_pattern_chapter_rules.sql
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS pattern_chapter_rules (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  section_id     INT NOT NULL,
  chapter_id     INT NOT NULL,

  -- NULL means any difficulty for this chapter in this section.
  difficulty     ENUM('easy','medium','hard') NULL,

  question_count INT NOT NULL DEFAULT 1,
  sort_order     INT NOT NULL DEFAULT 0,

  KEY idx_rule_section (section_id),
  KEY idx_rule_chapter (chapter_id),

  CONSTRAINT fk_rule_section FOREIGN KEY (section_id)
      REFERENCES exam_sections(id) ON DELETE CASCADE,

  -- RESTRICT, consistent with fk_q_chapter: a chapter feeding a live
  -- mock paper should not disappear out from under it.
  CONSTRAINT fk_rule_chapter FOREIGN KEY (chapter_id)
      REFERENCES chapters(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

