<?php

/**
 * Each role's own address (owner's request, Phase 0.3 of the ERP plan;
 * decisions F10, F11, F22). The files stay where they are; the address
 * says who is inside:
 *
 *   editor        qbank/  → editor/
 *   admin         qbank/  → admin/qbank/
 *   super admin   super/  → superadmin/,  qbank/ → superadmin/qbank/,
 *                 admin/  → superadmin/admin/
 *   student pages student/ → guest/, user/ or student/ (institute student)
 *
 * url() writes every link through path(); .htaccess serves each address
 * from the real folder in place (no redirect, so a POST is never lost);
 * canonicalise(), called by Auth::require() and Student::requireStudent(),
 * sends a page opened at another address (an old bookmark, an email link,
 * a role that changed) to this person's own, for a full page load only.
 *
 * The address is a label, never a lock: every page still checks who may
 * open it. public_url() (emails, canonical links, the sitemap, Google's
 * callback) never carries a role.
 */

declare(strict_types=1);

final class RoleUrl
{
    /** role => [real folder prefix => address prefix], longest first where they overlap. */
    public const STAFF = [
        ROLE_EDITOR => ['qbank/' => 'editor/'],
        ROLE_ADMIN  => ['qbank/' => 'admin/qbank/'],
        ROLE_SUPER  => ['super/' => 'superadmin/', 'qbank/' => 'superadmin/qbank/', 'admin/' => 'superadmin/admin/'],
        // A teacher's own pages are in teacher/ already; the bank, when opened to them, joins it.
        ROLE_TEACHER => ['qbank/' => 'teacher/qbank/'],
    ];

    /** Student pages by who is signed in. */
    public const STUDENT = ['guest' => 'guest/', 'user' => 'user/', 'student' => 'student/'];

    /** Never given a role's address: registered with an outside service, or read before anyone is known. */
    public const FIXED = ['student/google_callback.php'];

    /** The address a path (relative to the app root) has for whoever is signed in now. */
    public static function path(string $path): string
    {
        if ($path === '' || in_array(strtok($path, '?#'), self::FIXED, true)) {
            return $path;
        }
        if (str_starts_with($path, 'student/')) {
            $who = self::studentKind();
            return $who === null ? $path : self::STUDENT[$who] . substr($path, 8);
        }
        $role = $_SESSION['staff']['role'] ?? null;
        if (!is_string($role) || !isset(self::STAFF[$role])) {
            return $path;
        }
        foreach (self::STAFF[$role] as $from => $to) {
            if (str_starts_with($path, $from)) {
                return $to . substr($path, strlen($from));
            }
        }
        return $path;
    }

    /** 'guest', 'user', 'student', or null when no student is signed in. */
    public static function studentKind(): ?string
    {
        $s = $_SESSION['student'] ?? null;
        if (!is_array($s)) {
            return null;
        }
        if (empty($s['id'])) {
            return 'guest';
        }
        return ($s['type'] ?? '') === Student::TYPE_STUDENT ? 'student' : 'user';
    }

    /**
     * A full page opened at an address that is not this person's own goes
     * to their own (302: the right address depends on who asks, so no
     * browser should remember it). Fetches, posts and files are left alone.
     */
    public static function canonicalise(): void
    {
        if (PHP_SAPI === 'cli' || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            return;
        }
        $dest = $_SERVER['HTTP_SEC_FETCH_DEST'] ?? null;
        $html = str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html');
        if (($dest !== null && $dest !== 'document') || ($dest === null && !$html)
            || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
            return;
        }
        $page = app_page();
        if ($page === '') {
            return;
        }
        $uri = rawurldecode((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
        if (BASE_URL !== '' && str_starts_with($uri, BASE_URL . '/')) {
            $uri = substr($uri, strlen(BASE_URL));
        }
        $uri = ltrim($uri, '/');
        $want = self::path($page);
        if (self::same($uri, $want)) {
            return;
        }
        // Keep the style it was asked in: with .php, or without.
        $target = str_ends_with(strtolower($uri), '.php') ? $want : self::bare($want);
        $query = (string)($_SERVER['QUERY_STRING'] ?? '');
        header('Location: ' . BASE_URL . '/' . $target . ($query !== '' ? '?' . $query : ''), true, 302);
        exit;
    }

    private static function same(string $a, string $b): bool
    {
        return strtolower(self::bare($a)) === strtolower(self::bare($b));
    }

    /** "x/index.php" and "x/index" as "x/"; any other "y.php" as "y". */
    private static function bare(string $p): string
    {
        $p = (string)preg_replace('/\.php$/i', '', $p);
        return (string)preg_replace('#(^|/)index$#i', '$1', $p);
    }
}
