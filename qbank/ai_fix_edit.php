<?php
/**
 * "Edit then accept": the AI's version of the changed fields, in editors
 * with a live preview. Saving writes what is in the boxes (a person's
 * text, so it is not held to the AI guards) after a revision is kept.
 * The answer key, type, chapter and level are not on this page.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);
Features::guard('ai_fixer');

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$fix = Db::one('SELECT f.*, q.question_type, c.name AS chapter_name FROM ai_fixes f JOIN questions q ON q.id = f.question_id JOIN chapters c ON c.id = q.chapter_id WHERE f.id = ?', [$id]);
if (!$fix) {
    flash('That fix no longer exists.', 'error');
    redirect('qbank/ai_fixed.php');
}
parse_str((string)($_GET['return'] ?? $_POST['return'] ?? ''), $back);
$back = array_intersect_key($back, array_flip(['tab', 'chapter_id', 'type', 'field', 'confidence', 'run', 'date', 'page']));
$returnQs = http_build_query($back);

$original = json_decode((string)$fix['original'], true) ?: [];
$fixed = json_decode((string)$fix['fixed'], true) ?: [];
$proposal = json_decode((string)$fix['proposal'], true) ?: [];
// The AI's version of every field it touched; proposals win over safe fixes.
$after = $fixed;
foreach (['question', 'solution'] as $f) {
    if (!empty($proposal[$f])) $after[$f] = $proposal[$f];
}
$fieldLabel = static fn(string $field): string => $field === 'question' ? 'Question' : ($field === 'solution' ? 'Solution' : 'Option ' . strtoupper(option_letter((int)substr($field, 6))));

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $fields = [];
    foreach (array_keys($after) as $f) {
        if (in_array($f, AiFixer::FIELDS, true) && isset($_POST[$f]) && is_string($_POST[$f])) {
            $fields[$f] = $_POST[$f];
        }
    }
    try {
        AiFixer::apply($id, (int)(Auth::user()['id'] ?? 0), 'edited', $fields);
        flash('Saved. The earlier version is in the question\'s History.');
        redirect('qbank/ai_fixed.php' . ($returnQs !== '' ? '?' . $returnQs : ''));
    } catch (RuntimeException $e) {
        $error = error_text($e);
        $after = array_merge($after, $fields);
    }
}

$pageTitle = 'Edit AI fix for question #' . (int)$fix['question_id'];
$area      = AREA_QBANK;
$navKey    = 'ai-fixed';
require __DIR__ . '/../includes/header.php';
?>

<p><a href="ai_fixed.php<?= $returnQs !== '' ? '?' . e($returnQs) : '' ?>">&lsaquo; Back to AI fixed questions</a></p>
<?php if ($error): ?><div class="notice notice-error"><?= e($error) ?></div><?php endif; ?>
<?php if ($fix['status'] !== 'pending'): ?><div class="notice notice-info">This fix is <?= e($fix['status']) ?> and can no longer be applied.</div><?php endif; ?>

<form method="post" action="ai_fix_edit.php" class="panel">
    <div class="panel-head"><?= e($fix['chapter_name']) ?> · question #<?= (int)$fix['question_id'] ?></div>
    <div class="panel-body">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="return" value="<?= e($returnQs) ?>">
        <?php foreach ($after as $f => $text): if (!in_array($f, AiFixer::FIELDS, true)) continue; ?>
            <div class="form-group">
                <label class="form-label" for="e-<?= e($f) ?>"><?= e($fieldLabel($f)) ?></label>
                <details style="margin-bottom: var(--space-2);"><summary class="hint">Before the AI</summary>
                    <div class="tex" style="padding: var(--space-2);"><?= rich((string)($original[$f] ?? ''), true) ?></div></details>
                <textarea id="e-<?= e($f) ?>" name="<?= e($f) ?>" class="form-control katex-editor<?= in_array($f, ['question', 'solution'], true) ? ' rich-editor' : '' ?>" rows="<?= str_starts_with($f, 'option') ? 2 : 6 ?>"
                    <?php if (in_array($f, ['question', 'solution'], true)): ?>data-upload="<?= e(url('qbank/rich_image.php')) ?>" data-kind="<?= e($f) ?>"<?php endif; ?>><?= e((string)$text) ?></textarea>
                <div class="katex-preview"></div>
            </div>
        <?php endforeach; ?>
        <p class="hint">The answer key, type, chapter and level are not changed here. Change them in the question editor if they are wrong.</p>
        <button type="submit" class="btn btn-primary" <?= $fix['status'] === 'pending' ? '' : 'disabled' ?>>Save and accept</button>
    </div>
</form>

<style>
.katex-preview { margin-top: 8px; padding: 8px; background: var(--surface-page); border: 1px solid var(--border-strong); border-radius: var(--radius); min-height: 38px; }
.katex-error { color: var(--state-danger); font-size: 13px; display: block; margin-top: 4px; }
</style>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/rich-text.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/rich-editor.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/qbank.js')) ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.tex').forEach(function (el) { window.RichText.math(el); });
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
