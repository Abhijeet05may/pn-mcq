<?php

/**
 * Which questions each exam type offers students.
 *
 * A chapter and its questions belong to one exam type (chapters.category,
 * questions.category). An exam type may also offer the chapters of other
 * types, so one bank serves several exams without a copy: NEET and BITSAT
 * show the IIT-JEE Mains chapters (owner's choice, 13 November 2026), and
 * whatever is added to or fixed in those chapters shows in all three at
 * once. Set by an admin in admin/settings.php ("exam_banks", JSON).
 *
 * Only what students are offered changes. The question bank, publishing
 * and staff pages keep each chapter under its own type. A paper keeps the
 * exam the student chose (quiz_attempts.category), so it is marked with
 * that exam's practice pattern and counted under that exam.
 */

declare(strict_types=1);

final class ExamBank
{
    /** Until an admin saves otherwise: NEET and BITSAT also offer JEE Mains. */
    public const DEFAULT = ['NEET' => ['IIT-JEE Mains'], 'BITSAT' => ['IIT-JEE Mains']];

    /** @return array<string,string[]> exam => the other exams whose chapters it also offers */
    public static function map(): array
    {
        $raw = get_setting('exam_banks');
        $map = $raw === null ? self::DEFAULT : (json_decode($raw, true) ?: []);
        $out = [];
        foreach ((array)$map as $exam => $others) {
            if (!in_array($exam, Course::names(), true)) {
                continue;
            }
            $others = array_values(array_unique(array_filter((array)$others,
                static fn($o): bool => is_string($o) && $o !== $exam && in_array($o, Course::names(), true))));
            if ($others) {
                $out[$exam] = $others;
            }
        }
        return $out;
    }

    /** @param array<string,string[]> $map */
    public static function save(array $map): void
    {
        $clean = [];
        foreach ($map as $exam => $others) {
            if (in_array($exam, Course::names(), true)) {
                $others = array_values(array_unique(array_filter((array)$others,
                    static fn($o): bool => is_string($o) && $o !== $exam && in_array($o, Course::names(), true))));
                if ($others) {
                    $clean[$exam] = $others;
                }
            }
        }
        set_setting('exam_banks', json_encode($clean, JSON_UNESCAPED_UNICODE));
    }

    /**
     * The chapter categories an exam's students draw from: its own first,
     * then the shared ones.
     *
     * @return string[]
     */
    public static function sources(string $exam): array
    {
        return array_values(array_unique(array_merge([$exam], self::map()[$exam] ?? [])));
    }

    /** The exams that also offer this bank's chapters, for "also for NEET, BITSAT". */
    public static function sharedWith(string $bank): array
    {
        $out = [];
        foreach (self::map() as $exam => $others) {
            if (in_array($bank, $others, true)) {
                $out[] = $exam;
            }
        }
        return $out;
    }

    /**
     * "col IN (?, ?)" for an exam's sources, its values added to $params.
     * Every value is a course name, and still goes in as a parameter.
     */
    public static function sqlIn(string $exam, string $col, array &$params): string
    {
        $src = self::sources($exam);
        array_push($params, ...$src);
        return $col . ' IN (' . implode(',', array_fill(0, count($src), '?')) . ')';
    }

    /** May a chapter of $chapterCategory be offered under $exam? */
    public static function offers(string $exam, string $chapterCategory): bool
    {
        return in_array($chapterCategory, self::sources($exam), true);
    }
}
