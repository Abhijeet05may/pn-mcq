<?php

/**
 * One sitting of a test: start, save answers, submit.
 *
 * The question set is written to attempt_questions the moment the test
 * begins. That single decision is what lets a student resume after a
 * dropped connection, stops a refresh dealing a fresh paper, and keeps
 * the exact paper visible to you months later.
 */

declare(strict_types=1);

final class Attempt
{
    /** The most chapters one practice paper may draw from. */
    public const MAX_CHAPTERS = 15;

    /**
     * A chapter list as the forms send it (one id, an array of ids, or
     * "12,15,18"): whole numbers, no repeats, in the order given, at most
     * MAX_CHAPTERS. Whether each may be used is for the page to check.
     *
     * @return int[]
     */
    public static function chapterList(mixed $in): array
    {
        if (is_string($in)) {
            $in = explode(',', $in);
        }
        $out = [];
        foreach ((array)$in as $v) {
            $id = (int)$v;
            if ($id > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return array_slice($out, 0, self::MAX_CHAPTERS);
    }

    /** The chapters an attempt drew from: chapter_ids, else chapter_id, else none (a mock). */
    public static function chapterIds(array $attempt): array
    {
        return self::chapterList(!empty($attempt['chapter_ids']) ? (string)$attempt['chapter_ids'] : (int)($attempt['chapter_id'] ?? 0));
    }

    /** "Electrostatics", or "Electrostatics + 2 more" for a paper from three chapters. */
    public static function chapterLabel(?string $firstName, ?string $chapterIds): string
    {
        $n = $chapterIds ? count(self::chapterList($chapterIds)) : 1;
        $name = $firstName !== null && $firstName !== '' ? $firstName : 'Practice';
        return $n > 1 ? $name . ' + ' . ($n - 1) . ' more' : $name;
    }

    /** What a student calls a paper: "Electrostatics + 2 more practice", or the mock's name. */
    public static function title(array $attempt): string
    {
        if (($attempt['mode'] ?? '') === 'daily') {
            return 'Daily revision, ' . date('j M', strtotime((string)($attempt['started_at'] ?? 'now')));
        }
        if (($attempt['mode'] ?? '') === 'group' && !empty($attempt['group_test_id'])) {
            return (string)(Db::value('SELECT title FROM group_tests WHERE id = ?', [(int)$attempt['group_test_id']]) ?: 'Group test');
        }
        if (($attempt['mode'] ?? '') === 'teacher' && !empty($attempt['teacher_test_id'])) {
            return (string)(Db::value('SELECT title FROM teacher_tests WHERE id = ?', [(int)$attempt['teacher_test_id']]) ?: 'Class test');
        }
        // A student's own DPP written by the AI (2.8.0).
        if (($attempt['mode'] ?? '') === 'dpp') {
            $first = !empty($attempt['chapter_id']) ? Db::value('SELECT name FROM chapters WHERE id = ?', [(int)$attempt['chapter_id']]) : null;
            return 'My DPP: ' . ($first ? (string)$first : 'practice');
        }
        if (!empty($attempt['chapter_id'])) {
            $first = Db::value('SELECT name FROM chapters WHERE id = ?', [(int)$attempt['chapter_id']]);
            return self::chapterLabel($first ? (string)$first : null, $attempt['chapter_ids'] ?? null) . ' practice';
        }
        return (string)(Db::value('SELECT name FROM exam_patterns WHERE id = ?', [(int)($attempt['pattern_id'] ?? 0)]) ?: 'Mock test');
    }

    /**
     * Begin a test and pick its questions.
     *
     * @param array $student ['name','phone','email']
     * @param int|int[]|null $chapters one chapter, several (practice), or none (a mock)
     * @param string|null $ui the test screen the student picked; see ExamUi::choose()
     * @return int attempt id
     */
    public static function start(
        array $student,
        string $mode,
        int $patternId,
        int|array|null $chapters,
        string $category,
        ?string $level = null,
        ?int $count = null,
        ?string $ui = null
    ): int {
        $pattern  = Pattern::find($patternId);
        $sections = Pattern::sections($patternId);

        if (!$pattern || !$sections) {
            throw new RuntimeException('That test is not set up yet.');
        }

        $chapterIds = self::chapterList($chapters);
        // An uploaded mock paper (lib/MockPaper.php) is fixed: the same
        // questions in the same order for everyone, never picked.
        $fixed = $count === null ? MockPaper::paper($patternId) : null;
        if ($fixed !== null) {
            $picked = $fixed;
        } else {
            $picked = self::pickAll(self::scaleSections($sections, $count), $category, $chapterIds, $level);
        }
        if ($count !== null) {
            $picked = array_slice($picked, 0, $count);
        }

        if (!$picked) {
            throw new RuntimeException(
                'There are no questions available for this selection yet.'
            );
        }

        $minutes = $count === null
            ? (int)$pattern['duration_min']
            : self::minutesFor($pattern, $sections, count($picked));

        // Section by section only for the paper as the pattern sets it out;
        // a practice paper of another length keeps one clock (migration 035).
        $bySection = $count === null && SectionClock::timed($patternId);

        return self::create($student, $mode, $pattern, $chapterIds, $category, $level, $picked, $minutes, $ui, null, [], $bySection);
    }

    /**
     * A paper picked now and sat later (a group test, lib/GroupTest.php):
     * the same picking start() does, as [question_id, section_id] pairs.
     *
     * @param int[] $chapterIds none: every chapter the exam offers
     */
    public static function pickPaper(int $patternId, array $chapterIds, string $category, ?string $level, int $count): array
    {
        $sections = Pattern::sections($patternId);
        if (!$sections) {
            return [];
        }
        $picked = self::pickAll(self::scaleSections($sections, $count), $category, self::chapterList($chapterIds), $level);
        return array_slice($picked, 0, $count);
    }

    /**
     * One member's paper of a group test: the group's questions, each section
     * in its own order for this member (a passage's questions stay together
     * and in order), ending when the group's test ends.
     *
     * @param array $group a group_tests row
     * @param array $picked [['question_id','section_id'], ...] the group's paper in order
     */
    public static function startGroup(array $student, array $group, array $picked, ?string $ui = null): int
    {
        $pattern = Pattern::find((int)$group['pattern_id']);
        if (!$pattern || !$picked) {
            throw new RuntimeException('That test is not set up yet.');
        }
        $bySection = [];
        foreach ($picked as $p) {
            $bySection[(int)$p['section_id']][] = $p;
        }
        $types = [];
        foreach (Pattern::sections((int)$pattern['id']) as $s) {
            $types[(int)$s['id']] = (string)$s['question_type'];
        }
        $order = [];
        foreach ($bySection as $sid => $rows) {
            if (($types[$sid] ?? '') !== 'passage') {
                shuffle($rows);
            }
            array_push($order, ...$rows);
        }
        $endsAt = (int)strtotime((string)$group['ends_at']);
        return self::create($student, 'group', $pattern, self::chapterList((string)($group['chapter_ids'] ?? '')), (string)$group['category'],
            $group['level'] ?: null, $order, (int)$group['duration_min'], $ui, $endsAt, ['group_test_id' => (int)$group['id']]);
    }

    /**
     * A class test's paper (lib/TeacherTest.php): its questions in the
     * order TeacherTest::start() set, ending at the paper's time or the
     * test's close (the pattern's closes_at), whichever is sooner. Its marks
     * stay hidden from the student until the results are published.
     */
    public static function startTeacher(array $student, array $test, array $pattern, array $picked, array $chapterIds, string $category, ?string $ui = null): int
    {
        // A DPP with no clock (TeacherTest::untimed()) runs until it closes.
        $untimed = TeacherTest::untimed($test);
        return self::create($student, 'teacher', $pattern, $chapterIds, $category, null, $picked, (int)$test['duration_min'], $ui,
            $untimed ? (int)strtotime((string)$test['closes_at']) : null,
            ['teacher_test_id' => (int)$test['id'], 'result_hidden' => empty($test['results_at']) ? 1 : 0]);
    }

    /**
     * Whether the student may see this paper's marks and answers: the
     * institute's setting, and for a class test its teacher's publishing.
     */
    public static function resultShown(array $attempt): bool
    {
        return get_setting('show_result_to_student') === '1' && empty($attempt['result_hidden']);
    }

    private static ?bool $hideReady = null;

    /**
     * SQL true for a paper whose marks the student may see (alias of
     * quiz_attempts): every student page that lists marks, mistakes or
     * answers adds it, so a class test stays hidden until published.
     */
    public static function shownSql(string $alias = 'a'): string
    {
        if (self::$hideReady === null) {
            try {
                self::$hideReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quiz_attempts' AND COLUMN_NAME = 'result_hidden'");
            } catch (PDOException $e) {
                self::$hideReady = false;
            }
        }
        return self::$hideReady ? preg_replace('/[^a-z0-9_]/i', '', $alias) . '.result_hidden = 0' : '1=1';
    }

    /** The lengths a student may choose for a practice paper. */
    public const PRACTICE_COUNTS = [10, 20, 30, 45];

    /**
     * Sections resized so the paper totals $count, each keeping its
     * share. Null leaves the pattern as it is.
     */
    public static function scaleSections(array $sections, ?int $count): array
    {
        $total = array_sum(array_map(static fn(array $s): int => (int)$s['question_count'], $sections));
        if ($count === null || $total <= 0) {
            return $sections;
        }
        foreach ($sections as &$s) {
            $s['question_count'] = max(1, (int)ceil((int)$s['question_count'] * $count / $total));
        }
        unset($s);
        return $sections;
    }

    /**
     * Time for a shortened or lengthened practice paper: the pattern's
     * own pace per question, never under five minutes.
     */
    public static function minutesFor(array $pattern, array $sections, int $questions): int
    {
        $total = array_sum(array_map(static fn(array $s): int => (int)$s['question_count'], $sections));
        $perQ  = $total > 0 ? (int)$pattern['duration_min'] / $total : 2;
        return max(5, (int)ceil($perQ * $questions));
    }

    /**
     * A practice paper of the questions a closed attempt got wrong,
     * part right, or left blank.
     *
     * Each question keeps the section it was served in, so it is marked
     * exactly as it was the first time. The attempt itself sits under
     * the practice pattern: a retry of a mock must not use up one of
     * that mock's attempts or appear in its ranking.
     *
     * @return int attempt id
     */
    public static function startRetry(array $student, int $sourceId): int
    {
        $source = self::find($sourceId);
        if (!$source || $source['status'] === 'in_progress') {
            throw new RuntimeException('That test is not finished yet.');
        }

        $picked = array_map(
            static fn(array $r): array => ['question_id' => (int)$r['question_id'], 'section_id' => (int)$r['section_id']],
            Db::all(
                "SELECT aq.question_id, aq.section_id
                   FROM attempt_questions aq
                   JOIN questions q ON q.id = aq.question_id AND q.is_active = 1
                   JOIN exam_sections s ON s.id = aq.section_id
                   LEFT JOIN attempt_answers aa
                          ON aa.attempt_id = aq.attempt_id AND aa.question_id = aq.question_id
                  WHERE aq.attempt_id = ?
                    AND COALESCE(aa.result, 'unattempted') <> 'correct'
                  ORDER BY s.sort_order, s.section_no, aq.q_order",
                [$sourceId]
            )
        );
        if (!$picked) {
            throw new RuntimeException('Every question in that test was answered correctly, so there is nothing to retry.');
        }

        $category = (string)($source['category'] ?? '');
        $pattern  = Pattern::resolvePracticePattern($category) ?? Pattern::byCode(Pattern::PRACTICE_CODE);
        if (!$pattern) {
            throw new RuntimeException('Practice is not set up yet.');
        }

        // The same pace as the original paper, never under five minutes.
        $srcPattern = $source['pattern_id'] ? Pattern::find((int)$source['pattern_id']) : null;
        $perQ = ($srcPattern && (int)$source['total_questions'] > 0)
            ? (int)$srcPattern['duration_min'] / (int)$source['total_questions']
            : 2;
        $minutes = max(5, (int)ceil($perQ * count($picked)));

        return self::create($student, 'practice', $pattern, self::chapterIds($source), $category, null, $picked, $minutes);
    }

    /**
     * A practice paper of questions chosen elsewhere (the notebook),
     * each already paired with the section it is marked under. Filed
     * under the practice pattern, as a retry is. Two minutes a question,
     * never under five.
     *
     * @param array $picked [['question_id' => int, 'section_id' => int], ...]
     */
    public static function startPractice(array $student, array $picked, string $category, ?int $chapterId = null): int
    {
        if (!$picked) {
            throw new RuntimeException('There are no questions to practise here yet.');
        }
        $pattern = Pattern::resolvePracticePattern($category) ?? Pattern::byCode(Pattern::PRACTICE_CODE);
        if (!$pattern) {
            throw new RuntimeException('Practice is not set up yet.');
        }
        return self::create($student, 'practice', $pattern, $chapterId ? [$chapterId] : [], $category, null, $picked, max(5, 2 * count($picked)));
    }

    /**
     * A student's own DPP (2.8.0, lib/OwnDpp.php): its questions, each in the
     * section of the course's practice pattern it is marked under, three
     * minutes a question and never under ten. The result shows at once.
     *
     * @param array $picked [['question_id' => int, 'section_id' => int], ...]
     */
    public static function startDpp(array $student, array $pattern, array $picked, int $chapterId, string $category): int
    {
        if (!$picked) {
            throw new RuntimeException('There are no questions in this DPP.');
        }
        return self::create($student, 'dpp', $pattern, [$chapterId], $category, null, $picked, max(10, 3 * count($picked)), ExamUi::MODERN);
    }

    /** Questions in the day's revision set (lib/DailySet.php). */
    public const DAILY_SIZE = 10;

    /**
     * The day's revision set: the mistakes given first, each in the section
     * it was last marked under, then questions from the chapters given (none:
     * the whole exam) through the exam's practice pattern. Open until
     * midnight with no clock; each answer is marked as it comes
     * (DailySet::answer()). Not a test: Access does not count it.
     *
     * @param array $mistakes [['question_id' => int, 'section_id' => int], ...]
     * @param int[] $chapterIds
     */
    public static function startDaily(array $student, string $exam, array $mistakes, array $chapterIds): int
    {
        $pattern = Pattern::resolvePracticePattern($exam) ?? Pattern::byCode(Pattern::PRACTICE_CODE);
        if (!$pattern) {
            throw new RuntimeException('Practice is not set up yet.');
        }
        $picked = array_slice($mistakes, 0, self::DAILY_SIZE);
        $have = array_map('intval', array_column($picked, 'question_id'));
        $need = self::DAILY_SIZE - count($picked);
        if ($need > 0) {
            // A few more than needed, as some may already be in the set.
            $sections = self::scaleSections(Pattern::sections((int)$pattern['id']), $need + count($have));
            foreach (self::pickAll($sections, $exam, $chapterIds, null) as $p) {
                if (count($picked) >= self::DAILY_SIZE) {
                    break;
                }
                if (!in_array((int)$p['question_id'], $have, true)) {
                    $picked[] = $p;
                    $have[] = (int)$p['question_id'];
                }
            }
        }
        if (!$picked) {
            throw new RuntimeException('There are no questions to revise yet.');
        }
        $untilMidnight = (int)ceil((strtotime('tomorrow') - time()) / 60);
        return self::create($student, 'daily', $pattern, array_slice($chapterIds, 0, 1), $exam, null, $picked, max(30, $untilMidnight));
    }

    /**
     * Write a new attempt and its served questions in one go.
     *
     * @param int[] $chapterIds the chapters drawn from; none for a mock
     * @param array $picked [['question_id' => int, 'section_id' => int], ...] in paper order
     */
    private static function create(
        array $student,
        string $mode,
        array $pattern,
        array $chapterIds,
        string $category,
        ?string $level,
        array $picked,
        int $durationMin,
        ?string $ui = null,
        ?int $endsAt = null,
        array $extra = [],
        bool $bySection = false
    ): int {
        $patternId = (int)$pattern['id'];
        $studentId = !empty($student['id']) ? (int)$student['id'] : null;

        Db::begin();
        try {
            // A group test ends at one time for everyone, however late they start.
            $ends = $endsAt ?? time() + ($durationMin * 60);

            // A scheduled test ends for everyone when it closes, as a
            // real sitting does. Starting ten minutes before the close
            // buys ten minutes, not the full paper.
            if (!empty($pattern['closes_at'])) {
                $ends = min($ends, (int)strtotime((string)$pattern['closes_at']));
            }
            $deadline = date('Y-m-d H:i:s', $ends);

            $attemptId = Db::insert('quiz_attempts', [
                'student_id'      => $studentId,
                'student_name'    => $student['name'],
                'phone'           => $student['phone'] ?? null,
                'email'           => $student['email'] ?? null,
                'email_verified'  => !empty($student['email_verified']) ? 1 : 0,
                'phone_verified'  => !empty($student['phone_verified']) ? 1 : 0,
                'consent_id'      => !empty($student['consent_id']) ? (int)$student['consent_id'] : null,
                'mode'            => $mode,
                'pattern_id'      => $patternId,
                // The first chapter, which older pages and reports join on;
                // the whole list only when there is more than one.
                'chapter_id'      => $chapterIds[0] ?? null,
                'chapter_ids'     => count($chapterIds) > 1 ? implode(',', $chapterIds) : null,
                'category'        => $category,
                'difficulty_level'=> $level,
                'total_questions' => count($picked),
                'deadline_at'     => $deadline,
                'status'          => 'in_progress',
                // Fixed for the life of the paper: a resume opens the same screen.
                'ui_mode'         => ExamUi::choose($pattern, $ui, $studentId, (string)$category),
                'ip_address'      => client_ip(),
            ] + $extra);

            $order = 0;
            foreach ($picked as $p) {
                Db::insert('attempt_questions', [
                    'attempt_id'  => $attemptId,
                    'question_id' => $p['question_id'],
                    'section_id'  => $p['section_id'],
                    'q_order'     => $order++,
                ]);
            }

            // Max score depends on which section each question sits in.
            $max = (float)Db::value(
                'SELECT COALESCE(SUM(s.marks_correct), 0)
                   FROM attempt_questions aq
                   JOIN exam_sections s ON s.id = aq.section_id
                  WHERE aq.attempt_id = ?',
                [$attemptId]
            );
            Db::update('quiz_attempts', ['max_score' => $max], 'id = ?', [$attemptId]);

            // Each section on its own clock: the paper ends when the last does.
            if ($bySection) {
                $cap = !empty($pattern['closes_at']) ? (int)strtotime((string)$pattern['closes_at']) : null;
                $end = SectionClock::create($attemptId, time(), $cap);
                Db::update('quiz_attempts', ['deadline_at' => date('Y-m-d H:i:s', $end)], 'id = ?', [$attemptId]);
            }

            Db::commit();
            return $attemptId;
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /**
     * How many questions a paper would really get, for the page shown
     * before the test starts.
     *
     * Runs the same picking as start() rather than a COUNT, so the
     * number cannot drift from what is then dealt. A pattern asking
     * for more than the bank holds is served short; this is what lets
     * the student be told before the clock starts, not after.
     */
    public static function countAvailable(int $patternId, int|array|null $chapters, string $category, ?string $level = null, ?int $count = null): int
    {
        $sections = Pattern::sections($patternId);
        if (!$sections) {
            return 0;
        }
        if ($count === null && ($fixed = MockPaper::paper($patternId)) !== null) {
            return count($fixed);
        }
        $n = count(self::pickAll(self::scaleSections($sections, $count), $category, self::chapterList($chapters), $level));
        return $count === null ? $n : min($n, $count);
    }

    /**
     * The whole paper, as [question_id, section_id] pairs in order.
     *
     * A question is dealt once. Two sections of the same type, or two
     * chapter rules that overlap, can each draw the same row — and the
     * unique key on attempt_questions then refuses the paper outright,
     * which the student sees as a test that will not start.
     *
     * @param int[] $chapterIds none (a mock), one, or several (practice)
     */
    private static function pickAll(array $sections, string $category, array $chapterIds, ?string $level): array
    {
        $picked = [];
        $seen   = [];
        foreach ($sections as $section) {
            $ids = count($chapterIds) > 1
                ? self::pickAcross($section, $category, $chapterIds, $level, $seen)
                : self::pickFor($section, $category, $chapterIds[0] ?? null, $level);
            foreach ($ids as $qid) {
                if (isset($seen[$qid])) {
                    continue;
                }
                $seen[$qid] = true;
                $picked[] = ['question_id' => $qid, 'section_id' => (int)$section['id']];
            }
        }
        return $picked;
    }

    /**
     * One section drawn from several chapters, each giving an equal share
     * (the odd ones go to chapters chosen at random), so a big chapter
     * does not crowd out a small one. A chapter short of questions is
     * made up from the others, so the section still comes out full. Each
     * share is picked as for a one-chapter paper, level rules included.
     *
     * @param int[] $chapterIds
     * @param array<int,bool> $seen questions already in the paper
     * @return int[]
     */
    private static function pickAcross(array $section, string $category, array $chapterIds, ?string $level, array $seen): array
    {
        $limit = max(1, (int)$section['question_count']);
        shuffle($chapterIds);
        $n = count($chapterIds);
        $share = [];
        foreach ($chapterIds as $i => $id) {
            $share[$id] = intdiv($limit, $n) + ($i < $limit % $n ? 1 : 0);
        }

        $got = [];
        $take = static function (int $id, int $want) use (&$got, &$seen, $section, $category, $level, $limit): void {
            if ($want <= 0) {
                return;
            }
            $s = ['question_count' => $want] + $section;
            foreach (self::pickFor($s, $category, $id, $level) as $qid) {
                if (count($got) >= $limit) {
                    return;
                }
                if (!isset($seen[$qid])) {
                    $seen[$qid] = true;
                    $got[] = $qid;
                }
            }
        };
        foreach ($share as $id => $want) {
            $take($id, $want);
        }
        // Make up a short chapter from the others. Asking a chapter for its
        // share plus the gap may return questions already taken; those are
        // skipped, and the next chapter is asked.
        foreach ($share as $id => $want) {
            $short = $limit - count($got);
            if ($short <= 0) {
                break;
            }
            $take($id, $want + $short);
        }

        // Chapters were taken in turn; mix them, except that passage
        // questions stay with their passage.
        if ($section['question_type'] !== 'passage') {
            shuffle($got);
        }
        return $got;
    }

    /** @return int[] question ids for one section */
    private static function pickFor(
        array $section, string $category, ?int $chapterId, ?string $level
    ): array {
        $limit = max(1, (int)$section['question_count']);

        if ($section['question_type'] === 'passage' && !self::hasChapterRules($section)) {
            $difficulties = match ($level) {
                'hard'           => ['hard'],
                'easy', 'medium' => ['easy', 'medium'],
                default          => null,
            };
            return self::pickPassages($section, $category, $chapterId, $difficulties, $limit);
        }

        // Mock mode, or no level supplied: existing behaviour, untouched.
        if ($level === null) {
            return self::pickPlain($section, $category, $chapterId, $limit);
        }

        if ($level === 'hard') {
            return self::pickByDifficulty($section, $category, $chapterId, ['hard'], $limit);
        }

        // The level asked for comes first. The other one only makes up
        // the numbers when a chapter is thin, so a short chapter still
        // gives a full paper. Drawing from both at once made Easy and
        // Medium the same test under two names.
        if ($level === 'easy' || $level === 'medium') {
            $other  = $level === 'easy' ? 'medium' : 'easy';
            $picked = self::pickByDifficulty($section, $category, $chapterId, [$level], $limit);
            if (count($picked) < $limit) {
                $picked = array_merge($picked, self::pickByDifficulty(
                    $section, $category, $chapterId, [$other], $limit - count($picked)
                ));
            }
            return $picked;
        }

        if ($level === 'mixed') {
            $hardCount    = (int)round($limit * 0.4);
            $easyMedCount = $limit - $hardCount;

            $picked = self::pickByDifficulty($section, $category, $chapterId, ['easy', 'medium'], $easyMedCount);
            $picked = array_merge(
                $picked,
                self::pickByDifficulty($section, $category, $chapterId, ['hard'], $hardCount)
            );
            // The 60/40 split is a preference, the length is not: a chapter
            // short of hard (or easy) questions is topped up from whatever
            // else it holds, so the paper still comes out full length.
            if (count($picked) < $limit) {
                $picked = array_merge($picked, self::pickByDifficulty(
                    $section, $category, $chapterId, ['easy', 'medium', 'hard'], $limit - count($picked), $picked
                ));
            }
            shuffle($picked); // otherwise every hard question lands at the end of the paper
            return $picked;
        }

        // Unrecognised string: fail safe to today's behaviour rather than
        // returning nothing.
        return self::pickPlain($section, $category, $chapterId, $limit);
    }

    /**
     * Keep a section to its subject, when it has one.
     *
     * Expects the chapters table joined as `c`. A section with no
     * subject draws from every subject, which is how all of them
     * behaved before there were subjects.
     */
    private static function subjectFilter(array $section, string &$sql, array &$params): void
    {
        if (!empty($section['subject_id'])) {
            $sql .= ' AND c.subject_id = ?';
            $params[] = (int)$section['subject_id'];
        }
    }

    private static function hasChapterRules(array $section): bool
    {
        return (bool)Db::value(
            'SELECT 1 FROM pattern_chapter_rules WHERE section_id = ? LIMIT 1',
            [(int)$section['id']]
        );
    }

    /**
     * Passage questions, dealt a passage at a time.
     *
     * Drawn one by one like any other type, a section of four would
     * hold single questions from four different passages — four stems
     * to read for four marks, which no real paper does. Whole passages
     * are chosen at random and their questions kept together and in
     * their own order, up to questions_per_passage from each.
     *
     * @return int[]
     */
    private static function pickPassages(
        array $section, string $category, ?int $chapterId, ?array $difficulties, int $limit
    ): array {
        // The exam's own questions and those of the banks it shares (ExamBank).
        $params = [];
        $sql = "SELECT q.id, q.passage_id
                  FROM questions q
                  JOIN chapters c ON c.id = q.chapter_id
                 WHERE q.is_active = 1" . Question::verifiedSql('q') . "
                   AND c.is_visible = 1
                   AND " . ExamBank::sqlIn($category, 'q.category', $params) . "
                   AND q.question_type = 'passage'
                   AND q.passage_id IS NOT NULL";

        if ($chapterId !== null) {
            $sql .= ' AND q.chapter_id = ?';
            $params[] = $chapterId;
        }
        self::subjectFilter($section, $sql, $params);
        if ($difficulties) {
            $sql .= ' AND q.difficulty IN (' . implode(',', array_fill(0, count($difficulties), '?')) . ')';
            $params = array_merge($params, $difficulties);
        }
        $sql .= ' ORDER BY q.passage_id, q.passage_order, q.id';

        $byPassage = [];
        foreach (Db::all($sql, $params) as $row) {
            $byPassage[(int)$row['passage_id']][] = (int)$row['id'];
        }

        $perPassage = (int)($section['questions_per_passage'] ?? 0);
        $passageIds = array_keys($byPassage);
        shuffle($passageIds);

        $picked = [];
        foreach ($passageIds as $pid) {
            $take = $perPassage > 0 ? array_slice($byPassage[$pid], 0, $perPassage) : $byPassage[$pid];
            foreach ($take as $qid) {
                if (count($picked) >= $limit) {
                    break 2;
                }
                $picked[] = $qid;
            }
        }
        return $picked;
    }

    private static function pickByDifficulty(
        array $section, string $category, ?int $chapterId, array $difficulties, int $limit, array $exclude = []
    ): array {
        if ($limit <= 0) return [];

        $params = [];
        $sql = 'SELECT q.id FROM questions q JOIN chapters c ON c.id = q.chapter_id
                 WHERE q.is_active = 1' . Question::verifiedSql('q') . ' AND c.is_visible = 1
                   AND ' . ExamBank::sqlIn($category, 'q.category', $params) . ' AND q.question_type = ?
                   AND q.difficulty IN (' . implode(',', array_fill(0, count($difficulties), '?')) . ')';
        $params = array_merge($params, [$section['question_type']], $difficulties);

        if ($exclude) {
            $sql .= ' AND q.id NOT IN (' . implode(',', array_fill(0, count($exclude), '?')) . ')';
            $params = array_merge($params, array_map('intval', $exclude));
        }

        if ($chapterId !== null) {
            $sql .= ' AND q.chapter_id = ?';
            $params[] = $chapterId;
        }
        self::subjectFilter($section, $sql, $params);

        $sql .= " ORDER BY RAND() LIMIT $limit";
        return array_map('intval', array_column(Db::all($sql, $params), 'id'));
    }

    private static function pickPlain(array $section, string $category, ?int $chapterId, int $limit): array
    {
        $rules = Db::all(
            'SELECT * FROM pattern_chapter_rules WHERE section_id = ? ORDER BY sort_order',
            [(int)$section['id']]
        );

        if ($rules === []) {
            // The join, not just the chapter filter, is what keeps a hidden
            // chapter out of a mock paper — a mock has no chapter of its
            // own, so without this it would draw from every chapter
            // regardless of whether anyone meant it to be live.
            $params = [];
            $sql = 'SELECT q.id
                      FROM questions q
                      JOIN chapters c ON c.id = q.chapter_id
                     WHERE q.is_active = 1' . Question::verifiedSql('q') . '
                       AND c.is_visible = 1
                       AND ' . ExamBank::sqlIn($category, 'q.category', $params) . '
                       AND q.question_type = ?';
            $params[] = $section['question_type'];

            if ($chapterId !== null) {
                $sql .= ' AND q.chapter_id = ?';
                $params[] = $chapterId;
            }
            self::subjectFilter($section, $sql, $params);

            // The limit is an integer we control, never raw input.
            $sql .= " ORDER BY RAND() LIMIT $limit";

            return array_map('intval', array_column(Db::all($sql, $params), 'id'));
        }

        $picked = [];
        foreach ($rules as $rule) {
            $sql = 'SELECT id FROM questions
                      WHERE is_active = 1
                        AND chapter_id = ?
                        AND question_type = ?';
            $params = [(int)$rule['chapter_id'], $section['question_type']];

            if ($rule['difficulty'] !== null) {
                $sql .= ' AND difficulty = ?';
                $params[] = $rule['difficulty'];
            }

            $ruleLimit = max(1, (int)$rule['question_count']);
            $sql .= " ORDER BY RAND() LIMIT $ruleLimit";

            foreach (Db::all($sql, $params) as $row) {
                $picked[] = (int)$row['id'];
            }
        }
        return $picked;
    }

    // -----------------------------------------------------------------

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM quiz_attempts WHERE id = ?', [$id]);
    }

    /**
     * The served questions, with their section rules.
     * $withAnswers stays false for anything the student can see.
     */
    public static function questions(int $attemptId, bool $withAnswers = false): array
    {
        $answerCols = $withAnswers
            ? ', q.correct_options, q.numerical_answer, q.numerical_tolerance,
                 q.solution, q.solution_image'
            : '';

        $rows = Db::all(
            "SELECT aq.q_order, aq.section_id,
                    q.id, q.question_type, q.question, q.chapter_id,
                    q.option1, q.option2, q.option3, q.option4,
                    q.option5, q.option6,
                    q.option1_image, q.option2_image, q.option3_image,
                    q.option4_image, q.option5_image, q.option6_image,
                    q.options_in_figure,
                    q.image, q.passage_id, q.source, q.difficulty,
                    c.name AS chapter_name, sj.name AS subject_name" . (Question::topicReady() ? ', tp.name AS topic_name' : '') . "
                    $answerCols,
                    s.section_no, s.name AS section_name,
                    s.marks_correct, s.marks_wrong, s.marks_unattempted,
                    s.partial_scheme, s.partial_marks_3, s.partial_marks_2, s.partial_marks_1
               FROM attempt_questions aq
               JOIN questions q      ON q.id = aq.question_id
               LEFT JOIN chapters c  ON c.id = q.chapter_id
               LEFT JOIN subjects sj ON sj.id = c.subject_id
               " . (Question::topicReady() ? 'LEFT JOIN topics tp ON tp.id = q.topic_id' : '') . "
               LEFT JOIN exam_sections s ON s.id = aq.section_id
              WHERE aq.attempt_id = ?
              ORDER BY s.sort_order, s.section_no, aq.q_order",
            [$attemptId]
        );
        // A closed paper shows the key it was marked with, not today's
        // (Rescore::asMarked(), migration 079).
        if ($withAnswers && Rescore::ready()
            && Db::value("SELECT 1 FROM quiz_attempts WHERE id = ? AND status <> 'in_progress'", [$attemptId])) {
            $marked = [];
            foreach (Db::all('SELECT question_id, marked_key FROM attempt_answers WHERE attempt_id = ? AND marked_key IS NOT NULL', [$attemptId]) as $m) {
                $marked[(int)$m['question_id']] = (string)$m['marked_key'];
            }
            foreach ($rows as &$r) {
                $r = Rescore::asMarked($r, $marked[(int)$r['id']] ?? null);
            }
            unset($r);
        }
        return $rows;
    }

    /**
     * Passage stems for a served set, keyed by passage id.
     *
     * Fetched separately so a stem shared by four questions is carried
     * once rather than four times.
     */
    public static function passages(array $questions): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn(array $q): int => (int)($q['passage_id'] ?? 0), $questions)
        )));

        if ($ids === []) {
            return [];
        }

        $in  = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        foreach (
            Db::all(
                "SELECT id, content, image FROM passages WHERE id IN ($in)",
                $ids
            ) as $row
        ) {
            $out[(int)$row['id']] = $row;
        }
        return $out;
    }

    /**
     * Saved answers keyed by question id.
     *
     * Deliberately not SELECT *: marks_awarded and result live on the
     * same row, and this array is handed to the browser while the paper
     * is still open. They are zero and 'unattempted' until submit, so
     * nothing leaks today — but a change to when marking runs should
     * not quietly turn this into a live scoreboard.
     */
    public static function answers(int $attemptId, bool $withMarks = false): array
    {
        $cols = 'question_id, answer_value, is_marked, is_visited, client_seq, time_spent_sec, confidence'
            . ($withMarks ? ', marks_awarded, result' : '');

        $out = [];
        foreach (
            Db::all(
                "SELECT $cols FROM attempt_answers WHERE attempt_id = ?",
                [$attemptId]
            ) as $row
        ) {
            $out[(int)$row['question_id']] = $row;
        }
        return $out;
    }

    /**
     * Seconds after the deadline during which saves are still taken.
     *
     * The clock reaching zero and the last answer reaching the server
     * are never the same instant: the request is in flight, or the
     * phone is between towers. Without this the answer picked in the
     * final second is the one most likely to be lost. The test screen
     * locks at zero, so the window adds no time to answer in.
     */
    public const GRACE_SECONDS = 30;

    /**
     * Store one answer. Marks are not computed here.
     *
     * $seq is the browser's change counter. A save carrying a lower
     * number than the one already stored arrived late and is ignored,
     * so an answer queued offline cannot overwrite a newer one.
     */
    public static function saveAnswer(
        int $id,
        int $questionId,
        ?string $answer,
        bool $marked,
        bool $visited,
        int $seq = 0,
        int $timeSpent = 0,
        ?string $confidence = null
    ): bool {
        if (!in_array($confidence, ['sure', 'unsure', 'guess'], true)) {
            $confidence = null;
        }
        // A written answer (migration 053) is the only long one; the column holds 4000.
        if ($answer !== null) {
            $answer = mb_substr($answer, 0, 4000);
        }
        $attempt = self::find($id);
        if (!$attempt || !self::acceptsAnswers($attempt)) {
            return false;
        }

        $sectionId = Db::value(
            'SELECT COALESCE(section_id, 0) FROM attempt_questions
              WHERE attempt_id = ? AND question_id = ?',
            [$id, $questionId]
        );
        if ($sectionId === null || $sectionId === false) {
            return false;
        }
        // Timed by section: only the open section, or one just closed.
        if (!SectionClock::accepts($id, (int)$sectionId)) {
            return false;
        }

        // MariaDB applies these assignments left to right, so client_seq
        // must be the last one: every test before it compares against
        // the stored number, not the one just written.
        Db::run(
            'INSERT INTO attempt_answers
                 (attempt_id, question_id, answer_value, is_marked, is_visited,
                  answered_at, client_seq, time_spent_sec, confidence)
             VALUES (?,?,?,?,?,NOW(),?,?,?)
             ON DUPLICATE KEY UPDATE
                 answer_value   = IF(VALUES(client_seq) >= client_seq, VALUES(answer_value), answer_value),
                 is_marked      = IF(VALUES(client_seq) >= client_seq, VALUES(is_marked), is_marked),
                 confidence     = IF(VALUES(client_seq) >= client_seq, VALUES(confidence), confidence),
                 is_visited     = GREATEST(is_visited, VALUES(is_visited)),
                 answered_at    = IF(VALUES(client_seq) >= client_seq, NOW(), answered_at),
                 time_spent_sec = GREATEST(time_spent_sec, VALUES(time_spent_sec)),
                 client_seq     = GREATEST(client_seq, VALUES(client_seq))',
            [
                $id, $questionId, $answer === '' ? null : $answer,
                $marked ? 1 : 0, $visited ? 1 : 0,
                max(0, $seq), max(0, min($timeSpent, 86400)), $confidence,
            ]
        );

        return true;
    }

    public static function isOver(array $attempt): bool
    {
        return $attempt['status'] !== 'in_progress'
            || ($attempt['deadline_at'] && strtotime($attempt['deadline_at']) <= time());
    }

    /** Open, or closed by the clock no more than GRACE_SECONDS ago. */
    public static function acceptsAnswers(array $attempt): bool
    {
        if ($attempt['status'] !== 'in_progress') {
            return false;
        }
        return !$attempt['deadline_at']
            || strtotime($attempt['deadline_at']) + self::GRACE_SECONDS > time();
    }

    /** Ran out of time, as opposed to being handed in. */
    public static function timeIsUp(array $attempt): bool
    {
        return $attempt['deadline_at'] && strtotime($attempt['deadline_at']) <= time();
    }

    /** The browser's count of how often the test screen was left. */
    public static function recordTabSwitches(int $id, int $count): void
    {
        Db::run(
            "UPDATE quiz_attempts SET tab_switches = GREATEST(tab_switches, ?)
              WHERE id = ? AND status = 'in_progress'",
            [max(0, min($count, 10000)), $id]
        );
    }

    private static ?bool $strictReady = null;

    /** Is strict mode there (migration 080)? */
    public static function strictReady(): bool
    {
        if (self::$strictReady === null) {
            try {
                self::$strictReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quiz_attempts' AND COLUMN_NAME = 'fullscreen_exits'");
            } catch (PDOException $e) {
                self::$strictReady = false;
            }
        }
        return self::$strictReady;
    }

    /** Whether a paper is sat in strict mode: its pattern says so (decision F60). */
    public static function isStrict(array $attempt): bool
    {
        return self::strictReady() && !empty($attempt['pattern_id'])
            && (bool)Db::value('SELECT strict_mode FROM exam_patterns WHERE id = ?', [(int)$attempt['pattern_id']]);
    }

    /** The browser's count of how often a strict paper left full screen. Never read by marking. */
    public static function recordFullscreenExits(int $id, int $count): void
    {
        if (!self::strictReady()) {
            return;
        }
        Db::run(
            "UPDATE quiz_attempts SET fullscreen_exits = GREATEST(fullscreen_exits, ?)
              WHERE id = ? AND status = 'in_progress'",
            [max(0, min($count, 10000)), $id]
        );
    }

    public static function secondsLeft(array $attempt): int
    {
        if (!$attempt['deadline_at']) {
            return 0;
        }
        return max(0, strtotime($attempt['deadline_at']) - time());
    }

    /**
     * Mark the whole paper and close the attempt.
     * Safe to call twice; the second call is a no-op.
     */
    public static function submit(int $id, bool $auto = false): void
    {
        $attempt = self::find($id);
        if (!$attempt) {
            throw new RuntimeException('That attempt no longer exists.');
        }
        if ($attempt['status'] !== 'in_progress') {
            return;
        }

        $questions = self::questions($id, true);
        $answers   = self::answers($id);

        $score = 0.0;
        $tally = ['correct' => 0, 'partial' => 0, 'wrong' => 0, 'attempted' => 0];
        $keepKey = Rescore::ready();

        Db::begin();
        try {
            foreach ($questions as $q) {
                $given = $answers[(int)$q['id']]['answer_value'] ?? null;
                // A written answer may be photos alone (lib/TeacherTest.php).
                if ($q['question_type'] === 'subjective') {
                    $q['has_files'] = TeacherTest::hasFiles($id, (int)$q['id']);
                }
                $mark  = Scorer::mark($q, $q, $given);

                $score += $mark['marks'];
                if ($mark['result'] !== Scorer::UNATTEMPTED) {
                    $tally['attempted']++;
                }
                if (isset($tally[$mark['result']])) {
                    $tally[$mark['result']]++;
                }

                // The key it was marked with, so the result shows that one
                // even if the question's key is changed later (migration 079).
                if ($keepKey) {
                    Db::run(
                        'INSERT INTO attempt_answers
                             (attempt_id, question_id, answer_value, marks_awarded, result, marked_key)
                         VALUES (?,?,?,?,?,?)
                         ON DUPLICATE KEY UPDATE
                             marks_awarded = VALUES(marks_awarded),
                             result        = VALUES(result),
                             marked_key    = VALUES(marked_key)',
                        [$id, (int)$q['id'], $given, $mark['marks'], $mark['result'], Rescore::keyOf($q)]
                    );
                    continue;
                }
                Db::run(
                    'INSERT INTO attempt_answers
                         (attempt_id, question_id, answer_value, marks_awarded, result)
                     VALUES (?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE
                         marks_awarded = VALUES(marks_awarded),
                         result        = VALUES(result)',
                    [$id, (int)$q['id'], $given, $mark['marks'], $mark['result']]
                );
            }

            Db::update('quiz_attempts', [
                'status'          => $auto ? 'expired' : 'submitted',
                'submitted_at'    => date('Y-m-d H:i:s'),
                'score'           => $score,
                'correct_count'   => $tally['correct'],
                'partial_count'   => $tally['partial'],
                'wrong_count'     => $tally['wrong'],
                'attempted_count' => $tally['attempted'],
            ], 'id = ?', [$id]);

            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        self::mailResult($id);
        // Badges (migration 082); Badges::check() never throws.
        $sid = (int)Db::value('SELECT student_id FROM quiz_attempts WHERE id = ?', [$id]);
        if ($sid > 0) {
            Badges::check($sid);
        }
    }

    /**
     * Add a closed paper up again from its stored marks, after a teacher
     * marked a written answer (TeacherTest::check()). Every question has a
     * row since submit(), each with the marks Scorer gave it.
     */
    public static function recount(int $id): void
    {
        $t = Db::one("SELECT COALESCE(SUM(marks_awarded), 0) AS score,
                             SUM(result = 'correct') AS c, SUM(result = 'partial') AS p, SUM(result = 'wrong') AS w,
                             SUM(result <> 'unattempted') AS att
                        FROM attempt_answers WHERE attempt_id = ?", [$id]);
        Db::update('quiz_attempts', [
            'score' => (float)$t['score'], 'correct_count' => (int)$t['c'], 'partial_count' => (int)$t['p'],
            'wrong_count' => (int)$t['w'], 'attempted_count' => (int)$t['att'],
        ], "id = ? AND status <> 'in_progress'", [$id]);
    }

    /**
     * The result by email, after every paper (owner's request): to an
     * account's email, or with a guest's result link. Not while the
     * institute hides results. A mail that cannot be queued never stops
     * the paper being closed.
     */
    private static function mailResult(int $id): void
    {
        try {
            if (get_setting('show_result_to_student') !== '1' || !Notify::canLink()) {
                return;
            }
            $a = self::find($id);
            // The daily revision set and a student's own DPP are not tests; they
            // send nothing. A class test's result goes out when its teacher publishes it.
            if (!$a || in_array($a['mode'], ['daily', 'dpp'], true) || !empty($a['result_hidden'])) {
                return;
            }
            empty($a['student_id']) ? ResultLink::ensure($a) : Notify::testResult($a);
        } catch (Throwable $e) {
            error_log('result email for attempt ' . $id . ': ' . $e->getMessage());
        }
    }

    /** "8 out of 12: 3 correct, 1 wrong, 2 skipped." for the result emails. */
    public static function scoreLine(array $a): string
    {
        $n = static fn($v): string => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
        $skipped = max(0, (int)$a['total_questions'] - (int)$a['attempted_count']);
        return 'You scored ' . $n($a['score']) . ' out of ' . $n($a['max_score']) . ': '
            . (int)$a['correct_count'] . ' correct'
            . ((int)$a['partial_count'] ? ', ' . (int)$a['partial_count'] . ' partly right' : '')
            . ', ' . (int)$a['wrong_count'] . ' wrong, ' . $skipped . ' skipped.';
    }

    /**
     * The breakdown shown under a result: by section, by chapter, time,
     * and for a mock its standing among everyone who sat it.
     *
     * Built from the marked rows, never re-marked, so it always agrees
     * with the total at the top of the page.
     */
    public static function report(array $attempt, array $questions, array $answers): array
    {
        $blank = ['total' => 0, 'attempted' => 0, 'correct' => 0, 'partial' => 0,
                  'wrong' => 0, 'skipped' => 0, 'marks' => 0.0, 'max' => 0.0, 'time' => 0];
        $sections = [];
        $chapters = [];
        // By topic too, for the questions that have one (migration 061).
        $topics   = [];
        // And by subject (1.98.0), shown when a paper has more than one.
        $subjects = [];
        $spent    = 0;

        foreach ($questions as $q) {
            $a      = $answers[(int)$q['id']] ?? [];
            $result = $a['result'] ?? Scorer::UNATTEMPTED;
            $marks  = (float)($a['marks_awarded'] ?? 0);
            $time   = (int)($a['time_spent_sec'] ?? 0);
            $spent += $time;

            $sk = (int)($q['section_id'] ?? 0);
            $ck = (string)($q['chapter_name'] ?? 'Other');
            $sections[$sk] ??= ['name' => $q['section_name'] ?? 'Questions'] + $blank;
            $chapters[$ck] ??= ['name' => $ck] + $blank;
            $tk = (string)($q['topic_name'] ?? '');
            if ($tk !== '') {
                $topics[$tk] ??= ['name' => $tk, 'chapter' => $ck] + $blank;
            }

            $jk = (string)($q['subject_name'] ?? '');
            $rows = [&$sections[$sk], &$chapters[$ck]];
            if ($tk !== '') {
                $rows[] = &$topics[$tk];
            }
            if ($jk !== '') {
                $subjects[$jk] ??= ['name' => $jk] + $blank;
                $rows[] = &$subjects[$jk];
            }
            foreach ($rows as &$row) {
                $row['total']++;
                $row['marks'] += $marks;
                $row['max']   += (float)($q['marks_correct'] ?? 0);
                $row['time']  += $time;
                if ($result === Scorer::UNATTEMPTED) {
                    $row['skipped']++;
                } else {
                    $row['attempted']++;
                    if (isset($row[$result])) {
                        $row[$result]++;
                    }
                }
            }
            unset($row, $rows);
        }

        // Where the marks went. Each wrong or part-right answer is put in
        // one bucket: a guess the student said was a guess; a rush, much
        // quicker than their own average; otherwise a real gap. "Lost" is
        // what full marks would have given, so a −1 counts as 5 lost.
        $attemptedTimes = [];
        foreach ($questions as $q) {
            $a = $answers[(int)$q['id']] ?? [];
            if (($a['result'] ?? Scorer::UNATTEMPTED) !== Scorer::UNATTEMPTED && (int)($a['time_spent_sec'] ?? 0) > 0) {
                $attemptedTimes[] = (int)$a['time_spent_sec'];
            }
        }
        $avgTime  = $attemptedTimes ? array_sum($attemptedTimes) / count($attemptedTimes) : 0;
        $buckets  = ['guess' => [0, 0.0], 'rushed' => [0, 0.0], 'concept' => [0, 0.0]];
        $guesses  = ['count' => 0, 'right' => 0, 'net' => 0.0];
        foreach ($questions as $q) {
            $a      = $answers[(int)$q['id']] ?? [];
            $result = $a['result'] ?? Scorer::UNATTEMPTED;
            $marks  = (float)($a['marks_awarded'] ?? 0);
            $conf   = $a['confidence'] ?? null;
            if ($conf === 'guess' && $result !== Scorer::UNATTEMPTED) {
                $guesses['count']++;
                $guesses['net'] += $marks;
                if ($result === 'correct') {
                    $guesses['right']++;
                }
            }
            if ($result !== 'wrong' && $result !== 'partial') {
                continue;
            }
            $lost = (float)($q['marks_correct'] ?? 0) - $marks;
            $time = (int)($a['time_spent_sec'] ?? 0);
            $key  = $conf === 'guess' ? 'guess'
                : (($avgTime > 0 && $time > 0 && $time < max(10, 0.4 * $avgTime)) ? 'rushed' : 'concept');
            $buckets[$key][0]++;
            $buckets[$key][1] += $lost;
        }

        // Weakest first: the chapter (and topic) to go back to is the useful line.
        $weakest = static function (array $x, array $y): int {
            $ax = $x['attempted'] ? $x['correct'] / $x['attempted'] : -1;
            $ay = $y['attempted'] ? $y['correct'] / $y['attempted'] : -1;
            return $ax <=> $ay ?: strcmp($x['name'], $y['name']);
        };
        $chapters = array_values($chapters);
        usort($chapters, $weakest);
        $topics = array_values($topics);
        usort($topics, $weakest);
        $subjects = array_values($subjects);
        usort($subjects, $weakest);

        $start = strtotime((string)$attempt['started_at']);
        $end   = strtotime((string)($attempt['submitted_at'] ?? '')) ?: time();
        if (!empty($attempt['deadline_at'])) {
            $end = min($end, strtotime((string)$attempt['deadline_at']));
        }

        $rank = null;
        // A mock paper ranks among its pattern's sitters; a class test among
        // its own (each has a pattern of its own).
        if (in_array($attempt['mode'], ['mock', 'teacher'], true) && !empty($attempt['pattern_id'])) {
            $row = Db::one(
                "SELECT COUNT(*) AS total,
                        SUM(score > ?)  AS better,
                        SUM(score <= ?) AS at_or_below
                   FROM quiz_attempts
                  WHERE pattern_id = ? AND mode = ? AND status <> 'in_progress'",
                [(float)$attempt['score'], (float)$attempt['score'], (int)$attempt['pattern_id'], (string)$attempt['mode']]
            );
            $total = (int)($row['total'] ?? 0);
            // One sitter is not a ranking.
            if ($total >= 2) {
                $rank = [
                    'rank'       => (int)$row['better'] + 1,
                    'total'      => $total,
                    'percentile' => round(100 * (int)$row['at_or_below'] / $total, 1),
                ];
            }
        }

        return [
            'sections' => array_values($sections),
            'chapters' => $chapters,
            'topics'   => $topics,
            'subjects' => $subjects,
            'taken'    => max(0, $end - $start),
            'spent'    => $spent,
            'rank'     => $rank,
            'lost'     => $buckets,
            'guesses'  => $guesses,
        ];
    }

    /** Close anything whose clock ran out while nobody was looking. */
    public static function expireStale(): void
    {
        // Left alone through the grace window, which may still be
        // bringing in the last answers from a phone on bad data.
        $stale = Db::all(
            "SELECT id FROM quiz_attempts
              WHERE status = 'in_progress'
                AND deadline_at IS NOT NULL
                AND deadline_at < NOW() - INTERVAL ? SECOND
              LIMIT 20",
            [self::GRACE_SECONDS]
        );
        foreach ($stale as $row) {
            try {
                self::submit((int)$row['id'], true);
            } catch (Throwable $e) {
                error_log('Auto-submit failed for attempt ' . $row['id']
                    . ': ' . $e->getMessage());
            }
        }
    }
}
