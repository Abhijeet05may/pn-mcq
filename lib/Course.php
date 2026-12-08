<?php

/**
 * Courses: the exams and classes this copy teaches (JEE Mains, NEET,
 * Class 10, SSC CGL...), kept on admin/courses.php by the admin and the
 * super admin (the super admin may lock it for admins: Control access).
 * The only reader and writer of `courses` and `course_subjects`.
 *
 * A course's name is the value stored in every "category" column
 * (CATEGORY_TABLES), as it was when the list was the CATEGORIES constant,
 * so a paper, a chapter or a question still says which course it is in
 * without a join. Changing a name therefore goes through rename(), which
 * moves every one of those columns in one transaction.
 *
 * Staff pickers list every course (an inactive one marked); students see
 * active courses only. A course in use is switched off, never deleted.
 */

declare(strict_types=1);

final class Course
{
    /** Colour keys: the --s-x-<key> tokens. Shown to the super admin by name. */
    public const COLOURS = [
        'green' => 'Green', 'blue' => 'Blue', 'purple' => 'Purple', 'orange' => 'Orange',
        'rose' => 'Rose', 'indigo' => 'Indigo', 'gold' => 'Gold', 'grey' => 'Grey',
    ];

    /** Every column holding a course name. A new one is added here, or rename() leaves it behind. */
    public const CATEGORY_TABLES = [
        'chapters', 'questions', 'questions_trash', 'passages', 'exam_patterns',
        'quiz_attempts', 'group_tests', 'ai_gen_questions', 'import_batches',
        'batches', 'calendar_events',
    ];

    /** Tables whose category column came later than this class: skipped until their migration has run. */
    private const LATER = ['batches' => '042', 'calendar_events' => '073'];

    /** What the app knew before migration 032, so a copy updated but not yet migrated still runs. */
    private const LEGACY = [
        ['NEET', 'NEET', 'NE', 'green', 'Medical'],
        ['IIT-JEE Mains', 'JEE Mains', 'JM', 'blue', 'Engineering'],
        ['IIT-JEE Advanced', 'JEE Advanced', 'JA', 'purple', 'Engineering'],
        ['BITSAT', 'BITSAT', 'BI', 'orange', 'Engineering'],
    ];

    private static ?array $all = null;

    /** @return list<array> every course, in list order */
    public static function all(bool $activeOnly = false): array
    {
        if (self::$all === null) {
            try {
                self::$all = Db::all('SELECT * FROM courses ORDER BY sort_order, name');
            } catch (PDOException $e) {
                self::$all = [];
                foreach (self::LEGACY as $i => [$name, $short, $badge, $colour, $group]) {
                    self::$all[] = ['id' => 0, 'name' => $name, 'short_name' => $short, 'badge' => $badge, 'colour' => $colour,
                        'group_label' => $group, 'description' => null, 'sort_order' => $i + 1, 'is_active' => 1];
                }
            }
        }
        return $activeOnly
            ? array_values(array_filter(self::$all, static fn(array $c): bool => (int)$c['is_active'] === 1))
            : self::$all;
    }

    /** @return list<string> course names: what CATEGORIES used to be */
    public static function names(bool $activeOnly = false): array
    {
        return array_column(self::all($activeOnly), 'name');
    }

    public static function exists(string $name, bool $activeOnly = false): bool
    {
        return in_array($name, self::names($activeOnly), true);
    }

    public static function find(string $name): ?array
    {
        foreach (self::all() as $c) {
            if ($c['name'] === $name) {
                return $c;
            }
        }
        return null;
    }

    public static function byId(int $id): ?array
    {
        foreach (self::all() as $c) {
            if ((int)$c['id'] === $id) {
                return $c;
            }
        }
        return null;
    }

    /** The first course, for a page that needs one picked by default. */
    public static function first(bool $activeOnly = false): string
    {
        return self::names($activeOnly)[0] ?? (self::names()[0] ?? '');
    }

    public static function label(string $name): string
    {
        return (string)(self::find($name)['short_name'] ?? $name);
    }

    public static function badge(string $name): string
    {
        $c = self::find($name);
        return $c ? (string)$c['badge'] : self::makeBadge($name);
    }

    /** The colour key, for class names such as "x-blue". */
    public static function colour(string $name): string
    {
        $key = (string)(self::find($name)['colour'] ?? 'grey');
        return isset(self::COLOURS[$key]) ? $key : 'grey';
    }

