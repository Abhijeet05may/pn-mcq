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
                'figures'     => !empty($_POST['allow_figures']),
            ], $staffId);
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

$chapters = Db::all('SELECT id, name, category, subject_id FROM chapters ORDER BY category, sort_order, name');
$subjects = Subject::options();
$topics = Topic::byChapter();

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
                <?php if (count($subjects) > 1): ?>
                    <div class="form-group">
                        <label class="form-label" for="g-subject">Subject</label>
                        <select id="g-subject" class="form-control">
                            <option value="">Every subject</option>
                            <?php foreach ($subjects as $sid => $sname): ?>
                                <option value="<?= (int)$sid ?>"><?= e($sname) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            </div>

            <div class="field-row" style="align-items: flex-start;">
                <div class="form-group grow-2">
                    <span class="form-label" id="g-ch-label">Chapters</span>
                    <div class="pick-list" id="g-chapters" role="group" aria-labelledby="g-ch-label">
                        <?php foreach ($chapters as $c):
                            $b = $counts[(int)$c['id']]['bank'] ?? []; ?>
                            <label class="check-inline" data-category="<?= e($c['category']) ?>" data-subject="<?= (int)$c['subject_id'] ?>">
                                <input type="checkbox" name="chapter_ids[]" value="<?= (int)$c['id'] ?>" <?= $run && in_array((int)$c['id'], array_map('intval', explode(',', (string)($run['chapter_ids'] ?: $run['chapter_id']))), true) ? 'checked' : '' ?>>
                                <span><?= e($c['name']) ?></span>
                                <span class="hint">easy <?= (int)($b['easy'] ?? 0) ?> · medium <?= (int)($b['medium'] ?? 0) ?> · hard <?= (int)($b['hard'] ?? 0) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="hint">Tick one or more. The counts are the bank's questions at each level, so the gaps show first.</p>
                </div>
                <div class="form-group grow-2">
                    <span class="form-label" id="g-tp-label">Topics</span>
                    <div class="pick-list" id="g-topics" role="group" aria-labelledby="g-tp-label"></div>
                    <p class="hint">Tick topics to keep to them. None ticked means a mix of every topic of the chosen chapters.
                        Topics are kept under <a href="topics.php">Question bank → Topics</a>.</p>
                </div>
            </div>

            <div class="field-row" style="align-items: flex-start;">
                <div class="form-group">
                    <label class="form-label" for="g-level">Level</label>
                    <select id="g-level" name="difficulty" class="form-control" required>
                        <option value="">Choose…</option>
                        <option value="easy">Easy</option>
                        <option value="medium">Medium</option>
                        <option value="hard">Hard</option>
                        <option value="mix">Mix (easy, medium, hard in turn)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="g-type">Question type</label>
                    <select id="g-type" name="question_type" class="form-control">
                        <?php foreach (AiGenerator::RUN_TYPES as $t => $label): ?>
                            <option value="<?= e($t) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                        <option value="mix">Mix (every type in turn)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="g-count">Number of questions</label>
                    <input type="number" id="g-count" name="count" class="form-control" min="1" max="<?= AiGenerator::maxPerRun() ?>" value="10" required>
                    <p class="hint">Up to <?= AiGenerator::maxPerRun() ?> in one run. A passage counts as its <?= AiGenerator::PASSAGE_SIZE ?> questions.</p>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="g-extra">Extra instruction <span class="hint">(optional)</span></label>
                <input type="text" id="g-extra" name="extra" class="form-control" maxlength="500"
                       placeholder="For example: JEE Main style, or take g = 9.8">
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
                Questions, options and solutions are written one question at a time and each is saved at once.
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
    // Chapters follow the exam and subject; topics follow the ticked chapters.
    var topics = <?= json_encode((object)$topics, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    var ticked = <?= json_encode($run && $run['topic_ids'] ? array_map('intval', explode(',', (string)$run['topic_ids'])) : []) ?>;
    var cat = document.getElementById('g-cat');
    var subject = document.getElementById('g-subject');
    var chBox = document.getElementById('g-chapters');
    var tpBox = document.getElementById('g-topics');
    var rows = Array.from(chBox.querySelectorAll('label'));

    function filterChapters() {
        rows.forEach(function (row) {
            var ok = row.getAttribute('data-category') === cat.value
                && (!subject || !subject.value || row.getAttribute('data-subject') === subject.value);
            row.hidden = !ok;
            // A hidden chapter is never sent, so the form means what it shows.
            if (!ok) row.querySelector('input').checked = false;
        });
        fillTopics();
    }
    function fillTopics() {
        var keep = Array.from(tpBox.querySelectorAll('input:checked')).map(function (i) { return +i.value; }).concat(ticked);
        ticked = [];
        tpBox.innerHTML = '';
        var chosen = rows.filter(function (r) { return !r.hidden && r.querySelector('input').checked; });
        if (!chosen.length) {
            tpBox.innerHTML = '<p class="pick-list-empty">Tick a chapter to see its topics.</p>';
            return;
        }
        chosen.forEach(function (row) {
            var id = row.querySelector('input').value;
            var head = document.createElement('p');
            head.className = 'pick-list-group';
            head.textContent = row.querySelector('span').textContent;
            tpBox.appendChild(head);
            var list = topics[id] || [];
            if (!list.length) {
                var none = document.createElement('p');
                none.className = 'pick-list-empty';
                none.textContent = 'No topics yet: the whole chapter.';
                tpBox.appendChild(none);
            }
            list.forEach(function (t) {
                var label = document.createElement('label');
                label.className = 'check-inline';
                var box = document.createElement('input');
                box.type = 'checkbox';
                box.name = 'topic_ids[]';
                box.value = t.id;
                box.checked = keep.indexOf(t.id) !== -1;
                var name = document.createElement('span');
                name.textContent = t.name;
                label.appendChild(box);
                label.appendChild(name);
                tpBox.appendChild(label);
            });
        });
    }
    cat.addEventListener('change', filterChapters);
    if (subject) subject.addEventListener('change', filterChapters);
    chBox.addEventListener('change', fillTopics);
    document.getElementById('gen-form').addEventListener('submit', function (ev) {
        if (!chBox.querySelector('input:checked')) {
            ev.preventDefault();
            alert('Tick at least one chapter.');
        }
    });
    filterChapters();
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
