<?php
/**
 * Posters for the students' carousel (lib/Posters.php): add, change,
 * order, switch off and delete. Shown at the top of the dashboard and the
 * Practice and Mock papers pages, to the groups each poster is for.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$by = (string)(Auth::user()['name'] ?? 'Admin');
$editId = (int)($_GET['edit'] ?? $_POST['id'] ?? 0);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            Posters::save($editId, $_POST, $_FILES, $by);
            flash($editId ? 'Poster saved.' : 'Poster added.');
            redirect('admin/posters.php');
        }
        $id = (int)($_POST['poster'] ?? 0);
        if ($action === 'up' || $action === 'down') {
            Posters::move($id, $action === 'up' ? -1 : 1);
            redirect('admin/posters.php');
        }
        if ($action === 'toggle') {
            Db::run('UPDATE posters SET is_active = 1 - is_active WHERE id = ?', [$id]);
            redirect('admin/posters.php');
        }
        if ($action === 'delete') {
            Posters::delete($id);
            flash('Poster deleted.');
            redirect('admin/posters.php');
        }
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$posters = Posters::all();
$edit = $editId > 0 ? Posters::find($editId) : null;
$posted = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save';
$f = $posted ? $_POST + ['audience' => []] : ($edit ? [
    'title' => $edit['title'], 'link_url' => $edit['link_url'],
    'audience' => explode(',', (string)$edit['audience']),
    'starts' => $edit['starts_at'] ? substr((string)$edit['starts_at'], 0, 10) : '',
    'ends' => $edit['ends_at'] ? substr((string)$edit['ends_at'], 0, 10) : '',
    'is_active' => $edit['is_active'],
] : ['title' => '', 'link_url' => '', 'audience' => array_keys(Posters::AUDIENCES), 'starts' => '', 'ends' => '', 'is_active' => 1]);
$showing = count(array_filter($posters, static fn($p) => Posters::status($p)[0] === 'Showing'));

$pageTitle = 'Posters';
$area      = AREA_ADMIN;
$navKey    = 'posters';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .poster-thumb { display: block; width: 160px; aspect-ratio: 4 / 1; object-fit: cover; border-radius: var(--radius); border: 1px solid var(--border); background: var(--surface-sunken); }
    .poster-thumb.phone { width: 64px; aspect-ratio: 2 / 1; }
    .poster-title { min-width: 180px; max-width: 280px; }
    .poster-pics { display: flex; gap: var(--space-2); align-items: flex-end; }
    .poster-preview { margin-top: var(--space-2); }
    .poster-preview img { width: 100%; max-width: 640px; aspect-ratio: 4 / 1; object-fit: cover; border-radius: var(--radius); border: 1px solid var(--border); display: block; }
    .poster-preview.phone img { max-width: 260px; aspect-ratio: 2 / 1; }
    .order-btns { display: inline-flex; gap: 2px; }
</style>

<?php foreach ($errors as $err): ?><div class="notice notice-error"><?= e($err) ?></div><?php endforeach; ?>

<div class="panel">
    <div class="panel-head">
        Posters
        <span class="hint" style="font-weight: normal;"><?= $showing ?> showing now<?= $showing > Posters::MAX_SHOWN ? ' · only the first ' . Posters::MAX_SHOWN . ' appear' : '' ?></span>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Order</th><th>Picture</th><th>Title and link</th><th>For</th><th>Dates</th><th>Status</th><th class="actions"></th></tr></thead>
            <tbody>
            <?php if (!$posters): ?>
                <tr><td colspan="7"><div class="empty-state"><strong>No posters yet</strong>Add one below. Until then students see no carousel at all.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($posters as $i => $p):
                [$label, $cls] = Posters::status($p); ?>
                <tr>
                    <td>
                        <div class="order-btns">
                            <?php foreach (['up' => ['↑', 'Move up', $i === 0], 'down' => ['↓', 'Move down', $i === count($posters) - 1]] as $act => [$sym, $lbl, $off]): ?>
                                <form method="post" action="posters.php" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="<?= $act ?>">
                                    <input type="hidden" name="poster" value="<?= (int)$p['id'] ?>">
                                    <button type="submit" class="btn btn-sm" aria-label="<?= e($lbl) ?>" title="<?= e($lbl) ?>" <?= $off ? 'disabled' : '' ?>><?= $sym ?></button>
                                </form>
                            <?php endforeach; ?>
                        </div>
                    </td>
                    <td>
                        <div class="poster-pics">
                            <img class="poster-thumb" src="<?= e(image_url($p['image'])) ?>" alt="">
                            <?php if ($p['image_mobile']): ?><img class="poster-thumb phone" src="<?= e(image_url($p['image_mobile'])) ?>" alt="" title="Phone picture"><?php endif; ?>
                        </div>
                    </td>
                    <td class="poster-title">
                        <?= e($p['title']) ?>
                        <div class="cell-sub"><?= $p['link_url'] ? e((string)$p['link_url']) : 'No link' ?></div>
                    </td>
                    <td class="hint"><?= e(Posters::audienceLabel((string)$p['audience'])) ?></td>
                    <td class="hint" style="white-space: nowrap;"><?php if (!$p['starts_at'] && !$p['ends_at']): ?>Always<?php else: ?><?= $p['starts_at'] ? e(date('j M Y', strtotime((string)$p['starts_at']))) : 'Now' ?> – <?= $p['ends_at'] ? e(date('j M Y', strtotime((string)$p['ends_at']))) : 'no end' ?><?php endif; ?></td>
                    <td><span class="pill <?= $cls ?>"><?= e($label) ?></span></td>
                    <td class="actions">
                        <a class="btn btn-sm" href="<?= e(url('admin/posters.php?edit=' . (int)$p['id'])) ?>#poster-form">Edit</a>
                        <form method="post" action="posters.php" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="toggle">
                            <input type="hidden" name="poster" value="<?= (int)$p['id'] ?>">
                            <button type="submit" class="btn btn-sm"><?= (int)$p['is_active'] ? 'Switch off' : 'Switch on' ?></button>
                        </form>
                        <form method="post" action="posters.php" class="inline-form" onsubmit="return confirm('Delete this poster and its pictures?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="poster" value="<?= (int)$p['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="panel" id="poster-form">
    <div class="panel-head"><?= $edit ? 'Edit poster' : 'Add a poster' ?></div>
    <div class="panel-body">
        <form method="post" action="posters.php<?= $edit ? '?edit=' . (int)$edit['id'] : '' ?>" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= $edit ? (int)$edit['id'] : 0 ?>">

            <div class="field-row">
                <div class="form-group grow-2">
                    <label class="form-label" for="p-wide">Wide picture <?= $edit ? '(choose one only to replace it)' : '' ?></label>
                    <input type="file" id="p-wide" name="image" class="form-control" accept="image/jpeg,image/png,image/webp" <?= $edit ? '' : 'required' ?> data-preview="pv-wide">
                    <p class="hint">1600 × 400 pixels (4 to 1), JPG, PNG or WEBP, up to 3 MB.</p>
                    <div class="poster-preview" id="pv-wide" <?= $edit ? '' : 'hidden' ?>><img src="<?= $edit ? e(image_url($edit['image'])) : '' ?>" alt=""></div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="p-phone">Phone picture (optional)</label>
                    <input type="file" id="p-phone" name="image_mobile" class="form-control" accept="image/jpeg,image/png,image/webp" data-preview="pv-phone">
                    <p class="hint">800 × 400 pixels (2 to 1).</p>
                    <div class="poster-preview phone" id="pv-phone" <?= $edit && $edit['image_mobile'] ? '' : 'hidden' ?>><img src="<?= $edit && $edit['image_mobile'] ? e(image_url($edit['image_mobile'])) : '' ?>" alt=""></div>
                    <?php if ($edit && $edit['image_mobile']): ?>
                        <label class="check-inline"><input type="checkbox" name="remove_mobile" value="1"> <span>Remove the phone picture</span></label>
                    <?php endif; ?>
                </div>
            </div>

            <div class="field-row">
                <div class="form-group grow-2">
                    <label class="form-label" for="p-title">Title</label>
                    <input type="text" id="p-title" name="title" class="form-control" maxlength="120" required value="<?= e((string)$f['title']) ?>" placeholder="JEE Mains mock series: every Sunday from 1 December">
                    <p class="hint">What the poster says, for students who cannot see it.</p>
                </div>
                <div class="form-group grow-2">
                    <label class="form-label" for="p-link">Opens (optional)</label>
                    <input type="text" id="p-link" name="link_url" class="form-control" maxlength="500" value="<?= e((string)$f['link_url']) ?>" placeholder="student/plans.php or https://…">
                </div>
            </div>

            <div class="field-row">
                <div class="form-group">
                    <span class="form-label">Show to</span>
                    <?php foreach (Posters::AUDIENCES as $k => $lbl): ?>
                        <label class="check-inline" style="margin-right: var(--space-3);"><input type="checkbox" name="audience[]" value="<?= e($k) ?>" <?= in_array($k, (array)$f['audience'], true) ? 'checked' : '' ?>> <span><?= e($lbl) ?></span></label>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="field-row">
                <div class="form-group"><label class="form-label" for="p-s">First day (optional)</label><input type="date" id="p-s" name="starts" class="form-control" value="<?= e((string)$f['starts']) ?>"></div>
                <div class="form-group"><label class="form-label" for="p-e">Last day (optional)</label><input type="date" id="p-e" name="ends" class="form-control" value="<?= e((string)$f['ends']) ?>"></div>
                <div class="form-group col-auto"><span class="form-label">Students</span><label class="check-inline"><input type="checkbox" name="is_active" value="1" <?= !empty($f['is_active']) ? 'checked' : '' ?>> <span>Show this poster</span></label></div>
            </div>

            <div class="row">
                <button type="submit" class="btn btn-primary"><?= $edit ? 'Save' : 'Add poster' ?></button>
                <?php if ($edit): ?> <a class="btn" href="<?= e(url('admin/posters.php')) ?>">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>

<script>
// A chosen picture is shown at once, cut to the carousel's shape, so the
// trimmed edges can be seen before saving. Nothing is sent until Save.
document.querySelectorAll('input[type=file][data-preview]').forEach(function (inp) {
    inp.addEventListener('change', function () {
        var box = document.getElementById(inp.dataset.preview);
        var file = inp.files && inp.files[0];
        if (!box || !file) return;
        box.querySelector('img').src = URL.createObjectURL(file);
        box.hidden = false;
    });
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
