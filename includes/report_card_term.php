<?php
/**
 * One report card term (lib/ReportCard.php, migration 060), shared by
 * admin/report_card.php and teacher/report_card.php: every student's term at
 * a glance, the remarks to write, and for an admin publishing and the term's
 * details. The page has signed the person in and set:
 *   $listPage, $termPage, $printPage, $area, $navKey.
 * Names and roll numbers only, never a phone or email (decision F8).
 */
$me = Auth::user();
$id = (int)($_GET['id'] ?? 0);
$term = ReportCard::forStaff($me, $id);
if (!$term) {
    flash('That term is not one you can open.', 'error');
    redirect($listPage);
}
$manage = ReportCard::mayManage($me, $term);
$self = $termPage . '?id=' . $id;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'remarks') {
            $n = 0;
            foreach ((array)($_POST['remark'] ?? []) as $sid => $body) {
                ReportCard::saveRemark($me, $term, (int)$sid, (string)$body);
                $n++;
            }
            flash('Remarks saved.' . ($term['published_at'] !== null ? ' Students and parents see them now.' : ''));
            redirect($self . '#cards');
        }
        if ($manage && $action === 'publish') {
            $n = ReportCard::publish($me, $id);
            flash('Published: ' . $n . ' student' . ($n === 1 ? '' : 's') . ' and their parents can open their report card.');
            redirect($self);
        }
        if ($manage && $action === 'details') {
            ReportCard::update($me, $id, $_POST);
            flash('Term changed.');
            redirect($self);
        }
        if ($manage && $action === 'delete') {
            ReportCard::delete($me, $id);
            flash('Term deleted, with its remarks.');
            redirect($listPage);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
    $term = ReportCard::find($id) ?? $term;
}
$cards = ReportCard::cards($term);
$tests = $cards ? count(reset($cards)['tests']) : 0;

$pageTitle = (string)$term['title'] . ' · ' . (string)$term['batch_name'];
require __DIR__ . '/header.php';
?>
<p><a href="<?= e(url($listPage)) ?>">← Report cards</a></p>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-head" style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;">
        <span><?= e((string)$term['title']) ?> · <?= e((string)$term['batch_name']) ?></span>
        <?= $term['published_at'] !== null ? '<span class="pill pill-ok">Published</span>' : '<span class="pill pill-warn">Not published</span>' ?>
    </div>
    <div class="panel-body">
        <p class="cell-sub" style="margin-top: 0;">
            <?= e(date('j M Y', (int)strtotime((string)$term['starts_on']))) ?> to <?= e(date('j M Y', (int)strtotime((string)$term['ends_on']))) ?>
            · <?= $tests ?> test<?= $tests === 1 ? '' : 's' ?> with published results in these days
            <?= $term['published_at'] !== null ? ' · published ' . e(fmt_datetime((string)$term['published_at'])) . ' by ' . e((string)($term['published_by_name'] ?? 'staff')) : '' ?>
        </p>
        <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
            <?php if ($cards): ?><a class="btn" href="<?= e(url($printPage . '?id=' . $id)) ?>" target="_blank" rel="noopener">Print every card</a><?php endif; ?>
            <?php if ($manage && $term['published_at'] === null): ?>
                <form method="post" action="<?= e(basename($termPage)) ?>?id=<?= $id ?>" class="inline-form" onsubmit="return confirm('Publish these report cards? Each student and their parents can then open their own card.');">
                    <?= csrf_field() ?><input type="hidden" name="action" value="publish">
                    <button type="submit" class="btn btn-primary" <?= $cards ? '' : 'disabled' ?>>Publish the cards</button>
                </form>
                <span class="cell-sub">Students and parents see nothing until then.</span>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="panel" id="cards">
    <div class="panel-head">Students</div>
    <?php if (!$cards): ?>
        <div class="panel-body"><span class="cell-sub">The batch has no students.</span></div>
    <?php else: ?>
        <form method="post" action="<?= e(basename($termPage)) ?>?id=<?= $id ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="remarks">
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Student</th><th class="num">Marks</th><th class="num">Rank</th><th class="num">Attendance</th><th class="num">Homework</th><th>Remark <span class="cell-sub">on the card</span></th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($cards as $sid => $c): ?>
                        <tr>
                            <td class="cell-main"><?= e((string)$c['student']['name']) ?><span class="cell-sub" style="display: block;"><?= e((string)$c['student']['roll_no']) ?></span></td>
                            <td class="num"><?= $c['overall']['pct'] !== null ? e(ReportCard::num($c['overall']['pct'])) . '%' : '—' ?><span class="cell-sub" style="display: block;"><?= $c['overall']['out_of'] > 0 ? e(ReportCard::num($c['overall']['marks'])) . ' / ' . e(ReportCard::num($c['overall']['out_of'])) : 'no marks' ?></span></td>
                            <td class="num"><?= $c['rank'] !== null ? (int)$c['rank'] . ' of ' . (int)$c['ranked'] : '—' ?></td>
                            <td class="num"><?= $c['attendance']['pct'] !== null ? (int)$c['attendance']['pct'] . '%' : '—' ?></td>
                            <td class="num"><?= (int)$c['homework']['handed'] ?> / <?= (int)$c['homework']['set'] ?></td>
                            <td style="min-width: 260px;"><textarea name="remark[<?= (int)$sid ?>]" class="form-control" rows="2" maxlength="1000" aria-label="Remark for <?= e((string)$c['student']['name']) ?>"><?= e((string)$c['remark']) ?></textarea>
                                <?php if ($c['remark_by']): ?><span class="cell-sub">by <?= e((string)$c['remark_by']) ?></span><?php endif; ?></td>
                            <td class="actions"><a class="btn btn-sm" href="<?= e(url($printPage . '?id=' . $id . '&student=' . (int)$sid)) ?>" target="_blank" rel="noopener">Card</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="panel-body" style="padding-top: 0;">
                <button type="submit" class="btn btn-primary">Save remarks</button>
                <span class="cell-sub">An emptied box removes that remark. Marks, attendance and homework come from the app itself: correct them where they were entered.</span>
            </div>
        </form>
    <?php endif; ?>
</div>

<?php if ($manage && $term['published_at'] === null): ?>
    <div class="panel">
        <div class="panel-head">Change the term</div>
        <div class="panel-body">
            <form method="post" action="<?= e(basename($termPage)) ?>?id=<?= $id ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="details">
                <div class="field-row">
                    <div class="form-group grow-2"><label class="form-label" for="d-title">Name</label><input type="text" id="d-title" name="title" class="form-control" maxlength="120" required value="<?= e((string)$term['title']) ?>"></div>
                    <div class="form-group"><label class="form-label" for="d-from">First day</label><input type="date" id="d-from" name="starts_on" class="form-control" required value="<?= e((string)$term['starts_on']) ?>"></div>
                    <div class="form-group"><label class="form-label" for="d-to">Last day</label><input type="date" id="d-to" name="ends_on" class="form-control" required value="<?= e((string)$term['ends_on']) ?>"></div>
                </div>
                <div class="form-group"><label class="form-label" for="d-note">A note on every card</label><input type="text" id="d-note" name="note" class="form-control" maxlength="1000" value="<?= e((string)$term['note']) ?>"></div>
                <button type="submit" class="btn">Save changes</button>
            </form>
            <form method="post" action="<?= e(basename($termPage)) ?>?id=<?= $id ?>" style="margin-top: 12px;" onsubmit="return confirm('Delete this term and its remarks?');">
                <?= csrf_field() ?><input type="hidden" name="action" value="delete">
                <button type="submit" class="btn btn-danger">Delete the term</button>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/footer.php'; ?>
