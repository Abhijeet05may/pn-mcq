<?php

/**
 * What is new since a person last looked, shown once in a window after they
 * sign in (release 2.4.0, owner's request: a new DPP, a notice, an answer or
 * any news should meet students, parents, teachers and staff as they sign
 * in).
 *
 * It keeps nothing of its own. The news is the inbox's (lib/Inbox.php) for a
 * student or a parent and the bell's (lib/Notices.php) for staff, read
 * through them, so each person sees only what their inbox or bell already
 * shows them; "new" is what came after the time they last opened it, which
 * those two keep. "Got it" marks it seen through the same writer as opening
 * the inbox or the bell.
 *
 * Once per sign-in: the sign-in itself arms it (Student::completeSignIn(),
 * Auth's finish(), Guardian::signIn()), and the first page that asks takes
 * it, whether or not there was news. "Later" only closes the window, so the
 * news is there again at the next sign-in. Never on a test screen: only the
 * dashboards and the staff pages ask.
 */

declare(strict_types=1);

final class SignInNews
{
    /** The most items in the window; the rest are behind "See all". */
    public const MAX = 5;

    /** A student's or parent's news that matters most goes first, in this order; the rest newest first. */
    private const FIRST = ['fees', 'timetable', 'attendance', 'homework', 'class-notes', 'dpp', 'class-tests', 'results', 'report-cards',
        'offline-marks', 'ptm', 'doubts', 'tickets', 'messages', 'surveys'];

    private const KINDS = ['student', 'parent', 'staff'];

    public static function on(): bool
    {
        return Features::on('signin_news');
    }

    /** A sign-in happened in this session: the next page that asks may show the window. */
    public static function arm(string $kind): void
    {
        if (in_array($kind, self::KINDS, true)) {
            $_SESSION['signin_news'][$kind] = true;
        }
    }

    /**
     * The news to show now, at most MAX items, or none. Taking it ends this
     * sign-in's window whether or not there was any. $items gives the news
     * (each with key, title, text, at, link); $seen is when the person last
     * looked (null: never).
     *
     * @return array{items:list<array>,more:int}
     */
    public static function take(string $kind, callable $items, ?string $seen): array
    {
        $none = ['items' => [], 'more' => 0];
        if (empty($_SESSION['signin_news'][$kind])) {
            return $none;
        }
        unset($_SESSION['signin_news'][$kind]);
        if (!self::on()) {
            return $none;
        }
        try {
            $new = array_values(array_filter($items(), static fn(array $it): bool => $seen === null || (string)$it['at'] > $seen));
        } catch (Throwable $e) {
            // A sign-in must never fail on the window.
            error_log('Sign-in news: ' . $e->getMessage());
            return $none;
        }
        if ($kind !== 'staff') {
            $rank = array_flip(self::FIRST);
            usort($new, static fn(array $a, array $b): int => [$rank[$a['key']] ?? 99, (string)$b['at']] <=> [$rank[$b['key']] ?? 99, (string)$a['at']]);
        }
        return ['items' => array_slice($new, 0, self::MAX), 'more' => max(0, count($new) - self::MAX)];
    }

    /**
     * When news counts from for the window: when they last looked, else when
     * the account was made. A new account is never greeted with weeks of
     * news from before it existed (2.10.5).
     */
    public static function since(?string $seen, string $kind, int $id): ?string
    {
        if ($seen !== null || $id <= 0) {
            return $seen;
        }
        $table = ['staff' => 'admin_users', 'student' => 'students', 'parent' => 'parents'][$kind] ?? null;
        if ($table === null) {
            return null;
        }
        try {
            $made = Db::value("SELECT created_at FROM `$table` WHERE id = ?", [$id]);
        } catch (PDOException $e) {
            return null;
        }
        return $made ? (string)$made : null;
    }

    /** "Got it": everything up to now is seen, as opening the inbox or the bell does. */
    public static function seen(string $kind, int $id): void
    {
        if ($id <= 0) {
            return;
        }
        if ($kind === 'staff') {
            Notices::markSeen($id);
        } elseif (in_array($kind, ['student', 'parent'], true)) {
            Inbox::markSeen($kind, $id);
        }
    }

    /** Where "Got it" without script goes back to: a page of this site only. */
    public static function back(string $back, string $fallback): string
    {
        $back = trim($back);
        return preg_match('~^[a-z0-9_/\-]+(\.php)?(\?[^\s<>"\']*)?$~i', $back) && !str_contains($back, '..') ? $back : $fallback;
    }
}
