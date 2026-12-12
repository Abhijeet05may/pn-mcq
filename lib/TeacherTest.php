<?php

/**
 * Class tests (Phase 4, migration 052; decision F25). A teacher keeps a pool
 * of their own questions, builds a paper from it and from the bank, sends it
 * to their batches for a window of time, and publishes the results when they
 * choose. The only reader and writer of teacher_questions, teacher_tests,
 * teacher_test_batches and teacher_test_items.
 *
 * Who may do what is decided here and nowhere else:
 * - a teacher's pool is theirs alone: no other teacher, practice paper, mock
 *   paper or daily set reads it (F25). It stays when the teacher leaves;
 * - a teacher builds tests only for batches they are on duty in, changes a
 *   test only while it is a draft (its times and wording until it opens),
 *   and publishes only their own results; an admin may publish any, kept to
 *   their branches;
 * - a student sees a sent test of a batch they are in now, sits it once
 *   inside its window, and sees marks and answers only after publishing.
 *
 * Sending freezes the paper: a hidden pattern (exam_patterns.mode 'teacher')
 * carries its marking, and each pool question gets a copy in questions with
 * source 'teacher' and is_active 0. The test screen, Scorer, the result page,
 * doubts and the AI teacher then work unchanged; is_active 0 keeps the copies
 * out of everything a student is dealt, and Question::bankSql() out of the
 * staff's bank pages.
 *
 * Written answers (migration 053, decision F27) are a class test's alone: a
 * person checks them. The student types or adds photos of their working
 * (answer_files, uploads/answers/, deny-all); Scorer leaves them pending; the
 * test's teacher or an admin gives marks and a word (check(), answer_checks),
 * and results cannot be published while any wait. Also the only reader and
 * writer of answer_files and answer_checks.
 *
 * A DPP (migration 097, teacher_tests.kind 'dpp') is the same paper for
 * practice: its result shows the moment it is handed in (results_at is set
 * when it is sent), it may have no clock (duration_min 0, the paper runs
 * until it closes), it holds no written answer, sits on the Modern screen,
 * has no window to challenge a key and is never on a report card. Its pages
 * are teacher/dpp.php and teacher/dpp_paper.php, the student's student/dpp.php;
 * its Control Panel feature is 'dpp'. Ask kindOf(), feature(), listPage() and
 * untimed(); a query over class tests alone adds kindSql('t', 'test').
 */

declare(strict_types=1);

final class TeacherTest
{
    public const TYPES = ['single' => 'Single correct', 'multiple' => 'One or more correct', 'numerical' => 'Numerical', 'subjective' => 'Written answer'];
    /** What the bank holds and a test may draw from it (never a written one, never a passage's). */
    public const BANK_TYPES = ['single', 'multiple', 'numerical'];
    /** Photos a student may add to one written answer, and their folder. */
    public const MAX_FILES = 3;
    public const FILE_DIR = 'uploads/answers';
    /** Bytes per photo as it arrives (the test screen makes it smaller first). */
    public const MAX_FILE_BYTES = 6 * 1024 * 1024;
    public const LEVELS = ['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'];
    public const STATUS = ['draft' => 'Draft', 'sent' => 'Sent', 'cancelled' => 'Cancelled'];
    /** Questions in one paper. */
    public const MAX_ITEMS = 100;
    /** Bank questions added in one go. */
    public const MAX_BANK_PICK = 50;
    /** The longest a test stays open. */
    public const MAX_DAYS = 31;
    /** Tests a student's list goes back. */
    public const LIST_DAYS = 90;
    /**
     * What a teacher's paper is (migration 097): a class test, or a DPP to
     * practise from. A DPP may have no clock (duration_min 0: the student
     * works until it closes), shows its result the moment it is handed in,
     * holds no written answers and is never on a report card.
     */
    public const KINDS = ['test' => 'Class test', 'dpp' => 'DPP'];

    private static ?bool $ready = null;
    private static ?bool $kindReady = null;

    /** Is teacher_tests.kind there (migration 097)? */
    public static function kindReady(): bool
    {
        if (self::$kindReady === null) {
            try {
                self::$kindReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_tests' AND COLUMN_NAME = 'kind'");
            } catch (PDOException $e) {
                self::$kindReady = false;
            }
        }
        return self::$kindReady;
    }

    /** SQL true for the papers of one kind (alias $t). Before 097 every paper is a class test. */
    public static function kindSql(string $t, string $kind): string
    {
        $t = preg_replace('/[^a-z0-9_]/i', '', $t);
        if (!self::kindReady()) {
            return $kind === 'dpp' ? '1=0' : '1=1';
        }
        return $t . ".kind = '" . ($kind === 'dpp' ? 'dpp' : 'test') . "'";
    }

    public static function kindOf(array $t): string
    {
        return ($t['kind'] ?? 'test') === 'dpp' ? 'dpp' : 'test';
    }

    /** "Class test" or "DPP". */
    public static function label(array $t): string
    {
        return self::KINDS[self::kindOf($t)];
    }

    /** The Control Panel feature a paper of this kind needs. */
    public static function feature(array $t): string
    {
        return self::kindOf($t) === 'dpp' ? 'dpp' : 'class_tests';
    }

    /** The student's list a paper of this kind is on. */
    public static function listPage(array $t): string
    {
        return self::kindOf($t) === 'dpp' ? 'student/dpp.php' : 'student/tests.php';
    }

    /** The teacher's page of one paper. */
    public static function teacherPage(array $t): string
    {
        return (self::kindOf($t) === 'dpp' ? 'teacher/dpp_paper.php' : 'teacher/test.php') . '?id=' . (int)$t['id'];
    }

    /** A DPP with no clock: the student works on it until it closes. */
    public static function untimed(array $t): bool
    {
        return self::kindOf($t) === 'dpp' && (int)$t['duration_min'] === 0;
    }

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_tests'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    // ---- the teacher's pool ----------------------------------------------------------

    /**
     * Chapters a teacher may file a question under or draw from the bank:
     * those of the subjects they teach, every chapter when they teach all.
     */
    public static function chapters(int $tid): array
    {
        $subjects = Teacher::subjects($tid);
        return Subject::chapters($subjects !== null ? 'c.subject_id IN (' . implode(',', array_map('intval', $subjects ?: [0])) . ')' : '1=1');
    }

