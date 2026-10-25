<?php
/**
 * Every earlier version of one question, newest first, each kept just
 * before somebody (or the AI fixer) changed it. Restore puts a version
 * back; the version being replaced is saved first, so a restore can be
 * undone the same way.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$current = Question::find($id);
if (!$current) {
    flash('Question not found.', 'error');
    redirect('qbank/questions.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        $rev = (int)($_POST['revision_id'] ?? 0);
        if ((int)Db::value('SELECT question_id FROM question_revisions WHERE id = ?', [$rev]) !== $id) {
            throw new RuntimeException('That version does not belong to this question.');
        }
        Question::restoreRevision($rev);
        flash('That version is back. The one it replaced is at the top of the history, if you need it again.');
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect('qbank/question_history.php?id=' . $id);
}

$revisions = Db::all(
    'SELECT r.id, r.reason, r.ai_fix_id, r.created_at, r.snapshot, u.display_name, u.username
       FROM question_revisions r LEFT JOIN admin_users u ON u.id = r.changed_by
      WHERE r.question_id = ? ORDER BY r.id DESC LIMIT 100',
    [$id]
);

/** One version, shown the way the editor previews it. */
function history_version(array $q): string
{
    $out = '<div class="review-text tex">' . rich((string)($q['question'] ?? ''), true) . '</div>';
    if (!empty($q['image'])) {
        $out .= '<img class="review-img" src="' . e((string)image_url($q['image'])) . '" alt="Question figure">';
    }
    if (($q['question_type'] ?? '') === 'numerical') {
        $out .= '<p><strong>Answer:</strong> ' . e(Question::answerLabel($q)) . '</p>';
    } else {
        $key = parse_options((string)($q['correct_options'] ?? ''));
        $out .= '<ol class="review-options">';
        for ($n = 1; $n <= MAX_OPTIONS; $n++) {
            $t = trim((string)($q["option$n"] ?? ''));
            if ($t === '' && empty($q["option{$n}_image"])) continue;
            $out .= '<li class="review-option' . (in_array($n, $key, true) ? ' is-correct' : '') . '"><span class="opt-letter">'
                . e(strtoupper(option_letter($n))) . '</span><span class="opt-body tex">' . rich($t, true)
                . (!empty($q["option{$n}_image"]) ? '<img class="opt-img" src="' . e((string)image_url($q["option{$n}_image"])) . '" alt="">' : '')
                . '</span></li>';
        }
        $out .= '</ol>';
    }
    if (!empty($q['solution']) || !empty($q['solution_image'])) {
        $out .= '<div class="solution-box"><div class="cell-sub">Solution</div><div class="tex">' . rich((string)($q['solution'] ?? ''), true) . '</div>'
            . (!empty($q['solution_image']) ? '<img class="review-img" src="' . e((string)image_url($q['solution_image'])) . '" alt="Solution figure">' : '')
            . '</div>';
    }
    $out .= '<p class="hint">' . e(ucfirst((string)($q['difficulty'] ?? ''))) . ' · ' . e((string)($q['question_type'] ?? ''))
        . ' · ' . (!empty($q['is_active']) ? 'shown to students' : 'hidden') . '</p>';
    return $out;
}

$pageTitle = 'History of question #' . $id;
$area      = AREA_QBANK;
$navKey    = 'questions';
require __DIR__ . '/../includes/header.php';
?>

<p><a href="question_edit.php?id=<?= $id ?>">&lsaquo; Back to the question</a></p>

<div class="panel">
    <div class="panel-head">Now</div>
    <div class="panel-body"><?= history_version($current) ?></div>
</div>

<?php if (!$revisions): ?>
    <div class="panel"><div class="panel-body"><div class="empty-state"><strong>No earlier versions</strong>A version is kept each time the question is changed.</div></div></div>
<?php endif; ?>

<?php foreach ($revisions as $r): $snap = json_decode((string)$r['snapshot'], true) ?: []; ?>
    <details class="panel">
        <summary class="panel-head panel-head-split" style="cursor: pointer;">
            <span><?= e(fmt_datetime($r['created_at'])) ?> · before: <?= e($r['reason']) ?>
                <?php if ($r['ai_fix_id']): ?> (AI fix #<?= (int)$r['ai_fix_id'] ?>)<?php endif; ?></span>
            <span class="hint"><?= e($r['display_name'] ?: ($r['username'] ?: 'the system')) ?></span>
        </summary>
        <div class="panel-body">
            <?= history_version($snap) ?>
            <form method="post" action="question_history.php" class="inline-form"
                  onsubmit="return confirm('Put this version back? The current one is kept in the history.');">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="revision_id" value="<?= (int)$r['id'] ?>">
                <button type="submit" class="btn btn-primary">Restore this version</button>
            </form>
        </div>
    </details>
<?php endforeach; ?>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
document.querySelectorAll('.tex').forEach(function (el) {
    if (window.renderMathInElement) renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}], throwOnError: false });
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
