-- ------------------------------------------------------------------
--  076 — The institute's income and expense book
--
--  Runs after 075, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/076_ledger.sql
--
--  Phase 13.3 of the plan (FULL_PLATFORM_PLAN.md, decision F49).
--  lib/Ledger.php is the only reader and writer of these tables. Fees and
--  plan payments are not copied here: the month's statement reads them where
--  they are kept.
--
--  ledger_categories
--    The heads money is put under (rent, electricity... and other income),
--    the admin's to add, rename and switch off. A head in use is never
--    deleted.
--  ledger_entries
--    One sum spent or received outside fees and plans: the day, the head,
--    the amount, how it was paid, to or from whom, a reference, a note, the
--    branch, and a photo or PDF of the bill. Never changed or deleted: a
--    wrong one is cancelled with a reason and entered again. source and
--    source_id mark an entry another part of the app made (salaries,
--    migration 077), once.
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS ledger_categories (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  kind        ENUM('income','expense') NOT NULL,
  name        VARCHAR(80)  NOT NULL,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order  INT          NOT NULL DEFAULT 0,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ledger_cat (kind, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO ledger_categories (kind, name, sort_order) VALUES
  ('expense', 'Rent', 10), ('expense', 'Electricity and water', 20), ('expense', 'Salaries', 30),
  ('expense', 'Stationery and printing', 40), ('expense', 'Marketing', 50), ('expense', 'Internet and phone', 60),
  ('expense', 'Repairs and upkeep', 70), ('expense', 'Other expense', 90),
  ('income', 'Books and material sold', 10), ('income', 'Other income', 90);

CREATE TABLE IF NOT EXISTS ledger_entries (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  entry_date     DATE         NOT NULL,
  kind           ENUM('income','expense') NOT NULL,
  category_id    INT          NOT NULL,
  amount_paise   INT          NOT NULL,
  method         ENUM('cash','upi','bank','cheque','card','other') NOT NULL DEFAULT 'cash',
  party          VARCHAR(120) NULL,
  reference      VARCHAR(80)  NULL,
  note           VARCHAR(255) NULL,
  branch_id      INT          NULL,
  bill_path      VARCHAR(255) NULL,
  bill_name      VARCHAR(160) NULL,
  bill_ext       VARCHAR(8)   NULL,
  source         VARCHAR(20)  NULL,
  source_id      INT          NULL,
  created_by     INT          NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  cancelled_at   DATETIME     NULL,
  cancelled_by   INT          NULL,
  cancel_reason  VARCHAR(255) NULL,
  UNIQUE KEY uq_ledger_source (source, source_id),
  KEY idx_ledger_day (entry_date),
  KEY idx_ledger_branch (branch_id, entry_date),
  KEY idx_ledger_cat (category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
