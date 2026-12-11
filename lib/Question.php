<?php

declare(strict_types=1);

final class Question
{


    /** Blank question with sensible defaults, for the create form. */
    public static function blank(): array
    {
        return [
            'id' => null,
            'question_type' => 'single',
            'question' => '',
            'option1' => '',
            'option2' => '',
            'option3' => '',
            'option4' => '',
            'option5' => '',
            'option6' => '',
            'option1_image' => null,
            'option2_image' => null,
            'option3_image' => null,
            'option4_image' => null,
            'option5_image' => null,
            'option6_image' => null,
            'options_in_figure' => 0,
            'correct_options' => '',
            'numerical_answer' => null,
            'numerical_tolerance' => '0',
            'passage_id' => null,
            'passage_order' => 0,
            'category' => '',
            'chapter_id' => null,
            'difficulty' => 'medium',
            'is_active' => 1,
            'solution' => '',
            'image' => null,
            'solution_image' => null,
            'fingerprint' => null,
        ];
    }

    /**
     * SQL true for a row of the bank (alias of questions): every question
     * but the frozen copies a class test serves (source 'teacher', lib/
     * TeacherTest.php), which belong to their teacher's pool (decision F25),
     * and an uploaded mock paper's own questions (source 'mock',
     * lib/MockPaper.php), which belong to that paper alone, and a student's
     * own DPP questions the AI wrote for them (source 'dpp', lib/OwnDpp.php).
     * Bank-wide staff pages (the list, counts, publishing, the AI checker and
     * generator) add it; a page reached through a paper does not.
     */
    public static function bankSql(string $alias = ''): string
    {
        $p = $alias === '' ? '' : preg_replace('/[^a-z0-9_]/i', '', $alias) . '.';
        return '(' . $p . 'source IS NULL OR ' . $p . "source NOT IN ('teacher', 'mock', 'dpp'))";
    }

    /** A paper's own copy (a class test's, an uploaded mock's, a student's own DPP's): never in the bank, never dealt elsewhere. */
    public static function isPaperCopy(?array $q): bool
    {
        return $q !== null && in_array($q['source'] ?? '', ['teacher', 'mock', 'dpp'], true);
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM questions WHERE id = ?', [$id]);
    }

