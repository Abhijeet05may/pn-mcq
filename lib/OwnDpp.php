<?php

declare(strict_types=1);

/**
 * A student's own DPP written by the AI (2.8.0, migration 098; owner's
 * request of 11 Dec 2026).
 *
 * The student picks a chapter of their course (a topic if they like), the
 * level, how many questions and the kinds. The AI writes them in the same
 * pipeline as a teacher's DPP (`Dpp::writeNext()`), and a second model
 * solves each one without its key (`Dpp::check()`): **only the questions
 * both agree on are kept**; the others are dropped and written again while
 * calls are left. Nobody reads them before the student does, so this is the
 * guard. The kept ones become the student's own private copies in
 * `questions` (source 'dpp', is_active 0: `Question::bankSql()` leaves
 * them out of every bank page and no picker deals them) and the student
 * sits them at once as a paper of mode 'dpp' (`Attempt::startDpp()`),
 * marked by the course's practice pattern; the result shows at once.
 *
 * The draft waits in the session (`$_SESSION['own_dpp']`, rule 9), stepped
 * by the browser one model call at a time (student/dpp_make.php). How many a
 * day is the Feature access value `own_dpp`, counted when a DPP is started
 * (`ai_usage` 'owndpp:<id>'), so an abandoned draft still counts. It does
 * not use the student's AI teacher answers. Not a test for "tests a day"
 * (`Access::testsUsed()`), no result email, never retried (its questions
 * are not active), never reported to the bank.
 */
final class OwnDpp
{
    /** The lengths a student may choose. */
    public const COUNTS = [5, 10, 15];
    /** Fewer questions both models agree on than this, and no DPP is made. */
    public const MIN_KEPT = 3;
    /** A draft untouched this long is thrown away. */
    public const DRAFT_MINUTES = 30;

    private const SESSION = 'own_dpp';

    private static ?bool $ready = null;

