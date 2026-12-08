<?php
/**
 * Read what the AI wrote and decide: approve, edit or reject.
 *
 * Each card says first what the two AIs made of it (the same answer, or
 * not, and the reviewer's complaints), then shows the question with the
 * key and the reviewer's answer on the options, what to look at, the
 * solution and the formatting the reviewer fixed, and ends with the
 * buttons. Nothing on this page shows anything about a student.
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
$tabGiven = isset($tabs[$_GET['tab'] ?? '']);
$tab = $tabGiven ? (string)$_GET['tab'] : 'attention';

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
$reviewWords = ['pass' => 'Pass', 'fixed' => 'Pass after formatting fixes', 'problem' => 'Problem', 'error' => 'Reviewer failed', 'pending' => 'Not checked yet'];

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
// Opened with no tab (from the generator, or a run's Review): the first
// tab that has something, so a finished run never opens on "Nothing here".
if (!$tabGiven && !$oneId && $tabCounts['attention'] === 0) {
    foreach (['drafts', 'approved', 'rejected'] as $k) {
        if ($tabCounts[$k] > 0) {
            $tab = $k;
            break;
        }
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
$chapters = Subject::chapters('c.id IN (SELECT g.chapter_id FROM ai_gen_questions g)');
require_once __DIR__ . '/../includes/chapter_options.php';


$return = http_build_query(array_filter(['tab' => $tab] + $f + ['page' => $page > 1 ? $page : null]));
$letters = static fn(?string $csv): string => implode(', ', array_map(static fn(int $n): string => '(' . option_letter($n) . ')', parse_options((string)$csv))) ?: '—';
$number = static fn($v): string => $v === null || $v === '' ? '—' : rtrim(rtrim(number_format((float)$v, 6, '.', ''), '0'), '.');
$activeFilters = count(array_filter($f, static fn($v): bool => (string)$v !== '' && (string)$v !== '0'));
$tabLink = static fn(string $k): string => '?' . http_build_query(array_filter(['tab' => $k] + ($k === 'audit' || $k === 'runs' ? [] : $f)));

/**
 * What the two AIs made of a draft, in words: [class, headline, line under it].
 * The class carries the colour: ok (green), bad (red), warn (amber), wait (grey).
 */
$verdict = static function (array $g) use ($letters, $number): array {
    if ($g['review_status'] === 'pending') {
        return ['wait', 'Not checked yet', 'The reviewer has not solved this one yet.'];
    }
    if ($g['review_status'] === 'error') {
        return ['warn', 'The reviewer did not answer', 'Press Check again, or read it yourself.'];
    }
    if (!$g['review_agrees']) {
        $num = $g['question_type'] === 'numerical';
        return ['bad', 'The two AIs disagree', 'The writer says ' . ($num ? $number($g['numerical_answer']) : $letters($g['correct_options']))
            . ', the reviewer says ' . ($num ? $number($g['review_answer']) : $letters($g['review_answer'])) . '.'];
    }
    if ($g['review_status'] === 'problem') {
        return ['warn', 'Same answer, but the reviewer raised a problem', 'See what to look at below.'];
    }
    return ['ok', 'Both AIs got the same answer', $g['review_status'] === 'fixed' ? 'The reviewer also tidied its formatting.' : ''];
};
$icons = ['ok' => '✓', 'bad' => '✕', 'warn' => '!', 'wait' => '…'];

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

<div class="ar-top">
    <nav class="ar-tabs" aria-label="AI questions by state">
        <?php foreach ($tabs as $k => [$label]):
            $n = $tabCounts[$k] ?? null; ?>
            <a class="ar-tab<?= $k === $tab ? ' is-on' : '' ?><?= $n === 0 ? ' is-zero' : '' ?>" href="<?= e($tabLink($k)) ?>"
               <?= $k === $tab ? 'aria-current="page"' : '' ?>><?= e($label) ?><?php if ($n !== null): ?> <b><?= number_format($n) ?></b><?php endif; ?></a>
        <?php endforeach; ?>
    </nav>
    <a class="btn btn-primary" href="ai_generate.php">Write more with AI</a>
</div>

<?php if ($f['run'] && $tab !== 'runs' && $tab !== 'audit'): ?>
    <p class="ar-scope">Only run #<?= (int)$f['run'] ?>'s questions are shown. <a href="<?= e('?' . http_build_query(array_filter(['tab' => $tab] + array_merge($f, ['run' => 0])))) ?>">Show every run</a></p>
