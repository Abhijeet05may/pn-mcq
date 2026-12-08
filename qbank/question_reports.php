<?php

/**
 * Questions students have reported as wrong.
 *
 * One row per question, however many students reported it: five
 * reports of the same wrong answer key are one thing to fix.
 *
 * This sits in qbank/ because fixing a question is authoring. That is
 * also why nothing here says who reported it — no name, no phone
 * number, no attempt. An editor sees what is wrong, not who noticed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);

const REPORT_REASONS = [
    'answer'   => 'The answer marked correct is wrong',
    'question' => 'The question is unclear or incomplete',
    'figure'   => 'The figure is missing or wrong',
    'options'  => 'There is a mistake in the options',
    'other'    => 'Something else',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $questionId = (int)($_POST['question_id'] ?? 0);
    $action     = (string)($_POST['action'] ?? '');

    if ($questionId > 0 && in_array($action, ['resolved', 'dismissed'], true)) {
        $n = Db::run(
            "UPDATE question_reports
                SET status = ?, closed_at = NOW(), closed_by = ?
              WHERE question_id = ? AND status = 'open'",
            [$action, mb_substr((string)(Auth::user()['name'] ?? ''), 0, 120), $questionId]
        )->rowCount();

        flash($action === 'resolved'
            ? "Marked as fixed. $n report" . ($n === 1 ? '' : 's') . ' closed.'
            : "Dismissed. $n report" . ($n === 1 ? '' : 's') . ' closed.');
    }
    redirect('qbank/question_reports.php' . (($_POST['show'] ?? '') === 'closed' ? '?show=closed' : ''));
}

$show = ($_GET['show'] ?? '') === 'closed' ? 'closed' : 'open';
$statusSql = $show === 'open' ? "r.status = 'open'" : "r.status <> 'open'";

$groups = Db::all(
    "SELECT q.id, q.question, q.question_type, q.correct_options, q.numerical_answer,
            q.numerical_tolerance, q.is_active, c.name AS chapter_name, MAX(sj.name) AS subject_name,
            COUNT(*) AS reports, MAX(r.created_at) AS last_report
       FROM question_reports r
       JOIN questions q ON q.id = r.question_id
       LEFT JOIN chapters c ON c.id = q.chapter_id
       LEFT JOIN subjects sj ON sj.id = c.subject_id
      WHERE $statusSql
      GROUP BY q.id
      ORDER BY reports DESC, last_report DESC
      LIMIT 200"
);

// The individual reasons and notes for the questions on this page.
$details = [];
if ($groups) {
    $ids = array_map(static fn(array $g): int => (int)$g['id'], $groups);
    $in  = implode(',', array_fill(0, count($ids), '?'));
    foreach (
        Db::all(
            "SELECT r.question_id, r.reason, r.note, r.status, r.created_at, r.closed_by
               FROM question_reports r
              WHERE r.question_id IN ($in) AND $statusSql
              ORDER BY r.created_at DESC",
            $ids
        ) as $row
    ) {
        $details[(int)$row['question_id']][] = $row;
    }
}

$openCount = (int)Db::value("SELECT COUNT(DISTINCT question_id) FROM question_reports WHERE status = 'open'");

$pageTitle = 'Reported questions';
$area      = AREA_QBANK;
$navKey    = 'reported';
require __DIR__ . '/../includes/header.php';
?>

<div style="margin-bottom: var(--space-4); display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: center;">
    <a href="question_reports.php" class="btn <?= $show === 'open' ? 'btn-primary' : '' ?>">To look at (<?= $openCount ?>)</a>
    <a href="question_reports.php?show=closed" class="btn <?= $show === 'closed' ? 'btn-primary' : '' ?>">Closed</a>
    <span class="hint" style="margin-left: var(--space-3);">
        Students send these from the result page, after a test. Who sent a report is not recorded here.
    </span>
</div>

<?php if (!$groups): ?>
    <div class="panel">
        <div class="panel-body">
            <p class="hint"><?= $show === 'open' ? 'Nothing waiting. No student has reported a question that is still open.' : 'No closed reports yet.' ?></p>
        </div>
    </div>
<?php endif; ?>

<?php foreach ($groups as $g):
    $qid   = (int)$g['id'];
    $items = $details[$qid] ?? [];

    $byReason = [];
    foreach ($items as $it) {
        $byReason[$it['reason']] = ($byReason[$it['reason']] ?? 0) + 1;
    }
    arsort($byReason);
    $notes = array_values(array_filter(array_map(static fn(array $it): string => trim((string)$it['note']), $items)));
?>
    <div class="panel">
        <div class="panel-head" style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: center;">
            <span>Question #<?= $qid ?></span>
            <span class="pill pill-type-<?= e($g['question_type']) ?>"><?= e($g['question_type']) ?></span>
            <?php if (!$g['is_active']): ?>
                <span class="pill pill-warn">Hidden</span>
            <?php endif; ?>
            <span class="hint" style="font-weight: normal;">
                <?= e((Subject::many() && !empty($g['subject_name']) ? $g['subject_name'] . ' › ' : '') . ($g['chapter_name'] ?: 'No chapter')) ?> ·
                <?= (int)$g['reports'] ?> report<?= (int)$g['reports'] === 1 ? '' : 's' ?> ·
                latest <?= e(fmt_datetime($g['last_report'])) ?>
            </span>
        </div>
        <div class="panel-body">
            <div class="tex" style="margin-bottom: var(--space-3);"><?= rich((string)$g['question'], true) ?></div>
            <p class="hint" style="margin-bottom: var(--space-3);">
                Answer on record: <strong><?= e(Question::answerLabel($g)) ?></strong>
            </p>

            <ul style="margin: 0 0 var(--space-3); padding-left: var(--space-5);">
                <?php foreach ($byReason as $reason => $n): ?>
                    <li><?= e(REPORT_REASONS[$reason] ?? $reason) ?><?= $n > 1 ? ' — ' . (int)$n . ' students' : '' ?></li>
                <?php endforeach; ?>
            </ul>

            <?php if ($notes): ?>
                <div style="margin-bottom: var(--space-3);">
                    <div class="cell-sub">What they wrote</div>
                    <?php foreach (array_slice($notes, 0, 8) as $note): ?>
                        <div style="padding: var(--space-2) var(--space-3); margin-top: var(--space-2); background: var(--surface-sunken); border-radius: var(--radius);"><?= e($note) ?></div>
                    <?php endforeach; ?>
                    <?php if (count($notes) > 8): ?>
                        <p class="hint">and <?= count($notes) - 8 ?> more.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($show === 'closed' && $items): ?>
                <p class="hint">
                    <?= $items[0]['status'] === 'resolved' ? 'Marked as fixed' : 'Dismissed' ?><?= $items[0]['closed_by'] ? ' by ' . e($items[0]['closed_by']) : '' ?>.
                </p>
            <?php endif; ?>

            <div style="display: flex; gap: var(--space-2); flex-wrap: wrap;">
                <a href="question_edit.php?id=<?= $qid ?>" class="btn" target="_blank" rel="noopener">Open the question</a>
                <?php if (Ai::enabled()): ?>
                    <button type="button" class="btn js-ai-report" data-q="<?= $qid ?>">Ask the AI</button>
                <?php endif; ?>
                <?php if ($show === 'open'): ?>
                    <form method="post" action="question_reports.php">
                        <?= csrf_field() ?>
                        <input type="hidden" name="question_id" value="<?= $qid ?>">
                        <button type="submit" name="action" value="resolved" class="btn btn-primary">I have fixed it</button>
                        <button type="submit" name="action" value="dismissed" class="btn"
                            onclick="return confirm('Close these reports without changing the question?');">Nothing wrong — dismiss</button>
                    </form>
                <?php endif; ?>
            </div>
            <div class="notice notice-info" id="ai-report-<?= $qid ?>" style="margin-top: var(--space-3); white-space: pre-wrap;" hidden></div>
        </div>
    </div>
<?php endforeach; ?>

<?php if (Ai::enabled()): ?>
<script>
    document.querySelectorAll('.js-ai-report').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var q = btn.getAttribute('data-q');
            var out = document.getElementById('ai-report-' + q);
            var fd = new FormData();
            fd.append('_csrf', <?= json_encode(csrf_token()) ?>);
            fd.append('action', 'report');
            fd.append('question_id', q);
            btn.disabled = true;
            out.hidden = false;
            out.textContent = 'The AI is reading the question and the reports…';
            fetch(<?= json_encode(url('qbank/ai_tools.php')) ?>, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .catch(function () { return { ok: false, error: 'Could not reach the server.' }; })
                .then(function (res) {
                    btn.disabled = false;
                    out.textContent = res.ok ? 'AI opinion (check before acting): ' + res.text : res.error;
                });
        });
    });
</script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
