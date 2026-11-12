-- ------------------------------------------------------------------
--  025 — Paid plans, and who holds which
--
--  Runs after 024, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/025_plans.sql
--
--  plans: what the admin sells (admin/plans.php). Money is in paise, so
--  no rounding ever touches it. A sale price applies until sale_ends_at.
--  What a plan includes is not here: it is the plan's column in
--  feature_access ("plan:<id>"), edited on admin/access.php.
--
--  plan_purchases: one row per plan a student has held, from a payment,
--  a redeem code or staff. Owner's rule: a new plan starts at once, and
--  the days left on the current one are added to it (the old row is
--  ended at that moment). Read through lib/Plans.php.
--
--  The two plans the owner asked for are added once (seed_key), with
--  what each includes; editing them later is never undone by a rerun.
-- ------------------------------------------------------------------

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS plans (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  name              VARCHAR(80)  NOT NULL,
  description       TEXT         NULL,
  price_paise       INT          NOT NULL,
  sale_price_paise  INT          NULL,
  sale_ends_at      DATETIME     NULL,
  days              INT          NOT NULL DEFAULT 28,
  is_active         TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order        INT          NOT NULL DEFAULT 0,
  seed_key          VARCHAR(30)  NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_plan_seed (seed_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS plan_purchases (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  student_id    INT          NOT NULL,
  plan_id       INT          NOT NULL,
  starts_at     DATETIME     NOT NULL,
  ends_at       DATETIME     NOT NULL,
  source        ENUM('payment','redeem','staff') NOT NULL,
  payment_id    INT          NULL,
  amount_paise  INT          NOT NULL DEFAULT 0,
  note          VARCHAR(255) NULL,
  created_by    VARCHAR(120) NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_purchase_student (student_id, ends_at),
  KEY idx_purchase_plan (plan_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO plans (seed_key, name, description, price_paise, days, sort_order) VALUES
  ('all_tests', 'All tests',
   'Every chapter and every mock paper, as many tests a day as you like, with full solutions, your rank and your progress map.',
   25000, 28, 1),
  ('all_tests_ai', 'All tests + AI teacher',
   'Everything in All tests, and the AI teacher: it explains your wrong answers, reviews each test and plans your week.',
   35000, 28, 2);

-- What each includes: the institute student's starting values, with no
-- AI and 3 doubts a day on the first, AI and 5 doubts on the second.
INSERT IGNORE INTO feature_access (audience, feature, value, updated_by)
SELECT CONCAT('plan:', p.id), f.feature,
       CASE WHEN f.feature = 'ai_per_day'     THEN IF(p.seed_key = 'all_tests_ai', 20, 0)
            WHEN f.feature = 'doubts_per_day' THEN IF(p.seed_key = 'all_tests_ai', 5, 3)
            ELSE f.v END,
       'migration 025'
  FROM plans p
  JOIN (SELECT 'tests' AS feature, NULL AS v UNION ALL SELECT 'first_chapter_only', 0 UNION ALL SELECT 'multi_chapter', 1
        UNION ALL SELECT 'max_questions', NULL UNION ALL SELECT 'mock_papers', 1 UNION ALL SELECT 'retry_practice', 1
        UNION ALL SELECT 'solutions', 1 UNION ALL SELECT 'leaderboard', 1 UNION ALL SELECT 'exam_center', 1
        UNION ALL SELECT 'ai_per_day', 0 UNION ALL SELECT 'doubts_per_day', 0 UNION ALL SELECT 'progress', 1
        UNION ALL SELECT 'devices', 2) f
 WHERE p.seed_key IN ('all_tests', 'all_tests_ai');
