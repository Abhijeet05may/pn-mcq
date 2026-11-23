<?php

/**
 * Questions read from a PDF by the AI, into the import preview (Phase 14,
 * 1.56.0, decisions F62–F63).
 *
 * The server never stores or opens the PDF: there is no PDF library on the
 * host. The staff member's browser opens it (PDF.js) and sends the ticked
 * pages one at a time as pictures; each page is one request and one model
 * call (readPage()). The model copies what is printed: questions with their
 * options, an answer or solution only where the page prints one, an answer
 * key page, and where each figure sits, which the browser then cuts from the
 * page (addFigure()). The AI never supplies a key (F62): a question with no
 * printed answer is flagged for a person. finish() hands everything to the
 * same preview and commit as Word and Excel, with the AI label and hidden
 * until shown, as for an AI file; each card carries its page picture to
 * compare. Nothing reaches the bank without a person's commit.
 *
 * At most dailyPages() pages a day for the site (F63), counted in ai_usage.
 * State waits in $_SESSION['pdf_import'], never in the browser (rule 9).
 */

declare(strict_types=1);

final class PdfImport
{
    public const DAILY_DEFAULT = 100;
    public const MAX_PAGES = 100;
    public const MAX_QUESTIONS = 400;
    public const MAX_PAGE_BYTES = 4194304;
    public const MAX_FIGURE_BYTES = 2097152;
    public const FIGURE_FIELDS = ['image', 'solution_image'];
    private const WHO = 'pdf-pages';
    private const TYPES = ['single', 'multiple', 'numerical'];

    private const SYSTEM = <<<'TXT'
You read one page of a printed question paper (a picture) and copy it out as JSON. You copy; you never solve, add or improve.

Return one JSON object:
{
  "continued": "text at the top of the page that finishes a question from the previous page, else empty",
  "questions": [
    {
      "no": "the question number as printed",
      "type": "single | multiple | numerical",
      "question": "the question text",
      "options": ["option (a) text", "option (b) text", "option (c) text", "option (d) text"],
      "options_in_figure": false,
      "answer": null,
      "solution": null,
      "figure": null
    }
  ],
  "key": [ { "no": "1", "answer": "c" } ]
}

Rules:
- Copy every question that starts on this page, in order, with its number as printed. Leave out headings, instructions and page furniture.
- Write all maths in LaTeX between single dollar signs on one line: $\frac{1}{2}mv^{2}$, $30^\circ$, $\sqrt{3}$, $\hat{i}$. Keep the words exactly as printed.
- "options" holds the option texts without their labels. If the options are drawn in a picture, give "options": [] and "options_in_figure": true.
- "type": numerical when the answer is a number to write; multiple only when the paper says more than one option may be right; otherwise single.
- "answer": only when this page prints the answer next to the question: the letter(s) such as "b" or "a,c", or the number. Otherwise null. Never work an answer out.
- "solution": only when this page prints a worked solution for the question. Otherwise null.
- "figure": when the question has a diagram, graph or circuit on this page, its box as fractions of the page: {"x": left, "y": top, "w": width, "h": height}, each from 0 to 1. Otherwise null. When the options are drawn, the box takes the options too.
- "key": when the page is an answer key, each question number with its answer as printed. Otherwise [].
- If you cannot read something, copy what you can and leave the rest out. Return only the JSON object.
TXT;

    public static function available(): bool
    {
        if (!AiFixer::enabled()) {
            return false;
        }
        [$provider] = AiFixer::model();
        $key = Ai::apiKey($provider);
        return $key !== null && $key !== '';
    }

    public static function dailyPages(): int
    {
        return max(0, (int)(get_setting('pdf_daily_pages') ?? self::DAILY_DEFAULT));
    }

    public static function pagesLeft(): int
    {
        return max(0, self::dailyPages() - AiClient::itemsToday(self::WHO));
    }

