<?php

declare(strict_types=1);

/**
 * Guest students: people who sat tests without an account.
 *
 * A guest exists only as the name, phone and email copied onto each of
 * their attempts (quiz_attempts with student_id NULL). Attempts are
 * grouped into one guest by the strongest thing they share: the phone's
 * last ten digits, else the email, else the name alone. That grouping is
 * the guest's key ("p:9876543210", "e:a@b.c", "n:ravi"), worked out in
 * SQL by keySql() so a list row and the action taken on it always mean
 * the same attempts.
 *
 * Forgetting a guest removes who they were and keeps what they scored,
 * so ranks, reports and the record of each paper stay correct.
 *
 * A block can only hold what a guest typed, so it is a soft one: someone
 * who leaves phone and email empty is not recognised. Staff who need a
 * hard stop use student accounts with sign-in required.
 */
final class Guest
{
    /** The name a forgotten guest's attempts carry from then on. */
    public const FORGOTTEN_NAME = 'Deleted guest';

    public const BLOCKED_MESSAGE = 'These details cannot be used to take tests here. Please speak to the institute.';

    /** SQL for the guest key of attempt row `a`. */
    private static function keySql(): string
    {
        return "CASE
                  WHEN CHAR_LENGTH(RIGHT(REGEXP_REPLACE(COALESCE(a.phone, ''), '[^0-9]', ''), 10)) = 10
                    THEN CONCAT('p:', RIGHT(REGEXP_REPLACE(a.phone, '[^0-9]', ''), 10))
                  WHEN TRIM(COALESCE(a.email, '')) <> ''
                    THEN CONCAT('e:', LOWER(TRIM(a.email)))
                  ELSE CONCAT('n:', LOWER(TRIM(a.student_name)))
                END";
    }

    /** Guest attempts that still say who sat them. */
    private static function baseWhere(): string
    {
        return "a.student_id IS NULL
                AND NOT (a.student_name = '" . self::FORGOTTEN_NAME . "' AND a.phone IS NULL AND a.email IS NULL)";
    }

    /**
     * How many different guests have handed in a paper, each counted once
     * by the same key the guest list uses. For the public site's figures
     * (PublicSite::stats()); guests whose details were deleted are not
     * counted, since they can no longer be told apart.
     */
    public static function countPeople(): int
    {
        return (int)Db::value(
            "SELECT COUNT(DISTINCT " . self::keySql() . ")
               FROM quiz_attempts a
              WHERE " . self::baseWhere() . " AND a.status IN ('submitted', 'expired')"
        );
    }

    public static function validKey(string $key): bool
    {
        return (bool)preg_match('/^[pen]:.{1,200}$/su', $key);
    }

