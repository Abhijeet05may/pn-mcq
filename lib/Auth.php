<?php
/**
 * Staff authentication for the qbank and admin areas.
 *
 * Two roles:
 *   editor — question bank only (write questions, never see students)
 *   admin  — everything, including results and personal details
 *
 * Passwords are hashed with password_hash(); nothing is compared in
 * plain text. Failed attempts are throttled per session.
 */

declare(strict_types=1);

final class Auth
{
    private const MAX_FAILS   = 6;
    private const LOCK_WINDOW = 600; // seconds

    /** Which roles may open which area. */
    private const AREA_ROLES = [
        AREA_QBANK => [ROLE_EDITOR, ROLE_ADMIN],
        AREA_ADMIN => [ROLE_ADMIN],
    ];

    public static function attempt(string $username, string $password): bool
    {
        if (self::lockSecondsLeft($username) > 0) {
            return false;
        }

        $user = Db::one(
            'SELECT id, username, password_hash, display_name, role
               FROM admin_users
              WHERE username = ? AND is_active = 1',
            [trim($username)]
        );

        // Always run a hash comparison, even when the user does not
        // exist, so response time does not reveal valid usernames.
        $hash = $user['password_hash']
            ?? '$2y$12$0000000000000000000000000000000000000000000000000000u';

        if (!password_verify($password, $hash) || !$user) {
            self::recordFailure($username);
            return false;
        }

        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            Db::update(
                'admin_users',
                ['password_hash' => password_hash($password, PASSWORD_DEFAULT)],
                'id = ?',
                [$user['id']]
            );
        }

        session_regenerate_id(true);
        $_SESSION['staff'] = [
            'id'   => (int)$user['id'],
            'name' => $user['display_name'] ?: $user['username'],
            'role' => $user['role'] ?: ROLE_EDITOR,
        ];
        self::clearFailures($username);

        Db::update('admin_users', ['last_login_at' => date('Y-m-d H:i:s')],
                   'id = ?', [$user['id']]);

        return true;
    }

    public static function check(): bool
    {
        return isset($_SESSION['staff']['id']);
    }

    public static function user(): ?array
    {
        return $_SESSION['staff'] ?? null;
    }

    public static function role(): ?string
    {
        return $_SESSION['staff']['role'] ?? null;
    }

    public static function isAdmin(): bool
    {
        return self::role() === ROLE_ADMIN;
    }

    /** True when the signed-in user may open this area. */
    public static function canAccess(string $area): bool
    {
        $role = self::role();
        return $role !== null
            && in_array($role, self::AREA_ROLES[$area] ?? [], true);
    }

    /**
     * Put this at the top of every staff page:
     *     Auth::require(AREA_QBANK);
     *
     * Sends anonymous visitors to the shared sign-in page, and sends
     * an editor who wandered into admin/ back to the question bank
     * rather than looping them through a login they already passed.
     */
    public static function require(string $area): void
    {
        if (!self::check()) {
            $_SESSION['_after_login'] = $_SERVER['REQUEST_URI'] ?? null;
            redirect('login.php');
        }

        if (!self::canAccess($area)) {
            flash('That area needs an administrator account.', 'error');
            redirect(self::homeFor(self::role()));
        }
    }

    /** Where a given role lands after signing in. */
    public static function homeFor(?string $role): string
    {
        return $role === ROLE_ADMIN
            ? 'admin/dashboard.php'
            : 'qbank/questions.php';
    }

    public static function logout(): void
    {
        unset($_SESSION['staff']);
        session_regenerate_id(true);
    }

    // ---- throttling ------------------------------------------------

    public static function lockSecondsLeft(string $username): int
    {
        $ip = client_ip();
        $row = Db::one(
            'SELECT COUNT(*) as fails, MAX(attempted_at) as last_attempt 
               FROM login_attempts 
              WHERE (username = ? OR ip_address = ?) 
                AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)',
            [$username, $ip]
        );

        if ((int)$row['fails'] < 5) {
            return 0;
        }

        $last = strtotime((string)$row['last_attempt']);
        $liftAt = $last + (15 * 60);
        return max(0, $liftAt - time());
    }

    private static function recordFailure(string $username): void
    {
        Db::insert('login_attempts', [
            'username'   => $username,
            'ip_address' => client_ip()
        ]);
    }

    private static function clearFailures(string $username): void
    {
        Db::run('DELETE FROM login_attempts WHERE username = ?', [$username]);
    }
}
