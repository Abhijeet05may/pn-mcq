<?php
/**
 * The mistake notebook: questions to go back to, bookmarked ones, and
 * the ones already ticked off. Signed-in students only.
 *
 * It shows correct answers, so it follows the institute's choice about
 * results exactly as the result page does.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/student_shell.php';
require_once __DIR__ . '/../includes/mistake_chips.php';

Student::requireStudent();
Features::guard('notebook');
$studentId = Student::id();
if ($studentId === null) {
    redirect('student/select.php');
}

$showResult    = get_setting('show_result_to_student') === '1';
$showSolutions = get_setting('show_solutions_after') === '1';

$view = in_array($_GET['view'] ?? '', Notebook::VIEWS, true) ? $_GET['view'] : 'mistakes';
$chapterId = (int)($_GET['chapter'] ?? 0) ?: null;
$perPage = 25;
$page = max(1, (int)($_GET['page'] ?? 1));

$counts   = $showResult ? Notebook::counts($studentId) : [];
$chapters = $showResult ? Notebook::chapters($studentId, $view) : [];
$all      = $showResult ? Notebook::items($studentId, $view, $chapterId, 2000) : [];
// What went wrong, as the student said (Notebook::MISTAKE_TYPES), and the
// list narrowed to one kind.
$type = $view === 'mistakes' && isset(Notebook::MISTAKE_TYPES[$_GET['type'] ?? '']) ? (string)$_GET['type'] : '';
$typeCounts = $view === 'mistakes' ? Notebook::typeCounts($all) : [];
if ($type !== '') {
    $all = array_filter($all, static fn(array $r): bool => ($r['last_type'] ?? null) === $type);
}
$total    = count($all);
$items    = array_slice($all, ($page - 1) * $perPage, $perPage, true);

$questions = [];
if ($items) {
    $ids = array_keys($items);
    $in  = implode(',', array_fill(0, count($ids), '?'));
    foreach (Db::all("SELECT * FROM questions WHERE id IN ($in)", $ids) as $q) {
        $questions[(int)$q['id']] = $q;
    }
}
$passages = Attempt::passages(array_values($questions));

$labels = ['mistakes' => 'To revise', 'saved' => 'Bookmarked', 'understood' => 'Understood'];
$resultLabel = ['wrong' => 'Wrong last time', 'partial' => 'Part right last time', 'unattempted' => 'Skipped last time', 'correct' => 'Right last time'];
$qs = static fn(array $over): string => '?' . http_build_query(array_filter(array_merge(['view' => $view, 'chapter' => $chapterId, 'type' => $type], $over), static fn($v) => $v !== null && $v !== ''));

ob_start(); ?>
<?= $showResult ? mistake_chips_script() : '' ?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="if(window.renderMathInElement) renderMathInElement(document.body, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '\\[', right: '\\]', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false });"></script>
<style>
    .tabs { display: flex; gap: 6px; overflow-x: auto; }
    .tabs a { padding: 8px 14px; border-radius: 999px; border: 1px solid var(--s-line); background: var(--s-card);
              color: var(--s-ink-dim); text-decoration: none; font-size: 14px; white-space: nowrap; }
    .tabs a[aria-current="page"] { border-color: var(--s-primary); background: var(--s-primary-soft); color: var(--s-primary); font-weight: 600; }
    .nb-q { display: flex; flex-direction: column; gap: 12px; overflow-wrap: anywhere; }
    /* As on the result page: a picture keeps its own size and shape in the flex column. */
    .nb-q img { display: block; max-width: 100%; max-height: 320px; width: auto; height: auto; align-self: flex-start; object-fit: contain; border-radius: var(--s-radius); border: 1px solid var(--s-line-soft); }
    .nb-top { display: flex; justify-content: space-between; gap: 10px; align-items: flex-start; flex-wrap: wrap; }
    .opts { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; }
    .opts li { display: flex; gap: 10px; padding: 9px 12px; border-radius: var(--s-radius); border: 1px solid var(--s-line-soft); font-size: 15px; }
    .opts li.is-correct { border-color: var(--s-ok); background: var(--s-ok-soft); }
    .opts li.is-wrong { border-color: var(--s-danger); background: var(--s-danger-soft); }
    .opts .tag { margin-left: auto; font-size: 12px; font-weight: 600; white-space: nowrap; }
    .opts img { max-height: 90px; }
    .sol { background: var(--s-primary-soft); border-radius: var(--s-radius); padding: 12px 14px; }
    .nb-actions { display: flex; gap: 8px; flex-wrap: wrap; }
    .nb-actions form { margin: 0; }
    .pager { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }
    .mt-sum { display: grid; gap: 12px; }
    .mt-rows { display: grid; gap: 8px; }
    .mt-row { display: grid; grid-template-columns: 170px minmax(0, 1fr) 36px; gap: 10px; align-items: center; font-size: 14px; }
    .mt-row b { text-align: right; font-variant-numeric: tabular-nums; }
    .mt-row .s-bar { width: 100%; height: 8px; }
    .mt-row .s-bar > span { background: var(--s-warn); }
    .mt-advice { margin: 0; padding: 10px 12px; border-radius: var(--s-radius); background: var(--s-warn-soft); font-size: 14px; }
    .mt-filter { display: flex; flex-wrap: wrap; gap: 6px; }
    .mt-filter a { padding: 6px 12px; border-radius: 99px; border: 1px solid var(--s-line); background: var(--s-card); color: var(--s-ink-dim);
                   font-size: 13px; font-weight: 600; text-decoration: none; }
    .mt-filter a[aria-current="page"] { background: var(--s-warn-soft); border-color: var(--s-warn); color: var(--s-warn); }
    @media (max-width: 560px) { .mt-row { grid-template-columns: 120px minmax(0, 1fr) 30px; } }
