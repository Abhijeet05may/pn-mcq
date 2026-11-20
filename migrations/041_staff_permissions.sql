-- ------------------------------------------------------------------
--  041 — What each editor and admin may open, and a record of staff actions
--
--  Runs after 040, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/041_staff_permissions.sql
--
--  Owner's request (Nov 2026, Phase 0 of the ERP plan): the admin locks
--  and unlocks parts of the staff side for editors, the super admin does
--  the same for admins, and either may do it for one person until a
--  date (admin/control_access.php, lib/StaffAccess.php).
--
--  staff_permissions
--    audience     'role:editor', 'role:admin' or 'person:<admin_users.id>'
--    perm_key     a key of StaffAccess::PERMS
--    value        1 open, 0 locked. No row: open, so an updated site
--                 works exactly as before until someone locks something
--    ends_at      a person's own value lasts until then; NULL for ever.
--                 Unused for a role
--    set_by       the admin_users.id who set it
--
--  staff_audit
--    One line per staff action that changes who may do what (and later
--    fees, results, removals). Never deleted by a schedule; staff_name is
--    a copy, so the line still reads after the account is gone. detail is
--    JSON (before and after).
-- ------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS staff_permissions (
  audience    VARCHAR(40) NOT NULL,
  perm_key    VARCHAR(60) NOT NULL,
  value       TINYINT(1)  NOT NULL DEFAULT 1,
  ends_at     DATETIME    NULL,
  set_by      INT         NULL,
  updated_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (audience, perm_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_audit (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  staff_id    INT          NULL,
  staff_name  VARCHAR(120) NOT NULL DEFAULT '',
  action      VARCHAR(60)  NOT NULL,
  target      VARCHAR(190) NOT NULL DEFAULT '',
  detail      TEXT         NULL,
  ip_address  VARCHAR(45)  NOT NULL DEFAULT '',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_audit_time (created_at),
  KEY idx_audit_action (action, created_at),
  KEY idx_audit_staff (staff_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