    /** "IIT-JEE Mains" for an active course, "Old exam (off)" for one switched off: staff pickers. */
    public static function pickerLabel(array $c): string
    {
        return (string)$c['name'] . ((int)$c['is_active'] === 1 ? '' : ' (off)');
    }

    /** @return list<array> the subjects a course teaches, in its order */
    public static function subjects(int $courseId): array
    {
        try {
            return Db::all(
                'SELECT s.* FROM course_subjects cs JOIN subjects s ON s.id = cs.subject_id
                  WHERE cs.course_id = ? ORDER BY cs.sort_order, s.sort_order, s.name',
                [$courseId]
            );
        } catch (PDOException $e) {
            return [];
        }
    }

    /** @return list<int> the courses that teach a subject (1.97.0, the Subjects page) */
    public static function ofSubject(int $subjectId): array
    {
        try {
            return array_map('intval', array_column(Db::all('SELECT course_id FROM course_subjects WHERE subject_id = ?', [$subjectId]), 'course_id'));
        } catch (PDOException $e) {
            return [];
        }
    }

    /**
     * Which courses teach a subject: adds and removes only this subject's
     * links, so each course keeps its other subjects in their order. A new
     * link goes last in its course.
     */
    public static function setSubjectCourses(int $subjectId, array $courseIds): void
    {
        $want = array_values(array_intersect(
            array_unique(array_filter(array_map('intval', $courseIds))),
            array_map(static fn(array $c): int => (int)$c['id'], self::all())
        ));
        $have = self::ofSubject($subjectId);
        foreach (array_diff($have, $want) as $cid) {
            Db::run('DELETE FROM course_subjects WHERE course_id = ? AND subject_id = ?', [$cid, $subjectId]);
        }
        foreach (array_diff($want, $have) as $cid) {
            self::linkSubject($cid, $subjectId);
        }
    }

