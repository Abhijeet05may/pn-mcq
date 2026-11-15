<?php

/**
 * What kind of institute this copy is for, and the presets that set a
 * new copy up for it (super/setup.php).
 *
 * A preset is a starting list of subjects and courses, nothing more:
 * applying one adds what is missing, switches off what was not ticked,
 * and deletes only a course or pattern nobody has used. Everything it
 * makes can be changed afterwards on Courses, Subjects and Marking.
 *
 * Settings: site_type, site_city, site_about, site_setup_at. A copy that
 * has never run the wizard is a JEE/NEET copy (what the app was built
 * as), so the live site reads exactly as before.
 *
 * Exam facts in COURSES (question counts, marking) are printed to
 * students as a practice pattern's marking: keep them true, and check
 * them when an exam body changes its paper.
 */

declare(strict_types=1);

final class SiteProfile
{
    public const DEFAULT_TYPE = 'jee_neet';

    /**
     * The kinds of institute. 'subjects' and 'courses' are what the
     * wizard ticks first; 'practice' marks a typed-in course.
     */
    public const TYPES = [
        'jee_neet' => [
            'label' => 'JEE / NEET coaching',
            'hint'  => 'Engineering and medical entrance: JEE Mains, JEE Advanced, NEET, BITSAT.',
            'subjects' => ['Physics', 'Chemistry', 'Mathematics', 'Biology'],
            'courses'  => ['IIT-JEE Mains', 'IIT-JEE Advanced', 'NEET', 'BITSAT'],
            'practice' => [4, -1, 25, 30],
        ],
        'school' => [
            'label' => 'School or tuition',
            'hint'  => 'Classes 6 to 12, chapter by chapter.',
            'subjects' => ['Mathematics', 'Science', 'English', 'Social Science', 'Physics', 'Chemistry', 'Biology'],
            'courses'  => ['Class 6', 'Class 7', 'Class 8', 'Class 9', 'Class 10', 'Class 11', 'Class 12'],
            'practice' => [1, 0, 20, 30],
        ],
        'govt' => [
            'label' => 'Government exams',
            'hint'  => 'SSC, banking and railway recruitment exams.',
            'subjects' => ['Quantitative Aptitude', 'Reasoning', 'English', 'General Awareness'],
            'courses'  => ['SSC CGL', 'SSC CHSL', 'IBPS PO', 'RRB NTPC'],
            'practice' => [2, -0.5, 25, 15],
        ],
        'single' => [
            'label' => 'One subject',
            'hint'  => 'A teacher of one subject, for any exams or classes. Type the subject below.',
            'subjects' => [],
            'courses'  => [],
            'practice' => [4, -1, 25, 30],
        ],
        'custom' => [
            'label' => 'Something else',
            'hint'  => 'Start empty and type your own subjects and courses.',
            'subjects' => [],
            'courses'  => [],
            'practice' => [4, -1, 25, 30],
        ],
    ];

