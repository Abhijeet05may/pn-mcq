<?php
/**
 * Checking questions, one at a time (migration 062, maker-checker): the
 * whole question with its key and solution, and Verified, Send back (with
 * a note for whoever wrote it) or Skip. A question the person changed last
 * is never offered to them. Question::verify() and sendBack() decide.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);

$me = Auth::user();
$ready = Question::verifyReady();
$chapterId = (int)($_REQUEST['chapter_id'] ?? 0);
$self = 'qbank/verify.php' . ($chapterId ? '?chapter_id=' . $chapterId : '');
$errors = [];
$_SESSION['verify_skip'] = array_slice(array_map('intval', (array)($_SESSION['verify_skip'] ?? [])), -500);

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'verify') {
            Question::verify($me, $id);
            flash('Verified. Next question.');
            redirect($self);
        }
        if ($action === 'back') {
            Question::sendBack($me, $id, (string)($_POST['note'] ?? ''));
            flash('Sent back with your note. Whoever writes questions sees it in the list and the editor.');
            redirect($self);
        }
        if ($action === 'skip') {
            $_SESSION['verify_skip'][] = $id;
            redirect($self);
        }
        if ($action === 'reset') {
            $_SESSION['verify_skip'] = [];
            redirect($self);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$q = null;
$counts = ['waiting' => 0, 'back' => 0, 'verified' => 0];
$mine = 0;
if ($ready) {
    $where = Question::bankSql('q') . ' AND q.verified_at IS NULL AND q.verify_note IS NULL' . ($chapterId ? ' AND q.chapter_id = ' . $chapterId : '');
    $skip = $_SESSION['verify_skip'] ? ' AND q.id NOT IN (' . implode(',', $_SESSION['verify_skip']) . ')' : '';
    $q = Db::one("SELECT q.*, c.name AS chapter_name, p.content AS passage_content, eb.display_name AS editor_name
                    FROM questions q LEFT JOIN chapters c ON c.id = q.chapter_id LEFT JOIN passages p ON p.id = q.passage_id
                    LEFT JOIN admin_users eb ON eb.id = q.edited_by
                   WHERE $where$skip AND (q.edited_by IS NULL OR q.edited_by <> ?) ORDER BY q.id LIMIT 1", [(int)$me['id']]) ?: null;
    $counts = Question::verifyCounts($chapterId);
    $mine = (int)Db::value("SELECT COUNT(*) FROM questions q WHERE $where AND q.edited_by = ?", [(int)$me['id']]);
}
$chapters = Db::all('SELECT id, name, category FROM chapters ORDER BY category, sort_order, name');

$pageTitle = 'Check questions';
$area      = AREA_QBANK;
$navKey    = 'verify';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if (!$ready): ?>
    <div class="notice notice-error">Run the database update first (migration 062).</div>
<?php else: ?>
    <div class="panel">
        <div class="panel-body" style="display: flex; gap: 16px; flex-wrap: wrap; align-items: end; justify-content: space-between;">
            <form method="get" action="verify.php" style="min-width: 260px; flex: 1;">
                <label class="form-label" for="v-ch">Chapter</label>
                <select id="v-ch" name="chapter_id" class="form-control" onchange="this.form.submit()">
                    <option value="0">Every chapter</option>
                    <?php $cat = null; foreach ($chapters as $c):
                        if ($c['category'] !== $cat): ?><?= $cat !== null ? '</optgroup>' : '' ?><optgroup label="<?= e((string)($c['category'] ?: 'Other')) ?>"><?php $cat = $c['category']; endif; ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $chapterId === (int)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?></option>
                    <?php endforeach; ?><?= $cat !== null ? '</optgroup>' : '' ?>
                </select>
                <noscript><button type="submit" class="btn btn-sm">Show</button></noscript>
            </form>
            <div style="display: flex; gap: 20px; flex-wrap: wrap;">
                <a href="<?= e(url('qbank/questions.php?verified=no' . ($chapterId ? '&chapter_id=' . $chapterId : ''))) ?>"><b><?= $counts['waiting'] ?></b> <span class="cell-sub">to check</span></a>
                <a href="<?= e(url('qbank/questions.php?verified=back' . ($chapterId ? '&chapter_id=' . $chapterId : ''))) ?>"><b><?= $counts['back'] ?></b> <span class="cell-sub">sent back</span></a>
                <a href="<?= e(url('qbank/questions.php?verified=yes' . ($chapterId ? '&chapter_id=' . $chapterId : ''))) ?>"><b><?= $counts['verified'] ?></b> <span class="cell-sub">verified</span></a>
            </div>
        </div>
        <?php if ($mine > 0): ?><div class="panel-body cell-sub" style="padding-top: 0;"><?= $mine ?> of those to check you changed last; someone else checks them.</div><?php endif; ?>
    </div>

    <?php if (!$q): ?>
        <div class="panel"><div class="panel-body">
            <span class="cell-sub">Nothing left for you to check<?= $chapterId ? ' in this chapter' : '' ?>.</span>
            <?php if ($_SESSION['verify_skip']): ?>
                <form method="post" action="verify.php<?= $chapterId ? '?chapter_id=' . $chapterId : '' ?>" class="inline-form">
                    <?= csrf_field() ?><input type="hidden" name="action" value="reset">
                    <button type="submit" class="btn btn-sm">Show the ones you skipped</button>
                </form>
            <?php endif; ?>
        </div></div>
    <?php else: ?>
        <div class="panel">
            <div class="panel-head" style="display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap;">
                <span>Question #<?= (int)$q['id'] ?> · <?= e((string)$q['chapter_name']) ?> · <?= e((string)$q['question_type']) ?> · <?= e((string)$q['difficulty']) ?></span>
                <span class="cell-sub"><?= $q['editor_name'] ? 'Last changed by ' . e((string)$q['editor_name']) : 'Written before checking began' ?> · <a href="<?= e(url('qbank/question_edit.php?id=' . (int)$q['id'])) ?>">Edit</a></span>
            </div>
            <div class="panel-body vq tex">
                <?php if (!empty($q['passage_content'])): ?><div class="vq-passage"><?= rich((string)$q['passage_content'], true) ?></div><?php endif; ?>
                <div class="vq-text"><?= rich((string)$q['question'], true) ?></div>
                <?php if (!empty($q['image'])): ?><div class="vq-fig"><img src="<?= e(image_url((string)$q['image'])) ?>" alt="Figure"></div><?php endif; ?>
                <?php if ($q['question_type'] === 'numerical'): ?>
                    <p class="vq-ans">Answer: <b><?= e((string)(float)$q['numerical_answer']) ?></b><?= (float)$q['numerical_tolerance'] > 0 ? ' ± ' . e((string)(float)$q['numerical_tolerance']) : '' ?></p>
                <?php else:
                    $right = parse_options((string)$q['correct_options']); ?>
                    <ul class="vq-opts">
                        <?php for ($i = 1; $i <= MAX_OPTIONS; $i++):
                            $text = (string)($q['option' . $i] ?? '');
                            $pic = (string)($q['option' . $i . '_image'] ?? '');
                            if ($text === '' && $pic === '' && !((int)$q['options_in_figure'] && $i <= 4)) continue; ?>
                            <li class="<?= in_array($i, $right, true) ? 'is-right' : '' ?>"><b>(<?= e(option_letter($i)) ?>)</b> <?= rich($text, true) ?>
                                <?php if ($pic !== '' && !(int)$q['options_in_figure']): ?><img src="<?= e(image_url($pic)) ?>" alt="Option <?= e(option_letter($i)) ?>"><?php endif; ?>
                                <?php if (in_array($i, $right, true)): ?><span class="pill pill-ok">key</span><?php endif; ?></li>
                        <?php endfor; ?>
                    </ul>
                    <?php if (!$right): ?><p class="notice notice-error">This question has no answer key.</p><?php endif; ?>
                <?php endif; ?>
                <div class="vq-sol">
                    <div class="cell-sub">Solution</div>
                    <?php if (trim((string)$q['solution']) !== '' || !empty($q['solution_image'])): ?>
                        <?= rich((string)$q['solution'], true) ?>
                        <?php if (!empty($q['solution_image'])): ?><div class="vq-fig"><img src="<?= e(image_url((string)$q['solution_image'])) ?>" alt="Solution figure"></div><?php endif; ?>
                    <?php else: ?><span class="cell-sub">No worked solution.</span><?php endif; ?>
                </div>
            </div>
            <div class="panel-body" style="display: flex; gap: 12px; flex-wrap: wrap; align-items: flex-start; border-top: 1px solid var(--border);">
                <form method="post" action="verify.php<?= $chapterId ? '?chapter_id=' . $chapterId : '' ?>" class="inline-form">
                    <?= csrf_field() ?><input type="hidden" name="action" value="verify"><input type="hidden" name="id" value="<?= (int)$q['id'] ?>">
                    <button type="submit" class="btn btn-primary">Verified: text, key and solution are right</button>
                </form>
                <form method="post" action="verify.php<?= $chapterId ? '?chapter_id=' . $chapterId : '' ?>" style="display: flex; gap: 8px; flex: 1; min-width: 280px;">
                    <?= csrf_field() ?><input type="hidden" name="action" value="back"><input type="hidden" name="id" value="<?= (int)$q['id'] ?>">
                    <input type="text" name="note" class="form-control" maxlength="500" required placeholder="What is wrong: the key should be (c), option 2 has a typo…" aria-label="What is wrong">
                    <button type="submit" class="btn">Send back</button>
                </form>
                <form method="post" action="verify.php<?= $chapterId ? '?chapter_id=' . $chapterId : '' ?>" class="inline-form">
                    <?= csrf_field() ?><input type="hidden" name="action" value="skip"><input type="hidden" name="id" value="<?= (int)$q['id'] ?>">
                    <button type="submit" class="btn">Skip</button>
                </form>
            </div>
        </div>
    <?php endif; ?>
<?php endif; ?>

<style>
    .vq-passage { padding: 10px 12px; border-left: 3px solid var(--border-strong); margin-bottom: 10px; background: var(--surface-sunken); }
    .vq-text { margin-bottom: 8px; }
    .vq-fig { background: var(--figure-paper); display: inline-block; padding: 6px; border-radius: var(--radius); margin: 4px 0; }
    .vq-fig img, .vq-opts img { max-width: 100%; max-height: 280px; }
    .vq-opts { list-style: none; margin: 8px 0; padding: 0; display: grid; gap: 4px; }
    .vq-opts li { padding: 4px 8px; border-radius: var(--radius); display: flex; gap: 6px; align-items: baseline; flex-wrap: wrap; }
    .vq-opts li.is-right { background: var(--state-success-soft); }
    .vq-sol { margin-top: 12px; padding-top: 10px; border-top: 1px dashed var(--border); }
</style>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script>
    document.querySelectorAll('.tex').forEach(function (el) {
        if (window.renderMathInElement) renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}, {left: '\\[', right: '\\]', display: true}], throwOnError: false });
    });
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
