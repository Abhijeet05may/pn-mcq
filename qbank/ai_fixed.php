<?php
/**
 * AI Fixed Questions: every change the AI fixer suggested or made, with
 * the question before and after, to accept, edit, reject or revert.
 *
 * Shows question text only. Nothing about a student is on this page,
 * which is what lets it live in qbank/.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('ai_fixer');
AiFixer::markStale();

// Rows the fixer checked and found nothing in are kept (so the same
// version is not sent again) but are not shown anywhere.
$notEmpty = "(f.fixed IS NOT NULL OR f.proposal IS NOT NULL OR (f.issues IS NOT NULL AND f.issues <> '[]'))";
$flagCond = "(FIND_IN_SET('answer_suspect', f.fix_types) OR FIND_IN_SET('ambiguous', f.fix_types) OR f.figure_problem IS NOT NULL)";
$tabs = [
    'pending'  => ['Pending',               "f.status = 'pending' AND f.fixed IS NOT NULL AND f.proposal IS NULL AND NOT $flagCond"],
    'auto'     => ['Auto-fixed (verify)',   "f.status = 'auto_applied' AND f.verified = 0"],
    'proposal' => ['Proposals (content)',   "f.status = 'pending' AND (f.proposal IS NOT NULL OR (f.fixed IS NULL AND (FIND_IN_SET('incomplete', f.fix_types) OR FIND_IN_SET('wrong', f.fix_types)) AND NOT $flagCond))"],
    'flagged'  => ['Flagged (key/figure)',  "f.status = 'pending' AND $flagCond"],
    'accepted' => ['Accepted',              "(f.status IN ('accepted','edited') OR (f.status = 'auto_applied' AND f.verified = 1)) AND $notEmpty"],
    'closed'   => ['Rejected/Reverted',     "f.status IN ('rejected','reverted','stale')"],
];
$oneId = (int)($_GET['fix'] ?? 0);
// One at a time: the first fix still waiting (in this run, if one is
// chosen); deciding it brings up the next. Skip moves past it for now.
$oneByOne = !$oneId && !empty($_GET['one']);
$after = $oneByOne ? max(0, (int)($_GET['after'] ?? 0)) : 0;
$tab = isset($tabs[$_GET['tab'] ?? '']) ? (string)$_GET['tab'] : 'pending';
if ($oneId || $oneByOne) {
    $tab = '';
}

$f = [
    'chapter_id' => (int)($_GET['chapter_id'] ?? 0),
    'type'       => in_array($_GET['type'] ?? '', AiFixer::TYPES, true) ? $_GET['type'] : '',
    'field'      => in_array($_GET['field'] ?? '', ['question', 'options', 'solution'], true) ? $_GET['field'] : '',
    'confidence' => in_array($_GET['confidence'] ?? '', ['high', 'medium', 'low'], true) ? $_GET['confidence'] : '',
    'run'        => (int)($_GET['run'] ?? 0),
    'date'       => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) ? $_GET['date'] : '',
];
$where = [];
$params = [];
if ($oneId) { $where[] = 'f.id = ?'; $params[] = $oneId; }
if ($f['chapter_id']) { $where[] = 'q.chapter_id = ?'; $params[] = $f['chapter_id']; }
if ($f['type'] !== '') { $where[] = 'FIND_IN_SET(?, f.fix_types)'; $params[] = $f['type']; }
if ($f['field'] !== '') {
    $like = $f['field'] === 'options' ? '%"option%' : '%"' . $f['field'] . '"%';
    $where[] = '(f.fixed LIKE ? OR f.issues LIKE ? OR f.proposal LIKE ?)';
    array_push($params, $like, $f['field'] === 'options' ? '%"field":"option%' : '%"field":"' . $f['field'] . '"%', $like);
}
if ($f['confidence'] !== '') { $where[] = 'f.confidence = ?'; $params[] = $f['confidence']; }
if ($f['run']) { $where[] = 'f.run_id = ?'; $params[] = $f['run']; }
if ($f['date'] !== '') { $where[] = 'DATE(f.created_at) = ?'; $params[] = $f['date']; }
$filterSql = $where ? ' AND ' . implode(' AND ', $where) : '';
$from = 'FROM ai_fixes f JOIN questions q ON q.id = f.question_id JOIN chapters c ON c.id = q.chapter_id';

$counts = [];
foreach ($tabs as $k => [, $cond]) {
    $counts[$k] = (int)Db::value("SELECT COUNT(*) $from WHERE $cond$filterSql", $params);
}
$headline = [
    'pending' => (int)Db::value("SELECT COUNT(*) FROM ai_fixes f WHERE f.status = 'pending' AND $notEmpty"),
    'auto'    => (int)Db::value("SELECT COUNT(*) FROM ai_fixes f WHERE f.status = 'auto_applied' AND f.verified = 0"),
    'flags'   => (int)Db::value("SELECT COUNT(*) FROM ai_fixes f WHERE f.status = 'pending' AND $flagCond"),
];

$perPage = 20;
$page = max(1, (int)($_GET['page'] ?? 1));
// Waiting for a person: anything with something to decide.
$waitCond = "f.status = 'pending' AND $notEmpty";
$cond = $oneId ? '1=1' : ($oneByOne ? $waitCond : $tabs[$tab][1]);
$left = $oneByOne ? (int)Db::value("SELECT COUNT(*) $from WHERE $waitCond$filterSql", $params) : 0;
$total = $oneId ? 1 : ($oneByOne ? min(1, $left) : $counts[$tab]);
$page = min($page, max(1, (int)ceil($total / $perPage)));
$select = "SELECT f.*, q.question_type, q.difficulty, q.correct_options, q.numerical_answer, q.options_in_figure, q.image, q.solution_image,
            q.chapter_id, c.name AS chapter_name $from";
if ($oneByOne) {
    $rows = Db::all("$select WHERE $cond$filterSql AND f.id > ? ORDER BY f.id LIMIT 1", array_merge($params, [$after]));
    if (!$rows && $after > 0) {
        // Past the last one skipped: start again from the first still waiting.
        $rows = Db::all("$select WHERE $cond$filterSql ORDER BY f.id LIMIT 1", $params);
    }
} else {
    $rows = Db::all(
        "$select WHERE $cond$filterSql
          ORDER BY FIND_IN_SET('answer_suspect', f.fix_types) > 0 DESC, FIND_IN_SET('incomplete', f.fix_types) > 0 DESC, f.id DESC
          LIMIT $perPage OFFSET " . (($page - 1) * $perPage),
        $params
    );
}
$chapters = Db::all('SELECT DISTINCT c.id, c.name, c.category FROM chapters c JOIN questions q ON q.chapter_id = c.id JOIN ai_fixes f ON f.question_id = q.id ORDER BY c.category, c.name');
$return = http_build_query(array_filter(['tab' => $tab] + $f + ['page' => $page > 1 ? $page : null]
    + ($oneByOne ? ['one' => 1, 'after' => $after ?: null] : []) + ($oneId ? ['fix' => $oneId] : [])));
$letters = static fn(?string $csv): string => implode(', ', array_map(static fn($n) => '(' . option_letter($n) . ')', parse_options((string)$csv))) ?: '—';
$fieldLabel = static fn(string $field): string => $field === 'question' ? 'Question' : ($field === 'solution' ? 'Solution' : 'Option ' . strtoupper(option_letter((int)substr($field, 6))));

$pageTitle = 'AI fixed questions';
$area      = AREA_QBANK;
$navKey    = 'ai-fixed';
require __DIR__ . '/../includes/header.php';
?>

<p class="fix-counter">
    <strong><?= number_format($headline['pending']) ?></strong> pending ·
    <strong><?= number_format($headline['auto']) ?></strong> auto-fixed to verify ·
    <strong><?= number_format($headline['flags']) ?></strong> answer flags
</p>

<div class="tab-row">
    <?php foreach ($tabs as $k => [$label]): ?>
        <a class="btn btn-sm <?= $k === $tab ? 'btn-primary' : '' ?>" href="?<?= e(http_build_query(array_filter(['tab' => $k] + $f))) ?>"
           <?= $k === $tab ? 'aria-current="page"' : '' ?>><?= e($label) ?> · <?= $counts[$k] ?></a>
    <?php endforeach; ?>
    <a class="btn btn-sm <?= $oneByOne ? 'btn-primary' : '' ?>" href="?<?= e(http_build_query(array_filter($f + ['one' => 1]))) ?>"
       <?= $oneByOne ? 'aria-current="page"' : '' ?>>One at a time</a>
</div>

<?php if ($oneByOne): ?>
    <div class="notice notice-info" style="display: flex; gap: var(--space-3); align-items: center; flex-wrap: wrap;">
        <span class="grow" style="flex: 1;">
            <?php if ($left): ?>
                <strong><?= number_format($left) ?></strong> waiting<?= $f['run'] ? ' from this run' : '' ?>. Decide this one and the next comes up.
            <?php else: ?>
                Nothing is waiting<?= $f['run'] ? ' from this run' : '' ?>. Everything has been decided.
            <?php endif; ?>
        </span>
        <?php if ($rows && $left > 1): ?>
            <a class="btn btn-sm" href="?<?= e(http_build_query(array_filter($f + ['one' => 1, 'after' => (int)$rows[0]['id']]))) ?>">Skip for now</a>
        <?php endif; ?>
        <?php if ($f['run']): ?><a class="btn btn-sm" href="ai_fix_run.php">Back to the AI checker</a><?php endif; ?>
    </div>
<?php endif; ?>

<form method="get" class="panel" style="margin-bottom: var(--space-4);">
    <div class="panel-body field-row" style="margin-bottom: 0;">
        <input type="hidden" name="tab" value="<?= e($tab) ?>">
        <?php if ($oneByOne): ?><input type="hidden" name="one" value="1"><?php endif; ?>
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
            <label class="form-label" for="f-ty">Issue</label>
            <select id="f-ty" name="type" class="form-control">
                <option value="">Any</option>
                <?php foreach (AiFixer::TYPE_LABELS as $k => $l): ?>
                    <option value="<?= e($k) ?>" <?= $f['type'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label class="form-label" for="f-fi">Field</label>
            <select id="f-fi" name="field" class="form-control">
                <option value="">Any</option>
                <?php foreach (['question' => 'Question', 'options' => 'Options', 'solution' => 'Solution'] as $k => $l): ?>
                    <option value="<?= e($k) ?>" <?= $f['field'] === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label class="form-label" for="f-co">Confidence</label>
            <select id="f-co" name="confidence" class="form-control">
                <option value="">Any</option>
                <?php foreach (['high', 'medium', 'low'] as $k): ?>
                    <option value="<?= e($k) ?>" <?= $f['confidence'] === $k ? 'selected' : '' ?>><?= e(ucfirst($k)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label class="form-label" for="f-run">Run</label>
            <input type="number" id="f-run" name="run" min="1" class="form-control" value="<?= $f['run'] ?: '' ?>" placeholder="Any">
        </div>
        <div class="form-group">
            <label class="form-label" for="f-date">Date</label>
            <input type="date" id="f-date" name="date" class="form-control" value="<?= e($f['date']) ?>">
        </div>
        <div class="form-group" style="flex: 0 0 auto;">
            <button type="submit" class="btn btn-primary">Filter</button>
            <a class="btn" href="?tab=<?= e($tab) ?>">Clear</a>
        </div>
    </div>
</form>

<?php if (in_array($tab, ['pending', 'auto'], true) && $rows): ?>
    <form method="post" action="ai_fix_action.php" id="bulk-form" class="panel">
        <div class="panel-body" style="display: flex; gap: var(--space-3); align-items: center; flex-wrap: wrap;">
            <?= csrf_field() ?>
            <input type="hidden" name="return" value="<?= e($return) ?>">
            <label class="check-inline"><input type="checkbox" id="bulk-all"> <span>Tick all on this page</span></label>
            <?php if ($tab === 'pending'): ?>
                <button type="submit" name="action" value="bulk_accept" class="btn btn-primary" id="bulk-go" disabled
                        onclick="return confirm('Accept every ticked safe fix?');">Accept all selected safe fixes</button>
            <?php else: ?>
                <button type="submit" name="action" value="bulk_verify" class="btn btn-primary" id="bulk-go" disabled>Mark selected auto-fixed as verified</button>
            <?php endif; ?>
            <span class="hint">Keys on a computer: A accept, R reject, E edit, J next, K previous.</span>
        </div>
    </form>
<?php endif; ?>

<?php if (!$rows && !$oneByOne): ?>
    <div class="panel"><div class="panel-body"><div class="empty-state"><strong>Nothing here</strong>Fixes appear here after the AI fixer has run.</div></div></div>
<?php endif; ?>

<?php foreach ($rows as $x):
    $issues   = json_decode((string)$x['issues'], true) ?: [];
    $original = json_decode((string)$x['original'], true) ?: [];
    $fixed    = json_decode((string)$x['fixed'], true) ?: [];
    $proposal = json_decode((string)$x['proposal'], true) ?: null;
    $types    = array_filter(explode(',', (string)$x['fix_types']));
    $applied  = in_array($x['status'], ['accepted', 'edited', 'auto_applied'], true);
    $open     = $x['status'] === 'pending';
    $safeOnly = AiFixer::bulkAcceptable($x);
    $parts    = in_array($x['status'], ['pending', 'accepted', 'edited', 'auto_applied'], true) ? AiFixer::openParts($x) : [];
    $done     = AiFixer::partsDone($x);
    $keyNow   = $x['question_type'] === 'numerical' ? (string)(float)$x['numerical_answer'] : (string)$x['correct_options'];
    $sources  = [];
    $post = static function (string $action, string $label, string $cls = 'btn', string $confirm = '') use ($x, $return): string {
        return '<form method="post" action="ai_fix_action.php" class="inline-form"' . ($confirm ? ' onsubmit="return confirm(' . e(json_encode($confirm)) . ');"' : '') . '>'
            . csrf_field() . '<input type="hidden" name="action" value="' . e($action) . '"><input type="hidden" name="id" value="' . (int)$x['id'] . '">'
            . '<input type="hidden" name="return" value="' . e($return) . '"><button type="submit" class="' . e($cls) . '" data-key="' . e($action) . '">' . e($label) . '</button></form>';
    }; ?>
    <article class="panel review-q fix-card" id="fix-<?= (int)$x['id'] ?>" tabindex="-1" data-id="<?= (int)$x['id'] ?>">
        <div class="panel-head review-head">
            <span>
                <?php if (($tab === 'pending' && $safeOnly) || ($tab === 'auto' && !$x['verified'])): ?>
                    <input type="checkbox" class="bulk-cb" name="ids[]" value="<?= (int)$x['id'] ?>" form="bulk-form" aria-label="Tick fix <?= (int)$x['id'] ?>">
                <?php endif; ?>
                <a href="question_edit.php?id=<?= (int)$x['question_id'] ?>">#<?= (int)$x['question_id'] ?></a>
                · <?= e($x['chapter_name']) ?> · <?= e(ucfirst($x['difficulty'])) ?> · <?= e($x['question_type']) ?>
                <span class="hint"> · <?= e($x['status']) ?><?= $x['confidence'] ? ' · ' . e($x['confidence']) . ' confidence' : '' ?></span>
            </span>
            <span style="display: flex; gap: var(--space-1); flex-wrap: wrap;">
                <?php foreach ($types as $t): ?>
                    <span class="pill <?= in_array($t, ['answer_suspect', 'ambiguous', 'incomplete', 'wrong', 'figure'], true) ? 'pill-warn' : '' ?>"><?= e(AiFixer::TYPE_LABELS[$t] ?? $t) ?></span>
                <?php endforeach; ?>
                <span class="pill pill-danger katex-bad" hidden>LaTeX does not render</span>
            </span>
        </div>
        <div class="panel-body">
            <?php if ($x['answer_agrees'] !== null && (int)$x['answer_agrees'] === 0): ?>
                <?php if (in_array('key', $done, true)): ?>
                    <div class="notice notice-success">The key was changed to the AI's answer, <?= e(AiFixer::answerWords($x, (string)$x['ai_answer'])) ?>. The earlier key is in the question's History.</div>
                <?php else: ?>
                    <div class="notice notice-error fix-key">
                        <span>AI got <?= e(AiFixer::answerWords($x, (string)$x['ai_answer'])) ?>, the key says <?= e(AiFixer::answerWords($x, $keyNow)) ?>: read the solution and decide.</span>
                        <?php if (in_array('key', $parts, true)): ?>
                            <?= $post('accept_key', 'Use the AI\'s answer as the key', 'btn btn-sm', 'Make ' . AiFixer::answerWords($x, (string)$x['ai_answer']) . ' the answer key of this question? Papers already sat keep their marks.') ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <p class="hint" style="margin-top: 0;">Answer key: <?= e(AiFixer::answerWords($x, $keyNow)) ?>. It changes only when a person presses "Use the AI's answer as the key".</p>

            <?php if ($issues): ?>
                <ul class="fix-issues">
                    <?php foreach ($issues as $i): ?>
                        <li><span class="tag"><?= e(AiFixer::TYPE_LABELS[$i['type']] ?? $i['type']) ?></span> <strong><?= e($fieldLabel($i['field'])) ?>:</strong> <span class="tex"><?= e($i['detail']) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if ($x['figure_problem']): ?>
                <div class="fix-field fix-figure">
                    <div class="fix-field-head"><strong>Figure of the <?= e($x['figure_for'] ?: 'question') ?>: <?= $x['figure_problem'] === 'missing' ? 'missing' : 'does not match the text' ?></strong></div>
                    <?php if ($x['figure_detail']): ?><p class="tex" style="margin-top: 0;"><?= e($x['figure_detail']) ?></p><?php endif; ?>
                    <div class="fix-pair">
                        <div><div class="cell-sub">Now</div>
                            <?php if ($x['figure_old'] && !in_array('old_figure', $done, true)): ?>
                                <img class="fix-fig" src="<?= e(image_url($x['figure_old'])) ?>" alt="The figure the AI says is wrong">
                            <?php elseif ($x['figure_old']): ?>
                                <p class="hint">Removed from the question.</p>
                            <?php else: ?>
                                <p class="hint">No figure.</p>
                            <?php endif; ?>
                        </div>
                        <div><div class="cell-sub">New</div>
                            <?php if ($x['figure_new']): ?>
                                <img class="fix-fig" src="<?= e(image_url($x['figure_new'])) ?>" alt="The figure the AI drew">
                                <?php if (in_array('figure', $done, true)): ?><p class="hint">In the question.</p><?php endif; ?>
                            <?php else: ?>
                                <p class="hint">Not drawn yet. Drawing is one AI call, so it waits for you.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="fix-actions">
                        <?php if (in_array('figure', $parts, true)): ?>
                            <button type="button" class="btn fix-draw" data-fix="<?= (int)$x['id'] ?>"><?= $x['figure_new'] ? 'Draw again' : 'Draw new figure' ?></button>
                            <?php if ($x['figure_new']): ?><?= $post('use_figure', 'Use new figure', 'btn btn-primary') ?><?php endif; ?>
                        <?php endif; ?>
                        <?php if (in_array('old_figure', $parts, true)): ?>
                            <?= $post('remove_old_figure', 'Remove old figure', 'btn btn-danger', 'Take the old figure out of the question? It stays in the question\'s History.') ?>
                        <?php endif; ?>
                        <span class="hint fix-draw-msg" role="status"></span>
                    </div>
                    <?php if (in_array('old_figure', $parts, true)): ?>
                        <p class="hint" style="margin-bottom: 0;">The AI suggests removing the old figure; it never removes it by itself.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php foreach ($fixed as $field => $after):
                $before = (string)($original[$field] ?? '');
                $sources[$field] = [$before, (string)$after]; ?>
                <div class="fix-field">
                    <div class="fix-field-head"><strong><?= e($fieldLabel($field)) ?></strong>
                        <button type="button" class="btn btn-sm fix-diff-btn" data-field="<?= e($field) ?>">Show changes</button></div>
                    <div class="fix-pair">
                        <div><div class="cell-sub">Before</div><div class="tex fix-before"><?= rich($before, true) ?></div></div>
                        <div><div class="cell-sub">After</div><div class="tex fix-after"><?= rich((string)$after, true) ?></div></div>
                    </div>
                    <div class="fix-diff" data-field="<?= e($field) ?>" hidden></div>
                </div>
            <?php endforeach; ?>

            <?php if ($proposal): ?>
                <div class="solution-box">
                    <div class="cell-sub">Proposal — content to rewrite (a person must decide)</div>
                    <?php if (!empty($proposal['reason'])): ?><p><?= e($proposal['reason']) ?></p><?php endif; ?>
                    <?php foreach (AiFixer::FIELDS as $field): if (empty($proposal[$field]) || !is_string($proposal[$field])) continue;
                        $sources['proposal_' . $field] = [(string)($original[$field] ?? ''), (string)$proposal[$field]]; ?>
                        <div class="fix-field">
                            <div class="fix-field-head"><strong><?= e($fieldLabel($field)) ?></strong>
                                <button type="button" class="btn btn-sm fix-diff-btn" data-field="proposal_<?= e($field) ?>">Show changes</button></div>
                            <div class="fix-pair">
                                <div><div class="cell-sub">Now</div><div class="tex"><?= rich((string)($original[$field] ?? ''), true) ?></div></div>
                                <div><div class="cell-sub">Proposed</div><div class="tex fix-after"><?= rich((string)$proposal[$field], true) ?></div></div>
                            </div>
                            <div class="fix-diff" data-field="proposal_<?= e($field) ?>" hidden></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (!$fixed && !$proposal && $issues): ?>
                <details class="fix-field" <?= $oneByOne ? 'open' : '' ?>><summary>The question as it stands</summary>
                    <div class="tex" style="margin-top: var(--space-2);"><?= rich((string)($original['question'] ?? ''), true) ?></div>
                    <?php if (($original['solution'] ?? '') !== ''): ?>
                        <div class="cell-sub" style="margin-top: var(--space-2);">Solution</div>
                        <div class="tex"><?= rich((string)$original['solution'], true) ?></div>
                    <?php endif; ?>
                </details>
            <?php endif; ?>

            <?php if ($x['guard_notes']): ?>
                <details><summary class="hint">What the checks threw away</summary>
                    <pre class="hint" style="white-space: pre-wrap;"><?= e($x['guard_notes']) ?></pre></details>
            <?php endif; ?>

            <script type="application/json" class="fix-sources"><?= json_encode($sources, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>

            <div class="fix-actions">
                <?php
                if ($open && $fixed) {
                    echo $post('accept', 'Accept', 'btn btn-primary fix-accept');
                }
                if ($open && $proposal) {
                    echo $post('accept_proposal', 'Accept proposal', 'btn btn-primary fix-accept', 'Write the proposed text into the question? Read it first: it changes content.');
                }
                if ($open && ($fixed || $proposal)) {
                    echo '<a class="btn" data-key="edit" href="ai_fix_edit.php?id=' . (int)$x['id'] . '&amp;return=' . e(rawurlencode($return)) . '">Edit then accept</a>';
                }
                if ($open) {
                    echo $post('reject', $fixed || $proposal ? 'Reject' : ($done ? 'Done' : 'Dismiss'), 'btn btn-danger');
                }
                if ($x['status'] === 'auto_applied' && !$x['verified']) {
                    echo $post('verify', 'Looks right', 'btn btn-primary');
                }
                if ($applied || ($open && $x['revision_id'])) {
                    echo $post('revert', 'Revert', 'btn', 'Put the question back as it was before this fix, every part of it?');
                }
                ?>
                <a class="btn" href="question_edit.php?id=<?= (int)$x['question_id'] ?>">Open in editor</a>
            </div>
        </div>
    </article>

<?php endforeach; ?>

<?php if ($total > $perPage): ?>
    <div class="pager">
        <?php foreach (page_window($page, (int)ceil($total / $perPage)) as $p): ?>
            <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="?<?= e(http_build_query(array_filter(['tab' => $tab] + $f + ['page' => $p]))) ?>"><?= $p ?></a>
        <?php endforeach; ?>
        <span class="pager-count"><?= number_format($total) ?> fixes</span>
    </div>
<?php endif; ?>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/rich-text.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/ai-fixed.js')) ?>"></script>
<script>
// "Draw new figure": one AI call, then the page shows the drawing with "Use new figure".
document.querySelectorAll('.fix-draw').forEach(function (b) {
    b.addEventListener('click', function () {
        var msg = b.parentNode.querySelector('.fix-draw-msg');
        var fd = new FormData();
        fd.append('_csrf', <?= json_encode(csrf_token()) ?>);
        fd.append('fix_id', b.dataset.fix);
        b.disabled = true;
        var started = Date.now();
        var t = setInterval(function () { msg.textContent = 'The AI is drawing… ' + Math.round((Date.now() - started) / 1000) + ' s'; }, 1000);
        msg.textContent = 'The AI is drawing…';
        fetch('ai_fix_figure.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { ok: false, error: 'Could not reach the server.' }; })
            .then(function (r) {
                clearInterval(t);
                if (!r.ok) { msg.textContent = r.error; b.disabled = false; return; }
                location.hash = 'fix-' + b.dataset.fix;
                location.reload();
            });
    });
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
