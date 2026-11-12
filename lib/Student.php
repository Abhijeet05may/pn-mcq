<?php

/**
 * Student accounts: sign-in by roll number, and the account helpers
 * staff screens use.
 *
 * Signing in fills the same $_SESSION['student'] the guest form fills
 * (name, phone, email) plus the account id and roll number, so every
 * page that already reads the session keeps working unchanged.
 *
 * Failed sign-ins are throttled in login_attempts, the table staff
 * sign-in uses, under a "student:" prefix so a student's roll number
 * can never lock out a staff account of the same name.
 */

declare(strict_types=1);

final class Student
{
    public const LOGIN_OFF      = 'off';
    public const LOGIN_OPTIONAL = 'optional';
    public const LOGIN_REQUIRED = 'required';

    private const MAX_FAILS   = 8;
    private const MAX_FAILS_IP = 30;
    private const LOCK_WINDOW = 900;

    /** Same purpose as Auth::DUMMY_HASH: equal timing for a roll number that does not exist. */
    private const DUMMY_HASH =
        '$2y$12$C6UzMDM.H6dfI/f/IKcEe.3Ipl/6bXWpRPvzoiFAzEbFTM2CFMuBW';

    public static function loginMode(): string
    {
        $mode = get_setting('student_login') ?? self::LOGIN_OPTIONAL;
        return in_array($mode, [self::LOGIN_OFF, self::LOGIN_OPTIONAL, self::LOGIN_REQUIRED], true)
            ? $mode : self::LOGIN_OPTIONAL;
    }

    /**
     * Must a guest prove their email with a code before a test? Read only
     * here. Off unless the super admin turned it on, and never while
     * email cannot be sent, which would shut every guest out.
     */
    public static function guestMustVerify(): bool
    {
        return get_setting('guest_verify') === 'email' && Mailer::configured();
    }

    /** Roll numbers are compared as typed, less spaces and case. */
    public static function normaliseRoll(string $roll): string
    {
        return strtoupper(preg_replace('/\s+/', '', $roll) ?? '');
    }

    public static function attempt(string $roll, string $password): bool
    {
        $roll = self::normaliseRoll($roll);
        $key  = 'student:' . $roll;

        if ($roll === '' || self::lockSecondsLeft($roll) > 0) {
            return false;
        }

        $row = Db::one(
            'SELECT s.*, b.name AS batch_name
               FROM students s
               LEFT JOIN batches b ON b.id = s.batch_id
              WHERE s.roll_no = ? AND s.is_active = 1',
            [$roll]
        );
        $ok = password_verify($password, $row['password_hash'] ?? self::DUMMY_HASH);

        if (!$row || !$ok) {
            Db::insert('login_attempts', ['username' => mb_substr($key, 0, 60), 'ip_address' => client_ip()]);
            return false;
        }

        if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
            Db::update('students', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = ?', [(int)$row['id']]);
        }
        Db::run('DELETE FROM login_attempts WHERE username = ?', [mb_substr($key, 0, 60)]);
        Db::update('students', ['last_login_at' => date('Y-m-d H:i:s')], 'id = ?', [(int)$row['id']]);

        session_regenerate_id(true);
        // A guest sitting in this browser belongs to the guest, not to
        // the account now signing in.
        unset($_SESSION['attempt_id']);
        $_SESSION['student'] = self::sessionData($row);
        self::claimGuestAttempts($row);
        return true;
    }

