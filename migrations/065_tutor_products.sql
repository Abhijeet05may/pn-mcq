-- ------------------------------------------------------------------
--  065 — Teacher products: what teacher users buy, and their purchases
--
--  Runs after 064, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--  Phase 9 of the ERP plan. lib/TutorShop.php is the only reader and writer
--  of tutor_products, tutor_product_chapters and tutor_purchases. Money is
--  paise, as for plans. A purchase starts only from a confirmed payment
--  (lib/Payments.php, markPaid()) or from the super admin.
--
--  tutor_products       a bundle: name, a line about it, price, days, papers a
--                       month, questions a paper, on sale or not.
--  tutor_product_chapters  the chapters it opens; none: every chapter the
--                       institute opened to teachers (chapters.tutor_open).
--  tutor_purchases      one bought product: from and to, the amount, how it
--                       came (payment or staff) and its payment.
--  payments             the same table and gateways as students' plans:
--                       tutor_id and product_id for a teacher user's payment,
--                       student_id and plan_id are NULL for one.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS tutor_products (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  name             VARCHAR(120)  NOT NULL,
  description      VARCHAR(500)  NULL,
  price_paise      INT           NOT NULL,
  days             INT           NOT NULL,
  papers_month     INT           NOT NULL,
  paper_questions  INT           NOT NULL,
  is_active        TINYINT(1)    NOT NULL DEFAULT 1,
  sort_order       INT           NOT NULL DEFAULT 0,
  created_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tutor_product_chapters (
  product_id  INT NOT NULL,
  chapter_id  INT NOT NULL,
  PRIMARY KEY (product_id, chapter_id),
  CONSTRAINT fk_tpc_product FOREIGN KEY (product_id) REFERENCES tutor_products(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tutor_purchases (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  tutor_id      INT           NOT NULL,
  product_id    INT           NOT NULL,
  starts_on     DATE          NOT NULL,
  ends_on       DATE          NOT NULL,
  amount_paise  INT           NOT NULL DEFAULT 0,
  source        ENUM('payment','staff') NOT NULL,
  payment_id    INT           NULL,
  note          VARCHAR(255)  NULL,
  created_by    INT           NULL,
  created_at    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_tpu_tutor (tutor_id, ends_on),
  KEY idx_tpu_product (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE payments MODIFY student_id INT NULL;
ALTER TABLE payments MODIFY plan_id INT NULL;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS tutor_id INT NULL AFTER plan_id;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS product_id INT NULL AFTER tutor_id;
ALTER TABLE payments ADD INDEX IF NOT EXISTS idx_pay_tutor (tutor_id);
