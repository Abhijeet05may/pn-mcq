<?php
/**
 * Exam patterns and their sections.
 *
 * A pattern is a reusable blueprint: how many questions of each type,
 * and what each section is worth. Chapter practice is just a pattern
 * with one section.
 */

declare(strict_types=1);

final class Pattern
{
    public const PRACTICE_CODE = 'practice_25';

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM exam_patterns WHERE id = ?', [$id]);
    }

    public static function byCode(string $code): ?array
    {
        return Db::one('SELECT * FROM exam_patterns WHERE code = ?', [$code]);
    }

    /**
     * Finds the most appropriate practice pattern for a given category.
     */
    public static function resolvePracticePattern(string $category): ?array
    {
        $patterns = self::active('practice');
        if (!$patterns) {
            return null;
        }

        $catLower = strtolower($category);
        foreach ($patterns as $p) {
            $nameLower = strtolower($p['name']);
            if (str_contains($catLower, 'neet') && str_contains($nameLower, 'neet')) {
                return $p;
            }
            if (str_contains($catLower, 'main') && str_contains($nameLower, 'main')) {
                return $p;
            }
            if (str_contains($catLower, 'adv') && str_contains($nameLower, 'adv')) {
                return $p;
            }
        }

        // Fallback to the first active practice pattern
        return $patterns[0];
    }

    /** @return array<int,array> patterns a student may pick */
    public static function active(string $mode): array
    {
        return Db::all(
            'SELECT * FROM exam_patterns
              WHERE is_active = 1 AND mode = ?
              ORDER BY name',
            [$mode]
        );
    }

    /** @return array<int,array> sections in paper order */
    public static function sections(int $patternId): array
    {
        return Db::all(
            'SELECT * FROM exam_sections
              WHERE pattern_id = ?
              ORDER BY sort_order, section_no',
            [$patternId]
        );
    }

    public static function section(int $id): ?array
    {
        return Db::one('SELECT * FROM exam_sections WHERE id = ?', [$id]);
    }
}
