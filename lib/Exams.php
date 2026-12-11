<?php
/**
 * The exams a student can prepare for, as the student side shows them:
 * a short name, a two-letter badge and a colour key (the --s-x- tokens),
 * and each exam's full mock papers for the sidebar and its page
 * (student/select.php?mode=mock&exam=...).
 *
 * Which papers an exam lists follows the rule of migration 007: a paper
 * tied to an exam is listed under that exam only, an untied one under
 * every exam.
 */
declare(strict_types=1);

final class Exams
{
    private static ?array $offered = null;
    private static ?array $mocks = null;

    // Name, badge and colour are the course's (lib/Course.php, set on
    // super/courses.php); these stay so the student pages need not change.

    public static function label(string $exam): string
    {
        return Course::label($exam);
    }

    public static function badge(string $exam): string
    {
        return Course::badge($exam);
    }

    /** The colour key, for class names such as "x-blue". */
    public static function key(string $exam): string
    {
        return Course::colour($exam);
    }

    /**
     * The active courses with something to practise: their own visible
     * chapters or those of a bank they offer (ExamBank), in course order.
     *
     * @return list<string>
     */
    public static function offered(): array
    {
        if (self::$offered === null) {
            $banks = array_column(Db::all('SELECT DISTINCT category FROM chapters WHERE is_visible = 1'), 'category');
            self::$offered = array_values(array_filter(Course::names(true), static fn(string $exam): bool =>
                (bool)array_intersect(ExamBank::sources($exam), $banks)));
        }
        return self::$offered;
    }

    /**
     * The exam a student's mock papers open on when none is named: the
     * course they prepare for, else a course of a batch they are in now,
     * else the first exam with papers, else the first offered. '' with none.
     */
    public static function forStudent(?int $sid): string
    {
        $offered = self::offered();
        $mine = self::mine($sid);
        if ($mine) {
            return $mine[0];
        }
        foreach ($offered as $exam) {
            if (self::mockPapers($exam)) {
                return $exam;
            }
        }
        return (string)($offered[0] ?? '');
    }

    /**
     * The exams that are a student's own, of those offered: the course they
     * prepare for first, then the courses of the batches they are in now.
     * [] for a guest or a student with neither (2.10.6, the sidebar).
     *
     * @return list<string>
     */
    public static function mine(?int $sid): array
    {
        $offered = self::offered();
        if ($sid === null || !$offered) {
            return [];
        }
        $mine = [(string)Db::value('SELECT course FROM students WHERE id = ?', [$sid])];
        $ids = Batch::idsOf($sid);
        if ($ids) {
            $mine = array_merge($mine, array_column(Db::all(
                "SELECT DISTINCT category FROM batches WHERE category IS NOT NULL AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id',
                array_values($ids)), 'category'));
        }
        return array_values(array_unique(array_filter($mine, static fn($e): bool => $e !== '' && in_array($e, $offered, true))));
    }

    /** @return list<array> the full mock papers listed under one exam */
    public static function mockPapers(string $exam): array
    {
        self::$mocks ??= Pattern::active('mock');
        return array_values(array_filter(self::$mocks, static fn(array $p): bool =>
            empty($p['category']) || $p['category'] === $exam));
    }

    /** Open now and closing at a set time: a paper everyone sits together. */
    public static function isLive(array $p): bool
    {
        $now = time();
        return !empty($p['closes_at']) && $now < strtotime((string)$p['closes_at'])
            && (empty($p['opens_at']) || strtotime((string)$p['opens_at']) <= $now);
    }

    /** Not open yet. */
    public static function isSoon(array $p): bool
    {
        return !empty($p['opens_at']) && time() < strtotime((string)$p['opens_at']);
    }
}
