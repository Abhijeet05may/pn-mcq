<?php
/**
 * Paid plans (lib/Plans.php): the list, and the form that adds or changes
 * one. What each plan includes is its column on Feature access. Admin and
 * super admin (owner's rule).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('plans');

$by = (string)(Auth::user()['name'] ?? 'Admin');
$editId = (int)($_GET['edit'] ?? $_POST['id'] ?? 0);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            $id = Plans::save($editId, $_POST, $by);
            flash($editId > 0 ? 'Plan saved.' : 'Plan added. Set what it includes on Feature access.');
            redirect($editId > 0 ? 'admin/plans.php' : 'admin/access.php');
        }
        if ($action === 'delete') {
            flash(Plans::delete((int)$_POST['id'])
                ? 'Plan deleted.'
                : 'Students have held this plan, so it is switched off instead of deleted: their receipts still name it.');
            redirect('admin/plans.php');
        }
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$plans = Plans::all();
$plan = $editId > 0 ? Plans::find($editId) : null;
$form = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : ($plan ? [
    'name' => $plan['name'], 'description' => $plan['description'], 'price' => rtrim(rtrim(number_format($plan['price_paise'] / 100, 2, '.', ''), '0'), '.'),
    'sale_price' => $plan['sale_price_paise'] !== null ? rtrim(rtrim(number_format($plan['sale_price_paise'] / 100, 2, '.', ''), '0'), '.') : '',
    'sale_ends' => $plan['sale_ends_at'] ? substr((string)$plan['sale_ends_at'], 0, 10) : '', 'days' => $plan['days'],
    'is_active' => $plan['is_active'], 'sort_order' => $plan['sort_order'],
] : ['name' => '', 'description' => '', 'price' => '', 'sale_price' => '', 'sale_ends' => '', 'days' => 28, 'is_active' => 1, 'sort_order' => count($plans) + 1]);
$allCourses = Course::all();
$byName = array_column($allCourses, 'id', 'name');
$formCourses = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? array_map('intval', (array)($_POST['course_ids'] ?? []))
    : ($plan ? array_values(array_map(static fn($n) => (int)($byName[$n] ?? 0), Plans::courses((int)$plan['id']))) : []);
$holders = [];
foreach (Db::all('SELECT plan_id, COUNT(DISTINCT student_id) n FROM plan_purchases WHERE ends_at > NOW() GROUP BY plan_id') as $r) {
    $holders[(int)$r['plan_id']] = (int)$r['n'];
}

// The form is a window (1.93.0): open while a plan is being changed, or a save came back refused.
$formOpen = ($errors && ($_POST['action'] ?? '') === 'save') || ($_SERVER['REQUEST_METHOD'] === 'GET' && $plan !== null);

$pageTitle = 'Plans';
$area      = AREA_ADMIN;
$navKey    = 'plans';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<div class="panel">
    <div class="panel-head panel-head-split"><span>Paid plans</span><a class="btn btn-sm btn-primary" href="plans.php?open=plan#pp-plan"<?= $plan ? '' : ' data-pp="pp-plan"' ?>>+ Add a plan</a></div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Plan</th><th>Courses</th><th>Price</th><th>Days</th><th class="num">Holding it now</th><th>Status</th><th class="actions"></th></tr></thead>
            <tbody>
            <?php if (!$plans): ?>
                <tr><td colspan="7"><div class="empty-state"><strong>No plans yet</strong>Add one below.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($plans as $p): ?>
                <tr>
                    <td><div class="cell-main"><?= e($p['name']) ?></div><div class="cell-sub"><?= e(mb_strimwidth((string)$p['description'], 0, 90, '…')) ?></div></td>
                    <td><?= e(Plans::coverageLine((int)$p['id'])) ?></td>
                    <td class="num-strong">
                        <?php if (Plans::onSale($p)): ?>
                            <?= e(Plans::money(Plans::price($p))) ?> <s class="hint"><?= e(Plans::money((int)$p['price_paise'])) ?></s>
                            <div class="cell-sub">Sale<?= $p['sale_ends_at'] ? ' until ' . e(date('j M', strtotime((string)$p['sale_ends_at']))) : '' ?></div>
                        <?php else: ?>
                            <?= e(Plans::money((int)$p['price_paise'])) ?>
                        <?php endif; ?>
                    </td>
                    <td><?= (int)$p['days'] ?></td>
                    <td class="num"><?= $holders[(int)$p['id']] ?? 0 ?></td>
                    <td><?= $p['is_active'] ? '<span class="pill pill-ok">On sale to students</span>' : '<span class="pill">Off</span>' ?></td>
                    <td class="actions">
                        <div class="actions-wrap">
                            <a class="btn btn-sm" href="<?= e(url('admin/plans.php?edit=' . (int)$p['id'])) ?>">Edit</a>
                            <a class="btn btn-sm" href="<?= e(url('admin/access.php')) ?>">What it includes</a>
                            <form method="post" action="plans.php" class="inline-form" onsubmit="return confirm('Delete this plan? If anyone has held it, it is switched off instead.');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?= pp_open('plan', $plan ? 'Edit ' . $plan['name'] : 'Add a plan', 'What a plan includes is set on Feature access; its card\'s lines come from there.', $formOpen, 'xwide') ?>
        <form method="post" action="plans.php<?= $plan ? '?edit=' . (int)$plan['id'] : '' ?>" id="plan-edit">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= $plan ? (int)$plan['id'] : 0 ?>">
          <div class="pp-body">
            <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
          <div class="pp-cols"><div class="pp-col">
            <div class="pp-grid">
                <div class="form-group">
                    <label class="form-label" for="pl-name">Name</label>
                    <input type="text" id="pl-name" name="name" class="form-control" maxlength="80" required value="<?= e((string)$form['name']) ?>" placeholder="All tests">
                </div>
                <div class="form-group">
                    <label class="form-label" for="pl-price">Price (₹)</label>
                    <input type="text" id="pl-price" name="price" class="form-control" inputmode="decimal" required value="<?= e((string)$form['price']) ?>" placeholder="250">
                </div>
                <div class="form-group">
                    <label class="form-label" for="pl-days">Days</label>
                    <input type="number" id="pl-days" name="days" class="form-control" min="1" max="3650" required value="<?= (int)$form['days'] ?>">
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="pl-desc">Description (on the plan's card)</label>
                <textarea id="pl-desc" name="description" class="form-control" rows="3" maxlength="2000"><?= e((string)$form['description']) ?></textarea>
                <div style="display: flex; gap: var(--space-2); align-items: center; margin-top: var(--space-2); flex-wrap: wrap;">
                    <button type="button" class="btn btn-sm" id="pl-ai" <?= Ai::enabled() ? '' : 'disabled title="The AI helpers are switched off"' ?>>Write it better with AI</button>
                    <span class="hint" id="pl-ai-note">The AI writes from your draft and what the plan includes. Nothing is saved until you press Save.</span>
                </div>
            </div>
          </div><div class="pp-col">
            <?php if (count($allCourses) > 1): ?>
                <div class="form-group">
                    <input type="hidden" name="courses_sent" value="1">
                    <span class="form-label">Courses it is for</span>
                    <div style="display: flex; flex-wrap: wrap; gap: 4px 18px;">
                        <?php foreach ($allCourses as $co): ?>
                            <label class="check-inline"><input type="checkbox" name="course_ids[]" value="<?= (int)$co['id'] ?>" <?= in_array((int)$co['id'], $formCourses, true) ? 'checked' : '' ?>> <span><?= e(Course::pickerLabel($co)) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                    <p class="hint">None ticked: every course. A user whose plan is not for a course gets the free account's limits in that course's tests. A student holds one plan at a time, so for two courses make one plan with both ticked.</p>
                </div>
            <?php endif; ?>
            <div class="pp-grid">
                <div class="form-group">
                    <label class="form-label" for="pl-sale">Sale price (₹, optional)</label>
                    <input type="text" id="pl-sale" name="sale_price" class="form-control" inputmode="decimal" value="<?= e((string)$form['sale_price']) ?>" placeholder="199">
                </div>
                <div class="form-group">
                    <label class="form-label" for="pl-sale-end">Sale until (optional)</label>
                    <input type="date" id="pl-sale-end" name="sale_ends" class="form-control" value="<?= e((string)$form['sale_ends']) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="pl-order">Order on the page</label>
                    <input type="number" id="pl-order" name="sort_order" class="form-control" min="0" max="999" value="<?= (int)$form['sort_order'] ?>">
                </div>
            </div>
            <label class="check-inline"><input type="checkbox" name="is_active" value="1" <?= !empty($form['is_active']) ? 'checked' : '' ?>> <span>On sale to students</span></label>
          </div></div>
          </div>
          <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('admin/plans.php')) ?>">Cancel</a><button type="submit" class="btn btn-primary"><?= $plan ? 'Save' : 'Add plan' ?></button></div>
        </form>
<?= pp_close() ?>

<script>
document.getElementById('pl-ai').addEventListener('click', function () {
    var btn = this, form = document.getElementById('plan-edit'), note = document.getElementById('pl-ai-note');
    var data = new FormData(form);
    btn.disabled = true;
    note.textContent = 'Writing…';
    fetch(<?= json_encode(url('admin/plan_ai.php')) ?>, { method: 'POST', body: data, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (j.ok) {
                document.getElementById('pl-desc').value = j.text;
                note.textContent = 'Written into the box. Read it, change anything, then press Save.';
            } else {
                note.textContent = j.error || 'The AI could not write it this time.';
            }
        })
        .catch(function () { note.textContent = 'The AI could not be reached. Try again in a moment.'; })
        .finally(function () { btn.disabled = false; });
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
