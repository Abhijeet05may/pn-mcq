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
 */

declare(strict_types=1);

final class TeacherTest
{
    public const TYPES = ['single' => 'Single correct', 'multiple' => 'One or more correct', 'numerical' => 'Numerical'];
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

    private static ?bool $ready = null;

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
        return Db::all('SELECT c.id, c.name, c.category, c.subject_id FROM chapters c'
            . ($subjects !== null ? ' WHERE c.subject_id IN (' . implode(',', array_map('intval', $subjects)) . ')' : '')
            . ' ORDER BY c.category, c.sort_order, c.name');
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
        $inFigure = $type !== 'numerical' && !empty($in['options_in_figure']);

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

        if ($type === 'numerical') {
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

    public static function blank(): array
    {
        $day = date('Y-m-d', strtotime('+1 day'));
        return [
            'title' => '', 'instructions' => '', 'opens' => $day . 'T10:00', 'closes' => $day . 'T22:00', 'duration_min' => 60,
            'marks_single_c' => 4, 'marks_single_w' => -1, 'marks_multi_c' => 4, 'marks_multi_w' => -2, 'multi_partial' => 1,
            'marks_num_c' => 4, 'marks_num_w' => 0, 'shuffle' => 1, 'batch_ids' => [],
        ];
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
        return $f;
    }

    /**
     * Make a test, or change one: everything while it is a draft; its title,
     * instructions and times once sent, until it opens.
     */
    public static function save(int $tid, array $in, ?int $id = null): int
    {
        $t = $id ? self::own($tid, $id) : null;
        if ($t && $t['status'] !== 'draft' && !($t['status'] === 'sent' && strtotime((string)$t['opens_at']) > time())) {
            throw new InvalidArgumentException('A test that has opened can no longer be changed.');
        }
        $title = trim((string)preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > 160) {
            throw new InvalidArgumentException('Give the test a title of up to 160 characters.');
        }
        $opens = DateTime::createFromFormat('Y-m-d\TH:i', (string)($in['opens'] ?? ''));
        $closes = DateTime::createFromFormat('Y-m-d\TH:i', (string)($in['closes'] ?? ''));
        if (!$opens || !$closes) {
            throw new InvalidArgumentException('Choose when the test opens and when it closes.');
        }
        if ($closes <= $opens) {
            throw new InvalidArgumentException('The test must close after it opens.');
        }
        if ($closes->getTimestamp() <= time()) {
            throw new InvalidArgumentException('The closing time has already passed.');
        }
        if ($closes->getTimestamp() - $opens->getTimestamp() > self::MAX_DAYS * 86400) {
            throw new InvalidArgumentException('A test may stay open for at most ' . self::MAX_DAYS . ' days.');
        }
        $minutes = (int)($in['duration_min'] ?? 0);
        if ($minutes < 5 || $minutes > 600) {
            throw new InvalidArgumentException('Time for the paper: 5 to 600 minutes.');
        }
        $row = [
            'title' => $title,
            'instructions' => mb_substr(trim((string)($in['instructions'] ?? '')), 0, 5000) ?: null,
            'opens_at' => $opens->format('Y-m-d H:i:00'),
            'closes_at' => $closes->format('Y-m-d H:i:00'),
            'duration_min' => $minutes,
        ];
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
        }

        Db::begin();
        try {
            if ($t) {
                Db::update('teacher_tests', $row, 'id = ?', [$id]);
                if ($t['status'] === 'sent' && $t['pattern_id']) {
                    Db::update('exam_patterns', ['name' => mb_substr('Class test: ' . $title, 0, 120), 'instructions' => $row['instructions'],
                        'opens_at' => $row['opens_at'], 'closes_at' => $row['closes_at'], 'duration_min' => $minutes], 'id = ?', [(int)$t['pattern_id']]);
                }
            } else {
                $id = Db::insert('teacher_tests', $row + ['teacher_id' => $tid, 'status' => 'draft']);
            }
            if (isset($batchIds)) {
                Db::run('DELETE FROM teacher_test_batches WHERE test_id = ?', [$id]);
                foreach ($batchIds as $b) {
                    Db::insert('teacher_test_batches', ['test_id' => $id, 'batch_id' => $b]);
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

    /** The teacher's tests, newest first. */
    public static function forTeacher(int $tid): array
    {
        return Db::all(self::LIST_SQL . ' WHERE t.teacher_id = ? ORDER BY t.opens_at DESC, t.id DESC LIMIT 300', [$tid]);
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
        self::draft($tid, $id);
        $added = 0;
        $pos = self::nextPos($id);
        foreach (array_unique(array_map('intval', $poolIds)) as $qid) {
            if (!self::poolOne($tid, $qid) || Db::value('SELECT 1 FROM teacher_test_items WHERE test_id = ? AND pool_question_id = ?', [$id, $qid])) {
                continue;
            }
            self::room($id, 1);
            Db::insert('teacher_test_items', ['test_id' => $id, 'pos' => $pos++, 'pool_question_id' => $qid]);
            $added++;
        }
        return $added;
    }

    /**
     * Add bank questions picked at random from one chapter, of a kind and a
     * level if chosen, never one already in the paper or a passage's.
     */
    public static function addBank(int $tid, int $id, int $chapterId, string $type, string $level, int $count): int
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
                 WHERE q.chapter_id = ? AND q.is_active = 1 AND c.is_visible = 1 AND q.passage_id IS NULL
                   AND q.question_type IN ('single','multiple','numerical')
                   AND q.id NOT IN (SELECT bank_question_id FROM teacher_test_items WHERE test_id = ? AND bank_question_id IS NOT NULL)";
        $args = [$chapterId, $id];
        if (isset(self::TYPES[$type])) {
            $sql .= ' AND q.question_type = ?';
            $args[] = $type;
        }
        if (isset(self::LEVELS[$level])) {
            $sql .= ' AND q.difficulty = ?';
            $args[] = $level;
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
        return 'cancelled';
    }

    /**
     * Send the test to its batches: make its pattern and sections, copy each
     * pool question into questions, and fix the paper.
     */
    public static function send(int $tid, int $id): void
    {
        $t = self::draft($tid, $id);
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
        }

        // The course: the batches' one course, else the first question's.
        $courses = array_values(array_unique(array_filter(array_map(static fn($b) => (string)(Batch::find($b)['category'] ?? ''), $batchIds))));
        $category = count($courses) === 1 ? $courses[0] : (string)(Db::value('SELECT category FROM chapters WHERE id = ?', [(int)$items[0]['q']['chapter_id']]) ?: '');

        $counts = self::counts($items);
        Db::begin();
        try {
            $patternId = Db::insert('exam_patterns', [
                'name' => mb_substr('Class test: ' . $t['title'], 0, 120),
                'code' => 'teacher_test_' . $id,
                'mode' => 'teacher',
                'category' => $category !== '' ? $category : null,
                'duration_min' => (int)$t['duration_min'],
                'instructions' => $t['instructions'],
                'is_active' => 0,
                'opens_at' => $t['opens_at'],
                'closes_at' => $t['closes_at'],
                'max_attempts' => 1,
                'ui_allowed' => 'both',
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
                $no++;
                $sectionOf[$type] = Db::insert('exam_sections', [
                    'pattern_id' => $patternId, 'section_no' => $no, 'name' => self::TYPES[$type], 'question_type' => $type,
                    'question_count' => $n, 'marks_correct' => $marks[$type][0], 'marks_wrong' => $marks[$type][1],
                    'marks_unattempted' => 0, 'partial_scheme' => $marks[$type][2], 'sort_order' => $no,
                ]);
            }
            foreach ($items as $i) {
                $qid = $i['from'] === 'bank' ? (int)$i['bank_question_id'] : self::copy($i['q']);
                Db::update('teacher_test_items', ['question_id' => $qid], 'id = ?', [(int)$i['id']]);
            }
            Db::update('teacher_tests', ['status' => 'sent', 'pattern_id' => $patternId, 'sent_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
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

    /** Whether the student is in one of the test's batches now. */
    public static function forBatchOf(array $t, int $sid): bool
    {
        return (bool)array_intersect(self::batchIds((int)$t['id']), Batch::idsOf($sid));
    }

    /** The student's paper for this test, if they started one. */
    public static function attemptOf(int $testId, int $sid): ?array
    {
        return Db::one('SELECT * FROM quiz_attempts WHERE teacher_test_id = ? AND student_id = ? ORDER BY id DESC LIMIT 1', [$testId, $sid]);
    }

    /** The tests of the student's batches, open and coming first, with their paper. */
    public static function forStudent(int $sid): array
    {
        $batches = Batch::idsOf($sid);
        if (!$batches || !self::ready()) {
            return [];
        }
        $in = implode(',', array_map('intval', $batches));
        $rows = Db::all("SELECT t.id, t.title, t.instructions, t.opens_at, t.closes_at, t.duration_min, t.status, t.results_at,
                                au.display_name AS teacher_name,
                                (SELECT COUNT(*) FROM teacher_test_items i WHERE i.test_id = t.id) AS items,
                                a.id AS attempt_id, a.status AS attempt_status, a.score, a.max_score, a.result_hidden, a.deadline_at
                           FROM teacher_tests t
                           LEFT JOIN admin_users au ON au.id = t.teacher_id
                           LEFT JOIN quiz_attempts a ON a.id = (SELECT MAX(x.id) FROM quiz_attempts x WHERE x.teacher_test_id = t.id AND x.student_id = ?)
                          WHERE t.status = 'sent'
                            AND (a.id IS NOT NULL OR EXISTS (SELECT 1 FROM teacher_test_batches tb WHERE tb.test_id = t.id AND tb.batch_id IN ($in)))
                            AND t.closes_at >= NOW() - INTERVAL " . self::LIST_DAYS . ' DAY
                          ORDER BY t.closes_at < NOW(), t.opens_at, t.id', [$sid]);
        return $rows;
    }

    /** Open tests of the student's batches they have not started, for the menu. */
    public static function openCount(int $sid): int
    {
        $n = 0;
        foreach (self::forStudent($sid) as $t) {
            if ($t['attempt_id'] === null && self::state($t) === 'open') {
                $n++;
            }
        }
        return $n;
    }

    /** Why this student may not start this test now, or null. */
    public static function startBlock(array $t, ?int $sid): ?string
    {
        if ($sid === null) {
            return 'Class tests are for the signed-in students of the batch.';
        }
        if ($t['status'] !== 'sent') {
            return 'This test is not open.';
        }
        if (!self::forBatchOf($t, $sid)) {
            return 'This test is for another batch.';
        }
        if (self::attemptOf((int)$t['id'], $sid)) {
            return 'You have already sat this test.';
        }
        $state = self::state($t);
        if ($state === 'upcoming') {
            return 'This test opens on ' . fmt_datetime((string)$t['opens_at']) . '.';
        }
        if ($state === 'closed') {
            return 'This test closed on ' . fmt_datetime((string)$t['closes_at']) . '.';
        }
        return null;
    }

    /** The sections the paper runs in, with their marking, for the instructions page. */
    public static function sections(array $t): array
    {
        if (empty($t['pattern_id'])) {
            return [];
        }
        return Db::all('SELECT s.*, (SELECT COUNT(*) FROM teacher_test_items i JOIN questions q ON q.id = i.question_id
                                      WHERE i.test_id = ? AND q.question_type = s.question_type) AS question_count
                          FROM exam_sections s WHERE s.pattern_id = ? ORDER BY s.sort_order, s.section_no', [(int)$t['id'], (int)$t['pattern_id']]);
    }

    /** Minutes the student would get if they started now: the paper's time, or less near the close. */
    public static function minutesNow(array $t): int
    {
        $left = (int)ceil((strtotime((string)$t['closes_at']) - time()) / 60);
        return max(1, min((int)$t['duration_min'], $left));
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
                $sectionOf[(string)$s['question_type']] = (int)$s['id'];
            }
            $bySection = [];
            $chapters = [];
            foreach (Db::all('SELECT i.question_id, q.question_type, q.chapter_id FROM teacher_test_items i JOIN questions q ON q.id = i.question_id
                               WHERE i.test_id = ? ORDER BY i.pos, i.id', [(int)$t['id']]) as $r) {
                $section = $sectionOf[(string)$r['question_type']] ?? null;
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
                                a.attempted_count, a.total_questions, a.submitted_at, a.started_at
                           FROM students s
                           LEFT JOIN quiz_attempts a ON a.id = (SELECT MAX(x.id) FROM quiz_attempts x WHERE x.teacher_test_id = ? AND x.student_id = s.id)
                          WHERE s.deleted_at IS NULL
                            AND (a.id IS NOT NULL OR EXISTS (SELECT 1 FROM student_batches sb JOIN teacher_test_batches tb ON tb.batch_id = sb.batch_id
                                                              WHERE sb.student_id = s.id AND sb.left_at IS NULL AND tb.test_id = ?))
                          ORDER BY (a.status IS NULL OR a.status = 'in_progress'), a.score DESC, s.name", [(int)$t['id'], (int)$t['id']]);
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

    public static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    /** "+4 / -1" for a kind of question. */
    public static function marking(array $t, string $type): string
    {
        [$c, $w] = match ($type) {
            'multiple' => [$t['marks_multi_c'], $t['marks_multi_w']],
            'numerical' => [$t['marks_num_c'], $t['marks_num_w']],
            default => [$t['marks_single_c'], $t['marks_single_w']],
        };
        return '+' . self::num((float)$c) . ' / ' . ((float)$w < 0 ? '−' . self::num(abs((float)$w)) : '0')
            . ($type === 'multiple' && (int)$t['multi_partial'] ? ', part marks' : '');
    }
}