    /**
     * The teacher's chapters that addBank() can draw from (2.11.2): shown to
     * students and holding a question it would take, each with that count in
     * `bank_count`. A hidden or empty chapter in the picker only ever
     * answered "no more questions".
     */
    public static function bankChapters(int $tid): array
    {
        $rows = array_values(array_filter(self::chapters($tid), static fn(array $c): bool => (int)($c['is_visible'] ?? 1) === 1));
        if (!$rows) {
            return [];
        }
        $counts = [];
        foreach (Db::all("SELECT q.chapter_id, COUNT(*) AS n FROM questions q
                           WHERE q.chapter_id IN (" . implode(',', array_map(static fn(array $c): int => (int)$c['id'], $rows)) . ")
                             AND q.is_active = 1" . Question::verifiedSql('q') . " AND q.passage_id IS NULL
                             AND q.question_type IN ('single','multiple','numerical')
                           GROUP BY q.chapter_id") as $r) {
            $counts[(int)$r['chapter_id']] = (int)$r['n'];
        }
        $out = [];
        foreach ($rows as $c) {
            if (($counts[(int)$c['id']] ?? 0) > 0) {
                $c['bank_count'] = $counts[(int)$c['id']];
                $out[] = $c;
            }
        }
        return $out;
    }

    private static function chapterAllowed(int $tid, int $chapterId): ?array
    {
        foreach (self::chapters($tid) as $c) {
            if ((int)$c['id'] === $chapterId) {
                return $c;
            }
        }
        return null;
    }

    /** The teacher's own questions, newest first, with how many sent tests use each. */
    public static function pool(int $tid, int $chapterId = 0, string $type = '', string $search = ''): array
    {
        $sql = "SELECT tq.*, c.name AS chapter_name, c.category,
                       (SELECT COUNT(*) FROM teacher_test_items i JOIN teacher_tests t ON t.id = i.test_id
                         WHERE i.pool_question_id = tq.id AND t.status = 'sent') AS used
                  FROM teacher_questions tq
                  LEFT JOIN chapters c ON c.id = tq.chapter_id
                 WHERE tq.owner_id = ?";
        $args = [$tid];
        if ($chapterId > 0) {
            $sql .= ' AND tq.chapter_id = ?';
            $args[] = $chapterId;
        }
        if (isset(self::TYPES[$type])) {
            $sql .= ' AND tq.question_type = ?';
            $args[] = $type;
        }
        $search = trim($search);
        if ($search !== '') {
            $sql .= ' AND tq.question LIKE ?';
            $args[] = '%' . addcslashes($search, '%_\\') . '%';
        }
        return Db::all($sql . ' ORDER BY tq.id DESC LIMIT 500', $args);
    }

    /** One of the teacher's own questions. */
    public static function poolOne(int $tid, int $id): ?array
    {
        $q = Db::one('SELECT tq.*, c.name AS chapter_name, c.category FROM teacher_questions tq LEFT JOIN chapters c ON c.id = tq.chapter_id WHERE tq.id = ?', [$id]);
        return $q && (int)$q['owner_id'] === $tid ? $q : null;
    }

    /**
     * Write or change one of the teacher's questions. $in is the editor's
     * form; $files its two pictures (image, solution_image).
     *
     * @throws InvalidArgumentException with a message for the form
     */
    public static function poolSave(int $tid, array $in, array $files = [], ?int $id = null): int
    {
        $old = null;
        if ($id) {
            $old = self::poolOne($tid, $id);
            if (!$old) {
                throw new InvalidArgumentException('That question is not yours to change.');
            }
        }
        $type = (string)($in['question_type'] ?? '');
        if (!isset(self::TYPES[$type])) {
            throw new InvalidArgumentException('Choose the kind of question.');
        }
        $chapterId = (int)($in['chapter_id'] ?? 0);
        if (!self::chapterAllowed($tid, $chapterId)) {
            throw new InvalidArgumentException('Choose a chapter of a subject you teach.');
        }
        $question = normalize_latex(trim((string)($in['question'] ?? '')));
        if ($question === '' || mb_strlen($question) > 20000) {
            throw new InvalidArgumentException('Write the question (up to 20,000 characters).');
        }
        $inFigure = in_array($type, ['single', 'multiple'], true) && !empty($in['options_in_figure']);

        $row = [
            'chapter_id' => $chapterId,
            'question_type' => $type,
            'question' => $question,
            'options_in_figure' => $inFigure ? 1 : 0,
            'solution' => mb_substr(normalize_latex(trim((string)($in['solution'] ?? ''))), 0, 20000) ?: null,
            'difficulty' => isset(self::LEVELS[$in['difficulty'] ?? '']) ? (string)$in['difficulty'] : 'medium',
            'option1' => null, 'option2' => null, 'option3' => null, 'option4' => null,
            'correct_options' => null, 'numerical_answer' => null, 'numerical_tolerance' => 0,
        ];

        $row['marks'] = null;
        if ($type === 'subjective') {
            $m = trim((string)($in['marks'] ?? ''));
            if (!is_numeric($m) || (float)$m <= 0 || (float)$m > 100) {
                throw new InvalidArgumentException('Give the marks the written answer is worth: more than 0, up to 100.');
            }
            $row['marks'] = round((float)$m, 2);
        } elseif ($type === 'numerical') {
            $ans = trim((string)($in['numerical_answer'] ?? ''));
            $tol = trim((string)($in['numerical_tolerance'] ?? ''));
            if ($ans === '' || !is_numeric($ans)) {
                throw new InvalidArgumentException('Give the numerical answer as a number.');
            }
            if ($tol !== '' && (!is_numeric($tol) || (float)$tol < 0)) {
                throw new InvalidArgumentException('Tolerance: a number of zero or more, or leave it empty.');
            }
            $row['numerical_answer'] = (float)$ans;
            $row['numerical_tolerance'] = $tol === '' ? 0 : (float)$tol;
        } else {
            for ($i = 1; $i <= 4; $i++) {
                $text = normalize_latex(trim((string)($in['option' . $i] ?? '')));
                if ($text === '' && !$inFigure) {
                    throw new InvalidArgumentException('Write all four options, or tick "The choices are inside the figure".');
                }
                $row['option' . $i] = $text === '' ? null : mb_substr($text, 0, 5000);
            }
            $ticks = array_values(array_unique(array_filter(array_map('intval', (array)($in['correct_options'] ?? [])),
                static fn(int $n): bool => $n >= 1 && $n <= 4)));
            sort($ticks);
            if ($type === 'single' && count($ticks) !== 1) {
                throw new InvalidArgumentException('Tick the one correct option.');
            }
            if ($type === 'multiple' && !$ticks) {
                throw new InvalidArgumentException('Tick every correct option.');
            }
            $row['correct_options'] = implode(',', $ticks);
        }

        $row['image'] = self::picture($files['image'] ?? null, 'questions', $old['image'] ?? null, !empty($in['remove_image']));
        $row['solution_image'] = self::picture($files['solution_image'] ?? null, 'solutions', $old['solution_image'] ?? null, !empty($in['remove_solution_image']));
        if ($inFigure && !$row['image']) {
            throw new InvalidArgumentException('The choices are inside the figure: add the figure.');
        }

        if ($old) {
            Db::update('teacher_questions', $row, 'id = ?', [$id]);
            foreach (['image', 'solution_image'] as $col) {
                if ($old[$col] && $old[$col] !== $row[$col]) {
                    self::dropFile((string)$old[$col]);
                }
            }
            return (int)$id;
        }
        return Db::insert('teacher_questions', $row + ['owner_id' => $tid]);
    }

    /**
     * A question the AI wrote and the teacher kept (lib/Dpp.php): into the
     * teacher's own pool like any of theirs, marked source 'ai', never the bank.
     */
    public static function poolFromAi(int $tid, array $in): int
    {
        $id = self::poolSave($tid, $in);
        if (self::kindReady()) {
            Db::run("UPDATE teacher_questions SET source = 'ai' WHERE id = ? AND owner_id = ?", [$id, $tid]);
        }
        return $id;
    }

    /** A picture from the form: a new upload, the old one kept, or none. */
    private static function picture(?array $file, string $subdir, ?string $current, bool $remove): ?string
    {
        $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_OK) {
            try {
                return Question::storeImage($file, $subdir);
            } catch (RuntimeException $e) {
                throw new InvalidArgumentException('The picture could not be used: it must be a JPG, PNG, GIF or WEBP.');
            }
        }
        if ($err !== UPLOAD_ERR_NO_FILE) {
            throw new InvalidArgumentException('The picture did not upload. Try a smaller file.');
        }
        return $remove ? null : ($current ?: null);
    }

    /** Delete a picture no question, bin row or pool question still uses (a sent copy shares it). */
    private static function dropFile(string $path): void
    {
        $cols = 'image, solution_image, option1_image, option2_image, option3_image, option4_image, option5_image, option6_image';
        if ((int)Db::value("SELECT COUNT(*) FROM questions WHERE ? IN ($cols)", [$path])
            + (int)Db::value("SELECT COUNT(*) FROM questions_trash WHERE ? IN ($cols)", [$path])
            + (int)Db::value('SELECT COUNT(*) FROM teacher_questions WHERE ? IN (image, solution_image)', [$path]) > 0) {
            return;
        }
        $full = APP_ROOT . '/' . ltrim($path, '/');
        if (str_starts_with($path, 'uploads/') && is_file($full)) {
            @unlink($full);
        }
    }

    /**
     * Delete one of the teacher's questions. A draft test loses it; a sent
     * test keeps its own copy.
     */
    public static function poolDelete(int $tid, int $id): void
    {
        $q = self::poolOne($tid, $id);
        if (!$q) {
            throw new InvalidArgumentException('That question is not yours to delete.');
        }
        Db::run("DELETE i FROM teacher_test_items i JOIN teacher_tests t ON t.id = i.test_id WHERE i.pool_question_id = ? AND t.status = 'draft'", [$id]);
        Db::run('DELETE FROM teacher_questions WHERE id = ?', [$id]);
        foreach (['image', 'solution_image'] as $col) {
            if ($q[$col]) {
                self::dropFile((string)$q[$col]);
            }
        }
    }

    // ---- building a test (teacher) ---------------------------------------------------

    public static function blank(string $kind = 'test'): array
    {
        $day = date('Y-m-d', strtotime('+1 day'));
        $b = [
            'kind' => 'test', 'title' => '', 'instructions' => '', 'opens' => $day . 'T10:00', 'closes' => $day . 'T22:00', 'duration_min' => 60,
            'marks_single_c' => 4, 'marks_single_w' => -1, 'marks_multi_c' => 4, 'marks_multi_w' => -2, 'multi_partial' => 1,
            'marks_num_c' => 4, 'marks_num_w' => 0, 'shuffle' => 1, 'batch_ids' => [], 'student_ids' => [], 'challenge_hours' => 0,
        ];
        if ($kind === 'dpp') {
            // Open from now, due in two days, no clock.
            $b = ['kind' => 'dpp', 'opens' => date('Y-m-d\TH:i'), 'closes' => date('Y-m-d', strtotime('+2 days')) . 'T22:00', 'duration_min' => 0] + $b;
        }
        return $b;
    }

    /** A saved test as the form shows it. */
    public static function form(array $t): array
    {
        $f = [];
        foreach (self::blank() as $k => $v) {
            $f[$k] = $t[$k] ?? $v;
        }
        foreach (['marks_single_c', 'marks_single_w', 'marks_multi_c', 'marks_multi_w', 'marks_num_c', 'marks_num_w'] as $k) {
            $f[$k] = self::num((float)$t[$k]);
        }
        $f['opens'] = date('Y-m-d\TH:i', (int)strtotime((string)$t['opens_at']));
        $f['closes'] = date('Y-m-d\TH:i', (int)strtotime((string)$t['closes_at']));
        $f['batch_ids'] = self::batchIds((int)$t['id']);
        $f['student_ids'] = self::studentIds((int)$t['id']);
        return $f;
    }

