<?php

/**
 * Notices shown at the top of signed-in students' dashboards, to
 * everyone or to one batch.
 *
 * An admin kept to some branches (lib/Branch.php) posts only to a batch of
 * theirs, and sees and changes only those batches' notices; a notice to
 * everyone is for an admin of every branch.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);

$errors = [];
$batches = Student::batchOptions();
$limited = Branch::limited();
// A notice this admin may change: a batch of their branches, or any when they are kept to none.
$mine = static fn(int $id): bool => (bool)Db::value('SELECT 1 FROM announcements a LEFT JOIN batches b ON b.id = a.batch_id WHERE a.id = ?' . Branch::andIn('b'), [$id]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);

    if ($action === 'save') {
        $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 150);
        $exp   = trim((string)($_POST['expires_at'] ?? ''));
        $bid   = (int)($_POST['batch_id'] ?? 0);
        if ($title === '') {
            $errors[] = 'A notice needs a title.';
        } elseif (($bid > 0 && !isset($batches[$bid])) || ($bid <= 0 && $limited)) {
            $errors[] = 'Choose one of your batches.';
        } else {
            Db::insert('announcements', [
                'title'      => $title,
                'body'       => mb_substr(trim((string)($_POST['body'] ?? '')), 0, 4000) ?: null,
                'batch_id'   => $bid > 0 ? $bid : null,
                'expires_at' => $exp !== '' && strtotime($exp) ? date('Y-m-d H:i:s', strtotime($exp)) : null,
                'created_by' => Auth::user()['name'] ?? null,
            ]);
            flash('Notice posted.');
            redirect('admin/announcements.php');
        }
    } elseif ($action === 'toggle' && $id > 0 && $mine($id)) {
        Db::run('UPDATE announcements SET is_active = 1 - is_active WHERE id = ?', [$id]);
        redirect('admin/announcements.php');
    } elseif ($action === 'delete' && $id > 0 && $mine($id)) {
        Db::run('DELETE FROM announcements WHERE id = ?', [$id]);
        flash('Notice deleted.');
        redirect('admin/announcements.php');
    }
}

$rows = Db::all(
    'SELECT a.*, b.name AS batch_name FROM announcements a LEFT JOIN batches b ON b.id = a.batch_id WHERE 1=1' . Branch::andIn('b') . '
      ORDER BY a.created_at DESC LIMIT 100'
);

// The form is a window (1.93.0), open again with what was typed when its save came back refused.
$formOpen = $errors && ($_POST['action'] ?? '') === 'save';
$typed = $formOpen ? $_POST : [];

$pageTitle = 'Notices';
$area      = AREA_ADMIN;
$navKey    = 'announcements';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>
<div class="ps-head"><span class="grow"></span><a class="btn btn-primary" href="announcements.php?open=notice#pp-notice" data-pp="pp-notice">+ Post a notice</a></div>

<?= pp_open('notice', 'Post a notice', 'Shown on the dashboard of the students it is for, until you hide it or it runs out.', $formOpen, 'wide') ?>
        <form method="post" action="announcements.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
          <div class="pp-body">
            <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
            <div class="pp-grid">
                <div class="form-group">
                    <label class="form-label" for="a-title">Title</label>
                    <input type="text" id="a-title" name="title" class="form-control" maxlength="150" required
                           placeholder="Sunday mock moved to 11:00" value="<?= e((string)($typed['title'] ?? '')) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="a-batch">Who sees it</label>
                    <select id="a-batch" name="batch_id" class="form-control">
                        <?php if (!$limited): ?><option value="">Every signed-in student</option><?php endif; ?>
                        <?php foreach ($batches as $bid => $bname): ?>
                            <option value="<?= (int)$bid ?>"<?= (int)($typed['batch_id'] ?? 0) === (int)$bid ? ' selected' : '' ?>><?= e($bname) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="a-exp">Hide after (optional)</label>
                    <input type="datetime-local" id="a-exp" name="expires_at" class="form-control" value="<?= e((string)($typed['expires_at'] ?? '')) ?>">
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="a-body">Details (optional)</label>
                <textarea id="a-body" name="body" class="form-control" rows="4" maxlength="4000"><?= e((string)($typed['body'] ?? '')) ?></textarea>
            </div>
          </div>
          <div class="pp-foot"><a class="btn pp-close" href="announcements.php">Cancel</a><button type="submit" class="btn btn-primary">Post notice</button></div>
        </form>
<?= pp_close() ?>

<div class="panel">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Notice</th><th>For</th><th>Posted</th><th>Status</th><th class="actions">Actions</th></tr></thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="5"><div class="empty-state"><strong>No notices yet</strong>Post one above.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $a):
                $expired = $a['expires_at'] && strtotime($a['expires_at']) < time(); ?>
                <tr>
                    <td>
                        <div class="cell-main"><?= e($a['title']) ?></div>
                        <?php if ($a['body']): ?><div class="cell-sub"><?= e(mb_strimwidth($a['body'], 0, 120, '…')) ?></div><?php endif; ?>
                    </td>
                    <td><?= e($a['batch_name'] ?? 'Everyone') ?></td>
                    <td>
                        <div><?= e(fmt_datetime($a['created_at'])) ?></div>
                        <?php if ($a['expires_at']): ?><div class="cell-sub">until <?= e(fmt_datetime($a['expires_at'])) ?></div><?php endif; ?>
                    </td>
                    <td>
                        <?php if (!$a['is_active']): ?><span class="pill pill-warn">Hidden</span>
                        <?php elseif ($expired): ?><span class="pill">Expired</span>
                        <?php else: ?><span class="pill pill-ok">Showing</span><?php endif; ?>
                    </td>
                    <td class="actions">
                        <div class="actions-wrap">
                            <form method="post" action="announcements.php" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="toggle">
                                <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                                <button type="submit" class="btn btn-sm"><?= $a['is_active'] ? 'Hide' : 'Show' ?></button>
                            </form>
                            <form method="post" action="announcements.php" class="inline-form" onsubmit="return confirm('Delete this notice?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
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

<?php require __DIR__ . '/../includes/footer.php'; ?>
