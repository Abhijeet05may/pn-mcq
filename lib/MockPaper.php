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
                               u.display_name AS created_by_name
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

    /** Chapters a file's topics may be matched to: the subject's chapters in the course's own bank and the banks it offers. */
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

    /**
     * A file's topic matched to a chapter: exact (names agree once spaces,
     * case and punctuation are set aside), suggested (close enough to offer,
     * for a person to check) or none.
     *
     * @return array{id:int,how:string}
     */
    public static function matchChapter(string $topic, array $chapters): array
    {
        $norm = static fn(string $s): string => (string)preg_replace('/[^a-z0-9]+/', '', mb_strtolower($s));
        $words = static function (string $s): array {
            $w = preg_split('/[^a-z0-9]+/', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            return array_values(array_diff($w, ['and', 'of', 'the', 'in', 'a', 'an', 'its', 'to']));
        };
        $t = $norm($topic);
        if ($t === '') {
            return ['id' => 0, 'how' => 'none'];
        }
        $best = 0;
        $score = 0.0;
        foreach ($chapters as $c) {
            $n = $norm((string)$c['name']);
            if ($n === $t) {
                return ['id' => (int)$c['id'], 'how' => 'exact'];
            }
            similar_text($t, $n, $pct);
            $a = $words($topic);
            $b = $words((string)$c['name']);
            $j = $a && $b ? count(array_intersect($a, $b)) / count(array_unique(array_merge($a, $b))) : 0;
            $s = max($pct / 100, $j);
            if ($s > $score) {
                $score = $s;
                $best = (int)$c['id'];
            }
        }
        return $score >= 0.7 ? ['id' => $best, 'how' => 'suggested'] : ['id' => 0, 'how' => 'none'];
    }

    // ---- a file waiting to be saved ------------------------------------

    /**
     * Reads an uploaded file into what waits in the session: the questions as
     * SheetImport gives them, the file's notes, the topics with the chapter
     * each matches, and each question's problems (which stop a save).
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
        $chapters = self::chapters($course, $subjectId);
        $topics = [];
        foreach ($questions as $i => &$q) {
            $name0 = trim((string)($q['topic_name'] ?? ''));
            $key = mb_strtolower($name0);
            if (!isset($topics[$key])) {
                $topics[$key] = ['name' => $name0, 'count' => 0] + self::matchChapter($name0, $chapters);
            }
            $topics[$key]['count']++;
            $q['topic_key'] = $key;
            $q['problems'] = self::problems($q);
        }
        unset($q);
        return [
            'token' => $token, 'file' => mb_substr(mb_scrub($name), 0, 255), 'course' => $course, 'subject_id' => $subjectId,
            'questions' => $questions, 'notes' => $read['notes'], 'topics' => $topics,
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
     * problems and every topic must have a chapter. One transaction: either
     * the whole file goes on, or nothing does.
     *
     * @param array<string,int> $map topic key => chapter id (0: make the chapter, hidden)
     * @return int the paper's id
     */
    public static function save(array $staff, array $import, array $map, ?array $details = null, ?array $marks = null, int $mockId = 0): int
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
        $allowed = [];
        foreach (self::chapters($course, $subjectId) as $c) {
            $allowed[(int)$c['id']] = (string)$c['category'];
        }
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
            // Topics without a chapter of their own get one, hidden from
            // practice: it names the topic on results and nothing more.
            $chapterFor = [];
            foreach ($import['topics'] as $key => $t) {
                $cid = (int)($map[$key] ?? -1);
                if ($cid > 0) {
                    if (!isset($allowed[$cid])) {
                        throw new InvalidArgumentException('Choose a chapter of ' . $subjectName . ' for "' . ($t['name'] !== '' ? $t['name'] : 'no topic') . '".');
                    }
                    $chapterFor[$key] = [$cid, $allowed[$cid]];
                } elseif ($cid === 0 && $t['name'] !== '') {
                    $new = Chapter::save(['name' => mb_substr($t['name'], 0, 150), 'category' => $course, 'is_visible' => 0, 'subject_id' => $subjectId]);
                    $chapterFor[$key] = [$new, $course];
                } else {
                    throw new InvalidArgumentException('Choose a chapter for "' . ($t['name'] !== '' ? $t['name'] : 'questions with no topic') . '".');
                }
            }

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
                [$cid, $cat] = $chapterFor[$q['topic_key']];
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
