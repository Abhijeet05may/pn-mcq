<?php
/**
 * The demo of the student side (2.12.0, owner's request): a visitor looks
 * round and sits a short test with no sign-up, no code and nothing typed.
 *
 * Nothing about the visitor is written anywhere. The paper and its result
 * live in this browser's session only (rule 9), the test engine runs in demo
 * mode (no saves, nothing kept on the device), and marking is done here from
 * the stored key with Scorer (rules 1 and 2). The one thing kept is a count
 * of demo tests started, for the owner, with nothing to say who.
 *
 * The questions are a fixed set the admin picks once (Settings > Demo), never
 * random questions from the bank, so the demo cannot be run again and again
 * to copy the bank with its solutions.
 */

declare(strict_types=1);

final class StudentDemo
{
    /** How many questions the admin may put in the demo. */
    public const SIZES = [5, 10, 15];
    public const SIZE_MIN = 5;

    /** Two minutes a question, as the staff demo test. */
    public const SECONDS_EACH = 120;

    /** Demo tests one browser may start in an hour: the demo costs the server a little each time. */
    public const PER_HOUR = 6;

    /** Settings: the chosen question ids (JSON), the chapter they came from, and the count of demo tests started. */
    private const SET_IDS     = 'demo_questions';
    private const SET_CHAPTER = 'demo_chapter';
    private const SET_COUNT   = 'demo_tests_started';

    /** The session's own key, apart from the staff demo test's. */
    private const KEY = 'student_demo';

    /** How the demo marks each type: as JEE Main does, more than one correct as JEE Advanced. */
    public const MARKING = [
        'single'    => ['marks_correct' => 4, 'marks_wrong' => -1, 'marks_unattempted' => 0, 'partial_scheme' => 'none'],
        'multiple'  => ['marks_correct' => 4, 'marks_wrong' => -2, 'marks_unattempted' => 0, 'partial_scheme' => 'jee_adv_partial'],
        'numerical' => ['marks_correct' => 4, 'marks_wrong' => 0, 'marks_unattempted' => 0, 'partial_scheme' => 'none'],
    ];

    /**
     * What a visitor sees locked in the demo, with the Control Panel feature
     * each needs (null: always part of the site). key => [title, what it gives, feature].
     * The key is also its icon (student_icon()).
     */
    public const LOCKED = [
        'practice' => ['Practice by chapter', 'Choose any chapter and a level (easy, medium, hard or a mix) and get a fresh test each time. Every test is kept in your results.', null],
        'mock'     => ['Full mock tests', 'Whole papers in the real exam pattern and time, with your rank among everyone who sat them.', null],
        'results'  => ['All your results', 'Every test you take, with the score, time, accuracy and each answer, kept in one place.', null],
        'notebook' => ['Mistake notebook', 'Every question you got wrong or left, in one place, to read again and practise as a new test.', 'notebook'],
        'progress' => ['Progress map', 'Your accuracy chapter by chapter, so you can see what is strong and what needs work.', 'progress'],
        'daily'    => ['Daily revision', 'Ten questions a day from your own mistakes and your weakest chapters.', 'daily_set'],
        'ai-teacher' => ['AI teacher', 'Ask the AI to explain a question you got wrong, step by step, after the test.', 'ai_teacher'],
        'doubts'   => ['Ask a doubt', 'Send a question you are stuck on to a teacher and get their answer.', 'doubts'],
        'notes'    => ['Study notes', 'Notes and worksheets from the institute, chapter by chapter.', 'notes'],
        'groups'   => ['Group tests', 'Sit the same paper with your friends at the same time and see the standings.', 'group_tests'],
        'classes'  => ['Classes and homework', 'For the institute\'s students: the timetable, class notes, homework and attendance.', 'timetable'],
        'badges'   => ['Badges', 'Earned for your first test, days in a row, full marks and more.', 'badges'],
    ];

    /** Whether the demo is offered to visitors: switched on, and a set chosen. */
    public static function offered(): bool
    {
        return Features::on('demo') && self::ready();
    }

    /** Whether enough of the chosen questions can still be used. */
    public static function ready(): bool
    {
        return count(self::ids()) >= self::SIZE_MIN;
    }

