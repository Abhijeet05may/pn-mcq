<?php

/**
 * Saved "Why? Explain with AI" answers (1.103.0).
 *
 * An explanation is written once for a question, an answer and a language,
 * and every later student with that answer reads the same one (Ai::explain()).
 * So a wrong one is read by many: students report it from their result, two
 * reports delete it by themselves, and here staff read what was reported,
 * delete an explanation or say it is fine.
 *
 * In qbank/ because checking an explanation is checking content. Nothing here
 * says who asked or who reported: an explanation is kept by question, answer
 * and language only.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('ai_teacher');

$ready = Ai::cacheReady();
$per = 30;

$f = [
    'show' => ($_GET['show'] ?? '') === 'all' ? 'all' : (($_GET['show'] ?? '') === 'flagged' ? 'flagged' : ''),
    'q'    => max(0, (int)($_GET['q'] ?? 0)),
    'sort' => ($_GET['sort'] ?? '') === 'used' ? 'used' : '',
];
$page = max(1, (int)($_GET['page'] ?? 1));
$link = static function (array $over = []) use (&$f, &$page): string {
    $q = array_filter(array_merge($f, ['page' => $page > 1 ? $page : 0], $over));
    return 'ai_explanations.php' . ($q ? '?' . http_build_query($q) : '');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'drop') {
        flash(Ai::dropSaved($id)
            ? 'Deleted. The next student who asks gets a new explanation.'
            : 'That explanation had already gone.');
    } elseif ($action === 'fine') {
        flash(Ai::clearFlags($id) ? 'Reports cleared. The explanation stays.' : 'That explanation had already gone.');
    }
    $back = (string)($_POST['back'] ?? '');
    redirect('qbank/ai_explanations.php' . (preg_match('/^\?[A-Za-z0-9=&%_.\-]*$/', $back) ? $back : ''));
}

$counts = $ready ? Ai::savedCounts($f['q']) : ['all' => 0, 'flagged' => 0];
// Reported first while any wait; otherwise every saved explanation.
if ($f['show'] === '') {
    $f['show'] = $counts['flagged'] > 0 ? 'flagged' : 'all';
}
$list = $ready ? Ai::savedExplanations(['show' => $f['show'] === 'flagged' ? 'flagged' : '', 'q' => $f['q'], 'sort' => $f['sort']], $page, $per) : ['rows' => [], 'total' => 0];
$pages = max(1, (int)ceil($list['total'] / $per));
$use = $ready ? Ai::savedUse(30) : ['answers' => 0];

$pageTitle = 'AI explanations';
$area      = AREA_QBANK;
$navKey    = 'ai-explanations';
require __DIR__ . '/../includes/header.php';
?>

<?php if (!$ready): ?>
    <div class="notice notice-warn">Saved explanations can be listed once the database update for 1.103.0 has run (pn_db_update.php).</div>
<?php else: ?>

<div class="ar-top">
    <nav class="ar-tabs" aria-label="Saved explanations">
        <a class="ar-tab<?= $f['show'] === 'flagged' ? ' is-on' : '' ?><?= $counts['flagged'] === 0 ? ' is-zero' : '' ?>" href="<?= e($link(['show' => 'flagged', 'page' => 0])) ?>"
           <?= $f['show'] === 'flagged' ? 'aria-current="page"' : '' ?>>Reported by students <b><?= number_format($counts['flagged']) ?></b></a>
        <a class="ar-tab<?= $f['show'] === 'all' ? ' is-on' : '' ?><?= $counts['all'] === 0 ? ' is-zero' : '' ?>" href="<?= e($link(['show' => 'all', 'page' => 0])) ?>"
           <?= $f['show'] === 'all' ? 'aria-current="page"' : '' ?>>All saved <b><?= number_format($counts['all']) ?></b></a>
    </nav>
    <form method="get" action="ai_explanations.php" class="ae-find">
        <input type="hidden" name="show" value="<?= e($f['show']) ?>">
        <label class="visually-hidden" for="ae-q">Question number</label>
        <input type="number" id="ae-q" name="q" min="1" class="form-control" placeholder="Question #" value="<?= $f['q'] ?: '' ?>">
        <label class="visually-hidden" for="ae-sort">Order</label>
        <select id="ae-sort" name="sort" class="form-control">
            <option value="">Newest first</option>
            <option value="used"<?= $f['sort'] === 'used' ? ' selected' : '' ?>>Shown most often</option>
        </select>
        <button type="submit" class="btn">Show</button>
        <?php if ($f['q'] || $f['sort']): ?><a class="btn" href="<?= e('ai_explanations.php?show=' . $f['show']) ?>">Clear</a><?php endif; ?>
    </form>
</div>

<p class="ae-lead">
    When a student presses "Why? Explain with AI", the answer is saved. The next student with the same answer reads the
    saved one, with no new AI call.
    <?php if ($use['answers'] > 0): ?>
        In the last 30 days saved explanations were shown <strong><?= number_format($use['answers']) ?></strong> time<?= $use['answers'] === 1 ? '' : 's' ?> without asking the AI again.
    <?php endif; ?>
</p>

<?php if (!$list['rows']): ?>
    <div class="panel"><div class="panel-body">
        <div class="empty-state">
            <?php if ($f['show'] === 'flagged'): ?>
                <strong>Nothing reported</strong>No student has said a saved explanation looks wrong.
            <?php elseif ($f['q']): ?>
                <strong>None for question #<?= (int)$f['q'] ?></strong>No student has asked the AI about it yet, or its explanations were deleted when the question changed.
            <?php else: ?>
                <strong>Nothing saved yet</strong>Explanations appear here once students use "Why? Explain with AI" on their results.
            <?php endif; ?>
        </div>
    </div></div>
<?php endif; ?>

<?php foreach ($list['rows'] as $r):
    $id = (int)$r['id'];
    $flags = (int)$r['flags'];
    $lang = Ai::LANGUAGE_NAMES[(string)$r['lang']] ?? '';
?>
    <article class="panel ae-card<?= $flags > 0 ? ' is-flagged' : '' ?>">
        <div class="panel-body">
            <div class="ae-head">
                <a class="ae-q" href="question_edit.php?id=<?= (int)$r['question_id'] ?>">Question #<?= (int)$r['question_id'] ?></a>
                <span class="hint"><?= e((string)$r['chapter_name']) ?></span>
                <?php if ($flags > 0): ?>
                    <span class="pill pill-warn">Reported by <?= $flags ?> student<?= $flags === 1 ? '' : 's' ?></span>
                <?php endif; ?>
            </div>

            <details class="ae-question">
                <summary>Show the question</summary>
                <div class="tex math"><?= rich((string)$r['question'], true) ?></div>
                <p class="hint">Correct answer: <strong><?= e(Question::answerLabel($r)) ?></strong></p>
            </details>

            <dl class="ae-facts">
                <div><dt>Written for the answer</dt><dd><?= e(Ai::givenWords($r, $r['given'])) ?></dd></div>
                <?php if ($lang !== ''): ?><div><dt>Language</dt><dd><?= e($lang) ?></dd></div><?php endif; ?>
                <div><dt>Shown again</dt><dd><?= number_format((int)$r['hits']) ?> time<?= (int)$r['hits'] === 1 ? '' : 's' ?></dd></div>
                <div><dt>Saved</dt><dd><?= e(fmt_datetime((string)$r['created_at'])) ?></dd></div>
            </dl>

            <details class="ae-text"<?= $flags > 0 ? ' open' : '' ?>>
                <summary>What the AI wrote</summary>
                <div class="ae-body math"><?= nl2br(e((string)$r['content'])) ?></div>
            </details>

            <div class="ae-actions">
                <?php if ($flags > 0): ?>
                    <form method="post" action="ai_explanations.php">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="back" value="<?= e(substr($link(), strlen('ai_explanations.php'))) ?>">
                        <button type="submit" name="action" value="fine" class="btn">It is fine, keep it</button>
                    </form>
                <?php endif; ?>
                <form method="post" action="ai_explanations.php" data-confirm="Delete this explanation? The next student who asks gets a new one, and that call is counted.">
                    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="back" value="<?= e(substr($link(), strlen('ai_explanations.php'))) ?>">
                    <button type="submit" name="action" value="drop" class="btn<?= $flags > 0 ? ' btn-primary' : '' ?>">Delete it</button>
                </form>
            </div>
        </div>
    </article>
<?php endforeach; ?>

<?php if ($pages > 1): ?>
    <div class="pager">
        <?php if ($page > 1): ?><a class="btn btn-sm" href="<?= e($link(['page' => $page - 1])) ?>">&lsaquo; Previous</a><?php endif;
        $prev = null;
        foreach (page_window($page, $pages) as $p):
            if ($prev !== null && $p > $prev + 1): ?><span class="pager-gap">…</span><?php endif; ?>
            <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>" href="<?= e($link(['page' => $p])) ?>"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
        <?php $prev = $p;
        endforeach;
        if ($page < $pages): ?><a class="btn btn-sm" href="<?= e($link(['page' => $page + 1])) ?>">Next &rsaquo;</a><?php endif; ?>
        <span class="pager-count"><?= number_format($list['total']) ?> explanation<?= $list['total'] === 1 ? '' : 's' ?></span>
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
document.querySelectorAll('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (ev) {
        if (!window.confirm(f.getAttribute('data-confirm'))) { ev.preventDefault(); }
    });
});
</script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
