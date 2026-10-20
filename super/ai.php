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
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    try {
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
        $testResult = ['bad', $e->getMessage()];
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
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
