<?php
/**
 * Ask the AI for new questions for a chapter.
 *
 * The form makes a run and comes back here with ?run=ID; the page then
 * calls ai_generate_step.php until the run is done. Everything written
 * is saved as it arrives, so closing the tab loses nothing: the run can
 * be picked up again from the list at the bottom.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
$staffId = (int)(Auth::user()['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'start') {
            $runId = AiGenerator::startRun(
                (int)($_POST['chapter_id'] ?? 0),
                (string)($_POST['question_type'] ?? 'single'),
                (string)($_POST['difficulty'] ?? ''),
                (int)($_POST['count'] ?? 0),
                (string)($_POST['extra'] ?? ''),
                !empty($_POST['allow_figures']),
                $staffId
            );
            redirect('qbank/ai_generate.php?run=' . $runId);
        }
        if ($action === 'resume') {
            $runId = (int)($_POST['run'] ?? 0);
            AiGenerator::resume($runId);
            redirect('qbank/ai_generate.php?run=' . $runId);
        }
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'error');
        redirect('qbank/ai_generate.php');
    }
}

$runId = (int)($_GET['run'] ?? 0);
$run = $runId ? AiGenerator::run($runId) : null;

$chapters = Db::all('SELECT id, name, category FROM chapters ORDER BY category, sort_order, name');

// The bank's shape by level, so gaps show before anything is asked for:
// many chapters have no hard questions at all.
$counts = [];
foreach (Db::all("SELECT chapter_id, difficulty, COUNT(*) n FROM questions WHERE is_active = 1 GROUP BY chapter_id, difficulty") as $r) {
    $counts[(int)$r['chapter_id']]['bank'][$r['difficulty']] = (int)$r['n'];
}
foreach (Db::all("SELECT chapter_id, difficulty, COUNT(*) n FROM ai_gen_questions WHERE status IN ('draft','needs_attention') GROUP BY chapter_id, difficulty") as $r) {
    $counts[(int)$r['chapter_id']]['drafts'][$r['difficulty']] = (int)$r['n'];
}

$runs = Db::all(
    'SELECT r.*, c.name AS chapter_name, c.category FROM ai_generation_runs r JOIN chapters c ON c.id = r.chapter_id
      ORDER BY r.id DESC LIMIT 30'
);
$usedToday = AiGenerator::generatedToday();
$limit = AiGenerator::dailyLimit();
[$gp, $gm] = AiGenerator::generatorModel();
[$rp, $rm] = AiGenerator::reviewerModel();

$pageTitle = 'AI question generator';
$area      = AREA_QBANK;
$navKey    = 'ai-generate';
require __DIR__ . '/../includes/header.php';
?>

<?php if (!AiGenerator::enabled()): ?>
    <div class="notice notice-info">The question generator is switched off. The super admin turns it on under Super admin → AI helpers.</div>
<?php endif; ?>

<?php if ($run): ?>
    <div class="panel" id="run-panel">
        <div class="panel-head panel-head-split">
            <span>Run #<?= (int)$run['id'] ?> · <?= e($run['chapter_name']) ?> · <?= e(ucfirst($run['difficulty'])) ?> · <?= e(AiGenerator::TYPES[$run['question_type']]) ?></span>
            <span class="pill" id="run-status"><?= e($run['status']) ?></span>
        </div>
        <div class="panel-body">
            <div class="ai-progress" aria-hidden="true"><div class="ai-progress-bar" id="run-bar" style="width: 0%"></div></div>
            <p id="run-text" style="margin: var(--space-3) 0;">Starting…</p>
            <div id="run-msg" class="notice notice-error" hidden></div>
            <div id="run-activity" hidden style="margin-bottom: var(--space-3);"></div>
            <div style="display: flex; gap: var(--space-2); flex-wrap: wrap;">
                <button type="button" class="btn" id="run-cancel">Cancel</button>
                <button type="button" class="btn btn-primary" id="run-continue" hidden>Continue</button>
                <a class="btn" href="ai_review.php?tab=drafts&amp;run=<?= (int)$run['id'] ?>">Review this run's questions</a>
            </div>
            <p class="hint" style="margin-top: var(--space-3);">Questions are saved as they arrive. You can close this page; open the run again from the list below to carry on.</p>
        </div>
    </div>
<?php endif; ?>

<div class="panel">
    <div class="panel-head panel-head-split">
        <span>Generate questions</span>
        <span class="pill <?= $usedToday >= $limit ? 'pill-warn' : '' ?>"><?= (int)$usedToday ?> of <?= (int)$limit ?> today</span>
    </div>
    <div class="panel-body">
        <form method="post" action="ai_generate.php" id="gen-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="start">
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="g-cat">Exam</label>
                    <select id="g-cat" class="form-control">
                        <?php foreach (array_unique(array_column($chapters, 'category')) as $cat): ?>
                            <option value="<?= e($cat) ?>" <?= $run && $run['category'] === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group grow-2">
                    <label class="form-label" for="g-chapter">Chapter</label>
                    <select id="g-chapter" name="chapter_id" class="form-control" required>
                        <?php foreach ($chapters as $c): ?>
                            <option value="<?= (int)$c['id'] ?>" data-category="<?= e($c['category']) ?>" <?= $run && (int)$run['chapter_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="hint" id="g-counts"></p>
                </div>
            </div>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="g-type">Type</label>
                    <select id="g-type" name="question_type" class="form-control">
                        <?php foreach (AiGenerator::TYPES as $t => $label): ?>
                            <option value="<?= e($t) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="g-level">Level</label>
                    <select id="g-level" name="difficulty" class="form-control" required>
                        <option value="">Choose…</option>
                        <option value="easy">Easy</option>
                        <option value="medium">Medium</option>
                        <option value="hard">Hard</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="g-count">How many</label>
                    <input type="number" id="g-count" name="count" class="form-control" min="1" max="<?= AiGenerator::maxPerRun() ?>" value="10" required>
                    <p class="hint">Up to <?= AiGenerator::maxPerRun() ?> in one run.</p>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="g-extra">Extra instruction <span class="hint">(optional)</span></label>
                <input type="text" id="g-extra" name="extra" class="form-control" maxlength="500"
                       placeholder="For example: only rolling motion, or JEE Main style numericals">
            </div>
            <div class="form-group">
                <label class="check-inline">
                    <input type="checkbox" name="allow_figures" value="1" checked>
                    <span>Allow figures when a question needs one</span>
                </label>
            </div>
            <button type="submit" class="btn btn-primary" <?= !AiGenerator::enabled() || $usedToday >= $limit ? 'disabled' : '' ?>>Generate</button>
            <p class="hint" style="margin-top: var(--space-3);">
                Written by <?= e(Ai::PROVIDERS[$gp]['label']) ?> (<?= e($gm) ?>), checked by <?= e(Ai::PROVIDERS[$rp]['label']) ?> (<?= e($rm) ?>).
                Nothing reaches students until it is approved on the review page.
            </p>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head">Runs</div>
    <?php require __DIR__ . '/../includes/ai_runs_table.php'; ?>
</div>

<script src="<?= e(asset_url('assets/js/ai-activity.js')) ?>"></script>
<script>
(function () {
    // The chapter list follows the exam, and shows what the bank holds.
    var counts = <?= json_encode($counts, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var cat = document.getElementById('g-cat');
    var ch = document.getElementById('g-chapter');
    var info = document.getElementById('g-counts');
    var all = Array.from(ch.options).map(function (o) { return o.cloneNode(true); });
    function fill() {
        var keep = ch.value;
        ch.innerHTML = '';
        all.forEach(function (o) { if (o.getAttribute('data-category') === cat.value) ch.appendChild(o.cloneNode(true)); });
        if (Array.from(ch.options).some(function (o) { return o.value === keep; })) ch.value = keep;
        show();
    }
    function show() {
        var c = counts[ch.value] || {};
        var b = c.bank || {}, d = c.drafts || {};
        info.textContent = 'In the bank: easy ' + (b.easy || 0) + ', medium ' + (b.medium || 0) + ', hard ' + (b.hard || 0)
            + '. AI drafts waiting: easy ' + (d.easy || 0) + ', medium ' + (d.medium || 0) + ', hard ' + (d.hard || 0) + '.';
    }
    cat.addEventListener('change', fill);
    ch.addEventListener('change', show);
    fill();
})();

<?php if ($run): ?>
(function () {
    var runId = <?= (int)$run['id'] ?>;
    // What the AI is doing now, and what it has done (assets/js/ai-activity.js).
    var act = AiActivity(document.getElementById('run-activity'), {
        link: function (item) { return item.draft ? 'ai_review.php?id=' + item.draft : null; }
    });
    function showNext(next) {
        if (next) act.now(next, next.verb === 'Reviewing' ? 'Reviewing' : 'Writing'); else act.idle('Nothing left to do in this run.');
    }
    var csrf = document.querySelector('#gen-form input[name="_csrf"]').value;
    var bar = document.getElementById('run-bar');
    var text = document.getElementById('run-text');
    var status = document.getElementById('run-status');
    var msg = document.getElementById('run-msg');
    var cancelBtn = document.getElementById('run-cancel');
    var contBtn = document.getElementById('run-continue');
    var stopped = false;

    function post(action) {
        var fd = new FormData();
        fd.append('_csrf', csrf);
        fd.append('run', runId);
        fd.append('action', action);
        return fetch('ai_generate_step.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { ok: false, error: 'Could not reach the server. Check the connection and press Continue.' }; });
    }
    function render(p) {
        if (!p.ok) return;
        var pct = p.requested ? Math.min(100, Math.round(100 * p.saved / p.requested)) : 0;
        bar.style.width = pct + '%';
        text.textContent = p.saved + '/' + p.requested + ' saved · ' + p.duplicates + ' duplicates skipped · ' + p.failed + ' failed'
            + (p.pending ? ' · ' + p.pending + ' waiting for the reviewer' : '');
        status.textContent = p.status;
        status.className = 'pill ' + (p.status === 'done' ? 'pill-ok' : (p.status === 'running' ? '' : 'pill-warn'));
        cancelBtn.hidden = p.done;
    }
    function pause(error) {
        stopped = true;
        msg.hidden = false;
        msg.textContent = error;
        contBtn.hidden = false;
        act.idle('Paused: ' + error);
    }
    function loop() {
        if (stopped) return;
        post('step').then(function (p) {
            if (!p.ok) { pause(p.error || 'The step failed.'); return; }
            render(p);
            (p.log || []).forEach(function (item) { act.done(item); });
            if (p.message) { pause(p.message + ' Press Continue to try again.'); return; }
            if (!p.done) {
                if (!p.busy) showNext(p.next);
                setTimeout(loop, p.busy ? 1500 : 200);
            } else {
                act.idle(p.status === 'done' ? 'Finished: ' + p.saved + ' of ' + p.requested + ' saved.' : 'Stopped: ' + (p.error || p.status));
                if (p.error && p.status !== 'done') { msg.hidden = false; msg.textContent = p.error; }
            }
        });
    }
    cancelBtn.addEventListener('click', function () {
        if (!confirm('Stop this run? Everything saved so far is kept.')) return;
        stopped = true;
        post('cancel').then(function (p) { render(p); act.idle('Cancelled. Everything saved so far is kept.'); });
    });
    contBtn.addEventListener('click', function () {
        stopped = false;
        msg.hidden = true;
        contBtn.hidden = true;
        act.now(null, 'Trying again');
        loop();
    });
    <?php if ($run['status'] === 'running'): ?>
    showNext(<?= json_encode(AiGenerator::nextAction((int)$run['id']), JSON_HEX_TAG | JSON_HEX_AMP) ?>);
    loop();
    <?php else: ?>
    act.idle('This run is <?= e($run['status']) ?>.');
    post('progress').then(render);
    <?php endif; ?>
})();
<?php endif; ?>
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