<?php endif; ?>

<?php if ($tab === 'runs'): ?>
    <section class="panel">
        <div class="panel-head">Runs</div>
        <?php require __DIR__ . '/../includes/ai_runs_table.php'; ?>
    </section>
<?php elseif ($tab === 'audit'): ?>
    <section class="panel ar-audit">
        <div class="panel-body">
            <p class="ar-audit-lead"><strong>Today's check.</strong>
                Up to <?= AiGenerator::auditDaily() ?> questions that auto-approve put in the bank and nobody has checked yet.
                Mark each one Correct or Wrong. Wrong hides the question from students at once.</p>
            <p class="ar-audit-figs">
                <span>Checked so far <b><?= (int)$rate['audited'] ?></b></span>
                <span>Wrong <b><?= (int)$rate['wrong'] ?></b><?= $rate['rate'] !== null ? ' (' . e($rate['rate']) . '%)' : '' ?></span>
            </p>
        </div>
    </section>
<?php else: ?>
    <div class="panel ar-filters" id="ar-filters">
        <div class="panel-body">
            <div class="ar-fold-bar">
                <button type="button" class="btn ar-filter-toggle" aria-expanded="false" aria-controls="ar-filter-form">Filters<?= $activeFilters ? ' · ' . $activeFilters . ' on' : '' ?></button>
                <?php if ($activeFilters): ?><a class="btn" href="?tab=<?= e($tab) ?>">Clear</a><?php endif; ?>
            </div>
            <form method="get" class="ar-filter-form" id="ar-filter-form">
                <input type="hidden" name="tab" value="<?= e($tab) ?>">
                <div class="form-group ar-f-wide">
                    <label class="form-label" for="f-ch">Chapter</label>
                    <select id="f-ch" name="chapter_id" class="form-control">
                        <option value="">Any</option>
                        <?= chapter_options($chapters, (int)$f['chapter_id']) ?>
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
                    <label class="form-label" for="f-rs">Reviewer said</label>
                    <select id="f-rs" name="review_status" class="form-control">
                        <option value="">Anything</option>
                        <?php foreach ($reviewWords as $k => $l): ?>
                            <option value="<?= e($k) ?>" <?= $f['review_status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group ar-f-run">
                    <label class="form-label" for="f-run">Run</label>
                    <input type="number" id="f-run" name="run" class="form-control" min="1" value="<?= $f['run'] ?: '' ?>" placeholder="Any">
                </div>
                <div class="ar-filter-actions">
                    <button type="submit" class="btn btn-primary">Filter</button>
                    <a class="btn" href="?tab=<?= e($tab) ?>">Clear</a>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php if (in_array($tab, ['attention', 'drafts'], true) && $rows): ?>
    <?php $tickable = count(array_filter($rows, [AiGenerator::class, 'bulkApprovable'])); ?>
    <form method="post" action="ai_review_action.php" id="bulk-form" class="ar-bulk"
          onsubmit="return confirm('Approve every ticked question?');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="bulk_approve">
        <input type="hidden" name="return" value="<?= e($return) ?>">
        <label class="ar-bulk-all"><input type="checkbox" id="bulk-all"> <span>Tick all that can be approved together</span></label>
        <span class="ar-bulk-hint"><?= $tickable ?> of <?= count($rows) ?> on this page can be ticked: the reviewer passed them and none looks like a repeat. Look at a figure before you tick it.</span>
        <button type="submit" class="btn btn-primary" id="bulk-go" disabled>Approve ticked</button>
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
    $open = in_array($g['status'], ['draft', 'needs_attention'], true);
    $canTick = $open && $tab !== 'audit' && AiGenerator::bulkApprovable($g);
    $blockers = $open && $tab !== 'audit' ? AiGenerator::bulkBlockers($g) : [];
    [$vClass, $vHead, $vLine] = $verdict($g);
    $notes = array_filter(explode("\n", (string)$g['notes']));
    $levelOff = $g['review_suggested_difficulty'] && $g['review_suggested_difficulty'] !== $g['difficulty']; ?>
    <article class="panel ar-card" id="g-<?= (int)$g['id'] ?>">
        <header class="ar-card-head">
            <?php if ($canTick): ?>
                <label class="ar-tick"><input type="checkbox" class="bulk-cb" name="ids[]" value="<?= (int)$g['id'] ?>" form="bulk-form" aria-label="Tick draft <?= (int)$g['id'] ?>"></label>
            <?php endif; ?>
            <div class="ar-card-title">
                <h3>#<?= (int)$g['id'] ?> · <?= e($g['chapter_name']) ?><?= !empty($g['topic_name']) ? ' — ' . e($g['topic_name']) : '' ?></h3>
                <span class="runs-chips">
                    <span class="runs-chip"><?= e(ucfirst($g['difficulty'])) ?></span>
                    <span class="runs-chip"><?= e(AiGenerator::TYPES[$g['question_type']] ?? $g['question_type']) ?></span>
                    <?php if ($g['run_id']): ?><a class="runs-chip ar-chip-link" href="?<?= e(http_build_query(['tab' => $tab, 'run' => (int)$g['run_id']])) ?>">Run <?= (int)$g['run_id'] ?></a><?php endif; ?>
                    <?php if ($g['auto_approved']): ?><span class="runs-chip">Auto-approved</span><?php endif; ?>
                    <?php if ($g['audit_result']): ?><span class="pill <?= $g['audit_result'] === 'ok' ? 'pill-ok' : 'pill-danger' ?>">Audit: <?= e($g['audit_result'] === 'ok' ? 'correct' : 'wrong') ?></span><?php endif; ?>
                </span>
            </div>
        </header>

        <div class="ar-verdict is-<?= e($vClass) ?>">
            <span class="ar-verdict-icon" aria-hidden="true"><?= $icons[$vClass] ?></span>
            <span class="ar-verdict-text"><strong><?= e($vHead) ?></strong><?php if ($vLine !== ''): ?> <span><?= e($vLine) ?></span><?php endif; ?></span>
        </div>
        <?php if ($blockers): ?>
            <p class="ar-blockers">This one cannot be ticked: <?= e(implode('; ', $blockers)) ?>.</p>
        <?php endif; ?>

        <div class="ar-card-body">
            <?php if ($g['passage']): ?>
                <details class="ar-passage" open>
                    <summary>Passage<?= $g['passage_group'] ? ' (shared by draft #' . (int)$g['passage_group'] . ' and the questions after it)' : '' ?></summary>
                    <div class="math"><?= rich((string)$g['passage'], true) ?></div>
                </details>
            <?php endif; ?>
            <div class="ar-q math"><?= rich($g['question'], true) ?></div>
            <?php if ($g['question_svg']): ?>
                <div class="ai-figure ar-figure"><?= AiGenerator::inlineSvg($g['question_svg']) ?></div>
            <?php endif; ?>
            <?php if ($open && $tab !== 'audit'): ?>
                <p class="ar-draw"><a href="ai_draft_edit.php?id=<?= (int)$g['id'] ?>&amp;return=<?= e(rawurlencode($return)) ?>#e-question_svg">
                    <?= $g['question_svg'] ? 'Figure wrong? Draw it again with AI' : 'Needs a figure? Draw one with AI' ?></a></p>
            <?php endif; ?>

            <?php if ($g['question_type'] === 'numerical'): ?>
                <div class="ar-num">
                    <span class="ar-num-item is-key"><span class="ar-k">Answer</span> <b><?= e($number($g['numerical_answer'])) ?></b><?php if ((float)$g['numerical_tolerance'] > 0): ?> <span class="ar-tol">± <?= e($number($g['numerical_tolerance'])) ?></span><?php endif; ?></span>
                    <?php if ($g['review_answer'] !== null): ?>
                        <span class="ar-num-item<?= $g['review_agrees'] ? '' : ' is-other' ?>"><span class="ar-k">Reviewer's answer</span> <b><?= e($number($g['review_answer'])) ?></b></span>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <ul class="ar-opts">
                    <?php for ($o = 1; $o <= 4; $o++):
                        $isKey = in_array($o, $key, true);
                        $isMine = in_array($o, $mine, true); ?>
                        <li class="ar-opt<?= $isKey ? ' is-key' : '' ?><?= $isMine && !$isKey ? ' is-other' : '' ?>">
                            <span class="ar-letter"><?= e(option_letter($o)) ?></span>
                            <span class="ar-opt-text math"><?= rich((string)$g["option$o"], true) ?></span>
                            <?php if ($isKey || $isMine): ?>
                                <span class="ar-opt-tags">
                                    <?php if ($isKey): ?><span class="tag tag-ok">Key</span><?php endif; ?>
                                    <?php if ($isMine): ?><span class="tag<?= $isKey ? '' : ' tag-danger' ?>">Reviewer</span><?php endif; ?>
                                </span>
                            <?php endif; ?>
                        </li>
                    <?php endfor; ?>
                </ul>
            <?php endif; ?>

            <?php if ($issues || $notes || $g['similar_question_id'] || $levelOff): ?>
                <div class="ar-look">
                    <strong class="ar-look-head">Look at</strong>
                    <ul>
                        <?php foreach ($issues as $is): ?>
                            <li><b><?= e(AiGenerator::ISSUE_LABELS[$is['type']] ?? 'Other') ?>:</b> <span class="math"><?= e($is['detail']) ?></span></li>
                        <?php endforeach; ?>
                        <?php foreach ($notes as $n): ?>
                            <li><?= e($n) ?></li>
                        <?php endforeach; ?>
                        <?php if ($levelOff): ?>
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

            <?php if ($g['solution'] || $g['solution_svg']): ?>
                <details class="ar-more">
                    <summary>Solution, as the AI wrote it</summary>
                    <div class="math"><?= rich((string)$g['solution'], true) ?></div>
                    <?php if ($g['solution_svg']): ?><div class="ai-figure ar-figure"><?= AiGenerator::inlineSvg($g['solution_svg']) ?></div><?php endif; ?>
                </details>
            <?php endif; ?>

            <?php if ($fixes): ?>
                <details class="ar-more">
                    <summary>Formatting the reviewer fixed (<?= count($fixes) ?>)</summary>
                    <div class="table-wrap"><table class="table ar-fixes">
                        <thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead>
                        <tbody>
                        <?php foreach ($fixes as $field => [$before, $after]): ?>
                            <tr><td><?= e($field) ?></td><td><code><?= e($before) ?></code></td><td><code><?= e($after) ?></code></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                </details>
            <?php endif; ?>
        </div>

        <?php if ($tab === 'audit' || $open || ($g['status'] === 'approved' && $g['approved_question_id'])): ?>
        <footer class="ar-actions">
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
                <?php if (in_array($g['review_status'], ['error', 'pending'], true)): ?>
                    <form method="post" action="ai_review_action.php" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="rereview">
                        <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
                        <input type="hidden" name="return" value="<?= e($return) ?>">
                        <button type="submit" class="btn">Check again</button>
                    </form>
                <?php endif; ?>
                <form method="post" action="ai_review_action.php" class="inline-form ar-reject" onsubmit="return confirm('Reject this question?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="reject">
                    <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
                    <input type="hidden" name="return" value="<?= e($return) ?>">
                    <button type="submit" class="btn btn-danger">Reject</button>
                </form>
            <?php else: ?>
                <a class="btn" href="question_edit.php?id=<?= (int)$g['approved_question_id'] ?>">Open question #<?= (int)$g['approved_question_id'] ?></a>
            <?php endif; ?>
        </footer>
        <?php endif; ?>
    </article>
<?php endforeach; ?>

<?php if ($total > $perPage):
    $totalPages = (int)ceil($total / $perPage); ?>
    <div class="pager">
        <?php foreach (page_window($page, $totalPages) as $p): ?>
            <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="?<?= e(http_build_query(array_filter(['tab' => $tab] + $f + ['page' => $p]))) ?>"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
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
// On a small screen the filters fold away behind "Filters"; without this script they simply show.
(function () {
    var box = document.getElementById('ar-filters');
    var btn = box && box.querySelector('.ar-filter-toggle');
    if (!btn) return;
    box.classList.add('js-ready');
    btn.addEventListener('click', function () {
        var open = box.classList.toggle('is-open');
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
})();
(function () {
    var all = document.getElementById('bulk-all');
    var go = document.getElementById('bulk-go');
    if (!all) return;
    var boxes = Array.from(document.querySelectorAll('.bulk-cb'));
    function refresh() {
        var n = boxes.filter(function (b) { return b.checked; }).length;
        go.disabled = n === 0;
        go.textContent = n ? 'Approve ' + n + ' ticked' : 'Approve ticked';
        boxes.forEach(function (b) { b.closest('.ar-card').classList.toggle('is-ticked', b.checked); });
    }
    all.disabled = boxes.length === 0;
    all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); refresh(); });
    boxes.forEach(function (b) { b.addEventListener('change', refresh); });
    refresh();
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
