<?php

declare(strict_types=1);

/**
 * An admin who teaches (2.7.0, owner's request of 11 Dec 2026).
 *
 * An admin puts themselves on a batch ("I will teach this batch", through
 * `Batch::addTeacher()`), then works in the teacher panel: the same
 * teacher/ pages, in the teacher's look, with a button back to the admin
 * panel. While such a page is open, `Auth::teaching()` is true and
 * `Auth::role()` / `Auth::user()` read as a teacher for that one request,
 * so the menu, the shared pages and every teacher check behave as for a
 * teacher; the account itself, the session and the address stay the
 * admin's. Whether an admin may is decided here and nowhere else.
 *
 * The super admin is not a teacher in this release.
 */
final class Teaching
{
    /** request cache: admin id => allowed */
    private static array $allowed = [];

    /**
     * May this admin (default: the one signed in, as the account really
     * is) work in the teacher panel: the part `admin.teach`, and a batch
     * they are on duty in that is switched on.
     */
    public static function allowed(?array $staff = null): bool
    {
        $staff ??= Auth::realUser();
        if (!$staff || (string)($staff['role'] ?? '') !== ROLE_ADMIN) {
            return false;
        }
        $id = (int)($staff['id'] ?? 0);
        if (!array_key_exists($id, self::$allowed)) {
            self::$allowed[$id] = self::mayTeach($staff) && self::onAnyBatch($id);
        }
        return self::$allowed[$id];
    }

    /** May this admin put themselves on a batch (the part, nothing else). */
    public static function mayTeach(?array $staff = null): bool
    {
        $staff ??= Auth::realUser();
        if (!$staff || (string)($staff['role'] ?? '') !== ROLE_ADMIN || !Batch::teachersReady()) {
            return false;
        }
        // The real account, never the teacher it reads as in the panel.
        return StaffAccess::allows('admin.teach', ['id' => (int)$staff['id'], 'role' => ROLE_ADMIN]);
    }

    /** On duty today in an active batch. */
    public static function onAnyBatch(int $id): bool
    {
        if ($id <= 0 || !Batch::teachersReady()) {
            return false;
        }
        return (bool)Db::value(
            'SELECT 1 FROM batch_teachers bt JOIN batches b ON b.id = bt.batch_id AND b.is_active = 1
              WHERE bt.admin_user_id = ? AND ' . Teacher::onDutySql('bt') . ' LIMIT 1',
            [$id]
        );
    }

    /**
     * SQL true for an admin_users row (alias) that can take a class: a
     * teacher, or an admin who teaches (on a batch). For the timetable,
     * substitutes and the hours sheet.
     */
    public static function teacherSql(string $alias = 'au'): string
    {
        $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
        if (!Batch::teachersReady()) {
            return "$a.role = 'teacher'";
        }
        return "($a.role = 'teacher' OR ($a.role = 'admin' AND EXISTS (SELECT 1 FROM batch_teachers tbt WHERE tbt.admin_user_id = $a.id)))";
    }

    /** For tests. */
    public static function forget(): void
    {
        self::$allowed = [];
    }
}
