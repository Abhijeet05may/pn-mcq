<?php
/**
 * Recorded lectures (lib/Lectures.php, migration 057): add an unlisted
 * YouTube video or one on a video host for a batch or every institute
 * student, hide or delete one. Zoom recordings add themselves. Kept to the
 * admin's branches.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('videos');

$me = Auth::user();
$errors = [];
$form = ['title' => '', 'provider' => 'youtube', 'video' => '', 'batch_id' => 0, 'chapter_id' => 0];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    try {
        if ($action === 'add') {
            $form = array_merge($form, array_intersect_key($_POST, $form));
            Lectures::add($me, $form);
            flash('Lecture added. Students of the batch see it under Lectures.');
            redirect('admin/lectures.php');
        }
        if ($action === 'hide' || $action === 'show') {
            Lectures::setShown($id, $action === 'show');
            redirect('admin/lectures.php');
        }
        if ($action === 'delete') {
            Lectures::delete($id);
            flash('Lecture deleted here. The video itself stays on its host.');
            redirect('admin/lectures.php');
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$list = Lectures::forAdmin();
$batches = Db::all('SELECT b.id, b.name FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
$chapters = Db::all('SELECT id, name, category FROM chapters WHERE is_visible = 1 ORDER BY category, sort_order, name');

$pageTitle = 'Recorded lectures';
$navKey    = 'lectures';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-head">Add a lecture</div>
    <div class="panel-body">
        <form method="post" action="lectures.php">
            <?= csrf_field() ?><input type="hidden" name="action" value="add">
            <div class="field-row">
                <div class="form-group grow-2"><label class="form-label" for="l-title">Title</label><input type="text" id="l-title" name="title" class="form-control" maxlength="160" required placeholder="Laws of motion, part 2" value="<?= e((string)$form['title']) ?>"></div>
                <div class="form-group"><label class="form-label" for="l-prov">Where the video is</label>
                    <select id="l-prov" name="provider" class="form-control"><?php foreach (Lectures::providers() as $k => $label): ?><option value="<?= e($k) ?>" <?= $form['provider'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="form-group grow-2"><label class="form-label" for="l-video">Link or video id</label><input type="text" id="l-video" name="video" class="form-control" maxlength="300" required value="<?= e((string)$form['video']) ?>"></div>
            </div>
            <div class="field-row">
                <div class="form-group"><label class="form-label" for="l-batch">For</label>
                    <select id="l-batch" name="batch_id" class="form-control">
                        <?php if (Branch::scope() === null): ?><option value="0">Every institute student</option><?php endif; ?>
                        <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?></select></div>
                <div class="form-group grow-2"><label class="form-label" for="l-ch">Chapter <span class="cell-sub">optional</span></label>
                    <select id="l-ch" name="chapter_id" class="form-control"><option value="0">—</option>
                        <?php foreach ($chapters as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$form['chapter_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?> — <?= e((string)$c['category']) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><button type="submit" class="btn btn-primary">Add</button></div>
            </div>
            <p class="cell-sub" style="margin: 0;">YouTube: upload the video as <b>Unlisted</b>, then paste its link. Anyone with the link can watch it there, so use a video host for videos that must stay with your students<?= count(Lectures::providers()) === 1 ? ' (set one up under the super admin\'s Integrations)' : '' ?>.</p>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head"><?= count($list) ?> lecture<?= count($list) === 1 ? '' : 's' ?></div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub">None yet.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Lecture</th><th>For</th><th>Where</th><th>Added</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($list as $l): ?>
                    <tr class="<?= $l['status'] === 'hidden' ? 'row-muted' : '' ?>">
                        <td class="cell-main"><?= e((string)$l['title']) ?><?= $l['chapter_name'] ? '<span class="cell-sub" style="display: block;">' . e((string)$l['chapter_name']) . '</span>' : '' ?><?= $l['status'] === 'hidden' ? ' <span class="pill">hidden</span>' : '' ?></td>
                        <td><?= e((string)($l['batch_name'] ?? 'Every institute student')) ?></td>
                        <td class="cell-sub"><?= e(Lectures::PROVIDERS[$l['provider']] ?? $l['provider']) ?><?= $l['source_ref'] ? ' · Zoom recording' : '' ?></td>
                        <td class="cell-sub"><?= e(fmt_datetime((string)$l['created_at'])) ?><?= $l['added_by'] ? '<br>' . e((string)$l['added_by']) : '' ?></td>
                        <td class="actions">
                            <form method="post" action="lectures.php" class="inline-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
                                <input type="hidden" name="action" value="<?= $l['status'] === 'hidden' ? 'show' : 'hide' ?>"><button type="submit" class="btn btn-sm"><?= $l['status'] === 'hidden' ? 'Show' : 'Hide' ?></button></form>
                            <form method="post" action="lectures.php" class="inline-form" onsubmit="return confirm('Delete this lecture here? The video stays on its host.');"><?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="action" value="delete"><button type="submit" class="btn btn-sm btn-danger">Delete</button></form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
