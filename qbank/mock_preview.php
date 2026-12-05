<?php
/**
 * A mock test file read and waiting (lib/MockPaper.php): every question as
 * it will be on the paper, the file's topics matched to chapters, and Save.
 * What waits is in the session (rule 9); the form sends only the chapter
 * chosen for each topic.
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
$topicKeys = array_keys($import['topics']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'cancel') {
        MockPaper::discard($import);
        unset($_SESSION['mock_import']);
        flash('The file was not saved.');
        redirect($back);
    }
    // The form names topics by their place in the list, never by their text.
    $map = [];
    foreach ($topicKeys as $i => $key) {
        $v = (string)($_POST['chapter'][$i] ?? '');
        $map[$key] = $v === 'new' ? 0 : ((int)$v > 0 ? (int)$v : -1);
    }
    try {
        $id = MockPaper::save(Auth::user(), $import, $map, $mockId ? null : $wait['details'], $mockId ? null : $wait['marks'], $mockId);
        unset($_SESSION['mock_import']);
        flash(count($import['questions']) . ' questions saved to the paper. ' . ($paper && (int)$paper['is_active'] ? 'Students see them now.' : 'It is a draft: check it, then publish it.'), 'success');
        redirect('qbank/mock_paper.php?id=' . $id);
    } catch (InvalidArgumentException | RuntimeException $e) {
        $_SESSION['mock_map'] = $_POST['chapter'] ?? [];
        flash(error_text($e), 'error');
        redirect('qbank/mock_preview.php');
    }
}

$chapters = MockPaper::chapters((string)$import['course'], (int)$import['subject_id']);
$subject = (string)(Db::value('SELECT name FROM subjects WHERE id = ?', [(int)$import['subject_id']]) ?: '');
$kept = (array)($_SESSION['mock_map'] ?? []);
unset($_SESSION['mock_map']);
$problems = array_sum(array_map(static fn($q) => count($q['problems'] ?? []) > 0 ? 1 : 0, $import['questions']));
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

<?php if ($problems): ?>
    <div class="panel"><div class="panel-body mq-problem" style="margin: 0;">
        <?= $problems ?> question<?= $problems === 1 ? ' has a problem' : 's have problems' ?> (marked in red below). The paper keeps the file's order and numbering, so nothing is saved until the file is put right and read again.
    </div></div>
<?php endif; ?>

<form method="post" action="mock_preview.php">
    <?= csrf_field() ?>
    <div class="panel">
        <div class="panel-head">Topics and chapters</div>
        <div class="panel-body">
            <p class="hint" style="margin-top: 0;">Each question's Topic is matched to a chapter of <?= e($subject) ?>, so results can say which chapters went well. The questions stay on this paper only; the chapter just names them. A green match is exact; check an amber one; a red one needs a choice. "New chapter" makes one, hidden from practice.</p>
            <div class="table-wrap"><table class="table mp-topics">
                <thead><tr><th>Topic in the file</th><th class="num">Questions</th><th>Chapter</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($topicKeys as $i => $key):
                    $t = $import['topics'][$key];
                    $pick = (string)($kept[$i] ?? ($t['id'] > 0 ? (string)$t['id'] : '')); ?>
                    <tr>
                        <td><?= $t['name'] !== '' ? e($t['name']) : '<em class="cell-sub">No topic given</em>' ?></td>
                        <td class="num"><?= (int)$t['count'] ?></td>
                        <td>
                            <select name="chapter[<?= $i ?>]" class="form-control" required aria-label="Chapter for <?= e($t['name'] !== '' ? $t['name'] : 'questions with no topic') ?>">
                                <option value="">Choose a chapter</option>
                                <?php if ($t['name'] !== ''): ?><option value="new" <?= $pick === 'new' ? 'selected' : '' ?>>New chapter: <?= e($t['name']) ?></option><?php endif; ?>
                                <?php foreach ($chapters as $c): ?>
                                    <option value="<?= (int)$c['id'] ?>" <?= $pick === (string)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?><?= $c['category'] !== $import['course'] ? ' (' . e((string)$c['category']) . ')' : '' ?><?= !(int)$c['is_visible'] ? ' (hidden)' : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td><span class="mp-how <?= e($t['how']) ?>"><?= $t['how'] === 'exact' ? 'Exact' : ($t['how'] === 'suggested' ? 'Check this' : 'Choose') ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
    </div>

    <?php if (!empty($import['notes'])): ?>
        <div class="panel"><div class="panel-body">
            <?php foreach ($import['notes'] as $n): ?><p class="mq-note"><?= e((string)$n) ?></p><?php endforeach; ?>
        </div></div>
    <?php endif; ?>

    <div class="panel">
        <div class="panel-head panel-head-split"><span>The questions, as they will be on the paper</span>
            <span class="mp-actions">
                <button type="submit" name="action" value="cancel" class="btn btn-sm" formnovalidate>Cancel</button>
                <button type="submit" name="action" value="save" class="btn btn-primary btn-sm" <?= $problems ? 'disabled' : '' ?>>Save to the paper</button>
            </span>
        </div>
        <div class="panel-body mq-list">
            <?php foreach ($import['questions'] as $i => $q):
                $notes = array_merge((array)($q['issues'] ?? []), (array)($q['notes'] ?? []));
                $notes = array_values(array_filter($notes, static fn($n) => !in_array($n, $q['problems'] ?? [], true)));
                mock_q_card($q, $i + 1, ['problems' => $q['problems'] ?? [], 'notes' => $notes,
                    'chapter' => $q['topic_name'] ?? '']);
            endforeach; ?>
        </div>
        <div class="panel-body mp-actions" style="border-top: 1px solid var(--border);">
            <button type="submit" name="action" value="cancel" class="btn" formnovalidate>Cancel</button>
            <button type="submit" name="action" value="save" class="btn btn-primary" <?= $problems ? 'disabled' : '' ?>>Save to the paper</button>
            <?php if (!$paper): ?><span class="hint">It is saved as a draft. Students see it only after you publish it.</span><?php endif; ?>
        </div>
    </div>
</form>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
window.addEventListener('load', function () {
    if (!window.renderMathInElement) { return; }
    document.querySelectorAll('.mq-text, .mq-opt').forEach(function (el) {
        renderMathInElement(el, { delimiters: [{ left: '$$', right: '$$', display: true }, { left: '\\[', right: '\\]', display: true },
            { left: '$', right: '$', display: false }, { left: '\\(', right: '\\)', display: false }], throwOnError: false });
    });
});
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
