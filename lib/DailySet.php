<?php
/**
 * The daily revision set (migration 029, owner's request): ten questions a
 * day for a signed-in student, each marked and explained the moment it is
 * answered. Not a test: no clock, not counted against "tests", no result
 * email.
 *
 * What goes in: up to five of the student's own mistakes from before today
 * (oldest first, so a mistake comes back after a while), then questions
 * from their weakest chapters of the exam they prepare for.
 *
 * The one place answers reach the browser before a paper closes, and only
 * after the answer to that question is locked: answer() stores it, refuses
 * a second answer, marks it with Scorer and only then returns the key and
 * the solution of that one question.
 */
declare(strict_types=1);

final class DailySet
{
    /** Mistakes from earlier days in one set, at most. */
    public const MISTAKES = 5;

    /** Whether this person may have a daily set at all. */
    public static function available(?array $who = null): bool
    {
        $who ??= $_SESSION['student'] ?? [];
        return (int)($who['id'] ?? 0) > 0
            && get_setting('show_result_to_student') === '1'
            && Access::allows('daily_set', $who);
    }

    /** Today's set for this student, open or done, or null. */
    public static function today(int $studentId): ?array
    {
        return Db::one(
            "SELECT * FROM quiz_attempts WHERE student_id = ? AND mode = 'daily' AND started_at >= CURDATE()
              ORDER BY id DESC LIMIT 1",
            [$studentId]
        ) ?: null;
    }

    /** The exam the set is drawn from: the student's course, else their latest paper's, else the first offered. */
    public static function exam(int $studentId): string
    {
        $offered = Exams::offered();
        $course = (string)Db::value('SELECT course FROM students WHERE id = ?', [$studentId]);
        if (in_array($course, $offered, true)) {
            return $course;
        }
        $last = (string)Db::value(
            "SELECT category FROM quiz_attempts WHERE student_id = ? AND category IS NOT NULL AND category <> ''
              ORDER BY id DESC LIMIT 1",
            [$studentId]
        );
        return in_array($last, $offered, true) ? $last : (string)($offered[0] ?? '');
    }

    /**
     * Mistakes to bring back: still wrong, not ticked as understood, last met
     * before today, oldest first, each with the section it was marked under.
     *
     * @return list<array{question_id:int,section_id:int}>
     */
    public static function mistakes(int $studentId, int $max = self::MISTAKES): array
    {
        $rows = array_filter(Notebook::items($studentId, 'mistakes', null, 500),
            static fn(array $r): bool => (string)$r['last_at'] !== '' && strtotime((string)$r['last_at']) < strtotime('today'));
        uasort($rows, static fn(array $a, array $b): int => strcmp((string)$a['last_at'], (string)$b['last_at']));
        $out = [];
        foreach (array_keys($rows) as $qid) {
            $sec = Db::value(
                "SELECT aq.section_id FROM attempt_questions aq
                   JOIN quiz_attempts a ON a.id = aq.attempt_id
                   JOIN exam_sections s ON s.id = aq.section_id
                   JOIN questions q ON q.id = aq.question_id AND q.is_active = 1
                  WHERE a.student_id = ? AND aq.question_id = ?
                  ORDER BY a.id DESC LIMIT 1",
                [$studentId, $qid]
            );
            if ($sec) {
                $out[] = ['question_id' => (int)$qid, 'section_id' => (int)$sec];
            }
            if (count($out) >= $max) {
                break;
            }
        }
        return $out;
    }

