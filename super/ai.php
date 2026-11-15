<?php

/**
 * Super admin: the AI helpers. Choose the provider (Claude, ChatGPT or
 * Gemini), paste its API key, pick the models, set the students' daily
 * limit and language, test the connection, and see what it costs.
 *
 * A key pasted here is stored encrypted with APP_KEY and never shown
 * again, only its last four characters. A key in the credentials file
 * wins over it and cannot be changed from this page.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

$testResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action   = (string)($_POST['action'] ?? '');
    $provider = isset(Ai::PROVIDERS[$_POST['ai_provider'] ?? '']) ? (string)$_POST['ai_provider'] : Ai::provider();

    // "Test key and show models": answered as JSON so the form keeps what
    // was typed. The list is kept (it is not secret) so the model boxes
    // suggest real names next time; the key is not saved by this.
    if ($action === 'models') {
        header('Content-Type: application/json');
        try {
            $typed = trim((string)($_POST['api_key'] ?? ''));
            $key   = $typed !== '' ? $typed : (string)Ai::apiKey($provider);
            $list  = Ai::listModels($provider, $key);
            if ($list) {
                set_setting("ai_models_$provider", json_encode($list));
            }
            echo json_encode(['ok' => true, 'models' => $list, 'used' => $typed !== '' ? 'the key in the box' : 'the saved key']);
        } catch (RuntimeException $e) {
            echo json_encode(['ok' => false, 'error' => error_text($e)]);
        }
        exit;
    }

    // Skeleton fingerprints for questions saved before they existed, 500
    // at a time, so no request comes near the host's time limit.
    if ($action === 'backfill') {
        header('Content-Type: application/json');
        $rows = Db::all('SELECT id, question FROM questions WHERE skeleton_fingerprint IS NULL LIMIT 500');
        foreach ($rows as $r) {
            Db::run('UPDATE questions SET skeleton_fingerprint = ? WHERE id = ?', [QuestionMatch::skeletonFingerprint((string)$r['question']), (int)$r['id']]);
        }
        echo json_encode(['ok' => true, 'done' => count($rows), 'left' => (int)Db::value('SELECT COUNT(*) FROM questions WHERE skeleton_fingerprint IS NULL')]);
        exit;
    }

    try {
        if ($action === 'save_gen') {
            $prov = static fn(string $k, string $def): string => isset(Ai::PROVIDERS[$_POST[$k] ?? '']) ? (string)$_POST[$k] : $def;
            $model = static function (string $k, string $current): string {
                $v = trim((string)($_POST[$k] ?? ''));
                return preg_match('#^[A-Za-z0-9.\-:_/]{2,60}$#', $v) ? $v : $current;
            };
            $num = static fn(string $k, float $min, float $max, float $def): string
                => (string)max($min, min($max, is_numeric($_POST[$k] ?? null) ? (float)$_POST[$k] : $def));
            [$gp, $gm] = AiGenerator::generatorModel();
            [$rp, $rm] = AiGenerator::reviewerModel();
            set_setting('aigen_enabled', !empty($_POST['aigen_enabled']) ? '1' : '0');
            set_setting('aigen_provider', $prov('aigen_provider', $gp));
            set_setting('aigen_model', $model('aigen_model', $gm));
            set_setting('aireview_provider', $prov('aireview_provider', $rp));
            set_setting('aireview_model', $model('aireview_model', $rm));
            set_setting('aigen_daily_limit', (string)(int)$num('aigen_daily_limit', 0, 100000, 200));
            set_setting('aigen_max_per_run', (string)(int)$num('aigen_max_per_run', 1, 500, 50));
            set_setting('aigen_auto_approve', !empty($_POST['aigen_auto_approve']) ? '1' : '0');
            set_setting('aigen_approved_active', !empty($_POST['aigen_approved_active']) ? '1' : '0');
            set_setting('aigen_audit_daily', (string)(int)$num('aigen_audit_daily', 0, 500, 15));
            $reject = (int)$num('aigen_similarity_reject', 1, 100, 80);
            set_setting('aigen_similarity_reject', (string)$reject);
            set_setting('aigen_similarity_warn', (string)min($reject, (int)$num('aigen_similarity_warn', 1, 100, 60)));
            set_setting('aibank_daily_limit', (string)(int)$num('aibank_daily_limit', 0, 1000000, 2000));
            set_setting('aibank_cost_per_question', $num('aibank_cost_per_question', 0, 10, 0.002));
            set_setting('usd_inr_rate', $num('usd_inr_rate', 1, 1000, 88));
            foreach (array_keys(Ai::PROVIDERS) as $p) {
                set_setting("aiprice_{$p}_in", $num("aiprice_{$p}_in", 0, 1000, 0));
                set_setting("aiprice_{$p}_out", $num("aiprice_{$p}_out", 0, 1000, 0));
            }
            flash('Question generator settings saved.');
            redirect('super/ai.php#generator');
        }
        if ($action === 'save_backups') {
            foreach (array_keys(Ai::PROVIDERS) as $p) {
                $list = array_filter(array_map('trim', preg_split('/[\s,]+/', (string)($_POST["backups_$p"] ?? ''))),
                    static fn($m) => preg_match('#^[A-Za-z0-9.\-:_/]{2,60}$#', $m) === 1);
                set_setting("ai_backups_$p", implode(',', array_values(array_unique($list))));
            }
            flash('Backup models saved.');
            redirect('super/ai.php#backups');
        }
        if ($action === 'clear_pauses') {
            AiClient::clearPauses();
            flash('Every model can be tried again straight away.');
            redirect('super/ai.php#backups');
        }
        if ($action === 'save_fix') {
            set_setting('aifix_enabled', !empty($_POST['aifix_enabled']) ? '1' : '0');
            set_setting('aifix_provider', isset(Ai::PROVIDERS[$_POST['aifix_provider'] ?? '']) ? (string)$_POST['aifix_provider'] : 'gemini');
            $m = trim((string)($_POST['aifix_model'] ?? ''));
            if (preg_match('#^[A-Za-z0-9.\-:_/]{2,60}$#', $m)) {
                set_setting('aifix_model', $m);
            }
            set_setting('aifix_daily_limit', (string)max(0, min(1000000, (int)($_POST['aifix_daily_limit'] ?? 1000))));
            set_setting('aifix_auto_apply_safe', !empty($_POST['aifix_auto_apply_safe']) ? '1' : '0');
            flash('AI fixer settings saved.');
            redirect('super/ai.php#fixer');
        }
        if ($action === 'purge_gen') {
            $n = AiGenerator::purgeOld();
            flash($n . ' old approved or rejected drafts had their raw AI output cleared. The drafts themselves stay, so they still stop repeats.');
            redirect('super/ai.php#generator');
        }

        if ($action === 'save' || $action === 'test') {
            // Model names: letters, digits, dots, dashes, colons and slashes,
            // which covers every provider's naming. Anything else is ignored.
            $models = [];
            foreach (['fast', 'smart'] as $which) {
                $v = trim((string)($_POST["model_$which"] ?? ''));
                $models[$which] = preg_match('#^[A-Za-z0-9.\-:_/]{2,80}$#', $v) ? $v : Ai::model($provider, $which === 'smart');
            }
            $newKey = trim((string)($_POST['api_key'] ?? ''));
            if ($newKey !== '' && !preg_match('/^[\x21-\x7e]{10,300}$/', $newKey)) {
                throw new RuntimeException('That does not look like an API key. Paste the whole key, without spaces.');
            }

            if ($action === 'test') {
                // The key in the box if one was typed, otherwise the saved one.
                $key = $newKey !== '' ? $newKey : (string)Ai::apiKey($provider);
                $r = Ai::send($provider, $key, $models['fast'], 'Reply with the single word OK.', 'Say OK.', 20);
                $testResult = ['ok', Ai::PROVIDERS[$provider]['label'] . ' answered with model ' . $models['fast'] . ': "' . mb_substr($r['text'], 0, 40) . '". Nothing was saved; press Save to keep these settings.'];
            } else {
                set_setting('ai_provider', $provider);
                set_setting("ai_model_fast_$provider", $models['fast']);
                set_setting("ai_model_smart_$provider", $models['smart']);
                if (!empty($_POST['remove_key']) && Ai::keySource($provider) === 'settings') {
                    set_setting("ai_key_$provider", '');
                } elseif ($newKey !== '' && Ai::keySource($provider) !== 'file') {
                    set_setting("ai_key_$provider", Ai::encrypt($newKey));
                }
                set_setting('ai_enabled', !empty($_POST['ai_enabled']) && Ai::apiKey($provider) !== null ? '1' : '0');
                set_setting('ai_daily_limit', (string)max(0, min(500, (int)($_POST['ai_daily_limit'] ?? 20))));
                set_setting('ai_language', in_array($_POST['ai_language'] ?? '', ['hinglish', 'english', 'hindi'], true) ? $_POST['ai_language'] : 'hinglish');
                flash(!empty($_POST['ai_enabled']) && Ai::apiKey($provider) === null
                    ? 'Settings saved, but the AI helpers stay off until there is an API key for ' . Ai::PROVIDERS[$provider]['label'] . '.'
                    : 'AI settings saved.');
                redirect('super/ai.php');
            }
        } elseif ($action === 'clear_cache') {
            Db::run('DELETE FROM ai_cache');
            flash('Saved AI answers cleared. Each will be written again the next time someone asks.');
            redirect('super/ai.php');
        }
    } catch (RuntimeException $e) {
        $testResult = ['bad', error_text($e)];
    }
}

$current = isset(Ai::PROVIDERS[$_POST['ai_provider'] ?? '']) ? (string)$_POST['ai_provider'] : Ai::provider();

// What the form shows for every provider, so switching the dropdown
// fills the right models and key state without a reload.
$state = [];
foreach (Ai::PROVIDERS as $p => $info) {
    // The provider's own list from the last key test, else our suggestions.
    $fetched = json_decode((string)(get_setting("ai_models_$p") ?? ''), true);
    $state[$p] = [
        'fast'   => Ai::model($p, false),
        'smart'  => Ai::model($p, true),
        'models' => is_array($fetched) && $fetched ? array_values(array_map('strval', $fetched)) : $info['models'],
        'live'   => is_array($fetched) && $fetched,
        'source' => Ai::keySource($p),
        'hint'   => Ai::keyHint($p),
        'where'  => $info['keys'],
    ];
}

$usage = Db::all(
    "SELECT day,
            SUM(CASE WHEN who LIKE 'student:%' THEN calls ELSE 0 END) AS student_calls,
            SUM(CASE WHEN who LIKE 'staff:%' THEN calls ELSE 0 END)   AS staff_calls,
            SUM(input_tokens) AS tin, SUM(output_tokens) AS tout,
            COUNT(DISTINCT CASE WHEN who LIKE 'student:%' THEN who END) AS students
       FROM ai_usage WHERE day >= CURDATE() - INTERVAL 30 DAY
      GROUP BY day ORDER BY day DESC"
);
$cached = (int)Db::value('SELECT COUNT(*) FROM ai_cache');

// The generator's own numbers: questions written and checked, tokens and
// cost by provider, today and this month.
[$genP, $genM] = AiGenerator::generatorModel();
[$revP, $revM] = AiGenerator::reviewerModel();
$genStats = [];
foreach (['today' => 'day = CURDATE()', 'month' => "day >= DATE_FORMAT(CURDATE(), '%Y-%m-01')"] as $span => $cond) {
    $genStats[$span] = [
        'generated' => (int)Db::value("SELECT COALESCE(SUM(calls), 0) FROM ai_usage WHERE who = 'aigen-items' AND $cond"),
        'reviewed'  => (int)Db::value("SELECT COALESCE(SUM(calls), 0) FROM ai_usage WHERE who LIKE 'aireview:%' AND $cond"),
        'bank'      => (int)Db::value("SELECT COALESCE(SUM(calls), 0) FROM ai_usage WHERE who = 'aibank-items' AND $cond"),
        'providers' => [],
    ];
    foreach (Db::all("SELECT SUBSTRING_INDEX(who, ':', -1) AS p, SUM(input_tokens) tin, SUM(output_tokens) tout
                        FROM ai_usage WHERE (who LIKE 'aigen:%' OR who LIKE 'aireview:%' OR who LIKE 'aibank:%') AND $cond
                       GROUP BY p") as $r) {
        $genStats[$span]['providers'][$r['p']] = [(int)$r['tin'], (int)$r['tout'], AiGenerator::cost((string)$r['p'], (int)$r['tin'], (int)$r['tout'])];
    }
}
$auditRate = AiGenerator::auditRate();
[$fixP, $fixM] = AiFixer::model();
$fixStats = [];
foreach (['today' => 'day = CURDATE()', 'month' => "day >= DATE_FORMAT(CURDATE(), '%Y-%m-01')"] as $span => $cond) {
    $t = Db::one("SELECT COALESCE(SUM(input_tokens), 0) tin, COALESCE(SUM(output_tokens), 0) tout FROM ai_usage WHERE who LIKE 'aifix:%' AND $cond");
    $fixStats[$span] = [
        'checked' => (int)Db::value("SELECT COALESCE(SUM(calls), 0) FROM ai_usage WHERE who = 'aifix-items' AND $cond"),
        'tin' => (int)$t['tin'], 'tout' => (int)$t['tout'],
        'cost' => AiGenerator::cost($fixP, (int)$t['tin'], (int)$t['tout']),
    ];
}
$noSkeleton = (int)Db::value('SELECT COUNT(*) FROM questions WHERE skeleton_fingerprint IS NULL');
$genSuggest = [];
foreach (Ai::PROVIDERS as $p => $info) {
    $fetched = json_decode((string)(get_setting("ai_models_$p") ?? ''), true);
    $genSuggest[$p] = array_values(array_unique(array_merge(
        $p === 'claude' ? ['claude-haiku-4-5'] : ($p === 'gemini' ? ['gemini-3.8-flash'] : []),
        is_array($fetched) ? array_map('strval', $fetched) : [],
        $info['models']
    )));
}

$pageTitle = 'AI helpers';
$area      = AREA_SUPER;
$navKey    = 'super-ai';
require __DIR__ . '/../includes/header.php';
?>

<?php if ($testResult): ?>
    <div class="notice notice-<?= $testResult[0] === 'ok' ? 'success' : 'error' ?>"><?= e($testResult[1]) ?></div>
<?php endif; ?>

<div class="panel">
    <div class="panel-head panel-head-split">
        <span>Settings</span>
        <span class="pill <?= Ai::enabled() ? 'pill-ok' : '' ?>">
            <?= Ai::enabled() ? 'On · ' . e(Ai::PROVIDERS[Ai::provider()]['label']) : 'Off' ?>
        </span>
    </div>
    <div class="panel-body">
        <form method="post" action="ai.php" id="ai-form" autocomplete="off">
            <?= csrf_field() ?>

            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="ai-provider">AI provider</label>
                    <select id="ai-provider" name="ai_provider" class="form-control">
                        <?php foreach (Ai::PROVIDERS as $p => $info): ?>
                            <option value="<?= e($p) ?>" <?= $p === $current ? 'selected' : '' ?>><?= e($info['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="hint">The key below must come from this provider. Each provider's key is kept separately, so switching back does not lose it.</p>
                </div>
                <div class="form-group grow-2">
                    <label class="form-label" for="ai-key">API key</label>
                    <input type="password" id="ai-key" name="api_key" class="form-control" spellcheck="false"
                           autocomplete="new-password" placeholder="Paste the key here">
                    <p class="hint" id="ai-key-state"></p>
                    <button type="button" class="btn btn-sm" id="ai-list-btn">Test key and show models</button>
                    <?php // The label sets its own display, which would beat [hidden]; the wrapper does not. ?>
                    <div id="ai-remove-wrap" hidden>
                        <label class="check-inline">
                            <input type="checkbox" name="remove_key" value="1" id="ai-remove">
                            <span>Remove the saved key for this provider</span>
                        </label>
                    </div>
                </div>
            </div>

            <div id="ai-list-out" class="notice" hidden style="margin-bottom: var(--space-4);"></div>

            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="m-fast">Quick model</label>
                    <input type="text" id="m-fast" name="model_fast" class="form-control" list="ai-models" spellcheck="false"
                           value="<?= e($state[$current]['fast']) ?>">
                    <p class="hint">Test reviews, study plans, tags, batch summaries. Choose from the list or type any model name.</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="m-smart">Careful model</label>
                    <input type="text" id="m-smart" name="model_smart" class="form-control" list="ai-models" spellcheck="false"
                           value="<?= e($state[$current]['smart']) ?>">
                    <p class="hint">Explanations, doubts, solutions, question checks.</p>
                </div>
                <datalist id="ai-models">
                    <?php foreach ($state[$current]['models'] as $m): ?>
                        <option value="<?= e($m) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="limit">AI answers per student per day</label>
                    <input type="number" id="limit" name="ai_daily_limit" class="form-control" min="0" max="500" value="<?= (int)(get_setting('ai_daily_limit') ?? 20) ?>">
                    <p class="hint">Answers already saved from an earlier student do not count. 0 stops students using it.</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="lang">Language for students</label>
                    <?php $lang = get_setting('ai_language') ?? 'hinglish'; ?>
                    <select id="lang" name="ai_language" class="form-control">
                        <option value="hinglish" <?= $lang === 'hinglish' ? 'selected' : '' ?>>Hinglish</option>
                        <option value="english" <?= $lang === 'english' ? 'selected' : '' ?>>English</option>
                        <option value="hindi" <?= $lang === 'hindi' ? 'selected' : '' ?>>Hindi</option>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label class="check-inline">
                    <input type="checkbox" name="ai_enabled" value="1" <?= get_setting('ai_enabled') === '1' ? 'checked' : '' ?>>
                    <span>AI helpers switched on</span>
                </label>
            </div>

            <div style="display: flex; gap: var(--space-2); flex-wrap: wrap;">
                <button type="submit" name="action" value="save" class="btn btn-primary">Save</button>
                <button type="submit" name="action" value="test" class="btn">Test the quick model</button>
            </div>
            <p class="hint" style="margin-top: var(--space-3);">
                "Test key and show models" checks the key (the one in the box, or the saved one if the box is empty)
                and lists every text model it can use; it costs nothing. "Test the quick model" sends one tiny question
                with that model, a very small real charge. Neither saves the key; press Save for that.
            </p>
        </form>
    </div>
</div>

<div class="panel" id="generator">
    <div class="panel-head panel-head-split">
        <span>Question generator</span>
        <span class="pill <?= AiGenerator::enabled() ? 'pill-ok' : '' ?>"><?= AiGenerator::enabled() ? 'On' : 'Off' ?></span>
    </div>
    <div class="panel-body">
        <?php if ($auditRate['rate'] !== null && $auditRate['rate'] > 5): ?>
            <div class="notice notice-error">
                Audit: <?= (int)$auditRate['wrong'] ?> of <?= (int)$auditRate['audited'] ?> auto-approved questions checked by a teacher were wrong (<?= e($auditRate['rate']) ?>%).
                That is above 5%: switch auto-approve off below.
            </div>
        <?php endif; ?>
        <?php if ($genP === $revP): ?>
            <div class="notice notice-warn">The generator and the reviewer use the same provider. A second company's model catches more of the first one's mistakes; this is allowed, but not recommended.</div>
        <?php endif; ?>

        <form method="post" action="ai.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_gen">
            <div class="form-group">
                <label class="check-inline">
                    <input type="checkbox" name="aigen_enabled" value="1" <?= AiGenerator::enabled() ? 'checked' : '' ?>>
                    <span>Question generator switched on (teachers see "AI generator" and "AI review" in the question bank)</span>
                </label>
            </div>

            <?php foreach (['aigen' => ['Writes the questions', $genP, $genM], 'aireview' => ['Checks them (solves each one without the answer)', $revP, $revM]] as $pre => [$label, $p, $m]): ?>
                <div class="field-row">
                    <div class="form-group">
                        <label class="form-label" for="<?= $pre ?>-p"><?= e($label) ?></label>
                        <select id="<?= $pre ?>-p" name="<?= $pre ?>_provider" class="form-control gen-provider" data-list="<?= $pre ?>-models">
                            <?php foreach (Ai::PROVIDERS as $pp => $info): ?>
                                <option value="<?= e($pp) ?>" <?= $pp === $p ? 'selected' : '' ?>><?= e($info['label']) ?> — key <?= Ai::keySource($pp) ? 'present (' . e((string)Ai::keyHint($pp)) . ')' : 'missing' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="<?= $pre ?>-m">Model</label>
                        <input type="text" id="<?= $pre ?>-m" name="<?= $pre ?>_model" class="form-control" list="<?= $pre ?>-models" spellcheck="false" value="<?= e($m) ?>">
                        <datalist id="<?= $pre ?>-models">
                            <?php foreach ($genSuggest[$p] as $s): ?><option value="<?= e($s) ?>"></option><?php endforeach; ?>
                        </datalist>
                    </div>
                </div>
            <?php endforeach; ?>
            <p class="hint">Keys are the ones saved for each provider in the settings above; add the reviewer's key there too.</p>

            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="g-limit">Questions generated per day (all staff)</label>
                    <input type="number" id="g-limit" name="aigen_daily_limit" class="form-control" min="0" value="<?= AiGenerator::dailyLimit() ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="g-run">Most in one run</label>
                    <input type="number" id="g-run" name="aigen_max_per_run" class="form-control" min="1" max="500" value="<?= AiGenerator::maxPerRun() ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="g-rej">Skip when this similar (%)</label>
                    <input type="number" id="g-rej" name="aigen_similarity_reject" class="form-control" min="1" max="100" value="<?= AiGenerator::simReject() ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="g-warn">Warn when this similar (%)</label>
                    <input type="number" id="g-warn" name="aigen_similarity_warn" class="form-control" min="1" max="100" value="<?= AiGenerator::simWarn() ?>">
                </div>
            </div>

            <div class="form-group">
                <label class="check-inline">
                    <input type="checkbox" name="aigen_approved_active" value="1" <?= AiGenerator::approvedActive() ? 'checked' : '' ?>>
                    <span>Approved questions go live straight away (otherwise they arrive hidden and a teacher shows them)</span>
                </label>
                <label class="check-inline">
                    <input type="checkbox" name="aigen_auto_approve" value="1" <?= AiGenerator::autoApprove() ? 'checked' : '' ?>>
                    <span>Auto-approve questions both AIs agree on</span>
                </label>
                <p class="hint">
                    Careful: two models can agree and both be wrong. Only questions with no figure and no similarity warning are auto-approved,
                    and a sample of them is shown to teachers each day on the Audit tab. If more than 5% of those turn out wrong, switch this off.
                </p>
            </div>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="g-audit">Audit sample per day</label>
                    <input type="number" id="g-audit" name="aigen_audit_daily" class="form-control" min="0" max="500" value="<?= AiGenerator::auditDaily() ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="b-limit">Bank review: questions per day</label>
                    <input type="number" id="b-limit" name="aibank_daily_limit" class="form-control" min="0" value="<?= AiGenerator::bankDailyLimit() ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="b-cost">Bank review: estimated US $ per question</label>
                    <input type="number" id="b-cost" name="aibank_cost_per_question" class="form-control" min="0" step="0.0001" value="<?= e((string)(get_setting('aibank_cost_per_question') ?? '0.002')) ?>">
                </div>
            </div>

            <div class="field-row">
                <?php foreach (Ai::PROVIDERS as $p => $info): ?>
                    <div class="form-group">
                        <label class="form-label"><?= e($info['label']) ?>: US $ per million tokens in / out</label>
                        <div style="display: flex; gap: var(--space-2);">
                            <input type="number" name="aiprice_<?= e($p) ?>_in" class="form-control" min="0" step="0.01" value="<?= e((string)AiGenerator::price($p, 'in')) ?>" aria-label="<?= e($info['label']) ?> input price">
                            <input type="number" name="aiprice_<?= e($p) ?>_out" class="form-control" min="0" step="0.01" value="<?= e((string)AiGenerator::price($p, 'out')) ?>" aria-label="<?= e($info['label']) ?> output price">
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="form-group" style="max-width: 320px;">
                <label class="form-label" for="g-rate">Rupees to one US dollar</label>
                <input type="number" id="g-rate" name="usd_inr_rate" class="form-control" min="1" max="1000" step="0.01" value="<?= e((string)AiGenerator::usdInrRate()) ?>">
            </div>
            <p class="hint">Providers publish their prices in US dollars, so enter them in dollars. Every cost on the staff pages is shown in rupees at the rate above; check today's rate now and then. Prices change too; check each provider's price page. They are used only for the cost estimates.</p>
            <button type="submit" class="btn btn-primary">Save generator settings</button>
        </form>

        <div class="table-wrap" style="margin-top: var(--space-5);">
            <table class="table">
                <thead><tr><th></th><th class="num">Generated</th><th class="num">Reviewed</th><th class="num">Bank questions reviewed</th><th>Tokens in / out and cost, by provider</th></tr></thead>
                <tbody>
                <?php foreach (['today' => 'Today', 'month' => 'This month'] as $span => $label): $s = $genStats[$span]; ?>
                    <tr>
                        <td><?= e($label) ?></td>
                        <td class="num"><?= (int)$s['generated'] ?></td>
                        <td class="num"><?= (int)$s['reviewed'] ?></td>
                        <td class="num"><?= (int)$s['bank'] ?></td>
                        <td>
                            <?php if (!$s['providers']): ?>—<?php endif; ?>
                            <?php foreach ($s['providers'] as $p => [$tin, $tout, $cost]): ?>
                                <div><?= e(Ai::PROVIDERS[$p]['label'] ?? $p) ?>: <?= number_format($tin) ?> / <?= number_format($tout) ?> · about <?= e(AiGenerator::inr($cost)) ?></div>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="hint">
            Audit so far: <?= (int)$auditRate['audited'] ?> checked, <?= (int)$auditRate['wrong'] ?> wrong<?= $auditRate['rate'] !== null ? ' (' . e($auditRate['rate']) . '%)' : '' ?>.
        </p>

        <div style="display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: center; margin-top: var(--space-4);">
            <button type="button" class="btn" id="backfill-btn" <?= $noSkeleton ? '' : 'disabled' ?>>Fill duplicate-check data for old questions</button>
            <span class="hint" id="backfill-out"><?= $noSkeleton ? number_format($noSkeleton) . ' questions still need it.' : 'Every question has it.' ?></span>
            <form method="post" action="ai.php" class="inline-form" style="margin-left: auto;"
                  onsubmit="return confirm('Clear the raw AI output of approved and rejected drafts older than 90 days? The drafts stay.');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="purge_gen">
                <button type="submit" class="btn btn-sm">Clear old raw AI output</button>
            </form>
        </div>
    </div>
</div>

<?php $pauses = AiClient::paused(); ?>
<div class="panel" id="backups">
    <div class="panel-head panel-head-split">
        <span>Backup models</span>
        <span class="pill <?= $pauses ? 'pill-warn' : 'pill-ok' ?>"><?= $pauses ? count($pauses) . ' resting' : 'All available' ?></span>
    </div>
    <div class="panel-body">
        <p style="margin-top: 0;">
            When a model hits its limit (Gemini's free tier allows only so many requests a minute and a day), the same request goes
            straight to the next model on its list and the work carries on. The tired model rests until its limit resets: a daily
            limit until midnight Pacific time (<?= e((new DateTimeImmutable('tomorrow', new DateTimeZone('America/Los_Angeles')))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('H:i')) ?> here), a per-minute one for a minute or so.
        </p>
        <form method="post" action="ai.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_backups">
            <?php foreach (Ai::PROVIDERS as $p => $info): ?>
                <div class="form-group">
                    <label class="form-label" for="bk-<?= e($p) ?>"><?= e($info['label']) ?>: backups, in order</label>
                    <input type="text" id="bk-<?= e($p) ?>" name="backups_<?= e($p) ?>" class="form-control" spellcheck="false"
                           value="<?= e(implode(', ', AiClient::backups($p))) ?>" placeholder="None: a limit stops the work until it resets">
                </div>
            <?php endforeach; ?>
            <p class="hint">Model names separated by commas. Each job tries its own chosen model first, then these. The Gemini default is every
                free-tier text model, best first; a "lite" model is quicker but less careful, so the reviewer and fixer are a little weaker on it.</p>
            <button type="submit" class="btn btn-primary">Save backup models</button>
        </form>
        <?php if ($pauses): ?>
            <div class="table-wrap" style="margin-top: var(--space-4);">
                <table class="table">
                    <thead><tr><th>Resting model</th><th>Free again at</th></tr></thead>
                    <tbody>
                    <?php foreach ($pauses as $k => $until): [$pp, $mm] = explode('|', $k, 2); ?>
                        <tr><td><?= e((Ai::PROVIDERS[$pp]['label'] ?? $pp) . ' · ' . $mm) ?></td><td><?= e(date('d M, H:i', $until)) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <form method="post" action="ai.php" style="margin-top: var(--space-3);"
                  onsubmit="return confirm('Let every model be tried again now? A model still over its limit will just rest again.');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="clear_pauses">
                <button type="submit" class="btn btn-sm">Try them all again now</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="panel" id="fixer">
    <div class="panel-head panel-head-split">
        <span>AI fixer</span>
        <span class="pill <?= AiFixer::enabled() ? 'pill-ok' : '' ?>"><?= AiFixer::enabled() ? 'On' : 'Off' ?></span>
    </div>
    <div class="panel-body">
        <form method="post" action="ai.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_fix">
            <div class="form-group">
                <label class="check-inline">
                    <input type="checkbox" name="aifix_enabled" value="1" <?= AiFixer::enabled() ? 'checked' : '' ?>>
                    <span>AI fixer switched on (finds grammar, LaTeX and formatting mistakes and incomplete questions)</span>
                </label>
            </div>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="fx-p">Provider</label>
                    <select id="fx-p" name="aifix_provider" class="form-control gen-provider" data-list="fx-models">
                        <?php foreach (Ai::PROVIDERS as $pp => $info): ?>
                            <option value="<?= e($pp) ?>" <?= $pp === $fixP ? 'selected' : '' ?>><?= e($info['label']) ?> — key <?= Ai::keySource($pp) ? 'present' : 'missing' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="fx-m">Model</label>
                    <input type="text" id="fx-m" name="aifix_model" class="form-control" list="fx-models" spellcheck="false" value="<?= e($fixM) ?>">
                    <datalist id="fx-models">
                        <?php foreach ($genSuggest[$fixP] as $s): ?><option value="<?= e($s) ?>"></option><?php endforeach; ?>
                    </datalist>
                </div>
                <div class="form-group">
                    <label class="form-label" for="fx-l">Questions checked per day</label>
                    <input type="number" id="fx-l" name="aifix_daily_limit" class="form-control" min="0" value="<?= AiFixer::dailyLimit() ?>">
                    <p class="hint">Once this many are checked in a day, no new run can start until tomorrow. A run already started always checks every question in it.</p>
                </div>
            </div>
            <div class="form-group">
                <label class="check-inline">
                    <input type="checkbox" name="aifix_auto_apply_safe" value="1" <?= AiFixer::autoApplySafe() ? 'checked' : '' ?>>
                    <span>Apply safe fixes straight away</span>
                </label>
                <p class="hint">Only LaTeX, grammar and formatting fixes the AI is highly sure of, that passed every check and that KaTeX can draw. A copy of the question is kept first, and each one is listed under "Auto-fixed: verify" until a teacher ticks it. Incomplete questions and answer doubts are never applied on their own.</p>
            </div>
            <button type="submit" class="btn btn-primary">Save fixer settings</button>
            <a class="btn" href="ai_fix_run.php" style="margin-left: var(--space-2);">Run the fixer</a>
        </form>
        <div class="table-wrap" style="margin-top: var(--space-4);">
            <table class="table">
                <thead><tr><th></th><th class="num">Questions checked</th><th class="num">Tokens in / out</th><th class="num">Cost (approx., prices above)</th></tr></thead>
                <tbody>
                <?php foreach (['today' => 'Today', 'month' => 'This month'] as $span => $label): $s = $fixStats[$span]; ?>
                    <tr><td><?= e($label) ?></td><td class="num"><?= (int)$s['checked'] ?></td><td class="num"><?= number_format($s['tin']) ?> / <?= number_format($s['tout']) ?></td><td class="num"><?= e(AiGenerator::inr($s['cost'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-head panel-head-split">
        <span>Use, last 30 days</span>
        <form method="post" action="ai.php" class="inline-form" onsubmit="return confirm('Clear all saved AI answers? They will be written (and paid for) again when asked.');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="clear_cache">
            <button type="submit" class="btn btn-sm">Clear <?= $cached ?> saved answers</button>
        </form>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Day</th><th class="num">Student answers</th><th class="num">Students</th><th class="num">Staff answers</th><th class="num">Tokens in / out</th></tr></thead>
            <tbody>
            <?php if (!$usage): ?>
                <tr><td colspan="5"><div class="empty-state"><strong>Nothing yet</strong>Use appears here once the helpers are on.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($usage as $u): ?>
                <tr>
                    <td><?= e(date('d M Y', (int)strtotime($u['day']))) ?></td>
                    <td class="num"><?= (int)$u['student_calls'] ?></td>
                    <td class="num"><?= (int)$u['students'] ?></td>
                    <td class="num"><?= (int)$u['staff_calls'] ?></td>
                    <td class="num"><?= number_format((int)$u['tin']) ?> / <?= number_format((int)$u['tout']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
(function () {
    // Per provider: saved models, suggested models, and where the key comes
    // from. The key itself is never in the page, only its last four characters.
    var state = <?= json_encode($state, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var sel = document.getElementById('ai-provider');
    var keyBox = document.getElementById('ai-key');
    var keyState = document.getElementById('ai-key-state');
    var removeWrap = document.getElementById('ai-remove-wrap');
    var list = document.getElementById('ai-models');

    function show(p) {
        var s = state[p];
        document.getElementById('m-fast').value = s.fast;
        document.getElementById('m-smart').value = s.smart;
        list.innerHTML = '';
        s.models.forEach(function (m) { var o = document.createElement('option'); o.value = m; list.appendChild(o); });
        if (s.source === 'file') {
            keyState.textContent = 'Using the key in the credentials file (' + s.hint + '). It can only be changed there.';
            keyBox.disabled = true;
            keyBox.placeholder = 'Set in the credentials file';
        } else {
            keyBox.disabled = false;
            keyBox.placeholder = s.source ? 'Saved (' + s.hint + '). Paste a new key to replace it.' : 'Paste the key here';
            keyState.textContent = (s.source ? 'A key is saved (' + s.hint + '). Leave the box empty to keep it. ' : 'No key saved yet. ')
                + 'Get one at ' + s.where + '.';
        }
        removeWrap.hidden = s.source !== 'settings';
        document.getElementById('ai-remove').checked = false;
    }
    sel.addEventListener('change', function () { keyBox.value = ''; document.getElementById('ai-list-out').hidden = true; show(sel.value); });
    show(sel.value);

    // Test the key and list its models, without leaving the page.
    var listBtn = document.getElementById('ai-list-btn');
    var out = document.getElementById('ai-list-out');
    function fillList(models) {
        list.innerHTML = '';
        models.forEach(function (m) { var o = document.createElement('option'); o.value = m; list.appendChild(o); });
    }
    listBtn.addEventListener('click', function () {
        var fd = new FormData();
        fd.append('_csrf', document.querySelector('#ai-form input[name="_csrf"]').value);
        fd.append('action', 'models');
        fd.append('ai_provider', sel.value);
        fd.append('api_key', keyBox.disabled ? '' : keyBox.value);
        listBtn.disabled = true;
        listBtn.textContent = 'Checking…';
        out.hidden = false;
        out.className = 'notice notice-info';
        out.textContent = 'Asking the provider which models this key can use…';
        fetch('ai.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { ok: false, error: 'Could not reach this server.' }; })
            .then(function (res) {
                listBtn.disabled = false;
                listBtn.textContent = 'Test key and show models';
                out.innerHTML = '';
                if (!res.ok) {
                    out.className = 'notice notice-error';
                    out.textContent = res.error;
                    return;
                }
                out.className = 'notice notice-success';
                var head = document.createElement('div');
                head.style.marginBottom = 'var(--space-3)';
                head.innerHTML = '<strong></strong> ';
                head.querySelector('strong').textContent = 'The key works.';
                head.appendChild(document.createTextNode(
                    res.models.length
                        ? res.models.length + ' text models are available with ' + res.used + '. Pick one for each job, then press Save.'
                        : 'The provider listed no text models for it. Type a model name below.'));
                out.appendChild(head);
                state[sel.value].models = res.models.length ? res.models : state[sel.value].models;
                fillList(state[sel.value].models);

                var wrap = document.createElement('div');
                wrap.style.cssText = 'display:grid;gap:6px;max-height:320px;overflow:auto;';
                res.models.forEach(function (m) {
                    var row = document.createElement('div');
                    row.style.cssText = 'display:flex;align-items:center;gap:8px;flex-wrap:wrap;';
                    var name = document.createElement('code');
                    name.textContent = m;
                    name.style.flex = '1 1 220px';
                    row.appendChild(name);
                    [['m-fast', 'Use as quick'], ['m-smart', 'Use as careful']].forEach(function (pair) {
                        var b = document.createElement('button');
                        b.type = 'button';
                        b.className = 'btn btn-sm';
                        b.textContent = pair[1];
                        b.addEventListener('click', function () {
                            document.getElementById(pair[0]).value = m;
                            b.textContent = 'Chosen';
                            setTimeout(function () { b.textContent = pair[1]; }, 1200);
                        });
                        row.appendChild(b);
                    });
                    wrap.appendChild(row);
                });
                out.appendChild(wrap);
            });
    });
})();

(function () {
    // Model suggestions follow the provider chosen for each job.
    var suggest = <?= json_encode($genSuggest, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    document.querySelectorAll('.gen-provider').forEach(function (sel) {
        sel.addEventListener('change', function () {
            var list = document.getElementById(sel.getAttribute('data-list'));
            list.innerHTML = '';
            (suggest[sel.value] || []).forEach(function (m) { var o = document.createElement('option'); o.value = m; list.appendChild(o); });
        });
    });

    // Duplicate-check data for old questions, 500 per request until done.
    var btn = document.getElementById('backfill-btn');
    var out = document.getElementById('backfill-out');
    var csrf = document.querySelector('#ai-form input[name="_csrf"]').value;
    btn.addEventListener('click', function () {
        btn.disabled = true;
        (function next() {
            var fd = new FormData();
            fd.append('_csrf', csrf);
            fd.append('action', 'backfill');
            fetch('ai.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    out.textContent = res.left ? res.left + ' questions still to do…' : 'Done. Every question has it.';
                    if (res.left && res.done) next();
                })
                .catch(function () { out.textContent = 'Stopped: the server did not answer. Press the button again to carry on.'; btn.disabled = false; });
        })();
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
