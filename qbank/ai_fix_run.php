<?php
/**
 * AI checker: run the AI fixer over chapters of the bank, or over the
 * questions ticked in the Questions list, and scan the bank's LaTeX with
 * KaTeX. Editors and admins (owner's choice, Nov 2026); it was a super
 * admin page before 038. The daily limit set under AI helpers caps what
 * any run may start.
 *
 * What a run finds is reviewed on qbank/ai_fixed.php, one by one if the
 * person likes. Question text only: nothing about a student is here.
 *
 * The KaTeX scan happens in this browser: the server has no JavaScript
 * engine, so the page fetches the texts in chunks, draws every $...$
 * with KaTeX, and sends back only the ones that fail.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('ai_fixer');
$staffId = (int)(Auth::user()['id'] ?? 0);

// Questions ticked in the Questions list wait here until started or dropped.
$pick = isset($_GET['pick']) && is_array($_SESSION['aifix_pick'] ?? null) ? AiFixer::selectable((array)$_SESSION['aifix_pick']['ids']) : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    header('Content-Type: application/json');
    $reply = static function (array $b): never { echo json_encode($b, JSON_UNESCAPED_UNICODE); exit; };
    $action = (string)($_POST['action'] ?? '');
    $chapters = array_values(array_filter(array_map('intval', (array)($_POST['chapters'] ?? []))));
    $mode = in_array($_POST['mode'] ?? '', ['smart', 'errors_only', 'full'], true) ? (string)$_POST['mode'] : 'smart';
    @set_time_limit(200); // two models of AiFixer::CALL_SECONDS each, and the rest

    try {
        switch ($action) {
            case 'estimate':
                $n = count(AiFixer::candidates($chapters, $mode));
                $usd = AiFixer::estimate($n, $mode);
                $fullUsd = AiFixer::estimate($n, 'full');
                $reply(['ok' => true, 'count' => $n, 'cost' => round($usd, 2), 'inr' => AiGenerator::inr($usd), 'full_inr' => AiGenerator::inr($fullUsd),
                        'left_today' => max(0, AiFixer::dailyLimit() - AiFixer::usedToday())]);
            case 'start':
                if (!AiFixer::enabled()) {
                    $reply(['ok' => false, 'error' => 'The AI fixer is switched off. The super admin switches it on under AI helpers.']);
                }
                $run = AiFixer::startRun($chapters, $mode, $staffId);
                $first = $_SESSION['aifix_queue'][$run][0] ?? null;
                $reply(['ok' => true, 'run' => $run, 'next' => $first ? AiFixer::describeQuestion((int)$first) : null]);
            case 'start_pick':
                if (!AiFixer::enabled()) {
                    $reply(['ok' => false, 'error' => 'The AI fixer is switched off. The super admin switches it on under AI helpers.']);
                }
                $ids = is_array($_SESSION['aifix_pick'] ?? null) ? (array)$_SESSION['aifix_pick']['ids'] : [];
                $run = AiFixer::startRun([], 'selected', $staffId, $ids, (string)($_POST['note'] ?? ''));
                unset($_SESSION['aifix_pick']);
                $first = $_SESSION['aifix_queue'][$run][0] ?? null;
                $reply(['ok' => true, 'run' => $run, 'next' => $first ? AiFixer::describeQuestion((int)$first) : null]);
            case 'drop_pick':
                $back = (string)($_SESSION['aifix_pick']['return'] ?? 'qbank/questions.php');
                unset($_SESSION['aifix_pick']);
                $reply(['ok' => true, 'back' => url($back)]);
            case 'step':
                $reply(AiFixer::step((int)($_POST['run'] ?? 0)));
            case 'autoapply':
                $ok = array_map('intval', (array)json_decode((string)($_POST['ok'] ?? '[]'), true));
                $failed = (array)json_decode((string)($_POST['failed'] ?? '{}'), true);
                $reply(['ok' => true, 'applied' => AiFixer::autoApply($ok, $failed)]);
            case 'cancel':
                AiFixer::cancel((int)($_POST['run'] ?? 0));
                $reply(['ok' => true]);
            case 'resume':
                AiFixer::resume((int)($_POST['run'] ?? 0));
                $reply(['ok' => true]);

            case 'scan_texts':
                // The question texts, 300 at a time, for KaTeX in the browser.
                $after = (int)($_POST['after'] ?? 0);
                $sql = 'SELECT id, question, option1, option2, option3, option4, option5, option6, solution FROM questions WHERE id > ?';
                $params = [$after];
                if ($chapters) {
                    $sql .= ' AND chapter_id IN (' . implode(',', array_fill(0, count($chapters), '?')) . ')';
                    $params = array_merge($params, $chapters);
                }
                $rows = Db::all($sql . ' ORDER BY id LIMIT 300', $params);
                $reply(['ok' => true, 'rows' => $rows, 'last' => $rows ? (int)end($rows)['id'] : null]);
            case 'scan_results':
                $failures = !empty($_POST['reset']) ? [] : AiFixer::katexFailures();
                foreach ((array)json_decode((string)($_POST['failures'] ?? '{}'), true) as $qid => $fields) {
                    foreach ((array)$fields as $field => $msg) {
                        if (in_array($field, AiFixer::FIELDS, true)) {
                            $failures[(int)$qid][$field] = mb_substr((string)$msg, 0, 200);
                        }
                    }
                }
                // Kept in the settings store; capped so it cannot grow without end.
                $failures = array_slice($failures, 0, 5000, true);
                set_setting('katex_scan_failures', json_encode($failures, JSON_UNESCAPED_UNICODE));
                $reply(['ok' => true, 'stored' => count($failures)]);
        }
        $reply(['ok' => false, 'error' => 'Unknown request.']);
    } catch (RuntimeException $e) {
        $reply(['ok' => false, 'error' => error_text($e)]);
    }
}

$chapterList = Db::all('SELECT id, name, category FROM chapters ORDER BY category, sort_order, name');
$chapterNames = array_column($chapterList, 'name', 'id');
// Checked means checked as the question now stands, the same test a run uses.
$byChapter = Db::all(
    'SELECT c.id, c.name, c.category, COUNT(q.id) AS total, COUNT(f.question_id) AS checked
       FROM chapters c
       JOIN questions q ON q.chapter_id = c.id
       LEFT JOIN (SELECT DISTINCT question_id, question_updated_at FROM ai_fixes) f
              ON f.question_id = q.id AND f.question_updated_at = q.updated_at
      GROUP BY c.id, c.name, c.category, c.sort_order
      ORDER BY c.category, c.sort_order, c.name'
);
$runs = Db::all('SELECT r.*, COALESCE(a.display_name, a.username) AS by_name FROM ai_fix_runs r LEFT JOIN admin_users a ON a.id = r.created_by ORDER BY r.id DESC LIMIT 20');
[$fp, $fm] = AiFixer::model();
$katexCount = count(AiFixer::katexFailures());
$modeLabels = ['smart' => 'Quick check first', 'errors_only' => 'Errors only', 'full' => 'Full check', 'selected' => 'Ticked questions'];
$pickRows = $pick ? Db::all('SELECT q.id, q.question, c.name AS chapter FROM questions q JOIN chapters c ON c.id = q.chapter_id WHERE q.id IN ('
    . implode(',', array_fill(0, count($pick), '?')) . ') ORDER BY q.chapter_id, q.id', $pick) : [];

$pageTitle = 'AI checker';
$area      = AREA_QBANK;
$navKey    = 'ai-fix-run';
$uiShadcn  = true;
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';
$used = AiFixer::usedToday();
$limit = AiFixer::dailyLimit();
?>
<?= pp_assets() ?>
<style>
    .fx-modes { display: grid; gap: var(--space-2); }
    .fx-mode { position: relative; display: block; margin: 0; cursor: pointer; font-weight: 400; }
    .fx-mode input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .fx-mode > span { display: block; padding: var(--space-3) var(--space-4); border: 1px solid var(--border); border-radius: var(--radius); }
    .fx-mode b { display: block; color: var(--text-primary); font-size: 14px; }
    .fx-mode small { color: var(--text-muted); font-size: 13px; }
    .fx-mode input:checked + span { border-color: var(--accent); box-shadow: 0 0 0 1px var(--accent); background: var(--accent-soft); }
    .fx-mode input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: 2px; }
    #fx-ch { min-height: 220px; }
    .fx-est { margin: 0; padding: var(--space-3) var(--space-4); border-radius: var(--radius); background: var(--surface-sunken); font-size: 14px; color: var(--text-secondary); }
    .fx-run { padding: var(--space-4); }
    .fx-run-idle { color: var(--text-muted); font-size: 14px; margin: 0; }
    .fx-bar { height: 8px; border-radius: 4px; background: var(--surface-sunken); overflow: hidden; min-width: 80px; }
    .fx-bar i { display: block; height: 100%; background: var(--accent); }
    .fx-bar i.is-full { background: var(--state-success); }
    .fx-ch-row td { vertical-align: middle; }
    .fx-pick-list { margin: 0 0 var(--space-3); padding-left: var(--space-5); max-height: 220px; overflow-y: auto; font-size: 14px; color: var(--text-secondary); }
    .fx-pick-list li { margin-bottom: 2px; }
    .fx-pick textarea { width: 100%; min-height: 70px; }
</style>

<?php if (!AiFixer::enabled()): ?>
    <div class="notice notice-info">The AI fixer is switched off. The super admin switches it on, and chooses its model, under AI helpers.</div>
<?php endif; ?>

<div class="ps-head">
    <div class="grow">
        <h2>AI checker</h2>
        <p>Check chapters of the bank, or questions you ticked in the Questions list, for LaTeX, grammar and formatting mistakes, a wrong solution, option or key, and a missing or wrong figure. Nothing changes until a person accepts it under AI fixes<?= AiFixer::autoApplySafe() ? ', except safe fixes the AI is sure of, which are applied straight away and listed there to verify' : '' ?>.</p>
    </div>
    <div class="ps-actions">
        <a class="btn" href="<?= e(url('qbank/ai_fixed.php')) ?>">Review fixes</a>
        <?= pp_button('run', 'Check chapters', 'btn btn-primary' . (AiFixer::enabled() ? '' : ' is-disabled')) ?>
    </div>
</div>

<?php if ($pick): ?>
    <section class="ps-card fx-pick" id="fx-pick" style="margin-bottom: var(--space-4);">
        <div class="ps-card-head"><div class="grow"><h3><?= count($pick) ?> question<?= count($pick) === 1 ? '' : 's' ?> ticked in the Questions list</h3>
            <p>Each gets the full check, even if it was checked before, about <?= e(AiGenerator::inr(AiFixer::estimate(count($pick), 'selected'))) ?> in all.</p></div></div>
        <div class="ps-card-body">
            <ol class="fx-pick-list">
                <?php foreach ($pickRows as $r): $t = trim(preg_replace('/\s+/u', ' ', RichText::plain((string)$r['question']))); ?>
                    <li>#<?= (int)$r['id'] ?> · <?= e($r['chapter']) ?> — <?= e(mb_strlen($t) > 90 ? mb_substr($t, 0, 87) . '…' : $t) ?></li>
                <?php endforeach; ?>
            </ol>
            <label class="form-label" for="fx-note">What do you doubt? (optional, sent with every one)</label>
            <textarea id="fx-note" class="form-control" maxlength="500" placeholder="For example: check the solutions, and whether each figure matches its question."></textarea>
        </div>
        <div class="ps-card-foot"><span class="grow"></span>
            <button type="button" class="btn" id="fx-pick-drop">Cancel</button>
            <button type="button" class="btn btn-primary" id="fx-pick-go" <?= AiFixer::enabled() ? '' : 'disabled' ?>>Check these with AI</button>
        </div>
    </section>
<?php endif; ?>

<div class="ps-figs">
    <div class="ps-fig"><b><?= $used ?> <span style="font-size: 15px; color: var(--text-muted); font-weight: 500;">of <?= $limit ?></span></b><span>Questions checked today</span></div>
    <div class="ps-fig"><b><?= $katexCount ?></b><span>Questions KaTeX cannot draw</span></div>
    <div class="ps-fig"><b style="font-size: 16px;"><?= e(Ai::PROVIDERS[$fp]['label']) ?></b><span><code><?= e($fm) ?></code><?= Auth::isSuper() ? ' · <a href="' . e(url('super/ai.php#fixer')) . '">change</a>' : '' ?></span></div>
</div>

<div class="panel" id="fx-run-panel">
    <div class="panel-head panel-head-split"><span>Run</span><span class="pill" id="fx-run-state">Idle</span></div>
    <div class="fx-run">
        <p class="fx-run-idle" id="fx-idle">No run going. Check chapters, check a single chapter below, send ticked questions from the Questions list, or resume an earlier run.</p>
        <div class="ai-progress" hidden id="fx-prog"><div class="ai-progress-bar" id="fx-bar" style="width: 0%"></div></div>
        <p id="fx-text" class="hint"></p>
        <div style="display: flex; gap: var(--space-2); flex-wrap: wrap;">
            <button type="button" class="btn" id="fx-cancel" hidden>Cancel</button>
            <button type="button" class="btn btn-primary" id="fx-continue" hidden>Continue</button>
            <a class="btn btn-primary" id="fx-review" hidden href="#">Review one by one</a>
        </div>
        <div id="fx-activity" hidden></div>
    </div>
</div>

<div class="ps-cards" style="grid-template-columns: minmax(0, 2fr) minmax(280px, 1fr);">
    <section class="ps-card">
        <div class="ps-card-head"><div class="grow"><h3>One chapter at a time</h3><p>Checked means checked as the question now stands. Check uses the quick check first.</p></div></div>
        <?php if (!$byChapter): ?>
            <div class="ps-card-body"><p class="hint">No questions yet.</p></div>
        <?php else: ?>
            <div class="table-wrap" style="max-height: 460px; overflow-y: auto;">
                <table class="table">
                    <thead><tr><th>Chapter</th><th class="num">Questions</th><th>Checked</th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($byChapter as $c): $pct = (int)$c['total'] ? (int)$c['checked'] / (int)$c['total'] * 100 : 0; ?>
                        <tr class="fx-ch-row">
                            <td><?= e($c['name']) ?><div class="cell-sub"><?= e($c['category']) ?></div></td>
                            <td class="num"><?= (int)$c['total'] ?></td>
                            <td style="min-width: 140px;"><div class="fx-bar" title="<?= (int)$c['checked'] ?> of <?= (int)$c['total'] ?>"><i class="<?= $pct >= 100 ? 'is-full' : '' ?>" style="width: <?= min(100, $pct) ?>%;"></i></div><span class="cell-sub"><?= (int)$c['checked'] ?> of <?= (int)$c['total'] ?></span></td>
                            <td class="actions"><button type="button" class="btn btn-sm fx-chapter" data-ch="<?= (int)$c['id'] ?>" <?= AiFixer::enabled() ? '' : 'disabled' ?>>Check</button></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="ps-card">
        <div class="ps-card-head"><div class="grow"><h3>KaTeX scan</h3><p>Free: runs in this browser.</p></div><span class="pill"><?= $katexCount ?> failing</span></div>
        <div class="ps-card-body">
            <p style="margin: 0 0 var(--space-3); font-size: 14px; color: var(--text-secondary);">Draws every $…$ in the bank with KaTeX here and keeps a list of the questions it cannot draw. Every kind of check then gives them the full look.</p>
            <p id="kx-text" class="hint" style="margin: 0;"></p>
        </div>
        <div class="ps-card-foot"><span class="grow"></span><button type="button" class="btn btn-sm btn-primary" id="kx-start">Scan LaTeX</button></div>
    </section>
</div>

<div class="panel">
    <div class="panel-head">Runs</div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Started</th><th>What</th><th>Kind</th><th>Progress</th><th class="num">To look at</th><th class="num">Cost (approx.)</th><th>Status</th><th class="actions"></th></tr></thead>
            <tbody>
            <?php if (!$runs): ?><tr><td colspan="8"><div class="empty-state"><strong>No runs yet</strong></div></td></tr><?php endif; ?>
            <?php foreach ($runs as $r):
                $runChapters = array_filter(array_map(static fn($id) => $chapterNames[(int)$id] ?? null, array_filter(explode(',', (string)$r['chapter_ids']))));
                $rp = (int)$r['total'] ? (int)$r['processed'] / (int)$r['total'] * 100 : 100; ?>
                <tr>
                    <td style="white-space: nowrap;"><?= e(fmt_datetime($r['created_at'])) ?><?php if ($r['by_name']): ?><div class="cell-sub"><?= e($r['by_name']) ?></div><?php endif; ?></td>
                    <td><?php if ($r['mode'] === 'selected'): ?><?= (int)$r['total'] ?> ticked question<?= (int)$r['total'] === 1 ? '' : 's' ?><?php if ($r['note']): ?><div class="cell-sub">“<?= e(mb_strimwidth((string)$r['note'], 0, 80, '…')) ?>”</div><?php endif; ?>
                        <?php else: ?><?= $runChapters ? e(count($runChapters) > 3 ? implode(', ', array_slice($runChapters, 0, 3)) . ' and ' . (count($runChapters) - 3) . ' more' : implode(', ', $runChapters)) : 'All chapters' ?><?php endif; ?></td>
                    <td><?= e($modeLabels[$r['mode']] ?? $r['mode']) ?></td>
                    <td style="min-width: 130px;"><div class="fx-bar"><i class="<?= $rp >= 100 ? 'is-full' : '' ?>" style="width: <?= min(100, $rp) ?>%;"></i></div><span class="cell-sub"><?= (int)$r['processed'] ?> / <?= (int)$r['total'] ?><?= (int)$r['screen_calls'] ? ' · ' . (int)$r['screened'] . ' in ' . (int)$r['screen_calls'] . ' quick calls' : '' ?> · <?= number_format((int)$r['input_tokens']) ?> / <?= number_format((int)$r['output_tokens']) ?> tokens</span></td>
                    <td class="num"><?= (int)$r['with_fixes'] ?></td>
                    <td class="num"><?= e(AiGenerator::inr(AiGenerator::cost((string)$r['provider'], (int)$r['input_tokens'], (int)$r['output_tokens']))) ?></td>
                    <td><span class="pill <?= $r['status'] === 'done' ? 'pill-ok' : ($r['status'] === 'running' ? '' : 'pill-warn') ?>"><?= e($r['status']) ?></span></td>
                    <td class="actions">
                        <a class="btn btn-sm" href="<?= e(url('qbank/ai_fixed.php?run=' . (int)$r['id'] . '&one=1')) ?>">Review one by one</a>
                        <?php if ($r['status'] !== 'done'): ?>
                            <button type="button" class="btn btn-sm btn-primary fx-resume" data-run="<?= (int)$r['id'] ?>">Resume</button>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?= pp_open('run', 'Check chapters', 'Choose the chapters and how to check, see the count and cost, then start.', false, 'wide') ?>
<form id="fix-form" onsubmit="return false;">
    <?= csrf_field() ?>
    <div class="pp-body">
        <div class="pp-grid" style="grid-template-columns: minmax(0, 3fr) minmax(220px, 2fr);">
            <div class="form-group">
                <label class="form-label" for="fx-ch">Chapters</label>
                <select id="fx-ch" name="chapters[]" class="form-control" multiple size="10">
                    <?php foreach ($chapterList as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?> — <?= e($c['category']) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="pp-sub">None chosen means every chapter. Ctrl-click to choose several.</span>
            </div>
            <div>
                <span class="form-label">How to check</span>
                <div class="fx-modes" role="radiogroup" aria-label="How to check">
                    <label class="fx-mode"><input type="radio" name="mode" value="smart" checked><span><b>Quick check first</b><small>Everything: text, solution, options, key and figures. A cheap check reads <?= AiFixer::SCREEN_BATCH ?> questions at a time; only those it doubts get the full look. Costs the least.</small></span></label>
                    <label class="fx-mode"><input type="radio" name="mode" value="errors_only"><span><b>Errors only</b><small>The full look, only for questions the free checks or the KaTeX scan flagged.</small></span></label>
                    <label class="fx-mode"><input type="radio" name="mode" value="full"><span><b>Full check</b><small>The full look at every question not already fully checked as it stands. Costs the most.</small></span></label>
                </div>
            </div>
        </div>
        <p id="fx-est" class="fx-est">Choose chapters, then count to see how many questions and roughly what it costs.</p>
    </div>
    <div class="pp-foot">
        <?= pp_cancel() ?>
        <button type="button" class="btn" id="fx-estimate">Count and estimate</button>
        <button type="button" class="btn btn-primary" id="fx-start" <?= AiFixer::enabled() ? '' : 'disabled' ?>>Start</button>
    </div>
</form>
<?= pp_close() ?>

<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/ai-activity.js')) ?>"></script>
<script>
(function () {
    var act = null;
    var fixedUrl = <?= json_encode(url('qbank/ai_fixed.php')) ?>, editUrl = <?= json_encode(url('qbank/question_edit.php')) ?>;
    var csrf = document.querySelector('#fix-form input[name="_csrf"]').value;
    var sel = document.getElementById('fx-ch');
    var est = document.getElementById('fx-est');
    var bar = document.getElementById('fx-bar');
    var text = document.getElementById('fx-text');
    var startBtn = document.getElementById('fx-start'), cancelBtn = document.getElementById('fx-cancel'), contBtn = document.getElementById('fx-continue');
    var reviewBtn = document.getElementById('fx-review');
    var runId = 0, stopped = false;

    function form(action, extra) {
        var fd = new FormData();
        fd.append('_csrf', csrf);
        fd.append('action', action);
        Array.prototype.forEach.call(sel.selectedOptions, function (o) { fd.append('chapters[]', o.value); });
        fd.append('mode', document.querySelector('input[name="mode"]:checked').value);
        Object.keys(extra || {}).forEach(function (k) { fd.append(k, extra[k]); });
        return fetch('ai_fix_run.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { ok: false, error: 'Could not reach the server.' }; });
    }
    function mode() { return document.querySelector('input[name="mode"]:checked').value; }
    function costWords(r) {
        return 'about ' + r.inr + (mode() === 'smart' && r.count ? ' (a full check of each would be about ' + r.full_inr + ')' : '');
    }

    document.getElementById('fx-estimate').addEventListener('click', function () {
        est.textContent = 'Counting…';
        form('estimate').then(function (r) {
            est.textContent = r.ok ? r.count + ' questions to check, ' + costWords(r) + '. A run checks all of them once started'
                + (r.left_today > 0 ? '.' : '; today\'s limit is used up, so a new run can start tomorrow.') : r.error;
        });
    });

    // Fixes the server would apply on its own are drawn with KaTeX here first.
    function katexOk(text) {
        var bad = null;
        String(text).replace(/\[\[img:[^\]]*\]\]/g, '').replace(/\$\$([\s\S]+?)\$\$|\$([^$]+?)\$/g, function (m, a, b) {
            if (bad) return m;
            try { katex.renderToString(a || b, { throwOnError: true, displayMode: !!a }); } catch (e) { bad = e.message; }
            return m;
        });
        return bad;
    }
    function verify(list) {
        if (!list || !list.length) return Promise.resolve();
        var ok = [], failed = {};
        list.forEach(function (fix) {
            var msg = null;
            Object.keys(fix.fields || {}).forEach(function (f) { msg = msg || katexOk(fix.fields[f]); });
            if (msg) failed[fix.id] = msg; else ok.push(fix.id);
        });
        return form('autoapply', { ok: JSON.stringify(ok), failed: JSON.stringify(failed) });
    }

    function show(p) {
        bar.style.width = (p.total ? Math.round(100 * p.processed / p.total) : 100) + '%';
        text.textContent = p.processed + ' of ' + p.total + ' checked'
            + (p.screen_calls ? ' · ' + p.screened + ' read by the quick check in ' + p.screen_calls + ' call' + (p.screen_calls === 1 ? '' : 's') : '')
            + ' · ' + p.with_fixes + ' to look at · ' + p.status;
    }
    function step() {
        if (stopped) return;
        form('step', { run: runId }).then(function (p) {
            if (!p.ok) { text.textContent = p.error; act.idle(p.error); return; }
            show(p);
            (p.log || []).forEach(function (item) { act.done(item); });
            verify(p.verify).then(function () {
                if (p.message) { text.textContent += ' — ' + p.message; act.idle(p.message); contBtn.hidden = false; return; }
                if (!p.done) {
                    if (!p.busy) act.now(p.next, p.next_kind === 'quick' ? 'Quick check of the next questions, from' : 'Full look at');
                    setTimeout(step, p.busy ? 1500 : 100);
                } else {
                    cancelBtn.hidden = true;
                    text.textContent += '. Done.';
                    document.getElementById('fx-run-state').textContent = 'Done';
                    reviewBtn.href = fixedUrl + '?run=' + runId + '&one=1';
                    reviewBtn.hidden = false;
                    act.idle('Finished: ' + p.processed + ' checked, ' + p.with_fixes + ' to look at.');
                }
            });
        });
    }
    function go(id, next) {
        runId = id; stopped = false;
        // The run shows on the page: the window that started it closes.
        var dlg = document.getElementById('pp-run');
        if (dlg && dlg.open) dlg.close();
        var pk = document.getElementById('fx-pick');
        if (pk) pk.hidden = true;
        document.getElementById('fx-idle').hidden = true;
        document.getElementById('fx-run-state').textContent = 'Running';
        document.getElementById('fx-run-panel').scrollIntoView({ behavior: 'smooth', block: 'start' });
        document.getElementById('fx-prog').hidden = false;
        cancelBtn.hidden = false; contBtn.hidden = true; reviewBtn.hidden = true;
        act = act || AiActivity(document.getElementById('fx-activity'), {
            link: function (item) { return item.fix ? fixedUrl + '?fix=' + item.fix : (item.id ? editUrl + '?id=' + item.id : null); }
        });
        act.now(next || null, next ? 'Checking' : 'Picking up where it stopped');
        step();
    }
    function busyElsewhere() {
        if (runId && !stopped && contBtn.hidden && !cancelBtn.hidden) { alert('A run is going. Cancel it first, or wait for it to finish.'); return true; }
        return false;
    }
    startBtn.addEventListener('click', function () {
        if (busyElsewhere()) return;
        form('estimate').then(function (r) {
            if (!r.ok) { est.textContent = r.error; return; }
            if (!r.count) { est.textContent = 'Nothing to check in that choice.'; return; }
            var names = Array.prototype.map.call(sel.selectedOptions, function (o) { return o.textContent; });
            var where = names.length === 1 ? ' in ' + names[0] : (names.length ? ' in ' + names.length + ' chapters' : ' in every chapter');
            if (!confirm('Check ' + r.count + ' questions' + where + ', ' + costWords(r) + '?')) return;
            form('start').then(function (s) { if (s.ok) go(s.run, s.next); else { est.textContent = s.error; text.textContent = s.error; } });
        });
    });
    cancelBtn.addEventListener('click', function () {
        stopped = true;
        form('cancel', { run: runId }).then(function () {
            text.textContent += ' — cancelled. Resume it from the list below.';
            document.getElementById('fx-run-state').textContent = 'Cancelled';
            cancelBtn.hidden = true;
            reviewBtn.href = fixedUrl + '?run=' + runId + '&one=1';
            reviewBtn.hidden = false;
            if (act) act.idle('Cancelled. Everything checked so far is kept.');
        });
    });
    contBtn.addEventListener('click', function () { contBtn.hidden = true; stopped = false; act.now(null, 'Trying again'); step(); });
    // A chapter's Check button chooses just that chapter and starts with the
    // way of checking chosen in the window (the quick check first, unless changed).
    document.querySelectorAll('.fx-chapter').forEach(function (b) {
        b.addEventListener('click', function () {
            Array.prototype.forEach.call(sel.options, function (o) { o.selected = o.value === b.dataset.ch; });
            startBtn.click();
        });
    });
    document.querySelectorAll('.fx-resume').forEach(function (b) {
        b.addEventListener('click', function () {
            if (busyElsewhere()) return;
            form('resume', { run: b.dataset.run }).then(function () { go(+b.dataset.run); });
        });
    });

    // ---- questions ticked in the Questions list --------------------------------
    var pickGo = document.getElementById('fx-pick-go');
    if (pickGo) {
        pickGo.addEventListener('click', function () {
            pickGo.disabled = true;
            form('start_pick', { note: document.getElementById('fx-note').value }).then(function (s) {
                if (s.ok) go(s.run, s.next);
                else { pickGo.disabled = false; alert(s.error); }
            });
        });
        document.getElementById('fx-pick-drop').addEventListener('click', function () {
            form('drop_pick').then(function (r) { if (r.ok) location.href = r.back; });
        });
    }

    // ---- KaTeX scan ----------------------------------------------------------------
    var kxText = document.getElementById('kx-text');
    document.getElementById('kx-start').addEventListener('click', function () {
        var btn = this, seen = 0, bad = 0, first = true;
        btn.disabled = true;
        (function next(after) {
            form('scan_texts', { after: after }).then(function (r) {
                if (!r.ok) { kxText.textContent = r.error; btn.disabled = false; return; }
                var failures = {};
                r.rows.forEach(function (row) {
                    ['question', 'option1', 'option2', 'option3', 'option4', 'option5', 'option6', 'solution'].forEach(function (f) {
                        var msg = row[f] ? katexOk(row[f]) : null;
                        if (msg) { (failures[row.id] = failures[row.id] || {})[f] = msg; }
                    });
                });
                seen += r.rows.length;
                bad += Object.keys(failures).length;
                form('scan_results', { failures: JSON.stringify(failures), reset: first ? '1' : '' }).then(function () {
                    first = false;
                    kxText.textContent = seen + ' questions drawn, ' + bad + ' with LaTeX KaTeX cannot draw.';
                    if (r.rows.length && r.last) next(r.last);
                    else { kxText.textContent += ' Finished. Checks now give them the full look.'; btn.disabled = false; }
                });
            });
        })(0);
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
