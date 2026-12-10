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

    /** What a draft is. A question with a table is stored as single correct. */
    public const TYPES  = ['single' => 'One correct option', 'multiple' => 'More than one correct', 'numerical' => 'Numerical', 'passage' => 'Passage'];

    /** What a run may ask for; a run may also ask for 'mix', which takes turns through these. */
    public const RUN_TYPES = [
        'single'    => 'One correct option',
        'multiple'  => 'More than one correct option',
        'numerical' => 'Numerical answer',
        'passage'   => 'Passage (three questions each)',
        'table'     => 'Question with a table',
    ];

    /** Questions written on one passage, in the same call as the passage. */
    public const PASSAGE_SIZE = 3;

    /** allow_figures on a run: none, only when a question needs one, or every question. */
    public const FIGURES_NONE = 0;
    public const FIGURES_AUTO = 1;
    public const FIGURES_ALWAYS = 2;
    public const FIGURE_CHOICES = ['auto' => 'Only when a question needs one', 'always' => 'Every question has a figure', 'none' => 'No figures'];

    /** A form's choice ('auto', 'always', 'none') or an older true/false, as allow_figures. */
    public static function figureMode(mixed $v): int
    {
        return match (true) {
            $v === 'always' || $v === self::FIGURES_ALWAYS => self::FIGURES_ALWAYS,
            $v === 'none' || $v === false || $v === 0 || $v === '0' || $v === '' || $v === null => self::FIGURES_NONE,
            default => self::FIGURES_AUTO,
        };
    }

    /** How long a writer that ran out of time is passed over for a backup. */
    private const SLOW_REST = 600;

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
        'topic'      => 'Not on the topic asked for',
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
    /** Seconds the writer may take: thinking models can spend most of a minute first; the step allows 120 in all. */
    public static function genTimeout(): int      { return self::int('aigen_timeout', 75, 15, 100); }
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

    /**
     * Rupees to one US dollar, set on super/ai.php. Providers price in
     * dollars, so prices are entered in dollars and every cost on the
     * staff pages is shown in rupees at this rate.
     */
    public static function usdInrRate(): float
    {
        $r = (float)(get_setting('usd_inr_rate') ?? 0);
        return $r >= 1 && $r <= 1000 ? $r : 88.0;
    }

    /** A cost worked out in dollars, as rupees: "₹11.70". */
    public static function inr(float $usd, int $decimals = 2): string
    {
        return '₹' . number_format($usd * self::usdInrRate(), $decimals);
    }

    public static function generatedToday(): int
    {
        return AiClient::itemsToday('aigen-items');
    }

    /** The statuses a run can have, for the list's filter. */
    public const RUN_STATUSES = ['running' => 'Running', 'done' => 'Done', 'failed' => 'Failed', 'cancelled' => 'Cancelled'];

    /**
     * One page of the runs list, newest first, optionally one status only.
     *
     * @return array{rows:list<array>,total:int,page:int,pages:int}
     */
    public static function runsPage(int $page, int $perPage = 20, string $status = ''): array
    {
        $where = isset(self::RUN_STATUSES[$status]) ? 'WHERE r.status = ?' : '';
        $params = $where !== '' ? [$status] : [];
        $total = (int)Db::value("SELECT COUNT(*) FROM ai_generation_runs r $where", $params);
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        $rows = Db::all(
            "SELECT r.*, c.name AS chapter_name, c.category FROM ai_generation_runs r JOIN chapters c ON c.id = r.chapter_id
              $where ORDER BY r.id DESC LIMIT " . (int)$perPage . ' OFFSET ' . (int)(($page - 1) * $perPage),
            $params
        );
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @return array<string,int> runs by status, every status present */
    public static function runCounts(): array
    {
        $out = array_fill_keys(array_keys(self::RUN_STATUSES), 0);
        foreach (Db::all('SELECT status, COUNT(*) n FROM ai_generation_runs GROUP BY status') as $r) {
            $out[(string)$r['status']] = (int)$r['n'];
        }
        return $out;
    }

    /** What every run in the last $days days cost, writer and reviewer, in US dollars (approximate). */
    public static function recentCost(int $days = 30): float
    {
        $sum = 0.0;
        foreach (Db::all('SELECT gen_provider, review_provider, input_tokens, output_tokens, review_input_tokens, review_output_tokens
                            FROM ai_generation_runs WHERE created_at >= NOW() - INTERVAL ? DAY', [$days]) as $r) {
            $sum += self::cost((string)$r['gen_provider'], (int)$r['input_tokens'], (int)$r['output_tokens'])
                  + self::cost((string)$r['review_provider'], (int)$r['review_input_tokens'], (int)$r['review_output_tokens']);
        }
        return $sum;
    }

    // ---- runs -------------------------------------------------------------

    /**
     * Start a run.
     *
     * @param array{chapter_ids?:int[],topic_ids?:int[],type?:string,level?:string,count?:int,extra?:string,figures?:bool} $in
     *        no topics ticked means every topic of the chosen chapters, in turn
     * @throws RuntimeException with a message safe to show
     */
    public static function startRun(array $in, int $staffId): int
    {
        if (!self::enabled()) {
            throw new RuntimeException('The question generator is switched off.');
        }
        $ids = static fn($v) => array_values(array_unique(array_filter(array_map('intval', (array)$v))));
        $chapterIds = $ids($in['chapter_ids'] ?? []);
        $topicIds = $ids($in['topic_ids'] ?? []);
        // A ticked topic brings its chapter, ticked or not.
        $topics = $topicIds ? Db::all('SELECT id, chapter_id FROM topics WHERE id IN (' . implode(',', array_fill(0, count($topicIds), '?')) . ')', $topicIds) : [];
        $topicIds = array_map('intval', array_column($topics, 'id'));
        $chapterIds = array_values(array_unique(array_merge($chapterIds, array_map('intval', array_column($topics, 'chapter_id')))));
        if (!$chapterIds) {
            throw new RuntimeException('Tick at least one chapter.');
        }
        $found = (int)Db::value('SELECT COUNT(*) FROM chapters WHERE id IN (' . implode(',', array_fill(0, count($chapterIds), '?')) . ')', $chapterIds);
        if ($found !== count($chapterIds)) {
            throw new RuntimeException('A chapter you chose no longer exists. Reload the page.');
        }
        if (strlen(implode(',', $chapterIds)) > 500 || strlen(implode(',', $topicIds)) > 1000) {
            throw new RuntimeException('Too many chapters or topics for one run. Choose fewer, or use Mix.');
        }
        $type = (string)($in['type'] ?? '');
        $level = (string)($in['level'] ?? '');
        $count = (int)($in['count'] ?? 0);
        if ((!isset(self::RUN_TYPES[$type]) && $type !== 'mix') || (!in_array($level, self::LEVELS, true) && $level !== 'mix')) {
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
        $extra = trim(preg_replace('/\s+/u', ' ', (string)($in['extra'] ?? '')));

        return Db::insert('ai_generation_runs', [
            'chapter_id'        => $chapterIds[0],
            'chapter_ids'       => implode(',', $chapterIds),
            'topic_ids'         => $topicIds ? implode(',', $topicIds) : null,
            'question_type'     => $type,
            'difficulty'        => $level,
            'requested_count'   => $count,
            'allow_figures'     => self::figureMode($in['figures'] ?? false),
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

    /**
     * What a run writes about, in turn: its ticked topics, or, with none
     * ticked, every topic of its chapters, and a chapter that has no
     * topics as a whole.
     *
     * @return array<int,array{chapter_id:int,chapter_name:string,category:string,topic_id:?int,topic_name:?string}>
     */
    public static function targets(array $run): array
    {
        $chapterIds = array_values(array_filter(array_map('intval', explode(',', (string)($run['chapter_ids'] ?: $run['chapter_id'])))));
        $topicIds = array_values(array_filter(array_map('intval', explode(',', (string)$run['topic_ids']))));
        $in = static fn(array $ids) => implode(',', array_fill(0, count($ids), '?'));
        $chapters = [];
        foreach (Db::all('SELECT c.id, c.name, c.category, s.name AS subject FROM chapters c LEFT JOIN subjects s ON s.id = c.subject_id
                           WHERE c.id IN (' . $in($chapterIds) . ')', $chapterIds) as $c) {
            $chapters[(int)$c['id']] = $c;
        }
        $target = static fn(array $c, ?array $t) => ['chapter_id' => (int)$c['id'], 'chapter_name' => (string)$c['name'], 'category' => (string)$c['category'],
            'subject' => (string)($c['subject'] ?: Ai::onlySubject()),
            'topic_id' => $t ? (int)$t['id'] : null, 'topic_name' => $t ? (string)$t['name'] : null];

        $out = [];
        if ($topicIds) {
            foreach (Db::all('SELECT id, chapter_id, name FROM topics WHERE id IN (' . $in($topicIds) . ') ORDER BY chapter_id, sort_order, name', $topicIds) as $t) {
                if (isset($chapters[(int)$t['chapter_id']])) {
                    $out[] = $target($chapters[(int)$t['chapter_id']], $t);
                }
            }
        } else {
            foreach ($chapterIds as $cid) {
                if (!isset($chapters[$cid])) continue;
                $ts = Topic::forChapter($cid);
                foreach ($ts ?: [null] as $t) {
                    $out[] = $target($chapters[$cid], $t);
                }
            }
        }
        // Ticked topics deleted since: the chapters themselves.
        if (!$out) {
            foreach ($chapters as $c) {
                $out[] = $target($c, null);
            }
        }
        return $out;
    }

    /**
     * What the next generator call writes: which chapter and topic, level
     * and type, and how many questions. Mix takes turns by the number of
     * calls so far, so a short run still covers the choices.
     */
    public static function slot(array $run): ?array
    {
        $targets = self::targets($run);
        if (!$targets) {
            return null;
        }
        $k = (int)$run['gen_calls'];
        $level = $run['difficulty'] === 'mix' ? self::LEVELS[$k % count(self::LEVELS)] : (string)$run['difficulty'];
        $types = array_keys(self::RUN_TYPES);
        $type = $run['question_type'] === 'mix' ? $types[$k % count($types)] : (string)$run['question_type'];
        $left = (int)$run['requested_count'] - (int)$run['saved_count'];
        // In a mix, a passage needs room for its three questions.
        if ($type === 'passage' && $run['question_type'] === 'mix' && $left < self::PASSAGE_SIZE) {
            $type = 'single';
        }
        return $targets[$k % count($targets)] + [
            'level' => $level,
            'type'  => $type,
            'n'     => $type === 'passage' ? max(1, min(self::PASSAGE_SIZE, $left)) : 1,
        ];
    }

    /** "2 medium questions on a passage, Kinematics — Projectile motion", for the page. */
    public static function describeSlot(array $s): string
    {
        $what = match ($s['type']) {
            'passage'   => 'a passage with ' . $s['n'] . ' ' . $s['level'] . ' question' . ($s['n'] === 1 ? '' : 's'),
            'numerical' => '1 ' . $s['level'] . ' numerical question',
            'multiple'  => '1 ' . $s['level'] . ' question with more than one correct option',
            'table'     => '1 ' . $s['level'] . ' question with a table',
            default     => '1 ' . $s['level'] . ' question with one correct option',
        };
        return $what . ' for ' . $s['chapter_name'] . ($s['topic_name'] ? ' — ' . $s['topic_name'] : '');
    }

    /** Chapters and topics of a run, for the runs list and the run's heading. */
    public static function runLabel(array $run): string
    {
        $names = array_values(array_unique(array_map(static fn($t) => $t['chapter_name'] . ($t['topic_name'] && $run['topic_ids'] ? ' — ' . $t['topic_name'] : ''), self::targets($run))));
        $label = count($names) > 3 ? implode(', ', array_slice($names, 0, 3)) . ' and ' . (count($names) - 3) . ' more' : implode(', ', $names);
        return $label . ($run['topic_ids'] ? '' : (Db::value('SELECT 1 FROM topics WHERE FIND_IN_SET(chapter_id, ?) LIMIT 1', [(string)($run['chapter_ids'] ?: $run['chapter_id'])]) ? ' (mix of topics)' : ''));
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

        $slot = self::slot($run);
        if ($slot === null) {
            Db::run("UPDATE ai_generation_runs SET status = 'failed', finished_at = NOW(), error_message = ? WHERE id = ?",
                ['The chapters of this run no longer exist.', $runId]);
            return self::progress($runId) + ['log' => []];
        }
        $slot['n'] = min($slot['n'], $left);
        $error = self::generate($run, $slot);
        $after = self::run($runId);
        $item = [
            'title'  => $slot['type'] === 'passage' ? 'New passage' : 'New question',
            'chapter'=> $slot['chapter_name'] . ($slot['topic_name'] ? ' — ' . $slot['topic_name'] : ''),
            'text'   => $slot['level'] . ', ' . strtolower(self::RUN_TYPES[$slot['type']]),
            'result' => match (true) {
                $error !== null => 'the writer did not answer',
                // No answer and no error: the writer ran out of time and was rested.
                (int)$after['gen_calls'] === (int)$run['gen_calls'] => 'the writer took too long; the next model takes over',
                default => ((int)$after['saved_count'] - $saved) . ' written, ' . ((int)$after['duplicate_count'] - (int)$run['duplicate_count']) . ' duplicate, '
                  . ((int)$after['failed_count'] - (int)$run['failed_count']) . ' failed',
            },
            'kind'   => $error !== null || (int)$after['gen_calls'] === (int)$run['gen_calls'] ? 'error' : 'fix',
        ];
        return self::progress($runId) + ['log' => [$item]] + ($error !== null ? ['message' => $error] : []);
    }

    /** A draft, for the page's "now" line and its list. */
    private static function describeDraft(int $id): array
    {
        $g = Db::one('SELECT g.id, g.question, c.name AS chapter, t.name AS topic FROM ai_gen_questions g JOIN chapters c ON c.id = g.chapter_id
                        LEFT JOIN topics t ON t.id = g.topic_id WHERE g.id = ?', [$id]);
        $t = trim(preg_replace('/\s+/u', ' ', RichText::plain((string)($g['question'] ?? ''))));
        return ['title' => 'Draft #' . $id, 'draft' => $id, 'chapter' => (string)($g['chapter'] ?? '') . (!empty($g['topic']) ? ' — ' . $g['topic'] : ''),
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
        $slot = (int)$run['requested_count'] > (int)$run['saved_count'] ? self::slot($run) : null;
        return $slot ? ['verb' => 'Writing', 'title' => '', 'chapter' => '', 'text' => self::describeSlot($slot)] : null;
    }

    // ---- generating ----------------------------------------------------------

    private const GEN_SYSTEM = <<<'TXT'
You are an experienced Indian {subject} teacher who writes original multiple-choice questions for {exam}.

Question types:
- "single correct": exactly 4 options, exactly one right.
- "multiple correct": exactly 4 options, two or three right, never all four.
- "numerical": no options. "options" and "correct" are [] and "answer" is the answer as a plain number, in the unit the question asks for (say the unit in the question). Prefer answers that are integers or have at most two decimal places.
- "with a table": single correct, and the data the student needs is in a table inside the question text: a line [[table]], then <table><tr><th>...</th></tr><tr><td>...</td></tr></table>, then a line [[/table]]. Only table, tr, th and td tags. The table must be needed to answer.
- "passage": "passage" holds a short paragraph (80 to 200 words) describing a physical situation or experiment with its data, and each question in "questions" is single correct and needs the passage to answer. For every other type "passage" is null.

Rules for every question:
- It must be on the topic asked for. A question mainly about another topic, even of the same chapter, is wrong.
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

Figures: draw one when the request says so, or when the question genuinely needs it; the question then refers to it ("in the figure shown"). Otherwise question_svg is null. solution_svg holds a figure only when the solution's working needs its own diagram; otherwise it is null. A figure is one SVG, written as a JSON string (escape its double quotes), and follows the figure rules given below.

Reply with JSON only, in exactly this shape:
{"passage":null,"questions":[{"question":"...","options":["...","...","...","..."],"correct":[1],"answer":null,"solution":"...","question_svg":null,"solution_svg":null,"subtopic":"..."}]}
"correct" lists the 1-based numbers of the right options; "answer" is null except for a numerical question.
TXT;

    private static function genSchema(): array
    {
        $nullableString = ['anyOf' => [['type' => 'string'], ['type' => 'null']]];
        return [
            'type' => 'object',
            'properties' => [
                'passage'   => $nullableString,
                'questions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'question'     => ['type' => 'string'],
                            'options'      => ['type' => 'array', 'items' => ['type' => 'string']],
                            'correct'      => ['type' => 'array', 'items' => ['type' => 'integer']],
                            'answer'       => ['anyOf' => [['type' => 'number'], ['type' => 'null']]],
                            'solution'     => ['type' => 'string'],
                            'question_svg' => $nullableString,
                            'solution_svg' => $nullableString,
                            'subtopic'     => ['type' => 'string'],
                        ],
                        'required' => ['question', 'options', 'correct', 'answer', 'solution', 'question_svg', 'solution_svg', 'subtopic'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['passage', 'questions'],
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
     * The part of the prompt that stays the same for every call of a run
     * on the same chapter, type and level: three examples and the bank's
     * existing questions. Chosen with the run's id as the seed, so it is
     * byte-for-byte the same each time and Claude's prompt cache can
     * serve it.
     */
    private static function chapterContext(array $run, array $slot): string
    {
        $cid = $slot['chapter_id'];
        $seed = (int)$run['id'];
        // A table or passage question is single correct underneath.
        $like = $slot['type'] === 'numerical' ? 'numerical' : ($slot['type'] === 'multiple' ? 'multiple' : 'single');
        $cols = 'question, option1, option2, option3, option4, correct_options, numerical_answer, question_type';
        $examples = Db::all(
            "SELECT $cols FROM questions
              WHERE chapter_id = ? AND difficulty = ? AND question_type = ? AND options_in_figure = 0 AND image IS NULL AND " . Question::bankSql() . "
              ORDER BY RAND($seed) LIMIT 3",
            [$cid, $slot['level'], $like]
        );
        if (count($examples) < 3) {
            $examples = array_merge($examples, Db::all(
                "SELECT $cols FROM questions
                  WHERE chapter_id = ? AND question_type IN ('single','multiple','numerical') AND options_in_figure = 0 AND image IS NULL AND " . Question::bankSql() . "
                  ORDER BY RAND($seed) LIMIT " . (3 - count($examples)),
                [$cid]
            ));
        }
        $stems = Db::all("SELECT question FROM questions WHERE chapter_id = ? AND " . Question::bankSql() . " ORDER BY RAND($seed) LIMIT 150", [$cid]);

        $out = 'Exam: ' . $slot['category'] . "\nSubject: " . $slot['subject'] . "\nChapter: " . $slot['chapter_name'] . "\n\n";
        $out .= "Example questions from this chapter, for style only. Do not copy them:\n";
        foreach ($examples as $i => $e) {
            $out .= ($i + 1) . '. ' . trim(RichText::plain((string)$e['question'])) . "\n";
            if ($e['question_type'] === 'numerical') {
                $out .= '   Answer: ' . rtrim(rtrim((string)$e['numerical_answer'], '0'), '.') . "\n";
                continue;
            }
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

    /**
     * One generator call: one question, or one passage with its questions.
     * Each is saved the moment the answer is read, so a model that hits
     * its limit on the next call loses nothing already written.
     *
     * @return string|null an error to show, when the call itself failed
     */
    private static function generate(array $run, array $slot): ?string
    {
        $started = microtime(true);
        $runId = (int)$run['id'];
        $type  = $slot['type'];
        $n     = $slot['n'];

        // The AI's own recent drafts for this chapter change after every
        // step, so they go in the request rather than the cached part.
        $recent = Db::all('SELECT question FROM ai_gen_questions WHERE chapter_id = ? ORDER BY id DESC LIMIT 60', [$slot['chapter_id']]);
        $user = 'Topic: ' . ($slot['topic_name'] ?? 'any topic of this chapter') . "\n"
            . 'Level: ' . $slot['level'] . "\n"
            . match ($type) {
                'passage'   => 'Write one new passage and exactly ' . $n . ' "single correct" questions on it.',
                'numerical' => 'Write exactly 1 new "numerical" question.',
                'multiple'  => 'Write exactly 1 new "multiple correct" question.',
                'table'     => 'Write exactly 1 new "with a table" question: single correct, its data in a table inside the question text.',
                default     => 'Write exactly 1 new "single correct" question.',
            } . "\n";
        if ($slot['topic_name'] !== null) {
            $user .= 'Every question must be on the topic "' . $slot['topic_name'] . '" of the chapter ' . $slot['chapter_name'] . ".\n";
        }
        if (!empty($run['extra_instruction'])) {
            $user .= 'Teacher\'s instruction: ' . $run['extra_instruction'] . "\n";
        }
        $user .= match ((int)$run['allow_figures']) {
            self::FIGURES_ALWAYS => "Every question must have a figure: draw it in question_svg and refer to it in the question.\n",
            self::FIGURES_NONE   => "Do not use figures: question_svg and solution_svg must be null.\n",
            default              => "Figures are allowed when a question genuinely needs one.\n",
        };
        if ($recent) {
            $user .= "\nAlso already written for this chapter (do not repeat these either):\n";
            foreach ($recent as $r) {
                $user .= '- ' . self::stem((string)$r['question']) . "\n";
            }
        }

        // The figure rules are long; a run without figures does not pay for them.
        $gen = Ai::fill(self::GEN_SYSTEM, $slot['subject'], Ai::exams($slot['category']));
        $system = (int)$run['allow_figures'] === self::FIGURES_NONE ? $gen : $gen . "\n\n" . self::FIGURE_RULES;
        $res = AiClient::call($run['gen_provider'], $run['gen_model'], $system, $user, [
            'json'       => true,
            'schema'     => self::genSchema(),
            'context'    => self::chapterContext($run, $slot),
            'max_tokens' => $type === 'passage' ? 2000 + 1800 * $n : 2500,
            'timeout'    => self::genTimeout(),
            'who'        => 'aigen:' . $run['gen_provider'],
        ]);
        Db::run('UPDATE ai_generation_runs SET input_tokens = input_tokens + ?, output_tokens = output_tokens + ? WHERE id = ?',
            [$res['input_tokens'], $res['output_tokens'], $runId]);

        // A writer that thinks past the time limit is likely to do it again:
        // rest it and let the next step use a backup, without pausing the run.
        $slowModel = (string)($res['model'] ?? $run['gen_model']);
        if (!empty($res['timeout']) && count(AiClient::usableChain($run['gen_provider'], $run['gen_model'])) > 1) {
            AiClient::pause($run['gen_provider'], $slowModel, self::SLOW_REST);
            error_log(sprintf('AI generator: %s/%s took too long; resting it for %d minutes and trying the next model.',
                $run['gen_provider'], $slowModel, self::SLOW_REST / 60));
            return null;
        }

        if (!$res['ok'] && $res['json'] === null && $res['text'] === '') {
            // Nothing came back at all (key, network, busy). Nothing is
            // counted, so the run can simply be tried again, on the same slot.
            Db::run('UPDATE ai_generation_runs SET error_message = ? WHERE id = ?', [$res['error'], $runId]);
            return $res['error'];
        }
        AiClient::countItems('aigen-items', $n);
        Db::run('UPDATE ai_generation_runs SET gen_calls = gen_calls + 1, error_message = NULL WHERE id = ?', [$runId]);
        $count = static fn(string $col, int $by) => $by > 0
            ? Db::run("UPDATE ai_generation_runs SET $col = $col + ? WHERE id = ?", [$by, $runId]) : null;

        $items = is_array($res['json']['questions'] ?? null) ? $res['json']['questions'] : null;
        $passage = null;
        if ($items !== null && $type === 'passage') {
            $passage = self::validPassage($res['json']['passage'] ?? null);
        }
        if ($items === null || ($type === 'passage' && $passage === null)) {
            // An answer that was not the JSON asked for: every slot asked
            // for is spent, so a model that keeps doing it cannot loop.
            $count('failed_count', $n);
            Db::run('UPDATE ai_generation_runs SET error_message = ? WHERE id = ?',
                ['The generator\'s answer could not be read (' . ($res['error'] ?? ($items === null ? 'not the expected JSON' : 'no usable passage')) . ').', $runId]);
            return null;
        }

        $pool = self::chapterPool($slot['chapter_id']);
        $group = null;
        foreach (array_slice($items, 0, $n) as $item) {
            $item = is_array($item) ? $item : [];
            self::settleFigures($run, $slot, $item, $passage, $started);
            $outcome = self::saveItem($run, $slot, $item, $pool, $passage, $group);
            $count(match ($outcome) { 'saved' => 'saved_count', 'duplicate' => 'duplicate_count', default => 'failed_count' }, 1);
        }
        // Fewer items than asked for: the missing ones are failures.
        $count('failed_count', max(0, $n - count($items)));
        return null;
    }

    /**
     * Turn the figures in a freshly written item into usable SVG before it
     * is checked: a circuit description is drawn by CircuitDrawer; one that
     * is refused, or a circuit the model drew as SVG itself, goes back to
     * the model once with the reason. A figure still unusable is dropped
     * with a note (and, when every question must have one, the question
     * fails). The second ask is skipped if the step is already long.
     */
    private static function settleFigures(array $run, array $slot, array &$item, ?string $passage, float $started): void
    {
        if ((int)$run['allow_figures'] === self::FIGURES_NONE) {
            return;
        }
        foreach (['question_svg' => 'question', 'solution_svg' => 'solution'] as $f => $which) {
            $raw = trim(is_string($item[$f] ?? null) ? $item[$f] : (is_array($item[$f] ?? null) ? (string)json_encode($item[$f]) : ''));
            if ($raw === '' || strtolower($raw) === 'null') {
                continue;
            }
            $text = ($passage ?? '') . ' ' . (string)($item['question'] ?? '') . ' ' . implode(' ', array_filter((array)($item['options'] ?? []), 'is_scalar'))
                . ($which === 'solution' ? ' ' . (string)($item['solution'] ?? '') : '');
            $circuit = self::isCircuitQuestion($text, $slot['subject']);
            $answer = str_starts_with($raw, '{') || str_starts_with($raw, '[') ? json_decode($raw, true) : ['svg' => $raw];
            $answer = is_array($answer) ? (array_is_list($answer) ? ['circuit' => $answer] : $answer) : ['circuit' => 'unreadable'];
            [$svg, $why] = self::figureFrom($answer, $circuit, $text);
            if ($svg === null && microtime(true) - $started < 45) {
                $user = 'Subject: ' . $slot['subject'] . "\nChapter: " . $slot['chapter_name'] . ($slot['topic_name'] ? "\nTopic: " . $slot['topic_name'] : '') . "\n"
                    . ($passage ? "Passage:\n" . $passage . "\n" : '') . "Question:\n" . (string)($item['question'] ?? '') . "\n";
                foreach (array_values((array)($item['options'] ?? [])) as $i => $o) {
                    $user .= '(' . option_letter($i + 1) . ') ' . (is_scalar($o) ? (string)$o : '') . "\n";
                }
                $user .= ($which === 'solution' ? "Solution:\n" . (string)($item['solution'] ?? '') . "\n\nDraw the figure for the solution.\n" : "\nDraw the figure for the question.\n")
                    . ($circuit ? "This figure is a circuit: describe it with {\"circuit\":[...]}, do not draw it in SVG.\n" : '');
                $figureSystem = Ai::fill(self::FIGURE_SYSTEM, $slot['subject'], Ai::exams($slot['category'])) . "\n\n" . self::FIGURE_RULES;
                [$svg, $why, $last] = self::figureAgain($run['gen_provider'], $run['gen_model'], $figureSystem, $user, $answer, (string)$why, $circuit, $text);
                // A second correction only while the step still has time.
                if ($svg === null && microtime(true) - $started < 45) {
                    [$svg, $why] = self::figureAgain($run['gen_provider'], $run['gen_model'], $figureSystem, $user, $last, (string)$why, $circuit, $text);
                }
            }
            if ($svg !== null) {
                $item[$f] = $svg;
            } else {
                $item[$f] = null;
                $item['_figure_notes'][] = ucfirst($which) . ' figure dropped: ' . $why . '. Use "Draw a figure with AI" to draw it.';
            }
        }
    }

    /** A passage as the generator wrote it, cleaned, or null when it is not usable. */
    private static function validPassage(mixed $text): ?string
    {
        $p = is_string($text) ? RichText::cleanForSave(normalize_latex(trim($text))) : '';
        if ($p === '' || mb_strlen($p) > 6000 || str_word_count(RichText::plain($p)) < 25
            || preg_match_all('/(?<!\\\\)\$/', $p) % 2 !== 0) {
            return null;
        }
        return $p;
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
        foreach (Db::all('SELECT id, question, fingerprint, skeleton_fingerprint FROM questions WHERE chapter_id = ? AND ' . Question::bankSql(), [$chapterId]) as $r) {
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
     * @param string $type a run type: single, multiple, numerical, passage or table
     * @return array{0:?array,1:string[],2:string[]} cleaned item or null, errors, notes for a person
     */
    public static function validateItem(array $item, string $type, bool|int $figures = self::FIGURES_AUTO): array
    {
        $figures = $figures === true ? self::FIGURES_AUTO : ($figures === false ? self::FIGURES_NONE : $figures);
        $err = [];
        $notes = [];
        // Tables are rebuilt from the allowlist here, before anything reads them.
        $q = RichText::cleanForSave(normalize_latex(trim((string)($item['question'] ?? ''))));
        $sol = RichText::cleanForSave(normalize_latex(trim((string)($item['solution'] ?? ''))));
        $numerical = $type === 'numerical';
        $opts = !$numerical && is_array($item['options'] ?? null) ? array_values($item['options']) : [];

        if ($q === '') $err[] = 'empty question';
        if (mb_strlen($q) > ($type === 'table' ? 6000 : 2000)) $err[] = 'question too long';
        if ($sol === '') $err[] = 'no solution';
        if (mb_strlen($sol) > 4000) $err[] = 'solution too long';
        if (!$numerical && count($opts) !== 4) $err[] = 'not exactly 4 options';
        if ($type === 'table') {
            $tables = RichText::tables($q);
            if (!$tables || in_array(null, $tables, true)) $err[] = 'no usable table in the question';
        }

        $answer = null;
        if ($numerical) {
            $a = $item['answer'] ?? null;
            $a = is_string($a) ? str_replace([',', ' '], '', trim($a)) : $a;
            if (!is_numeric($a) || !is_finite((float)$a) || abs((float)$a) >= 1e12) {
                $err[] = 'numerical answer is not a number';
            } else {
                $answer = (float)$a;
            }
        }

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
        foreach ($numerical ? [] : (array)($item['correct'] ?? []) as $c) {
            if (!is_numeric($c) || (int)$c < 1 || (int)$c > 4) {
                $err[] = 'answer key outside 1 to 4';
                break;
            }
            $correct[(int)$c] = true;
        }
        $correct = array_keys($correct);
        sort($correct);
        if (in_array($type, ['single', 'passage', 'table'], true) && count($correct) !== 1) $err[] = 'single correct needs exactly one answer';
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
            // A circuit comes as a description and is drawn here (CircuitDrawer).
            $why = null;
            $c = $figures === self::FIGURES_NONE ? null
                : (str_starts_with($raw, '{') || str_starts_with($raw, '[') ? CircuitDrawer::render($raw, $why) : SvgSanitizer::clean($raw));
            if ($c === null) {
                $notes[] = $figures !== self::FIGURES_NONE
                    ? 'Figure removed: ' . ($why !== null ? 'the circuit could not be drawn (' . $why . ')' : 'it could not be read or made safe') . '. Use "Draw a figure with AI" to draw it again.'
                    : 'Figure removed: figures were not allowed in this run.';
                if ($figures !== self::FIGURES_NONE) {
                    // The drawing itself is question content, not personal data: kept short for finding out why.
                    error_log('AI generator figure dropped (' . $f . '): ' . mb_substr(preg_replace('/\s+/u', ' ', $raw), 0, 300));
                }
            } else {
                $svg[$f] = $c;
            }
        }
        if ($figures === self::FIGURES_ALWAYS && $svg['question_svg'] === null) {
            $err[] = 'a figure was asked for and none came that could be used';
        }

        if ($err) {
            return [null, array_values(array_unique($err)), $notes];
        }
        return [[
            'question' => $q,
            'options'  => $numerical ? ['', '', '', ''] : $clean,
            'correct'  => $correct,
            'answer'   => $answer,
            'solution' => $sol,
            'question_svg' => $svg['question_svg'],
            'solution_svg' => $svg['solution_svg'],
        ], [], $notes];
    }

    /**
     * Check and store one item. The questions of a passage share $group,
     * the id of the first of them.
     *
     * @return string 'saved', 'duplicate' or 'failed'
     */
    private static function saveItem(array $run, array $slot, array $item, array &$pool, ?string $passage, ?int &$group): string
    {
        [$clean, $errors, $notes] = self::validateItem($item, $slot['type'], (int)$run['allow_figures']);
        if ($clean === null) {
            error_log('AI generator item dropped (run ' . $run['id'] . '): ' . implode('; ', array_merge($errors, (array)($item['_figure_notes'] ?? []))));
            return 'failed';
        }
        $notes = array_merge($notes, array_map('strval', (array)($item['_figure_notes'] ?? [])));
        unset($item['_figure_notes']);

        // A passage question leans on its passage ("Find the speed."), so
        // it is compared together with the passage, not on its own.
        $compare = $passage !== null ? $passage . "\n" . $clean['question'] : $clean['question'];
        $fp = question_fingerprint($compare);
        $sk = QuestionMatch::skeletonFingerprint($compare);
        if (isset($pool['fp'][$fp]) || isset($pool['sk'][$sk])) {
            return 'duplicate';
        }
        $grams = QuestionMatch::grams(QuestionMatch::skeletonText($compare));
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
            'chapter_id'           => $slot['chapter_id'],
            'topic_id'             => $slot['topic_id'],
            'category'             => $slot['category'],
            'question_type'        => $slot['type'] === 'table' ? 'single' : $slot['type'],
            'question'             => $clean['question'],
            'question_svg'         => $clean['question_svg'],
            'option1'              => $clean['options'][0],
            'option2'              => $clean['options'][1],
            'option3'              => $clean['options'][2],
            'option4'              => $clean['options'][3],
            'correct_options'      => $clean['correct'] ? implode(',', $clean['correct']) : null,
            'numerical_answer'     => $clean['answer'],
            'passage_group'        => $group,
            'passage'              => $passage,
            'difficulty'           => $slot['level'],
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
        if ($passage !== null && $group === null) {
            $group = $id;
            Db::update('ai_gen_questions', ['passage_group' => $id], 'id = ?', [$id]);
        }

        // Later items in the same batch must not repeat this one either.
        $pool['fp'][$fp] = ['ai_gen_questions', $id];
        $pool['sk'][$sk] = ['ai_gen_questions', $id];
        $pool['grams'][] = ['ai_gen_questions', $id, $grams];
        return 'saved';
    }

    // ---- reviewing -------------------------------------------------------------

    private const REVIEW_SYSTEM = <<<'TXT'
You check {subject} multiple-choice questions for {exam}. You are not told the answer key.

1. Solve the question yourself, independently, and give the numbers of the options you find correct in "my_answer" (1-based). For a numerical question, "my_answer" is [the number].
2. Say whether it can be solved from what is given ("solvable").
3. List real problems in "issues", each with a type: answer (no option or more than one option is right for a single-correct question, or the options do not match the physics), ambiguity, physics, latex, language, figure, difficulty, topic (when a topic is given and the question is mainly about something else), or other. An empty list when there is nothing wrong.
4. "cosmetic_fixes": corrected question, options and solution text, but ONLY LaTeX syntax, spelling, grammar, spacing and unit formatting. Never change a number, a word that changes the meaning, the order of the options, or the answer. Return null for any field you would not change.
5. "suggested_difficulty": easy (one concept, direct formula), medium (two steps or concepts) or hard (several concepts, not obvious).
6. "figure_matches_text": when there is a figure, whether its labels and numbers match the question exactly AND it is drawn the way a textbook of the subject draws it: standard symbols (a resistor is a zigzag, never a rectangle; a cell is a long and a short line), every circuit component joined into the wire at both ends with no wire running past it or ending in mid-air, labels clear of lines. If not, say false and add an issue of type figure saying what is wrong. null when there is no figure.

Reply with JSON only, in exactly this shape:
{"my_answer":[1],"solvable":true,"issues":[{"type":"answer","detail":"..."}],"cosmetic_fixes":{"question":null,"options":null,"solution":null},"suggested_difficulty":"medium","figure_matches_text":null}
TXT;

    /**
     * The reviewer's view of one question: never the key, never a solution.
     *
     * @param array $q a row shaped like ai_gen_questions or questions
     * @return array{0:string,1:array} prompt text, image parts
     */
    private static function reviewPrompt(array $q, ?string $chapterName, ?string $passage, ?string $svg, ?string $topic = null): array
    {
        $types = ['single' => 'single correct (exactly one option is right)', 'multiple' => 'multiple correct (one or more options are right)',
                  'passage' => 'passage based, options as below', 'numerical' => 'numerical answer (give the number in my_answer as [value])'];
        $text = 'Chapter: ' . ($chapterName ?? 'unknown') . ($topic !== null ? "\nTopic it must be on: " . $topic : '')
              . "\nType: " . ($types[$q['question_type']] ?? $q['question_type'])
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
     * Ask the reviewer about one question and judge its answer. Also used
     * by the teacher's AI DPP (lib/Dpp.php), which keeps only the verdict.
     *
     * @return array{status:string,answer:?string,agrees:?bool,issues:array,fixes:array,difficulty:?string,in:int,out:int,model:string}
     *   fixes are [field => [before, after]] that passed the guard
     */
    public static function judge(array $q, ?string $chapterName, ?string $passage, ?string $svg, string $who, ?string $topic = null): array
    {
        [$rp, $rm] = self::reviewerModel();
        [$prompt, $images] = self::reviewPrompt($q, $chapterName, $passage, $svg, $topic);
        $res = AiClient::call($rp, $rm, Ai::fill(self::REVIEW_SYSTEM, ...Ai::context($q)), $prompt, [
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
        $newOpts = $q['question_type'] !== 'numerical' && is_array($cf['options'] ?? null) ? array_values($cf['options']) : null;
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
        $q = Db::one('SELECT g.*, c.name AS chapter_name, t.name AS topic_name FROM ai_gen_questions g JOIN chapters c ON c.id = g.chapter_id
                        LEFT JOIN topics t ON t.id = g.topic_id WHERE g.id = ?', [$id]);
        if (!$q || in_array($q['status'], ['approved', 'rejected'], true)) {
            return;
        }
        $r = self::judge($q, $q['chapter_name'], $q['passage'] ?: null, $q['question_svg'] ?: null, 'aireview', $q['topic_name'] ?: null);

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
            $compare = ($q['passage'] ? $q['passage'] . "\n" : '') . $r['fixes']['question'][1];
            $row['fingerprint'] = question_fingerprint($compare);
            $row['skeleton_fingerprint'] = QuestionMatch::skeletonFingerprint($compare);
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

    // ---- drawing a figure again -------------------------------------------------

    private const FIGURE_SYSTEM = <<<'TXT'
You draw figures for science multiple-choice questions for {exam}, as SVG, following the figure rules below.
Read what you are given and draw the one figure asked for: the diagram the question describes or refers to, or, for a solution, the diagram its working uses (forces on a body, a ray diagram, a circuit, a graph, a structure). Every label, number, unit and angle must match the text exactly; leave out anything the text does not give, and never show the answer in a question's figure.
Reply with JSON only: {"svg":"<svg ...>...</svg>"}, or for a circuit {"circuit":[...]} as the figure rules describe.
TXT;

    /**
     * How a figure is drawn: the SVG the sanitizer keeps, and the way
     * Indian school textbooks draw each kind of science diagram. Sent with
     * the writer's prompt and with "Draw a figure with AI".
     */
    private const FIGURE_RULES = <<<'TXT'
FIGURE RULES
A figure is a science diagram, drawn the way NCERT textbooks and JEE/NEET papers draw it for the subject given. Before writing the SVG, work out every part of the drawing, where it sits and what it joins; draw it; then check the drawing against these rules and correct it.

The SVG:
- <svg viewBox="0 0 W H" width="W" height="H"> with W and H between 200 and 480.
- Only these elements: g, path, line, polyline, polygon, rect, circle, ellipse, text, tspan, defs, marker. No style, class, script, image, link, foreignObject or CSS.
- Black strokes (stroke="#000", stroke-width 1.5 to 2), fill="none" or white; a solid black fill only for small arrowheads and dots.
- Arrows: one <marker id="arrow"> inside <defs>, used as marker-end="url(#arrow)".
- Text: font-family="sans-serif", font-size 12 to 14, every label and number exactly as in the text, kept inside the viewBox.
- Text in an SVG is plain text, never LaTeX: no $, no \vec, \theta or any backslash command. Write a vector as its letter followed by U+20D7 (v⃗), symbols as the characters themselves (θ, °, μ, Ω, →, ²), a subscript as <tspan dy="4" font-size="10">1</tspan>. Never HTML entities such as &theta; or &deg;. Inside text write & as &amp; and < as &lt;.
- Layout: no label may touch a line, an arrow or another label; keep it at least 8 units clear. Put a vector's label beside its arrowhead, not on the shaft; an angle's label just outside its arc; axis labels past the ends of the axes. Leave 20 units of empty margin inside the viewBox, and make the drawing big enough to fill it.
- Under 6 KB.

Circuits: never draw a circuit in SVG. Describe it, and it is drawn for you with textbook symbols. In place of the SVG give {"circuit":[...]} (for a question's figure, that JSON as the question_svg string). Each element is one of:
  {"kind":"wire","from":[c,r],"to":[c,r]}
  {"kind":K,"from":[c,r],"to":[c,r],"label":"R₁ = 6 Ω"} with K one of resistor, rheostat, capacitor, inductor, bulb, ammeter, voltmeter, galvanometer, switch (open), switch_closed
  {"kind":"cell" or "battery","from":[c,r],"to":[c,r],"label":"12 V"}, its positive terminal facing "from"
  {"kind":"resistance_wire","from":[c,r],"to":[c,r]}: the uniform wire of a potentiometer or metre bridge, drawn thick
  {"kind":"jockey","from":[c,r],"to":[c,r]}: a sliding contact; "to" is the point it touches on a resistance wire (or a resistor), which may be part-way along it
  {"kind":"terminal","at":[c,r],"label":"A"}
- Use the kind the text names: a capacitor is "capacitor" (a label in μF), never "resistor".
- A voltmeter (or anything "across" a part) is its own branch: a piece from one end of that part, out to the side and back to its other end, parallel to it. Never join a part's two ends by wire alone: that shorts it, and the description is sent back.
- Two branches of two resistors each with a resistor joining their midpoints is a bridge: draw it as the Wheatstone example below, the joining resistor in place of the galvanometer.
- [c,r] is a grid point: column c from 0 to 8, row r from 0 to 6 (whole or half numbers). Every element is a straight piece between two points: along a row, down a column, or slanting where the textbook drawing slants. A component piece is at least one whole step long; it sits in the middle of its piece, with wire on either side.
- A component IS the wire on its stretch: never also lay a wire along the same stretch. Pieces meet only at their ends; junction dots are added for you. No two pieces may share a stretch or cross between grid points (route a wire round the outside instead), no wire may meet the middle of a component, and every point used must join at least two pieces unless it is a terminal.
- Before answering, go through the pieces and check each rule; a description that breaks one is sent back to you with the reason.
- Wheatstone bridge, the cell taken round below so it crosses nothing:
  {"circuit":[{"kind":"resistor","from":[0,2],"to":[2,0],"label":"P"},{"kind":"resistor","from":[2,0],"to":[4,2],"label":"Q"},{"kind":"resistor","from":[0,2],"to":[2,4],"label":"R","label_side":"below"},{"kind":"resistor","from":[2,4],"to":[4,2],"label":"S","label_side":"below"},{"kind":"galvanometer","from":[2,0],"to":[2,4]},{"kind":"wire","from":[0,2],"to":[0,5]},{"kind":"cell","from":[0,5],"to":[4,5],"label":"2 V","label_side":"below"},{"kind":"wire","from":[4,5],"to":[4,2]}]}
- Potentiometer: the wire AB along a row, the driver cell and rheostat above it, the cell under test and galvanometer below, the jockey touching AB:
  {"circuit":[{"kind":"terminal","at":[0,2],"label":"A"},{"kind":"terminal","at":[6,2],"label":"B"},{"kind":"resistance_wire","from":[0,2],"to":[6,2]},{"kind":"wire","from":[0,2],"to":[0,0]},{"kind":"cell","from":[0,0],"to":[3,0],"label":"4 V"},{"kind":"rheostat","from":[3,0],"to":[6,0],"label":"Rh"},{"kind":"wire","from":[6,0],"to":[6,2]},{"kind":"wire","from":[0,2],"to":[0,4]},{"kind":"cell","from":[0,4],"to":[2,4],"label":"E","label_side":"below"},{"kind":"galvanometer","from":[2,4],"to":[4,4]},{"kind":"wire","from":[4,4],"to":[4,3]},{"kind":"jockey","from":[4,3],"to":[4,2]}]}
- Add "label_side":"below" (or "left" for an upright piece) to move a label to the other side. Labels are plain text: R₁, 6 Ω, 12 V.
- Example: R₁ and R₂ in parallel, then R₃ in series, across a 12 V cell:
  {"circuit":[{"kind":"resistor","from":[1,0],"to":[3,0],"label":"R₁"},{"kind":"wire","from":[1,0],"to":[1,1]},{"kind":"resistor","from":[1,1],"to":[3,1],"label":"R₂","label_side":"below"},{"kind":"wire","from":[3,1],"to":[3,0]},{"kind":"resistor","from":[3,0],"to":[5,0],"label":"R₃"},{"kind":"wire","from":[5,0],"to":[5,2]},{"kind":"wire","from":[5,2],"to":[3,2]},{"kind":"cell","from":[3,2],"to":[2,2],"label":"E = 12 V","label_side":"below"},{"kind":"wire","from":[2,2],"to":[0,2]},{"kind":"wire","from":[0,2],"to":[0,0]},{"kind":"wire","from":[0,0],"to":[1,0]}]}

Optics: the principal axis as a dashed line (stroke-dasharray="4 3"); a convex lens as a tall thin vertical double-headed arrow, a concave lens with the arrowheads turned inward; a mirror as a line or an arc with short hatch lines on its back; rays as straight lines with an arrowhead in the direction of travel; the object as an upright arrow standing on the axis; F, 2F and C marked on the axis.
Mechanics: a block as a rectangle; ground, walls and ceilings as a line with short slanted hatch lines on the far side; an incline as a right triangle with its angle shown by an arc at the base; a pulley as a circle with a centre dot, held to its support by a line; strings as straight lines from edge to edge; a spring as a zigzag; forces as arrows starting at the point where they act.
Graphs: two axes with arrowheads, each labelled with its quantity and unit; the curve as one smooth path; key points marked, with dashed guide lines to the axes.
Chemistry: structural formulas with bonds as lines (a double bond as two parallel lines, a triple bond as three) and atoms as their symbols; benzene as a hexagon with a circle inside or with alternating double bonds; apparatus as simple outlines.
Biology: clean outline drawings, with each label outside the drawing joined to its part by a straight leader line.
TXT;

    /**
     * Ask the writer model for the figure of a draft's question or its
     * solution, from the text as it now stands ($text may carry the
     * person's unsaved edits). Nothing is stored: the cleaned SVG goes
     * back to the page, and is saved only when the person saves the draft.
     *
     * @param string $which 'question' or 'solution'
     * @param array<string,string> $text question, solution, passage, option1..4 to use instead of the stored ones
     * @return string the cleaned SVG
     * @throws RuntimeException with a message safe to show
     */
    public static function drawFigure(int $id, string $which, array $text = []): string
    {
        $g = Db::one('SELECT g.*, c.name AS chapter_name, t.name AS topic_name FROM ai_gen_questions g JOIN chapters c ON c.id = g.chapter_id
                        LEFT JOIN topics t ON t.id = g.topic_id WHERE g.id = ?', [$id]);
        if (!$g || !in_array($g['status'], ['draft', 'needs_attention'], true)) {
            throw new RuntimeException('Only a draft that is not yet approved or rejected can have its figure drawn here.');
        }
        $which = $which === 'solution' ? 'solution' : 'question';
        $fields = [];
        foreach (['passage', 'question', 'solution', 'option1', 'option2', 'option3', 'option4'] as $k) {
            $fields[$k] = trim(is_string($text[$k] ?? null) ? $text[$k] : (string)($g[$k] ?? ''));
        }
        return self::drawFor($g, $fields, $which, (string)($g[$which . '_svg'] ?? ''), '', 'aifigure');
    }

    /**
     * Draw the figure of a question or its solution from its text, with
     * the writer model and the figure rules. Shared by a draft's "Draw a
     * figure with AI" and the fixer's "Draw new figure" for a bank
     * question. Nothing is stored here.
     *
     * @param array $row chapter_id, question_type, numerical_answer, and chapter_name / topic_name when known
     * @param array<string,string> $fields passage, question, solution, option1..4
     * @param string $old the current figure's SVG, when it is one and is said to be wrong
     * @param string $hint what a reviewer says is wrong with the figure, or missing
     * @return string the cleaned SVG
     * @throws RuntimeException with a message safe to show
     */
    public static function drawFor(array $row, array $fields, string $which, string $old, string $hint, string $who): string
    {
        $field = static fn(string $k): string => trim((string)($fields[$k] ?? ''));
        [$provider, $model] = self::generatorModel();
        if (Ai::apiKey($provider) === null) {
            throw new RuntimeException('There is no API key for ' . Ai::PROVIDERS[$provider]['label'] . '. The super admin adds it under AI helpers.');
        }

        $n = 0;
        [$subject, $exams] = Ai::context($row);
        $figureSystem = Ai::fill(self::FIGURE_SYSTEM, $subject, $exams) . "\n\n" . self::FIGURE_RULES;
        $user = 'Subject: ' . $subject . "\nChapter: " . ($row['chapter_name'] ?? '') . (!empty($row['topic_name']) ? "\nTopic: " . $row['topic_name'] : '') . "\n";
        if ($field('passage') !== '') {
            $user .= "Passage:\n" . RichText::forAi($field('passage'), $n) . "\n";
        }
        $user .= "Question:\n" . RichText::forAi($field('question'), $n) . "\n";
        if (($row['question_type'] ?? '') === 'numerical') {
            $user .= 'Answer: ' . (string)(float)($row['numerical_answer'] ?? 0) . "\n";
        } else {
            for ($o = 1; $o <= 4; $o++) {
                $user .= '(' . option_letter($o) . ') ' . $field("option$o") . "\n";
            }
        }
        if ($which === 'solution') {
            $user .= "Solution:\n" . RichText::forAi($field('solution'), $n) . "\n\nDraw the figure for the solution.\n";
        } else {
            $user .= "\nDraw the figure for the question.\n";
        }
        if ($hint !== '') {
            $user .= 'A reviewer says about the figure: ' . mb_substr($hint, 0, 500) . "\n";
        }
        if ($old !== '') {
            $user .= "The current figure is wrong; draw it again from the text, not from this:\n" . $old . "\n";
        }

        $known = $field('passage') . ' ' . $field('question') . ' ' . ($which === 'solution' ? $field('solution') : '');
        for ($o = 1; $o <= 4; $o++) {
            $known .= ' ' . $field("option$o");
        }
        $circuit = self::isCircuitQuestion($known, $subject);
        if ($circuit) {
            $user .= "This figure is a circuit: describe it with {\"circuit\":[...]}, do not draw it in SVG.\n";
        }
        $res = AiClient::call($provider, $model, $figureSystem, $user, [
            'json' => true, 'max_tokens' => 4000, 'timeout' => self::genTimeout(), 'who' => $who . ':' . $provider,
        ]);
        if (!$res['ok'] || !is_array($res['json'])) {
            throw new RuntimeException('The AI did not draw a figure (' . ($res['error'] ?? 'no drawing in its answer') . '). Try again.');
        }
        [$svg, $why] = self::figureFrom($res['json'], $circuit, $known);
        // Up to twice more, told exactly what was wrong: most refusals are
        // one bad piece. A person is waiting, so it stops there.
        $last = $res['json'];
        for ($round = 0; $svg === null && $round < 2; $round++) {
            [$svg, $why, $last] = self::figureAgain($provider, $model, $figureSystem, $user, $last, (string)$why, $circuit, $known);
        }
        if ($svg === null) {
            throw new RuntimeException('The AI\'s figure could not be used (' . $why . '), even after being told what was wrong. Try again.');
        }
        return $svg;
    }

    /**
     * Whether a figure for this text is a circuit, which must come as a
     * description for CircuitDrawer and never as the model's own SVG. Not
     * in Biology, where a cell is a cell.
     */
    public static function isCircuitQuestion(string $text, string $subject = 'Physics'): bool
    {
        if (stripos($subject, 'bio') !== false) {
            return false;
        }
        $t = RichText::plain($text);
        return preg_match('/\b(resistors?|resistances?|circuits?|cells?|batter(?:y|ies)|e\.?m\.?f|capacitors?|ammeter|voltmeter|galvanometer|wheatstone|potentiometer|metre bridge|meter bridge|kirchhoff\'?s?|rheostat|inductors?|terminal voltage)\b/i', $t) === 1
            || preg_match('/Ω|\\\\Omega/u', $text) === 1;
    }

    /**
     * The usable figure in a model's answer ({"svg":...} or {"circuit":...}),
     * or null and why not, in words the model can act on.
     *
     * @return array{0:?string,1:?string}
     */
    private static function figureFrom(array $answer, bool $circuit, string $text = ''): array
    {
        if (isset($answer['circuit'])) {
            $why = null;
            $svg = CircuitDrawer::render($answer['circuit'], $why);
            if ($svg === null) {
                return [null, 'the circuit description was refused: ' . $why];
            }
            // Written in the same breath as the question, a circuit's values
            // sometimes differ from the question's own: every number on a
            // label must be one the text gives.
            $wrong = $text !== '' ? self::labelsNotInText($answer['circuit'], $text) : [];
            return $wrong
                ? [null, 'the figure\'s labels ' . implode(', ', array_map(static fn($l) => '"' . $l . '"', $wrong))
                    . ' use values the question does not give; label each part with exactly the value the question gives it']
                : [$svg, null];
        }
        if ($circuit) {
            return [null, 'this figure is a circuit, so it must be a {"circuit":[...]} description, not SVG'];
        }
        $svg = SvgSanitizer::clean((string)($answer['svg'] ?? ''));
        return $svg === null ? [null, 'the SVG could not be read or made safe'] : [$svg, null];
    }

    /**
     * Circuit labels carrying a number the text does not contain. Subscripts
     * (R₁) are not digits, so only values are compared: "R₃ = 4 Ω" against
     * a question that says $R_3 = 6\,\Omega$ is caught.
     *
     * @return string[] the offending labels
     */
    public static function labelsNotInText(mixed $circuit, string $text): array
    {
        $num = static fn(string $s): array => array_map('floatval', preg_match_all('/\d+(?:\.\d+)?/', $s, $m) ? $m[0] : []);
        $given = $num($text);
        $list = is_array($circuit) && isset($circuit['circuit']) ? $circuit['circuit'] : $circuit;
        $bad = [];
        foreach (is_array($list) ? $list : [] as $el) {
            $label = is_array($el) && is_scalar($el['label'] ?? null) ? SvgSanitizer::latexToText((string)$el['label']) : '';
            foreach ($num($label) as $v) {
                if (!in_array($v, $given, true)) {
                    $bad[] = $label;
                    break;
                }
            }
        }
        return array_values(array_unique($bad));
    }

    /**
     * Ask once more, saying what was wrong with the last answer.
     *
     * @return array{0:?string,1:?string,2:mixed} figure or null, why not, this answer
     */
    private static function figureAgain(string $provider, string $model, string $system, string $user, mixed $last, string $why, bool $circuit, string $text = ''): array
    {
        // Question content only, never a key: kept short, for finding out why.
        error_log('AI figure sent back: ' . $why . ' — ' . mb_substr((string)json_encode($last, JSON_UNESCAPED_UNICODE), 0, 1500));
        $again = $user . "\nYour last answer could not be used: " . $why . ".\n"
            . ($circuit ? 'Send a corrected {"circuit":[...]} that keeps every rule in the figure rules.' : 'Send the figure again, keeping every rule in the figure rules.')
            . "\nYour last answer was:\n" . mb_substr((string)json_encode($last, JSON_UNESCAPED_UNICODE), 0, 6000) . "\n";
        $res = AiClient::call($provider, $model, $system, $again, [
            'json' => true, 'max_tokens' => 4000, 'timeout' => self::genTimeout(), 'who' => 'aifigure:' . $provider,
        ]);
        if (!$res['ok'] || !is_array($res['json'])) {
            return [null, 'no answer when asked again (' . ($res['error'] ?? 'not JSON') . ')', $last];
        }
        return [...self::figureFrom($res['json'], $circuit, $text), $res['json']];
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
        $isPassage = $g['question_type'] === 'passage';
        // A passage question alone ("Find the speed.") matches other
        // passages' questions; it was compared with its passage when written.
        $dup = $isPassage ? null : Db::value('SELECT id FROM questions WHERE chapter_id = ? AND (fingerprint = ? OR skeleton_fingerprint = ?) AND ' . Question::bankSql() . ' LIMIT 1',
            [(int)$g['chapter_id'], $fp, $sk]);
        if ($dup) {
            throw new RuntimeException('The bank already has this question (or one with only the numbers changed): #' . $dup . '.');
        }
        if ($isPassage && trim((string)$g['passage']) === '') {
            throw new RuntimeException('This passage question has lost its passage. Reject it.');
        }
        $numerical = $g['question_type'] === 'numerical';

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
            $passageId = null;
            $passageOrder = 0;
            if ($isPassage) {
                // The first question of a passage to be approved puts the
                // passage in the bank; the others join it there.
                $group = (int)($g['passage_group'] ?: $g['id']);
                $passageId = Db::value(
                    'SELECT q.passage_id FROM ai_gen_questions g JOIN questions q ON q.id = g.approved_question_id
                      WHERE g.passage_group = ? AND q.passage_id IS NOT NULL LIMIT 1', [$group]);
                if (!$passageId) {
                    $passageId = Db::insert('passages', [
                        'chapter_id' => (int)$g['chapter_id'],
                        'category'   => $g['category'],
                        'title'      => mb_substr(RichText::plain((string)$g['passage']), 0, 60) . '…',
                        'content'    => $g['passage'],
                        'has_latex'  => has_latex((string)$g['passage']) ? 1 : 0,
                    ]);
                }
                $passageOrder = 1 + (int)Db::value('SELECT COUNT(*) FROM ai_gen_questions WHERE passage_group = ? AND id < ?', [$group, (int)$g['id']]);
            }
            $qid = Db::insert('questions', [
                'chapter_id'           => (int)$g['chapter_id'],
                'category'             => $g['category'],
                'question_type'        => $g['question_type'],
                'question'             => $g['question'],
                'image'                => $write($g['question_svg'], 'questions'),
                'option1'              => $numerical ? '' : $g['option1'],
                'option2'              => $numerical ? '' : $g['option2'],
                'option3'              => $numerical ? '' : $g['option3'],
                'option4'              => $numerical ? '' : $g['option4'],
                'option5'              => '',
                'option6'              => '',
                'options_in_figure'    => 0,
                'correct_options'      => $numerical ? '' : $g['correct_options'],
                'numerical_answer'     => $numerical ? $g['numerical_answer'] : null,
                'numerical_tolerance'  => $numerical ? $g['numerical_tolerance'] : 0,
                'passage_id'           => $passageId ? (int)$passageId : null,
                'passage_order'        => $passageOrder,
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
            // The draft was written for a topic of its chapter: the question keeps it (migration 061).
            if (Question::topicReady() && !empty($g['topic_id'])
                && Db::value('SELECT 1 FROM topics WHERE id = ? AND chapter_id = ?', [(int)$g['topic_id'], (int)$g['chapter_id']])) {
                Db::update('questions', ['topic_id' => (int)$g['topic_id']], 'id = ?', [$qid]);
            }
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

    /**
     * Why a draft cannot be ticked to approve with others; none means it
     * can. A figure does not stop it: the reviewer passes a figure only
     * when its labels and numbers match the question, and the person
     * ticking has the figure on the card in front of them. Auto-approve,
     * where nobody looks, still never takes a figure (see review()).
     *
     * @return string[]
     */
    public static function bulkBlockers(array $g): array
    {
        if (!in_array($g['status'], ['draft', 'needs_attention'], true)) {
            return ['already ' . $g['status']];
        }
        $why = match ($g['review_status']) {
            'pass', 'fixed' => [],
            'pending' => ['the reviewer has not checked it yet'],
            'error'   => ['the reviewer did not answer: press Check again'],
            default   => [(string)$g['review_agrees'] === '0' ? 'the reviewer got a different answer' : 'the reviewer raised a problem'],
        };
        if ($g['similar_question_id'] !== null) {
            $why[] = 'it looks like ' . ($g['similar_source'] === 'questions' ? 'question' : 'draft') . ' #' . (int)$g['similar_question_id'];
        }
        return $why;
    }

    /** Drafts that may be approved in bulk: checked and passed by the reviewer, nothing flagged. */
    public static function bulkApprovable(array $g): bool
    {
        return self::bulkBlockers($g) === [];
    }

    /**
     * Save a teacher's edit of a draft and send it to the reviewer again.
     * Without $review it is only stored, for a teacher who edits and adds
     * it to the bank in one go; the earlier verdict stays, marked as such.
     *
     * @throws RuntimeException with a message safe to show
     */
    public static function saveEdit(int $id, array $in, bool $review = true): void
    {
        $g = Db::one('SELECT * FROM ai_gen_questions WHERE id = ?', [$id]);
        if (!$g || in_array($g['status'], ['approved', 'rejected'], true)) {
            throw new RuntimeException('Only a draft that is not yet approved or rejected can be edited.');
        }
        // Single and multiple may swap; numerical and passage keep their shape.
        $type = in_array($g['question_type'], ['single', 'multiple'], true) && in_array($in['question_type'] ?? '', ['single', 'multiple'], true)
            ? $in['question_type'] : $g['question_type'];
        $level = in_array($in['difficulty'] ?? '', self::LEVELS, true) ? $in['difficulty'] : $g['difficulty'];
        $item = [
            'question' => (string)($in['question'] ?? ''),
            'options'  => [(string)($in['option1'] ?? ''), (string)($in['option2'] ?? ''), (string)($in['option3'] ?? ''), (string)($in['option4'] ?? '')],
            'correct'  => array_map('intval', (array)($in['correct'] ?? [])),
            'answer'   => $in['numerical_answer'] ?? null,
            'solution' => (string)($in['solution'] ?? ''),
            'question_svg' => !empty($in['remove_question_svg']) ? null : (string)($in['question_svg'] ?? ''),
            'solution_svg' => !empty($in['remove_solution_svg']) ? null : (string)($in['solution_svg'] ?? ''),
        ];
        [$clean, $errors, $notes] = self::validateItem($item, $type);
        $passage = $g['passage'];
        if ($type === 'passage') {
            $passage = self::validPassage($in['passage'] ?? null);
            if ($passage === null) {
                $errors[] = 'the passage is empty, too short or has unbalanced $';
                $clean = null;
            }
        }
        if ($clean === null) {
            throw new RuntimeException('Not saved: ' . implode('; ', $errors) . '.');
        }
        if ($notes) {
            throw new RuntimeException('Not saved: ' . implode(' ', $notes) . ' Fix the SVG or tick "Remove figure".');
        }
        $tolerance = $in['numerical_tolerance'] ?? $g['numerical_tolerance'];
        if ($type === 'numerical' && (!is_numeric($tolerance) || (float)$tolerance < 0)) {
            throw new RuntimeException('Not saved: the tolerance must be a number, 0 or more.');
        }
        $compare = ($passage ? $passage . "\n" : '') . $clean['question'];
        if ($type === 'passage' && $passage !== $g['passage']) {
            // One passage, several drafts: an edit to it applies to all of them still open.
            Db::run("UPDATE ai_gen_questions SET passage = ? WHERE passage_group = ? AND status IN ('draft','needs_attention')",
                [$passage, (int)($g['passage_group'] ?: $g['id'])]);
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
            'correct_options'      => $clean['correct'] ? implode(',', $clean['correct']) : null,
            'numerical_answer'     => $type === 'numerical' ? $clean['answer'] : null,
            'numerical_tolerance'  => $type === 'numerical' ? (float)$tolerance : 0,
            'passage'              => $passage,
            'solution'             => $clean['solution'],
            'solution_svg'         => $clean['solution_svg'],
            'fingerprint'          => question_fingerprint($compare),
            'skeleton_fingerprint' => QuestionMatch::skeletonFingerprint($compare),
            // A teacher has looked at it: the generator's warnings are done with.
            'similar_question_id'  => null,
            'similar_source'       => null,
            'similarity'           => null,
            'status'               => 'draft',
        ] + ($review ? [
            'notes'                => null,
            'review_status'        => 'pending',
            'review_fixes'         => null,
        ] : [
            // Kept: the reviewer's verdict on the earlier text, marked as such.
            'notes'                => 'Edited by a teacher after the review and not checked again.',
        ]), 'id = ?', [$id]);
        if ($review) {
            self::review($id);
        }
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
                 WHERE r.id IS NULL AND ' . Question::bankSql('q');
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
                 WHERE r.id IS NULL AND ' . Question::bankSql('q');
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
