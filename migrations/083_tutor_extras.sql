-- ------------------------------------------------------------------
--  083 — Teacher users: offer codes, notes in a product, Google
--
--  Runs after 082, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/083_tutor_extras.sql
--
--  Phase 17 of the ERP plan (decisions F82, F83, F84).
--
--  coupons, coupon_uses (lib/Coupons.php)
--    A code is for plans (as before) or for teacher products (for_kind),
--    for chosen products or all (product_ids). A teacher's use is kept by
--    tutor_id; a student's by student_id as before.
--  tutor_purchases.source 'coupon' (lib/TutorShop.php)
--    A product started by a code that left nothing to pay.
--  tutor_products.notes, tutor_product_note_sections (lib/TutorShop.php)
--    A product may let its buyer read the study notes open to everyone, in
--    the note sections ticked (none ticked: every section).
--  tutors.google_sub (lib/Tutor.php)
--    Google's number for the person, once they sign in with Google; never
--    a student's (F7: the two accounts stay apart).
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

ALTER TABLE coupons
  ADD COLUMN IF NOT EXISTS for_kind    ENUM('plans','products') NOT NULL DEFAULT 'plans' AFTER value,
  ADD COLUMN IF NOT EXISTS product_ids VARCHAR(255) NULL AFTER plan_ids;

ALTER TABLE coupon_uses
  MODIFY COLUMN student_id INT NULL,
  ADD COLUMN IF NOT EXISTS tutor_id INT NULL AFTER student_id,
  ADD INDEX IF NOT EXISTS idx_cu_tutor (coupon_id, tutor_id);

ALTER TABLE tutor_purchases
  MODIFY COLUMN source ENUM('payment','staff','coupon') NOT NULL;

ALTER TABLE tutor_products
  ADD COLUMN IF NOT EXISTS notes TINYINT(1) NOT NULL DEFAULT 0 AFTER paper_questions;

CREATE TABLE IF NOT EXISTS tutor_product_note_sections (
  product_id  INT NOT NULL,
  section_id  INT NOT NULL,
  PRIMARY KEY (product_id, section_id),
  KEY idx_tpns_section (section_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE tutors
  ADD COLUMN IF NOT EXISTS google_sub VARCHAR(64) NULL AFTER email,
  ADD UNIQUE INDEX IF NOT EXISTS uq_tutor_google (google_sub);