    /**
     * Every course a preset knows: short name, badge, colour, group, the
     * subjects it teaches, and its practice marking [correct, wrong,
     * questions, minutes] at the exam's own pace. Null practice: the
     * course shares the general practice pattern (the JEE/NEET four,
     * which the app always marked that way).
     */
    public const COURSES = [
        'IIT-JEE Mains'    => ['JEE Mains', 'JM', 'blue', 'Engineering', ['Physics', 'Chemistry', 'Mathematics'], null],
        'IIT-JEE Advanced' => ['JEE Advanced', 'JA', 'purple', 'Engineering', ['Physics', 'Chemistry', 'Mathematics'], null],
        'NEET'             => ['NEET', 'NE', 'green', 'Medical', ['Physics', 'Chemistry', 'Biology'], null],
        'BITSAT'           => ['BITSAT', 'BI', 'orange', 'Engineering', ['Physics', 'Chemistry', 'Mathematics'], null],

        'Class 6'  => ['Class 6', 'C6', 'green', 'Middle school', ['Mathematics', 'Science', 'English', 'Social Science'], [1, 0, 20, 30]],
        'Class 7'  => ['Class 7', 'C7', 'blue', 'Middle school', ['Mathematics', 'Science', 'English', 'Social Science'], [1, 0, 20, 30]],
        'Class 8'  => ['Class 8', 'C8', 'purple', 'Middle school', ['Mathematics', 'Science', 'English', 'Social Science'], [1, 0, 20, 30]],
        'Class 9'  => ['Class 9', 'C9', 'orange', 'Secondary', ['Mathematics', 'Science', 'English', 'Social Science'], [1, 0, 20, 30]],
        'Class 10' => ['Class 10', 'C10', 'rose', 'Secondary', ['Mathematics', 'Science', 'English', 'Social Science'], [1, 0, 20, 30]],
        'Class 11' => ['Class 11', 'C11', 'indigo', 'Senior secondary', ['Physics', 'Chemistry', 'Mathematics', 'Biology', 'English'], [1, 0, 20, 30]],
        'Class 12' => ['Class 12', 'C12', 'gold', 'Senior secondary', ['Physics', 'Chemistry', 'Mathematics', 'Biology', 'English'], [1, 0, 20, 30]],

        // Tier 1 / prelims / CBT 1: 100 questions each. SSC: 60 min,
        // +2 −0.5. IBPS PO prelims: 60 min, +1 −0.25. RRB NTPC CBT 1:
        // 90 min, +1 −1/3. Practice keeps each exam's pace for 25.
        'SSC CGL'  => ['SSC CGL', 'CGL', 'blue', 'SSC', ['Quantitative Aptitude', 'Reasoning', 'English', 'General Awareness'], [2, -0.5, 25, 15]],
        'SSC CHSL' => ['SSC CHSL', 'CH', 'green', 'SSC', ['Quantitative Aptitude', 'Reasoning', 'English', 'General Awareness'], [2, -0.5, 25, 15]],
        'IBPS PO'  => ['IBPS PO', 'PO', 'purple', 'Banking', ['Quantitative Aptitude', 'Reasoning', 'English'], [1, -0.25, 25, 15]],
        'RRB NTPC' => ['RRB NTPC', 'RRB', 'orange', 'Railways', ['Quantitative Aptitude', 'Reasoning', 'General Awareness'], [1, -0.33, 25, 23]],
    ];

    /** Colours handed to typed-in courses in turn. */
    private const CYCLE = ['blue', 'green', 'purple', 'orange', 'rose', 'indigo', 'gold'];

    /** The patterns migration 001 seeds, which a client of another kind should not be shown. */
    private const SEED_PRACTICE = 'practice_25';
    private const SEED_MOCK = 'jee_adv_p2';

    public static function type(): string
    {
        $t = (string)get_setting('site_type');
        return isset(self::TYPES[$t]) ? $t : self::DEFAULT_TYPE;
    }

    public static function label(?string $type = null): string
    {
        return self::TYPES[$type ?? self::type()]['label'];
    }

    /** True once the wizard has been applied on this copy. */
    public static function isSetUp(): bool
    {
        return (string)get_setting('site_setup_at') !== '';
    }

    /** A fresh install asks for the wizard; a copy older than the installer never nags. */
    public static function needsSetup(): bool
    {
        return !self::isSetUp() && (string)get_setting('installed_at') !== '';
    }

    /**
     * Which words the public pages use. 'original' is includes/home_content.php
     * as written for the institute the app was built for (its exams, its
     * subject, its city); 'generic' is includes/home_content_generic.php,
     * worded from this copy's own subjects, courses and settings, with the
     * exam-pattern pages left out. A copy made by the installer is generic;
     * one older than the installer keeps its original pages. The setting
     * public_content overrides either.
     */
    public static function publicContent(): string
    {
        $set = (string)get_setting('public_content');
        if ($set === 'original' || $set === 'generic') {
            return $set;
        }
        return (string)get_setting('installed_at') !== '' ? 'generic' : 'original';
    }

    public static function city(): string
    {
        return trim((string)get_setting('site_city'));
    }

    /**
     * One line on what the institute teaches, for AI prompts and the
     * public pages. The saved line, else one built from the subjects and
     * courses in use, so it is never more than the site holds.
     */
    public static function about(): string
    {
        $saved = trim((string)get_setting('site_about'));
        return $saved !== '' ? $saved : self::describe();
    }

