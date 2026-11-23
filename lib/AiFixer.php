<?php

/**
 * The AI fixer: finds grammar, LaTeX and formatting mistakes, incomplete
 * or wrong content (a solution, an option), a doubtful key and a missing
 * or wrong figure, and proposes corrections a person can check.
 *
 * Free checks in PHP (and a KaTeX scan run in the browser, see
 * qbank/ai_fix_run.php) decide which questions are worth sending. A
 * chapter check may first send questions in batches to a quick check
 * that only says "fine" or "look closer" (screen()), so the full look,
 * one call per question, is spent only where it is needed. The model's
 * answer is then held to guards before anything is offered:
 *
 *   - a "safe" fix (LaTeX, grammar, format) must keep every number in
 *     order, every picture marker, every table's shape and numbers, and
 *     stay within 40% of the original length; an option fix must also
 *     keep the option's words, so options cannot be swapped;
 *   - content changes (incomplete or wrong question, options, solution)
 *     are only ever a proposal for a person, and never lose a picture or
 *     a table;
 *   - the key is written only when a person presses "Use the AI's
 *     answer" on one question (applyKey()), never in a bulk accept or on
 *     its own; type, chapter and level are never touched;
 *   - a figure is drawn only when a person presses "Draw new figure"
 *     (each drawing is a model call), added only on "Use new figure",
 *     and the old one taken out only on "Remove old figure".
 *
 * Nothing changes a question without a revision saved first (Question::
 * snapshot), so every applied fix can be reverted, all its parts at once.
 */

declare(strict_types=1);

final class AiFixer
{
    public const FIELDS = ['question', 'option1', 'option2', 'option3', 'option4', 'option5', 'option6', 'solution'];
    public const SAFE = ['latex', 'grammar', 'format'];
    public const TYPES = ['latex', 'grammar', 'format', 'incomplete', 'ambiguous', 'answer_suspect', 'figure', 'wrong'];
    public const TYPE_LABELS = ['latex' => 'LaTeX', 'grammar' => 'Grammar', 'format' => 'Format', 'incomplete' => 'Incomplete',
                                'ambiguous' => 'Ambiguous', 'answer_suspect' => 'Answer?', 'figure' => 'Figure', 'wrong' => 'Wrong content',
                                'staff' => 'Staff doubt'];
    public const MODES = ['smart', 'errors_only', 'full', 'selected'];

    /** Questions ticked in the Questions list that one run may take. */
    public const SELECT_MAX = 50;
    /** Questions the quick check reads in one call. */
    public const SCREEN_BATCH = 8;
    /** Rough tokens, for estimates only: a full look at one question, the quick check's share of one, and its prompt per call. */
    private const EST_FULL = [1800, 700];
    private const EST_SCREEN = [700, 60];
    private const EST_SCREEN_CALL = 900;
    /** Share of questions the quick check is expected to send on for a full look, for the estimate. */
    private const EST_DEEP_SHARE = 0.3;
    /** Characters of an SVG figure's source sent to the model; a larger drawing is described as too large. */
    private const SVG_CAP_FULL = 6000;
    private const SVG_CAP_SCREEN = 3000;

    /** Seconds of AI calls per request, so each stays well under the host's limit. */
    private const STEP_SECONDS = 15;
    // One question per request, so the page can say which question is
    // being checked: a second request asking "where are you" would wait
    // for this one behind the session lock.
    private const STEP_MAX = 1;
    /** Seconds each model gets on one question before the next backup is asked. */
    public const CALL_SECONDS = 75;
    /** Time-outs in a row before a run stops: one is a question the model is stuck on, several are the provider. */
    private const TIMEOUTS_IN_A_ROW = 3;

    // ---- settings ---------------------------------------------------------

    public static function enabled(): bool
    {
        return get_setting('aifix_enabled') === '1';
    }

    /** @return array{0:string,1:string} */
    public static function model(): array
    {
        $p = (string)(get_setting('aifix_provider') ?? 'gemini');
        $p = isset(Ai::PROVIDERS[$p]) ? $p : 'gemini';
        return [$p, (string)(get_setting('aifix_model') ?: 'gemini-3.8-flash')];
    }

    public static function dailyLimit(): int
    {
        return max(0, (int)(get_setting('aifix_daily_limit') ?? 1000));
    }

    public static function autoApplySafe(): bool
    {
        return get_setting('aifix_auto_apply_safe') === '1';
    }

    public static function usedToday(): int
    {
        return AiClient::itemsToday('aifix-items');
    }

    // ---- free checks -------------------------------------------------------

    /**
     * Problems found without any AI. Each is [field, type, detail].
     *
     * @return array<int,array{field:string,type:string,detail:string}>
     */
    public static function localIssues(array $q): array
    {
        $out = [];
        $add = static function (string $field, string $type, string $detail) use (&$out): void {
            $out[] = ['field' => $field, 'type' => $type, 'detail' => $detail];
        };
        $isOptions = ($q['question_type'] ?? '') !== 'numerical';
        $inFigure = !empty($q['options_in_figure']);

        foreach (self::FIELDS as $f) {
            $text = (string)($q[$f] ?? '');
            if ($text === '') continue;
            foreach (self::latexProblems($text) as $p) {
                $add($f, 'latex', $p);
            }
            foreach (RichText::problems($text) as $p) {
                $add($f, str_contains($p, 'Picture') ? 'incomplete' : 'format', $p);
            }
            if (preg_match('/ {2,}/', RichText::plain($text))) {
                $add($f, 'grammar', 'Double spaces.');
            }
        }

        if ($isOptions && !$inFigure) {
            for ($i = 1; $i <= MIN_OPTIONS; $i++) {
                if (trim((string)($q["option$i"] ?? '')) === '' && empty($q["option{$i}_image"])) {
                    $add("option$i", 'incomplete', 'Option ' . option_letter($i) . ' is empty.');
                }
            }
        }
        if (trim((string)($q['solution'] ?? '')) === '' && empty($q['solution_image'])) {
            $add('solution', 'incomplete', 'There is no solution.');
        }

        $stem = RichText::plain((string)($q['question'] ?? ''));
        $hasPicture = !empty($q['image']) || RichText::images($q['question'] ?? '') !== [] || !empty($q['passage_id']);
        if (!$hasPicture && preg_match('/\b(figure|fig\.|shown|diagram|graph|circuit shown)\b/i', $stem)) {
            $add('question', 'figure', 'Mentions a figure, but the question has no picture.');
        }
        // An MCQ stem normally runs on into its options ("The SI unit of
        // surface tension is"), so only a dangling comma, bracket, "and"
        // or "the", or a stem of a few words, counts as cut short. Anything stricter
        // flagged three questions in four.
        $end = rtrim(preg_replace('/\$[^$]*\$\s*$/', 'x.', $stem));
        if ($end !== '' && !str_contains((string)($q['question'] ?? ''), '[[table]]') && !$hasPicture
            && (preg_match('/(?:[,;(\[{]|\b(?:and|or|the|a|an))$/iu', $end) || str_word_count($end) < 4)) {
            $add('question', 'incomplete', 'The question seems to stop mid-sentence.');
        }
        return $out;
    }

    /** Unclosed maths, unbalanced braces inside maths, empty \mathrm{} and the like. */
    public static function latexProblems(string $text): array
    {
        $out = [];
        $parts = self::mathParts($text);
        if ($parts['unclosed']) {
            $out[] = 'A $ is never closed: some maths is shown as raw text.';
        }
        foreach ($parts['math'] as $math) {
            $depth = 0;
            foreach (preg_split('//u', preg_replace('/\\\\[{}]/', '', $math), -1, PREG_SPLIT_NO_EMPTY) as $ch) {
                if ($ch === '{') $depth++;
                if ($ch === '}') $depth--;
                if ($depth < 0) break;
            }
            if ($depth !== 0) {
                $out[] = 'Unbalanced { } in $' . mb_substr($math, 0, 40) . '$.';
            }
            // \text{ } is a deliberate space; only a truly empty group is a leftover.
            if (preg_match('/\\\\(mathrm|text|mathbf|vec|overrightarrow)\{\}/', $math, $m)) {
                $out[] = 'An empty \\' . $m[1] . '{} in the maths.';
            }
            // In LaTeX % starts a comment: KaTeX silently drops it and
            // everything after it, with no error to show.
            if (preg_match('/(?<!\\\\)%/', $math)) {
                $out[] = 'A % inside maths hides the rest of it: write \% instead.';
            }
        }
        return $out;
    }

    /**
     * The maths in a text, found as KaTeX's auto-render finds it on the
     * student's screen (assets/vendor/katex/contrib/auto-render.js): the
     * leftmost opening delimiter, $$ before $, closed by the next matching
     * one outside braces, a backslash skipping the character after it. So
     * $a$$b$ is two pieces of maths, not a $$ display block. rich() turns
     * each line break into <br>, and table cells are their own text, so
     * maths never runs across either.
     *
     * @return array{math: string[], outside: string, unclosed: bool}
     */
    public static function mathParts(string $text): array
    {
        static $closers = ['$$' => '$$', '\\[' => '\\]', '$' => '$', '\\(' => '\\)'];
        $math = [];
        $outside = '';
        $unclosed = false;
        $plain = preg_replace(RichText::IMG_RE, '', $text);
        // Tags only inside a table block: elsewhere "<" is maths ($a<b$).
        $plain = preg_replace_callback('/\[\[table\]\](.*?)\[\[\/table\]\]/s',
            static fn($t) => preg_replace('/<[^>]*>/', "\n", $t[1]), $plain);
        // Not \R: without /u it also splits the byte 0x85 inside "Å".
        foreach (preg_split('/\r\n|\n|\r/', $plain) as $line) {
            while ($line !== '' && preg_match('/\$\$|\\\\\[|\$|\\\\\(/', $line, $m, PREG_OFFSET_CAPTURE)) {
                [$open, $at] = $m[0];
                $outside .= substr($line, 0, $at);
                $line = substr($line, $at);
                $end = self::endOfMath($closers[$open], $line, strlen($open));
                if ($end < 0) {
                    $unclosed = true;
                    break;
                }
                $math[] = substr($line, strlen($open), $end - strlen($open));
                $line = substr($line, $end + strlen($closers[$open]));
            }
            $outside .= $line . "\n";
        }
        return ['math' => $math, 'outside' => $outside, 'unclosed' => $unclosed];
    }

