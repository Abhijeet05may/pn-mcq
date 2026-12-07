<?php
/**
 * Branches (lib/Branch.php, migration 045, decision F23): the super admin
 * keeps the institute's centres and switches the feature on or off. Off,
 * nothing anywhere says "branch". Each branch may carry its location and a
 * radius: a teacher's GPS punch (Phase 3) is checked against it.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_SUPER);

$errors = [];
$editId = (int)($_GET['edit'] ?? 0);
$edit = Branch::find($editId);
$blank = ['name' => '', 'code' => '', 'address' => '', 'city' => '', 'phone' => '', 'latitude' => '', 'longitude' => '', 'radius_m' => 200, 'is_active' => 1, 'sort_order' => 0];
$form = $edit ? array_merge($blank, array_map(static fn($v) => $v ?? '', $edit)) : $blank;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    try {
        if ($action === 'switch') {
            $on = ($_POST['on'] ?? '') === '1';
            Features::set('branches', $on);
            flash($on ? 'Branches are on. Give each batch, student and staff member their branch.' : 'Branches are off. Nothing says "branch" any more; what was set is kept.', $on ? 'success' : 'warn');
            redirect('super/branches.php');
        }
        if ($action === 'save') {
            $form = array_merge($blank, array_intersect_key($_POST, $blank));
            $form['is_active'] = !empty($_POST['is_active']) ? 1 : 0;
            Branch::save($form, $id);
            flash($id > 0 ? 'Branch saved.' : 'Branch added.');
            redirect('super/branches.php');
        }
        if ($action === 'delete') {
            Branch::delete($id);
            flash('Branch deleted.');
            redirect('super/branches.php');
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
        $editId = $id;
    }
}

$branches = Branch::all();
$on = Features::on('branches');
// The form is a window (1.93.0): open while a branch is being changed, or a save came back refused.
$formOpen = ($errors && ($_POST['action'] ?? '') === 'save') || ($_SERVER['REQUEST_METHOD'] === 'GET' && $editId > 0 && $edit);

$pageTitle = 'Branches';
$area      = AREA_SUPER;
$navKey    = 'super-branches';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .br-sub { display: block; font-size: 12px; color: var(--text-muted); }
    .br-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: var(--space-3); }
    .br-grid .form-group { margin: 0; }
    .br-switch { display: flex; gap: var(--space-3); align-items: center; justify-content: space-between; flex-wrap: wrap; }
</style>

<div class="ui-head">
    <div>
        <h1>Branches</h1>
        <p>The institute's centres. With branches on, every batch, student and staff member belongs to one, and an admin can be kept to their own. An institute with one centre leaves this off: nothing then says "branch".</p>
    </div>
</div>

<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<div class="ui-card" style="margin-bottom: var(--space-5);">
    <div class="ui-card-content br-switch">
        <div>
            <b>Branches are <?= $on ? 'on' : 'off' ?></b>
            <span class="br-sub"><?= $on ? 'Batch, student and staff forms ask for the branch; lists can be filtered by it.' : 'Add your branches first, then switch on. Switching off keeps everything set.' ?></span>
        </div>
        <form method="post" action="branches.php" style="margin: 0;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="switch">
            <input type="hidden" name="on" value="<?= $on ? '0' : '1' ?>">
            <button type="submit" class="btn <?= $on ? '' : 'btn-primary' ?>"<?= !$on && !$branches ? ' disabled title="Add a branch first"' : '' ?>><?= $on ? 'Switch branches off' : 'Switch branches on' ?></button>
        </form>
    </div>
</div>

<div class="ps-head"><span class="grow"></span><a class="btn btn-primary" href="branches.php?open=branch#pp-branch"<?= $editId > 0 ? '' : ' data-pp="pp-branch"' ?>>+ Add a branch</a></div>

<?= pp_open('branch', $editId > 0 ? 'Change branch' : 'Add a branch', 'A centre of the institute: its details and, for the teachers\' punch, its location.', $formOpen, 'wide') ?>
        <form method="post" action="branches.php<?= $editId > 0 ? '?edit=' . $editId : '' ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= $editId ?>">
          <div class="pp-body">
            <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
            <div class="br-grid">
                <div class="form-group"><label class="form-label" for="br-name">Name</label><input type="text" id="br-name" name="name" class="form-control" maxlength="80" required placeholder="Laxmi Nagar centre" value="<?= e((string)$form['name']) ?>"></div>
                <div class="form-group"><label class="form-label" for="br-code">Short code <span class="cell-sub">optional</span></label><input type="text" id="br-code" name="code" class="form-control" maxlength="20" placeholder="LN" value="<?= e((string)$form['code']) ?>"></div>
                <div class="form-group"><label class="form-label" for="br-city">City <span class="cell-sub">optional</span></label><input type="text" id="br-city" name="city" class="form-control" maxlength="80" value="<?= e((string)$form['city']) ?>"></div>
                <div class="form-group"><label class="form-label" for="br-phone">Phone <span class="cell-sub">optional</span></label><input type="tel" id="br-phone" name="phone" class="form-control" maxlength="10" inputmode="numeric" value="<?= e((string)$form['phone']) ?>"></div>
            </div>
            <div class="form-group"><label class="form-label" for="br-address">Address <span class="cell-sub">optional</span></label><input type="text" id="br-address" name="address" class="form-control" maxlength="255" value="<?= e((string)$form['address']) ?>"></div>
            <div class="br-grid">
                <div class="form-group"><label class="form-label" for="br-lat">Latitude</label><input type="text" id="br-lat" name="latitude" class="form-control" inputmode="decimal" placeholder="28.6304" value="<?= e((string)$form['latitude']) ?>"></div>
                <div class="form-group"><label class="form-label" for="br-lng">Longitude</label><input type="text" id="br-lng" name="longitude" class="form-control" inputmode="decimal" placeholder="77.2777" value="<?= e((string)$form['longitude']) ?>"></div>
                <div class="form-group"><label class="form-label" for="br-radius">Radius (metres)</label><input type="number" id="br-radius" name="radius_m" class="form-control" min="<?= Branch::RADIUS_MIN ?>" max="<?= Branch::RADIUS_MAX ?>" value="<?= (int)$form['radius_m'] ?>"></div>
                <div class="form-group"><label class="form-label">&nbsp;</label><button type="button" class="btn" id="br-here">Use where I am now</button></div>
            </div>
            <p class="hint" style="margin: 0;">The location is optional. With it, a teacher's punch in and out (when attendance comes) is checked against this circle; a punch from outside is still saved, marked for the admin. Find it on any map app: press on the building, copy the two numbers.</p>
            <div class="field-row" style="align-items: center;">
                <label class="check-inline"><input type="checkbox" name="is_active" value="1" <?= (int)$form['is_active'] === 1 ? 'checked' : '' ?>> <span>Active</span></label>
                <div class="form-group col-auto" style="margin: 0;"><label class="form-label" for="br-order">Order</label><input type="number" id="br-order" name="sort_order" class="form-control" style="width: 90px;" value="<?= (int)$form['sort_order'] ?>"></div>
            </div>
          </div>
          <div class="pp-foot"><a class="btn pp-close" href="branches.php">Cancel</a><button type="submit" class="btn btn-primary"><?= $editId > 0 ? 'Save changes' : 'Add branch' ?></button></div>
        </form>
<?= pp_close() ?>

<div class="panel">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Branch</th><th>Location</th><th class="num">Batches</th><th class="num">Students</th><th class="num">Staff</th><th>Status</th><th class="actions"></th></tr></thead>
            <tbody>
            <?php if (!$branches): ?>
                <tr><td colspan="7"><div class="empty-state"><strong>No branches yet</strong>Press Add a branch for each of the institute's centres.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($branches as $b): ?>
                <tr>
                    <td class="cell-main"><?= e((string)$b['name']) ?><?= $b['code'] ? ' <span class="cell-sub">' . e((string)$b['code']) . '</span>' : '' ?><span class="br-sub"><?= e(trim(($b['address'] ?? '') . (($b['address'] && $b['city']) ? ', ' : '') . ($b['city'] ?? ''))) ?></span></td>
                    <td><?php if ($b['latitude'] !== null): ?><?= e((string)(float)$b['latitude']) ?>, <?= e((string)(float)$b['longitude']) ?><span class="br-sub">within <?= (int)$b['radius_m'] ?> m</span><?php else: ?><span class="cell-sub">Not set</span><?php endif; ?></td>
                    <td class="num"><?= (int)$b['batch_count'] ?></td>
                    <td class="num"><?= (int)$b['student_count'] ?></td>
                    <td class="num"><?= (int)$b['staff_count'] ?></td>
                    <td><span class="pill <?= $b['is_active'] ? 'pill-ok' : 'pill-warn' ?>"><?= $b['is_active'] ? 'Active' : 'Switched off' ?></span></td>
                    <td class="actions">
                        <a class="btn btn-sm" href="branches.php?edit=<?= (int)$b['id'] ?>">Edit</a>
                        <form method="post" action="branches.php" class="inline-form" onsubmit="return confirm('Delete this branch? Only a branch with no batches or students can be deleted.');">
                            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
(function () {
    // The super admin standing at the centre fills its location from the device.
    var btn = document.getElementById('br-here');
    if (!btn) return;
    if (!navigator.geolocation) { btn.disabled = true; btn.title = 'This browser cannot give a location.'; return; }
    btn.addEventListener('click', function () {
        btn.disabled = true;
        btn.textContent = 'Finding you…';
        navigator.geolocation.getCurrentPosition(function (p) {
            document.getElementById('br-lat').value = p.coords.latitude.toFixed(6);
            document.getElementById('br-lng').value = p.coords.longitude.toFixed(6);
            btn.disabled = false;
            btn.textContent = 'Use where I am now';
        }, function () {
            btn.disabled = false;
            btn.textContent = 'Could not get the location';
        }, { enableHighAccuracy: true, timeout: 15000 });
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
