<?php

/**
 * Full mock tests uploaded from a file (migration 089; owner's request of
 * 6 Dec 2026). The only reader and writer of mock_papers, mock_paper_files
 * and mock_paper_questions.
 *
 * - A paper is an exam_patterns row (mode 'mock', the course as its
 *   category) with a fixed list of questions: every student gets the same
 *   questions in the same order (paper(), read by Attempt::start()). The
 *   student lists, the test screen, marking, results, rank and challenges
 *   are those of any mock paper.
 * - Each question is a private copy (questions.source 'mock', is_active 0):
 *   never in the bank's pages (Question::bankSql()), never dealt to practice
 *   or another paper, and never shared by two papers.
 * - A file is read by SheetImport (the Excel import's own format). It waits
 *   in the session, never in the browser (rule 9), until "Save" writes it.
 *   A paper may have several files (Physics, Chemistry, Maths), each one a
 *   subject with a section per question type.
 * - A paper is a draft (is_active 0) until published; then the students of
 *   its course see it. Questions, files and marking change only while
 *   nobody has sat it.
 */

declare(strict_types=1);

final class MockPaper
{
    public const TYPES = ['single' => 'Single correct', 'multiple' => 'One or more correct', 'numerical' => 'Numerical'];
    /** Marking a new paper starts from when the course's practice pattern has no section of the type. */
    public const DEFAULT_MARKS = [
        'single'    => ['correct' => 4, 'wrong' => -1, 'partial' => 'none'],
        'multiple'  => ['correct' => 4, 'wrong' => -2, 'partial' => 'jee_adv_partial'],
        'numerical' => ['correct' => 4, 'wrong' => -1, 'partial' => 'none'],
    ];
    public const MAX_MINUTES = 600;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                Db::value('SELECT 1 FROM mock_paper_questions LIMIT 1');
                self::$ready = true;
            } catch (PDOException) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    // ---- reading -------------------------------------------------------

    /** Every uploaded paper, newest first, with its course, counts and state. */
    public static function all(): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT m.*, p.name, p.category, p.duration_min, p.is_active, p.opens_at, p.closes_at, p.max_attempts,
                               (SELECT COUNT(*) FROM mock_paper_questions q WHERE q.mock_paper_id = m.id) AS questions,
                               (SELECT COUNT(*) FROM quiz_attempts a WHERE a.pattern_id = m.pattern_id) AS attempts,
                               COALESCE(NULLIF(u.display_name, \'\'), u.username) AS created_by_name
                          FROM mock_papers m JOIN exam_patterns p ON p.id = m.pattern_id
                          LEFT JOIN admin_users u ON u.id = m.created_by
                         ORDER BY m.id DESC');
    }

    /** One paper with its pattern's fields, or null. */
    public static function find(int $id): ?array
    {
        if (!self::ready() || $id <= 0) {
            return null;
        }
        $row = Db::one('SELECT m.*, p.name, p.code, p.category, p.duration_min, p.description, p.instructions, p.is_active,
                               p.opens_at, p.closes_at, p.max_attempts, p.challenge_hours
                          FROM mock_papers m JOIN exam_patterns p ON p.id = m.pattern_id WHERE m.id = ?', [$id]);
        return $row ?: null;
    }

    /** The uploaded paper behind a pattern, or null for any other pattern. */
    public static function forPattern(int $patternId): ?array
    {
        if (!self::ready() || $patternId <= 0) {
            return null;
        }
        $id = (int)Db::value('SELECT id FROM mock_papers WHERE pattern_id = ?', [$patternId]);
        return $id ? self::find($id) : null;
    }

    /** The paper a question belongs to, or null (the editor goes back to it). */
    public static function ofQuestion(int $questionId): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $id = (int)Db::value('SELECT mock_paper_id FROM mock_paper_questions WHERE question_id = ?', [$questionId]);
        return $id ? self::find($id) : null;
    }

    /** Pattern ids of every uploaded paper (the pattern pages leave them out). @return int[] */
    public static function patternIds(): array
    {
        return self::ready() ? array_map('intval', array_column(Db::all('SELECT pattern_id FROM mock_papers'), 'pattern_id')) : [];
    }

    /**
     * The fixed paper of a pattern, in order, as Attempt::start() deals it:
     * [['question_id','section_id'], ...]. Null when the pattern is not an
     * uploaded paper.
     */
    public static function paper(int $patternId): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $mid = (int)Db::value('SELECT id FROM mock_papers WHERE pattern_id = ?', [$patternId]);
        if (!$mid) {
            return null;
        }
        return array_map(static fn($r) => ['question_id' => (int)$r['question_id'], 'section_id' => (int)$r['section_id']],
            Db::all('SELECT mq.question_id, mq.section_id FROM mock_paper_questions mq
                       JOIN exam_sections s ON s.id = mq.section_id
                      WHERE mq.mock_paper_id = ? ORDER BY s.sort_order, s.section_no, mq.position', [$mid]));
    }

    /** The paper's files, in order, with their subject. */
    public static function files(int $id): array
    {
        return Db::all('SELECT f.*, s.name AS subject_name FROM mock_paper_files f LEFT JOIN subjects s ON s.id = f.subject_id
                         WHERE f.mock_paper_id = ? ORDER BY f.sort_order, f.id', [$id]);
    }

    /** The paper's sections with how many questions each holds. */
    public static function sections(int $id): array
    {
        $m = self::find($id);
        if (!$m) {
            return [];
        }
        return Db::all('SELECT s.*, sj.name AS subject_name,
                               (SELECT COUNT(*) FROM mock_paper_questions q WHERE q.section_id = s.id) AS held
                          FROM exam_sections s LEFT JOIN subjects sj ON sj.id = s.subject_id
                         WHERE s.pattern_id = ? ORDER BY s.sort_order, s.section_no', [(int)$m['pattern_id']]);
    }

    /** The paper's questions in order, each with its section and chapter. */
    public static function questions(int $id): array
    {
        return Db::all('SELECT q.*, mq.position, mq.file_id, mq.section_id, s.name AS section_name, c.name AS chapter_name
                          FROM mock_paper_questions mq
                          JOIN questions q ON q.id = mq.question_id
                          JOIN exam_sections s ON s.id = mq.section_id
                          LEFT JOIN chapters c ON c.id = q.chapter_id
                         WHERE mq.mock_paper_id = ? ORDER BY s.sort_order, s.section_no, mq.position', [$id]);
    }

    /** Papers started on it: once anyone has, its questions and marking stay as they are. */
    public static function attempts(array $m): int
    {
        return (int)Db::value('SELECT COUNT(*) FROM quiz_attempts WHERE pattern_id = ?', [(int)$m['pattern_id']]);
    }

    /** Why the paper's questions or marking cannot change now, or null. */
    public static function lockedReason(array $m): ?string
    {
        $n = self::attempts($m);
        return $n > 0 ? $n . ' paper' . ($n === 1 ? ' has' : 's have') . ' been started on it, so its questions and marking stay as they are.' : null;
    }

    // ---- what a course offers ------------------------------------------

    /** The courses a paper may be for (active ones). @return string[] */
    public static function courses(): array
    {
        return Course::names(true);
    }

    /** Subjects a course teaches, else every subject. */
    public static function subjects(string $course): array
    {
        $c = Course::find($course);
        $rows = $c ? Course::subjects((int)$c['id']) : [];
        return $rows ?: Db::all('SELECT id, name FROM subjects ORDER BY name');
    }

    /** The subject's chapters in the course's own bank and the banks it offers, the course's own first. */
    public static function chapters(string $course, int $subjectId): array
    {
        $sources = ExamBank::sources($course) ?: [$course];
        $in = implode(',', array_fill(0, count($sources), '?'));
        return Db::all("SELECT id, name, category, is_visible FROM chapters
                         WHERE category IN ($in) AND (subject_id = ? OR subject_id IS NULL)
                         ORDER BY category = ? DESC, sort_order, name", array_merge($sources, [$subjectId, $course]));
    }

    /** The marking a new paper of a course starts from, per question type. */
    public static function defaultMarks(string $course): array
    {
        $out = self::DEFAULT_MARKS;
        $p = Pattern::resolvePracticePattern($course);
        foreach ($p ? Pattern::sections((int)$p['id']) : [] as $s) {
            if (isset($out[$s['question_type']])) {
                $out[$s['question_type']] = ['correct' => (float)$s['marks_correct'], 'wrong' => (float)$s['marks_wrong'],
                    'partial' => (string)($s['partial_scheme'] ?: 'none')];
            }
        }
        return $out;
    }

    /** A name as chapters are compared: case, spaces and punctuation set aside. */
    public static function nameKey(string $name): string
    {
        return (string)preg_replace('/[^a-z0-9]+/', '', mb_strtolower($name));
    }

    /** The name a question is filed under: its Topic as written, or "<Subject> (no topic)". */
    public static function topicOf(array $q, string $subjectName): string
    {
        $t = trim((string)($q['topic_name'] ?? ''));
        return mb_substr($t !== '' ? $t : $subjectName . ' (no topic)', 0, 150);
    }

    // ---- a file waiting to be saved ------------------------------------

    /**
     * Reads an uploaded file into what waits in the session: the questions as
     * SheetImport gives them (each with its Topic as written), the file's
     * notes, and each question's problems (which stop a save).
     *
     * @param array $upload one entry of $_FILES
     */
    public static function read(array $upload, string $course, int $subjectId): array
    {
        $err = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err !== UPLOAD_ERR_OK || empty($upload['tmp_name']) || !is_uploaded_file((string)$upload['tmp_name'])) {
            throw new InvalidArgumentException($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE
                ? 'That file is larger than this server accepts.' : 'Choose the Excel or CSV file.');
        }
        return self::readPath((string)$upload['tmp_name'], (string)$upload['name'], $course, $subjectId);
    }

    /** read() for a file already on disk (and for tests). */
    public static function readPath(string $path, string $name, string $course, int $subjectId): array
    {
        if (!in_array($course, self::courses(), true)) {
            throw new InvalidArgumentException('Choose the course the paper is for.');
        }
        if (!in_array($subjectId, array_map('intval', array_column(self::subjects($course), 'id')), true)) {
            throw new InvalidArgumentException('Choose the subject of this file.');
        }
        $token = bin2hex(random_bytes(8));
        try {
            $read = (new SheetImport($token))->parse($path, 'medium', 0.01, null);
        } catch (RuntimeException $e) {
            ImageExtractor::discard($token);
            throw new InvalidArgumentException(error_text($e));
        }
        $questions = $read['questions'];
        if (!$questions) {
            ImageExtractor::discard($token);
            throw new InvalidArgumentException('No questions were found in that file.');
        }
        foreach ($questions as &$q) {
            $q['problems'] = self::problems($q);
        }
        unset($q);
        return [
            'token' => $token, 'file' => mb_substr(mb_scrub($name), 0, 255), 'course' => $course, 'subject_id' => $subjectId,
            'questions' => $questions, 'notes' => $read['notes'],
        ];
    }

    /** What stops one question from going on a paper. @return string[] */
    public static function problems(array $q): array
    {
        $out = [];
        if (!isset(self::TYPES[$q['question_type'] ?? ''])) {
            $out[] = 'A ' . ($q['question_type'] ?? 'question') . ' question cannot go on an uploaded paper.';
            return $out;
        }
        foreach ((array)($q['figure_missing'] ?? []) as $f) {
            $out[] = 'The ' . ($f === 'image' ? 'question' : str_replace('_', ' ', (string)$f)) . ' figure is named but not in the file.';
        }
        $check = $q;
        $check['category'] = 'x';
        $check['chapter_id'] = 1;
        foreach (Question::validate($check, [], $check) as $e) {
            $out[] = $e;
        }
        return array_values(array_unique($out));
    }

    /** How the preview draws a waiting question (includes/mock_question_card.php). */
    public static function cardOptions(array $q, int $i, string $subject, bool $ai): array
    {
        $problems = (array)($q['problems'] ?? []);
        $notes = array_values(array_filter(array_merge((array)($q['issues'] ?? []), (array)($q['notes'] ?? [])),
            static fn($n) => !in_array($n, $problems, true)));
        return ['problems' => $problems, 'notes' => $notes, 'chapter' => self::topicOf($q, $subject),
            'ai' => $ai ? ['i' => $i, 'result' => $q['ai'] ?? null] : null];
    }

    // ---- the AI fixer on a waiting file (1.72.0) ------------------------

    /** The fixer may be offered on the preview: switched on, and the person's AI checker part. */
    public static function aiOffered(): bool
    {
        return Features::visible('ai_fixer') && AiFixer::enabled() && StaffAccess::allows('ai.checker');
    }

    /**
     * Asks the AI fixer about one waiting question and keeps what it says on
     * the question (the session's copy), for the person to use part by part.
     * Writes nothing else.
     */
    public static function aiCheck(array &$import, int $i): array
    {
        $q = $import['questions'][$i] ?? null;
        if (!is_array($q)) {
            throw new InvalidArgumentException('That question is not in the file.');
        }
        self::aiRoom();
        $subject = (string)(Db::value('SELECT name FROM subjects WHERE id = ?', [(int)$import['subject_id']]) ?: '');
        $ask = $q + ['subject' => $subject, 'category' => (string)$import['course']];
        $r = AiFixer::analyse($ask, AiFixer::localIssues($ask), 'aifix');
        if (!$r['ok']) {
            throw new RuntimeException('The AI did not answer: ' . $r['error']);
        }
        $figure = $r['figure'];
        // A figure the file names and does not give is one to draw, whatever the AI said.
        if ($figure === null && in_array('image', (array)($q['figure_missing'] ?? []), true)) {
            $figure = ['problem' => 'missing', 'for' => 'question', 'old' => null, 'detail' => 'The file names a figure that is not in it.'];
        }
        $import['questions'][$i]['ai'] = [
            'issues' => array_map(static fn($x) => (AiFixer::TYPE_LABELS[$x['type']] ?? $x['type']) . ' — ' . AiFixer::fieldName((string)$x['field']) . ': ' . $x['detail'], $r['issues']),
            'fixed' => $r['fixed'], 'proposal' => $r['proposal'], 'figure' => $figure,
            'ai_answer' => $r['agrees'] === false ? $r['ai_answer'] : null, 'figure_new' => null, 'used' => [],
        ];
        return $import['questions'][$i]['ai'];
    }

    /**
     * Uses one part of what the AI said on a waiting question: 'fix' (its
     * safe fixes), 'proposal' (its rewrite), 'key' (its answer as the key) or
     * 'figure' (the figure drawn). Each is read from the session, never from
     * the browser, and each is used once.
     */
    public static function aiUse(array &$import, int $i, string $part): void
    {
        $q = $import['questions'][$i] ?? null;
        $ai = is_array($q) ? ($q['ai'] ?? null) : null;
        if (!is_array($ai)) {
            throw new InvalidArgumentException('Check that question with AI first.');
        }
        if (in_array($part, $ai['used'], true)) {
            throw new InvalidArgumentException('That part is used already.');
        }
        switch ($part) {
            case 'fix':
                if (!$ai['fixed']) {
                    throw new InvalidArgumentException('There is no fix to use.');
                }
                foreach ($ai['fixed'] as $f => $text) {
                    $q[$f] = $text;
                }
                break;
            case 'proposal':
                if (!$ai['proposal']) {
                    throw new InvalidArgumentException('There is no rewrite to use.');
                }
                foreach (AiFixer::FIELDS as $f) {
                    if (isset($ai['proposal'][$f]) && is_string($ai['proposal'][$f])) {
                        $q[$f] = $ai['proposal'][$f];
                    }
                }
                break;
            case 'key':
                $q = self::aiKey($q, (string)$ai['ai_answer']);
                break;
            case 'figure':
                $q = self::aiFigureIn($q, $ai);
                break;
            default:
                throw new InvalidArgumentException('Unknown part.');
        }
        $ai['used'][] = $part;
        $q['ai'] = $ai;
        $q['problems'] = self::problems($q);
        $import['questions'][$i] = $q;
    }

    /**
     * Draws a new figure for a waiting question the AI said lacks one or has
     * a wrong one: one model call, on a press. The drawing waits in the file's
     * own staging folder, so Save moves it with the rest; "Use this figure"
     * puts it in.
     */
    public static function aiDraw(array &$import, int $i): string
    {
        $q = $import['questions'][$i] ?? null;
        $ai = is_array($q) ? ($q['ai'] ?? null) : null;
        if (!is_array($ai) || empty($ai['figure']) || in_array('figure', $ai['used'], true)) {
            throw new InvalidArgumentException('This question does not need a new figure.');
        }
        self::aiRoom();
        $fig = $ai['figure'];
        $old = '';
        $oldPath = !empty($fig['old']) ? APP_ROOT . '/' . ltrim((string)$fig['old'], '/') : '';
        if ($oldPath !== '' && is_file($oldPath) && str_ends_with(strtolower($oldPath), '.svg') && filesize($oldPath) <= 8000) {
            $old = (string)file_get_contents($oldPath);
        }
        $subject = (string)(Db::value('SELECT name FROM subjects WHERE id = ?', [(int)$import['subject_id']]) ?: '');
        $row = $q + ['subject' => $subject, 'category' => (string)$import['course'], 'chapter_name' => (string)($q['topic_name'] ?? ''), 'topic_name' => ''];
        $fields = [];
        foreach (['question', 'solution', 'option1', 'option2', 'option3', 'option4'] as $k) {
            $fields[$k] = (string)($q[$k] ?? '');
        }
        $hint = trim(($fig['problem'] === 'missing' ? 'The figure is missing. ' : 'The current figure is wrong. ') . (string)$fig['detail']);
        $svg = AiGenerator::drawFor($row, $fields, (string)$fig['for'], $old, $hint, 'aifix');
        AiClient::countItems('aifix-items', 1);
        $dir = rtrim(UPLOAD_DIR, '/\\') . '/temp/' . preg_replace('/[^a-f0-9]/', '', (string)$import['token']);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot write to the uploads folder.');
        }
        $name = 'ai_' . bin2hex(random_bytes(8)) . '.svg';
        if (file_put_contents("$dir/$name", $svg) === false) {
            throw new RuntimeException('Saving the figure failed.');
        }
        if (!empty($ai['figure_new'])) {
            @unlink(APP_ROOT . '/' . ltrim((string)$ai['figure_new'], '/'));
        }
        $path = 'uploads/temp/' . basename($dir) . '/' . $name;
        $import['questions'][$i]['ai']['figure_new'] = $path;
        return $path;
    }

    /** Today's AI checks are not used up. */
    private static function aiRoom(): void
    {
        if (!AiFixer::enabled()) {
            throw new RuntimeException('The AI fixer is switched off.');
        }
        if (AiFixer::usedToday() >= AiFixer::dailyLimit()) {
            throw new RuntimeException('Today\'s limit of AI checks is reached. It resets at midnight.');
        }
    }

    /** The AI's answer as the key, held to the question's own options. */
    private static function aiKey(array $q, string $ans): array
    {
        if ($ans === '') {
            throw new InvalidArgumentException('The AI agreed with the key; there is nothing to change.');
        }
        if ($q['question_type'] === 'numerical') {
            if (!is_numeric($ans)) {
                throw new InvalidArgumentException('The AI\'s answer is not a number.');
            }
            $q['numerical_answer'] = sprintf('%.15g', (float)$ans);
            return $q;
        }
        $opts = parse_options($ans);
        foreach ($opts as $o) {
            if (trim((string)($q["option$o"] ?? '')) === '' && empty($q["option{$o}_image"]) && !(!empty($q['options_in_figure']) && $o <= 4)) {
                throw new InvalidArgumentException('The AI\'s answer names option ' . option_letter($o) . ', which the question does not have.');
            }
        }
        if (!$opts || ($q['question_type'] === 'single' && count($opts) !== 1)) {
            throw new InvalidArgumentException('A single-correct question needs exactly one answer. Change the key in the file if it is wrong.');
        }
        $q['correct_options'] = implode(',', $opts);
        return $q;
    }

    /** The drawn figure in place of the one it replaces (or the missing one). */
    private static function aiFigureIn(array $q, array $ai): array
    {
        $new = (string)($ai['figure_new'] ?? '');
        if ($new === '' || !is_file(APP_ROOT . '/' . $new)) {
            throw new InvalidArgumentException('Draw the new figure first.');
        }
        $forSolution = ($ai['figure']['for'] ?? '') === 'solution';
        $column = $forSolution ? 'solution_image' : 'image';
        $text = $forSolution ? 'solution' : 'question';
        $old = (string)($ai['figure']['old'] ?? '');
        if ($old !== '' && str_contains((string)$q[$text], '[[img:' . $old)) {
            $q[$text] = (string)preg_replace('/\[\[img:' . preg_quote($old, '/') . '((?:\|w=\d{1,3})?)\]\]/', '[[img:' . $new . '$1]]', (string)$q[$text], 1);
        } else {
            $q[$column] = $new;
        }
        $q['figure_missing'] = array_values(array_diff((array)($q['figure_missing'] ?? []), [$column]));
        return $q;
    }

    /** Discards a file waiting in the session and its staged pictures. */
    public static function discard(?array $import): void
    {
        if (!empty($import['token'])) {
            ImageExtractor::discard((string)$import['token']);
        }
    }

    // ---- saving --------------------------------------------------------

    /**
     * The details of a new paper, or of one being changed, checked.
     *
     * @return array the exam_patterns columns
     */
    public static function details(array $in, bool $new): array
    {
        $name = trim((string)preg_replace('/\s+/u', ' ', (string)($in['name'] ?? '')));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Give the paper a name of up to 120 characters.');
        }
        $out = ['name' => $name];
        if ($new) {
            $course = (string)($in['course'] ?? '');
            if (!in_array($course, self::courses(), true)) {
                throw new InvalidArgumentException('Choose the course the paper is for.');
            }
            $out['category'] = $course;
        }
        $min = (int)($in['duration_min'] ?? 0);
        if ($min < 1 || $min > self::MAX_MINUTES) {
            throw new InvalidArgumentException('The time must be between 1 and ' . self::MAX_MINUTES . ' minutes.');
        }
        $out['duration_min'] = $min;
        $out['description'] = mb_substr(trim((string)($in['description'] ?? '')), 0, 255) ?: null;
        $out['instructions'] = mb_substr(trim((string)($in['instructions'] ?? '')), 0, 5000) ?: null;
        $when = static function (string $field, string $label) use ($in): ?string {
            $v = trim((string)($in[$field] ?? ''));
            if ($v === '') {
                return null;
            }
            $t = strtotime(str_replace('T', ' ', $v));
            if ($t === false) {
                throw new InvalidArgumentException("The $label time does not look right.");
            }
            return date('Y-m-d H:i:s', $t);
        };
        $out['opens_at'] = $when('opens_at', 'opening');
        $out['closes_at'] = $when('closes_at', 'closing');
        if ($out['opens_at'] && $out['closes_at'] && $out['closes_at'] <= $out['opens_at']) {
            throw new InvalidArgumentException('The paper must close after it opens.');
        }
        $out['max_attempts'] = max(0, min(99, (int)($in['max_attempts'] ?? 0)));
        $hours = max(0, min(720, (int)($in['challenge_hours'] ?? 0)));
        if ($hours > 0 && $out['closes_at'] === null) {
            throw new InvalidArgumentException('A window to challenge the key needs a closing time: it opens when the paper closes.');
        }
        $out['challenge_hours'] = $hours;
        return $out;
    }

    /** Marking per question type, checked. @return array<string,array{correct:float,wrong:float,partial:string}> */
    public static function marks(array $in, string $course): array
    {
        $out = self::defaultMarks($course);
        foreach (array_keys(self::TYPES) as $t) {
            if (isset($in[$t]['correct'])) {
                $c = (float)$in[$t]['correct'];
                $w = (float)($in[$t]['wrong'] ?? 0);
                if ($c <= 0 || $c > 100 || $w > 0 || $w < -100) {
                    throw new InvalidArgumentException('Marks for a right answer must be above 0, and for a wrong answer 0 or below.');
                }
                $out[$t]['correct'] = $c;
                $out[$t]['wrong'] = $w;
                if ($t === 'multiple') {
                    $out[$t]['partial'] = !empty($in[$t]['partial']) ? 'jee_adv_partial' : 'none';
                }
            }
        }
        return $out;
    }

    /**
     * Saves a waiting file onto a paper: a new paper (with $details and
     * $marks) or one that exists ($mockId). Every question must be clear of
     * problems. Each is filed under its own Topic (chapterFor()), never
     * matched to another chapter by a guess (owner's choice, 6 Dec 2026). One
     * transaction: either the whole file goes on, or nothing does.
     *
     * @return int the paper's id
     */
    public static function save(array $staff, array $import, ?array $details = null, ?array $marks = null, int $mockId = 0): int
    {
        if (!self::ready()) {
            throw new InvalidArgumentException('Run the database update first (migration 089).');
        }
        foreach ($import['questions'] as $i => $q) {
            if (!empty($q['problems'])) {
                throw new InvalidArgumentException('Question ' . ($i + 1) . ' has a problem: ' . $q['problems'][0] . ' Put it right in the file and upload it again.');
            }
        }
        $course = (string)$import['course'];
        $subjectId = (int)$import['subject_id'];
        $subjectName = (string)(Db::value('SELECT name FROM subjects WHERE id = ?', [$subjectId]) ?: 'Questions');

        $m = $mockId > 0 ? self::find($mockId) : null;
        if ($mockId > 0) {
            if (!$m) {
                throw new InvalidArgumentException('That paper is not here.');
            }
            if ($why = self::lockedReason($m)) {
                throw new InvalidArgumentException($why);
            }
            if ((string)$m['category'] !== $course) {
                throw new InvalidArgumentException('That file was read for another course.');
            }
        } elseif ($details === null) {
            throw new InvalidArgumentException('Give the paper its details.');
        }

        @set_time_limit(180);
        Db::begin();
        try {
            $chapterFor = self::chapterFor($course, $subjectId);

            if (!$m) {
                $marks ??= self::defaultMarks($course);
                $patternId = Db::insert('exam_patterns', $details + [
                    'code' => 'mockup_' . bin2hex(random_bytes(5)), 'mode' => 'mock', 'is_active' => 0,
                ]);
                $mockId = Db::insert('mock_papers', ['pattern_id' => $patternId, 'created_by' => (int)$staff['id'] ?: null]);
            } else {
                $patternId = (int)$m['pattern_id'];
                $marks = self::marksOf($patternId) + self::defaultMarks($course);
            }

            $fileId = Db::insert('mock_paper_files', [
                'mock_paper_id' => $mockId, 'subject_id' => $subjectId, 'filename' => (string)$import['file'],
                'question_count' => count($import['questions']),
                'sort_order' => 1 + (int)Db::value('SELECT COALESCE(MAX(sort_order), 0) FROM mock_paper_files WHERE mock_paper_id = ?', [$mockId]),
                'uploaded_by' => (int)$staff['id'] ?: null,
            ]);

            // A section per question type, in the order the file first uses each.
            $sectionNo = (int)Db::value('SELECT COALESCE(MAX(section_no), 0) FROM exam_sections WHERE pattern_id = ?', [$patternId]);
            $sortNo = (int)Db::value('SELECT COALESCE(MAX(sort_order), 0) FROM exam_sections WHERE pattern_id = ?', [$patternId]);
            $types = array_values(array_unique(array_column($import['questions'], 'question_type')));
            $sectionFor = [];
            foreach ($types as $i => $type) {
                $count = count(array_filter($import['questions'], static fn($q) => $q['question_type'] === $type));
                $mk = $marks[$type];
                $sectionFor[$type] = Db::insert('exam_sections', [
                    'pattern_id' => $patternId, 'section_no' => ++$sectionNo, 'sort_order' => ++$sortNo,
                    'name' => mb_substr($subjectName . (count($types) > 1 ? ' – Section ' . chr(65 + $i) : ''), 0, 120),
                    'question_type' => $type, 'subject_id' => $subjectId, 'question_count' => $count,
                    'marks_correct' => $mk['correct'], 'marks_wrong' => $mk['wrong'], 'partial_scheme' => $mk['partial'] ?? 'none',
                ]);
            }

            $position = (int)Db::value('SELECT COALESCE(MAX(position), 0) FROM mock_paper_questions WHERE mock_paper_id = ?', [$mockId]);
            foreach ($import['questions'] as $q) {
                [$cid, $cat] = $chapterFor(self::topicOf($q, $subjectName));
                $qid = self::copyIn($q, $cid, $cat, (string)$import['token']);
                Db::insert('mock_paper_questions', ['mock_paper_id' => $mockId, 'file_id' => $fileId,
                    'section_id' => $sectionFor[$q['question_type']], 'question_id' => $qid, 'position' => ++$position]);
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        ImageExtractor::discard((string)$import['token']);
        self::audit('mock.upload', $mockId, ['file' => $import['file'], 'questions' => count($import['questions'])], $staff);
        return $mockId;
    }

    /**
     * Files a question under its Topic: the chapter of that name in the
     * course's banks when there is one (the same name is the same topic),
     * else a chapter of that name made now, hidden from practice (it names
     * the topic on results and nothing more) and found again by later files.
     *
     * @return callable(string):array{0:int,1:string} chapter id and category
     */
    private static function chapterFor(string $course, int $subjectId): callable
    {
        $byName = [];
        foreach (self::chapters($course, $subjectId) as $c) {
            $byName[self::nameKey((string)$c['name'])] ??= [(int)$c['id'], (string)$c['category']];
        }
        return static function (string $name) use (&$byName, $course, $subjectId): array {
            $key = self::nameKey($name);
            if (!isset($byName[$key])) {
                $byName[$key] = [Chapter::save(['name' => $name, 'category' => $course, 'is_visible' => 0, 'subject_id' => $subjectId]), $course];
            }
            return $byName[$key];
        };
    }

    /** One question as the paper's private copy, its figures moved out of staging first. */
    private static function copyIn(array $q, int $chapterId, string $category, string $token): int
    {
        $fields = ['image' => 'questions', 'solution_image' => 'solutions'];
        for ($i = 1; $i <= MAX_OPTIONS; $i++) {
            $fields["option{$i}_image"] = 'options';
        }
        foreach ($fields as $field => $dir) {
            if (empty($q[$field])) {
                continue;
            }
            $abs = APP_ROOT . '/' . ltrim((string)$q[$field], '/');
            $final = ImageExtractor::isDrawable($abs) ? ImageExtractor::promote((string)$q[$field], $dir) : null;
            if ($final === null && $field !== 'solution_image') {
                throw new RuntimeException('A figure of question ' . (int)($q['position'] ?? 0) . ' could not be saved. Upload the file again.');
            }
            $q[$field] = $final;
        }
        $lostQ = false;
        $lostS = false;
        $moved = [];
        $q['question'] = ImageExtractor::promoteMarkers((string)$q['question'], $token, 'questions', $lostQ, $moved);
        $q['solution'] = ImageExtractor::promoteMarkers((string)($q['solution'] ?? ''), $token, 'solutions', $lostS, $moved);
        if ($lostQ) {
            throw new RuntimeException('A picture in question ' . (int)($q['position'] ?? 0) . ' could not be saved. Upload the file again.');
        }
        $q['chapter_id'] = $chapterId;
        $q['category'] = $category;
        $q['source'] = 'mock';
        $q['is_active'] = 0;
        $q['options_in_figure'] = !empty($q['options_in_figure']) ? 1 : 0;
        unset($q['topic_id']);
        return Question::save($q, [], null, true);
    }

    /** The marking of a paper's existing sections, per type (the first section of each). */
    private static function marksOf(int $patternId): array
    {
        $out = [];
        foreach (Pattern::sections($patternId) as $s) {
            $out[$s['question_type']] ??= ['correct' => (float)$s['marks_correct'], 'wrong' => (float)$s['marks_wrong'],
                'partial' => (string)($s['partial_scheme'] ?: 'none')];
        }
        return $out;
    }

    /** New details for a paper; its sections' marking too while nobody has sat it. */
    public static function update(array $staff, int $id, array $in): void
    {
        $m = self::find($id);
        if (!$m) {
            throw new InvalidArgumentException('That paper is not here.');
        }
        $d = self::details($in, false);
        $locked = self::lockedReason($m);
        Db::begin();
        try {
            Db::update('exam_patterns', $d, 'id = ?', [(int)$m['pattern_id']]);
            if (!$locked) {
                foreach ((array)($in['section'] ?? []) as $sid => $s) {
                    $c = (float)($s['correct'] ?? 0);
                    $w = (float)($s['wrong'] ?? 0);
                    if ($c <= 0 || $c > 100 || $w > 0 || $w < -100) {
                        throw new InvalidArgumentException('Marks for a right answer must be above 0, and for a wrong answer 0 or below.');
                    }
                    $row = ['marks_correct' => $c, 'marks_wrong' => $w];
                    $type = (string)Db::value('SELECT question_type FROM exam_sections WHERE id = ? AND pattern_id = ?', [(int)$sid, (int)$m['pattern_id']]);
                    if ($type === '') {
                        continue;
                    }
                    if ($type === 'multiple') {
                        $row['partial_scheme'] = !empty($s['partial']) ? 'jee_adv_partial' : 'none';
                    }
                    Db::update('exam_sections', $row, 'id = ? AND pattern_id = ?', [(int)$sid, (int)$m['pattern_id']]);
                }
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        self::audit('mock.edit', $id, [], $staff);
    }

    /** Students of the course see it now. */
    public static function publish(array $staff, int $id): void
    {
        $m = self::find($id);
        if (!$m) {
            throw new InvalidArgumentException('That paper is not here.');
        }
        if (!(int)Db::value('SELECT COUNT(*) FROM mock_paper_questions WHERE mock_paper_id = ?', [$id])) {
            throw new InvalidArgumentException('Add a file of questions before publishing.');
        }
        if (!empty($m['closes_at']) && strtotime((string)$m['closes_at']) <= time()) {
            throw new InvalidArgumentException('Its closing time has passed. Set a new one first.');
        }
        Db::update('exam_patterns', ['is_active' => 1], 'id = ?', [(int)$m['pattern_id']]);
        Db::update('mock_papers', ['published_at' => date('Y-m-d H:i:s'), 'published_by' => (int)$staff['id'] ?: null], 'id = ?', [$id]);
        self::audit('mock.publish', $id, [], $staff);
    }

    /** Off the students' list again; a paper already started can still be finished and its result read. */
    public static function unpublish(array $staff, int $id): void
    {
        $m = self::find($id);
        if (!$m) {
            throw new InvalidArgumentException('That paper is not here.');
        }
        Db::update('exam_patterns', ['is_active' => 0], 'id = ?', [(int)$m['pattern_id']]);
        self::audit('mock.unpublish', $id, [], $staff);
    }

    /** Takes one file's questions and sections off a paper nobody has sat. */
    public static function removeFile(array $staff, int $id, int $fileId): void
    {
        $m = self::find($id);
        if (!$m) {
            throw new InvalidArgumentException('That paper is not here.');
        }
        if ($why = self::lockedReason($m)) {
            throw new InvalidArgumentException($why);
        }
        $file = Db::one('SELECT * FROM mock_paper_files WHERE id = ? AND mock_paper_id = ?', [$fileId, $id]);
        if (!$file) {
            throw new InvalidArgumentException('That file is not on this paper.');
        }
        $qids = array_map('intval', array_column(Db::all('SELECT question_id FROM mock_paper_questions WHERE file_id = ?', [$fileId]), 'question_id'));
        $sids = array_map('intval', array_column(Db::all('SELECT DISTINCT section_id FROM mock_paper_questions WHERE file_id = ?', [$fileId]), 'section_id'));
        Db::run('DELETE FROM mock_paper_files WHERE id = ?', [$fileId]);
        foreach ($sids as $sid) {
            Db::run('DELETE FROM exam_sections WHERE id = ? AND pattern_id = ?', [$sid, (int)$m['pattern_id']]);
        }
        self::dropCopies($qids);
        if (!(int)Db::value('SELECT COUNT(*) FROM mock_paper_questions WHERE mock_paper_id = ?', [$id])) {
            Db::update('exam_patterns', ['is_active' => 0], 'id = ?', [(int)$m['pattern_id']]);
        }
        self::audit('mock.file_remove', $id, ['file' => $file['filename']], $staff);
    }

    /** Deletes a paper nobody has sat, with its questions and their figures. */
    public static function delete(array $staff, int $id): void
    {
        $m = self::find($id);
        if (!$m) {
            throw new InvalidArgumentException('That paper is not here.');
        }
        if (self::attempts($m) > 0) {
            throw new InvalidArgumentException('Papers have been started on it, so it cannot be deleted. Take it off the students\' list instead.');
        }
        $qids = array_map('intval', array_column(Db::all('SELECT question_id FROM mock_paper_questions WHERE mock_paper_id = ?', [$id]), 'question_id'));
        Db::run('DELETE FROM exam_patterns WHERE id = ?', [(int)$m['pattern_id']]);
        self::dropCopies($qids);
        self::audit('mock.delete', $id, ['name' => $m['name']], $staff, (string)$m['name']);
    }

    /** The paper's own copies, gone for good with any figure nothing else uses. */
    private static function dropCopies(array $qids): void
    {
        foreach ($qids as $qid) {
            if (Db::value("SELECT 1 FROM questions WHERE id = ? AND source = 'mock'", [$qid])) {
                Question::delete($qid, 'mock paper');
                Question::purge($qid);
            }
        }
    }

    private static function audit(string $action, int $id, array $detail, array $staff, ?string $name = null): void
    {
        $name ??= (string)(Db::value('SELECT p.name FROM mock_papers m JOIN exam_patterns p ON p.id = m.pattern_id WHERE m.id = ?', [$id]) ?: '#' . $id);
        StaffAudit::log($action, $name, $detail, $staff);
    }
}
