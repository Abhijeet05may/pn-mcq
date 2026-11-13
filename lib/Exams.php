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
    /** category => [short name, badge, colour key] */
    private const META = [
        'NEET'             => ['NEET', 'NE', 'neet'],
        'IIT-JEE Mains'    => ['JEE Mains', 'JM', 'jm'],
        'IIT-JEE Advanced' => ['JEE Advanced', 'JA', 'ja'],
        'BITSAT'           => ['BITSAT', 'BI', 'bit'],
    ];

    private static ?array $offered = null;
    private static ?array $mocks = null;

    public static function label(string $exam): string
    {
        return self::META[$exam][0] ?? $exam;
    }

    public static function badge(string $exam): string
    {
        return self::META[$exam][1] ?? strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $exam), 0, 2));
    }

    /** The colour key, for class names such as "x-jm". */
    public static function key(string $exam): string
    {
        return self::META[$exam][2] ?? 'other';
    }

    /**
     * The exams with something to practise: their own visible chapters or
     * those of a bank they offer (ExamBank), in the order of CATEGORIES.
     *
     * @return list<string>
     */
    public static function offered(): array
    {
        if (self::$offered === null) {
            $banks = array_column(Db::all('SELECT DISTINCT category FROM chapters WHERE is_visible = 1'), 'category');
            self::$offered = array_values(array_filter(CATEGORIES, static fn(string $exam): bool =>
                (bool)array_intersect(ExamBank::sources($exam), $banks)));
        }
        return self::$offered;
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
