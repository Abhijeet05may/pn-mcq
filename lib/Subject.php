<?php

/**
 * Subjects: Physics, and whatever else the institute teaches.
 *
 * A chapter belongs to one subject, and a question to its chapter's subject.
 * A section of a paper may be tied to one, so a three-subject paper draws each
 * section from the right chapters. The admin keeps the list on
 * admin/subjects.php (since 1.13.0); everyone else chooses from it. The only
 * writer of `subjects`; which courses teach a subject is Course's
 * (`course_subjects`).
 */

declare(strict_types=1);

final class Subject
{
    /** Physics, from the migration. The subject everything belonged to before there were subjects. */
    public const DEFAULT_ID = 1;

    /** Offered as one-press buttons on the Subjects page (1.97.0); any other name may still be typed. */
    public const SUGGESTED = ['Physics', 'Chemistry', 'Biology', 'Mathematics', 'English', 'Science', 'Social Science',
        'Botany', 'Zoology', 'Reasoning', 'Quantitative Aptitude', 'General Awareness'];

    private static ?int $activeCount = null;

    /** @return array<int,array> every subject, with how many chapters and bank questions it holds */
    public static function all(): array
    {
        return Db::all(
            'SELECT s.*, COUNT(c.id) AS chapter_count,
                    (SELECT COUNT(*) FROM questions q JOIN chapters c2 ON c2.id = q.chapter_id
                      WHERE c2.subject_id = s.id AND ' . Question::bankSql('q') . ') AS question_count
               FROM subjects s
               LEFT JOIN chapters c ON c.subject_id = s.id
              GROUP BY s.id
              ORDER BY s.sort_order, s.name'
        );
    }

    /** @return array<int,string> id => name, for a select; switched-off subjects left out */
    public static function options(): array
    {
        $out = [];
        foreach (Db::all('SELECT id, name FROM subjects WHERE is_active = 1 ORDER BY sort_order, name') as $row) {
            $out[(int)$row['id']] = $row['name'];
        }
        return $out;
    }

    /**
     * id => name of the subjects a batch's course teaches (2.10.5: a JEE
     * batch is not offered Biology). Every active subject when the batch has
     * no course, or its course names none, so nothing is ever hidden that
     * the course has not said.
     *
     * @param array|int $batch a batches row (with category) or its id
     */
    public static function forBatch(array|int $batch): array
    {
        $all = self::options();
        $cat = is_array($batch) ? (string)($batch['category'] ?? '') : (string)(Db::value('SELECT category FROM batches WHERE id = ?', [$batch]) ?: '');
        $course = $cat !== '' ? Course::find($cat) : null;
        if (!$course) {
            return $all;
        }
        $mine = [];
        foreach (Course::subjects((int)$course['id']) as $s) {
            if (isset($all[(int)$s['id']])) {
                $mine[(int)$s['id']] = $all[(int)$s['id']];
            }
        }
        return $mine ?: $all;
    }

    /** More than one subject in use: only then do pages show subjects at all, so a one-subject site looks as it did. */
    public static function many(): bool
    {
        self::$activeCount ??= (int)Db::value('SELECT COUNT(*) FROM subjects WHERE is_active = 1');
        return self::$activeCount > 1;
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM subjects WHERE id = ?', [$id]);
    }

    /**
     * The id for a subject name, creating it if it is new.
     * Used when a chapter arrives from the publishing machine: ids
     * differ between the two databases, names do not.
     */
    public static function idForName(string $name): int
    {
        $name = mb_substr(trim($name), 0, 80);
        if ($name === '') {
            return self::DEFAULT_ID;
        }
        $id = Db::value('SELECT id FROM subjects WHERE name = ?', [$name]);
        if ($id) {
            return (int)$id;
        }
        self::$activeCount = null;
        return Db::insert('subjects', [
            'name'       => $name,
            'sort_order' => (int)Db::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM subjects'),
        ]);
    }

