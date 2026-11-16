<?php
/**
 * Read what the AI wrote and decide: approve, edit or reject.
 *
 * Each card shows the generator's question and answer next to the
 * reviewer's own answer, its complaints, the formatting it fixed and any
 * question in the bank it looks too much like. Nothing on this page
 * shows anything about a student.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('ai_generator');

$tabs = [
    'attention' => ['Needs attention', "g.status = 'needs_attention'"],
    'drafts'    => ['Drafts',          "g.status = 'draft'"],
    'approved'  => ['Approved',        "g.status = 'approved'"],
    'rejected'  => ['Rejected',        "g.status = 'rejected'"],
    'audit'     => ['Audit',           null],
    'runs'      => ['Runs',            null],
];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? (string)$_GET['tab'] : 'attention';

// One draft by id (from a "similar to" link): show it on its own tab.
$oneId = (int)($_GET['id'] ?? 0);
if ($oneId) {
    $st = Db::value('SELECT status FROM ai_gen_questions WHERE id = ?', [$oneId]);
    $tab = match ($st) { 'draft' => 'drafts', 'approved' => 'approved', 'rejected' => 'rejected', default => 'attention' };
}

$f = [
    'chapter_id'    => (int)($_GET['chapter_id'] ?? 0),
    'difficulty'    => in_array($_GET['difficulty'] ?? '', AiGenerator::LEVELS, true) ? $_GET['difficulty'] : '',
    'question_type' => isset(AiGenerator::TYPES[$_GET['question_type'] ?? '']) ? $_GET['question_type'] : '',
    'run'           => (int)($_GET['run'] ?? 0),
    'review_status' => in_array($_GET['review_status'] ?? '', ['pending', 'pass', 'fixed', 'problem', 'error'], true) ? $_GET['review_status'] : '',
];

$where = [];
$params = [];
if ($oneId) {
    $where[] = 'g.id = ?';
    $params[] = $oneId;
}
if ($f['chapter_id']) { $where[] = 'g.chapter_id = ?'; $params[] = $f['chapter_id']; }
if ($f['difficulty'] !== '') { $where[] = 'g.difficulty = ?'; $params[] = $f['difficulty']; }
if ($f['question_type'] !== '') { $where[] = 'g.question_type = ?'; $params[] = $f['question_type']; }
if ($f['run']) { $where[] = 'g.run_id = ?'; $params[] = $f['run']; }
if ($f['review_status'] !== '') { $where[] = 'g.review_status = ?'; $params[] = $f['review_status']; }
$filterSql = $where ? ' AND ' . implode(' AND ', $where) : '';

$tabCounts = [];
foreach ($tabs as $k => [, $cond]) {
    if ($cond !== null) {
        $tabCounts[$k] = (int)Db::value("SELECT COUNT(*) FROM ai_gen_questions g WHERE $cond$filterSql", $params);
    }
}

$perPage = 20;
$page = max(1, (int)($_GET['page'] ?? 1));
$rows = [];
$total = 0;
if ($tabs[$tab][1] !== null) {
    $total = $tabCounts[$tab];
    $page = min($page, max(1, (int)ceil($total / $perPage)));
    $rows = Db::all(
        "SELECT g.*, c.name AS chapter_name, t.name AS topic_name FROM ai_gen_questions g JOIN chapters c ON c.id = g.chapter_id
           LEFT JOIN topics t ON t.id = g.topic_id
          WHERE {$tabs[$tab][1]}$filterSql ORDER BY g.id DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage),
        $params
    );
} elseif ($tab === 'audit') {
    $rows = AiGenerator::auditSample();
}
$rate = AiGenerator::auditRate();

$runs = [];
$runsPager = null;
if ($tab === 'runs') {
    // 20 a page, filtered by status (?rs=), as on the generator.
    $runsStatus = isset(AiGenerator::RUN_STATUSES[(string)($_GET['rs'] ?? '')]) ? (string)$_GET['rs'] : '';
    $runsData = AiGenerator::runsPage((int)($_GET['p'] ?? 1), 20, $runsStatus);
    $runs = $runsData['rows'];
    $runsPager = $runsData + ['status' => $runsStatus, 'counts' => AiGenerator::runCounts(), 'link' => static fn(int $p, string $st): string =>
        'ai_review.php?' . http_build_query(array_filter(['tab' => 'runs', 'rs' => $st ?: null, 'p' => $p > 1 ? $p : null]))];
}
$chapters = Db::all('SELECT DISTINCT c.id, c.name, c.category FROM chapters c JOIN ai_gen_questions g ON g.chapter_id = c.id ORDER BY c.category, c.name');

$return = http_build_query(array_filter(['tab' => $tab] + $f + ['page' => $page > 1 ? $page : null]));
$letters = static fn(?string $csv): string => implode(', ', array_map('option_letter', parse_options((string)$csv))) ?: '—';
$number = static fn($v): string => $v === null || $v === '' ? '—' : rtrim(rtrim(number_format((float)$v, 6, '.', ''), '0'), '.');

$pageTitle = 'AI review';
$area      = AREA_QBANK;
$navKey    = 'ai-review';
require __DIR__ . '/../includes/header.php';
?>

<?php if ($rate['rate'] !== null && $rate['rate'] > 5): ?>
    <div class="notice notice-error">
        <?= e($rate['wrong']) ?> of <?= e($rate['audited']) ?> audited auto-approved questions (<?= e($rate['rate']) ?>%) were wrong.
        Above 5%, auto-approve should be switched off (Super admin → AI helpers).
    </div>
<?php endif; ?>

<div class="tab-row">
    <?php foreach ($tabs as $k => [$label]): ?>
        <a class="btn btn-sm <?= $k === $tab ? 'btn-primary' : '' ?>" href="?<?= e(http_build_query(array_filter(['tab' => $k] + ($k === 'audit' || $k === 'runs' ? [] : $f)))) ?>"
           <?= $k === $tab ? 'aria-current="page"' : '' ?>><?= e($label) ?><?= isset($tabCounts[$k]) ? ' · ' . $tabCounts[$k] : '' ?></a>
    <?php endforeach; ?>
    <a class="btn btn-sm" href="ai_generate.php" style="margin-left: auto;">Generate more</a>
</div>

<?php if ($tab === 'runs'): ?>
    <div class="panel">
        <div class="panel-head">Runs</div>
        <?php require __DIR__ . '/../includes/ai_runs_table.php'; ?>
    </div>
<?php elseif ($tab === 'audit'): ?>
    <div class="panel">
        <div class="panel-body">
            <p style="margin: 0;">
                Today's sample: up to <?= AiGenerator::auditDaily() ?> questions that went into the bank by auto-approve and nobody has checked yet.
                Mark each one Correct or Wrong. Wrong hides the question from students at once.
            </p>
            <p class="hint" style="margin: var(--space-2) 0 0;">
                Audited so far: <?= (int)$rate['audited'] ?>, wrong: <?= (int)$rate['wrong'] ?><?= $rate['rate'] !== null ? ' (' . e($rate['rate']) . '%)' : '' ?>.
            </p>
        </div>
    </div>
<?php else: ?>
    <form method="get" class="panel" style="margin-bottom: var(--space-4);">
        <div class="panel-body field-row" style="margin-bottom: 0;">
            <input type="hidden" name="tab" value="<?= e($tab) ?>">
            <div class="form-group">
                <label class="form-label" for="f-ch">Chapter</label>
                <select id="f-ch" name="chapter_id" class="form-control">
                    <option value="">Any</option>
                    <?php foreach ($chapters as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $f['chapter_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?> — <?= e($c['category']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="f-lv">Level</label>
                <select id="f-lv" name="difficulty" class="form-control">
                    <option value="">Any</option>
                    <?php foreach (AiGenerator::LEVELS as $l): ?>
                        <option value="<?= e($l) ?>" <?= $f['difficulty'] === $l ? 'selected' : '' ?>><?= e(ucfirst($l)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="f-ty">Type</label>
                <select id="f-ty" name="question_type" class="form-control">
                    <option value="">Any</option>
                    <?php foreach (AiGenerator::TYPES as $t => $l): ?>
                        <option value="<?= e($t) ?>" <?= $f['question_type'] === $t ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="f-run">Run</label>
                <input type="number" id="f-run" name="run" class="form-control" min="1" value="<?= $f['run'] ?: '' ?>" placeholder="Any">
            </div>
            <div class="form-group">
                <label class="form-label" for="f-rs">Reviewer said</label>
                <select id="f-rs" name="review_status" class="form-control">
                    <option value="">Anything</option>
                    <?php foreach (['pass' => 'Pass', 'fixed' => 'Pass after formatting fixes', 'problem' => 'Problem', 'error' => 'Reviewer failed', 'pending' => 'Not checked yet'] as $k => $l): ?>
                        <option value="<?= e($k) ?>" <?= $f['review_status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group" style="flex: 0 0 auto;">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a class="btn" href="?tab=<?= e($tab) ?>">Clear</a>
            </div>
        </div>
    </form>
<?php endif; ?>

<?php if (in_array($tab, ['attention', 'drafts'], true) && $rows): ?>
    <form method="post" action="ai_review_action.php" id="bulk-form" class="panel"
          onsubmit="return confirm('Approve every ticked question?');">
        <div class="panel-body" style="display: flex; gap: var(--space-3); align-items: center; flex-wrap: wrap;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="bulk_approve">
            <input type="hidden" name="return" value="<?= e($return) ?>">
            <?php $tickable = count(array_filter($rows, [AiGenerator::class, 'bulkApprovable'])); ?>
            <label class="check-inline"><input type="checkbox" id="bulk-all"> <span>Tick all that can be approved together</span></label>
            <button type="submit" class="btn btn-primary" id="bulk-go" disabled>Approve ticked</button>
            <span class="hint"><?= $tickable ?> of <?= count($rows) ?> on this page can be ticked: those the reviewer passed, with no similarity warning. Each other card says why not. Look at a figure before you tick it.</span>
        </div>
    </form>
<?php endif; ?>

<?php if (!$rows && $tab !== 'runs'): ?>
    <div class="panel"><div class="panel-body"><div class="empty-state"><strong>Nothing here</strong>
        <?= $tab === 'audit' ? 'No auto-approved questions are waiting to be checked.' : 'No AI questions match.' ?></div></div></div>
<?php endif; ?>

<?php foreach ($rows as $g):
    $key = parse_options((string)$g['correct_options']);
    $mine = parse_options((string)$g['review_answer']);
    $issues = AiGenerator::issues($g['review_issues']);
    $fixes = json_decode((string)$g['review_fixes'], true) ?: [];
    $open = in_array($g['status'], ['draft', 'needs_attention'], true); ?>
    <article class="panel review-q" id="g-<?= (int)$g['id'] ?>">
        <div class="panel-head review-head">
            <span>
                <?php if ($open && $tab !== 'audit' && AiGenerator::bulkApprovable($g)): ?>
                    <input type="checkbox" class="bulk-cb" name="ids[]" value="<?= (int)$g['id'] ?>" form="bulk-form" aria-label="Tick draft <?= (int)$g['id'] ?>">
                <?php endif; ?>
                <?php $blockers = $open && $tab !== 'audit' ? AiGenerator::bulkBlockers($g) : []; ?>
                #<?= (int)$g['id'] ?> · <?= e($g['chapter_name']) ?><?= !empty($g['topic_name']) ? ' — ' . e($g['topic_name']) : '' ?> · <?= e(ucfirst($g['difficulty'])) ?> · <?= e(AiGenerator::TYPES[$g['question_type']] ?? $g['question_type']) ?>
                <?php if ($g['run_id']): ?><span class="hint"> · run <?= (int)$g['run_id'] ?></span><?php endif; ?>
                <?php if ($blockers): ?><span class="hint"> · cannot be ticked: <?= e(implode('; ', $blockers)) ?></span><?php endif; ?>
            </span>
            <span style="display: flex; gap: var(--space-2); flex-wrap: wrap;">
                <?php if ($g['review_status'] === 'pending'): ?>
                    <span class="pill">Not checked yet</span>
                <?php elseif ($g['review_status'] === 'error'): ?>
                    <span class="pill pill-warn">Reviewer failed</span>
                <?php elseif ($g['review_agrees']): ?>
                    <span class="pill pill-ok">Both models agree</span>
                <?php else: ?>
                    <?php if ($g['question_type'] === 'numerical'): ?>
                        <span class="pill pill-danger">Models disagree: generator says <?= e($number($g['numerical_answer'])) ?>, reviewer says <?= e($number($g['review_answer'])) ?></span>
                    <?php else: ?>
                        <span class="pill pill-danger">Models disagree: generator says <?= e($letters($g['correct_options'])) ?>, reviewer says <?= e($letters($g['review_answer'])) ?></span>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($g['review_status'] === 'fixed'): ?><span class="pill">Formatting fixed</span><?php endif; ?>
                <?php if ($g['auto_approved']): ?><span class="pill">Auto-approved</span><?php endif; ?>
                <?php if ($g['audit_result']): ?><span class="pill <?= $g['audit_result'] === 'ok' ? 'pill-ok' : 'pill-danger' ?>">Audit: <?= e($g['audit_result']) ?></span><?php endif; ?>
            </span>
        </div>
        <div class="panel-body">
            <?php if ($g['passage']): ?>
                <details class="solution-box" open style="margin-bottom: var(--space-3);">
                    <summary>Passage<?= $g['passage_group'] ? ' (shared by draft #' . (int)$g['passage_group'] . ' and the questions after it)' : '' ?></summary>
                    <div class="math" style="margin-top: var(--space-2);"><?= rich((string)$g['passage'], true) ?></div>
                </details>
            <?php endif; ?>
            <div class="review-text math"><?= rich($g['question'], true) ?></div>
            <?php if ($g['question_svg']): ?>
                <div class="ai-figure"><?= AiGenerator::inlineSvg($g['question_svg']) ?></div>
            <?php endif; ?>
            <?php if ($open && $tab !== 'audit'): ?>
                <p class="hint" style="margin: 0;"><a href="ai_draft_edit.php?id=<?= (int)$g['id'] ?>&amp;return=<?= e(rawurlencode($return)) ?>#e-question_svg">
                    <?= $g['question_svg'] ? 'Figure wrong? Draw it again with AI' : 'Needs a figure? Draw one with AI' ?></a></p>
            <?php endif; ?>

            <?php if ($g['question_type'] === 'numerical'): ?>
                <p style="margin: var(--space-3) 0 0;">
                    <span class="tag tag-ok">Answer</span> <strong><?= e($number($g['numerical_answer'])) ?></strong>
                    <?php if ((float)$g['numerical_tolerance'] > 0): ?><span class="hint">± <?= e($number($g['numerical_tolerance'])) ?></span><?php endif; ?>
                    <?php if ($g['review_answer'] !== null): ?> · <span class="tag">Reviewer</span> <?= e($number($g['review_answer'])) ?><?php endif; ?>
                </p>
            <?php else: ?>
            <ul class="review-options">
                <?php for ($o = 1; $o <= 4; $o++): ?>
                    <li class="review-option <?= in_array($o, $key, true) ? 'is-correct' : '' ?>">
                        <span class="opt-letter"><?= e(option_letter($o)) ?></span>
                        <span class="opt-body math"><?= rich((string)$g["option$o"], true) ?></span>
                        <span class="opt-tags">
                            <?php if (in_array($o, $key, true)): ?><span class="tag tag-ok">Key</span><?php endif; ?>
                            <?php if (in_array($o, $mine, true)): ?><span class="tag">Reviewer</span><?php endif; ?>
                        </span>
                    </li>
                <?php endfor; ?>
            </ul>
            <?php endif; ?>

            <?php if ($g['solution'] || $g['solution_svg']): ?>
                <details class="solution-box">
                    <summary>Generator's solution</summary>
                    <div class="math" style="margin-top: var(--space-2);"><?= rich((string)$g['solution'], true) ?></div>
                    <?php if ($g['solution_svg']): ?><div class="ai-figure"><?= AiGenerator::inlineSvg($g['solution_svg']) ?></div><?php endif; ?>
                </details>
            <?php endif; ?>

            <?php if ($issues || $g['notes'] || $g['similar_question_id'] || ($g['review_suggested_difficulty'] && $g['review_suggested_difficulty'] !== $g['difficulty'])): ?>
                <div class="notice notice-warn" style="margin: var(--space-4) 0 0;">
                    <ul style="margin: 0; padding-left: var(--space-5);">
                        <?php foreach ($issues as $is): ?>
                            <li><strong><?= e(AiGenerator::ISSUE_LABELS[$is['type']] ?? 'Other') ?>:</strong> <span class="math"><?= e($is['detail']) ?></span></li>
                        <?php endforeach; ?>
                        <?php foreach (array_filter(explode("\n", (string)$g['notes'])) as $n): ?>
                            <li><?= e($n) ?></li>
                        <?php endforeach; ?>
                        <?php if ($g['review_suggested_difficulty'] && $g['review_suggested_difficulty'] !== $g['difficulty']): ?>
                            <li>The reviewer thinks this is <?= e($g['review_suggested_difficulty']) ?>, not <?= e($g['difficulty']) ?>.</li>
                        <?php endif; ?>
                        <?php if ($g['similar_question_id']): ?>
                            <li>
                                <?= e(number_format((float)$g['similarity'])) ?>% like
                                <?php if ($g['similar_source'] === 'questions'): ?>
                                    <a href="question_edit.php?id=<?= (int)$g['similar_question_id'] ?>" target="_blank" rel="noopener">question #<?= (int)$g['similar_question_id'] ?> in the bank</a>.
                                <?php else: ?>
                                    <a href="ai_review.php?id=<?= (int)$g['similar_question_id'] ?>" target="_blank" rel="noopener">AI draft #<?= (int)$g['similar_question_id'] ?></a>.
                                <?php endif; ?>
                            </li>
                        <?php endif; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($fixes): ?>
                <details style="margin-top: var(--space-3);">
                    <summary>Formatting the reviewer fixed (<?= count($fixes) ?>)</summary>
                    <div class="table-wrap"><table class="table">
                        <thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead>
                        <tbody>
                        <?php foreach ($fixes as $field => [$before, $after]): ?>
                            <tr><td><?= e($field) ?></td><td><code style="white-space: pre-wrap;"><?= e($before) ?></code></td><td><code style="white-space: pre-wrap;"><?= e($after) ?></code></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                </details>
            <?php endif; ?>

            <div style="display: flex; gap: var(--space-2); flex-wrap: wrap; margin-top: var(--space-4);">
                <?php if ($tab === 'audit'): ?>
                    <?php foreach (['ok' => ['Correct', 'btn-primary'], 'wrong' => ['Wrong', 'btn-danger']] as $res => [$label, $cls]): ?>
                        <form method="post" action="ai_review_action.php" class="inline-form"
                              <?= $res === 'wrong' ? 'onsubmit="return confirm(\'Mark wrong? The question is hidden from students.\');"' : '' ?>>
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="audit">
                            <input type="hidden" name="result" value="<?= e($res) ?>">
                            <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
                            <input type="hidden" name="return" value="<?= e($return) ?>">
                            <button type="submit" class="btn <?= e($cls) ?>"><?= e($label) ?></button>
                        </form>
                    <?php endforeach; ?>
                    <a class="btn" href="question_edit.php?id=<?= (int)$g['approved_question_id'] ?>">Open in the bank</a>
                <?php elseif ($open): ?>
                    <form method="post" action="ai_review_action.php" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="approve">
                        <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
                        <input type="hidden" name="return" value="<?= e($return) ?>">
                        <button type="submit" class="btn btn-primary">Approve</button>
                    </form>
                    <a class="btn" href="ai_draft_edit.php?id=<?= (int)$g['id'] ?>&amp;return=<?= e(rawurlencode($return)) ?>">Edit</a>
                    <form method="post" action="ai_review_action.php" class="inline-form" onsubmit="return confirm('Reject this question?');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="reject">
                        <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
                        <input type="hidden" name="return" value="<?= e($return) ?>">
                        <button type="submit" class="btn btn-danger">Reject</button>
                    </form>
                    <?php if (in_array($g['review_status'], ['error', 'pending'], true)): ?>
                        <form method="post" action="ai_review_action.php" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="rereview">
                            <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
                            <input type="hidden" name="return" value="<?= e($return) ?>">
                            <button type="submit" class="btn">Check again</button>
                        </form>
                    <?php endif; ?>
                <?php elseif ($g['status'] === 'approved' && $g['approved_question_id']): ?>
                    <a class="btn" href="question_edit.php?id=<?= (int)$g['approved_question_id'] ?>">Open question #<?= (int)$g['approved_question_id'] ?></a>
                <?php endif; ?>
            </div>
        </div>
    </article>
<?php endforeach; ?>

<?php if ($total > $perPage):
    $totalPages = (int)ceil($total / $perPage); ?>
    <div class="pager">
        <?php foreach (page_window($page, $totalPages) as $p): ?>
            <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="?<?= e(http_build_query(array_filter(['tab' => $tab] + $f + ['page' => $p]))) ?>"><?= $p ?></a>
        <?php endforeach; ?>
        <span class="pager-count"><?= number_format($total) ?> questions</span>
    </div>
<?php endif; ?>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
document.querySelectorAll('.math').forEach(function (el) {
    if (window.renderMathInElement) {
        renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}], throwOnError: false });
    }
});
(function () {
    var all = document.getElementById('bulk-all');
    var go = document.getElementById('bulk-go');
    if (!all) return;
    var boxes = Array.from(document.querySelectorAll('.bulk-cb'));
    function refresh() {
        var n = boxes.filter(function (b) { return b.checked; }).length;
        go.disabled = n === 0;
        go.textContent = n ? 'Approve ' + n + ' ticked' : 'Approve ticked';
    }
    all.disabled = boxes.length === 0;
    all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); refresh(); });
    boxes.forEach(function (b) { b.addEventListener('change', refresh); });
    refresh();
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
