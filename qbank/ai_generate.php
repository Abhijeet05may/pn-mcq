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
$typeLabel = static fn(string $t) => $t === 'mix' ? 'Mix of types' : (AiGenerator::RUN_TYPES[$t] ?? $t);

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
            <span>Run #<?= (int)$run['id'] ?> · <?= e(AiGenerator::runLabel($run)) ?> · <?= e($run['difficulty'] === 'mix' ? 'Mix of levels' : ucfirst($run['difficulty'])) ?> · <?= e($typeLabel($run['question_type'])) ?></span>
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
            <p class="hint" style="margin-top: var(--space-3);">Each question is saved as soon as it is written. You can close this page; open the run again from the list below to carry on.</p>
        </div>
    </div>
<?php endif; ?>

<div class="stat-grid">
    <div class="stat-card">
        <div class="stat-val"><?= number_format($todayUsed) ?> <span class="stat-of">/ <?= number_format($todayLimit) ?></span></div>
        <div class="stat-label">Generated today</div>
    </div>
    <a class="stat-card stat-link" href="ai_generate.php?rs=running#runs">
        <div class="stat-val"><?= (int)$runCounts['running'] ?></div>
        <div class="stat-label">Runs not finished</div>
    </a>
    <a class="stat-card stat-link" href="ai_review.php?tab=drafts">
        <div class="stat-val"><?= number_format($waiting) ?></div>
        <div class="stat-label">Drafts waiting for review</div>
    </a>
    <div class="stat-card">
        <div class="stat-val"><?= e(AiGenerator::inr(AiGenerator::recentCost(30))) ?></div>
        <div class="stat-label">Cost, last 30 days (approx.)</div>
    </div>
</div>

<?php require __DIR__ . '/../includes/ai_gen_form.php'; ?>

<div class="panel" id="runs">
    <div class="panel-head">Runs</div>
    <?php require __DIR__ . '/../includes/ai_runs_table.php'; ?>
</div>

<script src="<?= e(asset_url('assets/js/ai-activity.js')) ?>"></script>
<script>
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
