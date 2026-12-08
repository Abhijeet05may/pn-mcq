<?php
/**
 * Ask the AI for new questions: one or more chapters, their topics (or
 * a mix of them), a level or a mix, a type or a mix, and how many.
 *
 * The form makes a run and comes back here with ?run=ID; the page then
 * calls ai_generate_step.php until the run is done. Each question is
 * saved as it arrives, so closing the tab, or a model hitting its limit,
 * loses nothing: the run can be picked up again from the list at the
 * bottom.
 *
 * Laid out as a band (today's count, what waits, who writes and checks),
 * the run in hand when there is one (the form then folds behind "Start
 * another run"), the form, and the runs list with their cost.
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
            $runId = AiGenerator::startRun([
                'chapter_ids' => (array)($_POST['chapter_ids'] ?? []),
                'topic_ids'   => (array)($_POST['topic_ids'] ?? []),
                'type'        => (string)($_POST['question_type'] ?? ''),
                'level'       => (string)($_POST['difficulty'] ?? ''),
                'count'       => (int)($_POST['count'] ?? 0),
                'extra'       => (string)($_POST['extra'] ?? ''),
                'figures'     => (string)($_POST['figures'] ?? (!empty($_POST['allow_figures']) ? 'auto' : 'none')),
            ], $staffId);
            redirect('qbank/ai_generate.php?run=' . $runId);
        }
        if ($action === 'resume') {
            $runId = (int)($_POST['run'] ?? 0);
            AiGenerator::resume($runId);
            redirect('qbank/ai_generate.php?run=' . $runId);
        }
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
        redirect('qbank/ai_generate.php');
    }
}

$runId = (int)($_GET['run'] ?? 0);
$run = $runId ? AiGenerator::run($runId) : null;
$prog = $run ? AiGenerator::progress((int)$run['id']) : null;

// The runs list: 20 a page, filtered by status (?rs=), paged with ?p=.
$runsStatus = isset(AiGenerator::RUN_STATUSES[(string)($_GET['rs'] ?? '')]) ? (string)$_GET['rs'] : '';
$runsData = AiGenerator::runsPage((int)($_GET['p'] ?? 1), 20, $runsStatus);
$runs = $runsData['rows'];
$runCounts = AiGenerator::runCounts();
$runsPager = $runsData + ['status' => $runsStatus, 'counts' => $runCounts, 'link' => static function (int $p, string $st) use ($runId): string {
    return 'ai_generate.php?' . http_build_query(array_filter(['run' => $runId ?: null, 'rs' => $st ?: null, 'p' => $p > 1 ? $p : null])) . '#runs';
}];
$waiting = (int)Db::value("SELECT COUNT(*) FROM ai_gen_questions WHERE status IN ('draft', 'needs_attention')");
$todayUsed = AiGenerator::generatedToday();
$todayLimit = AiGenerator::dailyLimit();
$todayPct = $todayLimit > 0 ? min(100, (int)round(100 * $todayUsed / $todayLimit)) : 100;
[$genP, $genM] = AiGenerator::generatorModel();
[$revP, $revM] = AiGenerator::reviewerModel();
$typeLabel = static fn(string $t) => $t === 'mix' ? 'Mix of types' : (AiGenerator::RUN_TYPES[$t] ?? $t);
// What the run card says of a run's state; while this page steps a run it is "Writing".
$statusWords = ['running' => 'Writing', 'done' => 'Done', 'failed' => 'Stopped: a problem', 'cancelled' => 'Stopped'];
$statusClass = static fn(string $s): string => match ($s) { 'running' => 'is-running', 'done' => 'is-done', default => 'is-stopped' };

$pageTitle = 'AI question generator';
$area      = AREA_QBANK;
$navKey    = 'ai-generate';
require __DIR__ . '/../includes/header.php';
?>

<?php if (!AiGenerator::enabled()): ?>
    <div class="notice notice-info">The question generator is switched off. The super admin turns it on under Super admin → AI helpers.</div>
<?php endif; ?>

<section class="ag-band" aria-label="Today">
    <div class="ag-band-item">
        <span class="ag-k">Written today</span>
        <span class="ag-big"><b><?= number_format($todayUsed) ?></b> of <?= number_format($todayLimit) ?></span>
        <div class="ai-progress ai-progress-sm" aria-hidden="true"><div class="ai-progress-bar<?= $todayUsed >= $todayLimit ? ' is-full' : '' ?>" style="width: <?= $todayPct ?>%"></div></div>
    </div>
    <a class="ag-band-item ag-band-link<?= $waiting ? ' is-due' : '' ?>" href="ai_review.php">
        <span class="ag-k">Waiting for review</span>
        <span class="ag-big"><b><?= number_format($waiting) ?></b> question<?= $waiting === 1 ? '' : 's' ?> <span aria-hidden="true">→</span></span>
    </a>
    <a class="ag-band-item ag-band-link" href="ai_generate.php?rs=running#runs">
        <span class="ag-k">Runs not finished</span>
        <span class="ag-big"><b><?= (int)$runCounts['running'] ?></b> <span aria-hidden="true">→</span></span>
    </a>
    <p class="ag-band-models">
        Written by <b><?= e(Ai::PROVIDERS[$genP]['label']) ?></b> <span class="ag-model">(<?= e($genM) ?>)</span>,
        checked by <b><?= e(Ai::PROVIDERS[$revP]['label']) ?></b> <span class="ag-model">(<?= e($revM) ?>)</span>.
        Nothing reaches students until a person approves it.
    </p>
</section>

<?php if ($run && $prog): ?>
    <section class="panel ag-run" id="run-panel">
        <div class="ag-run-head">
            <div class="ag-run-what">
                <span class="ag-k">Run #<?= (int)$run['id'] ?></span>
                <h2 class="ag-run-title"><?= e(AiGenerator::runLabel($run)) ?></h2>
                <span class="runs-chips">
                    <span class="runs-chip"><?= e($run['difficulty'] === 'mix' ? 'Mixed levels' : ucfirst((string)$run['difficulty'])) ?></span>
                    <span class="runs-chip"><?= e($typeLabel((string)$run['question_type'])) ?></span>
                </span>
            </div>
            <span class="ag-status <?= $statusClass((string)$run['status']) ?>" id="run-status"><?= e($statusWords[$run['status']] ?? $run['status']) ?></span>
        </div>
        <div class="ag-run-body">
            <p class="ag-run-count"><b id="run-saved"><?= (int)$prog['saved'] ?></b> of <span id="run-asked"><?= (int)$prog['requested'] ?></span> saved</p>
            <div class="ai-progress" aria-hidden="true"><div class="ai-progress-bar<?= $run['status'] === 'done' ? ' is-done' : '' ?>" id="run-bar" style="width: <?= $prog['requested'] ? min(100, (int)round(100 * $prog['saved'] / $prog['requested'])) : 0 ?>%"></div></div>
            <p class="runs-chips ag-run-chips" id="run-text" aria-live="polite"></p>
            <div id="run-msg" class="notice notice-error" hidden></div>
            <div id="run-activity" class="ag-run-activity" hidden></div>
            <div class="ag-run-actions">
                <a class="btn<?= $run['status'] === 'done' ? ' btn-primary' : '' ?>" id="run-review" href="ai_review.php?run=<?= (int)$run['id'] ?>">Review this run's questions</a>
                <button type="button" class="btn btn-primary" id="run-continue" hidden>Continue</button>
                <button type="button" class="btn" id="run-cancel"<?= $run['status'] === 'running' ? '' : ' hidden' ?>>Stop this run</button>
            </div>
            <p class="hint ag-run-note">Each question is saved as soon as it is written. You can close this page and open the run again from the list below.</p>
        </div>
    </section>
<?php endif; ?>

<?php if ($run): ?>
    <details class="ag-new" id="new-run">
        <summary class="btn">Start another run</summary>
        <?php $gfInPage = true; require __DIR__ . '/../includes/ai_gen_form.php'; ?>
    </details>
<?php else: ?>
    <?php $gfInPage = true; require __DIR__ . '/../includes/ai_gen_form.php'; ?>
<?php endif; ?>

<section class="panel" id="runs">
    <div class="panel-head ag-runs-head">
        <span>Runs</span>
        <span class="ag-runs-cost">About <?= e(AiGenerator::inr(AiGenerator::recentCost(30))) ?> spent in the last 30 days</span>
    </div>
    <?php require __DIR__ . '/../includes/ai_runs_table.php'; ?>
</section>

<script src="<?= e(asset_url('assets/js/ai-activity.js')) ?>"></script>
<script>
<?php if ($run): ?>
(function () {
    var runId = <?= (int)$run['id'] ?>;
    var words = <?= json_encode($statusWords, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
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
    var reviewBtn = document.getElementById('run-review');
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
    function chip(words, warn) {
        var s = document.createElement('span');
        s.className = 'runs-chip' + (warn ? ' is-warn' : '');
        s.textContent = words;
        return s;
    }
    function setStatus(word, cls) {
        status.textContent = word;
        status.className = 'ag-status ' + cls;
    }
    function render(p) {
        if (!p.ok) return;
        var pct = p.requested ? Math.min(100, Math.round(100 * p.saved / p.requested)) : 0;
        bar.style.width = pct + '%';
        bar.classList.toggle('is-done', p.status === 'done');
        document.getElementById('run-saved').textContent = p.saved;
        document.getElementById('run-asked').textContent = p.requested;
        text.innerHTML = '';
        if (p.duplicates) text.appendChild(chip(p.duplicates + (p.duplicates === 1 ? ' duplicate' : ' duplicates') + ' skipped'));
        if (p.failed) text.appendChild(chip(p.failed + ' failed', true));
        if (p.pending) text.appendChild(chip(p.pending + ' waiting for the reviewer'));
        setStatus(words[p.status] || p.status, p.status === 'running' ? 'is-running' : (p.status === 'done' ? 'is-done' : 'is-stopped'));
        cancelBtn.hidden = p.done;
        reviewBtn.classList.toggle('btn-primary', p.done && p.saved > 0);
    }
    function pause(error) {
        stopped = true;
        msg.hidden = false;
        msg.textContent = error;
        contBtn.hidden = false;
        setStatus('Paused', 'is-stopped');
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
        post('cancel').then(function (p) { render(p); act.idle('Stopped. Everything saved so far is kept.'); });
    });
    contBtn.addEventListener('click', function () {
        stopped = false;
        msg.hidden = true;
        contBtn.hidden = true;
        setStatus(words.running, 'is-running');
        act.now(null, 'Trying again');
        loop();
    });
    <?php if ($run['status'] === 'running'): ?>
    showNext(<?= json_encode(AiGenerator::nextAction((int)$run['id']), JSON_HEX_TAG | JSON_HEX_AMP) ?>);
    loop();
    <?php else: ?>
    act.idle(<?= json_encode('This run is ' . strtolower($statusWords[$run['status']] ?? (string)$run['status']) . '.', JSON_HEX_TAG | JSON_HEX_AMP) ?>);
    post('progress').then(render);
    <?php endif; ?>
})();
<?php endif; ?>
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