</style>
<?php
student_shell_start('Notebook', 'notebook', ['head' => ob_get_clean()]);
?>
<main class="s-main">
    <div class="s-head-row">
        <div class="s-head">
            <h1>Notebook</h1>
            <p>Questions you got wrong or skipped, until you get them right or tick them off. Bookmark any question to keep it here.</p>
        </div>
        <?php if ($showResult && $view !== 'understood' && $total > 0): ?>
            <form method="post" action="notebook_practice.php" class="s-head-actions">
                <?= csrf_field() ?>
                <input type="hidden" name="view" value="<?= e($view) ?>">
                <?php if ($chapterId): ?><input type="hidden" name="chapter" value="<?= (int)$chapterId ?>"><?php endif; ?>
                <button type="submit" class="s-btn">Practise <?= min(20, $total) ?> of these</button>
            </form>
        <?php endif; ?>
    </div>

<?php if (!$showResult): ?>
    <div class="s-card"><p class="s-muted">Your institute shares results separately, so the notebook is not available.</p></div>
<?php else: ?>
    <nav class="tabs" aria-label="Notebook sections">
        <?php foreach ($labels as $v => $l): ?>
            <a href="?view=<?= $v ?>" <?= $v === $view ? 'aria-current="page"' : '' ?>><?= e($l) ?> <?= (int)($counts[$v] ?? 0) ?></a>
        <?php endforeach; ?>
    </nav>

    <?php if (count($chapters) > 1): ?>
        <form method="get" class="s-field" style="max-width: 360px;">
            <input type="hidden" name="view" value="<?= e($view) ?>">
            <label for="nb-ch" class="s-small">Chapter</label>
            <select id="nb-ch" name="chapter" class="s-select" onchange="this.form.submit()">
                <option value="">All chapters</option>
                <?php // Under their subject once the notebook holds more than one (1.98.0).
                require_once __DIR__ . '/../includes/chapter_options.php';
                echo chapter_options(Subject::chapters('c.id IN (' . implode(',', array_map('intval', array_keys($chapters))) . ')'), (int)$chapterId, 'name'); ?>
            </select>
        </form>
    <?php endif; ?>

    <?php $typed = array_sum($typeCounts);
    if ($view === 'mistakes' && $typed > 0):
        $topType = array_search(max($typeCounts), $typeCounts, true); ?>
        <section class="s-card mt-sum" aria-label="Your mistakes by type">
            <div class="s-label" style="margin: 0;">Your mistakes by type</div>
            <div class="mt-rows">
                <?php foreach (Notebook::MISTAKE_TYPES as $k => [$label]): ?>
                    <div class="mt-row"><span><?= e($label) ?></span>
                        <span class="s-bar" aria-hidden="true"><span style="width: <?= (int)round(100 * $typeCounts[$k] / max(1, $typed)) ?>%"></span></span>
                        <b><?= (int)$typeCounts[$k] ?></b></div>
                <?php endforeach; ?>
            </div>
            <p class="mt-advice"><b>Most of yours: <?= e(Notebook::MISTAKE_TYPES[$topType][0]) ?>.</b> <?= e(Notebook::MISTAKE_TYPES[$topType][1]) ?></p>
            <nav class="mt-filter" aria-label="Show mistakes of one type">
                <a href="<?= e($qs(['type' => null, 'page' => null])) ?>" <?= $type === '' ? 'aria-current="page"' : '' ?>>All</a>
                <?php foreach (Notebook::MISTAKE_TYPES as $k => [$label]): if (!$typeCounts[$k]) continue; ?>
                    <a href="<?= e($qs(['type' => $k, 'page' => null])) ?>" <?= $type === $k ? 'aria-current="page"' : '' ?>><?= e($label) ?> <?= (int)$typeCounts[$k] ?></a>
                <?php endforeach; ?>
            </nav>
        </section>
    <?php endif; ?>

    <?php if (!$items): ?>
        <div class="s-card">
            <p class="s-muted">
                <?= $view === 'mistakes' ? 'Nothing to revise here. Questions you get wrong or skip in a test will appear here.'
                    : ($view === 'saved' ? 'No bookmarks yet. Use "Bookmark" under a question on a result page or here.'
                    : 'Nothing ticked off yet.') ?>
            </p>
        </div>
    <?php endif; ?>

    <?php foreach ($items as $qid => $it):
        $q = $questions[$qid] ?? null;
        if (!$q) continue;
        $right  = parse_options((string)($q['correct_options'] ?? ''));
        $chosen = parse_options((string)$it['last_answer']);
        $inFig  = (int)$q['options_in_figure'] === 1; ?>
        <article class="s-card nb-q" id="nq-<?= $qid ?>">
            <div class="nb-top">
                <div>
                    <div class="s-row-title"><?= e($it['chapter_name'] ?? 'Question') ?></div>
                    <div class="s-small">
                        <?= e($resultLabel[$it['last_result']] ?? '') ?> · seen <?= (int)$it['seen'] ?>×<?= (int)$it['wrongs'] ? ', wrong ' . (int)$it['wrongs'] . '×' : '' ?>
                    </div>
                </div>
                <span style="display: flex; gap: 6px; flex-wrap: wrap;">
                    <?php if (!empty($it['last_type']) && isset(Notebook::MISTAKE_TYPES[$it['last_type']])): ?><span class="s-pill warn"><?= e(Notebook::MISTAKE_TYPES[$it['last_type']][0]) ?></span><?php endif; ?>
                    <?php if ((int)$it['bookmarked']): ?><span class="s-pill live">Bookmarked</span><?php endif; ?>
                </span>
            </div>

            <?php if (!empty($q['passage_id']) && isset($passages[(int)$q['passage_id']])): ?>
                <div class="s-note"><div class="s-label">Passage</div><?= rich($passages[(int)$q['passage_id']]['content']) ?></div>
            <?php endif; ?>
            <div><?= rich($q['question']) ?></div>
            <?php if ($q['image']): ?><img src="<?= e(image_url($q['image'])) ?>" alt="Figure"><?php endif; ?>

            <?php if ($q['question_type'] === 'numerical'): ?>
                <div class="s-note">
                    Your last answer: <b><?= $it['last_answer'] === '' ? 'none' : e($it['last_answer']) ?></b> ·
                    Correct: <b><?= e((float)$q['numerical_answer'] . ' ± ' . (float)$q['numerical_tolerance']) ?></b>
                </div>
            <?php else: ?>
                <ul class="opts">
                    <?php for ($o = 1; $o <= 6; $o++):
                        $txt = trim((string)($q["option$o"] ?? ''));
                        $img = $inFig ? null : ($q["option{$o}_image"] ?? null);
                        if ($txt === '' && !$img && !($inFig && $o <= 4)) continue;
                        $isR = in_array($o, $right, true);
                        $isM = in_array($o, $chosen, true); ?>
                        <li class="<?= $isR ? 'is-correct' : ($isM ? 'is-wrong' : '') ?>">
                            <strong>(<?= e(option_letter($o)) ?>)</strong>
                            <span><?php if ($img): ?><img src="<?= e(image_url($img)) ?>" alt=""><?php elseif (!$inFig): ?><?= rich($txt) ?><?php endif; ?></span>
                            <?php if ($isR || $isM): ?><span class="tag"><?= $isR && $isM ? 'Your answer · correct' : ($isR ? 'Correct' : 'Your last answer') ?></span><?php endif; ?>
                        </li>
                    <?php endfor; ?>
                </ul>
            <?php endif; ?>

            <?php if ($showSolutions && ($q['solution'] || $q['solution_image'])): ?>
                <details class="sol">
                    <summary style="cursor: pointer; font-weight: 600;">Solution</summary>
                    <?php if ($q['solution']): ?><div style="margin-top: 8px;"><?= rich($q['solution']) ?></div><?php endif; ?>
                    <?php if ($q['solution_image']): ?><img src="<?= e(image_url($q['solution_image'])) ?>" alt="Solution figure"><?php endif; ?>
                </details>
            <?php endif; ?>

            <?php if (in_array($it['last_result'], ['wrong', 'partial'], true) && !empty($it['last_attempt'])): ?>
                <?= mistake_chips((int)$it['last_attempt'], $qid, $it['last_type'] ?? null) ?>
            <?php endif; ?>

            <div class="nb-actions">
                <form method="post" action="notebook_action.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="question_id" value="<?= $qid ?>">
                    <input type="hidden" name="flag" value="bookmarked">
                    <input type="hidden" name="on" value="<?= (int)$it['bookmarked'] ? 0 : 1 ?>">
                    <input type="hidden" name="back" value="<?= e('student/notebook.php' . $qs(['page' => $page])) ?>">
                    <button type="submit" class="s-btn quiet sm"><?= (int)$it['bookmarked'] ? 'Remove bookmark' : 'Bookmark' ?></button>
                </form>
                <form method="post" action="notebook_action.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="question_id" value="<?= $qid ?>">
                    <input type="hidden" name="flag" value="understood">
                    <input type="hidden" name="on" value="<?= $it['understood_at'] ? 0 : 1 ?>">
                    <input type="hidden" name="back" value="<?= e('student/notebook.php' . $qs(['page' => $page])) ?>">
                    <button type="submit" class="s-btn <?= $it['understood_at'] ? 'quiet' : 'outline' ?> sm"><?= $it['understood_at'] ? 'Move back to revise' : 'I understand this now' ?></button>
                </form>
                <?php if (Features::on('doubts')): ?><a class="s-btn quiet sm" href="<?= e(url('student/doubts.php?question_id=' . $qid)) ?>">Ask a doubt</a><?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>

    <?php if ($total > $perPage): ?>
        <div class="pager">
            <?php for ($p = 1; $p <= (int)ceil($total / $perPage); $p++): ?>
                <a class="s-btn sm <?= $p === $page ? '' : 'quiet' ?>" href="<?= e($qs(['page' => $p])) ?>"><?= $p ?></a>
            <?php endfor; ?>
            <span class="s-small"><?= $total ?> questions</span>
        </div>
    <?php endif; ?>
<?php endif; ?>
</main>
<?php student_shell_end(); ?>
