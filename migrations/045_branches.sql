-- ------------------------------------------------------------------
--  045 — Branches of the institute
--
--  Runs after 044, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/045_branches.sql
--
--  Owner's decision F23 (Nov 2026): branches, kept by the super admin,
--  for an institute with several centres; an institute with one centre
--  never sees the word (the Control Panel switch "branches" is off until
--  the super admin switches it on). lib/Branch.php is the only reader and
--  writer of these tables and columns.
--
--  branches
--    latitude / longitude / radius_m   where the centre is, for the
--                                       teacher's GPS punch (F24, Phase 3)
--  batches.branch_id    the centre a batch meets at; NULL: no branch
--  students.branch_id   the centre a student belongs to; NULL: no branch
--  staff_branches       the centres an admin, teacher or editor works at.
--                       No row: every branch. An admin with rows sees only
--                       those branches' students and batches (Branch::scope()).
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS branches (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(80)  NOT NULL,
  code        VARCHAR(20)  NULL,
  address     VARCHAR(255) NULL,
  city        VARCHAR(80)  NULL,
  phone       VARCHAR(20)  NULL,
  latitude    DECIMAL(9,6) NULL,
  longitude   DECIMAL(9,6) NULL,
  radius_m    INT          NOT NULL DEFAULT 200,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  sort_order  INT          NOT NULL DEFAULT 0,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_branch_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE batches
  ADD COLUMN IF NOT EXISTS branch_id INT NULL AFTER category,
  ADD KEY IF NOT EXISTS idx_batch_branch (branch_id);

ALTER TABLE students
  ADD COLUMN IF NOT EXISTS branch_id INT NULL AFTER batch_id,
  ADD KEY IF NOT EXISTS idx_student_branch (branch_id);

CREATE TABLE IF NOT EXISTS staff_branches (
  admin_user_id  INT NOT NULL,
  branch_id      INT NOT NULL,
  PRIMARY KEY (admin_user_id, branch_id),
  KEY idx_sbr_branch (branch_id),
  CONSTRAINT fk_sbr_staff  FOREIGN KEY (admin_user_id) REFERENCES admin_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_sbr_branch FOREIGN KEY (branch_id)     REFERENCES branches(id)    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
