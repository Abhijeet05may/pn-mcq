<?php
/**
 * A teacher's own questions (lib/TeacherTest.php, decision F25): their pool
 * for class tests, never the bank.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('class_tests');

$tid = (int)Auth::user()['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if (($_POST['action'] ?? '') === 'delete') {
            TeacherTest::poolDelete($tid, (int)($_POST['id'] ?? 0));
            flash('Question deleted. Tests already sent keep their own copy.');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect('teacher/questions.php?' . http_build_query(array_intersect_key($_GET, ['chapter' => 1, 'type' => 1, 'q' => 1])));
}

$chapter = (int)($_GET['chapter'] ?? 0);
$type = (string)($_GET['type'] ?? '');
$search = trim((string)($_GET['q'] ?? ''));
$chapters = TeacherTest::chapters($tid);
$list = TeacherTest::pool($tid, $chapter, $type, $search);

$pageTitle = 'My questions';
$area      = AREA_TEACHER;
$navKey    = 'teacher-questions';
$pageActions = '<a class="btn btn-primary" href="' . e(url('teacher/question_edit.php')) . '">Write a question</a>';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="renderMathInElement(document.getElementById('pool'), { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false });"></script>

<div class="panel">
    <div class="panel-body">
        <form method="get" action="questions.php" class="field-row" style="align-items: flex-end;">
            <div class="form-group grow-2">
                <label class="form-label" for="f-ch">Chapter</label>
                <select id="f-ch" name="chapter" class="form-control">
                    <option value="0">Every chapter</option>
                    <?php foreach ($chapters as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $chapter === (int)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?> — <?= e((string)$c['category']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label" for="f-type">Kind</label>
                <select id="f-type" name="type" class="form-control">
                    <option value="">Every kind</option>
                    <?php foreach (TeacherTest::TYPES as $k => $label): ?><option value="<?= e($k) ?>" <?= $type === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="form-group grow-2">
                <label class="form-label" for="f-q">Words</label>
                <input type="search" id="f-q" name="q" class="form-control" value="<?= e($search) ?>" maxlength="100">
            </div>
            <div class="form-group"><button type="submit" class="btn">Show</button></div>
        </form>
    </div>
</div>

<div class="panel" id="pool">
    <div class="panel-head"><?= count($list) ?> question<?= count($list) === 1 ? '' : 's' ?></div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub"><?= $chapter || $type !== '' || $search !== '' ? 'None match.' : 'You have not written any yet. Questions you write here are for your class tests only.' ?></span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Question</th><th>Chapter</th><th>Kind</th><th>Used</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($list as $q): ?>
                    <tr>
                        <td class="cell-main" style="max-width: 520px;">
                            <div><?= e(mb_strimwidth(RichText::plain((string)$q['question']), 0, 220, '…')) ?></div>
                            <span class="cell-sub"><?= e(TeacherTest::LEVELS[$q['difficulty']] ?? '') ?> · <?= e($q['question_type'] === 'subjective' ? TeacherTest::num((float)$q['marks']) . ' marks, checked by hand' : 'answer ' . ($q['question_type'] === 'numerical' ? TeacherTest::num((float)$q['numerical_answer']) : implode(', ', array_map(static fn(int $n): string => '(' . option_letter($n) . ')', parse_options((string)$q['correct_options']))))) ?><?= $q['image'] ? ' · figure' : '' ?></span>
                        </td>
                        <td><?= e((string)$q['chapter_name']) ?></td>
                        <td><?= e(TeacherTest::TYPES[$q['question_type']] ?? '') ?></td>
                        <td><?= (int)$q['used'] ?: '<span class="cell-sub">0</span>' ?></td>
                        <td class="actions">
                            <a class="btn btn-sm" href="<?= e(url('teacher/question_edit.php?id=' . (int)$q['id'])) ?>">Change</a>
                            <form method="post" action="questions.php" class="inline-form" onsubmit="return confirm('Delete this question? Tests already sent keep their own copy.');">
                                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$q['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