    /** "Physics for JEE Mains, JEE Advanced, NEET and BITSAT", from the database. */
    public static function describe(): string
    {
        $subjects = array_column(Db::all(
            'SELECT DISTINCT s.name, s.sort_order FROM subjects s JOIN chapters c ON c.subject_id = s.id
              WHERE s.is_active = 1 ORDER BY s.sort_order, s.name'
        ), 'name');
        if (!$subjects) {
            $subjects = array_values(Subject::options());
        }
        $courses = array_column(Course::all(true), 'short_name');
        $s = self::listWords(array_slice($subjects, 0, 4)) ?: 'Online tests';
        return $courses ? $s . ' for ' . self::listWords(array_slice($courses, 0, 5)) : $s;
    }

    /** "a, b and c". */
    public static function listWords(array $words): string
    {
        $words = array_values(array_filter(array_map('strval', $words), static fn($w) => $w !== ''));
        if (count($words) <= 1) {
            return $words[0] ?? '';
        }
        $last = array_pop($words);
        return implode(', ', $words) . ' and ' . $last;
    }

    /**
     * What the wizard ticks first for a type. The type already applied
     * starts from what the copy has now; another type from its preset.
     *
     * @return array{subjects:list<string>,courses:list<string>}
     */
    public static function defaults(string $type): array
    {
        if (!isset(self::TYPES[$type])) {
            $type = self::DEFAULT_TYPE;
        }
        if (self::isSetUp() && $type === self::type()) {
            return [
                'subjects' => array_values(Subject::options()),
                'courses'  => Course::names(true),
            ];
        }
        $subjects = self::TYPES[$type]['subjects'];
        // A JEE/NEET copy that has only ever had Physics keeps to it.
        if ($type === 'jee_neet' && !self::isSetUp()) {
            $have = array_values(Subject::options());
            $subjects = $have ?: $subjects;
        }
        return ['subjects' => $subjects, 'courses' => self::TYPES[$type]['courses']];
    }

    /**
     * Subjects and courses the page lists as boxes for a type: its own,
     * every one the copy already has, and (courses) the other presets'.
     *
     * @return array{subjects:list<string>,courses:list<string>,more:list<string>}
     */
    public static function choices(string $type): array
    {
        $own = self::TYPES[$type] ?? self::TYPES[self::DEFAULT_TYPE];
        $subjects = self::unique(array_merge($own['subjects'], array_column(Subject::all(), 'name')));
        $courses = self::unique(array_merge($own['courses'], Course::names()));
        $more = array_values(array_filter(array_keys(self::COURSES), static fn($c) => !self::inList($c, $courses)));
        return ['subjects' => $subjects, 'courses' => $courses, 'more' => $more];
    }

