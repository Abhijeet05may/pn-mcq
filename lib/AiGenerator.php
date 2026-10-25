<?php

/**
 * The AI question generator and its reviewer.
 *
 * One model writes questions; a second, from a different provider by
 * default, solves each one without being told the answer and checks it.
 * Everything written lands in ai_gen_questions straight away and stays
 * there until a teacher approves it (or, when the super admin allows it,
 * until both models agree on a question with no figure).
 *
 * Rules kept here, not only in the pages:
 *   - only question text and numbers go to a provider, never anything
 *     about a student;
 *   - the reviewer never changes an answer key or a number: a "cosmetic"
 *     fix that moves a number, or rewords the question, is thrown away;
 *   - one request does one model call's worth of work, so a run of fifty
 *     never holds a request open for minutes on shared hosting.
 */

declare(strict_types=1);

final class AiGenerator
{
    public const LEVELS = ['easy', 'medium', 'hard'];
    public const TYPES  = ['single' => 'Single correct', 'multiple' => 'Multiple correct'];

    /** Questions asked for in one generator call. Small enough to finish well inside a request. */
    private const BATCH = 3;

    /** Issue types a reviewer may raise without that being a problem. */
    private const COSMETIC_ISSUES = ['latex', 'language'];

    public const ISSUE_LABELS = [
        'answer'     => 'Answer key may be wrong',
        'ambiguity'  => 'Ambiguous',
        'physics'    => 'Physics problem',
        'latex'      => 'LaTeX broken',
        'language'   => 'Wording',
        'figure'     => 'Figure missing or mismatch',
        'difficulty' => 'Level looks wrong',
        'other'      => 'Other',
    ];

    // ---- settings -------------------------------------------------------

    public static function enabled(): bool
    {
        return get_setting('aigen_enabled') === '1';
    }

    /** @return array{0:string,1:string} provider, model */
    public static function generatorModel(): array
    {
        $p = (string)(get_setting('aigen_provider') ?? 'claude');
        $p = isset(Ai::PROVIDERS[$p]) ? $p : 'claude';
        return [$p, (string)(get_setting('aigen_model') ?: 'claude-haiku-4-5')];
    }

    /** @return array{0:string,1:string} provider, model */
    public static function reviewerModel(): array
    {
        $p = (string)(get_setting('aireview_provider') ?? 'gemini');
        $p = isset(Ai::PROVIDERS[$p]) ? $p : 'gemini';
        return [$p, (string)(get_setting('aireview_model') ?: 'gemini-3.8-flash')];
    }

    private static function int(string $key, int $default, int $min, int $max): int
    {
        $v = get_setting($key);
        return max($min, min($max, $v === null || $v === '' ? $default : (int)$v));
    }

    public static function dailyLimit(): int      { return self::int('aigen_daily_limit', 200, 0, 100000); }
    public static function maxPerRun(): int       { return self::int('aigen_max_per_run', 50, 1, 500); }
    public static function auditDaily(): int      { return self::int('aigen_audit_daily', 15, 0, 500); }
    public static function simReject(): int       { return self::int('aigen_similarity_reject', 80, 1, 100); }
    public static function simWarn(): int         { return self::int('aigen_similarity_warn', 60, 1, 100); }
    public static function bankDailyLimit(): int  { return self::int('aibank_daily_limit', 2000, 0, 1000000); }
    public static function autoApprove(): bool    { return get_setting('aigen_auto_approve') === '1'; }
    public static function approvedActive(): bool { return get_setting('aigen_approved_active') === '1'; }

    /** USD per million tokens, as set on super/ai.php. */
    public static function price(string $provider, string $dir): float
    {
        return max(0.0, (float)(get_setting("aiprice_{$provider}_{$dir}") ?? 0));
    }

    public static function cost(string $provider, int $in, int $out): float
    {
        return ($in * self::price($provider, 'in') + $out * self::price($provider, 'out')) / 1_000_000;
    }

    public static function generatedToday(): int
    {
        return AiClient::itemsToday('aigen-items');
    }

    // ---- runs -------------------------------------------------------------

    /** @throws RuntimeException with a message safe to show */
    public static function startRun(int $chapterId, string $type, string $level, int $count, string $extra, bool $figures, int $staffId): int
    {
        if (!self::enabled()) {
            throw new RuntimeException('The question generator is switched off.');
        }
        $chapter = Db::one('SELECT id, name, category FROM chapters WHERE id = ?', [$chapterId]);
        if (!$chapter) {
            throw new RuntimeException('Pick a chapter.');
        }
        if (!isset(self::TYPES[$type]) || !in_array($level, self::LEVELS, true)) {
            throw new RuntimeException('Pick a type and a level.');
        }
        if ($count < 1 || $count > self::maxPerRun()) {
            throw new RuntimeException('Ask for between 1 and ' . self::maxPerRun() . ' questions.');
        }
        $left = self::dailyLimit() - self::generatedToday();
        if ($left <= 0) {
            throw new RuntimeException('Today\'s limit of ' . self::dailyLimit() . ' generated questions has been reached. It resets at midnight.');
        }
        [$gp, $gm] = self::generatorModel();
        [$rp, $rm] = self::reviewerModel();
        foreach ([$gp, $rp] as $p) {
            if (Ai::apiKey($p) === null) {
                throw new RuntimeException('There is no API key for ' . Ai::PROVIDERS[$p]['label'] . '. The super admin adds it under AI helpers.');
            }
        }
        $extra = trim(preg_replace('/\s+/u', ' ', $extra));

        return Db::insert('ai_generation_runs', [
            'chapter_id'        => $chapterId,
            'question_type'     => $type,
            'difficulty'        => $level,
            'requested_count'   => $count,
            'allow_figures'     => $figures ? 1 : 0,
            'extra_instruction' => $extra === '' ? null : mb_substr($extra, 0, 500),
            'gen_provider'      => $gp,
            'gen_model'         => mb_substr($gm, 0, 60),
            'review_provider'   => $rp,
            'review_model'      => mb_substr($rm, 0, 60),
            'created_by'        => $staffId ?: null,
        ]);
    }

    public static function run(int $runId): ?array
    {
        return Db::one(
            'SELECT r.*, c.name AS chapter_name, c.category
               FROM ai_generation_runs r JOIN chapters c ON c.id = r.chapter_id
              WHERE r.id = ?',
            [$runId]
        );
    }

    /** What the progress bar shows. */
    public static function progress(int $runId): array
    {
        $r = self::run($runId);
        if (!$r) {
            return ['ok' => false, 'error' => 'That run no longer exists.'];
        }
        $pending = (int)Db::value("SELECT COUNT(*) FROM ai_gen_questions WHERE run_id = ? AND review_status = 'pending'", [$runId]);
        return [
            'ok'         => true,
            'status'     => $r['status'],
            'requested'  => (int)$r['requested_count'],
            'saved'      => (int)$r['saved_count'],
            'duplicates' => (int)$r['duplicate_count'],
            'failed'     => (int)$r['failed_count'],
            'pending'    => $pending,
            'error'      => $r['error_message'],
            'done'       => $r['status'] !== 'running',
        ];
    }

