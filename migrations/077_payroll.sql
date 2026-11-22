-- ------------------------------------------------------------------
--  077 — Staff salaries
--
--  Runs after 076, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/077_payroll.sql
--
--  Phase 13.4 of the plan (FULL_PLATFORM_PLAN.md, decision F31: salaries in
--  this phase, after the book). lib/Payroll.php is the only reader and
--  writer of these tables. No PF, ESI, TDS or professional tax is worked
--  out here: the institute's accountant does that.
--
--  salary_profiles
--    How a staff member is paid from a day on: a fixed sum each month, by
--    teaching hours, or by classes taught; fixed allowances and deductions
--    each month; whether unpaid leave is cut. A new profile from a later day
--    replaces the old one, which stays for the months it covered.
--  salary_runs
--    One month's salaries: a draft worked out from the profiles, the hours
--    and the leave, then final (locked).
--  salary_slips
--    One staff member's month: what was worked out, the bonus or advance
--    recovered an admin added with a note, the net, and when and how it was
--    paid (which puts a Salaries expense on the book, once).
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS salary_profiles (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  staff_id          INT          NOT NULL,
  kind              ENUM('monthly','hourly','per_class') NOT NULL,
  rate_paise        INT          NOT NULL,
  allowances_paise  INT          NOT NULL DEFAULT 0,
  deductions_paise  INT          NOT NULL DEFAULT 0,
  cut_unpaid_leave  TINYINT(1)   NOT NULL DEFAULT 1,
  starts_on         DATE         NOT NULL,
  note              VARCHAR(255) NULL,
  created_by        INT          NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_sp_staff_day (staff_id, starts_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS salary_runs (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  month         CHAR(7)      NOT NULL,
  status        ENUM('draft','final') NOT NULL DEFAULT 'draft',
  created_by    INT          NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finalised_by  INT          NULL,
  finalised_at  DATETIME     NULL,
  UNIQUE KEY uq_salary_month (month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS salary_slips (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  run_id            INT          NOT NULL,
  staff_id          INT          NOT NULL,
  kind              ENUM('monthly','hourly','per_class') NOT NULL,
  rate_paise        INT          NOT NULL,
  units             DECIMAL(8,2) NOT NULL DEFAULT 0,
  base_paise        INT          NOT NULL DEFAULT 0,
  allowances_paise  INT          NOT NULL DEFAULT 0,
  deductions_paise  INT          NOT NULL DEFAULT 0,
  leave_days        DECIMAL(5,1) NOT NULL DEFAULT 0,
  leave_paise       INT          NOT NULL DEFAULT 0,
  bonus_paise       INT          NOT NULL DEFAULT 0,
  advance_paise     INT          NOT NULL DEFAULT 0,
  note              VARCHAR(255) NULL,
  net_paise         INT          NOT NULL DEFAULT 0,
  paid_on           DATE         NULL,
  paid_method       VARCHAR(10)  NULL,
  paid_reference    VARCHAR(80)  NULL,
  paid_by           INT          NULL,
  paid_at           DATETIME     NULL,
  ledger_entry_id   INT          NULL,
  UNIQUE KEY uq_slip (run_id, staff_id),
  KEY idx_slip_staff (staff_id),
  CONSTRAINT fk_slip_run FOREIGN KEY (run_id) REFERENCES salary_runs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