    /** Joins a subject to a course, last in its order; false when it already was. */
    public static function linkSubject(int $courseId, int $subjectId): bool
    {
        if ($courseId <= 0 || $subjectId <= 0
            || Db::value('SELECT 1 FROM course_subjects WHERE course_id = ? AND subject_id = ?', [$courseId, $subjectId])) {
            return false;
        }
        Db::insert('course_subjects', ['course_id' => $courseId, 'subject_id' => $subjectId,
            'sort_order' => (int)Db::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM course_subjects WHERE course_id = ?', [$courseId])]);
        return true;
    }

    /** @return array<string,int> where a course's name is in use, by table */
    public static function usage(string $name): array
    {
        $out = [];
        foreach (self::tables() as $t) {
            $out[$t] = (int)Db::value("SELECT COUNT(*) FROM `$t` WHERE category = ?", [$name]);
        }
        return $out;
    }

    /** CATEGORY_TABLES that have their column on this database (see LATER). */
    private static function tables(): array
    {
        $out = [];
        foreach (self::CATEGORY_TABLES as $t) {
            if (isset(self::LATER[$t]) && !Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'category'", [$t])) {
                continue;
            }
            $out[] = $t;
        }
        return $out;
    }

    /**
     * Adds a course ($id 0) or changes one. Returns its id. Throws
     * InvalidArgumentException with words for the page on a bad value.
     *
     * @param array{name?:string,short_name?:string,badge?:string,colour?:string,group_label?:string,
     *              description?:string,sort_order?:int|string,is_active?:int|string|bool,subject_ids?:array} $in
     */
    public static function save(array $in, int $id = 0): int
    {
        $old = $id > 0 ? Db::one('SELECT * FROM courses WHERE id = ?', [$id]) : null;
        if ($id > 0 && !$old) {
            throw new InvalidArgumentException('That course no longer exists.');
        }

        $name = self::squash((string)($in['name'] ?? ''));
        $short = self::squash((string)($in['short_name'] ?? ''));
        $badge = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($in['badge'] ?? '')));
        $colour = (string)($in['colour'] ?? 'grey');
        $group = self::squash((string)($in['group_label'] ?? ''));
        $desc = self::squash((string)($in['description'] ?? ''));

        if ($name === '' || mb_strlen($name) > 60) {
            throw new InvalidArgumentException('Give the course a name of up to 60 characters.');
        }
        if (preg_match('/[<>"\\\\]/', $name)) {
            throw new InvalidArgumentException('A course name cannot contain < > " or \\.');
        }
        $short = $short !== '' ? $short : mb_substr($name, 0, 30);
        if (mb_strlen($short) > 30) {
            throw new InvalidArgumentException('The short name can be up to 30 characters.');
        }
        $badge = $badge !== '' ? substr($badge, 0, 3) : self::makeBadge($name);
        if (!isset(self::COLOURS[$colour])) {
            $colour = 'grey';
        }
        if (mb_strlen($group) > 60 || mb_strlen($desc) > 255) {
            throw new InvalidArgumentException('The group can be up to 60 characters and the description up to 255.');
        }
        $clash = Db::value('SELECT id FROM courses WHERE name = ? AND id <> ?', [$name, $id]);
        if ($clash) {
            throw new InvalidArgumentException('There is already a course called "' . $name . '".');
        }

        $row = [
            'name' => $name, 'short_name' => $short, 'badge' => $badge, 'colour' => $colour,
            'group_label' => $group !== '' ? $group : null, 'description' => $desc !== '' ? $desc : null,
            'sort_order' => (int)($in['sort_order'] ?? 0),
            'is_active' => !empty($in['is_active']) ? 1 : 0,
        ];
        $subjects = array_values(array_unique(array_map('intval', (array)($in['subject_ids'] ?? []))));

        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            if ($old) {
                if ($old['name'] !== $name) {
                    self::moveName((string)$old['name'], $name);
                }
                Db::update('courses', $row, 'id = ?', [$id]);
            } else {
                $id = Db::insert('courses', $row);
            }
            Db::run('DELETE FROM course_subjects WHERE course_id = ?', [$id]);
            $known = $subjects ? array_map('intval', array_column(
                Db::all('SELECT id FROM subjects WHERE id IN (' . implode(',', array_fill(0, count($subjects), '?')) . ')', $subjects), 'id')) : [];
            foreach ($subjects as $i => $sid) {
                if (in_array($sid, $known, true)) {
                    Db::insert('course_subjects', ['course_id' => $id, 'subject_id' => $sid, 'sort_order' => $i + 1]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            self::forget();
            throw $e;
        }

        if ($old && $old['name'] !== $name) {
            self::renameInBanks((string)$old['name'], $name);
        }
        self::forget();
        return $id;
    }

    /** Deletes a course used nowhere; one in use must be switched off instead. */
    public static function delete(int $id): void
    {
        $c = Db::one('SELECT * FROM courses WHERE id = ?', [$id]);
        if (!$c) {
            return;
        }
        if (array_sum(self::usage((string)$c['name'])) > 0) {
            throw new InvalidArgumentException('"' . $c['name'] . '" has chapters, questions, papers or results, so it cannot be deleted. Switch it off instead: students stop seeing it and nothing is lost.');
        }
        Db::run('DELETE FROM courses WHERE id = ?', [$id]);
        self::forget();
        ExamBank::save(ExamBank::map());
    }

    public static function forget(): void
    {
        self::$all = null;
    }

    /** "JM" from "IIT-JEE Mains": first letters of the words, else the first two letters. */
    public static function makeBadge(string $name): string
    {
        $words = preg_split('/[^A-Za-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) >= 2) {
            $last = end($words);
            return strtoupper(substr($words[0], 0, 1) . substr($last, 0, 1));
        }
        $letters = preg_replace('/[^A-Za-z0-9]/', '', $name);
        return $letters !== '' ? strtoupper(substr($letters, 0, 2)) : 'C';
    }

    /** Every category column from the old name to the new; inside save()'s transaction. */
    private static function moveName(string $from, string $to): void
    {
        foreach (self::tables() as $t) {
            Db::run("UPDATE `$t` SET category = ? WHERE category = ?", [$to, $from]);
        }
        // The exam a student prepares for (migration 029) names a course too.
        Db::run('UPDATE students SET course = ? WHERE course = ?', [$to, $from]);
    }

    /** The shared-bank setting names courses too. */
    private static function renameInBanks(string $from, string $to): void
    {
        $raw = get_setting('exam_banks');
        $map = $raw === null ? ExamBank::DEFAULT : (json_decode($raw, true) ?: []);
        $out = [];
        foreach ((array)$map as $exam => $others) {
            $exam = $exam === $from ? $to : (string)$exam;
            $out[$exam] = array_map(static fn($o) => $o === $from ? $to : $o, (array)$others);
        }
        self::forget();
        ExamBank::save($out);
    }

    private static function squash(string $s): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $s));
    }
}
