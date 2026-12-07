<?php
/**
 * Recorded lectures (lib/Lectures.php, migrations 057, 081): add an unlisted
 * YouTube video or one on a video host for a batch or every institute
 * student, hide or delete one, approve or send back a teacher's lecture
 * (decision F73), and see how many watched each. Zoom recordings add
 * themselves. Kept to the admin's branches.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/lecture_staff.php';
require_once __DIR__ . '/../includes/popup.php';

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
        if ($action === 'approve' || $action === 'reject') {
            Lectures::review($id, $action === 'approve', (string)($_POST['note'] ?? ''), $me);
            flash($action === 'approve' ? 'Approved. The batch\'s students see it under Lectures.' : 'Sent back to the teacher with your note.');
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
$waiting = array_values(array_filter($list, static fn($l) => $l['status'] === 'pending'));
$rest = array_values(array_filter($list, static fn($l) => $l['status'] !== 'pending'));
$batches = Db::all('SELECT b.id, b.name FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
$chapters = Db::all('SELECT id, name, category FROM chapters WHERE is_visible = 1 ORDER BY category, sort_order, name');

// The add form is a window (1.93.0), open again when its save came back refused.
$formOpen = $errors && ($_POST['action'] ?? '') === 'add';

$pageTitle = 'Recorded lectures';
$navKey    = 'lectures';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>
<div class="ps-head"><span class="grow"></span><a class="btn btn-primary" href="lectures.php?open=lecture#pp-lecture" data-pp="pp-lecture">+ Add a lecture</a></div>

<?php if ($waiting): ?>
    <div class="panel">
        <div class="panel-head">Waiting for review <span class="cell-sub"><?= count($waiting) ?> from teachers</span></div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Lecture</th><th>For</th><th>From</th><th>Approve, or send back with what should change</th></tr></thead>
                <tbody>
                <?php foreach ($waiting as $l): ?>
                    <tr>
                        <td class="cell-main"><a href="<?= e(url('admin/lecture.php?id=' . (int)$l['id'])) ?>"><?= e((string)$l['title']) ?></a>
                            <span class="cell-sub" style="display: block;"><?= e(Lectures::PROVIDERS[$l['provider']] ?? $l['provider']) ?><?= $l['chapter_name'] ? ' · ' . e((string)$l['chapter_name']) : '' ?></span></td>
                        <td><?= e((string)($l['batch_name'] ?? '')) ?></td>
                        <td class="cell-sub"><?= e((string)($l['added_by'] ?? '')) ?><br><?= e(fmt_datetime((string)$l['created_at'])) ?></td>
                        <td>
                            <div class="lec-review">
                                <form method="post" action="lectures.php" class="inline-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
                                    <input type="hidden" name="action" value="approve"><button type="submit" class="btn btn-sm btn-primary">Approve</button></form>
                                <form method="post" action="lectures.php" class="lec-review" style="flex: 1 1 280px;"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
                                    <input type="hidden" name="action" value="reject">
                                    <input type="text" name="note" class="form-control" maxlength="500" required minlength="3" placeholder="What should change" aria-label="What should change">
                                    <button type="submit" class="btn btn-sm">Send back</button></form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?= pp_open('lecture', 'Add a lecture', 'An unlisted YouTube link or a video on your host. The video never passes through this server.', $formOpen, 'wide') ?>
        <form method="post" action="lectures.php">
            <?= csrf_field() ?><input type="hidden" name="action" value="add">
          <div class="pp-body">
            <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
            <div class="pp-grid">
                <div class="form-group grow-2"><label class="form-label" for="l-title">Title</label><input type="text" id="l-title" name="title" class="form-control" maxlength="160" required placeholder="Laws of motion, part 2" value="<?= e((string)$form['title']) ?>"></div>
                <div class="form-group"><label class="form-label" for="l-prov">Where the video is</label>
                    <select id="l-prov" name="provider" class="form-control"><?php foreach (Lectures::providers() as $k => $label): ?><option value="<?= e($k) ?>" <?= $form['provider'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="form-group grow-2"><label class="form-label" for="l-video">Link or video id</label><input type="text" id="l-video" name="video" class="form-control" maxlength="300" required value="<?= e((string)$form['video']) ?>"></div>
            </div>
            <div class="pp-grid">
                <div class="form-group"><label class="form-label" for="l-batch">For</label>
                    <select id="l-batch" name="batch_id" class="form-control">
                        <?php if (Branch::scope() === null): ?><option value="0">Every student (see Feature access)</option><?php endif; ?>
                        <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?></select></div>
                <div class="form-group grow-2"><label class="form-label" for="l-ch">Chapter <span class="cell-sub">optional</span></label>
                    <select id="l-ch" name="chapter_id" class="form-control"><option value="0">—</option>
                        <?php foreach ($chapters as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$form['chapter_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?> — <?= e((string)$c['category']) ?></option><?php endforeach; ?></select></div>
            </div>
            <p class="cell-sub" style="margin: 0;">YouTube: upload the video as <b>Unlisted</b>, then paste its link. Anyone with the link can watch it there, so use a video host for videos that must stay with your students<?= count(Lectures::providers()) === 1 ? ' (set one up under the super admin\'s Integrations)' : '' ?>.</p>
          </div>
          <div class="pp-foot"><a class="btn pp-close" href="lectures.php">Cancel</a><button type="submit" class="btn btn-primary">Add lecture</button></div>
        </form>
<?= pp_close() ?>

<div class="panel">
    <div class="panel-head"><?= count($rest) ?> lecture<?= count($rest) === 1 ? '' : 's' ?></div>
    <?php if (!$rest): ?>
        <div class="panel-body"><span class="cell-sub">None yet.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Lecture</th><th>For</th><th>Where</th><th>Students</th><th>Added</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($rest as $l): ?>
                    <tr class="<?= $l['status'] === 'hidden' ? 'row-muted' : '' ?>">
                        <td class="cell-main"><a href="<?= e(url('admin/lecture.php?id=' . (int)$l['id'])) ?>"><?= e((string)$l['title']) ?></a><?= $l['chapter_name'] ? '<span class="cell-sub" style="display: block;">' . e((string)$l['chapter_name']) . '</span>' : '' ?>
                            <?= $l['status'] !== 'published' ? ' ' . lecture_state_pill($l) : '' ?>
                            <?= $l['status'] === 'rejected' && $l['review_note'] ? '<span class="cell-sub" style="display: block;">' . e((string)$l['review_note']) . '</span>' : '' ?></td>
                        <td><?= e((string)($l['batch_name'] ?? 'Every student')) ?></td>
                        <td class="cell-sub"><?= e(Lectures::PROVIDERS[$l['provider']] ?? $l['provider']) ?><?= $l['source_ref'] ? ' · Zoom recording' : '' ?></td>
                        <td class="cell-sub"><?= e(lecture_counts($l)) ?></td>
                        <td class="cell-sub"><?= e(fmt_datetime((string)$l['created_at'])) ?><?= $l['added_by'] ? '<br>' . e((string)$l['added_by']) . ($l['added_role'] === ROLE_TEACHER ? ' (teacher)' : '') : '' ?></td>
                        <td class="actions">
                            <?php if (in_array($l['status'], ['published', 'hidden'], true)): ?>
                                <form method="post" action="lectures.php" class="inline-form"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
                                    <input type="hidden" name="action" value="<?= $l['status'] === 'hidden' ? 'show' : 'hide' ?>"><button type="submit" class="btn btn-sm"><?= $l['status'] === 'hidden' ? 'Show' : 'Hide' ?></button></form>
                            <?php endif; ?>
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
