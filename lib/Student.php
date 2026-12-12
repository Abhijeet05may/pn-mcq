<?php

/**
 * Student accounts: made by staff, or by the student (sign-up with an
 * email code, or Google); sign-in by roll number or email and password,
 * by an email code, or by Google; and the account helpers staff screens
 * use.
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

    /**
     * May students make their own account (sign-up page, Google)? Read
     * only here. Needs accounts switched on and a way to send the code.
     */
    public static function signupOpen(): bool
    {
        return get_setting('student_signup') === '1' && self::loginMode() !== self::LOGIN_OFF && Mailer::configured();
    }

    /** Sign in by roll number, or by email where one account has it. */
    public static function attempt(string $identifier, string $password): bool
    {
        $key = self::loginKey($identifier);

        if ($key === 'student:' || self::lockSecondsLeft($identifier) > 0) {
            return false;
        }

        if (str_contains($identifier, '@')) {
            $rows = self::accountsByEmail($identifier);
            $row = count($rows) === 1 ? $rows[0] : null;
        } else {
            $row = Db::one(
                'SELECT s.*, b.name AS batch_name
                   FROM students s
                   LEFT JOIN batches b ON b.id = s.batch_id
                  WHERE s.roll_no = ? AND s.is_active = 1',
                [self::normaliseRoll($identifier)]
            );
        }
        $ok = password_verify($password, $row['password_hash'] ?? self::DUMMY_HASH);

        if (!$row || !$ok) {
            Db::insert('login_attempts', ['username' => $key, 'ip_address' => client_ip()]);
            return false;
        }

        if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
            Db::update('students', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = ?', [(int)$row['id']]);
        }
        Db::run('DELETE FROM login_attempts WHERE username = ?', [$key]);
        self::signIn($row);
        return true;
    }

    /**
     * Sign an account in: by password, by a code, or by Google. The one
     * place a student session is made, so each way in behaves the same.
     */
    public static function signIn(array $row, string $method = 'password'): void
    {
        // Every sign-in is recorded with the address it came from; without
        // one there is nothing to show the student or staff, so no sign-in.
        if (client_ip() === '') {
            flash('We could not read your connection\'s address, so you cannot sign in from here. Try another network, or turn off a VPN or proxy, and sign in again.', 'error');
            redirect('student/login.php');
        }
        // On as many devices as the account allows already: the student
        // chooses one to sign out first (student/devices_choose.php), and
        // nothing about this sign-in is kept until they do.
        if (Access::deviceFull((int)$row['id'])) {
            session_regenerate_id(true);
            $_SESSION['device_pick'] = ['id' => (int)$row['id'], 'method' => $method, 'at' => time()];
            redirect('student/devices_choose.php');
        }
        self::completeSignIn($row, $method);
    }

    /** How long a sign-in waits for the student to pick a device to sign out. */
    public const DEVICE_PICK_SECONDS = 600;

    /**
     * The sign-in itself, once there is room for this device. Called by
     * signIn() and, after a device is signed out, by devices_choose.php.
     */
    public static function completeSignIn(array $row, string $method = 'password'): void
    {
        unset($_SESSION['device_pick']);
        Db::update('students', ['last_login_at' => date('Y-m-d H:i:s')], 'id = ?', [(int)$row['id']]);
        $newDevice = false;
        try {
            // A browser never seen on this account before, on an account
            // that has signed in before: worth telling its owner.
            $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
            $newDevice = (bool)Db::value('SELECT 1 FROM student_logins WHERE student_id = ? LIMIT 1', [(int)$row['id']])
                && !Db::value('SELECT 1 FROM student_logins WHERE student_id = ? AND user_agent <=> ? LIMIT 1', [(int)$row['id'], $ua ?: null]);
        } catch (PDOException) {
        }
        // The security record the Terms describe; kept Privacy::LOGIN_RECORD_DAYS.
        try {
            Db::insert('student_logins', [
                'student_id' => (int)$row['id'],
                'method'     => in_array($method, ['password', 'code', 'google'], true) ? $method : 'password',
                'ip_address' => client_ip(),
                'user_agent' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
            ]);
        } catch (PDOException $e) {
            // Before migration 018 there is no table; signing in must still work.
        }
        session_regenerate_id(true);
        // A guest sitting in this browser belongs to the guest, not to
        // the account now signing in.
        unset($_SESSION['attempt_id']);
        $_SESSION['student'] = self::sessionData($row);
        // What is new since they last looked, once, on the dashboard (lib/SignInNews.php).
        SignInNews::arm('student');
        // This device, within the number the account allows (lib/Access.php).
        Access::signedIn((int)$row['id'], $method);
        self::claimGuestAttempts($row);
        if ($newDevice) {
            try {
                Notify::newDevice((int)$row['id'], Access::deviceLabel((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), client_ip());
            } catch (Throwable $e) {
                error_log('new device email: ' . $e->getMessage());
            }
        }
    }

    /** The sign-in waiting for a device to be signed out, while it is fresh. */
    public static function pendingDevicePick(): ?array
    {
        $p = $_SESSION['device_pick'] ?? null;
        if (!is_array($p) || empty($p['id']) || time() - (int)($p['at'] ?? 0) > self::DEVICE_PICK_SECONDS) {
            unset($_SESSION['device_pick']);
            return null;
        }
        return $p;
    }

    /** Active accounts with this email (normally none or one). */
    public static function accountsByEmail(string $email): array
    {
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [];
        }
        return Db::all(
            'SELECT s.*, b.name AS batch_name
               FROM students s
               LEFT JOIN batches b ON b.id = s.batch_id
              WHERE LOWER(TRIM(s.email)) = ? AND s.is_active = 1
              ORDER BY s.id',
            [$email]
        );
    }

    /** One account by id, with its batch name, as signIn() wants it. */
    public static function accountRow(int $id): ?array
    {
        return Db::one(
            'SELECT s.*, b.name AS batch_name FROM students s LEFT JOIN batches b ON b.id = s.batch_id
              WHERE s.id = ? AND s.is_active = 1',
            [$id]
        );
    }

    /**
     * An account a student makes for themselves, after proving the email
     * with a code (or Google). The roll number is made up here.
     *
     * @return int the account id
     * @throws RuntimeException with a message for the student
     */
    public static function createSelf(string $name, string $email, ?string $phone, ?string $password, string $source = 'self', ?string $googleSub = null, ?string $passwordHash = null): int
    {
        $name = mb_substr(trim($name), 0, 120);
        $email = mb_strtolower(trim($email));
        if ($name === '') {
            throw new RuntimeException('Please enter your name.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Please enter a valid email address.');
        }
        if ($password !== null && mb_strlen($password) < 6) {
            throw new RuntimeException('A password needs at least six characters.');
        }
        // With no password chosen (Google), one nobody knows; "Forgot
        // password" sets a real one.
        // A hash made when the form was sent, so the password never sat
        // in the session as typed.
        $hash = $passwordHash ?? password_hash($password ?? bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
        for ($i = 0; $i < 5; $i++) {
            try {
                return Db::insert('students', [
                    'roll_no'           => self::newRoll(),
                    'name'              => $name,
                    'phone'             => ($p = mb_substr(trim((string)$phone), 0, 30)) !== '' ? $p : null,
                    'email'             => $email,
                    'email_verified_at' => date('Y-m-d H:i:s'),
                    'google_sub'        => $googleSub,
                    'signup_source'     => in_array($source, ['self', 'google'], true) ? $source : 'self',
                    'password_hash'     => $hash,
                    'is_active'         => 1,
                ]);
            } catch (PDOException $e) {
                // A roll number taken a moment ago: try another. Anything else is real.
                if ($e->getCode() !== '23000' || $googleSub !== null && Db::value('SELECT 1 FROM students WHERE google_sub = ?', [$googleSub])) {
                    throw $e;
                }
            }
        }
        throw new RuntimeException('The account could not be made just now. Please try again.');
    }

    /** "S" and seven digits, unused: S2604817. Staff roll numbers are left alone. */
    private static function newRoll(): string
    {
        do {
            $roll = 'S' . date('y') . str_pad((string)random_int(0, 99999), 5, '0', STR_PAD_LEFT);
        } while (Db::value('SELECT 1 FROM students WHERE roll_no = ?', [$roll]));
        return $roll;
    }

    /** @throws RuntimeException */
    public static function setPassword(int $id, string $password): void
    {
        if (strlen($password) < Validate::PASSWORD_MIN) {
            throw new RuntimeException('A password needs at least ' . Validate::PASSWORD_MIN . ' characters.');
        }
        Db::update('students', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = ?', [$id]);
    }

    /** Failed sign-ins are counted per roll number or email, never across the two. */
    private static function loginKey(string $identifier): string
    {
        $id = str_contains($identifier, '@') ? mb_strtolower(trim($identifier)) : self::normaliseRoll($identifier);
        return mb_substr('student:' . $id, 0, 60);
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

    public static function lockSecondsLeft(string $identifier): int
    {
        $key = self::loginKey($identifier);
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
        // This device was signed out: from another of the account's devices
        // (Profile, or the question at a sign-in past the limit) or by staff.
        if (!Access::stillSignedIn($id)) {
            unset($_SESSION['student'], $_SESSION['attempt_id']);
            session_regenerate_id(true);
            $max = Access::deviceLimit($id);
            flash('This device was signed out of your account, from another device or by the institute.'
                . ($max !== null ? ' Your account can be signed in on ' . $max . ($max === 1 ? ' device' : ' devices') . ' at a time.' : ''), 'error');
            return false;
        }
        $_SESSION['student'] = self::sessionData($row);
        return true;
    }

    public static function logout(): void
    {
        if (self::id() !== null) {
            Access::forgetSession();
        }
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
        // An account that was just signed out (switched off, or signed in on
        // too many devices) goes back to signing in, not to the guest form.
        $wasAccount = self::id() !== null;
        if (!self::refresh() || !isset($_SESSION['student'])) {
            redirect(self::loginMode() === self::LOGIN_REQUIRED || ($wasAccount && self::loginMode() !== self::LOGIN_OFF)
                ? 'student/login.php' : 'student/info.php');
        }
        // A guest who opened their result link (r.php) proved the name and the
        // email or mobile on the paper: that one result opens for them, even
        // with guests closed, the email code required, or a paper from before
        // agreements were asked. Nothing else opens on the strength of it.
        $linked = self::id() === null ? (int)($_SESSION['student']['from_link'] ?? 0) : 0;
        $viaLink = $linked > 0 && app_page() === 'student/result.php'
            && (int)($_SESSION['attempt_id'] ?? 0) === $linked;
        if (self::loginMode() === self::LOGIN_REQUIRED && self::id() === null && !$viaLink) {
            if ($linked === 0) {
                unset($_SESSION['student'], $_SESSION['attempt_id']);
            }
            redirect('student/login.php');
        }
        // A guest from before the code was required, or one who skipped
        // it by typing an address: back to the form.
        if (self::id() === null && !$viaLink && self::guestMustVerify() && empty($_SESSION['student']['email_verified'])) {
            unset($_SESSION['student'], $_SESSION['attempt_id']);
            redirect('student/info.php');
        }
        // Agreement to the Privacy Policy and Terms (DPDP Act): an account
        // agrees once per version of the notice, a guest on the form.
        // Nothing opens without it.
        if (self::id() !== null && !Consent::accountCurrent($_SESSION['student']['consent_version'] ?? null)) {
            redirect('student/consent.php');
        }
        if (self::id() === null && !$viaLink && empty($_SESSION['student']['consent_id'])) {
            unset($_SESSION['student'], $_SESSION['attempt_id']);
            redirect('student/info.php');
        }
        // guest/, user/ or student/ in the address, as the person is (lib/RoleUrl.php).
        RoleUrl::canonicalise();
    }

    /** An institute student (assigned by staff): no free limits, no plan needed. */
    public const TYPE_STUDENT = 'student';
    /** A person who made their own account: free limits or a paid plan. */
    public const TYPE_USER = 'user';
    public const TYPE_LABELS = [self::TYPE_STUDENT => 'Institute student', self::TYPE_USER => 'User'];

    /**
     * An account's type (migration 023): what a teacher set, else from how
     * it was made (by staff: a Student; sign-up or Google: a User).
     */
    public static function type(array $row): string
    {
        $set = (string)($row['account_type'] ?? '');
        if (isset(self::TYPE_LABELS[$set])) {
            return $set;
        }
        return ($row['signup_source'] ?? 'staff') === 'staff' ? self::TYPE_STUDENT : self::TYPE_USER;
    }

    /**
     * Whether a student page shows this account's roll number: an
     * institute student's, never a user's (who signs in with email or
     * Google; their number is the system's own). Takes a row or a session.
     */
    public static function showsRoll(array $who): bool
    {
        return ($who['type'] ?? self::type($who)) === self::TYPE_STUDENT;
    }

    /** SQL true for accounts of one type, with the table aliased as $t. */
    public static function typeSql(string $type, string $t = 's'): string
    {
        // The same rule as type(), with no NULL left to make NOT unknown.
        return "COALESCE($t.account_type, IF($t.signup_source = 'staff', 'student', 'user')) = "
            . ($type === self::TYPE_STUDENT ? "'student'" : "'user'");
    }

    private static function sessionData(array $row): array
    {
        return [
            'id'      => (int)$row['id'],
            'type'    => self::type($row),
            'roll_no' => $row['roll_no'],
            'name'    => $row['name'],
            'phone'   => $row['phone'] ?? '',
            'email'   => $row['email'] ?? '',
            'batch'   => $row['batch_name'] ?? null,
            'email_verified' => !empty($row['email_verified_at']),
            'phone_verified' => !empty($row['phone_verified_at']),
            'consent_version' => $row['consent_version'] ?? null,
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
        // The branch only when the form sent one (migration 045): an import or an
        // older form, or branches switched off, leaves it as it was.
        if (Branch::ready() && array_key_exists('branch_id', $in)) {
            $bid = (int)$in['branch_id'];
            if ($bid > 0 && !isset(Branch::options(null, false)[$bid])) {
                throw new RuntimeException('Choose a branch from the list.');
            }
            if ($bid <= 0 && Branch::limited()) {
                throw new RuntimeException('Choose which branch the student belongs to.');
            }
            $data['branch_id'] = $bid > 0 ? $bid : null;
        }
        // The type is written only when the form says (the edit page); an
        // import or an older form leaves it to how the account was made.
        if (isset($in['account_type']) && isset(self::TYPE_LABELS[(string)$in['account_type']])) {
            $data['account_type'] = (string)$in['account_type'];
        }

        try {
            if ($id > 0) {
                Db::update('students', $data, 'id = ?', [$id]);
            } else {
                $id = Db::insert('students', $data);
            }
            // The batch written here becomes a membership (lib/Batch.php, migration 042).
            Batch::syncMain($id);
            return $id;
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
        return Batch::options($activeOnly);
    }
}
