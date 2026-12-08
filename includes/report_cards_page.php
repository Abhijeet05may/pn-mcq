<?php
/**
 * Report card terms, the list (and for an admin the form to add one)
 * (lib/ReportCard.php, migration 060), shared by admin/report_cards.php and
 * teacher/report_cards.php. The page has signed the person in and set:
 *   $listPage  its own path ('admin/report_cards.php')
 *   $termPage  one term's page ('admin/report_card.php')
 *   $area, $navKey for the header.
 *
 * The term and grades forms are windows (1.94.0, includes/popup.php), open
 * again with the reason when their save came back refused.
 */
require_once __DIR__ . '/popup.php';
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

$gradesOpen = $errors && ($_POST['action'] ?? '') === 'grades';
$formOpen = $errors && !$gradesOpen && $_SERVER['REQUEST_METHOD'] === 'POST';
$pageTitle = 'Report cards';
require __DIR__ . '/header.php';
?>
<?= pp_assets() ?>

<?php if (!$isTeacher && $batches): ?>
    <?= pp_open('term', 'Add a term for a batch', 'Its cards are worked out from the batch\'s tests, attendance and homework in these days.', $formOpen, 'wide') ?>
                <form method="post" action="<?= e(basename($listPage)) ?>">
                    <?= csrf_field() ?>
                  <div class="pp-body">
                    <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
                    <div class="pp-grid">
                        <div class="form-group">
                            <label class="form-label" for="rc-batch">Batch</label>
                            <select id="rc-batch" name="batch_id" class="form-control" required>
                                <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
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
                  </div>
                  <div class="pp-foot"><a class="btn pp-close" href="<?= e(basename($listPage)) ?>">Cancel</a><button type="submit" class="btn btn-primary">Add the term</button></div>
                </form>
    <?= pp_close() ?>
<?php endif; ?>

<?php if ($mayGrade): $gradeKind = (string)get_setting('report_grades'); $bands = ReportCard::gradeBands(); ?>
    <?= pp_open('grades', 'Grades on the cards', 'One scale for every batch. A grade is worked out from the share each time a card is shown, never stored.', $gradesOpen, 'wide') ?>
            <form method="post" action="<?= e(basename($listPage)) ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="grades">
              <div class="pp-body">
                <?php if ($gradesOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
                <div>
                <label class="check-inline"><input type="radio" name="grades" value=""<?= $gradeKind === '' ? ' checked' : '' ?>> Off: shares only</label><br>
                <?php foreach (ReportCard::GRADE_PRESETS as $k => $pr): ?>
                    <label class="check-inline"><input type="radio" name="grades" value="<?= e($k) ?>"<?= $gradeKind === $k ? ' checked' : '' ?>> <?= e($pr['label']) ?> <span class="cell-sub"><?= e(ReportCard::bandsWords($pr['bands'])) ?></span></label><br>
                <?php endforeach; ?>
                <label class="check-inline"><input type="radio" name="grades" value="custom"<?= $gradeKind === 'custom' ? ' checked' : '' ?>> Our own</label>
                </div>
                <div class="form-group">
                    <label class="form-label" for="rc-grades">Each grade and its lowest share, highest first</label>
                    <input type="text" id="rc-grades" name="grades_custom" class="form-control" maxlength="300" placeholder="A+ 95, A 85, B 70, C 50, D 0" value="<?= e((string)($_POST['grades_custom'] ?? get_setting('report_grades_custom') ?? '')) ?>">
                </div>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="<?= e(basename($listPage)) ?>">Cancel</a><button type="submit" class="btn btn-primary">Save the grades</button></div>
            </form>
    <?= pp_close() ?>
<?php endif; ?>

<div class="panel">
    <div class="panel-head panel-head-split"><span><?= $isTeacher ? 'Terms of your batches' : 'Terms' ?></span>
        <?php if (!$isTeacher): ?><span style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
            <?php if ($mayGrade): ?><a class="btn btn-sm" href="<?= e(basename($listPage)) ?>?open=grades#pp-grades" data-pp="pp-grades">Grades: <?= $bands ? e(ReportCard::bandsWords($bands)) : 'off' ?></a><?php endif; ?>
            <?php if ($batches): ?><a class="btn btn-sm btn-primary" href="<?= e(basename($listPage)) ?>?open=term#pp-term" data-pp="pp-term">+ Add a term</a><?php else: ?><span class="cell-sub">There is no active batch yet.</span><?php endif; ?>
        </span><?php endif; ?>
    </div>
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