    /** KaTeX's findEndOfMath(); byte offsets are safe, every delimiter is ASCII. */
    private static function endOfMath(string $delim, string $text, int $from): int
    {
        $depth = 0;
        $len = strlen($delim);
        for ($i = $from, $n = strlen($text); $i < $n; $i++) {
            $ch = $text[$i];
            if ($depth <= 0 && substr($text, $i, $len) === $delim) {
                return $i;
            }
            if ($ch === '\\') {
                $i++;
            } elseif ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
            }
        }
        return -1;
    }

    /**
     * The first LaTeX fault in a question, for the red mark on the
     * Questions list: an unclosed $, unbalanced braces, a command written
     * outside $...$, or a failure the KaTeX scan recorded. Null if none.
     *
     * @param array $katex AiFixer::katexFailures(), read once per page
     */
    public static function latexIssue(array $q, array $katex = []): ?string
    {
        foreach (self::FIELDS as $field) {
            $text = (string)($q[$field] ?? '');
            if ($text === '') {
                continue;
            }
            $where = $field === 'question' ? 'question' : ($field === 'solution' ? 'solution' : 'option ' . substr($field, -1));
            if ($p = self::latexProblems($text)) {
                return ucfirst($where) . ': ' . $p[0];
            }
            // Maths taken out, what is left should hold no LaTeX commands.
            if (preg_match('/\\\\[A-Za-z]{2,}/', self::mathParts($text)['outside'], $m)) {
                return ucfirst($where) . ': ' . $m[0] . ' is outside $ … $.';
            }
            if (isset($katex[(int)($q['id'] ?? 0)][$field])) {
                return ucfirst($where) . ': KaTeX cannot draw it (' . $katex[(int)$q['id']][$field] . ').';
            }
        }
        return null;
    }

    /**
     * Every question latexIssue() would mark, for the "LaTeX error" filter
     * on the Questions list. Only rows holding a $ or a backslash are read.
     *
     * @return int[]
     */
    public static function latexIssueIds(): array
    {
        $katex = self::katexFailures();
        $like = [];
        foreach (self::FIELDS as $f) {
            $like[] = "$f LIKE '%$%' OR $f LIKE '%\\\\\\\\%'";
        }
        $ids = array_map('intval', array_keys($katex));
        foreach (Db::all('SELECT id, ' . implode(', ', self::FIELDS) . ' FROM questions WHERE ' . Question::bankSql() . ' AND (' . implode(' OR ', $like) . ')') as $q) {
            if (self::latexIssue($q, $katex) !== null) {
                $ids[] = (int)$q['id'];
            }
        }
        return array_values(array_unique($ids));
    }

    /** Failures from the browser's KaTeX scan: question id => [field => message]. */
    public static function katexFailures(): array
    {
        $j = json_decode((string)(get_setting('katex_scan_failures') ?? ''), true);
        return is_array($j) ? $j : [];
    }

    // ---- asking the AI --------------------------------------------------------

    private const SYSTEM = <<<'TXT'
You proofread {subject} multiple-choice questions for {exam}. For one question you get the stem, the options, the solution, the answer key and its figures.

Find, in every field (question, option1 to option6, solution):
- latex: broken KaTeX/LaTeX (unbalanced $ or braces, unknown commands, empty \mathrm{}, words that should not be inside maths, inconsistent \vec vs \overrightarrow);
- grammar: spelling, grammar, articles, broken sentences, stray characters, double spaces, wrong unit capitals (Kg -> kg);
- format: unit formatting, "x 10^5" -> "\times 10^{5}", degree signs, a consistent option style;
- incomplete: the stem is cut off, a value the solution uses is missing from the question, an empty option or solution;
- wrong: the solution's working or result is wrong, or an option is wrong (no option is the right answer, two options are the same, an option does not fit the question);
- figure: the question or the solution needs a figure it does not have, or a figure does not match the text (labels, values, angles, shape), or cannot be read;
- ambiguous: more than one option is right for a single-correct question, or unclear wording;
- answer_suspect: your own solution disagrees with the answer key.

Text format you must keep exactly:
- maths is between single dollar signs: $v = u + at$;
- a picture is a marker on its own line, like [[img:uploads/questions/x.png]] (it may end with |w=60). It is shown to you as "[Figure n]"; a picture is attached as an image, and a drawing made in SVG is given as its source. Never add, remove, move or change a marker; in your corrected text write the marker back exactly where "[Figure n]" was, using the path given in the list of figures;
- a table is a block: [[table]] then <table>…</table> then [[/table]], using only table, tr, th, td, br, b, i, sub, sup with colspan/rowspan. Keep every table, row and cell; you may correct text inside cells.

Rules:
- "fixed" holds only latex, grammar and format corrections, one full corrected text per field you changed, and null for every field you did not change. Never change a number, the meaning, the order of the options, or the answer.
- "proposal" is for incomplete or wrong content: the full corrected text of each field that needs it (question, option1 to option6, solution) and the reason; null for every field that is right. Keep what is right as it is, and keep every figure marker. Never put an answer key in it.
- "figure": when a figure is missing or wrong, "problem" is "missing" or "wrong", "for" is "question" or "solution", "number" is the n of the wrong [Figure n] (null when one is missing), and "detail" says what the figure must show or what is wrong with it. Otherwise "problem" is null.
- "my_answer" is the list of option numbers (1-based) you find correct after solving it yourself; for a numerical question, the one number.
- "confidence" is how sure you are of your fixes.

Reply with JSON only, in exactly this shape:
{"issues":[{"field":"question","type":"latex","detail":"..."}],"fixed":{"question":null,"option1":null,"option2":null,"option3":null,"option4":null,"option5":null,"option6":null,"solution":null},"proposal":{"question":null,"option1":null,"option2":null,"option3":null,"option4":null,"option5":null,"option6":null,"solution":null,"reason":""},"figure":{"problem":null,"for":"question","number":null,"detail":""},"my_answer":[2],"confidence":"high"}
TXT;

    /**
     * Ask the model about one question (as stored, or as typed in an
     * import preview) and judge its answer. Writes nothing.
     *
     * @param array $local issues from localIssues(), passed to the model
     * @param string $hint what the quick check thought, for its full look
     * @return array{ok:bool,error:?string,issues:array,fixed:array,proposal:?array,figure:?array,ai_answer:?string,agrees:?bool,confidence:?string,guard_notes:array,in:int,out:int}
     */
    public static function analyse(array $q, array $local, string $who, string $staffNote = '', string $hint = ''): array
    {
        $staffNote = mb_substr(trim(preg_replace('/\s+/u', ' ', $staffNote)), 0, 500);
        [$provider, $model] = self::model();
        $chapter = !empty($q['chapter_id']) ? (string)Db::value('SELECT name FROM chapters WHERE id = ?', [(int)$q['chapter_id']]) : '';

        $n = 0;
        $images = [];
        $figMap = [];
        [$fieldText, $figText] = self::promptFields($q, $n, $images, $figMap, self::SVG_CAP_FULL);

        $types = ['single' => 'single correct', 'multiple' => 'one or more correct', 'numerical' => 'numerical answer', 'passage' => 'passage based'];
        $user = 'Chapter: ' . ($chapter ?: 'unknown') . "\nType: " . ($types[$q['question_type'] ?? ''] ?? ($q['question_type'] ?? '')) . "\nLevel: " . ($q['difficulty'] ?? '') . "\n\n";
        $user .= $fieldText;
        $user .= 'ANSWER KEY: ' . self::keyText($q) . "\n";
        if (!empty($q['options_in_figure'])) {
            $user .= "The four choices are drawn inside the question's figure; options 1 to 4 mean (a) to (d) there.\n";
        }
        $user .= $figText;
        if ($local) {
            $user .= "\nAlready found by simple checks (confirm and fix what you can):\n";
            foreach ($local as $l) {
                $user .= '- ' . $l['field'] . ' (' . $l['type'] . '): ' . $l['detail'] . "\n";
            }
        }
        if ($hint !== '') {
            // From the quick many-at-once check, which may be mistaken.
            $user .= "\nA quick first check thought: " . mb_substr($hint, 0, 400) . "\nLook at that closely; it may be mistaken.\n";
        }
        if ($staffNote !== '') {
            // From the teacher who sent this question. The same rules and
            // guards apply: it can point the model, not widen what it may do.
            $user .= "\nA teacher checking this question says: \"" . $staffNote . "\"\n"
                . "Check that first. If it is a LaTeX, grammar or format fault, fix it. If the content is wrong, give the corrected fields as a proposal with the reason. If a figure is missing or wrong, say so under figure. If the answer key looks wrong, report it as answer_suspect. If the teacher is mistaken, say so in an issue.\n";
        }

        $res = AiClient::call($provider, $model, Ai::fill(self::SYSTEM, ...Ai::context($q)), $user, [
            // 75 s each, then the next backup model: a slow spell at the
            // provider moves on instead of failing the question.
            'json' => true, 'images' => $images, 'max_tokens' => 4000, 'timeout' => self::CALL_SECONDS, 'switch_on_timeout' => true,
            'who' => $who . ':' . $provider,
        ]);
        AiClient::countItems('aifix-items', 1);
        if (!$res['ok'] || !is_array($res['json'])) {
            // 200 means the provider is fine and this one answer was unusable.
            return ['ok' => false, 'error' => $res['error'] ?? 'No answer.', 'unreadable' => ($res['status'] ?? 0) === 200, 'timeout' => !empty($res['timeout']), 'model' => $res['model'] ?? null, 'issues' => $local, 'fixed' => [], 'proposal' => null,
                    'figure' => null, 'ai_answer' => null, 'agrees' => null, 'confidence' => null, 'guard_notes' => [], 'in' => $res['input_tokens'], 'out' => $res['output_tokens']];
        }
        // A model that writes "[Figure n]" back instead of the marker means
        // the marker; put it back before the guards compare.
        $j = $res['json'];
        $back = static fn($t) => is_string($t)
            ? preg_replace_callback('/\[Figure (\d+)\]/', static fn($m) => isset($figMap[(int)$m[1]]['marker']) ? $figMap[(int)$m[1]]['marker'] : $m[0], $t) : $t;
        foreach (['fixed', 'proposal'] as $part) {
            if (is_array($j[$part] ?? null)) {
                foreach ($j[$part] as $k => $v) {
                    if ($k !== 'reason') $j[$part][$k] = $back($v);
                }
            }
        }
        return ['ok' => true, 'error' => null, 'in' => $res['input_tokens'], 'out' => $res['output_tokens'], 'model' => $res['model'] ?? $model]
            + self::judge($q, $j, $local, $figMap);
    }

    /** The answer key as the model is told it. */
    private static function keyText(array $q): string
    {
        return ($q['question_type'] ?? '') === 'numerical'
            ? (string)(float)($q['numerical_answer'] ?? 0)
            : implode(', ', parse_options((string)($q['correct_options'] ?? '')));
    }

    /**
     * A question's fields as the model reads them, and the list of its
     * figures. Every figure gets one number n, shown as "[Figure n]": the
     * markers in the text, then the separate figure columns. A picture
     * is attached as an image; an SVG drawing goes as its source, since
     * the models are not sent SVG as an image.
     *
     * @param array<int,array> $figMap filled: n => path, field, and the marker or the column
     * @return array{0:string,1:string} the fields, then the figures (both may be '')
     */
    private static function promptFields(array $q, int &$n, array &$images, array &$figMap, int $svgCap): array
    {
        $fields = '';
        $list = [];
        $svgs = '';
        foreach (self::FIELDS as $f) {
            $text = (string)($q[$f] ?? '');
            if ($text === '' && str_starts_with($f, 'option') && (int)substr($f, 6) > 4) continue;
            $before = $n;
            $t = RichText::forAi($text, $n);
            $fields .= strtoupper($f) . ":\n" . ($t === '' ? '(empty)' : $t) . "\n\n";
            foreach (RichText::images($text) as $k => $m) {
                $num = $before + $k + 1;
                $marker = '[[img:' . $m['path'] . ($m['w'] ? '|w=' . $m['w'] : '') . ']]';
                $figMap[$num] = ['path' => $m['path'], 'field' => $f, 'marker' => $marker];
                $list[] = '[Figure ' . $num . '] = ' . $marker . self::figurePart($m['path'], $num, $images, $svgs, $svgCap);
            }
        }
        $columns = ['image' => ['question', 'the question\'s separate figure'], 'solution_image' => ['solution', 'the solution\'s separate figure']];
        for ($i = 1; $i <= MAX_OPTIONS; $i++) {
            $columns["option{$i}_image"] = ["option$i", 'the picture of option ' . $i];
        }
        foreach ($columns as $col => [$field, $what]) {
            if (empty($q[$col])) continue;
            $n++;
            $figMap[$n] = ['path' => (string)$q[$col], 'field' => $field, 'column' => $col];
            $list[] = '[Figure ' . $n . ']: ' . $what . self::figurePart((string)$q[$col], $n, $images, $svgs, $svgCap);
        }
        return [$fields, $list ? "\nFigures:\n" . implode("\n", $list) . "\n" . $svgs : ''];
    }

    /** How one figure reaches the model, said in its line of the list. */
    private static function figurePart(string $stored, int $num, array &$images, string &$svgs, int $svgCap): string
    {
        $path = self::localPath($stored);
        if ($path === null) {
            return ' (the file is missing)';
        }
        if (str_ends_with(strtolower($path), '.svg')) {
            $src = (string)file_get_contents($path);
            if (strlen($src) > $svgCap) {
                return ' (an SVG drawing too large to send; judge it from the text only)';
            }
            $svgs .= "SVG source of Figure $num:\n" . $src . "\n";
            return ' (an SVG drawing; its source is below)';
        }
        if (($img = self::imagePart($stored)) !== null) {
            $images[] = $img;
            return ' (attached as image ' . count($images) . ')';
        }
        return ' (could not be attached)';
    }

    /** A stored upload path on disk, or null when it is not one of ours or is gone. */
    private static function localPath(string $stored): ?string
    {
        $rel = ltrim(preg_replace('#^(\.\./)+#', '', $stored), '/');
        if ($rel === '' || str_contains($rel, '..') || !str_starts_with($rel, 'uploads/')) return null;
        $path = APP_ROOT . '/' . $rel;
        return is_file($path) ? $path : null;
    }

    // ---- splitting options out of the question text ----------------------
    //
    // For an import where the (a) to (d) labels could not be found, so the
    // options are still inside the question text. This is not a fix: it
    // only moves text into the option boxes. splitGuard() holds the model
    // to that, character for character, and the browser shows the result
    // as a proposal that writes nothing until a person accepts it.

    private const SPLIT_SYSTEM = <<<'TXT'