    /**
     * The student's weakest chapters the exam offers: lowest share right,
     * among chapters with three answers or more.
     *
     * @return array<int,string> id => name
     */
    public static function weakChapters(int $studentId, string $exam, int $max = 3): array
    {
        if ($exam === '') {
            return [];
        }
        $params = [$studentId];
        $inSql = ExamBank::sqlIn($exam, 'c.category', $params);
        $out = [];
        foreach (Db::all(
            "SELECT c.id, c.name, COUNT(*) AS n, SUM(aa.result = 'correct') AS ok
               FROM attempt_answers aa
               JOIN quiz_attempts a ON a.id = aa.attempt_id
               JOIN questions q     ON q.id = aa.question_id
               JOIN chapters c      ON c.id = q.chapter_id AND c.is_visible = 1
              WHERE a.student_id = ? AND a.status <> 'in_progress' AND aa.result <> 'unattempted' AND " . Attempt::shownSql('a') . "
                AND $inSql
              GROUP BY c.id, c.name
             HAVING n >= 3
              ORDER BY SUM(aa.result = 'correct') / COUNT(*) ASC, n DESC
              LIMIT " . (int)$max,
            $params
        ) as $r) {
            $out[(int)$r['id']] = (string)$r['name'];
        }
        return $out;
    }

    /** What today's set would hold, for the page before it starts. */
    public static function plan(int $studentId): array
    {
        $exam = self::exam($studentId);
        return [
            'exam'     => $exam,
            'mistakes' => count(self::mistakes($studentId)),
            'weak'     => self::weakChapters($studentId, $exam),
        ];
    }

    /** Today's set, made now if there is none. @return int attempt id */
    public static function start(array $student): int
    {
        $sid = (int)($student['id'] ?? 0);
        if ($sid <= 0 || !self::available($student)) {
            throw new RuntimeException('The daily revision set is not open on your account.');
        }
        if ($today = self::today($sid)) {
            return (int)$today['id'];
        }
        $exam = self::exam($sid);
        if ($exam === '') {
            throw new RuntimeException('There are no questions to revise yet.');
        }
        return Attempt::startDaily($student, $exam, self::mistakes($sid), array_keys(self::weakChapters($sid, $exam)));
    }

    /** "3", "1,3" or "4.25" from what the browser sent, or null when it is not an answer. */
    public static function cleanAnswer(array $question, string $raw): ?string
    {
        $raw = trim($raw);
        if ($question['question_type'] === 'numerical') {
            return is_numeric($raw) && strlen($raw) <= 20 ? $raw : null;
        }
        $have = array_keys(question_options($question));
        if ((int)$question['options_in_figure'] === 1) {
            $have = [1, 2, 3, 4];
        }
        $picked = array_values(array_unique(array_filter(parse_options($raw), static fn(int $n): bool => in_array($n, $have, true))));
        sort($picked);
        if (!$picked || ($question['question_type'] !== 'multiple' && count($picked) !== 1)) {
            return null;
        }
        return implode(',', $picked);
    }

    /**
     * Lock and mark one answer, then tell what was right.
     *
     * @return array{result:string,marks:float,answer:string,key:array,numerical:?string,solution:?string,solution_image:?string,done:bool}
     */
    public static function answer(int $studentId, int $attemptId, int $questionId, string $raw, int $seconds = 0): array
    {
        $attempt = Attempt::find($attemptId);
        if (!$attempt || (int)$attempt['student_id'] !== $studentId || $attempt['mode'] !== 'daily') {
            throw new RuntimeException('That revision set is not yours.');
        }
        $q = self::question($attemptId, $questionId);
        if (!$q) {
            throw new RuntimeException('That question is not in this set.');
        }
        $stored = Db::one('SELECT answer_value, result FROM attempt_answers WHERE attempt_id = ? AND question_id = ?', [$attemptId, $questionId]);
        if ($stored && $stored['answer_value'] !== null && $stored['answer_value'] !== '') {
            // Already answered: the same reveal again, never a second try.
            return self::reveal($attempt, $q, (string)$stored['answer_value']);
        }
        if (!Attempt::acceptsAnswers($attempt)) {
            throw new RuntimeException('Today\'s set has closed. A new one is ready tomorrow.');
        }
        $answer = self::cleanAnswer($q, $raw);
        if ($answer === null) {
            throw new RuntimeException('Choose an answer first.');
        }
        Attempt::saveAnswer($attemptId, $questionId, $answer, false, true, 1, $seconds);
        $mark = Scorer::mark($q, $q, $answer);
        Db::run('UPDATE attempt_answers SET marks_awarded = ?, result = ? WHERE attempt_id = ? AND question_id = ?',
            [$mark['marks'], $mark['result'], $attemptId, $questionId]);

        $left = (int)Db::value(
            "SELECT COUNT(*) FROM attempt_questions aq
               LEFT JOIN attempt_answers aa ON aa.attempt_id = aq.attempt_id AND aa.question_id = aq.question_id
              WHERE aq.attempt_id = ? AND (aa.answer_value IS NULL OR aa.answer_value = '')",
            [$attemptId]
        );
        if ($left === 0) {
            Attempt::submit($attemptId);
        }
        return self::reveal(Attempt::find($attemptId) ?? $attempt, $q, $answer);
    }

