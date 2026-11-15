-- ------------------------------------------------------------------
--  036 — Signed-in devices with their IP; two devices at most
--
--  Runs after 035, and after every migration before it, in number
--  order. Every statement is safe to run again.
--
--      mysql -u root pn_quiz < migrations/036_device_ips.sql
--
--  student_sessions (migration 024) lists the devices an account is
--  signed in on. Each now keeps the IP it signed in from, the IP it was
--  last seen from, and how it signed in, so the student (Profile,
--  Devices) and staff (the eye button on Students and Users) can see
--  where an account is in use. lib/Access.php writes them.
--
--  The owner's rule (Nov 2026): an account is signed in on two devices
--  at most, and a third sign-in asks which one to sign out instead of
--  dropping the oldest. The number stays the Feature access value
--  "devices"; this sets it to 2 for free users, institute students and
--  every plan. A value set for one student is left alone.
-- ------------------------------------------------------------------

ALTER TABLE student_sessions
  ADD COLUMN IF NOT EXISTS ip_address VARCHAR(45) NULL AFTER device,
  ADD COLUMN IF NOT EXISTS last_ip VARCHAR(45) NULL AFTER ip_address,
  ADD COLUMN IF NOT EXISTS method VARCHAR(12) NULL AFTER last_ip;

UPDATE feature_access
   SET value = 2, updated_by = 'migration 036'
 WHERE feature = 'devices'
   AND (audience IN ('user', 'student') OR audience LIKE 'plan:%')
   AND (value IS NULL OR value <> 2);