    /**
     * The bank's questions in a chapter that repeat each text, or nearly do.
     *
     * `same` is one question typed twice: the fingerprint and the signature
     * agree (QuestionMatch::signature; the fingerprint alone drops signs and
     * decimal points). `near` is a reason to look and never to refuse: the
     * wording agrees but a sign, decimal or symbol differs ('sign'), the same
     * words with other numbers ('numbers', the skeleton), or most of the words
     * in the same order (a percentage, at the generator's warning level).
     * A passage's question leans on its passage, so pass only its own text
     * when there is none.
     *
     * @param array<int|string,string> $texts key => question text
     * @param int[] $except ids not to report, such as the question being edited
     * @return array<int|string,array{same:int[],near:array<int,string>}>
     */
    public static function repeats(array $texts, int $chapterId, array $except = []): array
    {
        $out = [];
        foreach ($texts as $k => $_) {
            $out[$k] = ['same' => [], 'near' => []];
        }
        if (!$texts || $chapterId <= 0) {
            return $out;
        }
        $skip = array_fill_keys(array_map('intval', $except), true);
        $byFp = $bySk = $pool = [];
        foreach (Db::all('SELECT id, question, fingerprint, skeleton_fingerprint, passage_id FROM questions
                           WHERE chapter_id = ? AND ' . self::bankSql(), [$chapterId]) as $r) {
            $id = (int)$r['id'];
            if (isset($skip[$id])) {
                continue;
            }
            $byFp[(string)$r['fingerprint']][$id] = (string)$r['question'];
            if ($r['passage_id'] === null) {
                $sk = QuestionMatch::skeletonText((string)$r['question']);
                $bySk[$r['skeleton_fingerprint'] ?: sha1($sk)][$id] = (string)$r['fingerprint'];
                $pool[$id] = QuestionMatch::grams($sk);
            }
        }
        unset($byFp['']);
        $index = QuestionMatch::index($pool);
        $min = AiGenerator::simWarn();

        foreach ($texts as $k => $text) {
            $fp = question_fingerprint(normalize_latex((string)$text));
            if ($fp === '') {
                continue;
            }
            $sign = QuestionMatch::signature((string)$text);
            foreach ($byFp[$fp] ?? [] as $id => $other) {
                if (QuestionMatch::signature($other) === $sign) {
                    $out[$k]['same'][] = $id;
                } else {
                    $out[$k]['near'][$id] = 'sign';
                }
            }
            $sk = QuestionMatch::skeletonText((string)$text);
            foreach ($bySk[sha1($sk)] ?? [] as $id => $otherFp) {
                if ($otherFp !== $fp && !isset($out[$k]['near'][$id])) {
                    $out[$k]['near'][$id] = 'numbers';
                }
            }
            foreach (QuestionMatch::nearest($index, QuestionMatch::grams($sk), $min) as $id => $score) {
                if (!isset($out[$k]['near'][$id]) && !in_array($id, $out[$k]['same'], true)) {
                    $out[$k]['near'][$id] = (string)(int)floor($score);
                }
            }
        }
        return $out;
    }

    /** What a `near` reason from repeats() means, for a person. */
    public static function nearWhy(string $why): string
    {
        return match ($why) {
            'sign'    => 'worded the same, but a sign, decimal or symbol differs',
            'numbers' => 'the same words with other numbers',
            default   => $why . '% the same words',
        };
    }

    /**
     * Questions of the bank typed more than once in a chapter: rows whose
     * fingerprint and signature both agree, as groups. Read by the Duplicates
     * page and by "Has problem", so the two always agree.
     *
     * @return array<int,array{chapter_id:int,chapter:string,rows:array<int,array{id:int,question:string}>}>
     */
    public static function duplicateGroups(int $chapterId = 0): array
    {
        $groups = [];
        foreach (self::fingerprintRows($chapterId) as $rows) {
            $bySign = [];
            foreach ($rows as $r) {
                $bySign[QuestionMatch::signature((string)$r['question'])][] = $r;
            }
            foreach ($bySign as $same) {
                if (count($same) > 1) {
                    $groups[] = self::group($same);
                }
            }
        }
        return $groups;
    }

    /**
     * Questions of a chapter that are like each other without being one
     * question: the same words with other numbers (one skeleton, more than
     * one fingerprint), or one fingerprint split by a sign or decimal. With a
     * chapter chosen, also pairs with most of their words in the same order.
     * For a person to look at; nothing is wrong with them as such.
     *
     * @return array<int,array{chapter_id:int,chapter:string,kind:string,score:?float,rows:array}>
     */
    public static function nearGroups(int $chapterId = 0): array
    {
        $groups = [];
        foreach (self::fingerprintRows($chapterId) as $rows) {
            $signs = [];
            foreach ($rows as $r) {
                $signs[QuestionMatch::signature((string)$r['question'])] = true;
            }
            if (count($signs) > 1) {
                $groups[] = self::group($rows) + ['kind' => 'sign', 'score' => null];
            }
        }

        $where = 'q.skeleton_fingerprint IS NOT NULL AND q.skeleton_fingerprint <> \'\' AND q.passage_id IS NULL AND ' . self::bankSql('q');
        $params = [];
        if ($chapterId > 0) {
            $where .= ' AND q.chapter_id = ?';
            $params[] = $chapterId;
        }
        $rows = Db::all("SELECT q.id, q.question, q.chapter_id, q.skeleton_fingerprint, c.name AS chapter_name
                           FROM questions q
                           JOIN chapters c ON c.id = q.chapter_id
                           JOIN (SELECT chapter_id, skeleton_fingerprint FROM questions q WHERE $where
                                  GROUP BY chapter_id, skeleton_fingerprint HAVING COUNT(DISTINCT fingerprint) > 1) d
                             ON d.chapter_id = q.chapter_id AND d.skeleton_fingerprint = q.skeleton_fingerprint
                          WHERE $where
                          ORDER BY q.chapter_id, q.skeleton_fingerprint, q.id", array_merge($params, $params));
        $bySk = [];
        foreach ($rows as $r) {
            $bySk[$r['chapter_id'] . '|' . $r['skeleton_fingerprint']][] = $r;
        }
        $inGroup = [];
        foreach ($bySk as $set) {
            $groups[] = self::group($set) + ['kind' => 'numbers', 'score' => null];
            $ids = array_map(static fn(array $r): int => (int)$r['id'], $set);
            foreach ($ids as $id) {
                $inGroup[$id] = $ids;
            }
        }

        // Reworded copies: every pair in one chapter is compared, so only
        // when a chapter is chosen.
        if ($chapterId > 0) {
            $all = Db::all('SELECT q.id, q.question, q.chapter_id, c.name AS chapter_name
                              FROM questions q JOIN chapters c ON c.id = q.chapter_id
                             WHERE q.chapter_id = ? AND q.passage_id IS NULL AND ' . self::bankSql('q') . '
                             ORDER BY q.id', [$chapterId]);
            $byId = $pool = [];
            foreach ($all as $r) {
                $byId[(int)$r['id']] = $r;
                $pool[(int)$r['id']] = QuestionMatch::grams(QuestionMatch::skeletonText((string)$r['question']));
            }
            $index = QuestionMatch::index($pool);
            $min = AiGenerator::simWarn();
            $fps = [];
            foreach ($all as $r) {
                $fps[(int)$r['id']] = question_fingerprint(normalize_latex((string)$r['question']));
            }
            foreach ($pool as $id => $grams) {
                foreach (QuestionMatch::nearest($index, $grams, $min, 10) as $other => $score) {
                    if ($other <= $id || in_array($other, $inGroup[$id] ?? [], true) || $fps[$other] === $fps[$id]) {
                        continue;
                    }
                    $groups[] = self::group([$byId[$id], $byId[$other]]) + ['kind' => 'similar', 'score' => $score];
                }
            }
        }
        return $groups;
    }

    /**
     * The bank's rows whose fingerprint another row of the chapter shares,
     * grouped by chapter and fingerprint.
     *
     * @return array<string,array<int,array>>
     */
    private static function fingerprintRows(int $chapterId): array
    {
        $where = "q.fingerprint IS NOT NULL AND q.fingerprint <> '' AND " . self::bankSql('q');
        $params = [];
        if ($chapterId > 0) {
            $where .= ' AND q.chapter_id = ?';
            $params[] = $chapterId;
        }
        $rows = Db::all("SELECT q.id, q.question, q.chapter_id, q.fingerprint, c.name AS chapter_name
                           FROM questions q
                           JOIN chapters c ON c.id = q.chapter_id
                           JOIN (SELECT chapter_id, fingerprint FROM questions q WHERE $where
                                  GROUP BY chapter_id, fingerprint HAVING COUNT(*) > 1) d
                             ON d.chapter_id = q.chapter_id AND d.fingerprint = q.fingerprint
                          WHERE $where
                          ORDER BY q.chapter_id, q.fingerprint, q.id", array_merge($params, $params));
        $out = [];
        foreach ($rows as $r) {
            $out[$r['chapter_id'] . '|' . $r['fingerprint']][] = $r;
        }
        return $out;
    }

    /** @return array{chapter_id:int,chapter:string,rows:array<int,array{id:int,question:string}>} */
    private static function group(array $rows): array
    {
        return [
            'chapter_id' => (int)$rows[0]['chapter_id'],
            'chapter'    => (string)$rows[0]['chapter_name'],
            'rows'       => array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'question' => (string)$r['question']], $rows),
        ];
    }

    /**
     * Check a submitted question.
     * Returns a list of problems; empty list means it is good to save.
     */
    public static function validate(array $in, array $files = [], array $existing = []): array
    {
        $err = [];
        $type = $in['question_type'] ?? 'single';
        $optionsInFigure = !empty($in['options_in_figure']);

        if (trim((string)$in['question']) === '') {
            $err[] = 'The question text is empty.';
        }
        if (trim((string)($in['category'] ?? '')) === '') {
            $err[] = 'Pick a category.';
        }
        if (empty($in['chapter_id'])) {
            $err[] = 'Pick a chapter. A question with no chapter never reaches a student.';
        }

        if ($type === 'numerical') {
            if (!is_numeric($in['numerical_answer'] ?? null)) {
                $err[] = 'Enter the numerical answer.';
            }
            if (!is_numeric($in['numerical_tolerance'] ?? 0) || (float)$in['numerical_tolerance'] < 0) {
                $err[] = 'Tolerance must be zero or a positive number.';
            }
        } else {
            // Everything that is not numerical has options — a passage
            // question is a single or multiple-correct question that
            // happens to share a stem. Skipping it here let one save
            // with no options and no answer, and Scorer would then
            // treat it as unmarkable and quietly award nothing.

            // Check filled options
            $filledOptions = [];

            for ($i = 1; $i <= MAX_OPTIONS; $i++) {
                $hasText = trim((string)($in["option$i"] ?? '')) !== '';

                $hasNewImg = !empty($files["option{$i}_image"]['name']) && ($files["option{$i}_image"]['error'] ?? 1) === UPLOAD_ERR_OK;
                $hasOldImg = !empty($existing["option{$i}_image"]) && empty($in["remove_option{$i}_image"]);
                $hasImage = $hasNewImg || $hasOldImg;

                if ($optionsInFigure && $i <= 4) {
                    $filled = true; // Handled as (a) to (d) automatically
                } else {
                    $filled = $hasText || $hasImage;
                }

                $filledOptions[$i] = $filled;
            }

            if (!$optionsInFigure) {
                for ($i = 1; $i <= MIN_OPTIONS; $i++) {
                    if (!$filledOptions[$i]) {
                        $err[] = 'Option ' . option_letter($i) . ' is empty.';
                    }
                }
            }

            // Options five and six are optional, but a gap in the middle
            // would renumber everything below it, so refuse that.
            $seenBlank = false;
            $filledCount = 0;
            for ($i = 1; $i <= MAX_OPTIONS; $i++) {
                if (!$filledOptions[$i]) {
                    $seenBlank = true;
                } elseif ($seenBlank) {
                    $err[] = 'There is an empty option above option '
                        . option_letter($i) . '. Options have to run in order with no gaps.';
                    break;
                } else {
                    $filledCount++;
                }
            }

            $correct = parse_options((string)($in['correct_options'] ?? ''));

            if ($correct === []) {
                $err[] = 'Mark at least one correct option.';
            }
            foreach ($correct as $n) {
                if ($n > $filledCount) {
                    $err[] = 'Option ' . option_letter($n) . ' is marked correct but has no text or image.';
                    break;
                }
            }
            if ($type === 'single' && count($correct) > 1) {
                $err[] = 'A single-correct question can only have one correct option. Switch the type to "one or more correct" if more than one is right.';
            }
            if ($type === 'multiple' && $filledCount > 0 && count($correct) === $filledCount) {
                $err[] = 'Every option is marked correct. Check that this is really intended.';
            }
        }

        // A picture marker must point at a picture that is there, and a
        // table must be one that can be shown — in the question, the
        // solution, or any option whose own text now carries the same
        // markers.
        $richFields = ['question' => 'question', 'solution' => 'solution'];
        for ($i = 1; $i <= MAX_OPTIONS; $i++) {
            $richFields["option$i"] = 'Option ' . option_letter($i);
        }
        foreach ($richFields as $field => $label) {
            foreach (RichText::problems((string)($in[$field] ?? '')) as $problem) {
                $err[] = ucfirst($label) . ': ' . $problem;
            }
        }

        if ($type === 'passage' && empty($in['passage_id'])) {
            $err[] = 'A passage question needs a passage.';
        }

        // The box says the choices are inside the figure above. With no
        // figure there is nothing for the student to read the labels
        // from, so this is never what was meant.
        if ($optionsInFigure) {
            $hasNewFigure = !empty($files['image']['name'])
                && ($files['image']['error'] ?? 1) === UPLOAD_ERR_OK;
            $hasOldFigure = !empty($existing['image']) && empty($in['remove_image']);
            if (!$hasNewFigure && !$hasOldFigure) {
                $err[] = 'Add the figure first. "The choices are inside the '
                    . 'figure" needs a picture to point at.';
            }
        }

        return $err;
    }

    /**
     * Insert or update. Returns the question id.
     * $files is $_FILES; images are optional on both paths.
     *
     * $pathsFromImport is true only for the bulk importer, whose image
     * paths come out of the session after ImageExtractor::promote().
     * Everywhere else an `image` value in $in is whatever the browser
     * or the publishing machine chose to send, and storing it would let
     * a request point a question at any path it liked — rule 9.
     */
    public static function save(array $in, array $files = [], ?int $id = null, bool $pathsFromImport = false): int
    {
        $type    = $in['question_type'];

        // Checkboxes arrive as an array. Casting one to string yields
        // the word "Array", which parses to no correct options at all
        // and silently wipes the answer key on save while validation,
        // run against a normalised copy, still passes.
        $rawCorrect = $in['correct_options'] ?? '';
        $correct = parse_options(
            is_array($rawCorrect) ? implode(',', $rawCorrect) : (string)$rawCorrect
        );

        $optionsInFigure = !empty($in['options_in_figure']) ? 1 : 0;

        // Tables inside the text are rebuilt from the allowlist on the way in.
        $text     = RichText::cleanForSave(normalize_latex((string)$in['question']));
        $solution = RichText::cleanForSave(normalize_latex((string)($in['solution'] ?? '')));
        $fingerprint = question_fingerprint($text);

        $row = [
            'question_type' => $type,
            'question'      => $text,
            'correct_options' => implode(',', $correct),
            'numerical_answer'    => $type === 'numerical'
                ? (float)$in['numerical_answer'] : null,
            'numerical_tolerance' => $type === 'numerical'
                ? (float)($in['numerical_tolerance'] ?? 0) : 0,
            'passage_id'    => $type === 'passage' ? (int)$in['passage_id'] : null,
            'passage_order' => (int)($in['passage_order'] ?? 0),
            'category'      => (string)$in['category'],
            'chapter_id'    => (int)$in['chapter_id'],
            'difficulty'    => in_array($in['difficulty'] ?? '', ['easy', 'medium', 'hard'], true)
                ? $in['difficulty'] : 'medium',
            'is_active'     => !empty($in['is_active']) ? 1 : 0,
            'options_in_figure' => $optionsInFigure,
            'solution'      => $solution,
            'fingerprint'   => $fingerprint,
            'skeleton_fingerprint' => QuestionMatch::skeletonFingerprint($text),
            'has_latex'     => (has_latex($text) || has_latex($solution)) ? 1 : 0,
        ];
        // The topic (migration 061) is written only when it was sent: the
        // editor, a restore, publishing, an approved AI draft. Every other
        // caller leaves it as it is. It must be a topic of the question's own
        // chapter; moved to another chapter, the old one comes off.
        if (self::topicReady()) {
            if (array_key_exists('topic_id', $in)) {
                $tid = (int)($in['topic_id'] ?? 0);
                $row['topic_id'] = $tid > 0 && Db::value('SELECT 1 FROM topics WHERE id = ? AND chapter_id = ?', [$tid, $row['chapter_id']]) ? $tid : null;
            } elseif ($id) {
                $was = Db::one('SELECT chapter_id, topic_id FROM questions WHERE id = ?', [$id]);
                if ($was && $was['topic_id'] !== null && (int)$was['chapter_id'] !== $row['chapter_id']) {
                    $row['topic_id'] = null;
                }
            }
        }
        // Where a row came from is set once, when it is made, and an edit
        // never changes it. A published row keeps the sender's answer.
        if (!$id) {
            $row['source'] = in_array($in['source'] ?? '', ['manual', 'docx', 'ai', 'mock'], true)
                ? $in['source'] : ($pathsFromImport ? 'docx' : 'manual');
            // The import it came in with (lib/ImportBatch.php); only the importer names one.
            if ($pathsFromImport && !empty($in['batch_id'])) {
                $row['batch_id'] = (int)$in['batch_id'];
            }
        }

        // Fill option texts. If options_in_figure is true, 1-4 get (a)-(d), rest empty.
        for ($i = 1; $i <= MAX_OPTIONS; $i++) {
            if ($optionsInFigure && $i <= 4) {
                $row["option$i"] = '(' . option_letter($i) . ')';
            } else {
                // Rebuilt from the allowlist on the way in, same as the
                // question and solution text — an option can now carry
                // a [[table]] or an inline [[img:...]] just like they do.
                $row["option$i"] = RichText::cleanForSave(normalize_latex((string)($in["option$i"] ?? '')));
            }
        }

        $existing = $id ? self::find($id) : null;
        // A paper's own copy stays out of every picker whatever the editor's
        // "Visible" box says: switched on, practice would deal it.
        if (self::isPaperCopy($existing) || ($row['source'] ?? '') === 'mock') {
            $row['is_active'] = 0;
        }

        // On bulk import, the promoted paths arrive in $in.
        if ($pathsFromImport && array_key_exists('image', $in)) {
            $row['image'] = $in['image'];
        }
        if ($pathsFromImport && array_key_exists('solution_image', $in)) {
            $row['solution_image'] = $in['solution_image'];
        }

        $img = self::handleUpload(
            $files,
            'image',
            'questions',
            $existing['image'] ?? null,
            !empty($in['remove_image'])
        );
        if ($img !== false) {
            $row['image'] = $img;
        }

        $sol = self::handleUpload(
            $files,
            'solution_image',
            'solutions',
            $existing['solution_image'] ?? null,
            !empty($in['remove_solution_image'])
        );
        if ($sol !== false) {
            $row['solution_image'] = $sol;
        }

        // Handle option images
        for ($i = 1; $i <= MAX_OPTIONS; $i++) {
            if ($pathsFromImport && array_key_exists("option{$i}_image", $in)) {
                $row["option{$i}_image"] = $in["option{$i}_image"];
            }

            if ($optionsInFigure) {
                // The choices live inside the question's own figure, so
                // a per-option picture means nothing while this is on.
                // Leave the columns and the files exactly as they are:
                // ticking this box by mistake must not destroy four
                // uploads, and unticking it has to bring them back.
                // Every place that renders a question checks
                // options_in_figure first, so nothing stale is shown.
                continue;
            }

            $optImg = self::handleUpload(
                $files,
                "option{$i}_image",
                'options',
                $existing["option{$i}_image"] ?? null,
                !empty($in["remove_option{$i}_image"])
            );
            if ($optImg !== false) {
                $row["option{$i}_image"] = $optImg;
            }
        }

        // Who changed what a student sees, and a verification that no longer
        // holds for the new content (migration 062).
        $changed = !$existing || self::contentChanged($existing, $row);
        if (self::verifyReady() && $changed) {
            $row += self::changedBy();
        }
        if ($id) {
            // The question as it was, so this edit can be undone.
            self::snapshot($id, 'edited');
            Db::update('questions', $row, 'id = ?', [$id]);
            // Saved AI explanations were written for the old wording or key:
            // the next student who asks gets a fresh one. Here, so the editor,
            // publishing to live and every other writer all do it.
            if ($changed) {
                Ai::forgetQuestion($id);
            }
            return $id;
        }
        return Db::insert('questions', $row);
    }

    // ---- checking: one person writes, another verifies (migration 062) -----

    /** What a student sees: a change here takes a verification off. */
    public const CONTENT_FIELDS = ['question_type', 'question', 'option1', 'option2', 'option3', 'option4', 'option5', 'option6',
        'options_in_figure', 'correct_options', 'numerical_answer', 'numerical_tolerance', 'solution', 'image', 'solution_image',
        'option1_image', 'option2_image', 'option3_image', 'option4_image', 'option5_image', 'option6_image', 'passage_id'];

    private static ?bool $verifyReady = null;

    public static function verifyReady(): bool
    {
        if (self::$verifyReady === null) {
            try {
                self::$verifyReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'questions' AND COLUMN_NAME = 'verified_at'");
            } catch (PDOException $e) {
                self::$verifyReady = false;
            }
        }
        return self::$verifyReady;
    }

    /** Whether $new (some or all columns) changes anything a student sees in $old. */
    public static function contentChanged(array $old, array $new): bool
    {
        foreach (self::CONTENT_FIELDS as $f) {
            if (!array_key_exists($f, $new)) {
                continue;
            }
            $a = $old[$f] ?? null;
            $b = $new[$f];
            if (in_array($f, ['numerical_answer', 'numerical_tolerance'], true)) {
                $a = $a === null || $a === '' ? null : (float)$a;
                $b = $b === null || $b === '' ? null : (float)$b;
            } else {
                $a = (string)$a;
                $b = (string)$b;
            }
            if ($a !== $b) {
                return true;
            }
        }
        return false;
    }

    /** The columns a content change writes: who made it, and no verification. */
    public static function changedBy(): array
    {
        if (!self::verifyReady()) {
            return [];
        }
        $by = Auth::user()['id'] ?? null;
        return ['edited_by' => $by !== null ? (int)$by : null, 'verified_at' => null, 'verified_by' => null, 'verify_note' => null];
    }

    /** SQL added to every picker of students' papers: with verified_only on, verified questions only. */
    public static function verifiedSql(string $alias = 'q'): string
    {
        if (!self::verifyReady() || get_setting('verified_only') !== '1') {
            return '';
        }
        return ' AND ' . preg_replace('/[^a-z0-9_]/i', '', $alias) . '.verified_at IS NOT NULL';
    }

    /** Why this person may not verify this question, or null. */
    public static function verifyBlock(array $staff, array $q): ?string
    {
        if (!self::verifyReady()) {
            return 'Run the database update first (migration 062).';
        }
        if ($q['source'] === 'teacher') {
            return 'A class test\'s copy is not part of the bank.';
        }
        if ($q['source'] === 'mock') {
            return 'An uploaded mock paper\'s question is not part of the bank.';
        }
        if ($q['edited_by'] !== null && (int)$q['edited_by'] === (int)$staff['id']) {
            return 'You changed this question last, so someone else checks it.';
        }
        return null;
    }

    /** Passed: verified now, by this person. */
    public static function verify(array $staff, int $id): void
    {
        $q = self::find($id);
        if (!$q) {
            throw new InvalidArgumentException('That question no longer exists.');
        }
        $why = self::verifyBlock($staff, $q);
        if ($why !== null) {
            throw new InvalidArgumentException($why);
        }
        Db::update('questions', ['verified_at' => date('Y-m-d H:i:s'), 'verified_by' => (int)$staff['id'], 'verify_note' => null], 'id = ?', [$id]);
    }

    /** Sent back with a note for whoever wrote it; not verified. */
    public static function sendBack(array $staff, int $id, string $note): void
    {
        $q = self::find($id);
        if (!$q) {
            throw new InvalidArgumentException('That question no longer exists.');
        }
        $why = self::verifyBlock($staff, $q);
        if ($why !== null) {
            throw new InvalidArgumentException($why);
        }
        $note = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $note)), 0, 500);
        if ($note === '') {
            throw new InvalidArgumentException('Say what is wrong, so it can be put right.');
        }
        Db::update('questions', ['verified_at' => null, 'verified_by' => (int)$staff['id'], 'verify_note' => $note], 'id = ?', [$id]);
    }

    /** Waiting, sent back and verified, in the bank (optionally one chapter). */
    public static function verifyCounts(int $chapterId = 0): array
    {
        if (!self::verifyReady()) {
            return ['waiting' => 0, 'back' => 0, 'verified' => 0];
        }
        $r = Db::one('SELECT SUM(q.verified_at IS NULL AND q.verify_note IS NULL) AS waiting, SUM(q.verified_at IS NULL AND q.verify_note IS NOT NULL) AS back,
                             SUM(q.verified_at IS NOT NULL) AS verified
                        FROM questions q WHERE ' . self::bankSql('q') . ($chapterId > 0 ? ' AND q.chapter_id = ' . $chapterId : ''));
        return ['waiting' => (int)$r['waiting'], 'back' => (int)$r['back'], 'verified' => (int)$r['verified']];
    }

    // ---- revisions --------------------------------------------------------
    //
    // A full copy of the row is kept before every change, by a person or
    // by the AI, so any change can be undone from the question's History.

    /** Save the question as it is now. Returns the revision id. */
    public static function snapshot(int $id, string $reason, ?int $aiFixId = null): ?int
    {
        $row = self::find($id);
        if (!$row) {
            return null;
        }
        $by = Auth::user()['id'] ?? null;
        return Db::insert('question_revisions', [
            'question_id' => $id,
            'snapshot'    => json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'reason'      => mb_substr($reason, 0, 60),
            'ai_fix_id'   => $aiFixId,
            'changed_by'  => $by !== null ? (int)$by : null,
        ]);
    }

    /**
     * Change only a question's key, to mark papers again (lib/Rescore.php):
     * the old version kept in History, the verification taken off like any
     * change of content, cached AI answers forgotten.
     *
     * @param string $key "2" or "1,3" for options, a number for numerical
     * @throws RuntimeException with a message safe to show
     */
    public static function setKey(int $id, string $key, string $reason = 'key corrected'): void
    {
        $q = self::find($id);
        if (!$q || $q['question_type'] === 'subjective') {
            throw new RuntimeException('That question has no key to change.');
        }
        if ($q['question_type'] === 'numerical') {
            if (!is_numeric(trim($key))) {
                throw new RuntimeException('The answer must be a number.');
            }
            $row = ['numerical_answer' => (float)trim($key)];
        } else {
            $opts = parse_options($key);
            sort($opts);
            foreach ($opts as $o) {
                if (trim((string)($q["option$o"] ?? '')) === '' && empty($q["option{$o}_image"]) && !(!empty($q['options_in_figure']) && $o <= 4)) {
                    throw new RuntimeException('Option ' . option_letter($o) . ' is not in the question.');
                }
            }
            if (!$opts || ($q['question_type'] === 'single' && count($opts) !== 1)) {
                throw new RuntimeException($q['question_type'] === 'single' ? 'A single-correct question has exactly one right option. For two, choose "Either of two answers is right".' : 'Tick at least one right option.');
            }
            $row = ['correct_options' => implode(',', $opts)];
        }
        if (!self::contentChanged($q, $row)) {
            return;
        }
        Db::begin();
        try {
            self::snapshot($id, $reason);
            Db::update('questions', $row + self::changedBy(), 'id = ?', [$id]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        Ai::forgetQuestion($id);
        StaffAudit::log('tests.key', 'Question #' . $id, ['key' => Rescore::words(Rescore::keyOf(array_merge($q, $row)), (string)$q['question_type'])]);
    }

    /** @param int[] $ids */
    public static function snapshotMany(array $ids, string $reason): void
    {
        foreach ($ids as $id) {
            self::snapshot((int)$id, $reason);
        }
    }

    /**
     * Put a question back as a revision had it. The current version is
     * saved first, so a restore can itself be undone.
     *
     * @throws RuntimeException with a message safe to show
     */
    public static function restoreRevision(int $revisionId): int
    {
        $rev = Db::one('SELECT * FROM question_revisions WHERE id = ?', [$revisionId]);
        $snap = $rev ? json_decode((string)$rev['snapshot'], true) : null;
        if (!is_array($snap)) {
            throw new RuntimeException('That revision cannot be read.');
        }
        $id = (int)$rev['question_id'];
        if (!self::find($id)) {
            throw new RuntimeException('The question no longer exists.');
        }
        if (!empty($snap['chapter_id']) && !Db::value('SELECT 1 FROM chapters WHERE id = ?', [(int)$snap['chapter_id']])) {
            throw new RuntimeException('That version\'s chapter has been deleted since.');
        }
        $cols = array_column(Db::all('SHOW COLUMNS FROM questions'), 'Field');
        $row = array_intersect_key($snap, array_flip(array_diff($cols, ['id', 'created_at', 'updated_at'])));
        if (!empty($row['passage_id']) && !Db::value('SELECT 1 FROM passages WHERE id = ?', [(int)$row['passage_id']])) {
            $row['passage_id'] = null;
        }
        // The version's own verification is not carried back; a change of content is a change (migration 062).
        unset($row['edited_by'], $row['verified_at'], $row['verified_by'], $row['verify_note']);
        if (self::contentChanged(self::find($id), $row)) {
            $row += self::changedBy();
        }
        self::snapshot($id, 'before restore');
        Db::update('questions', $row, 'id = ?', [$id]);
        Ai::forgetQuestion($id);
        return $id;
    }

    /**
     * Store one uploaded picture by the usual rules (content decides the
     * type, our own file name) and return its path, for a marker.
     *
     * @throws RuntimeException with a message safe to show
     */
    public static function storeImage(array $file, string $subdir): string
    {
        if (!in_array($subdir, ['questions', 'solutions'], true)) {
            throw new RuntimeException('Unknown picture folder.');
        }
        $stored = self::handleUpload(['f' => $file], 'f', $subdir, null, false);
        if (!is_string($stored)) {
            throw new RuntimeException('No picture arrived.');
        }
        return $stored;
    }

    /**
     * Store uploaded pictures for the [[img:...]] markers of a text, in
     * order ($uploads keyed m0, m1, … continuing from $n), and point each
     * marker at its stored copy. For publishing: the sender's paths mean
     * nothing on this server and are never kept.
     *
     * @throws RuntimeException when a picture did not arrive or is not one
     */
    public static function storeMarkerUploads(string $text, array $uploads, string $subdir, int &$n): string
    {
        return preg_replace_callback(RichText::IMG_RE, static function (array $m) use ($uploads, $subdir, &$n): string {
            $key = 'm' . $n++;
            $stored = self::handleUpload([$key => $uploads[$key] ?? []], $key, $subdir, null, false);
            if (!is_string($stored)) {
                throw new RuntimeException('A picture inside the text did not arrive.');
            }
            return '[[img:' . $stored . (isset($m[2]) && $m[2] !== '' ? '|w=' . (int)$m[2] : '') . ']]';
        }, $text) ?? $text;
    }

    /**
     * Move one uploaded image into place.
     *
     * The picture being replaced or removed ($current) is left on disk:
     * the revision taken before the change still points at it, and
     * restoring that revision must bring the picture back too. Files go
     * only when the question is purged from the recycle bin.
     */
    private static function handleUpload(
        array $files,
        string $field,
        string $subdir,
        ?string $current,
        bool $remove
    ): string|false|null {

        if ($remove) {
            return null;
        }

        if (empty($files[$field]['name']) || ($files[$field]['error'] ?? 1) !== UPLOAD_ERR_OK) {
            return false;
        }

        $tmp = $files[$field]['tmp_name'];

        if (filesize($tmp) > MAX_IMAGE_BYTES) {
            throw new RuntimeException('That image is larger than 3 MB.');
        }

        $dir = UPLOAD_DIR . '/' . $subdir;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot write to the uploads folder.');
        }

        // Trust the file's own content, not its extension.
        $info = @getimagesize($tmp);
        if ($info === false) {
            // A line drawing as SVG (the AI generator's figures, published
            // from another machine). Only the cleaned copy is stored, never
            // the file as it arrived.
            $svg = filesize($tmp) <= SvgSanitizer::MAX_BYTES ? SvgSanitizer::clean((string)file_get_contents($tmp)) : null;
            if ($svg === null) {
                throw new RuntimeException('That file is not a readable image.');
            }
            $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.svg';
            if (file_put_contents("$dir/$name", $svg) === false) {
                throw new RuntimeException('Saving the image failed.');
            }
            return "uploads/$subdir/$name";
        }
        $ext = match ($info[2]) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_GIF  => 'gif',
            IMAGETYPE_WEBP => 'webp',
            default => throw new RuntimeException(
                'Only JPG, PNG, GIF and WEBP images are accepted.'
            ),
        };

        $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file($tmp, "$dir/$name")) {
            throw new RuntimeException('Saving the image failed.');
        }

        return "uploads/$subdir/$name";
    }

    private static function deleteFile(?string $stored): void
    {
        if (!$stored) return;
        $rel = ltrim(preg_replace('#^(\.\./)+#', '', $stored), '/');
        // Refuse anything that tries to climb out of the app folder.
        if (str_contains($rel, '..')) return;
        $path = APP_ROOT . '/' . $rel;
        if (is_file($path) && str_starts_with(realpath($path) ?: '', realpath(UPLOAD_DIR) ?: UPLOAD_DIR)) {
            @unlink($path);
        }
    }

    // ---- recycle bin ----------------------------------------------
    //
    // Deleting moves the row to questions_trash; it is destroyed only
    // by purge(). The figures stay on disk for as long as the row is in
    // the bin, so a restored question comes back whole.

    /**
     * Columns both tables have, in a form ready for a column list.
     * Worked out from the tables themselves, so a column added to
     * `questions` is carried as soon as the bin has it too.
     */
    private static function sharedColumns(): string
    {
        static $cols = null;
        if ($cols === null) {
            $live  = array_column(Db::all('SHOW COLUMNS FROM questions'), 'Field');
            $trash = array_column(Db::all('SHOW COLUMNS FROM questions_trash'), 'Field');
            $cols  = '`' . implode('`,`', array_values(array_intersect($live, $trash))) . '`';
        }
        return $cols;
    }

    /**
     * Move a question to the recycle bin.
     *
     * A question that has been served in a paper cannot go: the paper
     * would lose it, and attempt_questions refuses the delete for
     * exactly that reason. Hiding it is the answer there.
     */
    public static function delete(int $id, ?string $by = null): void
    {
        if (!self::find($id)) return;
        $cols = self::sharedColumns();

        Db::begin();
        try {
            Db::run(
                "INSERT INTO questions_trash ($cols, deleted_at, deleted_by)
                 SELECT $cols, NOW(), ? FROM questions WHERE id = ?",
                [$by !== null ? mb_substr($by, 0, 120) : null, $id]
            );
            Db::run('DELETE FROM questions WHERE id = ?', [$id]);
            Db::commit();
        } catch (PDOException $e) {
            Db::rollback();
            if ($e->getCode() === '23000' || strpos($e->getMessage(), 'fk_aq_question') !== false) {
                throw new RuntimeException('This question has been served in a quiz attempt and cannot be deleted. You can hide it by marking it inactive instead.');
            }
            throw $e;
        }
    }

    public static function findTrashed(int $id): ?array
    {
        return Db::one('SELECT * FROM questions_trash WHERE id = ?', [$id]);
    }

    /**
     * Put a binned question back, with the id it had.
     * It cannot come back if its chapter is gone: a question with no
     * chapter never reaches anyone.
     */
    public static function restore(int $id): void
    {
        $q = self::findTrashed($id);
        if (!$q) return;

        if (!Db::value('SELECT 1 FROM chapters WHERE id = ?', [(int)$q['chapter_id']])) {
            throw new RuntimeException('Its chapter has been deleted since. Create the chapter again, or delete this question for good.');
        }
        if ($q['passage_id'] !== null && !Db::value('SELECT 1 FROM passages WHERE id = ?', [(int)$q['passage_id']])) {
            // The passage went while this sat in the bin. Restoring as it
            // stands would break the foreign key; a passage question
            // without its passage is not worth showing either.
            throw new RuntimeException('Its passage has been deleted since, so it cannot be restored.');
        }

        $cols = self::sharedColumns();
        Db::begin();
        try {
            Db::run("INSERT INTO questions ($cols) SELECT $cols FROM questions_trash WHERE id = ?", [$id]);
            Db::run('DELETE FROM questions_trash WHERE id = ?', [$id]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /**
     * Destroy a binned question and its figures. There is no undo.
     */
    public static function purge(int $id): void
    {
        $q = self::findTrashed($id);
        if (!$q) return;

        Db::run('DELETE FROM questions_trash WHERE id = ?', [$id]);

        $fields = ['image', 'solution_image'];
        for ($i = 1; $i <= MAX_OPTIONS; $i++) {
            $fields[] = "option{$i}_image";
        }
        $list = implode(', ', $fields);

        foreach ($fields as $f) {
            $path = (string)($q[$f] ?? '');
            if ($path === '') continue;

            // A file is only removed when no other row, live or binned,
            // still points at it.
            $used = (int)Db::value("SELECT COUNT(*) FROM questions WHERE ? IN ($list)", [$path])
                  + (int)Db::value("SELECT COUNT(*) FROM questions_trash WHERE ? IN ($list)", [$path]);
            if ($used === 0) {
                self::deleteFile($path);
            }
        }
    }

    /** Human label for a stored answer, used in list views. */
    public static function answerLabel(array $q): string
    {
        if ($q['question_type'] === 'numerical') {
            $tol = (float)($q['numerical_tolerance'] ?? 0);
            $v = (string)$q['numerical_answer'];
            // Only trim inside a decimal fraction. Applied blindly,
            // rtrim would turn a stored 100 into 1.
            if (str_contains($v, '.')) {
                $v = rtrim(rtrim($v, '0'), '.');
            }
            if ($v === '' || $v === '-') $v = '0';
            return $tol > 0 ? "$v ± $tol" : $v;
        }
        $opts = parse_options($q['correct_options'] ?? '');
        if ($opts === []) return '—';
        return implode(', ', array_map('option_letter', $opts));
    }

    /**
     * The questions list's filters as SQL over "questions q LEFT JOIN
     * chapters c". Shared by the list and its demo test, so both mean the
     * same questions.
     *
     * @param array{q?:string,chapter_id?:int,category?:string,type?:string,difficulty?:string,visible?:string,problem?:string,source?:string} $f
     *        problem: '1' any, 'aifix' a fix waiting, 'aiflag' the AI doubts it,
     *        'latex' maths that cannot be drawn (AiFixer::latexIssue())
     * @return array{0:string,1:array} where clause, parameters
     */
    public static function listWhere(array $f): array
    {
        $where = [self::bankSql('q')];
        $params = [];
        if (($f['q'] ?? '') !== '') {
            $where[] = '(q.question LIKE ? OR q.option1 LIKE ? OR q.option2 LIKE ? OR q.option3 LIKE ? OR q.option4 LIKE ?)';
            $like = '%' . $f['q'] . '%';
            array_push($params, $like, $like, $like, $like, $like);
        }
        if ((int)($f['chapter_id'] ?? 0) > 0) {
            $where[] = 'q.chapter_id = ?';
            $params[] = (int)$f['chapter_id'];
        }
        // A subject (1.97.0): a question's subject is its chapter's.
        if ((int)($f['subject_id'] ?? 0) > 0) {
            $where[] = 'c.subject_id = ?';
            $params[] = (int)$f['subject_id'];
        }
        if (($f['category'] ?? '') !== '') {
            $where[] = 'c.category = ?';
            $params[] = $f['category'];
        }
        if (($f['type'] ?? '') !== '') {
            $where[] = 'q.question_type = ?';
            $params[] = $f['type'];
        }
        if (($f['difficulty'] ?? '') !== '') {
            $where[] = 'q.difficulty = ?';
            $params[] = $f['difficulty'];
        }
        // A topic of the chapter, or 'none' for the questions with no topic yet (migration 061).
        if (($f['topic'] ?? '') !== '' && self::topicReady()) {
            if ($f['topic'] === 'none') {
                $where[] = 'q.topic_id IS NULL';
            } else {
                $where[] = 'q.topic_id = ?';
                $params[] = (int)$f['topic'];
            }
        }
        // Checked: 'yes' verified, 'no' waiting, 'back' sent back (migration 062).
        if (($f['verified'] ?? '') !== '' && self::verifyReady()) {
            $where[] = match ($f['verified']) {
                'yes'  => 'q.verified_at IS NOT NULL',
                'back' => 'q.verified_at IS NULL AND q.verify_note IS NOT NULL',
                default => 'q.verified_at IS NULL AND q.verify_note IS NULL',
            };
        }
        if (($f['visible'] ?? '') !== '') {
            $where[] = 'q.is_active = ?';
            $params[] = $f['visible'] === '1' ? 1 : 0;
        }
        if ((int)($f['import'] ?? 0) > 0) {
            $where[] = 'q.batch_id = ?';
            $params[] = (int)$f['import'];
        }
        if (($f['source'] ?? '') !== '') {
            $where[] = 'q.source = ?';
            $params[] = $f['source'];
        }
        if (($f['problem'] ?? '') !== '') {
            // Asked for by name, so worth the full check rather than the
            // remembered count the dashboard shows.
            $badIds = match ($f['problem']) {
                'aifix'  => AiFixer::pendingQuestionIds(),
                'aiflag' => AiFixer::flaggedQuestionIds(),
                'latex'  => AiFixer::latexIssueIds(),
                default  => self::problemIds(),
            };
            if (empty($badIds)) {
                $where[] = '1=0';
            } else {
                $where[] = 'q.id IN (' . implode(',', array_fill(0, count($badIds), '?')) . ')';
                $params = array_merge($params, $badIds);
            }
        }
        // What students' answers say (lib/ItemStats.php, migration 078).
        if (($f['results'] ?? '') !== '' && ItemStats::ready()) {
            $where[] = match ($f['results']) {
                'doubt' => 'q.id IN (SELECT question_id FROM question_stats WHERE key_doubt = 1)',
                'level' => 'q.id IN (SELECT qs.question_id FROM question_stats qs WHERE qs.level_hint IS NOT NULL AND qs.level_hint <> q.difficulty)',
                'weak'  => 'q.id IN (SELECT question_id FROM question_stats WHERE discrimination IS NOT NULL AND discrimination < 0.1)',
                'sat'   => 'q.id IN (SELECT question_id FROM question_stats)',
                default => 'q.id NOT IN (SELECT question_id FROM question_stats)',
            };
        }
        return [implode(' AND ', $where), $params];
    }

    /**
     * Ids of questions that need a person to look at them: a stored
     * image that is not on disk, the same question twice in one
     * chapter, an answer key pointing at an option that is empty, a key
     * the strongest students answer against, or LaTeX that cannot be drawn.
     *
     * Several seconds on a full bank (a disk check per stored image, a
     * LaTeX read of every question), so only the list asks for it; the
     * dashboard reads the count it leaves behind (problemCount()).
     *
     * @return int[]
     */
    public static function problemIds(): array
    {
        $badIds = [];

        // Missing files
        $allQ = Db::all("SELECT id, image, solution_image, option1_image, option2_image, option3_image, option4_image, option5_image, option6_image FROM questions WHERE " . self::bankSql());
        foreach ($allQ as $q) {
            $files = [
                $q['image'], $q['solution_image'],
                $q['option1_image'], $q['option2_image'], $q['option3_image'],
                $q['option4_image'], $q['option5_image'], $q['option6_image']
            ];
            foreach ($files as $f) {
                if ($f && !file_exists(APP_ROOT . '/' . $f)) {
                    $badIds[] = $q['id'];
                    break;
                }
            }
        }

        // The same question twice in a chapter, as the Duplicates page counts it.
        foreach (self::duplicateGroups() as $group) {
            foreach ($group['rows'] as $r) {
                $badIds[] = $r['id'];
            }
        }

        // Missing correct answer or option text
        $sqlErrors = Db::all("
            SELECT id FROM questions
            WHERE " . self::bankSql() . " AND question_type != 'passage' AND (
                correct_options IS NULL OR correct_options = ''
                OR (options_in_figure = 0 AND (
                    (FIND_IN_SET('1', correct_options) > 0 AND (option1 IS NULL OR option1 = '') AND (option1_image IS NULL OR option1_image = ''))
                 OR (FIND_IN_SET('2', correct_options) > 0 AND (option2 IS NULL OR option2 = '') AND (option2_image IS NULL OR option2_image = ''))
                 OR (FIND_IN_SET('3', correct_options) > 0 AND (option3 IS NULL OR option3 = '') AND (option3_image IS NULL OR option3_image = ''))
                 OR (FIND_IN_SET('4', correct_options) > 0 AND (option4 IS NULL OR option4 = '') AND (option4_image IS NULL OR option4_image = ''))
                 OR (FIND_IN_SET('5', correct_options) > 0 AND (option5 IS NULL OR option5 = '') AND (option5_image IS NULL OR option5_image = ''))
                 OR (FIND_IN_SET('6', correct_options) > 0 AND (option6 IS NULL OR option6 = '') AND (option6_image IS NULL OR option6_image = ''))
                ))
            )
        ");
        foreach ($sqlErrors as $s) {
            $badIds[] = $s['id'];
        }

        // Flagged by the AI review of the bank and not yet resolved.
        $badIds = array_merge($badIds, AiGenerator::flaggedQuestionIds());

        // A key the strongest students mostly answer against (lib/ItemStats.php).
        $badIds = array_merge($badIds, array_keys(ItemStats::doubts()));

        // Maths that cannot be drawn: the red "LaTeX error" on the list.
        $badIds = array_merge($badIds, AiFixer::latexIssueIds());

        // A picture marker pointing at nothing, or a table that cannot be
        // read — in the question, the solution, or an option.
        foreach (Db::all("SELECT id, question, solution,
                                  option1, option2, option3, option4, option5, option6
                           FROM questions
                           WHERE " . self::bankSql() . " AND (question LIKE '%[[%' OR solution LIKE '%[[%'
                              OR option1 LIKE '%[[%' OR option2 LIKE '%[[%' OR option3 LIKE '%[[%'
                              OR option4 LIKE '%[[%' OR option5 LIKE '%[[%' OR option6 LIKE '%[[%')") as $r) {
            $bad = RichText::problems($r['question']) || RichText::problems($r['solution']);
            for ($i = 1; !$bad && $i <= MAX_OPTIONS; $i++) {
                $bad = (bool)RichText::problems($r["option$i"] ?? '');
            }
            if ($bad) {
                $badIds[] = $r['id'];
            }
        }

        $badIds = array_values(array_unique(array_map('intval', $badIds)));
        set_setting('problem_count', json_encode(['at' => time(), 'n' => count($badIds)]));
        return $badIds;
    }

    private static ?bool $topicReady = null;

    /** Whether questions carry a topic yet (migration 061). */
    public static function topicReady(): bool
    {
        if (self::$topicReady === null) {
            try {
                self::$topicReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'questions' AND COLUMN_NAME = 'topic_id'");
            } catch (PDOException $e) {
                self::$topicReady = false;
            }
        }
        return self::$topicReady;
    }

    /**
     * Put one topic on many questions (the Questions list, the tagging
     * page): only on those of the topic's own chapter, each kept in its
     * History first. Returns how many changed.
     *
     * @param int[] $ids
     */
    public static function setTopic(array $ids, ?int $topicId, string $why): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids || !self::topicReady()) {
            return 0;
        }
        $in = implode(',', $ids);
        if ($topicId === null) {
            $hit = array_map('intval', array_column(Db::all("SELECT id FROM questions WHERE id IN ($in) AND topic_id IS NOT NULL"), 'id'));
        } else {
            $t = Topic::find($topicId);
            if (!$t) {
                throw new InvalidArgumentException('That topic no longer exists.');
            }
            $hit = array_map('intval', array_column(Db::all("SELECT id FROM questions WHERE id IN ($in) AND chapter_id = ? AND (topic_id IS NULL OR topic_id <> ?)",
                [(int)$t['chapter_id'], $topicId]), 'id'));
        }
        if (!$hit) {
            return 0;
        }
        self::snapshotMany($hit, $why);
        Db::run('UPDATE questions SET topic_id = ? WHERE id IN (' . implode(',', $hit) . ')', [$topicId]);
        return count($hit);
    }

    /** How old the remembered count may be before the dashboard works it out again. */
    public const PROBLEM_COUNT_SECONDS = 900;

    /**
     * The number of problemIds(), as last worked out by anyone: by the
     * Questions list, the five-minute cron job, or a dashboard that found
     * it too old. Shared by every staff member, so one slow check serves
     * them all rather than each admin's first visit paying for it.
     */
    public static function problemCount(int $maxAge = self::PROBLEM_COUNT_SECONDS): int
    {
        $c = json_decode((string)get_setting('problem_count'), true);
        if (is_array($c) && isset($c['at'], $c['n']) && (int)$c['at'] > time() - $maxAge) {
            return (int)$c['n'];
        }
        return count(self::problemIds());
    }
}
