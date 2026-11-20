<?php

/**
 * How many active admins and editors this copy may have, set by the super
 * admin per client (a client's package: "one admin, three editors").
 *
 * Settings staff_max_admins and staff_max_editors; empty means no limit.
 * Only active accounts count, and super admins are never limited. A limit
 * stops a new account, a disabled one switched back on, or a role change
 * into a full role; lowering it below the accounts already there switches
 * none of them off, it only stops new ones.
 *
 * Both staff screens (admin/staff.php, super/admins.php) ask blocked()
 * before saving; nowhere else decides it.
 */

declare(strict_types=1);

final class StaffLimit
{
    public const ROLES = [ROLE_ADMIN => 'staff_max_admins', ROLE_EDITOR => 'staff_max_editors', ROLE_TEACHER => 'staff_max_teachers'];
    public const MAX_VALUE = 999;

    /** The limit for a role, or null for none. */
    public static function max(string $role): ?int
    {
        if (!isset(self::ROLES[$role])) {
            return null;
        }
        $v = trim((string)get_setting(self::ROLES[$role]));
        return $v === '' || !ctype_digit($v) ? null : (int)$v;
    }

    /** Active accounts in a role, leaving one account out (the one being saved). */
    public static function active(string $role, int $exceptId = 0): int
    {
        return (int)Db::value(
            'SELECT COUNT(*) FROM admin_users WHERE role = ? AND is_active = 1 AND id <> ?',
            [$role, $exceptId]
        );
    }

    /**
     * Null when the account may be saved as $role / $isActive, else why
     * not. $id is the account being changed (0 for a new one); an account
     * already counted in that role never trips its own limit.
     */
    public static function blocked(string $role, bool $isActive, int $id = 0): ?string
    {
        $max = self::max($role);
        if ($max === null || !$isActive) {
            return null;
        }
        if ($id > 0) {
            $now = Db::one('SELECT role, is_active FROM admin_users WHERE id = ?', [$id]);
            if ($now && $now['role'] === $role && (int)$now['is_active'] === 1) {
                return null;
            }
        }
        if (self::active($role, $id) < $max) {
            return null;
        }
        $label = strtolower(StaffLogin::roleLabel($role));
        return 'This site may have ' . $max . ' active ' . $label . ($max === 1 ? '' : 's') . ', and '
            . ($max === 1 ? 'that place is' : 'all are') . ' taken. Disable one first'
            . (Auth::isSuper() ? ', or raise the limit on the Admins page.' : ', or ask the super admin to raise the limit.');
    }

    /** "2 of 3 active", "2 active (no limit)". */
    public static function usage(string $role): string
    {
        $n = self::active($role);
        $max = self::max($role);
        return $max === null ? $n . ' active (no limit)' : $n . ' of ' . $max . ' active';
    }

    /** True when the role is at or over its limit. */
    public static function full(string $role): bool
    {
        $max = self::max($role);
        return $max !== null && self::active($role) >= $max;
    }

    /** Saves both limits from the form; empty clears one. Returns errors. */
    public static function save(string $admins, string $editors, ?string $teachers = null): array
    {
        $errors = [];
        $clean = [];
        $given = [ROLE_ADMIN => trim($admins), ROLE_EDITOR => trim($editors)];
        if ($teachers !== null) {
            $given[ROLE_TEACHER] = trim($teachers);
        }
        foreach ($given as $role => $v) {
            if ($v !== '' && (!ctype_digit($v) || (int)$v > self::MAX_VALUE)) {
                $errors[] = 'A limit is a whole number from 0 to ' . self::MAX_VALUE . ', or empty for no limit.';
                continue;
            }
            $clean[$role] = $v === '' ? '' : (string)(int)$v;
        }
        if ($errors) {
            return array_values(array_unique($errors));
        }
        foreach ($clean as $role => $v) {
            set_setting(self::ROLES[$role], $v);
        }
        return [];
    }
}
