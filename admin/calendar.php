<?php
/**
 * The institute calendar (lib/Calendar.php, migration 073): holidays, exams
 * and events for everyone, a branch, a course or a batch. On a holiday the
 * batches it is for have no classes: the timetable shows them as a holiday,
 * nobody marks them and no "today's classes" email goes out. Kept to the
 * admin's branches; each change is in Staff activity.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/calendar_view.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('calendar');

$me = Auth::user();
$errors = [];
$month = calendar_month();
$blank = ['kind' => 'holiday', 'title' => '', 'details' => '', 'starts_on' => '', 'ends_on' => '', 'branch_id' => 0, 'category' => '', 'batch_id' => 0];
$form = $blank;
$editId = (int)($_GET['edit'] ?? 0);

if (!Calendar::ready()) {
    $errors[] = 'Run migration 073 first (pn_db_update.php).';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            $editId = (int)($_POST['id'] ?? 0);
            $form = array_merge($blank, array_intersect_key($_POST, $blank));
            $id = Calendar::save($me, $editId, $_POST);
            $e = Calendar::find($id);
            flash(($editId ? 'Changed: ' : 'Added: ') . $e['title'] . ($e['kind'] === 'holiday' ? '. Classes on those days are off.' : '.'));
            redirect('admin/calendar.php?m=' . substr((string)$e['starts_on'], 0, 7));
        } elseif ($action === 'delete') {
            Calendar::delete($me, (int)($_POST['id'] ?? 0));
            flash('Taken off the calendar.');
            redirect('admin/calendar.php?m=' . $month);
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        $errors[] = error_text($e);
    }
}
if ($editId && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $e = Calendar::find($editId);
    if ($e && Calendar::mayEdit($e)) {
        $form = array_merge($blank, array_intersect_key($e, $blank));
    } else {
        $editId = 0;
    }
}

$events = Calendar::ready() ? Calendar::forAdmin($month . '-01', date('Y-m-t', strtotime($month . '-01'))) : [];
$batches = Db::all('SELECT b.id, b.name FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
$branches = Branch::on() ? Branch::options() : [];
$courses = Course::names(true);
$limited = Branch::scope() !== null;
// The form is a window (1.93.0): open while an entry is being changed, or a save came back refused.
$formOpen = ($errors && ($_POST['action'] ?? '') === 'save') || ($_SERVER['REQUEST_METHOD'] === 'GET' && $editId > 0);

$pageTitle = 'Calendar';
$area      = AREA_ADMIN;
$navKey    = 'calendar';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<?php if (Calendar::ready()): ?>
    <div class="ps-head"><span class="grow"></span><a class="btn btn-primary" href="<?= e(url('admin/calendar.php?m=' . $month . '&open=event')) ?>#pp-event"<?= $editId ? '' : ' data-pp="pp-event"' ?>>+ Add to the calendar</a></div>
    <?= pp_open('event', $editId ? 'Change this entry' : 'Add to the calendar', 'A holiday, exam or event, for everyone, a branch, a course or one batch.', $formOpen, 'wide') ?>
    <form method="post" action="calendar.php?m=<?= e($month) ?>">
        <div class="pp-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)$editId ?>">
            <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
            <div class="pp-grid">
                <div class="form-group"><label class="form-label" for="ca-kind">Kind</label>
                    <select id="ca-kind" name="kind" class="form-control">
                        <?php foreach (Calendar::KINDS as $k => $label): ?><option value="<?= e($k) ?>" <?= $form['kind'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                    </select></div>
                <div class="form-group grow-2"><label class="form-label" for="ca-title">Name</label>
                    <input type="text" id="ca-title" name="title" class="form-control" maxlength="<?= Calendar::TITLE_MAX ?>" required value="<?= e((string)$form['title']) ?>" placeholder="Diwali"></div>
                <div class="form-group"><label class="form-label" for="ca-from">First day</label>
                    <input type="date" id="ca-from" name="starts_on" class="form-control" required value="<?= e((string)$form['starts_on']) ?>"></div>
                <div class="form-group"><label class="form-label" for="ca-to">Last day</label>
                    <input type="date" id="ca-to" name="ends_on" class="form-control" value="<?= e((string)$form['ends_on']) ?>"></div>
            </div>
            <div class="pp-grid">
                <div class="form-group"><label class="form-label" for="ca-batch">For a batch</label>
                    <select id="ca-batch" name="batch_id" class="form-control">
                        <option value="0">— Not one batch —</option>
                        <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                    </select></div>
                <?php if ($courses): ?>
                    <div class="form-group"><label class="form-label" for="ca-course">or a course</label>
                        <select id="ca-course" name="category" class="form-control">
                            <option value="">Every course</option>
                            <?php foreach ($courses as $c): ?><option value="<?= e($c) ?>" <?= $form['category'] === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?>
                        </select></div>
                <?php endif; ?>
                <?php if ($branches): ?>
                    <div class="form-group"><label class="form-label" for="ca-branch">Branch</label>
                        <select id="ca-branch" name="branch_id" class="form-control">
                            <?php if (!$limited): ?><option value="0">Every branch</option><?php endif; ?>
                            <?php foreach ($branches as $bid => $bn): ?><option value="<?= (int)$bid ?>" <?= (int)$form['branch_id'] === (int)$bid ? 'selected' : '' ?>><?= e($bn) ?></option><?php endforeach; ?>
                        </select></div>
                <?php endif; ?>
            </div>
            <div class="form-group"><label class="form-label" for="ca-details">Details <span class="cell-sub">(optional)</span></label>
                <textarea id="ca-details" name="details" class="form-control" rows="2" maxlength="<?= Calendar::DETAILS_MAX ?>"><?= e((string)$form['details']) ?></textarea></div>
            <p class="cell-sub" style="margin: 0;">A batch chosen wins over a course and branch. On a holiday the batches it is for have no classes; a class already marked taught stays.</p>
        </div>
        <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('admin/calendar.php?m=' . $month)) ?>">Cancel</a><button type="submit" class="btn btn-primary"><?= $editId ? 'Save changes' : 'Add' ?></button></div>
    </form>
    <?= pp_close() ?>

    <div class="panel"><div class="panel-body">
        <?php calendar_view($events, $month, 'admin/calendar.php', static function (array $e) use ($month): string {
            if (!Calendar::mayEdit($e)) {
                return '';
            }
            return '<a class="btn btn-sm" href="' . e(url('admin/calendar.php?m=' . $month . '&edit=' . (int)$e['id'])) . '">Change</a> '
                . '<form method="post" action="calendar.php?m=' . e($month) . '" class="inline-form" onsubmit="return confirm(\'Take this off the calendar?\');">'
                . csrf_field() . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . (int)$e['id'] . '">'
                . '<button type="submit" class="btn btn-sm btn-danger">Delete</button></form>';
        }); ?>
    </div></div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
