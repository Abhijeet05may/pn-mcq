<?php
/**
 * A mock test file read and waiting (lib/MockPaper.php): every question as
 * it will be on the paper, with the Topic it is filed under, the AI fixer on
 * each card (qbank/mock_ai.php, assets/js/mock-ai.js), and Save. What waits is
 * in the session (rule 9); the form sends only Save or Cancel.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/mock_question_card.php';

Auth::require(AREA_QBANK);

$wait = $_SESSION['mock_import'] ?? null;
if (!is_array($wait) || empty($wait['import'])) {
    flash('No mock test file is waiting. Read one first.', 'error');
    redirect('qbank/mock_papers.php');
}
$import = $wait['import'];
$mockId = (int)($wait['mock_id'] ?? 0);
$paper = $mockId ? MockPaper::find($mockId) : null;
$back = $mockId ? 'qbank/mock_paper.php?id=' . $mockId : 'qbank/mock_papers.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'cancel') {
        MockPaper::discard($import);
        unset($_SESSION['mock_import']);
        flash('The file was not saved.');
        redirect($back);
    }
    try {
        $id = MockPaper::save(Auth::user(), $import, $mockId ? null : $wait['details'], $mockId ? null : $wait['marks'], $mockId);
        unset($_SESSION['mock_import']);
        flash(count($import['questions']) . ' questions saved to the paper. ' . ($paper && (int)$paper['is_active'] ? 'Students see them now.' : 'It is a draft: check it, then publish it.'), 'success');
        redirect('qbank/mock_paper.php?id=' . $id);
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash(error_text($e), 'error');
        redirect('qbank/mock_preview.php');
    }
}

$subject = (string)(Db::value('SELECT name FROM subjects WHERE id = ?', [(int)$import['subject_id']]) ?: '');
$problems = array_sum(array_map(static fn($q) => count($q['problems'] ?? []) > 0 ? 1 : 0, $import['questions']));
$aiOn = MockPaper::aiOffered();
$byType = array_count_values(array_column($import['questions'], 'question_type'));

$pageTitle = 'Check the mock test file';
$area      = AREA_QBANK;
$navKey    = 'mock-upload';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(asset_url('assets/css/mock-papers.css')) ?>">

<div class="panel">
    <div class="panel-body">
        <dl class="mp-sum">
            <div><dt><?= $paper ? 'Adding to' : 'New paper' ?></dt><dd><?= e($paper ? (string)$paper['name'] : (string)$wait['details']['name']) ?></dd></div>
            <div><dt>Course</dt><dd><?= e((string)$import['course']) ?></dd></div>
            <div><dt>Subject</dt><dd><?= e($subject) ?></dd></div>
            <div><dt>File</dt><dd><?= e((string)$import['file']) ?></dd></div>
            <div><dt>Questions</dt><dd><?= count($import['questions']) ?>
                <span class="cell-sub">(<?= e(implode(', ', array_map(static fn($t, $n) => $n . ' ' . strtolower(MockPaper::TYPES[$t] ?? $t), array_keys($byType), $byType))) ?>)</span></dd></div>
            <?php if (!$paper): ?><div><dt>Time</dt><dd><?= (int)$wait['details']['duration_min'] ?> min</dd></div><?php endif; ?>
        </dl>
    </div>
</div>


<div class="panel" id="mq-problems"<?= $problems ? '' : ' hidden' ?>><div class="panel-body mq-problem" style="margin: 0;">
    <span data-mq-count><?= $problems ?></span> question(s) have a problem (marked in red below). The paper keeps the file's order and numbering, so nothing is saved until each is put right<?= $aiOn ? ': with the AI check on its card, or in the file, read again' : ' in the file and read again' ?>.
</div></div>

<?php if ($aiOn): ?>
    <div class="panel"><div class="panel-body mq-ai-bar" id="mq-ai-bar">
        <button type="button" class="btn" data-mq-all>Check all with AI</button>
        <progress max="<?= count($import['questions']) ?>" value="0" hidden></progress>
        <span class="cell-sub" data-mq-status>The AI checks each question's text, maths, figure and answer. Nothing changes until you press a button on its card. Each check uses one of today's <?= AiFixer::dailyLimit() ?> AI checks (<?= max(0, AiFixer::dailyLimit() - AiFixer::usedToday()) ?> left).</span>
    </div></div>
<?php endif; ?>

<form method="post" action="mock_preview.php">
    <?= csrf_field() ?>
    <?php if (!empty($import['notes'])): ?>
        <div class="panel"><div class="panel-body">
            <?php foreach ($import['notes'] as $n): ?><p class="mq-note"><?= e((string)$n) ?></p><?php endforeach; ?>
        </div></div>
    <?php endif; ?>

    <div class="panel">
        <div class="panel-head panel-head-split"><span>The questions, as they will be on the paper</span>
            <span class="mp-actions">
                <button type="submit" name="action" value="cancel" class="btn btn-sm" formnovalidate>Cancel</button>
                <button type="submit" name="action" value="save" class="btn btn-primary btn-sm" data-mq-save <?= $problems ? 'disabled' : '' ?>>Save to the paper</button>
            </span>
        </div>
        <div class="panel-body mq-list">
            <?php foreach ($import['questions'] as $i => $q):
                mock_q_card($q, $i + 1, MockPaper::cardOptions($q, $i, $subject, $aiOn));
            endforeach; ?>
        </div>
        <div class="panel-body mp-actions" style="border-top: 1px solid var(--border);">
            <button type="submit" name="action" value="cancel" class="btn" formnovalidate>Cancel</button>
            <button type="submit" name="action" value="save" class="btn btn-primary" data-mq-save <?= $problems ? 'disabled' : '' ?>>Save to the paper</button>
            <?php if (!$paper): ?><span class="hint">It is saved as a draft. Students see it only after you publish it.</span><?php endif; ?>
        </div>
    </div>
</form>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script defer src="<?= e(asset_url('assets/js/mock-ai.js')) ?>" data-endpoint="<?= e(url('qbank/mock_ai.php')) ?>" data-csrf="<?= e(csrf_token()) ?>" id="mock-ai-js"></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