    /**
     * Begin reading a PDF into a chapter. An earlier unfinished one goes,
     * with its pictures.
     *
     * @throws RuntimeException with a message safe to show
     */
    public static function start(array $in): array
    {
        if (!self::available()) {
            throw new RuntimeException('Reading a PDF needs the AI checker switched on with a key (Super admin → AI helpers).');
        }
        $chapter = Db::one('SELECT id, category FROM chapters WHERE id = ?', [(int)($in['chapter_id'] ?? 0)]);
        if (!$chapter) {
            throw new RuntimeException('Select a chapter.');
        }
        $pages = (int)($in['pages'] ?? 0);
        if ($pages < 1 || $pages > self::MAX_PAGES) {
            throw new RuntimeException('Tick from 1 to ' . self::MAX_PAGES . ' pages to read.');
        }
        if ($pages > self::pagesLeft()) {
            throw new RuntimeException('Only ' . self::pagesLeft() . ' more pages can be read today (' . self::dailyPages() . ' a day). Tick fewer, or read the rest tomorrow.');
        }
        self::cancel();
        $state = [
            'token' => bin2hex(random_bytes(8)),
            'chapter_id' => (int)$chapter['id'],
            'category' => (string)$chapter['category'],
            'difficulty' => in_array($in['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? (string)$in['difficulty'] : 'medium',
            'tolerance' => max(0, (float)($in['numerical_tolerance'] ?? 0.01)),
            'from_ai' => !empty($in['from_ai']),
            'hidden' => !empty($in['hidden']),
            'filename' => mb_substr(mb_scrub(trim((string)($in['filename'] ?? 'paper.pdf'))), 0, 255) ?: 'paper.pdf',
            'questions' => [],
            'key' => [],
            'pages' => 0,
            'read' => 0,
        ];
        $_SESSION['pdf_import'] = $state;
        return ['left' => self::pagesLeft()];
    }

    /**
     * One page: kept as a picture for the preview, read by the model.
     *
     * @param string $kind 'questions' or 'key'
     * @return array{added:list<array{index:int,no:string,figure:?array}>,key:int,left:int,joined:bool}
     * @throws RuntimeException with a message safe to show
     */
    public static function readPage(int $pageNo, string $kind, string $bytes): array
    {
        $state = self::state();
        if ($pageNo < 1 || $pageNo > 2000 || !in_array($kind, ['questions', 'key'], true)) {
            throw new RuntimeException('That page cannot be read.');
        }
        if ($state['pages'] >= self::MAX_PAGES) {
            throw new RuntimeException('One PDF may have at most ' . self::MAX_PAGES . ' pages read.');
        }
        if (self::pagesLeft() < 1) {
            throw new RuntimeException('Today\'s ' . self::dailyPages() . ' pages are read. The rest can be read tomorrow; what is read so far can go to the preview now.');
        }
        $path = ImageExtractor::stageBytes($state['token'], $bytes, self::MAX_PAGE_BYTES);
        $mime = str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg';

        [$provider, $model] = AiFixer::model();
        $res = AiClient::call($provider, $model, self::SYSTEM,
            "PAGE $pageNo\nPAGE KIND: " . ($kind === 'key' ? 'answer key (copy the answers into "key")' : 'questions') . "\nCopy this page as the JSON object described.",
            ['json' => true, 'max_tokens' => 12000, 'images' => [['mime' => $mime, 'data' => $bytes]], 'timeout' => 120,
             'switch_on_timeout' => true, 'who' => 'pdfimport:' . $provider]);
        AiClient::countItems(self::WHO, 1);
        $state = self::state();
        $state['pages']++;
        if (!$res['ok'] || !is_array($res['json'])) {
            $_SESSION['pdf_import'] = $state;
            throw new RuntimeException('The AI did not read page ' . $pageNo . ': ' . ($res['error'] ?: 'its answer was not the JSON asked for') . '. Try the page again, or leave it out.');
        }
        $json = $res['json'];
        $state['read']++;

        // The end of a question begun on the page before.
        $joined = false;
        $tail = self::text($json['continued'] ?? '');
        if ($tail !== '' && $state['questions']) {
            $last = array_key_last($state['questions']);
            if ((int)$state['questions'][$last]['pdf_page'] === $pageNo - 1) {
                $state['questions'][$last]['question'] = trim($state['questions'][$last]['question'] . "\n" . $tail);
                $state['questions'][$last]['notes'][] = 'Joined across pages ' . ($pageNo - 1) . ' and ' . $pageNo . ': check the join.';
                $joined = true;
            }
        }

        $added = [];
        foreach (array_slice(is_array($json['questions'] ?? null) ? $json['questions'] : [], 0, 40) as $item) {
            if (!is_array($item) || count($state['questions']) >= self::MAX_QUESTIONS) {
                continue;
            }
            $q = self::question($item, $pageNo, $path, $state);
            if ($q === null) {
                continue;
            }
            $state['questions'][] = $q;
            $added[] = ['index' => count($state['questions']) - 1, 'no' => $q['pdf_no'], 'figure' => $q['pdf_figure']];
        }
        $keys = 0;
        foreach (is_array($json['key'] ?? null) ? $json['key'] : [] as $k) {
            $no = self::no($k['no'] ?? '');
            $ans = trim((string)($k['answer'] ?? ''));
            if ($no !== '' && $ans !== '' && mb_strlen($ans) <= 30) {
                $state['key'][$no] = $ans;
                $keys++;
            }
        }
        $_SESSION['pdf_import'] = $state;
        return ['added' => $added, 'key' => $keys, 'left' => self::pagesLeft(), 'joined' => $joined];
    }

    /**
     * A figure the browser cut from the page where the model said it sits.
     *
     * @throws RuntimeException with a message safe to show
     */
    public static function addFigure(int $index, string $field, string $bytes): string
    {
        $state = self::state();
        if (!isset($state['questions'][$index]) || !in_array($field, self::FIGURE_FIELDS, true)) {
            throw new RuntimeException('That question is not in this PDF.');
        }
        $path = ImageExtractor::stageBytes($state['token'], $bytes, self::MAX_FIGURE_BYTES);
        $state['questions'][$index][$field] = $path;
        $state['questions'][$index]['figure_missing'] = array_values(array_diff($state['questions'][$index]['figure_missing'], [$field]));
        $_SESSION['pdf_import'] = $state;
        return $path;
    }

    /**
     * Join the key to the questions and open the preview: the same session
     * the Word and Excel imports leave.
     *
     * @return int how many questions go to the preview
     * @throws RuntimeException with a message safe to show
     */
    public static function finish(): int
    {
        $state = self::state();
        if (!$state['questions']) {
            throw new RuntimeException('No question was read from the pages yet.');
        }
        $questions = [];
        foreach ($state['questions'] as $i => $q) {
            $printed = $state['key'][$q['pdf_no']] ?? null;
            if ($printed !== null) {
                $own = $q['pdf_answer'];
                self::setAnswer($q, $printed);
                if ($own !== null && $own !== '' && self::answerKey($q, $own) !== self::answerKey($q, $printed)) {
                    $q['issues'][] = 'The page next to the question gives ' . $own . ' but the answer key gives ' . $printed . '. Set the right one.';
                }
            } elseif ($q['pdf_answer'] !== null && $q['pdf_answer'] !== '') {
                self::setAnswer($q, $q['pdf_answer']);
            }
            $hasKey = $q['question_type'] === 'numerical' ? $q['numerical_answer'] !== null : trim((string)$q['correct_options']) !== '';
            if (!$hasKey) {
                $q['issues'][] = 'No answer found in the PDF for question ' . $q['pdf_no'] . ': set it here. The AI never supplies a key.';
            }
            foreach ($q['figure_missing'] as $f) {
                $q['issues'][] = ($f === 'image' ? 'Question' : 'Solution') . ' figure: the AI saw one but it could not be cut from the page. Attach it here.';
            }
            $q['position'] = $i + 1;
            unset($q['pdf_answer'], $q['pdf_figure']);
            $questions[] = $q;
        }
        $batchId = Db::insert('import_batches', [
            'filename' => $state['filename'],
            'answer_file' => null,
            'chapter_id' => $state['chapter_id'],
            'category' => $state['category'],
            'parsed_count' => count($questions),
            'notes' => 'Import staged',
            'created_by' => mb_substr((string)(Auth::user()['name'] ?? 'Unknown'), 0, 60),
        ]);
        if (!empty($_SESSION['bulk_import']['stageToken'])) {
            ImageExtractor::discard((string)$_SESSION['bulk_import']['stageToken']);
        }
        $_SESSION['bulk_import'] = [
            'stageToken' => $state['token'],
            'batchId' => $batchId,
            'chapter_id' => $state['chapter_id'],
            'category' => $state['category'],
            'difficulty' => $state['difficulty'],
            'questions' => $questions,
            'format' => 'pdf',
            'file_notes' => array_values(array_filter([
                $state['key'] ? null : 'No answer key page was read: questions without an answer printed beside them are flagged.',
                'Read by the AI from ' . $state['read'] . ' page' . ($state['read'] === 1 ? '' : 's') . ': compare each card with its page before committing. "AI check this batch" has a second model look at the keys.',
            ])),
            'from_ai' => $state['from_ai'],
            'hidden' => $state['hidden'],
        ];
        unset($_SESSION['pdf_import']);
        return count($questions);
    }

    /** Throw an unfinished PDF away, with its pictures. */
    public static function cancel(): void
    {
        if (!empty($_SESSION['pdf_import']['token'])) {
            ImageExtractor::discard((string)$_SESSION['pdf_import']['token']);
        }
        unset($_SESSION['pdf_import']);
    }

    // ---- reading the model's answer ------------------------------------------------------

    private static function state(): array
    {
        $s = $_SESSION['pdf_import'] ?? null;
        if (!is_array($s) || empty($s['token'])) {
            throw new RuntimeException('Start again: this PDF is not being read any more.');
        }
        return $s;
    }

    /** One question as the import preview holds it, or null when there is nothing to it. */
    private static function question(array $it, int $pageNo, string $pagePath, array $state): ?array
    {
        $text = self::text($it['question'] ?? '');
        if ($text === '') {
            return null;
        }
        $type = in_array($it['type'] ?? '', self::TYPES, true) ? (string)$it['type'] : 'single';
        $no = self::no($it['no'] ?? '') ?: (string)(count($state['questions']) + 1);
        $inFigure = !empty($it['options_in_figure']);
        $opts = [];
        foreach (array_slice(is_array($it['options'] ?? null) ? array_values($it['options']) : [], 0, MAX_OPTIONS) as $o) {
            $opts[] = self::text(is_scalar($o) ? (string)$o : '');
        }
        $q = [
            'position' => 0, 'difficulty' => $state['difficulty'], 'question' => $text,
            'option1' => '', 'option2' => '', 'option3' => '', 'option4' => '', 'option5' => '', 'option6' => '',
            'option1_image' => null, 'option2_image' => null, 'option3_image' => null,
            'option4_image' => null, 'option5_image' => null, 'option6_image' => null,
            'question_type' => $type, 'correct_options' => '', 'numerical_answer' => null,
            'numerical_tolerance' => $state['tolerance'], 'solution' => self::text($it['solution'] ?? ''),
            'image' => null, 'solution_image' => null, 'options_in_figure' => $type !== 'numerical' && $inFigure,
            'figure_missing' => [], 'issues' => [],
            'notes' => ['Read by the AI from page ' . $pageNo . ' of the PDF: compare it with the page below.'],
            'sheet_ref' => 'PDF page ' . $pageNo . ', Q ' . $no,
            'pdf_page' => $pageNo, 'pdf_no' => $no, 'page_image' => $pagePath,
            'pdf_answer' => isset($it['answer']) && is_scalar($it['answer']) && trim((string)$it['answer']) !== '' ? mb_substr(trim((string)$it['answer']), 0, 30) : null,
            'pdf_figure' => self::box($it['figure'] ?? null),
        ];
        if ($type !== 'numerical' && !$q['options_in_figure']) {
            foreach ($opts as $i => $o) {
                $q['option' . ($i + 1)] = $o;
            }
            if (count(array_filter($opts, static fn($o) => $o !== '')) < 4) {
                $q['issues'][] = 'Could not read four options (a) to (d) from the page. Type them in.';
            }
        }
        if ($q['pdf_figure'] !== null) {
            $q['figure_missing'][] = 'image';
        } elseif ($q['options_in_figure']) {
            $q['issues'][] = 'The options are drawn, but the AI gave no box for the figure. Attach it here.';
        }
        foreach (['question' => $q['question'], 'solution' => $q['solution']] as $label => $t) {
            foreach (AiFixer::latexProblems((string)$t) as $p) {
                $q['issues'][] = ucfirst($label) . ': ' . $p;
            }
        }
        return $q;
    }

    /** The model's text, as a save would hold it. A marker or a table cannot be smuggled in. */
    private static function text($v): string
    {
        $s = is_scalar($v) ? trim((string)$v) : '';
        return $s === '' ? '' : normalize_latex(str_replace(['[[', ']]'], ['[ [', '] ]'], mb_substr($s, 0, 8000)));
    }

    private static function no($v): string
    {
        return is_scalar($v) ? mb_substr(trim(preg_replace('/[^\p{L}\p{N}.\-]/u', '', (string)$v) ?? ''), 0, 12) : '';
    }

    /** A figure's box, each side from 0 to 1, or null. */
    private static function box($b): ?array
    {
        if (!is_array($b)) {
            return null;
        }
        $v = [];
        foreach (['x', 'y', 'w', 'h'] as $k) {
            if (!isset($b[$k]) || !is_numeric($b[$k])) {
                return null;
            }
            $v[$k] = max(0.0, min(1.0, (float)$b[$k]));
        }
        return $v['w'] > 0.02 && $v['h'] > 0.02 ? $v : null;
    }

    /** "b", "(a), (c)", "1,3" or a number as the question's key. */
    private static function setAnswer(array &$q, string $answer): void
    {
        if ($q['question_type'] === 'numerical') {
            $n = str_replace([' ', ','], ['', '.'], $answer);
            if (is_numeric($n)) {
                $q['numerical_answer'] = (float)$n;
            }
            return;
        }
        $key = self::answerKey($q, $answer);
        if ($key !== '') {
            $q['correct_options'] = $key;
            if ($q['question_type'] === 'single' && str_contains($key, ',')) {
                $q['issues'][] = 'The key gives more than one answer for a single-correct question. Set the type or the key.';
            }
        }
    }

    /** An answer as option numbers, "1,3"; '' when it names none. */
    private static function answerKey(array $q, string $answer): string
    {
        if ($q['question_type'] === 'numerical') {
            return trim($answer);
        }
        $a = strtolower(preg_replace('/\b(option|options|and|or|ans|answer)\b/i', ' ', $answer) ?? '');
        preg_match_all('/(?<![a-z])([a-f])(?![a-z])|\b([1-6])\b/', $a, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $hit) {
            $out[] = $hit[1] !== '' ? ord($hit[1]) - 96 : (int)$hit[2];
        }
        $out = array_values(array_unique($out));
        sort($out);
        return implode(',', $out);
    }
}