    /**
     * Make a test, or change one: everything while it is a draft; its title,
     * instructions and times once sent, until it opens.
     */
    public static function save(int $tid, array $in, ?int $id = null): int
    {
        $t = $id ? self::own($tid, $id) : null;
        // The kind is fixed when the paper is made.
        $kind = $t ? self::kindOf($t) : (($in['kind'] ?? 'test') === 'dpp' ? 'dpp' : 'test');
        $word = $kind === 'dpp' ? 'DPP' : 'test';
        if ($kind === 'dpp' && !self::kindReady()) {
            throw new InvalidArgumentException('DPPs need the database update (migration 097).');
        }
        if ($t && $t['status'] !== 'draft' && !($t['status'] === 'sent' && strtotime((string)$t['opens_at']) > time())) {
            throw new InvalidArgumentException('A ' . $word . ' that has opened can no longer be changed.');
        }
        $title = trim((string)preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > 160) {
            throw new InvalidArgumentException('Give the ' . $word . ' a title of up to 160 characters.');
        }
        $opens = DateTime::createFromFormat('Y-m-d\TH:i', (string)($in['opens'] ?? ''));
        $closes = DateTime::createFromFormat('Y-m-d\TH:i', (string)($in['closes'] ?? ''));
        if (!$opens || !$closes) {
            throw new InvalidArgumentException('Choose when the test opens and when it closes.');
        }
        if ($closes <= $opens) {
            throw new InvalidArgumentException('The ' . $word . ' must close after it opens.');
        }
        if ($closes->getTimestamp() <= time()) {
            throw new InvalidArgumentException('The closing time has already passed.');
        }
        if ($closes->getTimestamp() - $opens->getTimestamp() > self::MAX_DAYS * 86400) {
            throw new InvalidArgumentException('A ' . $word . ' may stay open for at most ' . self::MAX_DAYS . ' days.');
        }
        $minutes = (int)($in['duration_min'] ?? 0);
        // A DPP may have no clock (0): the student works until it closes.
        if (!($kind === 'dpp' && $minutes === 0) && ($minutes < 5 || $minutes > 600)) {
            throw new InvalidArgumentException($kind === 'dpp' ? 'Time for the DPP: 0 for no time limit, or 5 to 600 minutes.' : 'Time for the paper: 5 to 600 minutes.');
        }
        $row = [
            'title' => $title,
            'instructions' => mb_substr(trim((string)($in['instructions'] ?? '')), 0, 5000) ?: null,
            'opens_at' => $opens->format('Y-m-d H:i:00'),
            'closes_at' => $closes->format('Y-m-d H:i:00'),
            'duration_min' => $minutes,
        ];
        // Hours after publishing in which students may challenge a key (migration 079).
        // A DPP's result shows at once, so it has no window to challenge.
        if (KeyChallenge::ready()) {
            $row['challenge_hours'] = $kind === 'dpp' ? 0 : min(KeyChallenge::MAX_HOURS, max(0, (int)($in['challenge_hours'] ?? 0)));
        }
        if (!$t || $t['status'] === 'draft') {
            foreach (['marks_single_c', 'marks_multi_c', 'marks_num_c'] as $k) {
                $v = trim((string)($in[$k] ?? ''));
                if (!is_numeric($v) || (float)$v <= 0 || (float)$v > 100) {
                    throw new InvalidArgumentException('Marks for a correct answer: more than 0, up to 100.');
                }
                $row[$k] = round((float)$v, 2);
            }
            foreach (['marks_single_w', 'marks_multi_w', 'marks_num_w'] as $k) {
                $v = trim((string)($in[$k] ?? '0'));
                if (!is_numeric($v) || (float)$v > 0 || (float)$v < -100) {
                    throw new InvalidArgumentException('Marks for a wrong answer: 0 or a minus number, down to -100.');
                }
                $row[$k] = round((float)$v, 2);
            }
            $row['multi_partial'] = empty($in['multi_partial']) ? 0 : 1;
            $row['shuffle'] = empty($in['shuffle']) ? 0 : 1;

            $batchIds = array_values(array_unique(array_filter(array_map('intval', (array)($in['batch_ids'] ?? [])))));
            if (!$batchIds) {
                throw new InvalidArgumentException('Choose at least one of your batches.');
            }
            foreach ($batchIds as $b) {
                if (!Teacher::hasBatch($tid, $b)) {
                    throw new InvalidArgumentException('Choose only batches you teach.');
                }
            }
            // Chosen students (migration 067): each in one of the chosen batches; none: everyone in them.
            $studentIds = array_values(array_unique(array_filter(array_map('intval', (array)($in['student_ids'] ?? [])))));
            if ($studentIds) {
                if (!self::assignReady()) {
                    throw new InvalidArgumentException('Choosing students needs the database update (migration 067).');
                }
                $members = [];
                foreach ($batchIds as $b) {
                    array_push($members, ...array_map('intval', array_column(Batch::members($b), 'id')));
                }
                if (array_diff($studentIds, $members)) {
                    throw new InvalidArgumentException('Choose only students of the chosen batches.');
                }
            }
        }

        Db::begin();
        try {
            if ($t) {
                Db::update('teacher_tests', $row, 'id = ?', [$id]);
                if ($t['status'] === 'sent' && $t['pattern_id']) {
                    Db::update('exam_patterns', ['name' => mb_substr(self::KINDS[$kind] . ': ' . $title, 0, 120), 'instructions' => $row['instructions'],
                        'opens_at' => $row['opens_at'], 'closes_at' => $row['closes_at'], 'duration_min' => $minutes], 'id = ?', [(int)$t['pattern_id']]);
                }
            } else {
                $id = Db::insert('teacher_tests', $row + ['teacher_id' => $tid, 'status' => 'draft'] + (self::kindReady() ? ['kind' => $kind] : []));
            }
            if (isset($batchIds)) {
                Db::run('DELETE FROM teacher_test_batches WHERE test_id = ?', [$id]);
                foreach ($batchIds as $b) {
                    Db::insert('teacher_test_batches', ['test_id' => $id, 'batch_id' => $b]);
                }
            }
            if (isset($studentIds) && self::assignReady()) {
                Db::run('DELETE FROM teacher_test_students WHERE test_id = ?', [$id]);
                foreach ($studentIds as $sid) {
                    Db::insert('teacher_test_students', ['test_id' => $id, 'student_id' => $sid]);
                }
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        return (int)$id;
    }

    public static function find(int $id): ?array
    {
        return $id > 0 ? Db::one('SELECT t.*, au.display_name AS teacher_name FROM teacher_tests t LEFT JOIN admin_users au ON au.id = t.teacher_id WHERE t.id = ?', [$id]) : null;
    }

    /** The teacher's own test. */
    public static function own(int $tid, int $id): array
    {
        $t = self::find($id);
        if (!$t || (int)$t['teacher_id'] !== $tid) {
            throw new InvalidArgumentException('That test is not yours.');
        }
        return $t;
    }

    /** @return list<int> */
    public static function batchIds(int $id): array
    {
        return array_map('intval', array_column(Db::all('SELECT batch_id FROM teacher_test_batches WHERE test_id = ?', [$id]), 'batch_id'));
    }

    // ---- who it is for (migration 067) ----------------------------------------------------

    private static ?bool $assignReady = null;

    public static function assignReady(): bool
    {
        if (self::$assignReady === null) {
            try {
                self::$assignReady = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_test_students'");
            } catch (PDOException $e) {
                self::$assignReady = false;
            }
        }
        return self::$assignReady;
    }

    /**
     * SQL true when test $t (an alias) is for the student $sid (an SQL
     * expression): no chosen students, or they are one. Asked with the
     * batch check, never instead of it.
     */
    public static function assignedSql(string $t, string $sid): string
    {
        if (!self::assignReady()) {
            return '1=1';
        }
        $t = preg_replace('/[^a-z0-9_]/i', '', $t);
        return "(NOT EXISTS (SELECT 1 FROM teacher_test_students ts WHERE ts.test_id = $t.id)
                 OR EXISTS (SELECT 1 FROM teacher_test_students ts WHERE ts.test_id = $t.id AND ts.student_id = $sid))";
    }

    /** The chosen students of a test; empty: everyone in its batches. */
    public static function studentIds(int $id): array
    {
        return self::assignReady() ? array_map('intval', array_column(Db::all('SELECT student_id FROM teacher_test_students WHERE test_id = ?', [$id]), 'student_id')) : [];
    }

    /** Students the test is for now, with an email: for the emails. */
    public static function recipients(array $t): array
    {
        $assigned = str_replace('t.id', '?', self::assignedSql('t', 's.id'));
        return Db::all("SELECT s.id, s.name, s.email FROM students s
                         WHERE s.is_active = 1 AND s.deleted_at IS NULL AND s.email IS NOT NULL AND s.email <> ''
                           AND EXISTS (SELECT 1 FROM student_batches sb JOIN teacher_test_batches tb ON tb.batch_id = sb.batch_id
                                        WHERE sb.student_id = s.id AND sb.left_at IS NULL AND tb.test_id = ?)
                           AND $assigned", array_merge([(int)$t['id']], self::assignReady() ? [(int)$t['id'], (int)$t['id']] : []));
    }

    /**
     * Open tests closing within the next day: each student it is for who
     * has not started is reminded once (Notify kind class_test_due).
     *
     * @return int emails queued
     */
    public static function queueDueReminders(?int $now = null): int
    {
        $now ??= time();
        if (!self::ready()) {
            return 0;
        }
        $n = 0;
        foreach (Db::all("SELECT * FROM teacher_tests WHERE status = 'sent' AND opens_at <= ? AND closes_at > ? AND closes_at <= ?",
                     [date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now + 86400)]) as $t) {
            if (!Features::on(self::feature($t))) {
                continue;
            }
            $sat = array_flip(array_map('intval', array_column(Db::all('SELECT student_id FROM quiz_attempts WHERE teacher_test_id = ? AND student_id IS NOT NULL', [(int)$t['id']]), 'student_id')));
            $left = array_values(array_filter(self::recipients($t), static fn($r) => !isset($sat[(int)$r['id']])));
            $n += Notify::classTestDue($t, $left);
        }
        return $n;
    }

    public static function batchNames(int $id): string
    {
        return implode(', ', array_column(Db::all('SELECT b.name FROM teacher_test_batches tb JOIN batches b ON b.id = tb.batch_id WHERE tb.test_id = ? ORDER BY b.name', [$id]), 'name'));
    }

    private const LIST_SQL = "SELECT t.*, au.display_name AS teacher_name,
               (SELECT GROUP_CONCAT(b.name ORDER BY b.name SEPARATOR ', ') FROM teacher_test_batches tb JOIN batches b ON b.id = tb.batch_id WHERE tb.test_id = t.id) AS batch_names,
               (SELECT COUNT(*) FROM teacher_test_items i WHERE i.test_id = t.id) AS items,
               (SELECT COUNT(*) FROM quiz_attempts a WHERE a.teacher_test_id = t.id AND a.status <> 'in_progress') AS sat
          FROM teacher_tests t
          LEFT JOIN admin_users au ON au.id = t.teacher_id";

    /** The teacher's papers of one kind, newest first. */
    public static function forTeacher(int $tid, string $kind = 'test'): array
    {
        return Db::all(self::LIST_SQL . ' WHERE t.teacher_id = ? AND ' . self::kindSql('t', $kind) . ' ORDER BY t.opens_at DESC, t.id DESC LIMIT 300', [$tid]);
    }

    /** Every teacher's tests, for the admin, kept to their branches. */
    public static function forAdmin(): array
    {
        $branch = Branch::andIn('b');
        $where = $branch === '' ? '' : " WHERE EXISTS (SELECT 1 FROM teacher_test_batches tb JOIN batches b ON b.id = tb.batch_id WHERE tb.test_id = t.id$branch)";
        return Db::all(self::LIST_SQL . $where . ' ORDER BY t.opens_at DESC, t.id DESC LIMIT 500');
    }

    /**
     * Who may see a test's paper and results and publish them: its teacher,
     * or an admin whose branches hold every one of its batches.
     */
    public static function mayManage(array $staff, array $t): bool
    {
        $role = (string)($staff['role'] ?? '');
        if ($role === ROLE_TEACHER) {
            return (int)$t['teacher_id'] === (int)$staff['id'];
        }
        if (!in_array($role, [ROLE_ADMIN, ROLE_SUPER], true)) {
            return false;
        }
        foreach (self::batchIds((int)$t['id']) as $b) {
            $batch = Batch::find($b);
            if (!$batch || !Branch::allows($batch['branch_id'] !== null ? (int)$batch['branch_id'] : null)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The paper in order. Before sending, a pool question shows the pool's
     * row and a bank question the bank's; after, the questions row the
     * students are served.
     */
    /**
     * A sent test's question (its copy in the bank table) whose key its
     * teacher may correct, with the pool question it was copied from.
     *
     * @return array{question:array,pool_id:?int}|null
     */
    public static function copyOf(array $t, int $qid): ?array
    {
        if ($t['status'] !== 'sent') {
            return null;
        }
        $item = Db::one('SELECT pool_question_id FROM teacher_test_items WHERE test_id = ? AND question_id = ?', [(int)$t['id'], $qid]);
        $q = $item ? Question::find($qid) : null;
        return $q ? ['question' => $q, 'pool_id' => $item['pool_question_id'] !== null ? (int)$item['pool_question_id'] : null] : null;
    }

    /**
     * After a copy's key was corrected (lib/Rescore.php), the teacher's own
     * pool question takes the same key, so the next test is right too.
     */
    public static function keyToPool(int $tid, int $poolId, array $copy): void
    {
        Db::run('UPDATE teacher_questions SET correct_options = ?, numerical_answer = ? WHERE id = ? AND owner_id = ?',
            [$copy['correct_options'], $copy['numerical_answer'], $poolId, $tid]);
    }

    public static function items(int $id): array
    {
        $rows = Db::all('SELECT * FROM teacher_test_items WHERE test_id = ? ORDER BY pos, id', [$id]);
        $out = [];
        foreach ($rows as $r) {
            $q = null;
            if ($r['question_id'] !== null) {
                $q = Db::one('SELECT q.*, c.name AS chapter_name FROM questions q LEFT JOIN chapters c ON c.id = q.chapter_id WHERE q.id = ?', [(int)$r['question_id']]);
            } elseif ($r['pool_question_id'] !== null) {
                $q = Db::one('SELECT tq.*, c.name AS chapter_name FROM teacher_questions tq LEFT JOIN chapters c ON c.id = tq.chapter_id WHERE tq.id = ?', [(int)$r['pool_question_id']]);
            } elseif ($r['bank_question_id'] !== null) {
                $q = Db::one('SELECT q.*, c.name AS chapter_name FROM questions q LEFT JOIN chapters c ON c.id = q.chapter_id WHERE q.id = ?', [(int)$r['bank_question_id']]);
            }
            if ($q) {
                // What a written question is worth: its section once sent, else the pool's.
                $q['marks'] = $r['section_id'] !== null
                    ? Db::value('SELECT marks_correct FROM exam_sections WHERE id = ?', [(int)$r['section_id']])
                    : ($q['marks'] ?? null);
            }
            $out[] = $r + ['from' => $r['pool_question_id'] !== null ? 'pool' : 'bank', 'q' => $q];
        }
        return $out;
    }

    /** Questions of each kind in the paper, in the order the sections run. */
    public static function counts(array $items): array
    {
        $n = array_fill_keys(array_keys(self::TYPES), 0);
        foreach ($items as $i) {
            if ($i['q'] && isset($n[$i['q']['question_type']])) {
                $n[$i['q']['question_type']]++;
            }
        }
        return array_filter($n);
    }

    private static function draft(int $tid, int $id): array
    {
        $t = self::own($tid, $id);
        if ($t['status'] !== 'draft') {
            throw new InvalidArgumentException('The paper of a sent test cannot be changed.');
        }
        return $t;
    }

    private static function nextPos(int $id): int
    {
        return (int)Db::value('SELECT COALESCE(MAX(pos), 0) + 1 FROM teacher_test_items WHERE test_id = ?', [$id]);
    }

    private static function room(int $id, int $want): int
    {
        $left = self::MAX_ITEMS - (int)Db::value('SELECT COUNT(*) FROM teacher_test_items WHERE test_id = ?', [$id]);
        if ($left <= 0) {
            throw new InvalidArgumentException('A paper holds at most ' . self::MAX_ITEMS . ' questions.');
        }
        return min($left, $want);
    }

    /** Add questions from the teacher's own pool; returns how many were new. */
    public static function addPool(int $tid, int $id, array $poolIds): int
    {
        $t = self::draft($tid, $id);
        $added = 0;
        $pos = self::nextPos($id);
        foreach (array_unique(array_map('intval', $poolIds)) as $qid) {
            $q = self::poolOne($tid, $qid);
            // A DPP is marked the moment it is handed in, so it holds no written answer.
            if (!$q || (self::kindOf($t) === 'dpp' && $q['question_type'] === 'subjective')
                || Db::value('SELECT 1 FROM teacher_test_items WHERE test_id = ? AND pool_question_id = ?', [$id, $qid])) {
                continue;
            }
            self::room($id, 1);
            Db::insert('teacher_test_items', ['test_id' => $id, 'pos' => $pos++, 'pool_question_id' => $qid]);
            $added++;
        }
        return $added;
    }

    /**
     * Add bank questions picked at random from one chapter, of a kind, a
     * level and a topic of the chapter if chosen, never one already in the
     * paper or a passage's.
     */
    public static function addBank(int $tid, int $id, int $chapterId, string $type, string $level, int $count, int $topicId = 0): int
    {
        self::draft($tid, $id);
        if (!self::chapterAllowed($tid, $chapterId)) {
            throw new InvalidArgumentException('Choose a chapter of a subject you teach.');
        }
        if ($count < 1 || $count > self::MAX_BANK_PICK) {
            throw new InvalidArgumentException('Add 1 to ' . self::MAX_BANK_PICK . ' questions at a time.');
        }
        $count = self::room($id, $count);
        $sql = "SELECT q.id FROM questions q JOIN chapters c ON c.id = q.chapter_id
                 WHERE q.chapter_id = ? AND q.is_active = 1" . Question::verifiedSql('q') . " AND c.is_visible = 1 AND q.passage_id IS NULL
                   AND q.question_type IN ('single','multiple','numerical')
                   AND q.id NOT IN (SELECT bank_question_id FROM teacher_test_items WHERE test_id = ? AND bank_question_id IS NOT NULL)";
        $args = [$chapterId, $id];
        if (in_array($type, self::BANK_TYPES, true)) {
            $sql .= ' AND q.question_type = ?';
            $args[] = $type;
        }
        if (isset(self::LEVELS[$level])) {
            $sql .= ' AND q.difficulty = ?';
            $args[] = $level;
        }
        if ($topicId > 0) {
            // A topic of this chapter only (migration 061).
            if (!Question::topicReady() || !Db::value('SELECT 1 FROM topics WHERE id = ? AND chapter_id = ?', [$topicId, $chapterId])) {
                throw new InvalidArgumentException('Choose a topic of that chapter.');
            }
            $sql .= ' AND q.topic_id = ?';
            $args[] = $topicId;
        }
        $ids = array_map('intval', array_column(Db::all($sql . ' ORDER BY RAND() LIMIT ' . $count, $args), 'id'));
        $pos = self::nextPos($id);
        foreach ($ids as $qid) {
            Db::insert('teacher_test_items', ['test_id' => $id, 'pos' => $pos++, 'bank_question_id' => $qid]);
        }
        return count($ids);
    }

    public static function removeItem(int $tid, int $id, int $itemId): void
    {
        self::draft($tid, $id);
        Db::run('DELETE FROM teacher_test_items WHERE id = ? AND test_id = ?', [$itemId, $id]);
    }

    /** Delete a draft, or cancel a sent test nobody has started. */
    public static function cancel(int $tid, int $id): string
    {
        $t = self::own($tid, $id);
        if ($t['status'] === 'draft') {
            Db::run('DELETE FROM teacher_tests WHERE id = ?', [$id]);
            return 'deleted';
        }
        if ($t['status'] !== 'sent') {
            throw new InvalidArgumentException('That test is already cancelled.');
        }
        if (Db::value('SELECT 1 FROM quiz_attempts WHERE teacher_test_id = ? LIMIT 1', [$id])) {
            throw new InvalidArgumentException('Students have already started this test, so it cannot be cancelled.');
        }
        Db::update('teacher_tests', ['status' => 'cancelled'], 'id = ?', [$id]);
        StaffAudit::log('tests.cancel', (string)$t['title'] . ' (' . self::batchNames($id) . ')');
        return 'cancelled';
    }

    /**
     * Send the test to its batches: make its pattern and sections, copy each
     * pool question into questions, and fix the paper.
     */
    public static function send(int $tid, int $id): void
    {
        $t = self::draft($tid, $id);
        $dpp = self::kindOf($t) === 'dpp';
        $items = self::items($id);
        if (!$items) {
            throw new InvalidArgumentException('Add at least one question before sending.');
        }
        $batchIds = self::batchIds($id);
        if (!$batchIds) {
            throw new InvalidArgumentException('Choose at least one batch before sending.');
        }
        foreach ($batchIds as $b) {
            if (!Teacher::hasBatch($tid, $b)) {
                throw new InvalidArgumentException('You no longer teach one of the batches chosen. Change the batches and send again.');
            }
        }
        if (strtotime((string)$t['closes_at']) <= time()) {
            throw new InvalidArgumentException('The closing time has already passed. Change the times and send again.');
        }
        foreach ($items as $i) {
            if (!$i['q']) {
                throw new InvalidArgumentException('A question in this paper no longer exists. Remove it and send again.');
            }
            if ($i['from'] === 'bank' && (int)$i['q']['is_active'] !== 1) {
                throw new InvalidArgumentException('A bank question in this paper has been hidden from the bank. Remove it and send again.');
            }
            if ($dpp && $i['q']['question_type'] === 'subjective') {
                throw new InvalidArgumentException('A DPP is marked the moment it is handed in, so it cannot hold a written answer. Remove it and send again.');
            }
        }

        // The course: the batches' one course, else the first question's.
        $courses = array_values(array_unique(array_filter(array_map(static fn($b) => (string)(Batch::find($b)['category'] ?? ''), $batchIds))));
        $category = count($courses) === 1 ? $courses[0] : (string)(Db::value('SELECT category FROM chapters WHERE id = ?', [(int)$items[0]['q']['chapter_id']]) ?: '');

        $counts = self::counts($items);
        Db::begin();
        try {
            $patternId = Db::insert('exam_patterns', [
                'name' => mb_substr(self::label($t) . ': ' . $t['title'], 0, 120),
                'code' => 'teacher_test_' . $id,
                'mode' => 'teacher',
                'category' => $category !== '' ? $category : null,
                'duration_min' => (int)$t['duration_min'],
                'instructions' => $t['instructions'],
                'is_active' => 0,
                'opens_at' => $t['opens_at'],
                'closes_at' => $t['closes_at'],
                'max_attempts' => 1,
                // A written answer is typed and photographed on the Modern screen
                // only; a DPP is practice, often with no clock, so Modern too.
                'ui_allowed' => isset($counts['subjective']) || $dpp ? 'modern' : 'both',
                'ui_default' => 'modern',
            ]);
            $marks = [
                'single' => [$t['marks_single_c'], $t['marks_single_w'], 'none'],
                'multiple' => [$t['marks_multi_c'], $t['marks_multi_w'], (int)$t['multi_partial'] ? 'jee_adv_partial' : 'none'],
                'numerical' => [$t['marks_num_c'], $t['marks_num_w'], 'none'],
            ];
            $sectionOf = [];
            $no = 0;
            foreach ($counts as $type => $n) {
                if ($type === 'subjective') {
                    continue;
                }
                $no++;
                $sectionOf[$type] = Db::insert('exam_sections', [
                    'pattern_id' => $patternId, 'section_no' => $no, 'name' => self::TYPES[$type], 'question_type' => $type,
                    'question_count' => $n, 'marks_correct' => $marks[$type][0], 'marks_wrong' => $marks[$type][1],
                    'marks_unattempted' => 0, 'partial_scheme' => $marks[$type][2], 'sort_order' => $no,
                ]);
            }
            // Written questions: a section for each value they are worth, so
            // the paper's full marks add up section by section as ever.
            $byMarks = [];
            foreach ($items as $i) {
                if ($i['q']['question_type'] === 'subjective') {
                    $byMarks[self::num((float)$i['q']['marks'])][] = $i;
                }
            }
            ksort($byMarks, SORT_NUMERIC);
            $writtenOf = [];
            foreach ($byMarks as $m => $rows) {
                $no++;
                $writtenOf[$m] = Db::insert('exam_sections', [
                    'pattern_id' => $patternId, 'section_no' => $no, 'name' => 'Written answer, ' . $m . ' mark' . ((float)$m === 1.0 ? '' : 's'),
                    'question_type' => 'subjective', 'question_count' => count($rows), 'marks_correct' => (float)$m, 'marks_wrong' => 0,
                    'marks_unattempted' => 0, 'partial_scheme' => 'none', 'sort_order' => $no,
                ]);
            }
            foreach ($items as $i) {
                $qid = $i['from'] === 'bank' ? (int)$i['bank_question_id'] : self::copy($i['q']);
                $type = (string)$i['q']['question_type'];
                $section = $type === 'subjective' ? $writtenOf[self::num((float)$i['q']['marks'])] : $sectionOf[$type];
                Db::update('teacher_test_items', ['question_id' => $qid, 'section_id' => $section], 'id = ?', [(int)$i['id']]);
            }
            // A DPP's results are out from the start: each paper shows its marks when handed in.
            Db::update('teacher_tests', ['status' => 'sent', 'pattern_id' => $patternId, 'sent_at' => date('Y-m-d H:i:s')]
                + ($dpp ? ['results_at' => date('Y-m-d H:i:s'), 'results_by' => $tid] : []), 'id = ?', [$id]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        // The students it is for are told (optional kind class_test_new); never stops the send.
        try {
            $t = self::find($id);
            if ($t) {
                StaffAudit::log('tests.send', ($dpp ? 'DPP: ' : '') . (string)$t['title'] . ' (' . self::batchNames($id) . ')', ['opens' => $t['opens_at'], 'closes' => $t['closes_at']]);
                Notify::classTestNew($t, self::recipients($t));
            }
        } catch (Throwable $e) {
            error_log('Class test email failed: ' . $e->getMessage());
        }
    }

    /** The frozen copy a sent paper serves: never active, never in the bank's pages. */
    private static function copy(array $q): int
    {
        $category = (string)(Db::value('SELECT category FROM chapters WHERE id = ?', [(int)$q['chapter_id']]) ?: '');
        $text = $q['question'] . ' ' . $q['solution'] . ' ' . implode(' ', [$q['option1'], $q['option2'], $q['option3'], $q['option4']]);
        return Db::insert('questions', [
            'chapter_id' => (int)$q['chapter_id'],
            'category' => $category,
            'question_type' => $q['question_type'],
            'question' => $q['question'],
            'image' => $q['image'],
            'option1' => $q['option1'], 'option2' => $q['option2'], 'option3' => $q['option3'], 'option4' => $q['option4'],
            'options_in_figure' => (int)$q['options_in_figure'],
            'correct_options' => $q['correct_options'],
            'numerical_answer' => $q['numerical_answer'],
            'numerical_tolerance' => $q['numerical_tolerance'] ?? 0,
            'difficulty' => $q['difficulty'],
            'is_active' => 0,
            'solution' => $q['solution'],
            'solution_image' => $q['solution_image'],
            'has_latex' => str_contains($text, '$') || str_contains($text, '\\(') ? 1 : 0,
            'source' => 'teacher',
        ]);
    }

    // ---- sitting it (student) ----------------------------------------------------------

    /** draft, cancelled, upcoming, open or closed. */
    public static function state(array $t, ?int $now = null): string
    {
        $now ??= time();
        if ($t['status'] !== 'sent') {
            return (string)$t['status'];
        }
        if ($now < strtotime((string)$t['opens_at'])) {
            return 'upcoming';
        }
        return $now < strtotime((string)$t['closes_at']) ? 'open' : 'closed';
    }

    /** Whether the test is for the student: in one of its batches now, and one of its chosen students if it has any. */
    public static function forBatchOf(array $t, int $sid): bool
    {
        if (!array_intersect(self::batchIds((int)$t['id']), Batch::idsOf($sid))) {
            return false;
        }
        $chosen = self::studentIds((int)$t['id']);
        return !$chosen || in_array($sid, $chosen, true);
    }

    /** The student's paper for this test, if they started one. */
    public static function attemptOf(int $testId, int $sid): ?array
    {
        return Db::one('SELECT * FROM quiz_attempts WHERE teacher_test_id = ? AND student_id = ? ORDER BY id DESC LIMIT 1', [$testId, $sid]);
    }

    /** The papers of one kind of the student's batches, open and coming first, with their paper. */
    public static function forStudent(int $sid, string $kind = 'test'): array
    {
        $batches = Batch::idsOf($sid);
        if (!$batches || !self::ready() || ($kind === 'dpp' && !self::kindReady())) {
            return [];
        }
        $in = implode(',', array_map('intval', $batches));
        $rows = Db::all("SELECT t.id, t.title, t.instructions, t.opens_at, t.closes_at, t.duration_min, t.status, t.results_at,
                                " . (self::kindReady() ? 't.kind' : "'test' AS kind") . ",
                                au.display_name AS teacher_name,
                                (SELECT COUNT(*) FROM teacher_test_items i WHERE i.test_id = t.id) AS items,
                                a.id AS attempt_id, a.status AS attempt_status, a.score, a.max_score, a.result_hidden, a.deadline_at
                           FROM teacher_tests t
                           LEFT JOIN admin_users au ON au.id = t.teacher_id
                           LEFT JOIN quiz_attempts a ON a.id = (SELECT MAX(x.id) FROM quiz_attempts x WHERE x.teacher_test_id = t.id AND x.student_id = ?)
                          WHERE t.status = 'sent' AND " . self::kindSql('t', $kind) . "
                            AND (a.id IS NOT NULL OR (EXISTS (SELECT 1 FROM teacher_test_batches tb WHERE tb.test_id = t.id AND tb.batch_id IN ($in))
                                                      AND " . self::assignedSql('t', '?') . "))
                            AND t.closes_at >= NOW() - INTERVAL " . self::LIST_DAYS . ' DAY
                          ORDER BY t.closes_at < NOW(), t.opens_at, t.id', self::assignReady() ? [$sid, $sid] : [$sid]);
        return $rows;
    }

    /** Open papers of one kind of the student's batches they have not started, for the menu. */
    public static function openCount(int $sid, string $kind = 'test'): int
    {
        $n = 0;
        foreach (self::forStudent($sid, $kind) as $t) {
            if ($t['attempt_id'] === null && self::state($t) === 'open') {
                $n++;
            }
        }
        return $n;
    }

    /** Why this student may not start this test now, or null. */
    public static function startBlock(array $t, ?int $sid): ?string
    {
        $word = self::kindOf($t) === 'dpp' ? 'DPP' : 'test';
        if ($sid === null) {
            return self::kindOf($t) === 'dpp' ? 'DPPs are for the signed-in students of the batch.' : 'Class tests are for the signed-in students of the batch.';
        }
        if ($t['status'] !== 'sent') {
            return 'This ' . $word . ' is not open.';
        }
        if (!self::forBatchOf($t, $sid)) {
            return 'This ' . $word . ' is for another batch.';
        }
        if (self::attemptOf((int)$t['id'], $sid)) {
            return 'You have already sat this ' . $word . '.';
        }
        $state = self::state($t);
        if ($state === 'upcoming') {
            return 'This ' . $word . ' opens on ' . fmt_datetime((string)$t['opens_at']) . '.';
        }
        if ($state === 'closed') {
            return 'This ' . $word . ' closed on ' . fmt_datetime((string)$t['closes_at']) . '.';
        }
        return null;
    }

    /** The sections the paper runs in, with their marking, for the instructions page. */
    public static function sections(array $t): array
    {
        if (empty($t['pattern_id'])) {
            return [];
        }
        return Db::all('SELECT s.*, (SELECT COUNT(*) FROM teacher_test_items i WHERE i.test_id = ? AND i.section_id = s.id) AS question_count
                          FROM exam_sections s WHERE s.pattern_id = ? ORDER BY s.sort_order, s.section_no', [(int)$t['id'], (int)$t['pattern_id']]);
    }

    /** Minutes the student would get if they started now: the paper's time, or less near the close. */
    public static function minutesNow(array $t): int
    {
        $left = (int)ceil((strtotime((string)$t['closes_at']) - time()) / 60);
        // A DPP with no clock runs until it closes.
        return self::untimed($t) ? max(1, $left) : max(1, min((int)$t['duration_min'], $left));
    }

    /** Start the student's paper. */
    public static function start(array $t, array $student, ?string $ui): int
    {
        $sid = !empty($student['id']) ? (int)$student['id'] : null;
        $lock = 'pn_tt_' . (int)$t['id'] . '_' . (int)$sid;
        Db::value('SELECT GET_LOCK(?, 5)', [$lock]);
        try {
            $why = self::startBlock($t, $sid);
            if ($why !== null) {
                throw new RuntimeException($why);
            }
            $pattern = Pattern::find((int)$t['pattern_id']);
            if (!$pattern) {
                throw new RuntimeException('That test is not set up yet.');
            }
            $sectionOf = [];
            foreach (Pattern::sections((int)$pattern['id']) as $s) {
                $sectionOf[(int)$s['id']] = (int)$s['id'];
            }
            $bySection = [];
            $chapters = [];
            foreach (Db::all('SELECT i.question_id, i.section_id, q.chapter_id FROM teacher_test_items i JOIN questions q ON q.id = i.question_id
                               WHERE i.test_id = ? ORDER BY i.pos, i.id', [(int)$t['id']]) as $r) {
                $section = $sectionOf[(int)$r['section_id']] ?? null;
                if ($section === null) {
                    continue;
                }
                $bySection[$section][] = ['question_id' => (int)$r['question_id'], 'section_id' => $section];
                $chapters[(int)$r['chapter_id']] = true;
            }
            $picked = [];
            foreach ($sectionOf as $section) {
                $rows = $bySection[$section] ?? [];
                if ((int)$t['shuffle']) {
                    shuffle($rows);
                }
                array_push($picked, ...$rows);
            }
            if (!$picked) {
                throw new RuntimeException('That test has no questions.');
            }
            return Attempt::startTeacher($student, $t, $pattern, $picked, array_keys($chapters), (string)($pattern['category'] ?? ''), $ui);
        } finally {
            Db::value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    // ---- results ------------------------------------------------------------------------

    /**
     * Every student of the test's batches now, and anyone who sat it since
     * leaving, with their paper: name, roll number and marks only (F8).
     */
    public static function roster(array $t): array
    {
        $rows = Db::all("SELECT s.id, s.name, s.roll_no,
                                a.id AS attempt_id, a.status, a.score, a.max_score, a.correct_count, a.wrong_count,
                                a.attempted_count, a.total_questions, a.submitted_at, a.started_at,
                                (SELECT COUNT(*) FROM attempt_answers aa WHERE aa.attempt_id = a.id AND aa.result = 'pending') AS to_check
                           FROM students s
                           LEFT JOIN quiz_attempts a ON a.id = (SELECT MAX(x.id) FROM quiz_attempts x WHERE x.teacher_test_id = ? AND x.student_id = s.id)
                          WHERE s.deleted_at IS NULL
                            AND (a.id IS NOT NULL OR (EXISTS (SELECT 1 FROM student_batches sb JOIN teacher_test_batches tb ON tb.batch_id = sb.batch_id
                                                              WHERE sb.student_id = s.id AND sb.left_at IS NULL AND tb.test_id = ?)
                                                      AND " . str_replace('t.id', '?', self::assignedSql('t', 's.id')) . "))
                          ORDER BY (a.status IS NULL OR a.status = 'in_progress'), a.score DESC, s.name",
            array_merge([(int)$t['id'], (int)$t['id']], self::assignReady() ? [(int)$t['id'], (int)$t['id']] : []));
        $rank = 0;
        $last = null;
        $n = 0;
        foreach ($rows as &$r) {
            $r['rank'] = null;
            if ($r['status'] !== null && $r['status'] !== 'in_progress') {
                $n++;
                if ($last === null || (float)$r['score'] !== $last) {
                    $rank = $n;
                    $last = (float)$r['score'];
                }
                $r['rank'] = $rank;
            }
        }
        unset($r);
        return $rows;
    }

    /** Students, papers handed in, average and top score of a roster. */
    public static function summary(array $roster): array
    {
        $scores = [];
        $max = 0.0;
        foreach ($roster as $r) {
            if ($r['rank'] !== null) {
                $scores[] = (float)$r['score'];
                $max = max($max, (float)$r['max_score']);
            }
        }
        return [
            'students' => count($roster),
            'sat' => count($scores),
            'avg' => $scores ? array_sum($scores) / count($scores) : null,
            'top' => $scores ? max($scores) : null,
            'max' => $max,
        ];
    }

    /** Why the results cannot be published now, or null. */
    public static function publishBlock(array $t): ?string
    {
        if ($t['status'] !== 'sent') {
            return 'Only a sent test has results.';
        }
        if (!empty($t['results_at'])) {
            return 'The results are already published.';
        }
        if (time() < strtotime((string)$t['closes_at']) + Attempt::GRACE_SECONDS) {
            return 'Results can be published once the test has closed (' . fmt_datetime((string)$t['closes_at']) . ').';
        }
        $n = self::pendingCount((int)$t['id']);
        if ($n > 0) {
            return $n . ' written answer' . ($n === 1 ? '' : 's') . ' still to check before the results can be published.';
        }
        return null;
    }

    /**
     * Publish the results: close any paper still open, show every paper's
     * marks and answers to its student, and email each their result.
     */
    public static function publish(array $staff, int $id): int
    {
        $t = self::find($id);
        if (!$t || !self::mayManage($staff, $t)) {
            throw new InvalidArgumentException('That test is not yours to publish.');
        }
        $why = self::publishBlock($t);
        if ($why !== null) {
            throw new InvalidArgumentException($why);
        }
        foreach (Db::all("SELECT id FROM quiz_attempts WHERE teacher_test_id = ? AND status = 'in_progress'", [$id]) as $a) {
            Attempt::submit((int)$a['id'], true);
        }
        // A paper closed just now may hold written answers nobody has checked.
        $why = self::publishBlock($t);
        if ($why !== null) {
            throw new InvalidArgumentException($why);
        }
        $claimed = Db::run('UPDATE teacher_tests SET results_at = NOW(), results_by = ? WHERE id = ? AND results_at IS NULL', [(int)$staff['id'], $id])->rowCount();
        if (!$claimed) {
            throw new InvalidArgumentException('The results are already published.');
        }
        Db::run('UPDATE quiz_attempts SET result_hidden = 0 WHERE teacher_test_id = ?', [$id]);
        $papers = Db::all("SELECT * FROM quiz_attempts WHERE teacher_test_id = ? AND status <> 'in_progress' AND student_id IS NOT NULL", [$id]);
        if (get_setting('show_result_to_student') === '1' && Notify::canLink()) {
            foreach ($papers as $a) {
                try {
                    Notify::testResult($a);
                } catch (Throwable $e) {
                    error_log('class test result email for attempt ' . $a['id'] . ': ' . $e->getMessage());
                }
            }
        }
        StaffAudit::log('tests.publish', (string)$t['title'] . ' (' . self::batchNames($id) . ')', ['papers' => count($papers)], $staff);
        return count($papers);
    }

    /** Tests the teacher may publish now, for the bell. */
    public static function waitingToPublish(int $tid): array
    {
        return Db::all("SELECT id, title, closes_at FROM teacher_tests WHERE teacher_id = ? AND status = 'sent' AND results_at IS NULL
                         AND closes_at <= NOW() AND closes_at >= NOW() - INTERVAL 30 DAY ORDER BY closes_at DESC LIMIT 20", [$tid]);
    }

    // ---- written answers (migration 053) ------------------------------------------------

    /** Whether the student added photos to this written answer. */
    public static function hasFiles(int $attemptId, int $questionId): bool
    {
        try {
            return (bool)Db::value('SELECT 1 FROM answer_files WHERE attempt_id = ? AND question_id = ? LIMIT 1', [$attemptId, $questionId]);
        } catch (PDOException $e) {
            return false;
        }
    }

    /** @return array<int, list<array>> question id => its photos, oldest first */
    public static function files(int $attemptId): array
    {
        $out = [];
        try {
            foreach (Db::all('SELECT * FROM answer_files WHERE attempt_id = ? ORDER BY id', [$attemptId]) as $f) {
                $out[(int)$f['question_id']][] = $f;
            }
        } catch (PDOException $e) {
        }
        return $out;
    }

    /** The photos of an attempt as the test screen holds them: id and address. */
    public static function filesForScreen(int $attemptId): array
    {
        $out = [];
        foreach (self::files($attemptId) as $qid => $rows) {
            foreach ($rows as $f) {
                $out[$qid][] = ['id' => (int)$f['id'], 'url' => url('student/answer_file.php?id=' . (int)$f['id'])];
            }
        }
        return $out;
    }

    /** A written question of this running paper, or why not. */
    private static function writtenOf(array $attempt, int $questionId): void
    {
        if ($attempt['mode'] !== 'teacher' || !Attempt::acceptsAnswers($attempt)) {
            throw new InvalidArgumentException('This paper no longer takes answers.');
        }
        if (Db::value("SELECT q.question_type FROM attempt_questions aq JOIN questions q ON q.id = aq.question_id
                        WHERE aq.attempt_id = ? AND aq.question_id = ?", [(int)$attempt['id'], $questionId]) !== 'subjective') {
            throw new InvalidArgumentException('Photos go with a written question only.');
        }
    }

    /**
     * Keep a photo of the student's working for one written question of
     * their running paper. Type from the content (rule 8), our own name.
     *
     * @throws InvalidArgumentException with a message for the screen
     */
    public static function addFile(array $attempt, int $questionId, ?array $file): void
    {
        self::writtenOf($attempt, $questionId);
        if (count(self::files((int)$attempt['id'])[$questionId] ?? []) >= self::MAX_FILES) {
            throw new InvalidArgumentException('Up to ' . self::MAX_FILES . ' photos for one answer. Remove one to add another.');
        }
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
            throw new InvalidArgumentException('The photo did not arrive. Try again.');
        }
        $bytes = (int)filesize((string)$file['tmp_name']);
        if ($bytes <= 0 || $bytes > self::MAX_FILE_BYTES) {
            throw new InvalidArgumentException('That photo is too large.');
        }
        $info = @getimagesize((string)$file['tmp_name']);
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
        if ($ext === null) {
            throw new InvalidArgumentException('That is not a photo (JPG, PNG or WEBP).');
        }
        $dir = APP_ROOT . '/' . self::FILE_DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            throw new RuntimeException('The photo could not be kept.');
        }
        $name = (int)$attempt['id'] . '_' . $questionId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file((string)$file['tmp_name'], $dir . '/' . $name)) {
            throw new RuntimeException('The photo could not be kept.');
        }
        Db::insert('answer_files', ['attempt_id' => (int)$attempt['id'], 'question_id' => $questionId, 'path' => self::FILE_DIR . '/' . $name, 'bytes' => $bytes]);
    }

    /** Take a photo off the student's running paper. */
    public static function removeFile(array $attempt, int $fileId): void
    {
        $f = Db::one('SELECT * FROM answer_files WHERE id = ? AND attempt_id = ?', [$fileId, (int)$attempt['id']]);
        if (!$f) {
            throw new InvalidArgumentException('That photo is not on this paper.');
        }
        self::writtenOf($attempt, (int)$f['question_id']);
        Db::run('DELETE FROM answer_files WHERE id = ?', [$fileId]);
        self::unlinkFile((string)$f['path']);
    }

    private static function unlinkFile(string $path): void
    {
        $full = APP_ROOT . '/' . $path;
        if (str_starts_with($path, self::FILE_DIR . '/') && is_file($full)) {
            @unlink($full);
        }
    }

    /** One photo with its paper, for the pages that send it after their own check. */
    public static function file(int $id): ?array
    {
        return $id > 0 ? Db::one('SELECT f.*, a.student_id, a.teacher_test_id FROM answer_files f JOIN quiz_attempts a ON a.id = f.attempt_id WHERE f.id = ?', [$id]) : null;
    }

    /** Send a photo inline. The asking page has checked who is asking. */
    public static function sendFile(array $f): void
    {
        $path = APP_ROOT . '/' . (string)$f['path'];
        if (!str_starts_with((string)$f['path'], self::FILE_DIR . '/') || !is_file($path)) {
            http_response_code(404);
            exit('This photo is missing.');
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream'));
        header('Content-Length: ' . (string)filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        readfile($path);
        exit;
    }

    /** Remove a student's written answers, photos and text (erasing the account); the marks stay. */
    public static function eraseStudent(int $studentId): void
    {
        try {
            Db::run("UPDATE attempt_answers aa JOIN quiz_attempts a ON a.id = aa.attempt_id JOIN questions q ON q.id = aa.question_id
                        SET aa.answer_value = NULL WHERE a.student_id = ? AND q.question_type = 'subjective'", [$studentId]);
            foreach (Db::all('SELECT f.id, f.path FROM answer_files f JOIN quiz_attempts a ON a.id = f.attempt_id WHERE a.student_id = ?', [$studentId]) as $f) {
                Db::run('DELETE FROM answer_files WHERE id = ?', [(int)$f['id']]);
                self::unlinkFile((string)$f['path']);
            }
        } catch (PDOException $e) {
        }
    }

    /** Remove the photos of one paper (deleting it). */
    public static function eraseAttempt(int $attemptId): void
    {
        foreach (self::files($attemptId) as $rows) {
            foreach ($rows as $f) {
                self::unlinkFile((string)$f['path']);
            }
        }
    }

    /** Written answers of a test's closed papers that wait for marks. */
    public static function pendingCount(int $testId): int
    {
        return (int)Db::value("SELECT COUNT(*) FROM attempt_answers aa JOIN quiz_attempts a ON a.id = aa.attempt_id
                                WHERE a.teacher_test_id = ? AND a.status <> 'in_progress' AND aa.result = 'pending'", [$testId]);
    }

    /** The teacher's tests with written answers waiting, for the bell. */
    public static function toCheck(int $tid): array
    {
        return Db::all("SELECT t.id, t.title, COUNT(*) AS n, MAX(a.submitted_at) AS last_at
                           FROM teacher_tests t JOIN quiz_attempts a ON a.teacher_test_id = t.id
                           JOIN attempt_answers aa ON aa.attempt_id = a.id AND aa.result = 'pending'
                          WHERE t.teacher_id = ? AND a.status <> 'in_progress'
                          GROUP BY t.id, t.title ORDER BY last_at DESC LIMIT 20", [$tid]);
    }

    /** The written questions of a sent test, in paper order, with how many wait and how many are checked. */
    public static function writtenQuestions(array $t): array
    {
        return Db::all("SELECT i.question_id, q.question, s.marks_correct AS marks,
                               (SELECT COUNT(*) FROM attempt_answers aa JOIN quiz_attempts a ON a.id = aa.attempt_id
                                 WHERE a.teacher_test_id = i.test_id AND a.status <> 'in_progress' AND aa.question_id = i.question_id AND aa.result = 'pending') AS waiting,
                               (SELECT COUNT(*) FROM answer_checks c JOIN quiz_attempts a ON a.id = c.attempt_id
                                 WHERE a.teacher_test_id = i.test_id AND c.question_id = i.question_id) AS checked
                          FROM teacher_test_items i JOIN questions q ON q.id = i.question_id
                          LEFT JOIN exam_sections s ON s.id = i.section_id
                         WHERE i.test_id = ? AND q.question_type = 'subjective' ORDER BY i.pos, i.id", [(int)$t['id']]);
    }

    /**
     * Every closed paper's answer to one written question: name and roll
     * number only (F8), the typed answer, the photos and any marks given.
     */
    public static function answersTo(array $t, int $questionId): array
    {
        $rows = Db::all("SELECT a.id AS attempt_id, s.name, s.roll_no, aa.answer_value, aa.result, c.marks, c.feedback, c.checked_at
                           FROM quiz_attempts a
                           JOIN students s ON s.id = a.student_id
                           JOIN attempt_answers aa ON aa.attempt_id = a.id AND aa.question_id = ?
                           LEFT JOIN answer_checks c ON c.attempt_id = a.id AND c.question_id = aa.question_id
                          WHERE a.teacher_test_id = ? AND a.status <> 'in_progress'
                          ORDER BY aa.result <> 'pending', s.name", [$questionId, (int)$t['id']]);
        foreach ($rows as &$r) {
            $r['files'] = self::files((int)$r['attempt_id'])[$questionId] ?? [];
        }
        unset($r);
        return $rows;
    }

    /** The teacher's marks and words on a paper's written answers: question id => row. */
    public static function checks(int $attemptId): array
    {
        try {
            return array_column(Db::all('SELECT * FROM answer_checks WHERE attempt_id = ?', [$attemptId]), null, 'question_id');
        } catch (PDOException $e) {
            return [];
        }
    }

    /**
     * Mark one written answer: marks from 0 to its section's full marks
     * (Scorer::manual()) and an optional word for the student; the paper is
     * added up again. The test's teacher, or an admin who may manage it.
     */
    public static function check(array $staff, array $t, int $attemptId, int $questionId, string $marks, string $feedback): void
    {
        if (!self::mayManage($staff, $t)) {
            throw new InvalidArgumentException('That test is not yours to check.');
        }
        $a = Attempt::find($attemptId);
        if (!$a || (int)$a['teacher_test_id'] !== (int)$t['id'] || $a['status'] === 'in_progress') {
            throw new InvalidArgumentException('That paper is not a finished paper of this test.');
        }
        $section = Db::one("SELECT s.* FROM attempt_questions aq JOIN exam_sections s ON s.id = aq.section_id JOIN questions q ON q.id = aq.question_id
                             WHERE aq.attempt_id = ? AND aq.question_id = ? AND q.question_type = 'subjective'", [$attemptId, $questionId]);
        if (!$section) {
            throw new InvalidArgumentException('That is not a written question of this paper.');
        }
        $marks = trim($marks);
        if (!is_numeric($marks)) {
            throw new InvalidArgumentException('Give the marks as a number.');
        }
        $mark = Scorer::manual($section, (float)$marks);
        $feedback = mb_substr(trim($feedback), 0, 2000);
        $before = Db::value('SELECT marks FROM answer_checks WHERE attempt_id = ? AND question_id = ?', [$attemptId, $questionId]);
        Db::begin();
        try {
            Db::run('INSERT INTO attempt_answers (attempt_id, question_id, marks_awarded, result) VALUES (?,?,?,?)
                     ON DUPLICATE KEY UPDATE marks_awarded = VALUES(marks_awarded), result = VALUES(result)',
                [$attemptId, $questionId, $mark['marks'], $mark['result']]);
            Db::run('INSERT INTO answer_checks (attempt_id, question_id, marks, feedback, checked_by, checked_at) VALUES (?,?,?,?,?,NOW())
                     ON DUPLICATE KEY UPDATE marks = VALUES(marks), feedback = VALUES(feedback), checked_by = VALUES(checked_by), checked_at = NOW()',
                [$attemptId, $questionId, $mark['marks'], $feedback !== '' ? $feedback : null, (int)$staff['id']]);
            Attempt::recount($attemptId);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        // A first check is ordinary work; marks changed afterwards are kept on record.
        if ($before !== false && $before !== null && (float)$before !== (float)$mark['marks']) {
            StaffAudit::log('tests.remark', (string)$t['title'] . ' (paper #' . $attemptId . ', question #' . $questionId . ')',
                ['from' => (float)$before, 'to' => (float)$mark['marks']], $staff);
        }
    }

    public static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    /** "+4 / -1" for a kind of question. */
    public static function marking(array $t, string $type): string
    {
        if ($type === 'subjective') {
            return 'marks set for each, checked by hand';
        }
        [$c, $w] = match ($type) {
            'multiple' => [$t['marks_multi_c'], $t['marks_multi_w']],
            'numerical' => [$t['marks_num_c'], $t['marks_num_w']],
            default => [$t['marks_single_c'], $t['marks_single_w']],
        };
        return '+' . self::num((float)$c) . ' / ' . ((float)$w < 0 ? '−' . self::num(abs((float)$w)) : '0')
            . ($type === 'multiple' && (int)$t['multi_partial'] ? ', part marks' : '');
    }
}