    public static function cancel(int $runId): void
    {
        Db::run("UPDATE ai_generation_runs SET status = 'cancelled', finished_at = NOW() WHERE id = ? AND status = 'running'", [$runId]);
    }

    /** A cancelled or failed run picked up again from the runs list. */
    public static function resume(int $runId): void
    {
        Db::run("UPDATE ai_generation_runs SET status = 'running', finished_at = NULL, error_message = NULL
                  WHERE id = ? AND status IN ('cancelled','failed')", [$runId]);
    }

    /**
     * One step of a run: one review waiting from an earlier step, or, when
     * none is waiting and the run still needs questions, one generator
     * call. One thing per request, so the page can say what is happening
     * now; a second request asking would wait behind the session lock.
     *
     * @return array progress, 'log' (what this step did), 'next' (what the
     *         following step will do), plus 'message' when something went wrong
     */
    public static function step(int $runId): array
    {
        // Two open tabs on one run would both generate. The lock makes the
        // second one wait its turn instead.
        if ((int)Db::value('SELECT GET_LOCK(?, 0)', ['aigen_run_' . $runId]) !== 1) {
            return self::progress($runId) + ['busy' => true];
        }
        try {
            $out = self::stepOnce($runId);
            return $out + ['next' => self::nextAction($runId)];
        } finally {
            Db::value('SELECT RELEASE_LOCK(?)', ['aigen_run_' . $runId]);
        }
    }

    private static function stepOnce(int $runId): array
    {
        $run = self::run($runId);
        if (!$run || $run['status'] !== 'running') {
            return self::progress($runId) + ['log' => []];
        }

        $pending = Db::value("SELECT id FROM ai_gen_questions WHERE run_id = ? AND review_status = 'pending' ORDER BY id LIMIT 1", [$runId]);
        if ($pending) {
            self::review((int)$pending);
            $g = Db::one('SELECT review_status, review_agrees, status, review_model FROM ai_gen_questions WHERE id = ?', [(int)$pending]);
            $item = self::describeDraft((int)$pending) + [
                'result' => match ($g['review_status']) {
                    'pass'    => 'both models agree',
                    'fixed'   => 'both agree; formatting fixed',
                    'error'   => 'the reviewer did not answer',
                    default   => $g['review_agrees'] === 0 ? 'models disagree' : 'reviewer found a problem',
                } . ($g['status'] === 'approved' ? ' · auto-approved' : ''),
                'kind'   => in_array($g['review_status'], ['pass', 'fixed'], true) ? 'clean' : ($g['review_status'] === 'error' ? 'error' : 'flag'),
                'model'  => $g['review_model'],
            ];
            return self::progress($runId) + ['log' => [$item]];
        }

        $run = self::run($runId);
        $requested = (int)$run['requested_count'];
        $saved     = (int)$run['saved_count'];
        $attempted = $saved + (int)$run['duplicate_count'] + (int)$run['failed_count'];

        // Every missing question gets two more tries; after that the
        // chapter has probably run out of new ideas at this level.
        if ($saved >= $requested || $attempted >= $requested * 3) {
            Db::run("UPDATE ai_generation_runs SET status = 'done', finished_at = NOW() WHERE id = ?", [$runId]);
            return self::progress($runId) + ['log' => []];
        }
        $left = self::dailyLimit() - self::generatedToday();
        if ($left <= 0) {
            Db::run("UPDATE ai_generation_runs SET status = 'failed', finished_at = NOW(), error_message = ? WHERE id = ?",
                ['Today\'s limit of generated questions was reached. Resume the run tomorrow.', $runId]);
            return self::progress($runId) + ['log' => []];
        }

        $n = min(self::BATCH, $requested - $saved, $left);
        $error = self::generateBatch($run, $n);
        $after = self::run($runId);
        $item = [
            'title'  => 'New questions',
            'chapter'=> $run['chapter_name'],
            'result' => $error !== null ? 'the writer did not answer'
                : ((int)$after['saved_count'] - $saved) . ' written, ' . ((int)$after['duplicate_count'] - (int)$run['duplicate_count']) . ' duplicate, '
                  . ((int)$after['failed_count'] - (int)$run['failed_count']) . ' failed',
            'kind'   => $error !== null ? 'error' : 'fix',
        ];
        return self::progress($runId) + ['log' => [$item]] + ($error !== null ? ['message' => $error] : []);
    }

    /** A draft, for the page's "now" line and its list. */
    private static function describeDraft(int $id): array
    {
        $g = Db::one('SELECT g.id, g.question, c.name AS chapter FROM ai_gen_questions g JOIN chapters c ON c.id = g.chapter_id WHERE g.id = ?', [$id]);
        $t = trim(preg_replace('/\s+/u', ' ', RichText::plain((string)($g['question'] ?? ''))));
        return ['title' => 'Draft #' . $id, 'draft' => $id, 'chapter' => (string)($g['chapter'] ?? ''),
                'text' => mb_strlen($t) > 110 ? mb_substr($t, 0, 107) . '…' : $t];
    }

    /** What the next step will do: review a draft, or write more. Null when the run is over. */
    public static function nextAction(int $runId): ?array
    {
        $run = self::run($runId);
        if (!$run || $run['status'] !== 'running') {
            return null;
        }
        $pending = Db::value("SELECT id FROM ai_gen_questions WHERE run_id = ? AND review_status = 'pending' ORDER BY id LIMIT 1", [$runId]);
        if ($pending) {
            return ['verb' => 'Reviewing'] + self::describeDraft((int)$pending);
        }
        $n = min(self::BATCH, (int)$run['requested_count'] - (int)$run['saved_count']);
        return $n > 0 ? ['verb' => 'Writing', 'title' => '', 'chapter' => '',
            'text' => $n . ' new ' . $run['difficulty'] . ' question' . ($n === 1 ? '' : 's') . ' for ' . $run['chapter_name']] : null;
    }

    // ---- generating ----------------------------------------------------------

    private const GEN_SYSTEM = <<<'TXT'
You are an experienced Indian physics teacher who writes original multiple-choice questions for JEE Main and NEET.

Rules for every question:
- Exactly 4 options. For "single correct", exactly one option is right. For "multiple correct", two or three options are right, never all four.
- Distractors must be plausible: each should be the answer a student gets from a common mistake (wrong sign, missed factor of 2, wrong formula, unit slip).
- Write all mathematics in KaTeX-compatible LaTeX between single dollar signs, like $v = u + at$ or $\frac{1}{2}mv^2$. Never use \href, \url, \input, \def or any macro definition.
- SI units. Take $g = 10\,\text{m/s}^2$ unless the question says otherwise.
- Choose numbers so the answer comes out clean.
- The solution is step by step and must end at exactly the keyed answer.
- Never use "all of the above" or "none of the above". Never mention any book, coaching institute or exam year.
- Each question must be original. Do not copy the examples, and do not write a question that tests the same idea with the same setup as any listed question: changing only the numbers counts as the same question.

Levels:
- easy: one concept, a direct formula.
- medium: two steps or two concepts.
- hard: several concepts, not obvious, still solvable in about 3 minutes.

Figures: include one only when the question genuinely needs it. A figure is a self-contained SVG: a viewBox, black strokes (#000), white or no fill, font-family="sans-serif", text labels that match the numbers in the question exactly, no CSS, no style attribute, no scripts, no links, no images, under 4 KB. Otherwise question_svg is null. solution_svg is almost always null.

Reply with JSON only, in exactly this shape:
{"questions":[{"question":"...","options":["...","...","...","..."],"correct":[1],"solution":"...","question_svg":null,"solution_svg":null,"subtopic":"..."}]}
"correct" lists the 1-based numbers of the right options.
TXT;

    private static function genSchema(): array
    {
        $nullableString = ['anyOf' => [['type' => 'string'], ['type' => 'null']]];
        return [
            'type' => 'object',
            'properties' => [
                'questions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'question'     => ['type' => 'string'],
                            'options'      => ['type' => 'array', 'items' => ['type' => 'string']],
                            'correct'      => ['type' => 'array', 'items' => ['type' => 'integer']],
                            'solution'     => ['type' => 'string'],
                            'question_svg' => $nullableString,
                            'solution_svg' => $nullableString,
                            'subtopic'     => ['type' => 'string'],
                        ],
                        'required' => ['question', 'options', 'correct', 'solution', 'question_svg', 'solution_svg', 'subtopic'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['questions'],
            'additionalProperties' => false,
        ];
    }

    /** A question's text, short, for the "do not repeat" lists. */
    private static function stem(string $text): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', str_replace('$', '', $text)));
        return mb_strlen($t) > 160 ? mb_substr($t, 0, 157) . '...' : $t;
    }

    /**
     * The part of the prompt that is the same for every call of a run: the
     * chapter, three examples and the bank's existing questions. Chosen with
     * the run's id as the seed, so it is byte-for-byte the same each time
     * and Claude's prompt cache can serve it.
     */
    private static function chapterContext(array $run): string
    {
        $cid = (int)$run['chapter_id'];
        $seed = (int)$run['id'];
        $examples = Db::all(
            "SELECT question, option1, option2, option3, option4, correct_options FROM questions
              WHERE chapter_id = ? AND difficulty = ? AND question_type = ? AND options_in_figure = 0 AND image IS NULL
              ORDER BY RAND($seed) LIMIT 3",
            [$cid, $run['difficulty'], $run['question_type']]
        );
        if (count($examples) < 3) {
            $examples = array_merge($examples, Db::all(
                "SELECT question, option1, option2, option3, option4, correct_options FROM questions
                  WHERE chapter_id = ? AND question_type IN ('single','multiple') AND options_in_figure = 0 AND image IS NULL
                  ORDER BY RAND($seed) LIMIT " . (3 - count($examples)),
                [$cid]
            ));
        }
        $stems = Db::all("SELECT question FROM questions WHERE chapter_id = ? ORDER BY RAND($seed) LIMIT 150", [$cid]);

        $out = 'Exam: ' . $run['category'] . "\nChapter: " . $run['chapter_name'] . "\n\n";
        $out .= "Example questions from this chapter, for style only. Do not copy them:\n";
        foreach ($examples as $i => $e) {
            $out .= ($i + 1) . '. ' . trim((string)$e['question']) . "\n";
            for ($o = 1; $o <= 4; $o++) {
                $out .= '   (' . option_letter($o) . ') ' . trim((string)$e["option$o"]) . "\n";
            }
            $out .= '   Answer: ' . implode(', ', array_map('option_letter', parse_options((string)$e['correct_options']))) . "\n";
        }
        if ($stems) {
            $out .= "\nQuestions already in the bank for this chapter. Do not produce questions that test the same idea with the same setup; changing only the numbers counts as the same question:\n";
            foreach ($stems as $s) {
                $out .= '- ' . self::stem((string)$s['question']) . "\n";
            }
        }
        return $out;
    }

    /** @return string|null an error to show, when the call itself failed */
    private static function generateBatch(array $run, int $n): ?string
    {
        $runId = (int)$run['id'];
        $type  = $run['question_type'];
        $level = $run['difficulty'];

        // The AI's own recent drafts for this chapter change after every
        // step, so they go in the request rather than the cached part.
        $recent = Db::all('SELECT question FROM ai_gen_questions WHERE chapter_id = ? ORDER BY id DESC LIMIT 60', [(int)$run['chapter_id']]);
        $user = 'Write exactly ' . $n . ' new ' . ($type === 'multiple' ? '"multiple correct"' : '"single correct"')
            . ' questions at the ' . $level . " level.\n";
        if (!empty($run['extra_instruction'])) {
            $user .= 'Teacher\'s instruction: ' . $run['extra_instruction'] . "\n";
        }
        $user .= $run['allow_figures']
            ? "Figures are allowed when a question genuinely needs one.\n"
            : "Do not use figures: question_svg and solution_svg must be null.\n";
        if ($recent) {
            $user .= "\nAlso already written for this chapter (do not repeat these either):\n";
            foreach ($recent as $r) {
                $user .= '- ' . self::stem((string)$r['question']) . "\n";
            }
        }

        $res = AiClient::call($run['gen_provider'], $run['gen_model'], self::GEN_SYSTEM, $user, [
            'json'       => true,
            'schema'     => self::genSchema(),
            'context'    => self::chapterContext($run),
            'max_tokens' => min(12000, 1800 * $n),
            'timeout'    => 60,
            'who'        => 'aigen:' . $run['gen_provider'],
        ]);
        Db::run('UPDATE ai_generation_runs SET input_tokens = input_tokens + ?, output_tokens = output_tokens + ? WHERE id = ?',
            [$res['input_tokens'], $res['output_tokens'], $runId]);

        if (!$res['ok'] && $res['json'] === null && $res['text'] === '') {
            // Nothing came back at all (key, network, busy). Nothing is
            // counted, so the run can simply be tried again.
            Db::run('UPDATE ai_generation_runs SET error_message = ? WHERE id = ?', [$res['error'], $runId]);
            return $res['error'];
        }
        AiClient::countItems('aigen-items', $n);

        $items = is_array($res['json']['questions'] ?? null) ? $res['json']['questions'] : null;
        if ($items === null) {
            // An answer that was not the JSON asked for: every slot asked
            // for is spent, so a model that keeps doing it cannot loop.
            Db::run('UPDATE ai_generation_runs SET failed_count = failed_count + ?, error_message = ? WHERE id = ?',
                [$n, 'The generator\'s answer could not be read (' . ($res['error'] ?? 'not the expected JSON') . ').', $runId]);
            return null;
        }

        $pool = self::chapterPool((int)$run['chapter_id']);
        $saved = $dups = $failed = 0;
        foreach (array_slice($items, 0, $n) as $item) {
            $outcome = self::saveItem($run, is_array($item) ? $item : [], $pool);
            match ($outcome) { 'saved' => $saved++, 'duplicate' => $dups++, default => $failed++ };
        }
        // Fewer items than asked for: the missing ones are failures.
        $failed += max(0, $n - count($items));

        Db::run('UPDATE ai_generation_runs SET saved_count = saved_count + ?, duplicate_count = duplicate_count + ?,
                        failed_count = failed_count + ?, error_message = NULL WHERE id = ?',
            [$saved, $dups, $failed, $runId]);
        return null;
    }

    /**
     * Every question of a chapter, in the bank and among the drafts, as
     * gram sets for the similarity check. Built once per step, in memory:
     * a chapter holds up to about 1,200 rows, so a query per row is out.
     *
     * @return array{fp:array,sk:array,grams:array}
     */
    private static function chapterPool(int $chapterId): array
    {
        $pool = ['fp' => [], 'sk' => [], 'grams' => []];
        $add = static function (string $src, array $r) use (&$pool): void {
            $sk = QuestionMatch::skeletonText((string)$r['question']);
            $pool['fp'][(string)$r['fingerprint']] = [$src, (int)$r['id']];
            $pool['sk'][$r['skeleton_fingerprint'] ?: sha1($sk)] = [$src, (int)$r['id']];
            $pool['grams'][] = [$src, (int)$r['id'], QuestionMatch::grams($sk)];
        };
        foreach (Db::all('SELECT id, question, fingerprint, skeleton_fingerprint FROM questions WHERE chapter_id = ?', [$chapterId]) as $r) {
            $add('questions', $r);
        }
        foreach (Db::all('SELECT id, question, fingerprint, skeleton_fingerprint FROM ai_gen_questions WHERE chapter_id = ?', [$chapterId]) as $r) {
            $add('ai_gen_questions', $r);
        }
        unset($pool['fp']['']);
        return $pool;
    }

    /**
     * Check one item from the generator. Physics is never repaired: an
     * item that breaks a rule is dropped, not patched.
     *
     * @return array{0:?array,1:string[],2:string[]} cleaned item or null, errors, notes for a person
     */
    public static function validateItem(array $item, string $type, bool $figuresAllowed = true): array
    {
        $err = [];
        $notes = [];
        $q = normalize_latex(trim((string)($item['question'] ?? '')));
        $sol = normalize_latex(trim((string)($item['solution'] ?? '')));
        $opts = is_array($item['options'] ?? null) ? array_values($item['options']) : [];

        if ($q === '') $err[] = 'empty question';
        if (mb_strlen($q) > 2000) $err[] = 'question too long';
        if ($sol === '') $err[] = 'no solution';
        if (mb_strlen($sol) > 4000) $err[] = 'solution too long';
        if (count($opts) !== 4) $err[] = 'not exactly 4 options';

        $clean = [];
        $seen = [];
        foreach (array_slice($opts, 0, 4) as $i => $o) {
            $o = normalize_latex(trim(is_scalar($o) ? (string)$o : ''));
            if ($o === '') $err[] = 'option ' . ($i + 1) . ' is empty';
            if (mb_strlen($o) > 500) $err[] = 'option ' . ($i + 1) . ' too long';
            $key = preg_replace('/[\s$\\\\{},.]+/u', '', mb_strtolower($o));
            if ($key !== '' && isset($seen[$key])) $err[] = 'two options are the same';
            $seen[$key] = true;
            if (preg_match('/\b(all|none) of the above\b/i', $o)) $err[] = '"all/none of the above"';
            $clean[] = $o;
        }

        $correct = [];
        foreach ((array)($item['correct'] ?? []) as $c) {
            if (!is_numeric($c) || (int)$c < 1 || (int)$c > 4) {
                $err[] = 'answer key outside 1 to 4';
                break;
            }
            $correct[(int)$c] = true;
        }
        $correct = array_keys($correct);
        sort($correct);
        if ($type === 'single' && count($correct) !== 1) $err[] = 'single correct needs exactly one answer';
        if ($type === 'multiple' && (count($correct) < 2 || count($correct) > 3)) $err[] = 'multiple correct needs two or three answers';

        foreach (array_merge([$q, $sol], $clean) as $text) {
            if (preg_match_all('/(?<!\\\\)\$/', $text) % 2 !== 0) {
                $err[] = 'unbalanced $ in the LaTeX';
                break;
            }
        }
        foreach (array_merge([$q, $sol], $clean) as $text) {
            if (preg_match('/\\\\(href|url|input|include|includegraphics|def|edef|gdef|let|newcommand|renewcommand|providecommand|write|immediate|openout|catcode|html\w*|class|cssId|data|style)\b/', $text)) {
                $err[] = 'LaTeX command that is not allowed';
                break;
            }
        }

        $svg = [];
        foreach (['question_svg', 'solution_svg'] as $f) {
            $raw = trim((string)($item[$f] ?? ''));
            $svg[$f] = null;
            if ($raw === '' || strtolower($raw) === 'null') {
                continue;
            }
            $c = $figuresAllowed ? SvgSanitizer::clean($raw) : null;
            if ($c === null) {
                $notes[] = $figuresAllowed ? 'Figure removed: it could not be made safe.' : 'Figure removed: figures were not allowed in this run.';
            } else {
                $svg[$f] = $c;
            }
        }

        if ($err) {
            return [null, array_values(array_unique($err)), $notes];
        }
        return [[
            'question' => $q,
            'options'  => $clean,
            'correct'  => $correct,
            'solution' => $sol,
            'question_svg' => $svg['question_svg'],
            'solution_svg' => $svg['solution_svg'],
        ], [], $notes];
    }

    /** @return string 'saved', 'duplicate' or 'failed' */
    private static function saveItem(array $run, array $item, array &$pool): string
    {
        [$clean, $errors, $notes] = self::validateItem($item, $run['question_type'], (bool)$run['allow_figures']);
        if ($clean === null) {
            error_log('AI generator item dropped (run ' . $run['id'] . '): ' . implode('; ', $errors));
            return 'failed';
        }

        $fp = question_fingerprint($clean['question']);
        $sk = QuestionMatch::skeletonFingerprint($clean['question']);
        if (isset($pool['fp'][$fp]) || isset($pool['sk'][$sk])) {
            return 'duplicate';
        }
        $grams = QuestionMatch::grams(QuestionMatch::skeletonText($clean['question']));
        $best = 0.0;
        $similar = null;
        foreach ($pool['grams'] as [$src, $id, $g]) {
            $s = QuestionMatch::similarity($grams, $g);
            if ($s > $best) {
                $best = $s;
                $similar = [$src, $id];
            }
        }
        if ($best >= self::simReject()) {
            return 'duplicate';
        }
        $warn = $best >= self::simWarn();

        $id = Db::insert('ai_gen_questions', [
            'run_id'               => (int)$run['id'],
            'chapter_id'           => (int)$run['chapter_id'],
            'category'             => $run['category'],
            'question_type'        => $run['question_type'],
            'question'             => $clean['question'],
            'question_svg'         => $clean['question_svg'],
            'option1'              => $clean['options'][0],
            'option2'              => $clean['options'][1],
            'option3'              => $clean['options'][2],
            'option4'              => $clean['options'][3],
            'correct_options'      => implode(',', $clean['correct']),
            'difficulty'           => $run['difficulty'],
            'solution'             => $clean['solution'],
            'solution_svg'         => $clean['solution_svg'],
            'has_latex'            => 1,
            'fingerprint'          => $fp,
            'skeleton_fingerprint' => $sk,
            'similar_question_id'  => $warn ? $similar[1] : null,
            'similar_source'       => $warn ? $similar[0] : null,
            'similarity'           => $warn ? $best : null,
            'notes'                => $notes ? implode("\n", $notes) : null,
            'raw_json'             => json_encode($item, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'status'               => ($warn || $notes) ? 'needs_attention' : 'draft',
        ]);

        // Later items in the same batch must not repeat this one either.
        $pool['fp'][$fp] = ['ai_gen_questions', $id];
        $pool['sk'][$sk] = ['ai_gen_questions', $id];
        $pool['grams'][] = ['ai_gen_questions', $id, $grams];
        return 'saved';
    }

    // ---- reviewing -------------------------------------------------------------

    private const REVIEW_SYSTEM = <<<'TXT'
You check physics multiple-choice questions written for JEE Main and NEET. You are not told the answer key.

1. Solve the question yourself, independently, and give the numbers of the options you find correct in "my_answer" (1-based).
2. Say whether it can be solved from what is given ("solvable").
3. List real problems in "issues", each with a type: answer (no option or more than one option is right for a single-correct question, or the options do not match the physics), ambiguity, physics, latex, language, figure, difficulty, or other. An empty list when there is nothing wrong.
4. "cosmetic_fixes": corrected question, options and solution text, but ONLY LaTeX syntax, spelling, grammar, spacing and unit formatting. Never change a number, a word that changes the meaning, the order of the options, or the answer. Return null for any field you would not change.
5. "suggested_difficulty": easy (one concept, direct formula), medium (two steps or concepts) or hard (several concepts, not obvious).
6. "figure_matches_text": when there is a figure, whether its labels and numbers match the question exactly; null when there is none.

Reply with JSON only, in exactly this shape:
{"my_answer":[1],"solvable":true,"issues":[{"type":"answer","detail":"..."}],"cosmetic_fixes":{"question":null,"options":null,"solution":null},"suggested_difficulty":"medium","figure_matches_text":null}
TXT;

    /**
     * The reviewer's view of one question: never the key, never a solution.
     *
     * @param array $q a row shaped like ai_gen_questions or questions
     * @return array{0:string,1:array} prompt text, image parts
     */
    private static function reviewPrompt(array $q, ?string $chapterName, ?string $passage, ?string $svg): array
    {
        $types = ['single' => 'single correct (exactly one option is right)', 'multiple' => 'multiple correct (one or more options are right)',
                  'passage' => 'passage based, options as below', 'numerical' => 'numerical answer (give the number in my_answer as [value])'];
        $text = 'Chapter: ' . ($chapterName ?? 'unknown') . "\nType: " . ($types[$q['question_type']] ?? $q['question_type'])
              . "\nLevel the author gave it: " . $q['difficulty'] . "\n";
        $figs = 0;
        $images = [];
        if ($passage) {
            $text .= 'Passage: ' . RichText::forAi($passage, $figs) . "\n";
        }
        $text .= 'Question: ' . RichText::forAi((string)$q['question'], $figs) . "\n";
        // Pictures inside the text go first, so "[Figure n]" is image n.
        foreach (array_merge(RichText::images($passage), RichText::images((string)$q['question'])) as $m) {
            $img = RichText::pathOk($m['path']) ? self::imageFile($m['path']) : null;
            $images[] = $img ?? ['mime' => 'image/png', 'data' => ''];
        }
        $images = array_values(array_filter($images, static fn($i) => $i['data'] !== ''));
        if ($q['question_type'] !== 'numerical') {
            for ($i = 1; $i <= MAX_OPTIONS; $i++) {
                $o = trim((string)($q["option$i"] ?? ''));
                $hasImg = !empty($q["option{$i}_image"]);
                if ($o !== '' || $hasImg) {
                    $text .= '(' . $i . ') ' . ($o !== '' ? $o : '[a picture, sent as an image]') . "\n";
                }
            }
        }

        if ($svg !== null) {
            $png = SvgSanitizer::toPng($svg);
            if ($png !== null) {
                $images[] = ['mime' => 'image/png', 'data' => $png];
                $text .= "\nThe figure is attached as an image; its SVG source is:\n$svg\n";
            } else {
                $text .= "\nThe figure could not be drawn on this server, so only its SVG source is given; read the labels and shapes from it:\n$svg\n";
            }
        }
        foreach (['image', 'option1_image', 'option2_image', 'option3_image', 'option4_image', 'option5_image', 'option6_image'] as $f) {
            if (!empty($q[$f]) && ($img = self::imageFile((string)$q[$f])) !== null) {
                $images[] = $img;
                $text .= "\n[Image " . count($images) . ': ' . ($f === 'image' ? 'the question\'s figure' : 'the picture for option ' . substr($f, 6, 1)) . ']';
            }
        }
        if (!empty($q['options_in_figure'])) {
            $text .= "\nThe four choices (a) to (d) are drawn inside the question's figure; options 1 to 4 mean (a) to (d).";
        }
        return [$text, $images];
    }

    /** A stored figure as an image part, when it is a format every provider reads. */
    private static function imageFile(string $stored): ?array
    {
        $rel = ltrim(preg_replace('#^(\.\./)+#', '', $stored), '/');
        if (str_contains($rel, '..')) return null;
        $path = APP_ROOT . '/' . $rel;
        if (!is_file($path) || filesize($path) > 3 * 1024 * 1024) return null;
        $info = @getimagesize($path);
        $mime = $info['mime'] ?? '';
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) return null;
        return ['mime' => $mime, 'data' => (string)file_get_contents($path)];
    }

    /**
     * Ask the reviewer about one question and judge its answer.
     *
     * @return array{status:string,answer:?string,agrees:?bool,issues:array,fixes:array,difficulty:?string,in:int,out:int,model:string}
     *   fixes are [field => [before, after]] that passed the guard
     */
    private static function judge(array $q, ?string $chapterName, ?string $passage, ?string $svg, string $who): array
    {
        [$rp, $rm] = self::reviewerModel();
        [$prompt, $images] = self::reviewPrompt($q, $chapterName, $passage, $svg);
        $res = AiClient::call($rp, $rm, self::REVIEW_SYSTEM, $prompt, [
            'json' => true, 'images' => $images, 'max_tokens' => 3000, 'timeout' => 60, 'who' => $who . ':' . $rp,
        ]);
        // The model that answered, which is a backup when the chosen one hit its limit.
        $base = ['answer' => null, 'agrees' => null, 'fixes' => [], 'difficulty' => null,
                 'in' => $res['input_tokens'], 'out' => $res['output_tokens'], 'model' => $res['model'] ?? $rm];
        if (!$res['ok'] || !is_array($res['json'])) {
            return ['status' => 'error', 'issues' => [['type' => 'other', 'detail' => 'Reviewer failed: ' . ($res['error'] ?? 'no answer')]]] + $base;
        }
        $j = $res['json'];

        $issues = [];
        foreach ((array)($j['issues'] ?? []) as $is) {
            if (!is_array($is)) continue;
            $t = isset(self::ISSUE_LABELS[$is['type'] ?? '']) ? (string)$is['type'] : 'other';
            $issues[] = ['type' => $t, 'detail' => mb_substr(trim((string)($is['detail'] ?? '')), 0, 600)];
        }

        // Its answer, compared with the key as sets.
        $agrees = null;
        $answer = null;
        if ($q['question_type'] === 'numerical') {
            $mine = (array)($j['my_answer'] ?? []);
            $v = $mine[0] ?? ($j['my_answer'] ?? null);
            if (is_numeric($v)) {
                $answer = (string)(float)$v;
                $tol = max((float)$q['numerical_tolerance'], abs((float)$q['numerical_answer']) * 0.01);
                $agrees = abs((float)$v - (float)$q['numerical_answer']) <= $tol;
            }
        } else {
            $mine = [];
            foreach ((array)($j['my_answer'] ?? []) as $a) {
                if (is_numeric($a) && (int)$a >= 1 && (int)$a <= MAX_OPTIONS) $mine[(int)$a] = true;
            }
            $mine = array_keys($mine);
            sort($mine);
            $key = parse_options((string)$q['correct_options']);
            sort($key);
            $answer = $mine ? implode(',', $mine) : null;
            $agrees = $mine !== [] && $mine === $key;
        }

        // Cosmetic fixes, each proved harmless or thrown away.
        $fixes = [];
        $cf = is_array($j['cosmetic_fixes'] ?? null) ? $j['cosmetic_fixes'] : [];
        $tampered = false;
        $fields = ['question' => (string)$q['question'], 'solution' => (string)($q['solution'] ?? '')];
        $newOpts = is_array($cf['options'] ?? null) ? array_values($cf['options']) : null;
        if ($newOpts !== null) {
            if (count($newOpts) !== 4) {
                $tampered = true;
            } else {
                for ($i = 1; $i <= 4; $i++) {
                    $fields["option$i"] = (string)($q["option$i"] ?? '');
                    $cf["option$i"] = $newOpts[$i - 1];
                }
            }
        }
        foreach ($fields as $f => $before) {
            $after = $cf[$f] ?? null;
            if (!is_string($after)) continue;
            $after = normalize_latex(trim($after));
            if ($after === '' || $after === trim($before)) continue;
            if (self::sameContent($before, $after)) {
                $fixes[$f] = [$before, $after];
            } else {
                $tampered = true;
            }
        }
        if ($tampered) {
            $fixes = [];
            $issues[] = ['type' => 'other', 'detail' => 'The reviewer tried to change content (a number, the meaning or the options), so its fixes were not applied.'];
        }

        $diff = in_array($j['suggested_difficulty'] ?? '', self::LEVELS, true) ? $j['suggested_difficulty'] : null;
        $figureOk = $svg === null && empty($q['image']) ? true : (($j['figure_matches_text'] ?? null) === true);
        $blocking = array_filter($issues, static fn($i) => !in_array($i['type'], self::COSMETIC_ISSUES, true));
        $clean = $agrees === true && ($j['solvable'] ?? false) === true && !$blocking && $figureOk;

        return ['status' => $clean ? ($fixes ? 'fixed' : 'pass') : 'problem', 'answer' => $answer, 'agrees' => $agrees,
                'issues' => $issues, 'fixes' => $fixes, 'difficulty' => $diff] + $base;
    }

    /** Formatting only: the same numbers in the same order, and the same words. */
    public static function sameContent(string $before, string $after): bool
    {
        if (QuestionMatch::numbers($before) !== QuestionMatch::numbers($after)) {
            return false;
        }
        $a = QuestionMatch::words($before);
        $b = QuestionMatch::words($after);
        if ($a === $b) {
            return true;
        }
        $inter = count(array_intersect_key($a, $b));
        $union = count($a) + count($b) - $inter;
        return $union > 0 && $inter / $union >= 0.8;
    }

    /** Review one draft, apply its cosmetic fixes, and approve it if allowed. */
    public static function review(int $id): void
    {
        $q = Db::one('SELECT g.*, c.name AS chapter_name FROM ai_gen_questions g JOIN chapters c ON c.id = g.chapter_id WHERE g.id = ?', [$id]);
        if (!$q || in_array($q['status'], ['approved', 'rejected'], true)) {
            return;
        }
        $r = self::judge($q, $q['chapter_name'], null, $q['question_svg'] ?: null, 'aireview');

        $row = [
            'review_status'               => $r['status'],
            'review_answer'               => $r['answer'],
            'review_agrees'               => $r['agrees'] === null ? null : ($r['agrees'] ? 1 : 0),
            'review_issues'               => json_encode($r['issues'], JSON_UNESCAPED_UNICODE),
            'review_fixes'                => $r['fixes'] ? json_encode($r['fixes'], JSON_UNESCAPED_UNICODE) : null,
            'review_suggested_difficulty' => $r['difficulty'],
            'review_model'                => mb_substr($r['model'], 0, 60),
        ];
        // The fixes change wording and LaTeX only; the answer key column is
        // never in this list.
        foreach ($r['fixes'] as $f => [, $after]) {
            $row[$f] = $after;
        }
        if (isset($r['fixes']['question'])) {
            $row['fingerprint'] = question_fingerprint($r['fixes']['question'][1]);
            $row['skeleton_fingerprint'] = QuestionMatch::skeletonFingerprint($r['fixes']['question'][1]);
        }
        $flagged = $q['similar_question_id'] !== null || !empty($q['notes']);
        $row['status'] = ($r['status'] === 'pass' || $r['status'] === 'fixed') && !$flagged ? 'draft' : 'needs_attention';
        Db::update('ai_gen_questions', $row, 'id = ?', [$id]);

        if ($q['run_id']) {
            Db::run('UPDATE ai_generation_runs SET review_input_tokens = review_input_tokens + ?, review_output_tokens = review_output_tokens + ? WHERE id = ?',
                [$r['in'], $r['out'], (int)$q['run_id']]);
        }

        if ($row['status'] === 'draft' && self::autoApprove() && empty($q['question_svg']) && empty($q['solution_svg'])) {
            try {
                self::approve($id, null, true);
            } catch (RuntimeException $e) {
                Db::update('ai_gen_questions', ['status' => 'needs_attention', 'notes' => trim(($q['notes'] ?? '') . "\nNot auto-approved: " . $e->getMessage())], 'id = ?', [$id]);
            }
        }
    }

    // ---- approving -------------------------------------------------------------

    /**
     * Copy a draft into the bank.
     *
     * @return int the new question's id
     * @throws RuntimeException with a message safe to show
     */
    public static function approve(int $id, ?int $staffId, bool $auto = false): int
    {
        $g = Db::one('SELECT * FROM ai_gen_questions WHERE id = ?', [$id]);
        if (!$g) {
            throw new RuntimeException('That draft no longer exists.');
        }
        if ($g['status'] === 'approved' || $g['status'] === 'rejected') {
            throw new RuntimeException('That draft has already been ' . $g['status'] . '.');
        }
        $fp = question_fingerprint($g['question']);
        $sk = QuestionMatch::skeletonFingerprint($g['question']);
        $dup = Db::value('SELECT id FROM questions WHERE chapter_id = ? AND (fingerprint = ? OR skeleton_fingerprint = ?) LIMIT 1',
            [(int)$g['chapter_id'], $fp, $sk]);
        if ($dup) {
            throw new RuntimeException('The bank already has this question (or one with only the numbers changed): #' . $dup . '.');
        }

        $files = [];
        $write = static function (?string $svg, string $sub) use (&$files): ?string {
            if ($svg === null || $svg === '') return null;
            $clean = SvgSanitizer::clean($svg);
            if ($clean === null) {
                throw new RuntimeException('Its figure could not be made safe. Edit the draft and remove or fix the figure.');
            }
            $dir = UPLOAD_DIR . '/' . $sub;
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException('Cannot write to the uploads folder.');
            }
            $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.svg';
            if (file_put_contents("$dir/$name", $clean) === false) {
                throw new RuntimeException('Saving the figure failed.');
            }
            $files[] = "$dir/$name";
            return "uploads/$sub/$name";
        };

        Db::begin();
        try {
            $qid = Db::insert('questions', [
                'chapter_id'           => (int)$g['chapter_id'],
                'category'             => $g['category'],
                'question_type'        => $g['question_type'],
                'question'             => $g['question'],
                'image'                => $write($g['question_svg'], 'questions'),
                'option1'              => $g['option1'],
                'option2'              => $g['option2'],
                'option3'              => $g['option3'],
                'option4'              => $g['option4'],
                'option5'              => '',
                'option6'              => '',
                'options_in_figure'    => 0,
                'correct_options'      => $g['correct_options'],
                'numerical_answer'     => null,
                'numerical_tolerance'  => 0,
                'passage_id'           => null,
                'difficulty'           => $g['difficulty'],
                'is_active'            => self::approvedActive() ? 1 : 0,
                'solution'             => $g['solution'],
                'solution_image'       => $write($g['solution_svg'], 'solutions'),
                'has_latex'            => 1,
                'fingerprint'          => $fp,
                'skeleton_fingerprint' => $sk,
                'batch_id'             => null,
                'source'               => 'ai',
            ]);
            Db::update('ai_gen_questions', [
                'status'               => 'approved',
                'approved_question_id' => $qid,
                'auto_approved'        => $auto ? 1 : 0,
                'reviewed_by'          => $staffId,
                'reviewed_at'          => date('Y-m-d H:i:s'),
            ], 'id = ?', [$id]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            foreach ($files as $f) {
                @unlink($f);
            }
            throw $e;
        }
        return $qid;
    }

    public static function reject(int $id, int $staffId): void
    {
        Db::run("UPDATE ai_gen_questions SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW()
                  WHERE id = ? AND status IN ('draft','needs_attention')", [$staffId, $id]);
    }

    /** Drafts that may be approved in bulk: checked by both models, no figure, nothing flagged. */
    public static function bulkApprovable(array $g): bool
    {
        return in_array($g['status'], ['draft', 'needs_attention'], true)
            && in_array($g['review_status'], ['pass', 'fixed'], true)
            && empty($g['question_svg']) && empty($g['solution_svg'])
            && $g['similar_question_id'] === null;
    }

    /**
     * Save a teacher's edit of a draft and send it to the reviewer again.
     *
     * @throws RuntimeException with a message safe to show
     */
    public static function saveEdit(int $id, array $in): void
    {
        $g = Db::one('SELECT * FROM ai_gen_questions WHERE id = ?', [$id]);
        if (!$g || in_array($g['status'], ['approved', 'rejected'], true)) {
            throw new RuntimeException('Only a draft that is not yet approved or rejected can be edited.');
        }
        $type = isset(self::TYPES[$in['question_type'] ?? '']) ? $in['question_type'] : $g['question_type'];
        $level = in_array($in['difficulty'] ?? '', self::LEVELS, true) ? $in['difficulty'] : $g['difficulty'];
        $item = [
            'question' => (string)($in['question'] ?? ''),
            'options'  => [(string)($in['option1'] ?? ''), (string)($in['option2'] ?? ''), (string)($in['option3'] ?? ''), (string)($in['option4'] ?? '')],
            'correct'  => array_map('intval', (array)($in['correct'] ?? [])),
            'solution' => (string)($in['solution'] ?? ''),
            'question_svg' => !empty($in['remove_question_svg']) ? null : (string)($in['question_svg'] ?? ''),
            'solution_svg' => !empty($in['remove_solution_svg']) ? null : (string)($in['solution_svg'] ?? ''),
        ];
        [$clean, $errors, $notes] = self::validateItem($item, $type);
        if ($clean === null) {
            throw new RuntimeException('Not saved: ' . implode('; ', $errors) . '.');
        }
        if ($notes) {
            throw new RuntimeException('Not saved: ' . implode(' ', $notes) . ' Fix the SVG or tick "Remove figure".');
        }
        Db::update('ai_gen_questions', [
            'question_type'        => $type,
            'difficulty'           => $level,
            'question'             => $clean['question'],
            'question_svg'         => $clean['question_svg'],
            'option1'              => $clean['options'][0],
            'option2'              => $clean['options'][1],
            'option3'              => $clean['options'][2],
            'option4'              => $clean['options'][3],
            'correct_options'      => implode(',', $clean['correct']),
            'solution'             => $clean['solution'],
            'solution_svg'         => $clean['solution_svg'],
            'fingerprint'          => question_fingerprint($clean['question']),
            'skeleton_fingerprint' => QuestionMatch::skeletonFingerprint($clean['question']),
            // A teacher has looked at it: the generator's warnings are done with.
            'similar_question_id'  => null,
            'similar_source'       => null,
            'similarity'           => null,
            'notes'                => null,
            'review_status'        => 'pending',
            'review_fixes'         => null,
            'status'               => 'draft',
        ], 'id = ?', [$id]);
        self::review($id);
    }

    /** Clear the raw model output of long-settled drafts. The rows stay: they still block repeats. */
    public static function purgeOld(): int
    {
        return Db::run("UPDATE ai_gen_questions SET raw_json = NULL
                         WHERE status IN ('approved','rejected') AND raw_json IS NOT NULL
                           AND COALESCE(reviewed_at, updated_at) < NOW() - INTERVAL 90 DAY")->rowCount();
    }

    // ---- audit -------------------------------------------------------------------

    /** Today's sample of auto-approved questions not yet checked by a person. */
    public static function auditSample(): array
    {
        $n = self::auditDaily();
        if ($n <= 0) {
            return [];
        }
        // Seeded by the date, so the sample stays put for the day.
        $seed = (int)date('Ymd');
        return Db::all(
            "SELECT g.*, c.name AS chapter_name FROM ai_gen_questions g JOIN chapters c ON c.id = g.chapter_id
              WHERE g.auto_approved = 1 AND g.audited_at IS NULL AND g.approved_question_id IS NOT NULL
              ORDER BY RAND($seed) LIMIT $n"
        );
    }

    public static function audit(int $id, bool $correct, int $staffId): void
    {
        $g = Db::one('SELECT approved_question_id FROM ai_gen_questions WHERE id = ? AND auto_approved = 1', [$id]);
        if (!$g) {
            return;
        }
        Db::begin();
        try {
            Db::update('ai_gen_questions', ['audited_at' => date('Y-m-d H:i:s'), 'audit_result' => $correct ? 'ok' : 'wrong', 'reviewed_by' => $staffId], 'id = ?', [$id]);
            if (!$correct && $g['approved_question_id']) {
                Question::snapshot((int)$g['approved_question_id'], 'audit: wrong');
                Db::run('UPDATE questions SET is_active = 0 WHERE id = ?', [(int)$g['approved_question_id']]);
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /** @return array{audited:int,wrong:int,rate:?float} rate in percent */
    public static function auditRate(): array
    {
        $r = Db::one("SELECT COUNT(*) AS audited, COALESCE(SUM(audit_result = 'wrong'), 0) AS wrong FROM ai_gen_questions WHERE audited_at IS NOT NULL");
        $a = (int)$r['audited'];
        return ['audited' => $a, 'wrong' => (int)$r['wrong'], 'rate' => $a ? round(100 * (int)$r['wrong'] / $a, 1) : null];
    }

    // ---- the existing bank -----------------------------------------------------------

    /**
     * Review one question already in the bank. Writes ai_bank_reviews only;
     * the question itself is never touched.
     */
    public static function reviewBankQuestion(int $questionId): string
    {
        $q = Db::one('SELECT q.*, c.name AS chapter_name FROM questions q JOIN chapters c ON c.id = q.chapter_id WHERE q.id = ?', [$questionId]);
        if (!$q) {
            return 'gone';
        }
        $passage = $q['passage_id'] ? Db::value('SELECT content FROM passages WHERE id = ?', [(int)$q['passage_id']]) : null;
        $svg = null;
        if (!empty($q['image']) && str_ends_with(strtolower((string)$q['image']), '.svg')) {
            $path = APP_ROOT . '/' . ltrim((string)$q['image'], '/');
            $svg = is_file($path) ? SvgSanitizer::clean((string)file_get_contents($path)) : null;
        }
        $r = self::judge($q, $q['chapter_name'], $passage ? (string)$passage : null, $svg, 'aibank');
        AiClient::countItems('aibank-items', 1);

        Db::begin();
        try {
            // Only the newest opinion of a question is kept.
            Db::run('DELETE FROM ai_bank_reviews WHERE question_id = ?', [$questionId]);
            Db::insert('ai_bank_reviews', [
                'question_id'         => $questionId,
                'review_status'       => $r['status'] === 'fixed' ? 'pass' : $r['status'],
                'review_answer'       => $r['answer'],
                'review_agrees'       => $r['agrees'] === null ? null : ($r['agrees'] ? 1 : 0),
                'review_issues'       => json_encode($r['issues'], JSON_UNESCAPED_UNICODE),
                'suggested_fixes'     => $r['fixes'] ? json_encode($r['fixes'], JSON_UNESCAPED_UNICODE) : null,
                'review_model'        => mb_substr($r['model'], 0, 60),
                'question_updated_at' => $q['updated_at'],
            ]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        return $r['status'];
    }

    /** Questions in these chapters not yet reviewed in their current form. */
    public static function bankQueue(array $chapterIds, int $limit): array
    {
        $sql = 'SELECT q.id FROM questions q
                  LEFT JOIN ai_bank_reviews r ON r.question_id = q.id AND r.question_updated_at = q.updated_at
                 WHERE r.id IS NULL';
        $params = [];
        if ($chapterIds) {
            $sql .= ' AND q.chapter_id IN (' . implode(',', array_fill(0, count($chapterIds), '?')) . ')';
            $params = array_map('intval', $chapterIds);
        }
        $sql .= ' ORDER BY q.chapter_id, q.id LIMIT ' . max(1, $limit);
        return array_map('intval', array_column(Db::all($sql, $params), 'id'));
    }

    public static function bankQueueCount(array $chapterIds): int
    {
        $sql = 'SELECT COUNT(*) FROM questions q
                  LEFT JOIN ai_bank_reviews r ON r.question_id = q.id AND r.question_updated_at = q.updated_at
                 WHERE r.id IS NULL';
        $params = [];
        if ($chapterIds) {
            $sql .= ' AND q.chapter_id IN (' . implode(',', array_fill(0, count($chapterIds), '?')) . ')';
            $params = array_map('intval', $chapterIds);
        }
        return (int)Db::value($sql, $params);
    }

    /** Ids of questions the bank review flagged and nobody has resolved. */
    public static function flaggedQuestionIds(): array
    {
        return array_map('intval', array_column(Db::all(
            "SELECT question_id FROM ai_bank_reviews WHERE review_status = 'problem' AND resolved = 0"
        ), 'question_id'));
    }

    // ---- showing a draft --------------------------------------------------------------

    /** An SVG for printing straight into a page: cleaned again, never trusted from the row. */
    public static function inlineSvg(?string $svg): string
    {
        if ($svg === null || $svg === '') return '';
        $c = SvgSanitizer::clean($svg);
        return $c === null ? '' : $c;
    }

    /** @return array<int,array{type:string,detail:string}> */
    public static function issues(?string $json): array
    {
        $j = json_decode((string)$json, true);
        return is_array($j) ? $j : [];
    }
}