    /** One question of a set, with its key and section rules (server side only). */
    public static function question(int $attemptId, int $questionId): ?array
    {
        foreach (Attempt::questions($attemptId, true) as $q) {
            if ((int)$q['id'] === $questionId) {
                return $q;
            }
        }
        return null;
    }

    /** What the browser may see once an answer is locked. */
    public static function reveal(array $attempt, array $q, string $answer): array
    {
        $mark = Scorer::mark($q, $q, $answer);
        $showSolution = get_setting('show_solutions_after') === '1' && Access::allows('solutions');
        return [
            'result'         => $mark['result'],
            'marks'          => $mark['marks'],
            'answer'         => $answer,
            'key'            => $q['question_type'] === 'numerical' ? [] : parse_options((string)$q['correct_options']),
            'numerical'      => $q['question_type'] === 'numerical'
                ? rtrim(rtrim(number_format((float)$q['numerical_answer'], 4, '.', ''), '0'), '.') . ((float)$q['numerical_tolerance'] > 0 ? ' ± ' . (float)$q['numerical_tolerance'] : '')
                : null,
            'solution'       => $showSolution && $q['solution'] ? rich((string)$q['solution']) : null,
            'solution_image' => $showSolution && $q['solution_image'] ? image_url((string)$q['solution_image']) : null,
            'done'           => $attempt['status'] !== 'in_progress',
            'mistake_type'   => Db::value('SELECT mistake_type FROM attempt_answers WHERE attempt_id = ? AND question_id = ?', [(int)$attempt['id'], (int)$q['id']]) ?: null,
        ];
    }

    /** Days in a row, up to today, with a finished daily set. */
    public static function streak(int $studentId): int
    {
        $days = array_column(Db::all(
            "SELECT DISTINCT DATE(started_at) AS d FROM quiz_attempts
              WHERE student_id = ? AND mode = 'daily' AND status <> 'in_progress' AND started_at >= CURDATE() - INTERVAL 60 DAY",
            [$studentId]
        ), 'd');
        $set = array_flip($days);
        $n = 0;
        // Today not done yet does not break a streak that ran to yesterday.
        $day = isset($set[date('Y-m-d')]) ? strtotime('today') : strtotime('yesterday');
        while (isset($set[date('Y-m-d', $day)])) {
            $n++;
            $day = strtotime('-1 day', $day);
        }
        return $n;
    }

    /** The last seven days, oldest first: date => done. @return array<string,bool> */
    public static function week(int $studentId): array
    {
        $done = array_flip(array_column(Db::all(
            "SELECT DISTINCT DATE(started_at) AS d FROM quiz_attempts
              WHERE student_id = ? AND mode = 'daily' AND status <> 'in_progress' AND started_at >= CURDATE() - INTERVAL 6 DAY",
            [$studentId]
        ), 'd'));
        $out = [];
        for ($i = 6; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i day"));
            $out[$d] = isset($done[$d]);
        }
        return $out;
    }
}
