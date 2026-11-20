<?php

/**
 * Branches of the institute (migration 045, decision F23). The only reader
 * and writer of `branches`, `staff_branches` and the branch_id of batches
 * and students.
 *
 * The super admin keeps the list (super/branches.php) and switches the
 * feature on in the Control Panel ("branches", off until switched on).
 * While it is off nothing anywhere says "branch": an institute with one
 * centre sees the app exactly as before.
 *
 * A staff member with no staff_branches rows works at every branch. An
 * admin kept to some branches (scope()) sees only those branches' students
 * and batches, and the admin pages that cannot yet tell branches apart are
 * locked for them unless the super admin opens one for that admin
 * (StaffAccess::BRANCH_BLIND).
 */

declare(strict_types=1);

final class Branch
{
    public const RADIUS_MIN = 20;
    public const RADIUS_MAX = 5000;

    private static ?bool $ready = null;

    /** Migration 045 has run here. */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** Branches are switched on (and the tables are there). */
    public static function on(): bool
    {
        return self::ready() && Features::on('branches');
    }

    // ---- the list --------------------------------------------------------------

    public static function all(bool $activeOnly = false): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT b.*,
                (SELECT COUNT(*) FROM batches x WHERE x.branch_id = b.id) AS batch_count,
                (SELECT COUNT(*) FROM students s WHERE s.branch_id = b.id AND s.deleted_at IS NULL) AS student_count,
                (SELECT COUNT(*) FROM staff_branches sb WHERE sb.branch_id = b.id) AS staff_count
              FROM branches b' . ($activeOnly ? ' WHERE b.is_active = 1' : '') . ' ORDER BY b.is_active DESC, b.sort_order, b.name');
    }

    public static function find(int $id): ?array
    {
        return $id > 0 && self::ready() ? Db::one('SELECT * FROM branches WHERE id = ?', [$id]) : null;
    }

    /** id => name; for an admin kept to some branches, only those. */
    public static function options(?array $staff = null, bool $activeOnly = true): array
    {
        if (!self::ready()) {
            return [];
        }
        $scope = self::scope($staff);
        $out = [];
        foreach (Db::all('SELECT id, name FROM branches' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, name') as $r) {
            if ($scope === null || in_array((int)$r['id'], $scope, true)) {
                $out[(int)$r['id']] = (string)$r['name'];
            }
        }
        return $out;
    }

    public static function name(?int $id): string
    {
        static $names = null;
        if (!$id || !self::ready()) {
            return '';
        }
        $names ??= array_column(Db::all('SELECT id, name FROM branches'), 'name', 'id');
        return (string)($names[$id] ?? '');
    }

    /**
     * Add ($id 0) or change a branch. Returns its id.
     *
     * @throws InvalidArgumentException with words for the page
     */
    public static function save(array $in, int $id = 0): int
    {
        $sq = static fn($v) => trim((string)preg_replace('/\s+/u', ' ', (string)$v));
        $name = $sq($in['name'] ?? '');
        if ($name === '' || mb_strlen($name) > 80) {
            throw new InvalidArgumentException('Give the branch a name of up to 80 characters.');
        }
        $code = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', (string)($in['code'] ?? '')));
        if (strlen($code) > 20) {
            throw new InvalidArgumentException('The short code can be up to 20 letters and digits.');
        }
        $address = $sq($in['address'] ?? '');
        $city = $sq($in['city'] ?? '');
        if (mb_strlen($address) > 255 || mb_strlen($city) > 80) {
            throw new InvalidArgumentException('The address can be up to 255 characters and the city up to 80.');
        }
        $phone = '';
        if (trim((string)($in['phone'] ?? '')) !== '') {
            try {
                $phone = (string)Validate::phone((string)$in['phone']);
            } catch (RuntimeException $e) {
                throw new InvalidArgumentException($e->getMessage());
            }
        }
        $lat = trim((string)($in['latitude'] ?? ''));
        $lng = trim((string)($in['longitude'] ?? ''));
        if (($lat === '') !== ($lng === '')) {
            throw new InvalidArgumentException('Give both the latitude and the longitude, or neither.');
        }
        if ($lat !== '' && (!is_numeric($lat) || !is_numeric($lng) || abs((float)$lat) > 90 || abs((float)$lng) > 180)) {
            throw new InvalidArgumentException('The location does not look right: latitude -90 to 90, longitude -180 to 180.');
        }
        $radius = (int)($in['radius_m'] ?? 200);
        if ($radius < self::RADIUS_MIN || $radius > self::RADIUS_MAX) {
            throw new InvalidArgumentException('The radius is from ' . self::RADIUS_MIN . ' to ' . self::RADIUS_MAX . ' metres.');
        }
        if (Db::value('SELECT id FROM branches WHERE name = ? AND id <> ?', [$name, $id])) {
            throw new InvalidArgumentException('There is already a branch called "' . $name . '".');
        }
        $row = [
            'name' => $name, 'code' => $code !== '' ? $code : null, 'address' => $address !== '' ? $address : null,
            'city' => $city !== '' ? $city : null, 'phone' => $phone !== '' ? $phone : null,
            'latitude' => $lat !== '' ? round((float)$lat, 6) : null, 'longitude' => $lng !== '' ? round((float)$lng, 6) : null,
            'radius_m' => $radius, 'is_active' => !empty($in['is_active']) ? 1 : 0, 'sort_order' => (int)($in['sort_order'] ?? 0),
        ];
        if ($id > 0) {
            if (!self::find($id)) {
                throw new InvalidArgumentException('That branch no longer exists.');
            }
            Db::update('branches', $row, 'id = ?', [$id]);
            return $id;
        }
        return Db::insert('branches', $row);
    }

    /** Delete a branch nothing uses; one in use is switched off instead. */
    public static function delete(int $id): void
    {
        $b = self::find($id);
        if (!$b) {
            return;
        }
        $used = (int)Db::value('SELECT COUNT(*) FROM batches WHERE branch_id = ?', [$id])
            + (int)Db::value('SELECT COUNT(*) FROM students WHERE branch_id = ?', [$id]);
        if ($used > 0) {
            throw new InvalidArgumentException('"' . $b['name'] . '" has batches or students, so it cannot be deleted. Switch it off instead; nothing is lost.');
        }
        Db::run('DELETE FROM branches WHERE id = ?', [$id]);
    }

    // ---- who works where -----------------------------------------------------

    /** @return list<int> the branches a staff member works at; empty: every branch */
    public static function ofStaff(int $staffId): array
    {
        if (!self::ready() || $staffId <= 0) {
            return [];
        }
        return array_map('intval', array_column(Db::all('SELECT branch_id FROM staff_branches WHERE admin_user_id = ?', [$staffId]), 'branch_id'));
    }

    /** Exactly these branches for a staff member (empty: every branch). */
    public static function setStaff(int $staffId, array $branchIds): void
    {
        if (!self::ready()) {
            return;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $branchIds), static fn($i) => $i > 0)));
        Db::run('DELETE FROM staff_branches WHERE admin_user_id = ?', [$staffId]);
        foreach ($ids as $bid) {
            if (self::find($bid)) {
                Db::insert('staff_branches', ['admin_user_id' => $staffId, 'branch_id' => $bid]);
            }
        }
    }

    /**
     * The branches this staff member is kept to, or null for no limit:
     * branches off, the super admin, or no rows of their own.
     *
     * @param array{id?:int,role?:string}|null $staff
     * @return list<int>|null
     */
    public static function scope(?array $staff = null): ?array
    {
        if (!self::on()) {
            return null;
        }
        $staff ??= Auth::user();
        if (!$staff || ($staff['role'] ?? '') === ROLE_SUPER) {
            return null;
        }
        $ids = self::ofStaff((int)($staff['id'] ?? 0));
        return $ids ?: null;
    }

    /** Whether this staff member is kept to some branches. */
    public static function limited(?array $staff = null): bool
    {
        return self::scope($staff) !== null;
    }

    /**
     * SQL to add to a WHERE for rows with a branch_id column (alias), for
     * the signed-in staff member: "" when not limited, else " AND alias.branch_id IN (...)".
     * The ids are ours (integers), so they are written into the SQL.
     */
    public static function andIn(string $alias): string
    {
        $scope = self::scope();
        if ($scope === null) {
            return '';
        }
        $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
        return " AND $a.branch_id IN (" . implode(',', array_map('intval', $scope)) . ')';
    }

    /**
     * For rows that point at a student (attempts, doubts): "" when not
     * limited, else " AND col IN (students of these branches)". A guest's
     * paper has no student, so a limited admin does not see it.
     */
    public static function andStudentIn(string $column): string
    {
        $scope = self::scope();
        if ($scope === null) {
            return '';
        }
        $c = preg_replace('/[^a-z0-9_.]/i', '', $column);
        return " AND $c IN (SELECT s_br.id FROM students s_br WHERE s_br.branch_id IN (" . implode(',', array_map('intval', $scope)) . '))';
    }

    /** May the signed-in staff member see this student (by id; null: a guest)? */
    public static function allowsStudent(?int $studentId): bool
    {
        if (self::scope() === null) {
            return true;
        }
        if (!$studentId) {
            return false;
        }
        $b = Db::value('SELECT branch_id FROM students WHERE id = ?', [$studentId]);
        return self::allows($b !== null ? (int)$b : null);
    }

    /** May the signed-in staff member see a row with this branch_id? */
    public static function allows(?int $branchId): bool
    {
        $scope = self::scope();
        return $scope === null || ($branchId !== null && in_array($branchId, $scope, true));
    }

    // ---- distance, for the GPS punch (F24) -------------------------------------

    /** Metres between two points on the earth (haversine). */
    public static function distanceM(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    public static function forget(): void
    {
        self::$ready = null;
    }
}
