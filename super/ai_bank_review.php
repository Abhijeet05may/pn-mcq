<?php
/**
 * Super admin: have the reviewer AI read questions already in the bank
 * and flag the ones that look wrong. Flags only: nothing here changes a
 * question. Flagged questions also show under "Has problem" on the
 * question list, where an editor can fix them.
 *
 * Runs a few questions per request, called again and again by the page,
 * and skips questions already reviewed that nobody has edited since.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);
$staffId = (int)(Auth::user()['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'resolve') {
        Db::run('UPDATE ai_bank_reviews SET resolved = 1, resolved_by = ? WHERE id = ?', [$staffId, (int)($_POST['review_id'] ?? 0)]);
        flash('Marked resolved.');
        redirect('super/ai_bank_review.php' . (isset($_POST['page']) ? '?page=' . (int)$_POST['page'] : ''));
    }

    header('Content-Type: application/json');
    [$rp] = AiGenerator::reviewerModel();
    if (Ai::apiKey($rp) === null) {
        echo json_encode(['ok' => false, 'error' => 'There is no API key for the reviewer (' . Ai::PROVIDERS[$rp]['label'] . '). Add it on the AI helpers page.']);
        exit;
    }

    if ($action === 'start') {
        $chapters = array_values(array_filter(array_map('intval', (array)($_POST['chapters'] ?? []))));
        $_SESSION['aibank'] = ['chapters' => $chapters];
        $first = AiGenerator::bankQueue($chapters, 1);
        echo json_encode(['ok' => true, 'left' => AiGenerator::bankQueueCount($chapters),
            'next' => $first ? AiFixer::describeQuestion($first[0]) : null]);
        exit;
    }

    if ($action === 'step') {
        $chapters = $_SESSION['aibank']['chapters'] ?? null;
        if (!is_array($chapters)) {
            echo json_encode(['ok' => false, 'error' => 'Press Start again.']);
            exit;
        }
        @set_time_limit(120);
        if ((int)Db::value("SELECT GET_LOCK('aibank_review', 0)") !== 1) {
            echo json_encode(['ok' => true, 'busy' => true, 'left' => AiGenerator::bankQueueCount($chapters)]);
            exit;
        }
        // One question per request, so the page can say which one is being
        // read; a second request asking would wait behind the session lock.
        $reviewed = 0;
        $problems = 0;
        $message = null;
        $log = [];
        try {
            $room = AiGenerator::bankDailyLimit() - AiClient::itemsToday('aibank-items');
            $next = AiGenerator::bankQueue($chapters, 1);
            if ($room <= 0) {
                $message = 'Today\'s limit of ' . AiGenerator::bankDailyLimit() . ' reviewed questions is reached. Carry on tomorrow.';
            } elseif ($next) {
                $st = AiGenerator::reviewBankQuestion($next[0]);
                $reviewed++;
                $rev = Db::one('SELECT * FROM ai_bank_reviews WHERE question_id = ? ORDER BY id DESC LIMIT 1', [$next[0]]);
                $labels = array_values(array_unique(array_map(static fn($i) => AiGenerator::ISSUE_LABELS[$i['type']] ?? 'Other', AiGenerator::issues($rev['review_issues'] ?? null))));
                if ($st === 'problem') {
                    $problems++;
                }
                $log[] = (AiFixer::describeQuestion($next[0]) ?? ['id' => $next[0]]) + [
                    'result' => match ($st) {
                        'pass'  => 'looks right',
                        'error' => 'the reviewer did not answer',
                        default => 'flagged: ' . ($labels ? implode(', ', $labels) : 'answer may be wrong'),
                    },
                    'kind'  => $st === 'pass' ? 'clean' : ($st === 'error' ? 'error' : 'flag'),
                    'model' => $rev['review_model'] ?? null,
                ];
                if ($st === 'error') {
                    // The provider is failing; stop rather than burn the queue.
                    $message = 'The reviewer did not answer. Press Continue to try again.';
                }
            }
        } finally {
            Db::value("SELECT RELEASE_LOCK('aibank_review')");
        }
        $left = AiGenerator::bankQueueCount($chapters);
        $upcoming = $left ? AiGenerator::bankQueue($chapters, 1) : [];
        echo json_encode(['ok' => true, 'reviewed' => $reviewed, 'problems' => $problems, 'left' => $left,
            'done' => $left === 0, 'message' => $message, 'log' => $log,
            'next' => $upcoming ? AiFixer::describeQuestion($upcoming[0]) : null]);
        exit;
    }
    echo json_encode(['ok' => false, 'error' => 'Unknown request.']);
    exit;
}

// Questions still to review, per chapter, for the choice and the estimate.
$queue = [];
foreach (Db::all('SELECT q.chapter_id, COUNT(*) n FROM questions q
                    LEFT JOIN ai_bank_reviews r ON r.question_id = q.id AND r.question_updated_at = q.updated_at
                   WHERE r.id IS NULL AND ' . Question::bankSql('q') . ' GROUP BY q.chapter_id') as $r) {
    $queue[(int)$r['chapter_id']] = (int)$r['n'];
}
$chapters = Db::all('SELECT id, name, category FROM chapters ORDER BY category, sort_order, name');
// Entered in dollars on AI helpers; shown here in rupees.
$perQuestion = (float)(get_setting('aibank_cost_per_question') ?? 0.002) * AiGenerator::usdInrRate();

$perPage = 50;
$page = max(1, (int)($_GET['page'] ?? 1));
$total = (int)Db::value("SELECT COUNT(*) FROM ai_bank_reviews WHERE review_status IN ('problem','error') AND resolved = 0");
$flags = Db::all(
    "SELECT r.*, q.question, q.correct_options, q.question_type, q.numerical_answer, c.name AS chapter_name, c.category
       FROM ai_bank_reviews r JOIN questions q ON q.id = r.question_id JOIN chapters c ON c.id = q.chapter_id
      WHERE r.review_status IN ('problem','error') AND r.resolved = 0
      ORDER BY r.id DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage)
);
$todayDone = AiClient::itemsToday('aibank-items');
[$rp, $rm] = AiGenerator::reviewerModel();
$waiting = array_sum($queue);
$hasKey = Ai::apiKey($rp) !== null;

$pageTitle = 'AI review of the bank';
$area      = AREA_SUPER;
$navKey    = 'super-aibank';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';
?>
<?= pp_assets() ?>
<style>
.bank-pick { max-height: 280px; overflow: auto; border: 1px solid var(--border); border-radius: var(--radius); padding: var(--space-2) var(--space-3); display: grid; gap: 6px; }
.bank-pick[hidden] { display: none; }
.bank-pick small { color: var(--text-muted); }
.bank-est { margin: 0; font-weight: 600; font-size: 14px; }
.bank-q { max-width: 420px; }
.bank-q .hint { max-height: 3em; overflow: hidden; margin: 2px 0 0; }
.bank-labels .pill { margin: 0 4px 4px 0; }
.bank-run[hidden] { display: none; }
.bank-run .ai-progress { margin: 0 0 var(--space-3); }
</style>

<div class="ps-head">
    <div class="grow">
        <h2>AI review of the bank</h2>
        <p>The reviewer (<?= e(Ai::PROVIDERS[$rp]['label']) ?>, <?= e($rm) ?>) solves each question without being told the answer and reports what looks wrong. Questions are never changed here; questions already reviewed and not edited since are skipped.</p>
    </div>
    <div class="ps-actions">
        <a class="btn" href="<?= e(url('super/ai.php')) ?>">AI settings</a>
        <?= pp_button('bank', 'Start a review', 'btn btn-primary') ?>
    </div>
</div>

<?php if (!$hasKey): ?>
    <div class="notice notice-warn">There is no API key for the reviewer (<?= e(Ai::PROVIDERS[$rp]['label']) ?>). Add it on the <a href="<?= e(url('super/ai.php')) ?>">AI helpers</a> page before starting.</div>
<?php endif; ?>

<div class="ps-figs">
    <div class="ps-fig"><b><?= number_format($waiting) ?></b><span>Questions waiting for a review</span></div>
    <div class="ps-fig"><b><?= number_format($total) ?></b><span>Flagged, not yet resolved</span></div>
    <div class="ps-fig"><b><?= (int)$todayDone ?> / <?= AiGenerator::bankDailyLimit() ?></b><span>Reviewed today (daily limit)</span></div>
    <div class="ps-fig"><b>₹<?= number_format($perQuestion, 2) ?></b><span>About this much per question</span></div>
</div>

<section class="ui-card bank-run" id="bank-run" hidden>
    <div class="ui-card-header"><h3 class="ui-card-title">Review running</h3><p class="ui-card-desc">Keep this page open. Stop at any time; Continue carries on where it left off.</p></div>
    <div class="ui-card-content">
        <div class="ai-progress" id="bank-prog"><div class="ai-progress-bar" id="bank-bar" style="width: 0%"></div></div>
        <p id="bank-text" class="hint"></p>
        <div id="bank-activity" hidden></div>
    </div>
    <div class="ui-card-footer">
        <button type="button" class="btn" id="bank-stop">Stop</button>
        <button type="button" class="btn btn-primary" id="bank-go" hidden>Continue</button>
    </div>
</section>

<div class="panel">
    <div class="panel-head panel-head-split"><span>Flagged and not yet resolved</span><span class="pill<?= $total ? ' pill-warn' : '' ?>"><?= $total ?></span></div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Question</th><th>Chapter</th><th>What looks wrong</th><th>Key / reviewer</th><th class="actions"></th></tr></thead>
            <tbody>
            <?php if (!$flags): ?>
                <tr><td colspan="5"><div class="empty-state"><strong>Nothing flagged</strong>Questions the reviewer has doubts about appear here.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($flags as $f):
                $issues = AiGenerator::issues($f['review_issues']);
                $labels = array_unique(array_map(static fn($i) => AiGenerator::ISSUE_LABELS[$i['type']] ?? 'Other', $issues));
                if ($f['review_agrees'] === 0 && !in_array(AiGenerator::ISSUE_LABELS['answer'], $labels, true)) {
                    array_unshift($labels, AiGenerator::ISSUE_LABELS['answer']);
                }
                $keyText = $f['question_type'] === 'numerical'
                    ? (string)(float)$f['numerical_answer']
                    : implode(', ', array_map('option_letter', parse_options((string)$f['correct_options'])));
                $mineText = $f['question_type'] === 'numerical'
                    ? (string)$f['review_answer']
                    : implode(', ', array_map('option_letter', parse_options((string)$f['review_answer']))); ?>
                <tr>
                    <td class="bank-q">
                        <a class="cell-main" href="<?= e(url('qbank/question_edit.php?id=' . (int)$f['question_id'])) ?>">#<?= (int)$f['question_id'] ?></a>
                        <div class="hint"><?= e(mb_substr(RichText::plain((string)$f['question']), 0, 200)) ?></div>
                    </td>
                    <td><?= e($f['chapter_name']) ?><div class="cell-sub"><?= e($f['category']) ?></div></td>
                    <td class="bank-labels">
                        <?php if ($f['review_status'] === 'error'): ?>
                            <span class="pill pill-danger">Reviewer failed</span>
                        <?php endif; ?>
                        <?php foreach ($labels as $l): ?><span class="pill pill-warn"><?= e($l) ?></span><?php endforeach; ?>
                        <?php foreach ($issues as $i): ?><div class="hint"><?= e($i['detail']) ?></div><?php endforeach; ?>
                    </td>
                    <td><?= e($keyText ?: '—') ?> / <?= e($mineText ?: '—') ?></td>
                    <td class="actions">
                        <div class="actions-wrap">
                            <a class="btn btn-sm" href="<?= e(url('qbank/question_edit.php?id=' . (int)$f['question_id'])) ?>">Open</a>
                            <form method="post" action="ai_bank_review.php" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="resolve">
                                <input type="hidden" name="review_id" value="<?= (int)$f['id'] ?>">
                                <input type="hidden" name="page" value="<?= $page ?>">
                                <button type="submit" class="btn btn-sm">Mark resolved</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($total > $perPage): ?>
        <div class="pager">
            <?php foreach (page_window($page, (int)ceil($total / $perPage)) as $p): ?>
                <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="?page=<?= $p ?>"><?= $p ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?= pp_open('bank', 'Start a review', 'Pick what the reviewer reads. Each day stops at the daily limit.', false) ?>
<form id="bank-form">
    <?= csrf_field() ?>
    <div class="pp-body">
        <label class="ui-switch-row">
            <span><b>All chapters</b><small><?= number_format($waiting) ?> questions waiting across the bank</small></span>
            <span class="ui-switch"><input type="checkbox" id="pick-all" checked><span class="track" aria-hidden="true"></span></span>
        </label>
        <div id="pick-list" class="bank-pick" hidden>
            <?php foreach ($chapters as $c): $n = $queue[(int)$c['id']] ?? 0; ?>
                <label class="check-inline">
                    <input type="checkbox" name="chapters[]" value="<?= (int)$c['id'] ?>" data-n="<?= $n ?>">
                    <span><?= e($c['name']) ?> <small>— <?= e($c['category']) ?>, <?= $n ?> to review</small></span>
                </label>
            <?php endforeach; ?>
        </div>
        <p id="estimate" class="bank-est"></p>
        <p id="bank-err" class="pp-warn" hidden></p>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="button" class="btn btn-primary" id="bank-start">Start</button></div>
</form>
<?= pp_close() ?>

<script src="<?= e(asset_url('assets/js/ai-activity.js')) ?>"></script>
<script>
(function () {
    var queue = <?= json_encode($queue) ?>;
    var perQ = <?= json_encode($perQuestion) ?>;
    var all = document.getElementById('pick-all');
    var list = document.getElementById('pick-list');
    var boxes = Array.from(list.querySelectorAll('input[type=checkbox]'));
    var est = document.getElementById('estimate');
    var err = document.getElementById('bank-err');
    var dlg = document.getElementById('pp-bank');
    var startBtn = document.getElementById('bank-start');
    var run = document.getElementById('bank-run');
    var stopBtn = document.getElementById('bank-stop');
    var goBtn = document.getElementById('bank-go');
    var bar = document.getElementById('bank-bar');
    var text = document.getElementById('bank-text');
    var csrf = document.querySelector('#bank-form input[name="_csrf"]').value;
    var stopped = false, first = 0, picked = [];

    function count() {
        if (all.checked) return Object.values(queue).reduce(function (a, b) { return a + b; }, 0);
        return boxes.filter(function (b) { return b.checked; }).reduce(function (a, b) { return a + Number(b.getAttribute('data-n')); }, 0);
    }
    function estimate() {
        var n = count();
        est.textContent = 'Estimated cost: ' + n + ' questions × ₹' + perQ.toFixed(2) + ' ≈ ₹' + (n * perQ).toFixed(2) + '. Each day stops at the daily limit.';
    }
    function fail(msg) { err.textContent = msg; err.hidden = false; }
    all.addEventListener('change', function () { list.hidden = all.checked; estimate(); });
    boxes.forEach(function (b) { b.addEventListener('change', estimate); });
    estimate();

    function post(fd) {
        fd.append('_csrf', csrf);
        return fetch('ai_bank_review.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { ok: false, error: 'Could not reach the server.' }; });
    }
    function show(res) {
        var done = first ? first - res.left : 0;
        bar.style.width = (first ? Math.round(100 * done / first) : 100) + '%';
        text.textContent = done + ' of ' + first + ' reviewed' + (res.left ? ', ' + res.left + ' to go.' : '. Finished; reload the page to see the flags.');
    }
    function paused(msg) {
        text.textContent += msg ? ' ' + msg : '';
        stopBtn.hidden = true;
        goBtn.hidden = false;
    }
    var act = null;
    var editUrl = <?= json_encode(url('qbank/question_edit.php')) ?>;
    function step() {
        if (stopped) return;
        var fd = new FormData();
        fd.append('action', 'step');
        post(fd).then(function (res) {
            if (!res.ok) { text.textContent = res.error; act.idle(res.error); paused(''); return; }
            show(res);
            (res.log || []).forEach(function (item) { act.done(item); });
            if (res.message) { act.idle(res.message); paused(res.message); return; }
            if (!res.done) {
                if (!res.busy) act.now(res.next, 'Reviewing');
                setTimeout(step, res.busy ? 1500 : 100);
            } else {
                stopBtn.hidden = true;
                act.idle('Finished. Reload the page to see the flags.');
            }
        });
    }
    // Start (from the window) and Continue (on the page) send the same choice.
    function begin(onFail) {
        var fd = new FormData();
        fd.append('action', 'start');
        picked.forEach(function (id) { fd.append('chapters[]', id); });
        return post(fd).then(function (res) {
            if (!res.ok) { onFail(res.error); return; }
            first = res.left;
            stopped = false;
            run.hidden = false;
            stopBtn.hidden = false;
            goBtn.hidden = true;
            act = act || AiActivity(document.getElementById('bank-activity'), {
                link: function (item) { return item.id ? editUrl + '?id=' + item.id : null; }
            });
            act.now(res.next, 'Reviewing');
            step();
            return true;
        });
    }
    startBtn.addEventListener('click', function () {
        err.hidden = true;
        var n = count();
        if (!n) { fail('Nothing to review in that choice.'); return; }
        if (!confirm('Review ' + n + ' questions, at about ₹' + (n * perQ).toFixed(2) + '?')) return;
        picked = all.checked ? [] : boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
        startBtn.disabled = true;
        begin(fail).then(function (ok) {
            startBtn.disabled = false;
            if (ok) {
                if (dlg.open) dlg.close();
                run.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        });
    });
    goBtn.addEventListener('click', function () { begin(function (m) { text.textContent = m; }); });
    stopBtn.addEventListener('click', function () {
        stopped = true;
        paused('');
        if (act) act.idle('Stopped. Continue carries on where it left off.');
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
