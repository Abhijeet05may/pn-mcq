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
        return self::practiceFor($category)['pattern'];
    }

    /**
     * The practice pattern for a course and why it was chosen, for the
     * patterns list: how is "own" (filed under the course), "name" (an
     * older pattern whose name matches), "bank" (that of an exam whose
     * chapters the course offers; via names it), "fallback" (the first
     * active practice pattern) or "none" (no active practice pattern).
     *
     * @return array{pattern: ?array, how: string, via: string}
     */
    public static function practiceFor(string $category): array
    {
        $patterns = self::active('practice');
        if (!$patterns) {
            return ['pattern' => null, 'how' => 'none', 'via' => ''];
        }

        // The exam's own pattern; else that of a bank it shares (BITSAT,
        // which has none, marks like the JEE Mains chapters it offers).
        foreach (ExamBank::sources($category) as $source) {
            [$match, $how] = self::practiceByName($patterns, $source);
            if ($match !== null) {
                return ['pattern' => $match, 'how' => $source === $category ? $how : 'bank', 'via' => $source];
            }
        }

        // Fallback to the first active practice pattern
        return ['pattern' => $patterns[0], 'how' => 'fallback', 'via' => ''];
    }

    /** @return array{0: ?array, 1: string} the pattern and "own" or "name" */
    private static function practiceByName(array $patterns, string $category): array
    {
        // A pattern filed under the course is that course's own (the setup
        // wizard files one under each course it adds). The name rules
        // below are for the JEE/NEET patterns made before courses existed.
        foreach ($patterns as $p) {
            if ((string)($p['category'] ?? '') === $category) {
                return [$p, 'own'];
            }
        }

        $catLower = strtolower($category);
        foreach ($patterns as $p) {
            $nameLower = strtolower($p['name']);
            if (str_contains($catLower, 'neet') && str_contains($nameLower, 'neet')) {
                return [$p, 'name'];
            }
            if (str_contains($catLower, 'bitsat') && str_contains($nameLower, 'bitsat')) {
                return [$p, 'name'];
            }
            if (str_contains($catLower, 'main') && str_contains($nameLower, 'main')) {
                return [$p, 'name'];
            }
            if (str_contains($catLower, 'adv') && str_contains($nameLower, 'adv')) {
                return [$p, 'name'];
            }
        }
        return [null, ''];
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

    /**
     * The subjects a paper carries, for its badges: its sections' own
     * subjects in paper order, or where no section names one (a section
     * drawing from any subject) the subjects its course teaches.
     *
     * @return string[]
     */
    public static function subjectNames(array $pattern): array
    {
        $names = array_values(array_unique(array_filter(array_column(Db::all(
            'SELECT sj.name FROM exam_sections s JOIN subjects sj ON sj.id = s.subject_id
              WHERE s.pattern_id = ? ORDER BY s.sort_order, s.section_no', [(int)$pattern['id']]), 'name'))));
        if ($names || empty($pattern['category'])) {
            return $names;
        }
        $c = Course::find((string)$pattern['category']);
        return $c ? array_values(array_column(Course::subjects((int)$c['id']), 'name')) : [];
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

    // ---- schedule --------------------------------------------------

    /** The last ten digits, which is what two spellings of one number share. */
    public static function phoneKey(?string $phone): string
    {
        return substr(preg_replace('/\D+/', '', (string)$phone), -10);
    }

    /**
     * Why this test cannot be started right now, in words for the
     * student — or null when it can.
     *
     * Decided here and nowhere else, so the list, the instructions
     * page and start.php can never disagree about whether a test is
     * open.
     *
     * "One attempt each" is counted by account for a signed-in student.
     * A guest has only a phone number to be counted by, so a test with
     * a limit asks a guest for one.
     */
    public static function closedReason(array $pattern, ?string $phone = null, ?int $studentId = null): ?string
    {
        $now = time();

        if (!empty($pattern['opens_at']) && $now < strtotime((string)$pattern['opens_at'])) {
            return 'This test opens on ' . fmt_datetime($pattern['opens_at']) . '.';
        }
        if (!empty($pattern['closes_at']) && $now >= strtotime((string)$pattern['closes_at'])) {
            return 'This test closed on ' . fmt_datetime($pattern['closes_at']) . '.';
        }

        // Set for particular batches: only their students may sit it.
        if (!empty($pattern['id'])) {
            $batches = array_map('intval', array_column(
                Db::all('SELECT batch_id FROM pattern_batches WHERE pattern_id = ?', [(int)$pattern['id']]),
                'batch_id'
            ));
            if ($batches) {
                if ($studentId === null) {
                    return 'This test is set for particular batches. Sign in with your roll number to take it.';
                }
                // Any of the student's batches will do (migration 042).
                if (!array_intersect(Batch::idsOf($studentId), $batches)) {
                    return 'This test is set for other batches.';
                }
            }
        }

        $max = (int)($pattern['max_attempts'] ?? 0);
        if ($max > 0 && $studentId !== null) {
            $taken = (int)Db::value(
                'SELECT COUNT(*) FROM quiz_attempts WHERE pattern_id = ? AND student_id = ?',
                [(int)$pattern['id'], $studentId]
            );
            if ($taken >= $max) {
                return 'You have already taken this test'
                    . ($max === 1 ? '.' : ' ' . $max . ' times, which is the limit.');
            }
        } elseif ($max > 0) {
            $key = self::phoneKey($phone);
            if (strlen($key) < 10) {
                return 'This test can be taken ' . ($max === 1 ? 'once' : $max . ' times')
                    . ' by each student, counted by phone number. Go back and enter your ten-digit phone number.';
            }
            $taken = (int)Db::value(
                "SELECT COUNT(*) FROM quiz_attempts
                  WHERE pattern_id = ?
                    AND RIGHT(REGEXP_REPLACE(COALESCE(phone, ''), '[^0-9]', ''), 10) = ?",
                [(int)$pattern['id'], $key]
            );
            if ($taken >= $max) {
                return 'You have already taken this test'
                    . ($max === 1 ? '.' : ' ' . $max . ' times, which is the limit.');
            }
        }
        return null;
    }

    /**
     * Tests set for one batch and not yet sat by the student, soonest
     * due first, for the dashboard.
     */
    public static function assignedTo(int $studentId): array
    {
        // Every batch the student is in (migration 042); a test set for two of
        // them is listed once, with the sooner due date.
        $mine = Batch::idsOf($studentId);
        if (!$mine) {
            return [];
        }
        $in = implode(',', array_fill(0, count($mine), '?'));
        return Db::all(
            "SELECT p.*, MIN(pb.due_at) AS due_at
               FROM pattern_batches pb
               JOIN exam_patterns p ON p.id = pb.pattern_id AND p.is_active = 1
              WHERE pb.batch_id IN ($in)
                AND (p.closes_at IS NULL OR p.closes_at > NOW())
                AND NOT EXISTS (SELECT 1 FROM quiz_attempts a
                                 WHERE a.pattern_id = p.id AND a.student_id = ? AND a.status <> 'in_progress')
              GROUP BY p.id
              ORDER BY MIN(pb.due_at) IS NULL, MIN(pb.due_at), p.name",
            array_merge($mine, [$studentId])
        );
    }

    /** One line about the schedule for the list of tests, or null when there is none. */
    public static function scheduleLabel(array $pattern): ?string
    {
        $bits = [];
        if (!empty($pattern['opens_at']) && time() < strtotime((string)$pattern['opens_at'])) {
            $bits[] = 'Opens ' . fmt_datetime($pattern['opens_at']);
        }
        if (!empty($pattern['closes_at'])) {
            $bits[] = (time() >= strtotime((string)$pattern['closes_at']) ? 'Closed ' : 'Closes ')
                . fmt_datetime($pattern['closes_at']);
        }
        $max = (int)($pattern['max_attempts'] ?? 0);
        if ($max > 0) {
            $bits[] = $max === 1 ? 'One attempt' : $max . ' attempts';
        }
        return $bits ? implode(' · ', $bits) : null;
    }
}