    /** The chosen questions that can still be used, in the order they were chosen. */
    public static function ids(): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)json_decode((string)get_setting(self::SET_IDS), true)))));
        if (!$ids) {
            return [];
        }
        $ok = array_map('intval', array_column(Db::all(
            'SELECT q.id FROM questions q JOIN chapters c ON c.id = q.chapter_id
              WHERE q.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND ' . self::usableSql(), $ids), 'id'));
        return array_values(array_filter($ids, static fn(int $id): bool => in_array($id, $ok, true)));
    }

    /**
     * A question the demo may use: live in the bank, shown to students, one
     * of the three types the demo marks, never a passage's (it needs the
     * others), and checked when only checked questions go in papers.
     */
    private static function usableSql(): string
    {
        return "q.is_active = 1 AND c.is_visible = 1 AND q.passage_id IS NULL
                AND q.question_type IN ('single', 'multiple', 'numerical') AND " . Question::bankSql('q') . Question::verifiedSql('q');
    }

    /** The chapter the set came from, for the staff page and the visitor's test title. */
    public static function chapter(): ?array
    {
        $id = (int)get_setting(self::SET_CHAPTER);
        return $id > 0 ? Db::one('SELECT c.id, c.name, c.category FROM chapters c WHERE c.id = ?', [$id]) : null;
    }

    /** Chapters with enough usable questions for a demo, with their counts, for the staff picker. */
    public static function chapters(): array
    {
        $params = [];
        $rows = Db::all('SELECT c.id, COUNT(*) AS n FROM questions q JOIN chapters c ON c.id = q.chapter_id
                          WHERE ' . self::usableSql() . ' GROUP BY c.id HAVING n >= ' . self::SIZE_MIN, $params);
        $count = array_column($rows, 'n', 'id');
        if (!$count) {
            return [];
        }
        $ids = array_keys($count);
        $list = Subject::chapters('c.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
        foreach ($list as &$r) {
            $r['usable'] = (int)$count[(int)$r['id']];
        }
        unset($r);
        return $list;
    }

    /**
     * Picks the demo's questions at random from one chapter and keeps them,
     * the easier ones first so a visitor's first questions are a fair start.
     * Returns how many were picked.
     */
    public static function pick(int $chapterId, int $size): int
    {
        if (!in_array($size, self::SIZES, true)) {
            throw new InvalidArgumentException('Choose how many questions: ' . implode(', ', self::SIZES) . '.');
        }
        $rows = Db::all('SELECT q.id, q.difficulty FROM questions q JOIN chapters c ON c.id = q.chapter_id
                          WHERE q.chapter_id = ? AND ' . self::usableSql() . ' ORDER BY RAND() LIMIT ' . $size, [$chapterId]);
        if (count($rows) < self::SIZE_MIN) {
            throw new InvalidArgumentException('That chapter does not have ' . self::SIZE_MIN . ' questions the demo can use.');
        }
        $order = ['easy' => 0, 'medium' => 1, 'hard' => 2];
        usort($rows, static fn(array $a, array $b): int => ($order[$a['difficulty']] ?? 1) <=> ($order[$b['difficulty']] ?? 1));
        set_setting(self::SET_IDS, json_encode(array_map(static fn(array $r): int => (int)$r['id'], $rows)));
        set_setting(self::SET_CHAPTER, (string)$chapterId);
        return count($rows);
    }

    /** Takes the demo's questions away: the demo is then not offered. */
    public static function clear(): void
    {
        set_setting(self::SET_IDS, '[]');
        set_setting(self::SET_CHAPTER, '');
    }

    /** Demo tests started since the demo was added. */
    public static function started(): int
    {
        return (int)get_setting(self::SET_COUNT);
    }

    /** The questions, in the given order, each with the demo's section and marking. */
    public static function questions(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        $rows = [];
        foreach (Db::all('SELECT q.* FROM questions q JOIN chapters c ON c.id = q.chapter_id
                           WHERE q.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND ' . self::usableSql(), $ids) as $r) {
            $rows[(int)$r['id']] = $r + ['section_id' => 0, 'section_no' => 1, 'section_name' => 'Demo test'] + self::MARKING[$r['question_type']];
        }
        return array_values(array_filter(array_map(static fn(int $id) => $rows[$id] ?? null, $ids)));
    }

    /** Minutes the demo test runs for. */
    public static function minutes(): int
    {
        return (int)ceil(count(self::ids()) * self::SECONDS_EACH / 60);
    }

    /**
     * Starts a demo test in this session on the screen asked for. Returns why
     * not, or null. Never more than PER_HOUR an hour from one browser.
     */
    public static function start(string $ui): ?string
    {
        if (!self::offered()) {
            return 'The demo is not open just now.';
        }
        $now = time();
        $recent = array_values(array_filter((array)($_SESSION[self::KEY]['starts'] ?? []), static fn($t): bool => (int)$t > $now - 3600));
        if (count($recent) >= self::PER_HOUR) {
            return 'You have taken the demo test ' . self::PER_HOUR . ' times this hour. Create a free account for tests of your own.';
        }
        $ids = self::ids();
        $recent[] = $now;
        $_SESSION[self::KEY] = [
            'starts' => $recent,
            'paper'  => [
                'ids'     => $ids,
                'started' => $now,
                'seconds' => self::SECONDS_EACH * count($ids),
                'ui'      => $ui === ExamUi::EXAM_CENTER && Features::on('exam_center') ? ExamUi::EXAM_CENTER : ExamUi::MODERN,
            ],
            'result' => null,
        ];
        // One more for the owner's count; nothing says who.
        Db::run('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, \'1\')
                 ON DUPLICATE KEY UPDATE setting_value = CAST(setting_value AS UNSIGNED) + 1', [self::SET_COUNT]);
        settings_cache(true);
        return null;
    }

    /** The demo test running in this session, or null. */
    public static function paper(): ?array
    {
        $p = $_SESSION[self::KEY]['paper'] ?? null;
        return is_array($p) && !empty($p['ids']) ? $p : null;
    }

    /** Seconds left on the running demo test. */
    public static function secondsLeft(array $paper): int
    {
        return max(0, (int)$paper['started'] + (int)$paper['seconds'] - time());
    }

    /**
     * Hands in the running demo test: each answer marked here from the stored
     * key, the result kept in the session only. $items is the engine's
     * hand-in list ([{q, a}, ...]); anything else in it is ignored.
     */
    public static function handIn(array $items): ?array
    {
        $paper = self::paper();
        if (!$paper) {
            return null;
        }
        $given = [];
        foreach ($items as $it) {
            if (is_array($it) && isset($it['q'])) {
                $given[(int)$it['q']] = mb_substr((string)($it['a'] ?? ''), 0, 40);
            }
        }
        $rows = [];
        $total = 0.0;
        $max = 0.0;
        $counts = [Scorer::CORRECT => 0, Scorer::PARTIAL => 0, Scorer::WRONG => 0, Scorer::UNATTEMPTED => 0];
        foreach (self::questions($paper['ids']) as $q) {
            $answer = $given[(int)$q['id']] ?? '';
            $m = Scorer::mark($q, $q, $answer);
            $total += $m['marks'];
            $max += (float)$q['marks_correct'];
            $counts[$m['result']] = ($counts[$m['result']] ?? 0) + 1;
            $rows[] = ['id' => (int)$q['id'], 'answer' => $answer, 'marks' => (float)$m['marks'], 'result' => $m['result']];
        }
        $result = [
            'rows'    => $rows,
            'total'   => $total,
            'max'     => $max,
            'counts'  => $counts,
            'seconds' => min((int)$paper['seconds'], time() - (int)$paper['started']),
            'ui'      => $paper['ui'],
        ];
        $_SESSION[self::KEY]['paper'] = null;
        $_SESSION[self::KEY]['result'] = $result;
        return $result;
    }

    /** The last demo result in this session, or null. */
    public static function result(): ?array
    {
        $r = $_SESSION[self::KEY]['result'] ?? null;
        return is_array($r) ? $r : null;
    }

    /** The locked parts to show: only those whose feature is on, so the demo never promises what is off. */
    public static function locked(): array
    {
        $out = [];
        foreach (self::LOCKED as $key => [$title, $text, $feature]) {
            if ($feature !== null && !Features::on($feature)) {
                continue;
            }
            if ($key === 'ai-teacher' && !Ai::enabled()) {
                continue;
            }
            $out[$key] = ['title' => $title, 'text' => $text];
        }
        return $out;
    }

    /** Where the visitor goes to make an account, or sign in; null when neither is open. */
    public static function joinLink(): ?array
    {
        if (Student::signupOpen()) {
            return ['Create a free account', url('signup.php')];
        }
        if (Student::loginMode() !== Student::LOGIN_OFF) {
            return ['Sign in', url('signin.php')];
        }
        return null;
    }
}
