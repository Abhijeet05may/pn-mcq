<?php
/**
 * A teacher's recorded lectures (lib/Lectures.php, migration 081, decisions
 * F73, F74): an unlisted YouTube link or a video id on the institute's host,
 * for a batch they are on duty in. It waits for an admin's approval unless
 * the teacher may publish without review (Control access). The list holds
 * their own lectures and the published ones of their batches, with how many
 * watched; each opens on teacher/lecture.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/lecture_staff.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_TEACHER);
Features::guard('videos');

$me = Auth::user();
$tid = (int)$me['id'];
$errors = [];
$direct = StaffAccess::allows('teach.lectures_publish');
$batches = array_filter(Batch::ofTeacher($tid), static fn($b) => (int)$b['is_active'] === 1);
$form = ['title' => '', 'provider' => 'youtube', 'video' => '', 'batch_id' => 0, 'chapter_id' => 0];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'add') {
            $form = array_merge($form, array_intersect_key($_POST, $form));
            Lectures::teacherAdd($me, $form, $direct);
            flash($direct ? 'Lecture added. The batch\'s students see it under Lectures.' : 'Lecture added. The batch\'s students see it once an admin approves it.');
            redirect('teacher/lectures.php');
        }
        if ($action === 'delete') {
            Lectures::deleteOwn((int)($_POST['id'] ?? 0), $me);
            flash('Deleted here. The video stays on its host.');
            redirect('teacher/lectures.php');
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$list = Lectures::forTeacher($tid);
$chapters = Db::all('SELECT id, name, category FROM chapters WHERE is_visible = 1 ORDER BY category, sort_order, name');

// The add form is a window (1.94.0), open again when its save came back refused.
$formOpen = $errors && ($_POST['action'] ?? '') === 'add';

$pageTitle = 'Lectures';
$area      = AREA_TEACHER;
$navKey    = 'teacher-lectures';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<?php if ($batches): ?>
<?= pp_open('lecture', 'Add a lecture for one of your batches', $direct ? 'You publish without review.' : 'An admin approves it before students see it.', $formOpen, 'wide') ?>
            <form method="post" action="lectures.php">
                <?= csrf_field() ?><input type="hidden" name="action" value="add">
              <div class="pp-body">
                <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
                <div class="pp-grid">
                    <div class="form-group"><label class="form-label" for="l-title">Title</label><input type="text" id="l-title" name="title" class="form-control" maxlength="160" required placeholder="Laws of motion, part 2" value="<?= e((string)$form['title']) ?>"></div>
                    <div class="form-group"><label class="form-label" for="l-prov">Where the video is</label>
                        <select id="l-prov" name="provider" class="form-control"><?php foreach (Lectures::providers() as $k => $label): ?><option value="<?= e($k) ?>" <?= $form['provider'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label class="form-label" for="l-video">Link or video id</label><input type="text" id="l-video" name="video" class="form-control" maxlength="300" required value="<?= e((string)$form['video']) ?>"></div>
                </div>
                <div class="pp-grid">
                    <div class="form-group"><label class="form-label" for="l-batch">Batch</label>
                        <select id="l-batch" name="batch_id" class="form-control" required>
                            <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?></select></div>
                    <div class="form-group"><label class="form-label" for="l-ch">Chapter <span class="cell-sub">optional</span></label>
                        <select id="l-ch" name="chapter_id" class="form-control"><option value="0">—</option>
                            <?php foreach ($chapters as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$form['chapter_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e((string)$c['name']) ?> — <?= e((string)$c['category']) ?></option><?php endforeach; ?></select></div>
                </div>
                <p class="cell-sub" style="margin: 0;">YouTube: upload the video as <b>Unlisted</b>, then paste its link. Anyone with the link can watch it there<?= count(Lectures::providers()) > 1 ? ', so use the institute\'s video host for videos that must stay with your students' : '' ?>.</p>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('teacher/lectures.php')) ?>">Cancel</a><button type="submit" class="btn btn-primary">Add lecture</button></div>
            </form>
<?= pp_close() ?>
<?php endif; ?>

<div class="panel">
    <div class="panel-head panel-head-split"><span>Lectures of your batches</span><?php if ($batches): ?><a class="btn btn-sm btn-primary" href="lectures.php?open=lecture#pp-lecture" data-pp="pp-lecture">+ Add a lecture</a><?php else: ?><span class="cell-sub">You have no batch yet.</span><?php endif; ?></div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub">None yet.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Lecture</th><th>Batch</th><th>Status</th><th>Students</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($list as $l): $mine = (int)$l['created_by'] === $tid; ?>
                    <tr class="<?= $l['status'] === 'hidden' ? 'row-muted' : '' ?>">
                        <td class="cell-main"><a href="<?= e(url('teacher/lecture.php?id=' . (int)$l['id'])) ?>"><?= e((string)$l['title']) ?></a>
                            <span class="cell-sub" style="display: block;"><?= e(implode(' · ', array_filter([Lectures::PROVIDERS[$l['provider']] ?? '', (string)$l['chapter_name'], $mine ? 'added by you' : (string)($l['added_by'] ?? '')]))) ?></span></td>
                        <td><?= e((string)$l['batch_name']) ?></td>
                        <td><?= lecture_state_pill($l) ?><?= $l['status'] === 'rejected' && $l['review_note'] ? '<span class="cell-sub" style="display: block;">' . e((string)$l['review_note']) . '</span>' : '' ?></td>
                        <td class="cell-sub"><?= e(lecture_counts($l)) ?></td>
                        <td class="actions">
                            <?php if ($mine && in_array($l['status'], ['pending', 'rejected'], true)): ?>
                                <form method="post" action="lectures.php" class="inline-form" onsubmit="return confirm('Delete this lecture here? The video stays on its host.');"><?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><input type="hidden" name="action" value="delete"><button type="submit" class="btn btn-sm btn-danger">Delete</button></form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
