<?php
/**
 * A teacher's notices to their own batches (lib/Teacher.php, Phase 1.3).
 * Each shows on the dashboards of that batch's students until its last
 * day. Notices to everyone stay the admin's (admin/announcements.php).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_TEACHER);

$me = Auth::user();
$tid = (int)$me['id'];
$errors = [];
$form = ['batch_id' => 0, 'title' => '', 'body' => '', 'expires' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'add') {
            $form = ['batch_id' => (int)($_POST['batch_id'] ?? 0), 'title' => (string)($_POST['title'] ?? ''),
                'body' => (string)($_POST['body'] ?? ''), 'expires' => trim((string)($_POST['expires'] ?? ''))];
            Teacher::addNotice($me, $form['batch_id'], $form['title'], $form['body'], $form['expires'] !== '' ? $form['expires'] : null);
            flash('Notice posted. The batch\'s students see it on their dashboard.');
            redirect('teacher/notices.php');
        }
        if ($action === 'remove') {
            Teacher::removeNotice($tid, (int)($_POST['id'] ?? 0));
            flash('Notice removed.');
            redirect('teacher/notices.php');
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$batches = array_filter(Batch::ofTeacher($tid), static fn($b) => (int)$b['is_active'] === 1);
$notices = Teacher::notices($tid);

// The form is a window (1.94.0), open again with what was typed when its save came back refused.
$formOpen = $errors && ($_POST['action'] ?? '') === 'add';

$pageTitle = 'Notices';
$area      = AREA_TEACHER;
$navKey    = 'teacher-notices';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<?php if ($batches): ?>
<?= pp_open('notice', 'A notice to one of your batches', 'Shown on the dashboard of the batch\'s students until its last day.', $formOpen, 'wide') ?>
            <form method="post" action="notices.php">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add">
              <div class="pp-body">
                <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
                <div class="pp-grid">
                    <div class="form-group">
                        <label class="form-label" for="n-batch">Batch</label>
                        <select id="n-batch" name="batch_id" class="form-control" required>
                            <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="n-title">Title</label>
                        <input type="text" id="n-title" name="title" class="form-control" maxlength="150" required placeholder="Test on Friday: Units and Dimensions" value="<?= e($form['title']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="n-exp">Last day <span class="cell-sub">optional</span></label>
                        <input type="date" id="n-exp" name="expires" class="form-control" min="<?= e(date('Y-m-d')) ?>" value="<?= e($form['expires']) ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="n-body">Message <span class="cell-sub">optional</span></label>
                    <textarea id="n-body" name="body" class="form-control" rows="4" maxlength="4000"><?= e($form['body']) ?></textarea>
                </div>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('teacher/notices.php')) ?>">Cancel</a><button type="submit" class="btn btn-primary">Post notice</button></div>
            </form>
<?= pp_close() ?>
<?php endif; ?>

<div class="panel">
    <div class="panel-head panel-head-split"><span>Your notices</span><?php if ($batches): ?><a class="btn btn-sm btn-primary" href="notices.php?open=notice#pp-notice" data-pp="pp-notice">+ Post a notice</a><?php else: ?><span class="cell-sub">You have no batch yet.</span><?php endif; ?></div>
    <?php if (!$notices): ?>
        <div class="panel-body"><span class="cell-sub">None yet.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Notice</th><th>Batch</th><th>Posted</th><th>Shown until</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($notices as $n):
                    $over = $n['expires_at'] && strtotime((string)$n['expires_at']) < time(); ?>
                    <tr>
                        <td class="cell-main"><?= e((string)$n['title']) ?><?php if ($n['body']): ?><span class="cell-sub" style="display: block; white-space: pre-wrap;"><?= e(mb_strimwidth((string)$n['body'], 0, 200, '…')) ?></span><?php endif; ?></td>
                        <td><?= e((string)($n['batch_name'] ?? '—')) ?></td>
                        <td><?= e(date('j M Y', (int)strtotime((string)$n['created_at']))) ?></td>
                        <td><?= $n['expires_at'] ? e(date('j M Y', (int)strtotime((string)$n['expires_at']))) . ($over ? ' <span class="pill">ended</span>' : '') : '<span class="cell-sub">Until removed</span>' ?></td>
                        <td class="actions">
                            <form method="post" action="notices.php" class="inline-form" onsubmit="return confirm('Remove this notice?');">
                                <?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger">Remove</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