You divide one multiple-choice question, typed as a single block of text, into its stem and its options.
The options are labelled in the text, for example (a) (b) (c) (d), a) b) c) d), A. B. C. D. or (1) (2) (3) (4).

Rules:
- Copy every character exactly as it is. Do not correct, translate, reword, reorder, add or drop anything, not even a space inside maths, a full stop or a broken LaTeX command.
- Leave the labels out. The stem is everything before the first label; each option is the text after its label, up to the next label or the end.
- Keep maths between its dollar signs, and keep every "[Figure n]" and every [[table]] block exactly where it is.
- If the text does not hold four to six labelled options, reply with "stem": null and say why in "reason".

Reply with JSON only, in exactly this shape:
{"stem":"...","options":["...","...","...","..."],"reason":""}
TXT;

    /** What may stand between two pieces once spaces are gone: one option label. */
    private const SPLIT_LABEL_RE = '/^\(?[A-Fa-f1-6][).:]$/';

    /**
     * Ask the model to split a question's text into stem and options.
     * Writes nothing.
     *
     * @return array{ok:bool,error:?string,stem:?string,options:string[]}
     */
    public static function splitOptions(array $q, string $who): array
    {
        $n = 0;
        $raw = (string)($q['question'] ?? '');
        $text = RichText::forAi($raw, $n);
        if (trim($text) === '') {
            return ['ok' => false, 'error' => 'The question text is empty.', 'stem' => null, 'options' => []];
        }
        $figMarker = [];
        foreach (RichText::images($raw) as $k => $m) {
            $figMarker[$k + 1] = '[[img:' . $m['path'] . ($m['w'] ? '|w=' . $m['w'] : '') . ']]';
        }

        [$provider, $model] = self::model();
        $res = AiClient::call($provider, $model, self::SPLIT_SYSTEM, "TEXT:\n" . $text, [
            'json' => true, 'max_tokens' => 3000, 'timeout' => self::CALL_SECONDS, 'switch_on_timeout' => true,
            'who' => $who . ':' . $provider,
        ]);
        AiClient::countItems('aifix-items', 1);
        if (!$res['ok'] || !is_array($res['json'])) {
            return ['ok' => false, 'error' => 'The AI did not answer: ' . ($res['error'] ?? 'no answer.'), 'stem' => null, 'options' => []];
        }
        return self::splitFromAnswer($text, $res['json'], $figMarker);
    }

    /**
     * The model's split, held to splitGuard(). Kept apart from the call so
     * the rules can be tested without a model.
     *
     * @param string $sent      the text exactly as the model was given it
     * @param array  $figMarker figure number => the marker it stands for
     * @return array{ok:bool,error:?string,stem:?string,options:string[]}
     */
    public static function splitFromAnswer(string $sent, array $j, array $figMarker = []): array
    {
        $fail = static fn(string $why): array => ['ok' => false, 'error' => $why, 'stem' => null, 'options' => []];
        $stem = $j['stem'] ?? null;
        $options = $j['options'] ?? null;
        if (!is_string($stem) || !is_array($options)) {
            $reason = is_string($j['reason'] ?? null) ? trim($j['reason']) : '';
            return $fail('The AI could not find the options' . ($reason !== '' ? ': ' . $reason : '.'));
        }
        $options = array_values($options);
        foreach ($options as $o) {
            if (!is_string($o)) {
                return $fail('The AI\'s answer was not in the expected form.');
            }
        }
        // A model that kept the label on an option ("(a) 5 m/s") has still
        // split it right; the guard then finds the label where it belongs.
        $options = array_map(static fn(string $o): string => (string)preg_replace('/^\s*\(?[A-Fa-f1-6][).:]\s*/', '', $o, 1), $options);
        if (count($options) < MIN_OPTIONS || count($options) > MAX_OPTIONS) {
            return $fail('The AI found ' . count($options) . ' options; a question needs ' . MIN_OPTIONS . ' to ' . MAX_OPTIONS . '.');
        }
        $problem = self::splitGuard($sent, $stem, $options);
        if ($problem !== null) {
            return $fail('The AI\'s split was not used: ' . $problem . ' Type the options in by hand.');
        }

        $back = static fn(string $t): string => trim((string)preg_replace_callback(
            '/\[Figure (\d+)\]/', static fn($m) => $figMarker[(int)$m[1]] ?? $m[0], $t
        ));
        return ['ok' => true, 'error' => null, 'stem' => $back($stem), 'options' => array_map($back, $options)];
    }

    /**
     * Why a split is not the original text divided up, or null when it is.
     *
     * Spaces aside, the stem must be where the text starts, each option
     * must come next in order with nothing but one label before it, and
     * nothing may be left over after the last. So nothing can be added,
     * dropped, reworded, corrected or moved.
     */
    public static function splitGuard(string $original, string $stem, array $options): ?string
    {
        $squash = static fn(string $s): string => (string)preg_replace('/\s+/u', '', $s);
        $text = $squash($original);
        $s = $squash($stem);
        if ($s === '') {
            return 'the question part came back empty.';
        }
        if (!str_starts_with($text, $s)) {
            return 'the question part is not the start of the original text.';
        }
        $pos = strlen($s);
        foreach (array_values($options) as $i => $opt) {
            $o = $squash((string)$opt);
            $n = $i + 1;
            if ($o === '') {
                return "option $n came back empty.";
            }
            $at = strpos($text, $o, $pos);
            if ($at === false) {
                return "option $n is not in the original text, or is out of order.";
            }
            if (!preg_match(self::SPLIT_LABEL_RE, substr($text, $pos, $at - $pos))) {
                return "something other than a label stands before option $n.";
            }
            $pos = $at + strlen($o);
        }
        if ($pos !== strlen($text)) {
            return 'some text after the last option was left out.';
        }
        return null;
    }

    private static function imagePart(string $stored): ?array
    {
        $rel = ltrim(preg_replace('#^(\.\./)+#', '', $stored), '/');
        if (str_contains($rel, '..')) return null;
        $path = APP_ROOT . '/' . $rel;
        if (!is_file($path) || filesize($path) > 3 * 1024 * 1024) return null;
        $info = @getimagesize($path);
        $mime = $info['mime'] ?? '';
        return in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)
            ? ['mime' => $mime, 'data' => (string)file_get_contents($path)] : null;
    }

    /**
     * The model's JSON, held to the guards.
     *
     * @param array<int,array> $figMap the question's figures by number, from promptFields()
     * @return array{issues:array,fixed:array,proposal:?array,figure:?array,ai_answer:?string,agrees:?bool,confidence:?string,guard_notes:array}
     */
    public static function judge(array $q, array $j, array $local = [], array $figMap = []): array
    {
        $issues = $local;
        $seen = [];
        foreach ($local as $l) {
            $seen[$l['field'] . '|' . $l['type'] . '|' . $l['detail']] = true;
        }
        foreach ((array)($j['issues'] ?? []) as $is) {
            if (!is_array($is)) continue;
            $field = in_array($is['field'] ?? '', self::FIELDS, true) ? $is['field'] : 'question';
            $type = in_array($is['type'] ?? '', self::TYPES, true) ? $is['type'] : 'grammar';
            $detail = mb_substr(trim((string)($is['detail'] ?? '')), 0, 500);
            if (!isset($seen["$field|$type|$detail"])) {
                $issues[] = ['field' => $field, 'type' => $type, 'detail' => $detail];
                $seen["$field|$type|$detail"] = true;
            }
        }

        $notes = [];
        $fixed = [];
        $proposal = array_fill_keys(self::FIELDS, null) + ['reason' => ''];
        foreach ((array)($j['fixed'] ?? []) as $field => $after) {
            if (!in_array($field, self::FIELDS, true) || !is_string($after)) continue;
            $before = (string)($q[$field] ?? '');
            $after = normalize_latex(trim($after));
            if ($after === '' || $after === trim($before)) continue;
            if ($before === '') {
                $notes[] = "$field: the AI tried to fill an empty field; that is content, not a fix.";
                continue;
            }
            $why = self::guard($field, $before, $after);
            $keepsFigures = self::markerProblem($before, $after) === null && self::tableShapeProblem($before, $after, false) === null;
            if ($why !== null && in_array($field, ['question', 'solution'], true) && $keepsFigures) {
                // More than formatting (too long a change, or numbers moved, as
                // when a garbled solution is written out again): never applied
                // as a safe fix, but offered as a proposal for a person to read.
                // An option's words moving here is a swap, and is dropped; a
                // wrong option comes through "proposal" with its reason.
                $proposal[$field] = $after;
                $proposal['reason'] = trim($proposal['reason'] . ' ' . ($why === 'length'
                    ? 'The change to the ' . self::fieldName($field) . ' is too large to be only formatting.'
                    : 'The ' . self::fieldName($field) . ' was rewritten (' . $why . '); read it before accepting.'));
                $notes[] = "$field: $why; moved to the proposal.";
            } elseif ($why !== null) {
                $notes[] = "$field: $why";
                $issues[] = ['field' => $field, 'type' => 'format', 'detail' => 'AI tried to change content (' . $why . '); the fix was discarded.'];
            } else {
                $fixed[$field] = $after;
            }
        }

        $p = is_array($j['proposal'] ?? null) ? $j['proposal'] : [];
        foreach (self::FIELDS as $field) {
            $after = isset($p[$field]) && is_string($p[$field]) ? normalize_latex(trim($p[$field])) : '';
            $before = (string)($q[$field] ?? '');
            if ($after === '' || $after === trim($before)) continue;
            // A fifth or sixth option is never added by a proposal.
            if (in_array($field, ['option5', 'option6'], true) && trim($before) === '' && empty($q[$field . '_image'])) {
                $notes[] = "$field proposal: the question has no such option; discarded.";
                continue;
            }
            // A proposal may change words and numbers, but never lose a picture or a table.
            $mk = self::markerProblem($before, $after) ?? self::tableShapeProblem($before, $after, false);
            if ($mk !== null) {
                $notes[] = "$field proposal: $mk; discarded.";
                continue;
            }
            $proposal[$field] = $after;
        }
        $proposal['reason'] = trim($proposal['reason'] . ' ' . mb_substr(trim((string)($p['reason'] ?? '')), 0, 600));
        if (!array_filter(array_intersect_key($proposal, array_flip(self::FIELDS)), 'is_string')) {
            $proposal = null;
        } else {
            $proposal = array_filter($proposal, static fn($v) => $v !== null);
        }

        $figure = self::figureFrom($q, $j, $local, $figMap, $notes);
        if ($figure !== null && !array_filter($issues, static fn($i) => $i['type'] === 'figure')) {
            $issues[] = ['field' => $figure['for'], 'type' => 'figure', 'detail' => $figure['detail'] !== '' ? $figure['detail']
                : ($figure['problem'] === 'missing' ? 'A figure is missing.' : 'The figure does not match the text.')];
        }

        // Its own solve, against the key. The key itself is never changed here.
        [$aiAnswer, $agrees] = self::answerAgainstKey($q, (array)($j['my_answer'] ?? []));
        if ($agrees === false && !array_filter($issues, static fn($i) => $i['type'] === 'answer_suspect')) {
            $issues[] = ['field' => 'question', 'type' => 'answer_suspect', 'detail' => 'The AI got ' . self::answerWords($q, $aiAnswer)
                . '; the key says ' . self::answerWords($q, self::keyText($q)) . '.'];
        }

        $conf = in_array($j['confidence'] ?? '', ['high', 'medium', 'low'], true) ? $j['confidence'] : null;
        return ['issues' => $issues, 'fixed' => $fixed, 'proposal' => $proposal, 'figure' => $figure, 'ai_answer' => $aiAnswer,
                'agrees' => $agrees, 'confidence' => $conf, 'guard_notes' => $notes];
    }

    /** "Option B" or "Solution", for a person to read. */
    public static function fieldName(string $field): string
    {
        return $field === 'question' ? 'question' : ($field === 'solution' ? 'solution' : 'option ' . strtoupper(option_letter((int)substr($field, 6))));
    }

    /**
     * What the model said about a figure, tied to the figure it means. A
     * wrong figure is one of the question's or the solution's own; a
     * picture of an option is only reported, never redrawn. With no word
     * from the model, the free check's "mentions a figure but has none"
     * still counts as a missing figure.
     *
     * @return array{problem:string,for:string,old:?string,detail:string}|null
     */
    private static function figureFrom(array $q, array $j, array $local, array $figMap, array &$notes): ?array
    {
        $fj = is_array($j['figure'] ?? null) ? $j['figure'] : [];
        $problem = in_array($fj['problem'] ?? null, ['missing', 'wrong'], true) ? $fj['problem'] : null;
        $detail = mb_substr(trim((string)($fj['detail'] ?? '')), 0, 500);
        $own = array_filter($figMap, static fn($f) => in_array($f['field'], ['question', 'solution'], true));

        if ($problem === 'wrong') {
            $num = is_numeric($fj['number'] ?? null) ? (int)$fj['number'] : 0;
            $fig = $figMap[$num] ?? (count($own) === 1 ? reset($own) : null);
            if ($fig !== null && in_array($fig['field'], ['question', 'solution'], true)) {
                return ['problem' => 'wrong', 'for' => $fig['field'], 'old' => $fig['path'], 'detail' => $detail];
            }
            $notes[] = $fig !== null ? 'figure: an option\'s picture is said to be wrong; reported only, never redrawn.'
                : 'figure: said to be wrong, but which figure was not clear; reported only.';
            return null;
        }
        if ($problem === 'missing') {
            $for = ($fj['for'] ?? '') === 'solution' ? 'solution' : 'question';
            if (array_filter($own, static fn($f) => $f['field'] === $for) || ($for === 'question' && (!empty($q['passage_id']) || !empty($q['options_in_figure'])))) {
                $notes[] = "figure: said to be missing from the $for, which has one; ignored.";
                return null;
            }
            return ['problem' => 'missing', 'for' => $for, 'old' => null, 'detail' => $detail];
        }
        foreach ($local as $l) {
            if ($l['type'] === 'figure') {
                return ['problem' => 'missing', 'for' => 'question', 'old' => null, 'detail' => $l['detail']];
            }
        }
        return null;
    }

    /**
     * The model's own answer, and whether it is the key: options as a
     * sorted list, a number within the question's tolerance (at least 1%).
     *
     * @return array{0:?string,1:?bool}
     */
    public static function answerAgainstKey(array $q, array $mine): array
    {
        if (($q['question_type'] ?? '') === 'numerical') {
            $v = $mine[0] ?? null;
            if (!is_numeric($v)) {
                return [null, null];
            }
            $tol = max((float)($q['numerical_tolerance'] ?? 0), abs((float)($q['numerical_answer'] ?? 0)) * 0.01);
            return [(string)(float)$v, abs((float)$v - (float)($q['numerical_answer'] ?? 0)) <= $tol];
        }
        $set = [];
        foreach ($mine as $a) {
            if (is_numeric($a) && (int)$a >= 1 && (int)$a <= MAX_OPTIONS) $set[(int)$a] = true;
        }
        $set = array_keys($set);
        sort($set);
        if (!$set) {
            return [null, null];
        }
        $key = parse_options((string)($q['correct_options'] ?? ''));
        sort($key);
        return [implode(',', $set), $set === $key];
    }

    /** An answer as a person reads it: "(b), (d)" or "4.25". */
    public static function answerWords(array $q, ?string $answer): string
    {
        if ($answer === null || $answer === '') {
            return 'nothing';
        }
        return ($q['question_type'] ?? '') === 'numerical' ? $answer
            : implode(', ', array_map(static fn(int $o): string => '(' . option_letter($o) . ')', parse_options($answer)));
    }

    /**
     * Why a safe fix of one field is not safe, or null when it is. 'length'
     * alone means it may still be offered as a proposal.
     */
    public static function guard(string $field, string $before, string $after): ?string
    {
        if (QuestionMatch::numbers($before) !== QuestionMatch::numbers($after)) {
            return 'a number changed';
        }
        if (($m = self::markerProblem($before, $after)) !== null) {
            return $m;
        }
        if (($t = self::tableShapeProblem($before, $after, true)) !== null) {
            return $t;
        }
        // Options: the same words too, so two options cannot trade places.
        if (str_starts_with($field, 'option') && !AiGenerator::sameContent($before, $after)) {
            return 'the option\'s words changed';
        }
        $a = mb_strlen(RichText::plain($before));
        $b = mb_strlen(RichText::plain($after));
        if ($a > 0 && abs($b - $a) / $a > 0.4) {
            return 'length';
        }
        return null;
    }

    private static function markerProblem(string $before, string $after): ?string
    {
        $key = static fn(array $m) => $m['path'] . '|' . ($m['w'] ?? '');
        return array_map($key, RichText::images($before)) === array_map($key, RichText::images($after))
            ? null : 'a picture was added, removed or moved';
    }

    private static function tableShapeProblem(string $before, string $after, bool $numbersToo): ?string
    {
        $a = RichText::tables($before);
        $b = RichText::tables($after);
        if (count($a) !== count($b)) {
            return 'a table was added or removed';
        }
        foreach ($a as $i => $ta) {
            $tb = $b[$i];
            if ($ta === null || $tb === null) {
                return $ta === $tb ? null : 'a table cannot be read';
            }
            if (count($ta) !== count($tb)) {
                return 'a table row was added or removed';
            }
            foreach ($ta as $r => $cells) {
                if (count($cells) !== count($tb[$r])) {
                    return 'a table cell was added or removed';
                }
                if ($numbersToo) {
                    foreach ($cells as $c => $text) {
                        if (QuestionMatch::numbers($text) !== QuestionMatch::numbers($tb[$r][$c])) {
                            return 'a number in a table changed';
                        }
                    }
                }
            }
        }
        return null;
    }

    // ---- storing and applying ------------------------------------------------------

    /** The fields a fix may touch, as they are now. */
    public static function originalOf(array $q): array
    {
        $o = [];
        foreach (self::FIELDS as $f) {
            $o[$f] = (string)($q[$f] ?? '');
        }
        $o['correct_options'] = (string)($q['correct_options'] ?? '');
        $o['numerical_answer'] = (string)($q['numerical_answer'] ?? '');
        return $o;
    }

    /**
     * Record what the AI found for one stored question. Returns the
     * ai_fixes id. A newer check of a question replaces any fix of it
     * still waiting, which is marked out of date.
     *
     * @param string $depth 'screen' when only the quick check looked at it
     */
    public static function record(array $q, array $r, ?int $runId, string $depth = 'full'): int
    {
        // fix_types is a SET of the AI's own kinds; a teacher's note ('staff')
        // stays in the issues text only.
        $types = array_values(array_intersect(array_unique(array_map(static fn($i) => $i['type'], $r['issues'])), self::TYPES));
        $fig = $r['figure'] ?? null;
        $nothing = !$r['fixed'] && !$r['proposal'] && !$r['issues'] && !$fig;
        foreach (Db::all("SELECT id FROM ai_fixes WHERE question_id = ? AND status = 'pending' AND figure_new IS NOT NULL", [(int)$q['id']]) as $old) {
            self::dropUnusedFigure((int)$old['id']);
        }
        Db::run("UPDATE ai_fixes SET status = 'stale' WHERE question_id = ? AND status = 'pending'", [(int)$q['id']]);
        return Db::insert('ai_fixes', [
            'run_id'              => $runId,
            'depth'               => $depth === 'screen' ? 'screen' : 'full',
            'question_id'         => (int)$q['id'],
            'question_updated_at' => $q['updated_at'],
            'issues'              => json_encode($r['issues'], JSON_UNESCAPED_UNICODE),
            'original'            => json_encode(self::originalOf($q), JSON_UNESCAPED_UNICODE),
            'fixed'               => $r['fixed'] ? json_encode($r['fixed'], JSON_UNESCAPED_UNICODE) : null,
            'proposal'            => $r['proposal'] ? json_encode($r['proposal'], JSON_UNESCAPED_UNICODE) : null,
            'fix_types'           => $types ? implode(',', $types) : null,
            'ai_answer'           => $r['ai_answer'],
            'answer_agrees'       => $r['agrees'] === null ? null : ($r['agrees'] ? 1 : 0),
            'confidence'          => $r['confidence'],
            'guard_notes'         => $r['guard_notes'] ? implode("\n", $r['guard_notes']) : null,
            'figure_problem'      => $fig['problem'] ?? null,
            'figure_for'          => $fig['for'] ?? null,
            'figure_old'          => isset($fig['old']) ? mb_substr((string)$fig['old'], 0, 255) : null,
            'figure_detail'       => isset($fig['detail']) && $fig['detail'] !== '' ? mb_substr((string)$fig['detail'], 0, 500) : null,
            // Nothing found at all: kept as checked, so the same version
            // is not sent again, but shown nowhere.
            'status'              => $nothing ? 'accepted' : 'pending',
            'verified'            => $nothing ? 1 : 0,
        ]);
    }

    /**
     * May a person accept this fix with others, ticked in a list. Its
     * changes are wording, LaTeX and format only (the guards saw to
     * that). An "incomplete" note, such as a missing solution, is left
     * for later and does not block it; a doubted answer, an ambiguous
     * question, wrong content, a figure or a proposal does, since those
     * need reading.
     */
    public static function bulkAcceptable(array $fix): bool
    {
        $types = array_filter(explode(',', (string)($fix['fix_types'] ?? '')));
        return ($fix['status'] ?? '') === 'pending' && !empty($fix['fixed']) && empty($fix['proposal'])
            && empty($fix['figure_problem']) && !array_diff($types, array_merge(self::SAFE, ['incomplete']));
    }

    /** May this fix be applied without a person: safe types only, high confidence, nothing else outstanding. */
    public static function autoApplicable(array $fix): bool
    {
        if ($fix['status'] !== 'pending' || empty($fix['fixed']) || !empty($fix['proposal']) || $fix['confidence'] !== 'high'
            || !empty($fix['figure_problem']) || (isset($fix['answer_agrees']) && (string)$fix['answer_agrees'] === '0')) {
            return false;
        }
        foreach (array_filter(explode(',', (string)$fix['fix_types'])) as $t) {
            if (!in_array($t, self::SAFE, true)) {
                return false;
            }
        }
        return true;
    }

    /** The proposal's fields, ready to write: question, options and solution. */
    public static function proposalFields(array $fix): array
    {
        $p = json_decode((string)($fix['proposal'] ?? ''), true) ?: [];
        return array_filter(array_intersect_key($p, array_flip(self::FIELDS)), 'is_string');
    }

    /**
     * Write a fix into its question.
     *
     * @param array|null $fields field => text to write; null means the
     *        stored safe fixes ("edited" values come from a person)
     * @throws RuntimeException with a message safe to show
     */
    public static function apply(int $fixId, ?int $staffId, string $status, ?array $fields = null): void
    {
        $fix = Db::one('SELECT * FROM ai_fixes WHERE id = ?', [$fixId]);
        if (!$fix || !in_array($fix['status'], ['pending'], true)) {
            throw new RuntimeException('That fix is not waiting to be applied.');
        }
        $q = Question::find((int)$fix['question_id']);
        if (!$q) {
            throw new RuntimeException('The question no longer exists.');
        }
        if ($q['updated_at'] !== $fix['question_updated_at']) {
            Db::update('ai_fixes', ['status' => 'stale'], 'id = ?', [$fixId]);
            throw new RuntimeException('The question was changed after the AI read it, so this fix is out of date. Run the check again.');
        }
        $fields ??= json_decode((string)$fix['fixed'], true) ?: [];
        $row = [];
        foreach ($fields as $f => $text) {
            if (in_array($f, self::FIELDS, true) && is_string($text)) {
                $row[$f] = RichText::cleanForSave(normalize_latex($text));
            }
        }
        if (!$row) {
            throw new RuntimeException('There is nothing to apply.');
        }
        foreach (['question', 'solution'] as $f) {
            if (isset($row[$f]) && ($p = RichText::problems($row[$f]))) {
                throw new RuntimeException(ucfirst($f) . ': ' . $p[0]);
            }
        }
        if (isset($row['question'])) {
            $row['fingerprint'] = question_fingerprint($row['question']);
            $row['skeleton_fingerprint'] = QuestionMatch::skeletonFingerprint($row['question']);
        }
        $text = ($row['question'] ?? $q['question']) . ($row['solution'] ?? $q['solution']);
        $row['has_latex'] = has_latex((string)$text) ? 1 : 0;

        Db::begin();
        try {
            $rev = Question::snapshot((int)$q['id'], 'ai fix', $fixId);
            // A fix changes what a student sees: it is checked again (migration 062).
            if (Question::contentChanged($q, $row)) {
                $row += Question::changedBy();
            }
            Db::update('questions', $row, 'id = ?', [(int)$q['id']]);
            Db::update('ai_fixes', [
                'status' => $status,
                // The first revision taken for this fix, so Revert undoes
                // every part of it (the key and the figure too).
                'revision_id' => $fix['revision_id'] ?: $rev,
                'reviewed_by' => $staffId,
                'reviewed_at' => $staffId ? date('Y-m-d H:i:s') : null,
                'verified' => $status === 'auto_applied' ? 0 : 1,
                // Its own change: the key and figure parts stay usable after.
                'question_updated_at' => Db::value('SELECT updated_at FROM questions WHERE id = ?', [(int)$q['id']]),
            ] + ($status === 'edited' ? ['fixed' => json_encode($fields, JSON_UNESCAPED_UNICODE)] : []), 'id = ?', [$fixId]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        Ai::forgetQuestion((int)$q['id']);
    }

    public static function reject(int $fixId, int $staffId): void
    {
        // A fix whose key or figure was already used is done, not rejected.
        Db::run("UPDATE ai_fixes SET status = IF(COALESCE(parts_done, '') = '', 'rejected', 'accepted'), reviewed_by = ?, reviewed_at = NOW()
                  WHERE id = ? AND status = 'pending'", [$staffId, $fixId]);
        self::dropUnusedFigure($fixId);
    }

    public static function verify(int $fixId, int $staffId): void
    {
        Db::run("UPDATE ai_fixes SET verified = 1, reviewed_by = ?, reviewed_at = NOW() WHERE id = ? AND status = 'auto_applied'", [$staffId, $fixId]);
    }

    /** Undo an applied fix, every part of it, by restoring the revision taken just before the first. */
    public static function revert(int $fixId, int $staffId): void
    {
        $fix = Db::one('SELECT * FROM ai_fixes WHERE id = ?', [$fixId]);
        if (!$fix || !in_array($fix['status'], ['accepted', 'edited', 'auto_applied', 'pending'], true) || !$fix['revision_id']) {
            throw new RuntimeException('Only an applied fix can be reverted.');
        }
        Question::restoreRevision((int)$fix['revision_id']);
        Db::update('ai_fixes', ['status' => 'reverted', 'reviewed_by' => $staffId, 'reviewed_at' => date('Y-m-d H:i:s')], 'id = ?', [$fixId]);
    }

    // ---- the parts a person uses one at a time: the key and the figure ------------
    //
    // Each writes only when a person presses its button on one question,
    // never in a bulk accept and never on its own. Each keeps a revision
    // first. Using one keeps the rest of the fix usable: the fix takes the
    // question's new version, and a figure added or removed is added to or
    // removed from the fix's waiting texts too.

    /** @return string[] the parts used so far: key, figure, old_figure */
    public static function partsDone(array $fix): array
    {
        return array_values(array_filter(explode(',', (string)($fix['parts_done'] ?? ''))));
    }

    /**
     * The parts still open. 'old_figure' is only a suggestion, so a fix
     * whose other parts are done is finished without it.
     *
     * @return string[]
     */
    public static function openParts(array $fix): array
    {
        $done = self::partsDone($fix);
        $open = [];
        if (isset($fix['answer_agrees']) && (string)$fix['answer_agrees'] === '0' && (string)$fix['ai_answer'] !== '' && !in_array('key', $done, true)) {
            $open[] = 'key';
        }
        if (!empty($fix['figure_problem']) && !in_array('figure', $done, true)) {
            $open[] = 'figure';
        }
        if (($fix['figure_problem'] ?? '') === 'wrong' && !empty($fix['figure_old']) && !in_array('old_figure', $done, true)) {
            $open[] = 'old_figure';
        }
        return $open;
    }

    /**
     * Make the AI's answer the question's key.
     *
     * @throws RuntimeException with a message safe to show
     */
    public static function applyKey(int $fixId, int $staffId): void
    {
        [$fix, $q] = self::forPart($fixId);
        if (!in_array('key', self::openParts($fix), true)) {
            throw new RuntimeException('There is no answer of the AI\'s to use here.');
        }
        $ans = (string)$fix['ai_answer'];
        if ($q['question_type'] === 'numerical') {
            if (!is_numeric($ans)) {
                throw new RuntimeException('The AI\'s answer is not a number.');
            }
            $row = ['numerical_answer' => (float)$ans];
        } else {
            $opts = parse_options($ans);
            foreach ($opts as $o) {
                $has = trim((string)($q["option$o"] ?? '')) !== '' || !empty($q["option{$o}_image"]) || (!empty($q['options_in_figure']) && $o <= 4);
                if (!$has) {
                    throw new RuntimeException('The AI\'s answer names option ' . option_letter($o) . ', which the question does not have.');
                }
            }
            if (!$opts || ($q['question_type'] === 'single' && count($opts) !== 1)) {
                throw new RuntimeException('A single-correct question needs exactly one answer; the AI gave ' . self::answerWords($q, $ans) . '. Change the key in the editor if it is wrong.');
            }
            $row = ['correct_options' => implode(',', $opts)];
        }
        self::partWrite($fix, $q, $row, $staffId, 'key');
    }

    /**
     * Draw a new figure for a fix that says one is missing or wrong, and
     * keep it with the fix. Only on a person's press: each drawing is a
     * model call. Nothing in the question changes until "Use new figure".
     *
     * @return string the stored path of the drawing
     * @throws RuntimeException with a message safe to show
     */
    public static function drawFigure(int $fixId): string
    {
        [$fix, $q] = self::forPart($fixId);
        if (!in_array('figure', self::openParts($fix), true)) {
            throw new RuntimeException('This fix does not need a new figure.');
        }
        if (self::usedToday() >= self::dailyLimit()) {
            throw new RuntimeException('Today\'s limit of AI checks is reached. It resets at midnight.');
        }
        $row = $q + ['chapter_name' => (string)Db::value('SELECT name FROM chapters WHERE id = ?', [(int)$q['chapter_id']])];
        $fields = [];
        foreach (['question', 'solution', 'option1', 'option2', 'option3', 'option4'] as $k) {
            $fields[$k] = (string)($q[$k] ?? '');
        }
        if (!empty($q['passage_id'])) {
            $fields['passage'] = (string)Db::value('SELECT content FROM passages WHERE id = ?', [(int)$q['passage_id']]);
        }
        $old = '';
        $oldPath = $fix['figure_old'] ? self::localPath((string)$fix['figure_old']) : null;
        if ($oldPath !== null && str_ends_with(strtolower($oldPath), '.svg') && filesize($oldPath) <= 8000) {
            $old = (string)file_get_contents($oldPath);
        }
        $hint = trim(($fix['figure_problem'] === 'missing' ? 'The figure is missing. ' : 'The current figure is wrong. ') . (string)$fix['figure_detail']);
        $svg = AiGenerator::drawFor($row, $fields, (string)($fix['figure_for'] ?: 'question'), $old, $hint, 'aifix');
        AiClient::countItems('aifix-items', 1);

        $dir = UPLOAD_DIR . '/questions';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot write to the uploads folder.');
        }
        $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.svg';
        if (file_put_contents("$dir/$name", $svg) === false) {
            throw new RuntimeException('Saving the figure failed.');
        }
        self::dropUnusedFigure($fixId);
        Db::update('ai_fixes', ['figure_new' => 'uploads/questions/' . $name], 'id = ?', [$fixId]);
        return 'uploads/questions/' . $name;
    }

    /**
     * Put the drawn figure into the question: on the line after the
     * figure it replaces, else at the end of the question or solution.
     * The old figure stays; removing it is its own button.
     *
     * @throws RuntimeException with a message safe to show
     */
    public static function useFigure(int $fixId, int $staffId): void
    {
        [$fix, $q] = self::forPart($fixId);
        if (!in_array('figure', self::openParts($fix), true) || empty($fix['figure_new']) || self::localPath((string)$fix['figure_new']) === null) {
            throw new RuntimeException('Draw the new figure first.');
        }
        $field = $fix['figure_for'] === 'solution' ? 'solution' : 'question';
        $marker = '[[img:' . $fix['figure_new'] . ']]';
        $old = (string)($fix['figure_old'] ?? '');
        $place = static function (string $text) use ($marker, $old): string {
            if ($old !== '') {
                $re = '/\[\[img:' . preg_quote($old, '/') . '(?:\|w=\d{1,3})?\]\]/';
                if (preg_match($re, $text, $m, PREG_OFFSET_CAPTURE)) {
                    $at = $m[0][1] + strlen($m[0][0]);
                    return substr($text, 0, $at) . "\n" . $marker . substr($text, $at);
                }
            }
            $text = rtrim($text);
            return $text === '' ? $marker : $text . "\n" . $marker;
        };
        self::partWrite($fix, $q, [$field => $place((string)$q[$field])], $staffId, 'figure', $field, $place);
    }

    /**
     * Take the figure the AI said is wrong out of the question, when a
     * person asks. The file stays, for the revisions that show it.
     *
     * @throws RuntimeException with a message safe to show
     */
    public static function removeOldFigure(int $fixId, int $staffId): void
    {
        [$fix, $q] = self::forPart($fixId);
        $old = (string)($fix['figure_old'] ?? '');
        if (!in_array('old_figure', self::openParts($fix), true) || $old === '') {
            throw new RuntimeException('There is no figure to remove here.');
        }
        $re = '/\R?[ \t]*\[\[img:' . preg_quote($old, '/') . '(?:\|w=\d{1,3})?\]\][ \t]*/';
        $cut = static fn(string $text): string => trim((string)preg_replace($re, '', $text, 1));
        foreach (array_unique([$fix['figure_for'] === 'solution' ? 'solution' : 'question', 'question', 'solution']) as $field) {
            if (preg_match($re, (string)$q[$field])) {
                self::partWrite($fix, $q, [$field => $cut((string)$q[$field])], $staffId, 'old_figure', $field, $cut);
                return;
            }
        }
        foreach (['image', 'solution_image'] as $col) {
            if ((string)($q[$col] ?? '') === $old) {
                self::partWrite($fix, $q, [$col => null], $staffId, 'old_figure');
                return;
            }
        }
        throw new RuntimeException('That figure is no longer in the question.');
    }

    /**
     * The fix and its question, for one of the parts: open, and the
     * question as the fix knows it.
     *
     * @return array{0:array,1:array}
     */
    private static function forPart(int $fixId): array
    {
        $fix = Db::one('SELECT * FROM ai_fixes WHERE id = ?', [$fixId]);
        if (!$fix || !in_array($fix['status'], ['pending', 'accepted', 'edited', 'auto_applied'], true)) {
            throw new RuntimeException('That fix is closed.');
        }
        $q = Question::find((int)$fix['question_id']);
        if (!$q) {
            throw new RuntimeException('The question no longer exists.');
        }
        if ($q['updated_at'] !== $fix['question_updated_at']) {
            if ($fix['status'] === 'pending') {
                Db::update('ai_fixes', ['status' => 'stale'], 'id = ?', [$fixId]);
            }
            throw new RuntimeException('The question was changed after the AI read it, so this part is out of date. Run the check again.');
        }
        return [$fix, $q];
    }

    /**
     * Write one part into the question, with a revision first, and keep
     * the fix in step: its version, its parts, and (while it waits) its
     * texts for the field the part changed.
     */
    private static function partWrite(array $fix, array $q, array $row, int $staffId, string $part, ?string $field = null, ?callable $edit = null): void
    {
        if (isset($row['question'])) {
            $row['fingerprint'] = question_fingerprint($row['question']);
            $row['skeleton_fingerprint'] = QuestionMatch::skeletonFingerprint($row['question']);
        }
        $fixId = (int)$fix['id'];
        Db::begin();
        try {
            $rev = Question::snapshot((int)$q['id'], 'ai fix', $fixId);
            // A fix changes what a student sees: it is checked again (migration 062).
            if (Question::contentChanged($q, $row)) {
                $row += Question::changedBy();
            }
            Db::update('questions', $row, 'id = ?', [(int)$q['id']]);
            $upd = [
                'parts_done' => implode(',', array_unique(array_merge(self::partsDone($fix), [$part]))),
                'revision_id' => $fix['revision_id'] ?: $rev,
                'reviewed_by' => $staffId,
                'reviewed_at' => date('Y-m-d H:i:s'),
                'question_updated_at' => Db::value('SELECT updated_at FROM questions WHERE id = ?', [(int)$q['id']]),
            ];
            if ($fix['status'] === 'pending') {
                if ($field !== null && $edit !== null) {
                    foreach (['fixed', 'proposal'] as $col) {
                        $j = json_decode((string)$fix[$col], true);
                        if (is_array($j) && is_string($j[$field] ?? null)) {
                            $j[$field] = $edit($j[$field]);
                            $upd[$col] = json_encode($j, JSON_UNESCAPED_UNICODE);
                        }
                    }
                }
                $orig = json_decode((string)$fix['original'], true) ?: [];
                foreach ($row as $k => $v) {
                    if (array_key_exists($k, $orig)) $orig[$k] = (string)$v;
                }
                $upd['original'] = json_encode($orig, JSON_UNESCAPED_UNICODE);
                // Nothing else waiting: the fix is done.
                $after = array_merge($fix, $upd);
                if (empty($fix['fixed']) && empty($fix['proposal']) && !array_diff(self::openParts($after), ['old_figure'])) {
                    $upd['status'] = 'accepted';
                    $upd['verified'] = 1;
                }
            }
            Db::update('ai_fixes', $upd, 'id = ?', [$fixId]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        Ai::forgetQuestion((int)$q['id']);
    }

    /** Delete a drawn figure no question uses (redrawn, or the fix rejected). */
    private static function dropUnusedFigure(int $fixId): void
    {
        $fix = Db::one('SELECT figure_new, parts_done FROM ai_fixes WHERE id = ?', [$fixId]);
        $path = (string)($fix['figure_new'] ?? '');
        if ($path === '' || in_array('figure', self::partsDone($fix), true)
            || !preg_match('#^uploads/questions/\d{8}_[0-9a-f]{16}\.svg$#', $path)) {
            return;
        }
        @unlink(APP_ROOT . '/' . $path);
        Db::update('ai_fixes', ['figure_new' => null], 'id = ?', [$fixId]);
    }

    /** Pending fixes whose question has been edited since are out of date. */
    public static function markStale(): void
    {
        Db::run("UPDATE ai_fixes f JOIN questions q ON q.id = f.question_id
                    SET f.status = 'stale'
                  WHERE f.status = 'pending' AND f.question_updated_at <> q.updated_at");
    }

    // ---- runs ---------------------------------------------------------------------
    //
    // Four kinds:
    //   smart        the quick check reads SCREEN_BATCH questions in one
    //                call; only those it doubts, or the free checks flag,
    //                get the full look (one call each)
    //   errors_only  the full look, for questions the free checks flag
    //   full         the full look, for every question
    //   selected     the full look, for questions ticked in the Questions
    //                list, with the teacher's note, checked again even if
    //                checked before
    // The browser steps a run: one model call per request.

    /**
     * Questions a run should look at: in these chapters (or all), not
     * already checked in their current form, and in "errors only" mode
     * only those the free checks or the KaTeX scan found something in. A
     * full check does not count the quick check as checked.
     *
     * @return int[]
     */
    public static function candidates(array $chapterIds, string $mode): array
    {
        $sql = 'SELECT q.* FROM questions q
                  LEFT JOIN ai_fixes f ON f.question_id = q.id AND f.question_updated_at = q.updated_at'
                  . ($mode === 'full' ? " AND f.depth = 'full'" : '') . '
                 WHERE f.id IS NULL AND ' . Question::bankSql('q');
        $params = [];
        if ($chapterIds) {
            $sql .= ' AND q.chapter_id IN (' . implode(',', array_fill(0, count($chapterIds), '?')) . ')';
            $params = array_map('intval', $chapterIds);
        }
        $sql .= ' ORDER BY q.chapter_id, q.id';
        $katex = self::katexFailures();
        $out = [];
        foreach (Db::all($sql, $params) as $q) {
            if ($mode !== 'errors_only' || isset($katex[(int)$q['id']]) || self::localIssues($q)) {
                $out[] = (int)$q['id'];
            }
        }
        return $out;
    }

    /**
     * The questions ticked in a list that exist, at most SELECT_MAX.
     *
     * @return int[]
     */
    public static function selectable(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)));
        if (!$ids) {
            return [];
        }
        $rows = Db::all('SELECT id FROM questions WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY chapter_id, id', $ids);
        return array_map('intval', array_column($rows, 'id'));
    }

    /** Roughly what checking $n questions costs in US dollars, for the page's estimate. */
    public static function estimate(int $n, string $mode): float
    {
        [$p] = self::model();
        $full = AiGenerator::cost($p, ...self::EST_FULL);
        if ($mode !== 'smart') {
            return $n * $full;
        }
        $calls = (int)ceil($n / self::SCREEN_BATCH);
        return $n * AiGenerator::cost($p, ...self::EST_SCREEN) + $calls * AiGenerator::cost($p, self::EST_SCREEN_CALL, 0)
            + $n * self::EST_DEEP_SHARE * $full;
    }

    /**
     * @param int[] $questionIds for a 'selected' run
     * @throws RuntimeException with a message safe to show
     */
    public static function startRun(array $chapterIds, string $mode, int $staffId, array $questionIds = [], string $note = ''): int
    {
        [$p, $m] = self::model();
        if (Ai::apiKey($p) === null) {
            throw new RuntimeException('There is no API key for ' . Ai::PROVIDERS[$p]['label'] . '. The super admin adds it under AI helpers.');
        }
        if (self::usedToday() >= self::dailyLimit()) {
            throw new RuntimeException('Today\'s limit of ' . self::dailyLimit() . ' AI checks is reached. Start a new check tomorrow, or ask the super admin to raise the limit under AI helpers. Checks already started still finish.');
        }
        $mode = in_array($mode, self::MODES, true) ? $mode : 'smart';
        if ($mode === 'selected') {
            $ids = self::selectable($questionIds);
            if (!$ids) {
                throw new RuntimeException('Tick at least one question.');
            }
            if (count($ids) > self::SELECT_MAX) {
                throw new RuntimeException('At most ' . self::SELECT_MAX . ' questions can be sent at once; ' . count($ids) . ' are ticked.');
            }
            $chapterIds = [];
        } else {
            $ids = self::candidates($chapterIds, $mode);
        }
        $runId = Db::insert('ai_fix_runs', [
            'mode' => $mode,
            'chapter_ids' => $chapterIds ? mb_substr(implode(',', array_map('intval', $chapterIds)), 0, 500) : null,
            'question_ids' => $mode === 'selected' ? implode(',', $ids) : null,
            'note' => $mode === 'selected' && trim($note) !== '' ? mb_substr(trim(preg_replace('/\s+/u', ' ', $note)), 0, 500) : null,
            'total' => count($ids), 'provider' => $p, 'model' => mb_substr($m, 0, 60), 'created_by' => $staffId,
        ]);
        $_SESSION['aifix_queue'][$runId] = $ids;
        $_SESSION['aifix_deep'][$runId] = [];
        return $runId;
    }

    /** The questions a run still has to check, worked out again (a run resumed from another session). */
    private static function queueFor(array $run): array
    {
        if ($run['mode'] === 'selected') {
            $done = array_map('intval', array_column(Db::all('SELECT question_id FROM ai_fixes WHERE run_id = ?', [(int)$run['id']]), 'question_id'));
            return array_values(array_diff(array_map('intval', array_filter(explode(',', (string)$run['question_ids']))), $done));
        }
        return self::candidates(array_filter(array_map('intval', explode(',', (string)$run['chapter_ids']))), (string)$run['mode']);
    }

    /** Has this version of the question been checked (fully, when $fullOnly)? */
    private static function checked(int $qid, string $updatedAt, bool $fullOnly): bool
    {
        return (bool)Db::value('SELECT 1 FROM ai_fixes WHERE question_id = ? AND question_updated_at = ?' . ($fullOnly ? " AND depth = 'full'" : '') . ' LIMIT 1',
            [$qid, $updatedAt]);
    }

    /** The free checks' findings for a question, with the KaTeX scan's. */
    private static function localWithKatex(array $q): array
    {
        $local = self::localIssues($q);
        foreach ((self::katexFailures()[(int)$q['id']] ?? []) as $field => $msg) {
            $local[] = ['field' => (string)$field, 'type' => 'latex', 'detail' => 'KaTeX cannot draw this: ' . mb_substr((string)$msg, 0, 200)];
        }
        // The strongest students answer against the key: worth a full look.
        if (($doubt = ItemStats::doubts()[(int)$q['id']] ?? null) !== null) {
            $local[] = ['field' => 'question', 'type' => 'answer_suspect', 'detail' => $doubt];
        }
        return $local;
    }

    /**
     * Whether the free checks already found something worth a full look.
     * A missing solution alone is not: it is recorded as it is, and the
     * quick check still reads the rest.
     */
    private static function needsFullLook(array $local): bool
    {
        foreach ($local as $l) {
            if (!($l['field'] === 'solution' && $l['type'] === 'incomplete')) {
                return true;
            }
        }
        return false;
    }

    /**
     * One step: one model call (a quick check of several questions, or a
     * full look at one) within the time budget.
     *
     * @return array progress, with 'verify' => fixes the browser should
     *         render with KaTeX before they are auto-applied
     */
    public static function step(int $runId): array
    {
        $run = Db::one('SELECT * FROM ai_fix_runs WHERE id = ?', [$runId]);
        if (!$run) {
            return ['ok' => false, 'error' => 'That run no longer exists.'];
        }
        if ($run['status'] !== 'running') {
            return self::progress($run);
        }
        if ((int)Db::value('SELECT GET_LOCK(?, 0)', ['aifix_run_' . $runId]) !== 1) {
            return self::progress($run) + ['busy' => true];
        }
        try {
            // A run resumed from another session finds its queue again.
            if (!isset($_SESSION['aifix_queue'][$runId])) {
                $_SESSION['aifix_queue'][$runId] = self::queueFor($run);
                $_SESSION['aifix_deep'][$runId] = [];
            }
            $queue = &$_SESSION['aifix_queue'][$runId];
            $deep = &$_SESSION['aifix_deep'][$runId];
            $deep ??= [];
            $log = [];
            $verify = [];
            $message = null;
            // No daily limit in here: it is checked when a run starts. A run the
            // person confirmed (count and cost shown) checks every question it
            // took on, so a chapter of 1,096 is not left stopped at 1,000.
            $called = false;
            if ($run['mode'] === 'smart' && !$deep) {
                $message = self::screenStep($run, $queue, $deep, $log, $called);
            }
            // One model call per request: a quick check that called the model leaves the full look to the next.
            if ($message === null && !$called && ($deep || ($run['mode'] !== 'smart' && $queue))) {
                $message = self::fullStep($run, $queue, $deep, $log, $verify);
            }
            if (!$queue && !$deep) {
                Db::run("UPDATE ai_fix_runs SET status = 'done', finished_at = NOW() WHERE id = ?", [$runId]);
                unset($_SESSION['aifix_hint'][$runId]);
            }
            $run = Db::one('SELECT * FROM ai_fix_runs WHERE id = ?', [$runId]);
            $next = $deep[0] ?? ($queue[0] ?? null);
            return self::progress($run) + ['verify' => $verify, 'log' => $log, 'next' => $next ? self::describeQuestion((int)$next) : null,
                    'next_kind' => $next === null ? null : (($deep || $run['mode'] !== 'smart') ? 'full' : 'quick')]
                + ($message ? ['message' => $message] : []);
        } finally {
            Db::value('SELECT RELEASE_LOCK(?)', ['aifix_run_' . $runId]);
        }
    }

    /**
     * The quick check: the next questions of one chapter in one call. Those
     * it finds nothing in are recorded as checked; the rest, and those the
     * free checks flag, wait for a full look.
     *
     * @return ?string a message when the provider failed and the step should stop
     */
    private static function screenStep(array $run, array &$queue, array &$deep, array &$log, bool &$called): ?string
    {
        $runId = (int)$run['id'];
        $batch = [];
        $locals = [];
        $chapter = null;
        while ($queue && count($batch) < self::SCREEN_BATCH) {
            $qid = (int)$queue[0];
            $q = Question::find($qid);
            if (!$q || self::checked($qid, $q['updated_at'], false)) {
                array_shift($queue);
                Db::run('UPDATE ai_fix_runs SET processed = processed + 1 WHERE id = ?', [$runId]);
                $log[] = (self::describeQuestion($qid) ?? ['id' => $qid, 'chapter' => '', 'text' => '']) + ['result' => 'skipped: already checked as it stands', 'kind' => 'skip'];
                continue;
            }
            // One subject per call, so the prompt names the right one.
            if ($chapter !== null && (int)$q['chapter_id'] !== $chapter) {
                break;
            }
            $chapter = (int)$q['chapter_id'];
            array_shift($queue);
            $local = self::localWithKatex($q);
            if (self::needsFullLook($local)) {
                $deep[] = $qid;
                continue;
            }
            $batch[] = $q;
            $locals[$qid] = $local;
        }
        if (!$batch) {
            return null;
        }
        $called = true;
        $r = self::screen($batch, 'aifix');
        Db::run('UPDATE ai_fix_runs SET input_tokens = input_tokens + ?, output_tokens = output_tokens + ?, screen_calls = screen_calls + 1 WHERE id = ?',
            [$r['in'], $r['out'], $runId]);
        if (!$r['ok']) {
            if (!empty($r['unreadable']) || !empty($r['timeout'])) {
                // This batch could not be read: each gets the full look.
                foreach ($batch as $q) {
                    $deep[] = (int)$q['id'];
                }
                return null;
            }
            foreach (array_reverse($batch) as $q) {
                array_unshift($queue, (int)$q['id']);
            }
            return 'The AI did not answer (' . $r['error'] . '). Press Continue to try again.';
        }
        foreach ($batch as $q) {
            $qid = (int)$q['id'];
            if (isset($r['clean'][$qid])) {
                self::record($q, ['issues' => $locals[$qid], 'fixed' => [], 'proposal' => null, 'figure' => null, 'ai_answer' => $r['clean'][$qid],
                    'agrees' => true, 'confidence' => null, 'guard_notes' => []], $runId, 'screen');
                Db::run('UPDATE ai_fix_runs SET processed = processed + 1, screened = screened + 1 WHERE id = ?', [$runId]);
                $log[] = self::describeQuestion($qid) + ['result' => 'quick check: looks right', 'kind' => 'clean', 'model' => $r['model'] ?? null];
            } else {
                $d = $r['doubt'][$qid];
                $deep[] = $qid;
                $_SESSION['aifix_hint'][$runId][$qid] = trim(($d['problems'] ? implode(', ', $d['problems']) . '. ' : '') . $d['note']);
                Db::run('UPDATE ai_fix_runs SET screened = screened + 1 WHERE id = ?', [$runId]);
                $log[] = self::describeQuestion($qid) + ['result' => 'quick check: doubtful' . ($d['problems'] ? ' (' . implode(', ', $d['problems']) . ')' : '') . ', a full look follows',
                    'kind' => 'flag', 'model' => $r['model'] ?? null];
            }
        }
        return null;
    }

    /**
     * The full look at one question.
     *
     * @return ?string a message when the provider failed and the step should stop
     */
    private static function fullStep(array $run, array &$queue, array &$deep, array &$log, array &$verify): ?string
    {
        $runId = (int)$run['id'];
        $started = time();
        $done = 0;
        while (($deep || ($run['mode'] !== 'smart' && $queue)) && $done < self::STEP_MAX && time() - $started < self::STEP_SECONDS) {
            $fromDeep = (bool)$deep;
            $qid = (int)($fromDeep ? array_shift($deep) : array_shift($queue));
            $q = Question::find($qid);
            // A ticked question is checked again even if checked before: a teacher doubts it.
            if (!$q || ($run['mode'] !== 'selected' && !$fromDeep && self::checked($qid, $q['updated_at'], $run['mode'] === 'full'))) {
                Db::run('UPDATE ai_fix_runs SET processed = processed + 1 WHERE id = ?', [$runId]);
                $log[] = (self::describeQuestion($qid) ?? ['id' => $qid, 'chapter' => '', 'text' => '']) + ['result' => 'skipped: already checked as it stands', 'kind' => 'skip'];
                continue;
            }
            $note = $run['mode'] === 'selected' ? (string)$run['note'] : '';
            $r = self::analyse($q, self::localWithKatex($q), 'aifix', $note, (string)($_SESSION['aifix_hint'][$runId][$qid] ?? ''));
            Db::run('UPDATE ai_fix_runs SET input_tokens = input_tokens + ?, output_tokens = output_tokens + ? WHERE id = ?', [$r['in'], $r['out'], $runId]);
            $timeouts = &$_SESSION['aifix_timeouts'][$runId];
            $timeouts = !empty($r['timeout']) ? (int)$timeouts + 1 : 0;
            if (!$r['ok'] && (!empty($r['unreadable']) || ($timeouts > 0 && $timeouts < self::TIMEOUTS_IN_A_ROW))) {
                // Retrying the same question would likely fail the same
                // way and hold the whole run up. Not recorded, so the
                // next run offers it again.
                Db::run('UPDATE ai_fix_runs SET processed = processed + 1 WHERE id = ?', [$runId]);
                $done++;
                $log[] = self::describeQuestion($qid) + ['result' => 'skipped: ' . rtrim(lcfirst($r['error']), '.'), 'kind' => 'error', 'model' => $r['model'] ?? null];
                continue;
            }
            if (!$r['ok']) {
                // The provider is failing; put it back and stop for now.
                if ($fromDeep) {
                    array_unshift($deep, $qid);
                } else {
                    array_unshift($queue, $qid);
                }
                $timeouts = 0;
                $log[] = self::describeQuestion($qid) + ['result' => 'the AI did not answer', 'kind' => 'error'];
                return 'The AI did not answer (' . $r['error'] . '). Press Continue to try again.';
            }
            if ($note !== '') {
                // Kept with the fix, so whoever reviews it sees what was asked.
                array_unshift($r['issues'], ['field' => 'question', 'type' => 'staff', 'detail' => 'Teacher\'s note: ' . $note]);
            }
            $fixId = self::record($q, $r, $runId);
            unset($_SESSION['aifix_hint'][$runId][$qid]);
            Db::run('UPDATE ai_fix_runs SET processed = processed + 1, with_fixes = with_fixes + ? WHERE id = ?',
                [($r['fixed'] || $r['proposal'] || $r['figure'] || $r['agrees'] === false) ? 1 : 0, $runId]);
            $done++;
            $log[] = self::describeQuestion($qid) + self::summary($r) + ['fix' => $fixId, 'model' => $r['model'] ?? null];
            if (self::autoApplySafe()) {
                $fix = Db::one('SELECT * FROM ai_fixes WHERE id = ?', [$fixId]);
                if (self::autoApplicable($fix)) {
                    $verify[] = ['id' => $fixId, 'fields' => json_decode((string)$fix['fixed'], true)];
                }
            }
        }
        return null;
    }

    private const SCREEN_SYSTEM = <<<'TXT'
You check {subject} multiple-choice questions for {exam}, several at a time, to decide which ones need a closer look. You do not correct anything.

For each question, solve it yourself, then check: is the answer key right; is the solution's working and result right; are the options sound (the right answer among them, one right answer for a single-correct question, no repeats); is every figure the text needs there, and does each figure match the text; is the text free of broken LaTeX, grammar and formatting mistakes.

Each question starts with its id. A picture is shown as "[Figure n]": a picture is attached as an image, and a drawing made in SVG is given as its source.

Reply with JSON only, one entry per question, in exactly this shape:
{"results":[{"id":12,"ok":true,"answer":[2]},{"id":13,"ok":false,"answer":[1],"problems":["solution"],"note":"the solution uses g = 9.8 but the options need g = 10"}]}
"answer" is your own answer: the option numbers (1-based), or the one number for a numerical question.
"ok" is true only when nothing at all is wrong; then leave out "problems" and "note".
"problems" lists any of: latex, grammar, format, incomplete, ambiguous, solution, option, answer, figure. Keep "note" under 25 words.
TXT;

    private const SCREEN_PROBLEMS = ['latex', 'grammar', 'format', 'incomplete', 'ambiguous', 'solution', 'option', 'answer', 'figure'];

    /**
     * The quick check: several questions of one chapter in one call, each
     * only "fine" or "look closer". It never corrects anything, so its
     * answer is short; a question passes only when the model found
     * nothing and its own answer is the key.
     *
     * @param array[] $qs stored questions
     * @return array{ok:bool,error:?string,clean:array<int,?string>,doubt:array<int,array>,in:int,out:int}
     */
    public static function screen(array $qs, string $who): array
    {
        [$provider, $model] = self::model();
        $types = ['single' => 'single correct', 'multiple' => 'one or more correct', 'numerical' => 'numerical answer', 'passage' => 'passage based'];
        $n = 0;
        $images = [];
        $user = '';
        foreach ($qs as $q) {
            $figMap = [];
            [$fieldText, $figText] = self::promptFields($q, $n, $images, $figMap, self::SVG_CAP_SCREEN);
            $user .= '=== QUESTION id=' . (int)$q['id'] . " ===\nType: " . ($types[$q['question_type']] ?? $q['question_type']) . "\n"
                . $fieldText . 'ANSWER KEY: ' . self::keyText($q) . "\n"
                . (!empty($q['options_in_figure']) ? "The four choices are drawn inside the question's figure; options 1 to 4 mean (a) to (d) there.\n" : '')
                . $figText . "\n";
        }
        $res = AiClient::call($provider, $model, Ai::fill(self::SCREEN_SYSTEM, ...Ai::context($qs[0])), $user, [
            'json' => true, 'images' => $images, 'max_tokens' => 3000, 'timeout' => self::CALL_SECONDS, 'switch_on_timeout' => true,
            'who' => $who . ':' . $provider,
        ]);
        AiClient::countItems('aifix-items', count($qs));
        if (!$res['ok'] || !is_array($res['json'])) {
            return ['ok' => false, 'error' => $res['error'] ?? 'No answer.', 'unreadable' => ($res['status'] ?? 0) === 200, 'timeout' => !empty($res['timeout']),
                    'clean' => [], 'doubt' => [], 'in' => $res['input_tokens'], 'out' => $res['output_tokens']];
        }
        $by = [];
        foreach ((array)($res['json']['results'] ?? []) as $r) {
            if (is_array($r) && is_numeric($r['id'] ?? null)) {
                $by[(int)$r['id']] = $r;
            }
        }
        $clean = [];
        $doubt = [];
        foreach ($qs as $q) {
            $qid = (int)$q['id'];
            $r = $by[$qid] ?? null;
            if ($r === null) {
                $doubt[$qid] = ['problems' => [], 'note' => 'The quick check said nothing about it.'];
                continue;
            }
            [$ans, $agrees] = self::answerAgainstKey($q, (array)($r['answer'] ?? []));
            $problems = array_values(array_intersect(array_map('strval', (array)($r['problems'] ?? [])), self::SCREEN_PROBLEMS));
            if (!empty($r['ok']) && $agrees === true && !$problems) {
                $clean[$qid] = $ans;
                continue;
            }
            if ($agrees === false && !in_array('answer', $problems, true)) {
                $problems[] = 'answer';
            }
            $note = mb_substr(trim((string)($r['note'] ?? '')), 0, 300);
            if ($agrees === false) {
                $note = trim($note . ' Its answer was ' . self::answerWords($q, $ans) . '; the key says ' . self::answerWords($q, self::keyText($q)) . '.');
            }
            $doubt[$qid] = ['problems' => $problems, 'note' => $note];
        }
        return ['ok' => true, 'error' => null, 'clean' => $clean, 'doubt' => $doubt, 'in' => $res['input_tokens'], 'out' => $res['output_tokens'],
                'model' => $res['model'] ?? $model];
    }

    /** The question a run is on, for the page's "now checking" line. */
    public static function describeQuestion(int $id): ?array
    {
        $q = Db::one('SELECT q.id, q.question, c.name AS chapter FROM questions q JOIN chapters c ON c.id = q.chapter_id WHERE q.id = ?', [$id]);
        if (!$q) {
            return null;
        }
        $t = trim(preg_replace('/\s+/u', ' ', RichText::plain((string)$q['question'])));
        return ['id' => (int)$q['id'], 'chapter' => (string)$q['chapter'], 'text' => mb_strlen($t) > 110 ? mb_substr($t, 0, 107) . '…' : $t];
    }

    /** One line on what the AI found, for the page's live list. */
    private static function summary(array $r): array
    {
        $parts = [];
        if ($r['fixed']) $parts[] = count($r['fixed']) . ' fix' . (count($r['fixed']) === 1 ? '' : 'es');
        if ($r['proposal']) $parts[] = 'a proposal';
        if ($r['agrees'] === false) $parts[] = 'answer doubted';
        if (!empty($r['figure'])) $parts[] = $r['figure']['problem'] === 'missing' ? 'figure missing' : 'figure wrong';
        $flags = array_filter($r['issues'], static fn($i) => !in_array($i['type'], self::SAFE, true) && !in_array($i['type'], ['answer_suspect', 'figure', 'staff'], true));
        if ($flags) $parts[] = count($flags) . ' to look at';
        return ['result' => $parts ? implode(' · ', $parts) : 'nothing to fix', 'kind' => $parts ? ($r['agrees'] === false ? 'flag' : 'fix') : 'clean'];
    }

    public static function progress(array $run): array
    {
        return ['ok' => true, 'status' => $run['status'], 'mode' => $run['mode'], 'total' => (int)$run['total'], 'processed' => (int)$run['processed'],
                'with_fixes' => (int)$run['with_fixes'], 'screened' => (int)($run['screened'] ?? 0), 'screen_calls' => (int)($run['screen_calls'] ?? 0),
                'done' => $run['status'] !== 'running'];
    }

    /**
     * Auto-apply the fixes the browser drew without a KaTeX error. The
     * ones it could not draw stay pending, with the reason.
     *
     * @param int[] $ok
     * @param array<int,string> $failed fix id => KaTeX message
     */
    public static function autoApply(array $ok, array $failed): int
    {
        if (!self::autoApplySafe()) {
            return 0;
        }
        $n = 0;
        foreach ($ok as $id) {
            $fix = Db::one('SELECT * FROM ai_fixes WHERE id = ?', [(int)$id]);
            if ($fix && self::autoApplicable($fix)) {
                try {
                    self::apply((int)$id, null, 'auto_applied');
                    $n++;
                } catch (RuntimeException $e) {
                    // Stale or unreadable: it stays where a person sees it.
                }
            }
        }
        foreach ($failed as $id => $msg) {
            Db::run("UPDATE ai_fixes SET guard_notes = CONCAT(COALESCE(guard_notes, ''), ?) WHERE id = ? AND status = 'pending'",
                ["\nKaTeX could not draw the fixed text: " . mb_substr((string)$msg, 0, 200), (int)$id]);
        }
        return $n;
    }

    public static function cancel(int $runId): void
    {
        Db::run("UPDATE ai_fix_runs SET status = 'cancelled', finished_at = NOW() WHERE id = ? AND status = 'running'", [$runId]);
    }

    public static function resume(int $runId): void
    {
        Db::run("UPDATE ai_fix_runs SET status = 'running', finished_at = NULL WHERE id = ? AND status IN ('cancelled','failed')", [$runId]);
    }

    // ---- for "Has problem" --------------------------------------------------------

    public static function pendingQuestionIds(): array
    {
        return array_map('intval', array_column(Db::all(
            "SELECT DISTINCT question_id FROM ai_fixes WHERE status = 'pending' AND (fixed IS NOT NULL OR proposal IS NOT NULL)"
        ), 'question_id'));
    }

    public static function flaggedQuestionIds(): array
    {
        return array_map('intval', array_column(Db::all(
            "SELECT DISTINCT question_id FROM ai_fixes WHERE status = 'pending'
                AND (FIND_IN_SET('answer_suspect', fix_types) OR FIND_IN_SET('ambiguous', fix_types)
                     OR FIND_IN_SET('wrong', fix_types) OR figure_problem IS NOT NULL)"
        ), 'question_id'));
    }
}
