<?php
/**
 * Every parent and guardian with an account (lib/Guardian.php, migration
 * 054), kept to the admin's branches by their children's. A parent is added
 * here (the window finds the student by roll number) or on the student's own
 * page, where one is also taken off. Both go through Guardian::link().
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('parents');
require_once __DIR__ . '/../includes/popup.php';

$errors = [];
$form = ['roll_no' => '', 'relation' => 'mother', 'name' => '', 'email' => '', 'phone' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add' && Guardian::ready()) {
    csrf_check();
    StaffAccess::guard('people.parents');
    foreach ($form as $k => $v) {
        $form[$k] = trim((string)($_POST[$k] ?? ''));
    }
    $roll = Student::normaliseRoll($form['roll_no']);
    // Found by roll number, then kept to this admin's branches by Guardian::link().
    $sid = $roll === '' ? 0 : (int)Db::value('SELECT id FROM students WHERE roll_no = ? AND deleted_at IS NULL', [$roll]);
    if ($sid === 0) {
        $errors[] = 'No student has the roll number ' . ($roll === '' ? '(empty)' : $roll) . '.';
    } else {
        try {
            Guardian::link(Auth::user(), $sid, $form);
            flash('Parent added. They are emailed how to sign in.');
            redirect('admin/parents.php');
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        }
    }
}
$formOpen = $errors !== [];

$q = trim((string)($_GET['q'] ?? ''));
$list = Guardian::ready() ? Guardian::all($q) : [];

$pageTitle = 'Parents';
$navKey    = 'parents';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (Guardian::ready() && StaffAccess::allows('people.parents')): ?>
<div class="ps-head">
    <span class="cell-sub">A parent signs in at the parent sign-in page with a code sent to their email, and sees only their own child.</span>
    <span class="grow"></span>
    <?= pp_button('parent', '+ Add a parent', 'btn btn-primary') ?>
</div>

<?= pp_open('parent', 'Add a parent', 'Find the student by roll number. A parent already here with that email is joined to this student too.', $formOpen) ?>
        <form method="post" action="parents.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add">
          <div class="pp-body">
            <?php foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; ?>
            <div class="pp-grid">
                <div class="form-group">
                    <label class="form-label" for="pa-roll">Student's roll number</label>
                    <input type="text" id="pa-roll" name="roll_no" class="form-control" maxlength="30" required value="<?= e($form['roll_no']) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="pa-rel">Relation</label>
                    <select id="pa-rel" name="relation" class="form-control"><?php foreach (Guardian::RELATIONS as $k => $label): ?><option value="<?= e($k) ?>"<?= $form['relation'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
                </div>
                <div class="form-group grow-2">
                    <label class="form-label" for="pa-name">Parent's name</label>
                    <input type="text" id="pa-name" name="name" class="form-control" maxlength="80" required value="<?= e($form['name']) ?>">
                </div>
                <div class="form-group grow-2">
                    <label class="form-label" for="pa-email">Email</label>
                    <input type="email" id="pa-email" name="email" class="form-control" maxlength="160" required value="<?= e($form['email']) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="pa-phone">Mobile <span class="cell-sub">optional</span></label>
                    <input type="tel" id="pa-phone" name="phone" class="form-control" maxlength="15" value="<?= e($form['phone']) ?>">
                </div>
            </div>
          </div>
          <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Add parent</button></div>
        </form>
<?= pp_close() ?>
<?php endif; ?>

<div class="panel">
    <div class="panel-body">
        <form method="get" action="parents.php" class="field-row" style="align-items: flex-end;">
            <div class="form-group grow-2">
                <label class="form-label" for="p-q">Parent or student</label>
                <input type="search" id="p-q" name="q" class="form-control" maxlength="80" value="<?= e($q) ?>" placeholder="Name, email or roll number">
            </div>
            <div class="form-group"><button type="submit" class="btn">Search</button></div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head"><?= count($list) ?> parent<?= count($list) === 1 ? '' : 's' ?></div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub"><?= $q !== '' ? 'None match.' : 'No parent has an account yet. Press Add a parent, or open a student and use Parents and guardians.' ?></span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Parent</th><th>Email</th><th>Mobile</th><th>Children</th><th>Last sign-in</th></tr></thead>
                <tbody>
                <?php foreach ($list as $p): ?>
                    <tr>
                        <td class="cell-main"><?= e((string)$p['name']) ?></td>
                        <td><?= e((string)$p['email']) ?></td>
                        <td><?= $p['phone'] ? e((string)$p['phone']) : '<span class="cell-sub">—</span>' ?></td>
                        <td><?= e((string)$p['children']) ?></td>
                        <td><?= $p['last_login_at'] ? e(fmt_datetime((string)$p['last_login_at'])) : '<span class="cell-sub">Not yet</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
