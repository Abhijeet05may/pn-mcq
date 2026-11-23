<?php
/**
 * Report card terms, the list (and for an admin the form to add one)
 * (lib/ReportCard.php, migration 060), shared by admin/report_cards.php and
 * teacher/report_cards.php. The page has signed the person in and set:
 *   $listPage  its own path ('admin/report_cards.php')
 *   $termPage  one term's page ('admin/report_card.php')
 *   $area, $navKey for the header.
 */
$me = Auth::user();
$isTeacher = Auth::role() === ROLE_TEACHER;
$errors = [];
$batches = $isTeacher ? [] : Db::all('SELECT b.id, b.name FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
$blank = ['batch_id' => (int)($_GET['batch'] ?? 0), 'title' => '', 'starts_on' => date('Y-m-01', strtotime('-2 months')), 'ends_on' => date('Y-m-d'), 'note' => ''];
$form = $blank;

// The grades on every card are the site's (decision F61): an admin kept to no branch sets them.
$mayGrade = !$isTeacher && Branch::scope() === null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $mayGrade && ($_POST['action'] ?? '') === 'grades') {
    csrf_check();
    try {
        ReportCard::saveGrades((string)($_POST['grades'] ?? ''), (string)($_POST['grades_custom'] ?? ''));
        flash(($_POST['grades'] ?? '') === '' ? 'Grades are off: cards show shares only.' : 'Grades saved. Every card shows them now, published ones too.');
        redirect($listPage . '#grades');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isTeacher) {
    csrf_check();
    $form = array_merge($blank, array_intersect_key($_POST, $blank));
    try {
        $id = ReportCard::create($me, $form);
        flash('Term added. Teachers can write their remarks; publish when the cards are ready.');
        redirect($termPage . '?id=' . $id);
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}
$list = $isTeacher ? ReportCard::listForTeacher((int)$me['id']) : ReportCard::listForAdmin((int)($_GET['batch'] ?? 0));

$pageTitle = 'Report cards';
require __DIR__ . '/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if (!$isTeacher): ?>
    <div class="panel" id="add">
        <div class="panel-head">Add a term for a batch</div>
        <div class="panel-body">
            <?php if (!$batches): ?>
                <span class="cell-sub">There is no active batch yet.</span>
            <?php else: ?>
                <form method="post" action="<?= e(basename($listPage)) ?>">
                    <?= csrf_field() ?>
                    <div class="field-row">
                        <div class="form-group">
                            <label class="form-label" for="rc-batch">Batch</label>
                            <select id="rc-batch" name="batch_id" class="form-control" required>
                                <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group grow-2">
                            <label class="form-label" for="rc-title">Name</label>
                            <input type="text" id="rc-title" name="title" class="form-control" maxlength="120" required placeholder="Term 1, 2026-27" value="<?= e((string)$form['title']) ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="rc-from">First day</label>
                            <input type="date" id="rc-from" name="starts_on" class="form-control" required value="<?= e((string)$form['starts_on']) ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="rc-to">Last day</label>
                            <input type="date" id="rc-to" name="ends_on" class="form-control" required value="<?= e((string)$form['ends_on']) ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="rc-note">A note on every card <span class="cell-sub">optional</span></label>
                        <input type="text" id="rc-note" name="note" class="form-control" maxlength="1000" placeholder="Parent-teacher meeting on Saturday 10 am." value="<?= e((string)$form['note']) ?>">
                    </div>
                    <button type="submit" class="btn btn-primary">Add the term</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($mayGrade): $gradeKind = (string)get_setting('report_grades'); $bands = ReportCard::gradeBands(); ?>
    <details class="panel" id="grades"<?= $errors && ($_POST['action'] ?? '') === 'grades' ? ' open' : '' ?>>
        <summary class="panel-head" style="cursor: pointer;">Grades on the cards: <?= $bands ? e(ReportCard::bandsWords($bands)) : 'off' ?></summary>
        <div class="panel-body">
            <form method="post" action="<?= e(basename($listPage)) ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="grades">
                <label class="check-inline"><input type="radio" name="grades" value=""<?= $gradeKind === '' ? ' checked' : '' ?>> Off: shares only</label><br>
                <?php foreach (ReportCard::GRADE_PRESETS as $k => $pr): ?>
                    <label class="check-inline"><input type="radio" name="grades" value="<?= e($k) ?>"<?= $gradeKind === $k ? ' checked' : '' ?>> <?= e($pr['label']) ?> <span class="cell-sub"><?= e(ReportCard::bandsWords($pr['bands'])) ?></span></label><br>
                <?php endforeach; ?>
                <label class="check-inline"><input type="radio" name="grades" value="custom"<?= $gradeKind === 'custom' ? ' checked' : '' ?>> Our own</label>
                <div class="form-group" style="margin-top: var(--space-2);">
                    <label class="form-label" for="rc-grades">Each grade and its lowest share, highest first</label>
                    <input type="text" id="rc-grades" name="grades_custom" class="form-control" maxlength="300" placeholder="A+ 95, A 85, B 70, C 50, D 0" value="<?= e((string)($_POST['grades_custom'] ?? get_setting('report_grades_custom') ?? '')) ?>">
                </div>
                <button type="submit" class="btn btn-primary">Save the grades</button>
                <span class="hint">One scale for every batch. A grade is worked out from the share each time a card is shown, never stored.</span>
            </form>
        </div>
    </details>
<?php endif; ?>

<div class="panel">
    <div class="panel-head"><?= $isTeacher ? 'Terms of your batches' : 'Terms' ?></div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub"><?= $isTeacher ? 'None yet. The admin adds a term for a batch; you then write your remarks on its cards.' : 'None yet.' ?></span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Term</th><th>Batch</th><th>Days</th><th>Remarks</th><th>Cards</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($list as $t): ?>
                    <tr>
                        <td class="cell-main"><a href="<?= e(url($termPage . '?id=' . (int)$t['id'])) ?>"><?= e((string)$t['title']) ?></a></td>
                        <td><?= e((string)$t['batch_name']) ?></td>
                        <td><?= e(date('j M Y', (int)strtotime((string)$t['starts_on']))) ?> to <?= e(date('j M Y', (int)strtotime((string)$t['ends_on']))) ?></td>
                        <td><?= (int)$t['remarks'] ?> / <?= (int)$t['students'] ?></td>
                        <td><?= $t['published_at'] !== null ? '<span class="pill pill-ok">Published</span>' : '<span class="pill pill-warn">Not published</span>' ?></td>
                        <td class="actions"><a class="btn btn-sm btn-primary" href="<?= e(url($termPage . '?id=' . (int)$t['id'])) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/footer.php'; ?>
