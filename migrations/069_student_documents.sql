-- ------------------------------------------------------------------
--  069 — A student's documents
--
--  Runs after 068, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/069_student_documents.sql
--
--  Phase 11.2 of the plan (FULL_PLATFORM_PLAN.md; owner's choice: staff
--  upload, the student and their parents only read). lib/StudentDocs.php
--  is the only reader and writer of student_documents.
--
--  student_documents
--    A document the institute keeps for a student: what kind (photo ID,
--    marksheet, birth certificate, transfer certificate, other), a title,
--    the file (in uploads/documents/, which denies every request; our own
--    name, its type from the content), who uploaded it, and whether and by
--    whom it was checked against the original. No Aadhaar or other
--    identity number is ever typed here; a photo ID is the picture only.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS student_documents (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  student_id    INT           NOT NULL,
  kind          ENUM('photo_id','marksheet','birth','tc','other') NOT NULL DEFAULT 'other',
  title         VARCHAR(120)  NOT NULL,
  file_path     VARCHAR(255)  NOT NULL,
  file_name     VARCHAR(160)  NOT NULL,
  file_ext      VARCHAR(8)    NOT NULL,
  uploaded_by   INT           NULL,
  verified_at   DATETIME      NULL,
  verified_by   INT           NULL,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_sdoc_student (student_id, created_at),
  CONSTRAINT fk_sdoc_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