    /**
     * Tests this student sat as a guest, before they had an account,
     * joined to the account so they show in its history and results.
     *
     * Matched on the phone number (its last ten digits) or the email the
     * account was made with, which are what the guest form asked for.
     * Only finished guest papers move; one already on an account never
     * does. Runs at each sign-in, so papers sat as a guest later are
     * picked up too.
     *
     * @return int how many were joined
     */
    public static function claimGuestAttempts(array $account): int
    {
        $phone = Pattern::phoneKey($account['phone'] ?? null);
        $email = mb_strtolower(trim((string)($account['email'] ?? '')));
        if (strlen($phone) < 10 && $email === '') {
            return 0;
        }
        $where  = [];
        $params = [(int)$account['id']];
        if (strlen($phone) === 10) {
            $where[]  = "RIGHT(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', ''), 10) = ?";
            $params[] = $phone;
        }
        if ($email !== '') {
            $where[]  = 'LOWER(TRIM(email)) = ?';
            $params[] = $email;
        }
        return Db::run(
            "UPDATE quiz_attempts SET student_id = ?
              WHERE student_id IS NULL AND status <> 'in_progress'
                AND (" . implode(' OR ', $where) . ')',
            $params
        )->rowCount();
    }

    public static function lockSecondsLeft(string $roll): int
    {
        $key = mb_substr('student:' . self::normaliseRoll($roll), 0, 60);
        $ip  = client_ip();
        $row = Db::one(
            'SELECT COALESCE(SUM(username = ? AND ip_address = ?), 0) AS pair_fails,
                    COALESCE(SUM(ip_address = ? AND username LIKE \'student:%\'), 0) AS ip_fails,
                    MAX(attempted_at) AS last_attempt
               FROM login_attempts
              WHERE (username = ? OR ip_address = ?)
                AND attempted_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)',
            [$key, $ip, $ip, $key, $ip, self::LOCK_WINDOW]
        );
        // A classroom shares one IP, so the per-IP limit is generous.
        $locked = (int)($row['pair_fails'] ?? 0) >= self::MAX_FAILS
            || (int)($row['ip_fails'] ?? 0) >= self::MAX_FAILS_IP;
        if (!$locked) {
            return 0;
        }
        $last = strtotime((string)$row['last_attempt']);
        return $last ? max(0, $last + self::LOCK_WINDOW - time()) : 0;
    }

    /** The signed-in account's id, or null for a guest or nobody. */
    public static function id(): ?int
    {
        $id = (int)($_SESSION['student']['id'] ?? 0);
        return $id > 0 ? $id : null;
    }

    /**
     * Re-read the account, as Auth does for staff, so switching an
     * account off or renaming it takes effect at once.
     *
     * @return bool false when the account has gone or been switched off
     */
    public static function refresh(): bool
    {
        $id = self::id();
        if ($id === null) {
            return true;
        }
        $row = Db::one(
            'SELECT s.*, b.name AS batch_name
               FROM students s
               LEFT JOIN batches b ON b.id = s.batch_id
              WHERE s.id = ? AND s.is_active = 1',
            [$id]
        );
        if (!$row) {
            self::logout();
            return false;
        }
        $_SESSION['student'] = self::sessionData($row);
        return true;
    }

    public static function logout(): void
    {
        unset($_SESSION['student'], $_SESSION['attempt_id']);
        session_regenerate_id(true);
    }

    /**
     * Top of every student page that needs somebody.
     *
     * With sign-in required, a guest is sent to the sign-in page; with
     * it off or optional, to the details form as before.
     */
    public static function requireStudent(): void
    {
        if (!self::refresh() || !isset($_SESSION['student'])) {
            redirect(self::loginMode() === self::LOGIN_REQUIRED ? 'student/login.php' : 'student/info.php');
        }
        if (self::loginMode() === self::LOGIN_REQUIRED && self::id() === null) {
            unset($_SESSION['student'], $_SESSION['attempt_id']);
            redirect('student/login.php');
        }
        // A guest from before the code was required, or one who skipped
        // it by typing an address: back to the form.
        if (self::id() === null && self::guestMustVerify() && empty($_SESSION['student']['email_verified'])) {
            unset($_SESSION['student'], $_SESSION['attempt_id']);
            redirect('student/info.php');
        }
    }

    private static function sessionData(array $row): array
    {
        return [
            'id'      => (int)$row['id'],
            'roll_no' => $row['roll_no'],
            'name'    => $row['name'],
            'phone'   => $row['phone'] ?? '',
            'email'   => $row['email'] ?? '',
            'batch'   => $row['batch_name'] ?? null,
            'email_verified' => !empty($row['email_verified_at']),
            'phone_verified' => !empty($row['phone_verified_at']),
        ];
    }

    // ---- staff side -------------------------------------------------

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM students WHERE id = ?', [$id]);
    }

    /** Eight characters a student can read off a slip and type on a phone. */
    public static function generatePassword(): string
    {
        // No 0/O, 1/l/I: these get misread from a printed list.
        $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < 8; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $out;
    }

    /**
     * Validate and save one account.
     *
     * @param ?string $password null keeps the current one (edit only)
     * @return int the account id
     * @throws RuntimeException with a message for staff
     */
    public static function save(int $id, array $in, ?string $password): int
    {
        $data = [
            'roll_no'   => self::normaliseRoll((string)($in['roll_no'] ?? '')),
            'name'      => mb_substr(trim((string)($in['name'] ?? '')), 0, 120),
            'phone'     => mb_substr(trim((string)($in['phone'] ?? '')), 0, 30) ?: null,
            'email'     => mb_substr(trim((string)($in['email'] ?? '')), 0, 160) ?: null,
            'batch_id'  => ($b = (int)($in['batch_id'] ?? 0)) > 0 ? $b : null,
            'is_active' => !empty($in['is_active']) ? 1 : 0,
        ];

        if ($data['roll_no'] === '' || !preg_match('/^[A-Z0-9\-\/_.]{1,30}$/', $data['roll_no'])) {
            throw new RuntimeException('A roll number is needed: letters, digits and - / _ . only, up to 30 characters.');
        }
        if ($data['name'] === '') {
            throw new RuntimeException('A student needs a name.');
        }
        if ($data['email'] !== null && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('That email address does not look right.');
        }
        if ($data['batch_id'] !== null && !Db::value('SELECT 1 FROM batches WHERE id = ?', [$data['batch_id']])) {
            $data['batch_id'] = null;
        }
        if ($password !== null) {
            if (mb_strlen($password) < 6) {
                throw new RuntimeException('A password needs at least six characters.');
            }
            $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        } elseif ($id === 0) {
            throw new RuntimeException('A new account needs a password.');
        }

        try {
            if ($id > 0) {
                Db::update('students', $data, 'id = ?', [$id]);
                return $id;
            }
            return Db::insert('students', $data);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new RuntimeException('Roll number ' . $data['roll_no'] . ' is already in use.');
            }
            throw $e;
        }
    }

    /** id => name, for selects. */
    public static function batchOptions(bool $activeOnly = false): array
    {
        $out = [];
        foreach (Db::all('SELECT id, name FROM batches' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY name') as $b) {
            $out[(int)$b['id']] = $b['name'];
        }
        return $out;
    }
}