    /**
     * One page of guests, newest test first.
     *
     * @return array{rows: array<int, array>, total: int}
     */
    public static function list(string $search, int $limit, int $offset): array
    {
        $where = self::baseWhere();
        $params = [];
        if ($search !== '') {
            $where .= ' AND (a.student_name LIKE ? OR a.phone LIKE ? OR a.email LIKE ?)';
            $like = '%' . $search . '%';
            $params = [$like, $like, $like];
        }
        $key = self::keySql();

        $total = (int)Db::value(
            "SELECT COUNT(*) FROM (SELECT $key AS gkey FROM quiz_attempts a WHERE $where GROUP BY gkey) t",
            $params
        );

        // The details shown are the latest ones the guest typed.
        $rows = Db::all(
            "SELECT $key AS gkey,
                    SUBSTRING_INDEX(GROUP_CONCAT(a.student_name ORDER BY a.id DESC SEPARATOR '\n'), '\n', 1) AS name,
                    SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(a.phone, '') ORDER BY a.id DESC SEPARATOR '\n'), '\n', 1) AS phone,
                    SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(a.email, '') ORDER BY a.id DESC SEPARATOR '\n'), '\n', 1) AS email,
                    COUNT(*) AS tests,
                    MAX(a.started_at) AS last_test
               FROM quiz_attempts a
              WHERE $where
           GROUP BY gkey
           ORDER BY last_test DESC
              LIMIT ? OFFSET ?",
            array_merge($params, [$limit, $offset])
        );

        foreach ($rows as &$r) {
            $r['blocked'] = self::isBlocked($r['phone'], $r['email']);
        }
        unset($r);

        return ['rows' => $rows, 'total' => $total];
    }

    /** The latest details a guest typed, or null when the key matches nothing. */
    public static function find(string $key): ?array
    {
        if (!self::validKey($key)) {
            return null;
        }
        return Db::one(
            "SELECT a.student_name AS name, NULLIF(a.phone, '') AS phone, NULLIF(a.email, '') AS email
               FROM quiz_attempts a
              WHERE " . self::baseWhere() . " AND " . self::keySql() . " = ?
           ORDER BY a.id DESC LIMIT 1",
            [$key]
        );
    }

    /**
     * Remove who a guest was from every one of their attempts. Marks,
     * answers and the paper itself stay.
     *
     * @return int attempts changed
     */
    public static function forget(string $key): int
    {
        if (!self::validKey($key)) {
            return 0;
        }
        // Their result links die with the details they were checked against.
        $ids = self::attemptIds($key);
        if ($ids) {
            Db::run('UPDATE result_links SET revoked_at = NOW() WHERE revoked_at IS NULL AND attempt_id IN (' . implode(',', $ids) . ')');
        }
        $stmt = Db::run(
            "UPDATE quiz_attempts a
                SET a.student_name = ?, a.phone = NULL, a.email = NULL, a.ip_address = NULL
              WHERE " . self::baseWhere() . " AND " . self::keySql() . " = ?",
            [self::FORGOTTEN_NAME, $key]
        );
        return $stmt->rowCount();
    }

    /** The ids of a guest's attempts that still say who sat them. */
    public static function attemptIds(string $key): array
    {
        if (!self::validKey($key)) {
            return [];
        }
        return array_map('intval', array_column(Db::all(
            'SELECT a.id FROM quiz_attempts a WHERE ' . self::baseWhere() . ' AND ' . self::keySql() . ' = ?',
            [$key]
        ), 'id'));
    }

    /**
     * Guests whose last test began before $before, for the nightly
     * retention (lib/Retention.php), which forgets each. A guest with a
     * live result link is kept until they delete it (lib/ResultLink.php).
     *
     * @return string[] guest keys
     */
    public static function staleKeys(string $before, int $limit = 500): array
    {
        $key = self::keySql();
        return array_column(Db::all(
            "SELECT $key AS gkey FROM quiz_attempts a
               LEFT JOIN result_links rl ON rl.attempt_id = a.id AND rl.revoked_at IS NULL
              WHERE " . self::baseWhere() . "
              GROUP BY gkey HAVING MAX(a.started_at) < ? AND COUNT(rl.id) = 0 LIMIT " . max(1, $limit),
            [$before]
        ), 'gkey');
    }

    /**
     * Block a guest by the phone and email they last used.
     *
     * @throws RuntimeException when there is nothing to block them by
     */
    public static function block(string $key, string $by): void
    {
        $g = self::find($key);
        if ($g === null) {
            throw new RuntimeException('That guest was not found.');
        }
        $phoneKey = Pattern::phoneKey($g['phone']);
        $email = strtolower(trim((string)$g['email']));
        if (strlen($phoneKey) < 10 && $email === '') {
            throw new RuntimeException('This guest gave no phone number or email, so there is nothing to block them by.');
        }

        // Phone and email are kept in rows of their own when one of them
        // is already blocked, so neither unique key refuses the other.
        $name = mb_substr((string)$g['name'], 0, 120);
        if (strlen($phoneKey) === 10) {
            Db::run('INSERT IGNORE INTO guest_blocks (phone_key, name, blocked_by) VALUES (?, ?, ?)', [$phoneKey, $name, $by]);
        }
        if ($email !== '') {
            Db::run('INSERT IGNORE INTO guest_blocks (email, name, blocked_by) VALUES (?, ?, ?)', [$email, $name, $by]);
        }
    }

    /** Lift every block on the phone and email a guest last used. */
    public static function unblockGuest(string $key): void
    {
        $g = self::find($key);
        if ($g !== null) {
            self::unblockDetails($g['phone'], $g['email']);
        }
    }

    public static function unblock(int $id): void
    {
        Db::run('DELETE FROM guest_blocks WHERE id = ?', [$id]);
    }

    private static function unblockDetails(?string $phone, ?string $email): void
    {
        $phoneKey = Pattern::phoneKey($phone);
        $email = strtolower(trim((string)$email));
        if (strlen($phoneKey) === 10) {
            Db::run('DELETE FROM guest_blocks WHERE phone_key = ?', [$phoneKey]);
        }
        if ($email !== '') {
            Db::run('DELETE FROM guest_blocks WHERE email = ?', [$email]);
        }
    }

    /**
     * Whether a phone or an email typed by a guest is blocked.
     *
     * A database without migration 015 blocks nobody rather than
     * stopping every guest at the door.
     */
    public static function isBlocked(?string $phone, ?string $email): bool
    {
        $phoneKey = Pattern::phoneKey($phone);
        $email = strtolower(trim((string)$email));
        if (strlen($phoneKey) < 10 && $email === '') {
            return false;
        }
        try {
            return (bool)Db::value(
                'SELECT 1 FROM guest_blocks
                  WHERE (phone_key = ? AND ? <> \'\') OR (email = ? AND ? <> \'\') LIMIT 1',
                [strlen($phoneKey) === 10 ? $phoneKey : '', strlen($phoneKey) === 10 ? $phoneKey : '', $email, $email]
            );
        } catch (PDOException $e) {
            error_log('guest block check: ' . $e->getMessage());
            return false;
        }
    }

    /** Every block, newest first. */
    public static function blocks(): array
    {
        return Db::all('SELECT * FROM guest_blocks ORDER BY id DESC');
    }

    public static function blockCount(): int
    {
        try {
            return (int)Db::value('SELECT COUNT(*) FROM guest_blocks');
        } catch (PDOException) {
            return 0;
        }
    }
}
