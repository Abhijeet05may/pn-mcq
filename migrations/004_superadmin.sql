-- ------------------------------------------------------------------
--  004 — super admin
--
--  A third role above admin. An admin reads results and sets marking;
--  the super admin also owns the things that can lock everybody out or
--  take the site down: other admins' passwords, maintenance mode, the
--  app's name and logo, error logs and backups.
--
--  The oldest active admin account becomes the super admin, once, and
--  only if there is not one already — so running this again changes
--  nothing, and an install is never left without one.
--
--      mysql -u root pn_quiz < migrations/004_superadmin.sql
-- ------------------------------------------------------------------

ALTER TABLE admin_users
  MODIFY role ENUM('editor','admin','superadmin') NOT NULL DEFAULT 'editor';

UPDATE admin_users a
  JOIN (SELECT MIN(id) AS id FROM admin_users
         WHERE role = 'admin' AND is_active = 1) first_admin
    ON first_admin.id = a.id
   SET a.role = 'superadmin'
 WHERE NOT EXISTS (
         SELECT 1 FROM (SELECT id FROM admin_users WHERE role = 'superadmin') existing
       );

-- Settings the super admin screens read. INSERT IGNORE keeps whatever
-- is already there.
INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES
  ('brand_short',         'PN'),
  ('brand_tagline',       ''),
  ('brand_logo',          ''),
  ('brand_favicon',       ''),
  ('contact_phone',       ''),
  ('contact_email',       ''),
  ('maintenance_mode',    '0'),
  ('maintenance_message', '');