    /** Migration 098 has run here. */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                $type = (string)Db::value("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quiz_attempts' AND COLUMN_NAME = 'mode'");
                self::$ready = str_contains($type, "'dpp'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** The day's limit for this student: null no limit, 0 none. */
    public static function limit(int $sid): ?int
    {
        return Access::value('own_dpp', ['id' => $sid]);
    }

    /**
     * Why this student cannot make their own DPP at all, or null. A day's
     * limit used up is not this: the page shows it and says when.
     */
    public static function whyNot(?int $sid): ?string
    {
        if (!self::ready() || !Features::on('own_dpp')) {
            return 'Making your own DPP is not available.';
        }
        if (!$sid) {
            return 'Sign in to make your own DPP.';
        }
        [$provider] = AiGenerator::generatorModel();
        if (Ai::apiKey($provider) === null) {
            return 'The AI is not set up on this site yet.';
        }
        if (self::limit($sid) === 0) {
            return 'Your account does not include making your own DPP.';
        }
        return null;
    }

    public static function offered(?int $sid): bool
    {
        return self::whyNot($sid) === null;
    }

    public static function usedToday(int $sid): int
    {
        return AiClient::itemsToday('owndpp:' . $sid);
    }

    /** DPPs left today, or null for no limit. */
    public static function leftToday(int $sid): ?int
    {
        $limit = self::limit($sid);
        return $limit === null ? null : max(0, $limit - self::usedToday($sid));
    }

    /** The course a student makes DPPs for by default: the one the daily set uses. */
    public static function course(int $sid): string
    {
        $exam = DailySet::exam($sid);
        $offered = Exams::offered();
        return in_array($exam, $offered, true) ? $exam : (string)($offered[0] ?? '');
    }

    /** The chapters of a course (its own and those of banks it offers), visible ones, with their subject. */
    public static function chapters(string $course): array
    {
        if ($course === '') {
            return [];
        }
        $params = [];
        return Subject::chapters(ExamBank::sqlIn($course, 'c.category', $params) . ' AND c.is_visible = 1', $params);
    }

    /** The chapter, when it is one of the course's. */
    private static function chapter(string $course, int $id): ?array
    {
        foreach (self::chapters($course) as $c) {
            if ((int)$c['id'] === $id) {
                return $c;
            }
        }
        return null;
    }

    /** The practice pattern a DPP of this course is marked by. */
    public static function pattern(string $course): ?array
    {
        return Pattern::resolvePracticePattern($course) ?? Pattern::byCode(Pattern::PRACTICE_CODE);
    }

    /** The kinds of question the course's practice pattern marks, of the kinds a DPP can have. */
    public static function kinds(string $course): array
    {
        $pattern = self::pattern($course);
        if (!$pattern) {
            return [];
        }
        $have = array_unique(array_column(Pattern::sections((int)$pattern['id']), 'question_type'));
        return array_values(array_filter(array_keys(Dpp::TYPES), static fn($t) => in_array($t, $have, true)));
    }

    // ---- the draft -------------------------------------------------------------------

    /** The student's draft in this session, or null. */
    public static function draft(int $sid): ?array
    {
        $d = $_SESSION[self::SESSION] ?? null;
        if (!is_array($d) || (int)($d['student_id'] ?? 0) !== $sid) {
            return null;
        }
        if ((int)$d['touched'] < time() - self::DRAFT_MINUTES * 60) {
            unset($_SESSION[self::SESSION]);
            return null;
        }
        return $d;
    }

    public static function cancel(): void
    {
        unset($_SESSION[self::SESSION]);
    }

    /**
     * Start a draft from the form. Counts against the day at once.
     *
     * @throws InvalidArgumentException with a message for the form
     */
    public static function start(int $sid, array $in): void
    {
        if (($why = self::whyNot($sid)) !== null) {
            throw new InvalidArgumentException($why);
        }
        if (AiTutor::testBlock($sid) !== null) {
            throw new InvalidArgumentException('You have a test running. Hand it in first, then make your DPP.');
        }
        $left = self::leftToday($sid);
        if ($left !== null && $left < 1) {
            throw new InvalidArgumentException('You have made all your DPPs for today. Make the next one tomorrow.');
        }
        $course = (string)($in['course'] ?? '');
        if (!in_array($course, Exams::offered(), true)) {
            throw new InvalidArgumentException('Choose your course.');
        }
        $chapter = self::chapter($course, (int)($in['chapter_id'] ?? 0));
        if (!$chapter) {
            throw new InvalidArgumentException('Choose a chapter.');
        }
        $topicId = (int)($in['topic_id'] ?? 0);
        $topic = null;
        if ($topicId > 0) {
            $topic = Db::value('SELECT name FROM topics WHERE id = ? AND chapter_id = ?', [$topicId, (int)$chapter['id']]);
            if (!$topic) {
                throw new InvalidArgumentException('Choose a topic of that chapter.');
            }
        }
        $level = (string)($in['level'] ?? 'mix');
        if (!isset(Dpp::LEVELS[$level])) {
            throw new InvalidArgumentException('Choose the level.');
        }
        $count = (int)($in['count'] ?? 0);
        if (!in_array($count, self::COUNTS, true)) {
            throw new InvalidArgumentException('Choose how many questions.');
        }
        $types = array_values(array_intersect(self::kinds($course), array_map('strval', (array)($in['types'] ?? []))));
        if (!$types) {
            throw new InvalidArgumentException('Tick at least one kind of question.');
        }
        AiClient::countItems('owndpp:' . $sid, 1);
        $_SESSION[self::SESSION] = [
            'student_id' => $sid,
            'course' => $course,
            'chapter_id' => (int)$chapter['id'],
            'chapter_name' => (string)$chapter['name'],
            'subject_name' => (string)($chapter['subject_name'] ?? ''),
            'category' => (string)$chapter['category'],
            'topic_id' => $topicId ?: null,
            'topic_name' => $topic !== null ? (string)$topic : null,
            'level' => $level,
            'want_count' => $count,
            'types' => implode(',', $types),
            'notes' => null,
            'items' => [],
            'dropped' => [],
            'calls' => 0,
            'error' => null,
            'touched' => time(),
        ];
    }

    /** Where a draft stands, for its page and script. */
    public static function progress(array $d): array
    {
        $kept = count(array_filter($d['items'], static fn($i) => $i['review_status'] === 'agree'));
        $waiting = count(array_filter($d['items'], static fn($i) => $i['review_status'] === 'waiting'));
        $want = (int)$d['want_count'];
        $label = $waiting > 0
            ? 'Checking each question (' . $kept . ' of ' . $want . ' ready)'
            : ($kept >= $want ? 'Your DPP is ready' : 'Writing questions (' . $kept . ' of ' . $want . ' ready)');
        return ['kept' => $kept, 'want' => $want, 'label' => $label,
            'percent' => min(99, (int)round(100 * ($kept + 0.4 * $waiting) / max(1, $want))), 'error' => $d['error']];
    }

    /** At most this many model calls for a DPP: a review per question and replacements. */
    private static function maxCalls(array $d): int
    {
        return 2 * (int)$d['want_count'] + 4;
    }

    /**
     * One model call on the student's draft: check the next question
     * waiting, else write more while fewer than wanted are kept. When enough
     * are kept, or the calls are spent with at least MIN_KEPT kept, the DPP
     * is made and the paper started.
     *
     * @return array{done:bool, attempt_id:?int, failed:bool, kept:int, want:int, label:string, percent:int, error:?string}
     */
    public static function step(array $student): array
    {
        $sid = (int)($student['id'] ?? 0);
        $d = self::draft($sid);
        if (!$d) {
            throw new InvalidArgumentException('There is no DPP being made. Start again.');
        }
        $kept = array_values(array_filter($d['items'], static fn($i) => $i['review_status'] === 'agree'));
        $waitingKey = null;
        foreach ($d['items'] as $k => $it) {
            if ($it['review_status'] === 'waiting') {
                $waitingKey = $k;
                break;
            }
        }
        $want = (int)$d['want_count'];
        $spent = (int)$d['calls'] >= self::maxCalls($d);

        if ($waitingKey !== null && !$spent) {
            $c = Dpp::check($d, $d['items'][$waitingKey]);
            $d['calls']++;
            if ($c['review_status'] === 'agree') {
                $d['items'][$waitingKey]['review_status'] = 'agree';
            } else {
                // Not both sure: thrown away, never shown, and not written again.
                $d['dropped'][] = (string)$d['items'][$waitingKey]['question'];
                unset($d['items'][$waitingKey]);
                $d['items'] = array_values($d['items']);
            }
            $d['error'] = null;
        } elseif (count($kept) < $want && !$spent) {
            $avoid = array_merge(array_column($d['items'], 'question'), $d['dropped']);
            [$rows, $res] = Dpp::writeNext($d, $d['items'], $avoid);
            $d['calls']++;
            if ($rows === null) {
                $d['error'] = 'The AI did not answer. It tries again.';
            } else {
                foreach ($rows as $r) {
                    $d['items'][] = $r;
                }
                $d['error'] = $rows ? null : 'The AI\'s questions did not pass the checks. It tries again.';
            }
        } else {
            return self::finish($student, $d);
        }
        $d['touched'] = time();
        $_SESSION[self::SESSION] = $d;
        $p = self::progress($d);
        // Enough kept and nothing waiting: make it on the next press.
        return ['done' => false, 'attempt_id' => null, 'failed' => false] + $p;
    }

    /** Make the DPP from the kept questions and start its paper; or give up with too few. */
    private static function finish(array $student, array $d): array
    {
        $kept = array_values(array_filter($d['items'], static fn($i) => $i['review_status'] === 'agree'));
        $kept = array_slice($kept, 0, (int)$d['want_count']);
        unset($_SESSION[self::SESSION]);
        if (count($kept) < self::MIN_KEPT) {
            return ['done' => true, 'attempt_id' => null, 'failed' => true, 'kept' => count($kept), 'want' => (int)$d['want_count'],
                'label' => 'The AI could not write enough questions it was sure of.', 'percent' => 100,
                'error' => 'The AI could not write enough questions that a second AI agreed with. Try another chapter or level.'];
        }
        $pattern = self::pattern((string)$d['course']);
        if (!$pattern) {
            throw new RuntimeException('Practice is not set up yet.');
        }
        $sectionOf = [];
        $sections = Pattern::sections((int)$pattern['id']);
        foreach ($sections as $s) {
            $sectionOf[(string)$s['question_type']] ??= (int)$s['id'];
        }
        $first = (int)($sections[0]['id'] ?? 0);
        $topicCol = Question::topicReady() && !empty($d['topic_id']);
        $ids = [];
        $picked = [];
        try {
            foreach ($kept as $row) {
                $text = $row['question'] . ' ' . $row['solution'] . ' ' . implode(' ', [$row['option1'], $row['option2'], $row['option3'], $row['option4']]);
                $id = Db::insert('questions', [
                    'chapter_id' => (int)$d['chapter_id'],
                    'category' => (string)$d['category'],
                    'question_type' => $row['question_type'],
                    'question' => $row['question'],
                    'option1' => $row['option1'], 'option2' => $row['option2'], 'option3' => $row['option3'], 'option4' => $row['option4'],
                    'correct_options' => $row['correct_options'],
                    'numerical_answer' => $row['numerical_answer'],
                    'numerical_tolerance' => $row['numerical_tolerance'] ?? 0,
                    'difficulty' => $row['difficulty'],
                    'is_active' => 0,
                    'solution' => $row['solution'],
                    'has_latex' => str_contains($text, '$') || str_contains($text, '\\(') ? 1 : 0,
                    'source' => 'dpp',
                ] + ($topicCol ? ['topic_id' => (int)$d['topic_id']] : []));
                $ids[] = $id;
                $picked[] = ['question_id' => $id, 'section_id' => $sectionOf[(string)$row['question_type']] ?? $first];
            }
            $attemptId = Attempt::startDpp($student, $pattern, $picked, (int)$d['chapter_id'], (string)$d['course']);
        } catch (Throwable $e) {
            // Nothing half made: the copies go with the failed start.
            if ($ids) {
                Db::run('DELETE FROM questions WHERE id IN (' . implode(',', array_map('intval', $ids)) . ") AND source = 'dpp'");
            }
            throw $e;
        }
        return ['done' => true, 'attempt_id' => $attemptId, 'failed' => false, 'kept' => count($kept), 'want' => (int)$d['want_count'],
            'label' => 'Your DPP is ready', 'percent' => 100, 'error' => null];
    }

    // ---- the student's list -----------------------------------------------------------

    /** The student's own DPPs, newest first, with what the result page would show. */
    public static function forStudent(int $sid, int $limit = 30): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all(
            "SELECT a.id, a.status, a.started_at, a.submitted_at, a.total_questions, a.score, a.max_score, a.result_hidden, a.deadline_at,
                    a.chapter_id, c.name AS chapter_name
               FROM quiz_attempts a LEFT JOIN chapters c ON c.id = a.chapter_id
              WHERE a.student_id = ? AND a.mode = 'dpp'
              ORDER BY a.id DESC LIMIT " . max(1, min($limit, 200)),
            [$sid]
        );
    }
}