    /**
     * Adds or changes a subject. With 'course_ids' in the input, the courses
     * that teach it are set too (Course::setSubjectCourses), in one go.
     */
    public static function save(array $in, int $id = 0): int
    {
        $name = trim((string)preg_replace('/\s+/u', ' ', (string)($in['name'] ?? '')));
        if ($name === '' || mb_strlen($name) > 80) {
            throw new InvalidArgumentException('Give the subject a name of up to 80 characters.');
        }
        if ($id > 0 && !self::find($id)) {
            throw new InvalidArgumentException('That subject no longer exists.');
        }
        if (Db::value('SELECT id FROM subjects WHERE name = ? AND id <> ?', [$name, $id])) {
            throw new InvalidArgumentException('There is already a subject called "' . $name . '".');
        }
        $row = [
            'name'       => $name,
            'sort_order' => array_key_exists('sort_order', $in) && $in['sort_order'] !== ''
                ? (int)$in['sort_order'] : (int)Db::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM subjects'),
            'is_active'  => !empty($in['is_active']) ? 1 : 0,
        ];
        // Physics is where every chapter went before there were subjects, and where one lands
        // when no subject is given. Switched off, new chapters would file under a subject nobody can pick.
        if ($id === self::DEFAULT_ID && $row['is_active'] === 0) {
            throw new InvalidArgumentException('The first subject cannot be switched off. It is where a chapter goes when no subject is chosen. Rename it instead.');
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            if ($id > 0) {
                Db::update('subjects', $row, 'id = ?', [$id]);
            } else {
                $id = Db::insert('subjects', $row);
            }
            if (array_key_exists('course_ids', $in)) {
                Course::setSubjectCourses($id, (array)$in['course_ids']);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        self::$activeCount = null;
        return $id;
    }

    /** Deletes a subject no chapter uses; one in use is switched off instead. */
    public static function delete(int $id): void
    {
        if ($id === self::DEFAULT_ID) {
            throw new InvalidArgumentException('The first subject cannot be deleted.');
        }
        $chapters = (int)Db::value('SELECT COUNT(*) FROM chapters WHERE subject_id = ?', [$id]);
        if ($chapters > 0) {
            throw new InvalidArgumentException("That subject still holds $chapters chapter" . ($chapters === 1 ? '' : 's') . '. Move them to another subject first, or switch the subject off.');
        }
        Course::setSubjectCourses($id, []);
        Db::run('DELETE FROM subjects WHERE id = ?', [$id]);
        self::$activeCount = null;
    }

    /**
     * Chapters for a picker, each with its subject's name: in subject order,
     * then course, list order and name, so includes/chapter_options.php can
     * put them under their subject. $where is written by the caller, never
     * from input; its values go in $args.
     */
    public static function chapters(string $where = '1=1', array $args = []): array
    {
        return Db::all(
            "SELECT c.id, c.name, c.category, c.subject_id, c.is_visible, s.name AS subject_name
               FROM chapters c LEFT JOIN subjects s ON s.id = c.subject_id
              WHERE $where
              ORDER BY COALESCE(s.sort_order, 9999), s.name, c.category, c.sort_order, c.name",
            $args
        );
    }

    /**
     * What "Set up subjects for your courses" would do (1.97.0): for each
     * active course the site profile knows (SiteProfile::COURSES), the
     * subjects it teaches that the course is not yet joined to, and whether
     * each is new. A subject switched off by the admin is left alone. Changes nothing.
     *
     * @return list<array{course:string,course_id:int,missing:list<array{name:string,new:bool}>}>
     */
    public static function setupPlan(): array
    {
        $byName = [];
        foreach (Db::all('SELECT id, name, is_active FROM subjects') as $s) {
            $byName[mb_strtolower((string)$s['name'])] = $s;
        }
        $plan = [];
        foreach (Course::all(true) as $c) {
            $known = SiteProfile::COURSES[(string)$c['name']] ?? null;
            if ($known === null || (int)$c['id'] <= 0) {
                continue;
            }
            $have = array_map(static fn($s) => mb_strtolower((string)$s['name']), Course::subjects((int)$c['id']));
            $missing = [];
            foreach ($known[4] as $name) {
                $s = $byName[mb_strtolower($name)] ?? null;
                if ($s !== null && (int)$s['is_active'] === 0) {
                    continue;
                }
                if (!in_array(mb_strtolower($name), $have, true)) {
                    $missing[] = ['name' => $s !== null ? (string)$s['name'] : $name, 'new' => $s === null];
                }
            }
            if ($missing) {
                $plan[] = ['course' => (string)$c['name'], 'course_id' => (int)$c['id'], 'missing' => $missing];
            }
        }
        return $plan;
    }

    /** Does what setupPlan() shows: adds the missing subjects and joins them to their courses. Never removes. */
    public static function applySetup(): int
    {
        $added = 0;
        foreach (self::setupPlan() as $row) {
            foreach ($row['missing'] as $m) {
                $added += Course::linkSubject($row['course_id'], self::idForName($m['name'])) ? 1 : 0;
            }
        }
        self::$activeCount = null;
        return $added;
    }
}