    /**
     * Checks the wizard's form and works out what applying it would do.
     * Changes nothing. Throws InvalidArgumentException with words for the
     * page.
     *
     * @return array{input:array,steps:list<array>,lines:list<string>}
     */
    public static function plan(array $in): array
    {
        $type = (string)($in['type'] ?? '');
        if (!isset(self::TYPES[$type])) {
            throw new InvalidArgumentException('Choose what kind of institute this is.');
        }
        $subjects = self::unique(array_merge((array)($in['subjects'] ?? []), self::lines((string)($in['subjects_extra'] ?? ''))));
        $courses = self::unique(array_merge((array)($in['courses'] ?? []), self::lines((string)($in['courses_extra'] ?? ''))));
        if (!$subjects) {
            throw new InvalidArgumentException('Tick or type at least one subject.');
        }
        if (!$courses) {
            throw new InvalidArgumentException('Tick or type at least one course.');
        }
        foreach ($subjects as $s) {
            if (mb_strlen($s) > 80) {
                throw new InvalidArgumentException('A subject name can be up to 80 characters: "' . mb_substr($s, 0, 40) . '…".');
            }
        }
        foreach ($courses as $c) {
            if (mb_strlen($c) > 60 || preg_match('/[<>"\\\\]/', $c)) {
                throw new InvalidArgumentException('A course name can be up to 60 characters, without < > " or \\: "' . mb_substr($c, 0, 40) . '".');
            }
        }

        $name = self::squash((string)($in['institute_name'] ?? ''));
        $short = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($in['brand_short'] ?? '')));
        $city = self::squash((string)($in['city'] ?? ''));
        $about = self::squash((string)($in['about'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Give the institute\'s name, up to 120 characters.');
        }
        if (mb_strlen($city) > 60 || mb_strlen($about) > 160) {
            throw new InvalidArgumentException('The city can be up to 60 characters and the line about the institute up to 160.');
        }
        $short = substr($short !== '' ? $short : Course::makeBadge($name), 0, 3);

        $input = ['type' => $type, 'subjects' => $subjects, 'courses' => $courses,
            'institute_name' => $name, 'brand_short' => $short, 'city' => $city, 'about' => $about];

        $steps = [];
        $lines = [];

        // Subjects. The first subject (id 1) is where a chapter lands when
        // none is given and cannot be switched off; when it is the
        // migration's empty "Physics" and Physics is not wanted, it is
        // renamed to the first new subject instead.
        $have = Subject::all();
        $haveNames = array_column($have, 'name');
        $new = array_values(array_filter($subjects, static fn($s) => !self::inList($s, $haveNames)));
        $first = null;
        foreach ($have as $s) {
            if ((int)$s['id'] === Subject::DEFAULT_ID) {
                $first = $s;
            }
        }
        if ($first && !self::inList((string)$first['name'], $subjects) && (int)$first['chapter_count'] === 0 && $new) {
            $to = array_shift($new);
            $steps[] = ['subject_rename', Subject::DEFAULT_ID, $to];
            $lines[] = 'Rename the subject "' . $first['name'] . '" to "' . $to . '" (it has no chapters).';
        }
        foreach ($new as $s) {
            $steps[] = ['subject_add', $s];
            $lines[] = 'Add the subject "' . $s . '".';
        }
        foreach ($have as $s) {
            $on = (int)$s['is_active'] === 1;
            $wanted = self::inList((string)$s['name'], $subjects);
            if ($wanted && !$on) {
                $steps[] = ['subject_on', (int)$s['id']];
                $lines[] = 'Switch the subject "' . $s['name'] . '" back on.';
            } elseif (!$wanted && $on && (int)$s['id'] !== Subject::DEFAULT_ID) {
                $steps[] = ['subject_off', (int)$s['id']];
                $lines[] = 'Switch off the subject "' . $s['name'] . '"' . ((int)$s['chapter_count'] > 0 ? ' (its ' . (int)$s['chapter_count'] . ' chapters are kept)' : '') . '.';
            }
        }

        // Courses.
        $cycle = 0;
        foreach ($courses as $i => $c) {
            $row = Course::find($c) ?? self::findLoose($c);
            if ($row) {
                if ((int)$row['is_active'] !== 1) {
                    $steps[] = ['course_on', (int)$row['id']];
                    $lines[] = 'Show the course "' . $row['name'] . '" to students again.';
                }
                continue;
            }
            $preset = self::presetFor($c);
            $colour = $preset[2] ?? self::CYCLE[$cycle++ % count(self::CYCLE)];
            $practice = $preset ? $preset[5] : self::TYPES[$type]['practice'];
            $steps[] = ['course_add', $preset ? self::presetName($c) : $c, $preset, $colour, $practice, $i + 1];
            $lines[] = 'Add the course "' . ($preset ? self::presetName($c) : $c) . '"'
                . ($practice ? ', with its own practice marking (+' . self::num($practice[0]) . ', ' . self::num($practice[1]) . ')' : '') . '.';
        }
        foreach (Course::all() as $row) {
            if (self::inList((string)$row['name'], $courses)) {
                continue;
            }
            // Its own practice pattern, if no paper was ever sat on it, goes with it.
            $spare = self::sparePractice((string)$row['name']);
            $used = array_sum(Course::usage((string)$row['name'])) - count($spare);
            if ($used > 0) {
                if ((int)$row['is_active'] === 1) {
                    $steps[] = ['course_off', (int)$row['id']];
                    $lines[] = 'Switch off the course "' . $row['name'] . '" (it is in use, so it is kept for staff and old results).';
                }
            } else {
                $steps[] = ['course_delete', (int)$row['id'], $spare];
                $lines[] = 'Remove the course "' . $row['name'] . '" (nothing uses it' . ($spare ? ', and its unused practice pattern goes too' : '') . ').';
            }
        }

        // The seeded patterns: the general practice pattern's one section
        // is called "Physics", and the JEE Advanced mock has no course, so
        // it is offered under every course.
        $seed = Db::one("SELECT p.id, s.id AS section_id, s.name FROM exam_patterns p JOIN exam_sections s ON s.pattern_id = p.id
                          WHERE p.code = ? ORDER BY s.sort_order, s.section_no LIMIT 1", [self::SEED_PRACTICE]);
        if ($seed && $seed['name'] === 'Physics' && !self::inList('Physics', $subjects)) {
            $steps[] = ['section_rename', (int)$seed['section_id'], 'Questions'];
            $lines[] = 'Rename the general practice pattern\'s section "Physics" to "Questions".';
        }
        $mock = Db::one('SELECT id, name, category, is_active FROM exam_patterns WHERE code = ?', [self::SEED_MOCK]);
        if ($mock && (int)$mock['is_active'] === 1 && ($mock['category'] === null || $mock['category'] === '')
            && !self::inList('IIT-JEE Advanced', $courses)) {
            $steps[] = ['pattern_off', (int)$mock['id']];
            $lines[] = 'Switch off the sample mock paper "' . $mock['name'] . '" (it is a JEE Advanced paper).';
        }

        $lines[] = 'Save the institute\'s name "' . $name . '", short name ' . $short
            . ($city !== '' ? ', city ' . $city : '') . ' and kind: ' . self::label($type) . '.';

        return ['input' => $input, 'steps' => $steps, 'lines' => $lines];
    }

    /**
     * Applies the wizard's form. Safe to run again: each step looks at
     * the database as it is now.
     *
     * @return list<string> what was done, for the page
     */
    public static function apply(array $in): array
    {
        $plan = self::plan($in);
        $input = $plan['input'];

        foreach ($plan['steps'] as $step) {
            switch ($step[0]) {
                case 'subject_rename':
                    Db::update('subjects', ['name' => $step[2]], 'id = ?', [$step[1]]);
                    break;
                case 'subject_add':
                    Subject::idForName($step[1]);
                    break;
                case 'subject_on':
                    Db::update('subjects', ['is_active' => 1], 'id = ?', [$step[1]]);
                    break;
                case 'subject_off':
                    Db::update('subjects', ['is_active' => 0], 'id = ?', [$step[1]]);
                    break;
                case 'course_on':
                case 'course_off':
                    Db::update('courses', ['is_active' => $step[0] === 'course_on' ? 1 : 0], 'id = ?', [$step[1]]);
                    Course::forget();
                    break;
                case 'course_delete':
                    foreach ($step[2] as $pid) {
                        Db::run('DELETE FROM exam_patterns WHERE id = ?', [$pid]);
                    }
                    Course::delete($step[1]);
                    break;
                case 'course_add':
                    self::addCourse($step[1], $step[2], $step[3], $step[4], (int)$step[5], $input['subjects']);
                    break;
                case 'section_rename':
                    Db::update('exam_sections', ['name' => $step[2]], 'id = ?', [$step[1]]);
                    break;
                case 'pattern_off':
                    Db::update('exam_patterns', ['is_active' => 0], 'id = ?', [$step[1]]);
                    break;
            }
        }

        set_setting('institute_name', $input['institute_name']);
        set_setting('brand_short', $input['brand_short']);
        set_setting('site_city', $input['city']);
        set_setting('site_about', $input['about']);
        set_setting('site_type', $input['type']);
        set_setting('site_setup_at', date('Y-m-d H:i:s'));
        Course::forget();

        return $plan['lines'];
    }

    /** A new course, its subjects, and its own practice pattern when it has marking. */
    private static function addCourse(string $name, ?array $preset, string $colour, ?array $practice, int $order, array $ticked): void
    {
        $want = $preset ? array_values(array_filter($preset[4], static fn($s) => self::inList($s, $ticked))) : [];
        if (!$want) {
            $want = $ticked;
        }
        $ids = [];
        foreach ($want as $s) {
            $id = Db::value('SELECT id FROM subjects WHERE name = ?', [$s]);
            if ($id) {
                $ids[] = (int)$id;
            }
        }
        Course::save([
            'name' => $name, 'short_name' => $preset[0] ?? '', 'badge' => $preset[1] ?? '',
            'colour' => $colour, 'group_label' => $preset[3] ?? '', 'sort_order' => $order,
            'is_active' => 1, 'subject_ids' => $ids,
        ]);
        if ($practice) {
            self::addPractice($name, $practice);
        }
    }

    /** @return list<int> practice patterns filed under a course that no paper, group test included, was ever sat on */
    private static function sparePractice(string $course): array
    {
        return array_map('intval', array_column(Db::all(
            "SELECT p.id FROM exam_patterns p
              WHERE p.mode = 'practice' AND p.category = ?
                AND NOT EXISTS (SELECT 1 FROM quiz_attempts a WHERE a.pattern_id = p.id)
                AND NOT EXISTS (SELECT 1 FROM group_tests g WHERE g.pattern_id = p.id)",
            [$course]
        ), 'id'));
    }

    /** A practice pattern filed under the course, unless one is already there. */
    private static function addPractice(string $course, array $practice): void
    {
        if (Db::value("SELECT id FROM exam_patterns WHERE mode = 'practice' AND category = ?", [$course])) {
            return;
        }
        [$correct, $wrong, $count, $minutes] = $practice;
        $base = 'pr_' . trim((string)preg_replace('/[^a-z0-9]+/', '_', strtolower($course)), '_');
        $code = substr($base, 0, 34);
        for ($n = 2; Db::value('SELECT id FROM exam_patterns WHERE code = ?', [$code]); $n++) {
            $code = substr($base, 0, 34) . '_' . $n;
        }
        $short = Course::label($course);
        $id = Db::insert('exam_patterns', [
            'name' => $short . ' practice', 'code' => $code, 'mode' => 'practice', 'category' => $course,
            'duration_min' => (int)$minutes,
            'description' => $count . ' questions from the chapters chosen, +' . self::num($correct) . ' and ' . self::num($wrong) . '.',
            'is_active' => 1,
        ]);
        Db::insert('exam_sections', [
            'pattern_id' => $id, 'section_no' => 1, 'name' => 'Questions', 'question_type' => 'single',
            'question_count' => (int)$count, 'marks_correct' => $correct, 'marks_wrong' => $wrong,
            'marks_unattempted' => 0, 'sort_order' => 1,
        ]);
    }

    /** The preset row for a name, matched without regard to case or spacing. */
    private static function presetFor(string $name): ?array
    {
        $key = self::presetName($name);
        return self::COURSES[$key] ?? null;
    }

    private static function presetName(string $name): string
    {
        foreach (array_keys(self::COURSES) as $k) {
            if (self::same($k, $name)) {
                return $k;
            }
        }
        return $name;
    }

    /** A course already here under a name that differs only in case or spacing. */
    private static function findLoose(string $name): ?array
    {
        foreach (Course::all() as $c) {
            if (self::same((string)$c['name'], $name)) {
                return $c;
            }
        }
        return null;
    }

    private static function same(string $a, string $b): bool
    {
        return mb_strtolower(self::squash($a)) === mb_strtolower(self::squash($b));
    }

    private static function inList(string $name, array $list): bool
    {
        foreach ($list as $x) {
            if (self::same((string)$x, $name)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> trimmed, empty ones dropped, first spelling kept */
    private static function unique(array $names): array
    {
        $out = [];
        foreach ($names as $n) {
            $n = self::squash((string)$n);
            if ($n !== '' && !self::inList($n, $out)) {
                $out[] = $n;
            }
        }
        return $out;
    }

    /** One name per line (commas too). */
    private static function lines(string $text): array
    {
        return preg_split('/[\r\n,]+/', $text) ?: [];
    }

    private static function squash(string $s): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $s));
    }

    /** 2, -0.5, -0.33 as written. */
    private static function num(float|int $n): string
    {
        return rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.');
    }
}
