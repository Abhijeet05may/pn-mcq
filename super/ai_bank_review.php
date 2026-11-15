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
                   WHERE r.id IS NULL GROUP BY q.chapter_id') as $r) {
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

$pageTitle = 'AI review of the bank';
$area      = AREA_SUPER;
$navKey    = 'super-aibank';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
    <div class="panel-head panel-head-split">
        <span>Review questions already in the bank</span>
        <span class="pill"><?= (int)$todayDone ?> of <?= AiGenerator::bankDailyLimit() ?> today</span>
    </div>
    <div class="panel-body">
        <p style="margin-top: 0;">
            The reviewer (<?= e(Ai::PROVIDERS[$rp]['label']) ?>, <?= e($rm) ?>) solves each question without being told the answer and reports what looks wrong.
            Questions are never changed here. Questions already reviewed and not edited since are skipped.
        </p>
        <form id="bank-form">
            <?= csrf_field() ?>
            <label class="check-inline"><input type="checkbox" id="pick-all" checked> <span>All chapters</span></label>
            <div id="pick-list" class="bank-pick" hidden>
                <?php foreach ($chapters as $c): $n = $queue[(int)$c['id']] ?? 0; ?>
                    <label class="check-inline">
                        <input type="checkbox" name="chapters[]" value="<?= (int)$c['id'] ?>" data-n="<?= $n ?>">
                        <span><?= e($c['name']) ?> <span class="hint">— <?= e($c['category']) ?>, <?= $n ?> to review</span></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <p id="estimate" style="font-weight: 600;"></p>
            <div style="display: flex; gap: var(--space-2); flex-wrap: wrap;">
                <button type="button" class="btn btn-primary" id="bank-start">Start</button>
                <button type="button" class="btn" id="bank-stop" hidden>Stop</button>
            </div>
            <div class="ai-progress" style="margin-top: var(--space-4);" hidden id="bank-prog"><div class="ai-progress-bar" id="bank-bar" style="width: 0%"></div></div>
            <p id="bank-text" class="hint"></p>
            <div id="bank-activity" hidden></div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head">Flagged and not yet resolved · <?= $total ?></div>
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
                    <td style="max-width: 420px;">
                        <a href="<?= e(url('qbank/question_edit.php?id=' . (int)$f['question_id'])) ?>">#<?= (int)$f['question_id'] ?></a>
                        <div class="hint" style="max-height: 3em; overflow: hidden;"><?= e(mb_substr(RichText::plain((string)$f['question']), 0, 200)) ?></div>
                    </td>
                    <td><?= e($f['chapter_name']) ?><div class="hint"><?= e($f['category']) ?></div></td>
                    <td>
                        <?php if ($f['review_status'] === 'error'): ?>
                            <span class="pill pill-warn">Reviewer failed</span>
                        <?php endif; ?>
                        <?php foreach ($labels as $l): ?><span class="pill pill-warn" style="margin: 0 4px 4px 0;"><?= e($l) ?></span><?php endforeach; ?>
                        <?php foreach ($issues as $i): ?><div class="hint"><?= e($i['detail']) ?></div><?php endforeach; ?>
                    </td>
                    <td><?= e($keyText ?: '—') ?> / <?= e($mineText ?: '—') ?></td>
                    <td class="actions">
                        <a class="btn btn-sm" href="<?= e(url('qbank/question_edit.php?id=' . (int)$f['question_id'])) ?>">Open</a>
                        <form method="post" action="ai_bank_review.php" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="resolve">
                            <input type="hidden" name="review_id" value="<?= (int)$f['id'] ?>">
                            <input type="hidden" name="page" value="<?= $page ?>">
                            <button type="submit" class="btn btn-sm">Mark resolved</button>
                        </form>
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

<style>
.bank-pick { max-height: 280px; overflow: auto; border: 1px solid var(--border); border-radius: var(--radius); padding: var(--space-2) var(--space-3); margin: var(--space-2) 0; }
</style>

<script src="<?= e(asset_url('assets/js/ai-activity.js')) ?>"></script>
<script>
(function () {
    var queue = <?= json_encode($queue) ?>;
    var perQ = <?= json_encode($perQuestion) ?>;
    var all = document.getElementById('pick-all');
    var list = document.getElementById('pick-list');
    var boxes = Array.from(list.querySelectorAll('input[type=checkbox]'));
    var est = document.getElementById('estimate');
    var startBtn = document.getElementById('bank-start');
    var stopBtn = document.getElementById('bank-stop');
    var prog = document.getElementById('bank-prog');
    var bar = document.getElementById('bank-bar');
    var text = document.getElementById('bank-text');
    var csrf = document.querySelector('#bank-form input[name="_csrf"]').value;
    var stopped = false, first = 0;

    function count() {
        if (all.checked) return Object.values(queue).reduce(function (a, b) { return a + b; }, 0);
        return boxes.filter(function (b) { return b.checked; }).reduce(function (a, b) { return a + Number(b.getAttribute('data-n')); }, 0);
    }
    function estimate() {
        var n = count();
        est.textContent = 'Estimated cost: ' + n + ' questions × ₹' + perQ.toFixed(2) + ' ≈ ₹' + (n * perQ).toFixed(2) + '. Each day stops at the daily limit.';
    }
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
    var act = null;
    var editUrl = <?= json_encode(url('qbank/question_edit.php')) ?>;
    function step() {
        if (stopped) return;
        var fd = new FormData();
        fd.append('action', 'step');
        post(fd).then(function (res) {
            if (!res.ok) { text.textContent = res.error; act.idle(res.error); stopBtn.hidden = true; startBtn.hidden = false; startBtn.textContent = 'Continue'; return; }
            show(res);
            (res.log || []).forEach(function (item) { act.done(item); });
            if (res.message) { text.textContent += ' ' + res.message; act.idle(res.message); stopBtn.hidden = true; startBtn.hidden = false; startBtn.textContent = 'Continue'; return; }
            if (!res.done) {
                if (!res.busy) act.now(res.next, 'Reviewing');
                setTimeout(step, res.busy ? 1500 : 100);
            } else {
                stopBtn.hidden = true;
                act.idle('Finished. Reload the page to see the flags.');
            }
        });
    }
    startBtn.addEventListener('click', function () {
        var n = count();
        if (!n) { text.textContent = 'Nothing to review in that choice.'; return; }
        if (!confirm('Review ' + n + ' questions, at about ₹' + (n * perQ).toFixed(2) + '?')) return;
        var fd = new FormData();
        fd.append('action', 'start');
        if (!all.checked) boxes.filter(function (b) { return b.checked; }).forEach(function (b) { fd.append('chapters[]', b.value); });
        post(fd).then(function (res) {
            if (!res.ok) { text.textContent = res.error; return; }
            first = res.left;
            stopped = false;
            prog.hidden = false;
            startBtn.hidden = true;
            stopBtn.hidden = false;
            act = act || AiActivity(document.getElementById('bank-activity'), {
                link: function (item) { return item.id ? editUrl + '?id=' + item.id : null; }
            });
            act.now(res.next, 'Reviewing');
            step();
        });
    });
    stopBtn.addEventListener('click', function () {
        stopped = true;
        stopBtn.hidden = true;
        startBtn.hidden = false;
        startBtn.textContent = 'Continue';
        if (act) act.idle('Stopped. Continue carries on where it left off.');
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
