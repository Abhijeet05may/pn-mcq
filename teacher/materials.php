<?php
/**
 * A teacher's study material (Phase 2.1, decision F26): notes, DPPs,
 * worksheets with their answer keys, syllabus and references for one of
 * their batches, filed by class, subject and chapter (lib/Notes.php). An upload waits
 * for an admin or an editor to approve it unless the teacher may publish
 * without review (Control access). The teacher sees why one was sent back.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('notes');
require_once __DIR__ . '/../includes/note_place.php';
require_once __DIR__ . '/../includes/popup.php';

$me = Auth::user();
$tid = (int)$me['id'];
$errors = [];
$direct = StaffAccess::allows('teach.publish');
$batches = array_filter(Batch::ofTeacher($tid), static fn($b) => (int)$b['is_active'] === 1);
$form = ['kind' => 'dpp', 'batch_id' => 0, 'place' => '', 'title' => '', 'description' => '', 'opens_at' => '', 'allow_download' => 0];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $errors[] = 'The file is larger than this server takes (' . Notes::size(Notes::maxBytes()) . '). Nothing was saved.';
    } else {
        csrf_check();
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'upload') {
                $form = array_merge($form, array_intersect_key($_POST, $form));
                if (!Teacher::hasBatch($tid, (int)$form['batch_id'])) {
                    throw new RuntimeException('Choose one of your batches.');
                }
                Notes::save(0, [
                    'place' => (string)$form['place'], 'title' => $form['title'], 'description' => $form['description'],
                    'allow_download' => !empty($_POST['allow_download']), 'is_active' => 1, 'sort_order' => 0,
                    'kind' => $form['kind'], 'batch_id' => (int)$form['batch_id'], 'opens_at' => $form['opens_at'],
                    'status' => $direct ? 'published' : 'pending', 'uploaded_by_id' => $tid,
                ], $_FILES, (string)$me['name']);
                StaffAudit::log('material.upload', (string)$form['title'] . ' (' . ($direct ? 'published' : 'waiting for review') . ')', [], $me);
                flash($direct ? 'Uploaded. The batch\'s students see it now (or from its time).' : 'Uploaded. It reaches the students once an admin or editor approves it.');
                redirect('teacher/materials.php');
            }
            if ($action === 'delete') {
                $n = Db::one('SELECT id, status, uploaded_by_id FROM notes WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
                if (!$n || (int)$n['uploaded_by_id'] !== $tid || $n['status'] === 'published') {
                    throw new RuntimeException('You can delete only your own uploads that are not yet approved.');
                }
                Notes::delete((int)$n['id']);
                StaffAudit::log('material.delete', 'note #' . (int)$n['id'], [], $me);
                flash('Deleted, with its file.');
                redirect('teacher/materials.php');
            }
        } catch (RuntimeException $e) {
            $errors[] = error_text($e);
        }
    }
}

$mine = Notes::byUploader($tid);
$tree = Notes::tree(true);
$whenInput = static fn(?string $t): string => $t ? date('Y-m-d\TH:i', (int)strtotime($t)) : '';
$statusPill = static fn(string $s): string => match ($s) {
    'published' => '<span class="pill pill-ok">Approved</span>',
    'pending'   => '<span class="pill pill-warn">Waiting for review</span>',
    default     => '<span class="pill">Sent back</span>',
};

// The upload form is a window (1.94.0), open again when it came back refused
// (a file too large for the server arrives with no action at all).
$formOpen = $errors && ($_POST['action'] ?? 'upload') === 'upload';
$canUpload = $batches && $tree;

$pageTitle = 'Study material';
$area      = AREA_TEACHER;
$navKey    = 'teacher-materials';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<?php if (!$batches): ?>
    <div class="notice">You have no batch yet, so there is nothing to upload for.</div>
<?php elseif (!$tree): ?>
    <div class="notice">There are no classes and subjects yet. Ask the admin or an editor to make them (Study material, Classes &amp; subjects).</div>
<?php endif; ?>

<?php if ($canUpload): ?>
<?= pp_open('material', 'Upload for one of your batches', $direct ? 'You publish without review.' : 'An admin or editor approves it before students see it.', $formOpen, 'xwide') ?>
            <form method="post" action="materials.php" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="upload">
              <div class="pp-body">
                <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
              <div class="pp-cols"><div class="pp-col">
                <div class="pp-grid">
                    <div class="form-group">
                        <label class="form-label" for="m-kind">Kind</label>
                        <?= note_kind_select('m-kind', (string)$form['kind']) ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="m-batch">Batch</label>
                        <select id="m-batch" name="batch_id" class="form-control" required>
                            <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>
                    <div class="form-group">
                        <label class="form-label" for="m-place">Where (class › subject › chapter)</label>
                        <?= note_place_select($tree, 'm-place', (string)$form['place']) ?>
                    </div>
                <div class="pp-grid">
                    <div class="form-group">
                        <label class="form-label" for="m-title">Title</label>
                        <input type="text" id="m-title" name="title" class="form-control" maxlength="160" required placeholder="DPP 4: Vectors" value="<?= e((string)$form['title']) ?>">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="m-opens">Show from <span class="cell-sub">optional</span></label>
                        <input type="datetime-local" id="m-opens" name="opens_at" class="form-control" value="<?= e($whenInput($form['opens_at'] ?: null)) ?>">
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="m-desc">About it <span class="cell-sub">optional</span></label>
                    <textarea id="m-desc" name="description" class="form-control" rows="3" maxlength="500"><?= e((string)$form['description']) ?></textarea>
                </div>
              </div><div class="pp-col">
                <div class="form-group">
                    <label class="form-label" for="m-file">File <span class="cell-sub">PDF, Word, PowerPoint, Excel or a picture, up to <?= e(Notes::size(Notes::maxBytes())) ?></span></label>
                    <input type="file" id="m-file" name="file" class="form-control" required accept=".pdf,.docx,.pptx,.xlsx,.jpg,.jpeg,.png,.webp">
                </div>
                <div class="form-group" data-note-key<?= $form['kind'] === 'worksheet' ? '' : ' hidden' ?>>
                    <label class="form-label" for="m-key">Answer key <span class="cell-sub">optional; shown with the worksheet</span></label>
                    <input type="file" id="m-key" name="key_file" class="form-control" accept=".pdf,.docx,.pptx,.xlsx,.jpg,.jpeg,.png,.webp">
                </div>
                <label class="check-inline"><input type="checkbox" name="allow_download" value="1" <?= !empty($form['allow_download']) ? 'checked' : '' ?>> <span>Students may download a PDF or picture (off: read on the site only)</span></label>
              </div></div>
              </div>
              <div class="pp-foot"><a class="btn pp-close" href="<?= e(url('teacher/materials.php')) ?>">Cancel</a><button type="submit" class="btn btn-primary">Upload</button></div>
            </form>
<?= pp_close() ?>
<?php endif; ?>

<div class="panel">
    <div class="panel-head panel-head-split"><span>Your uploads</span><?php if ($canUpload): ?><a class="btn btn-sm btn-primary" href="materials.php?open=material#pp-material" data-pp="pp-material">+ Upload</a><?php endif; ?></div>
    <?php if (!$mine): ?>
        <div class="panel-body"><span class="cell-sub">None yet.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>File</th><th>Batch</th><th>Status</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($mine as $n): ?>
                    <tr>
                        <td class="cell-main"><?= e((string)$n['title']) ?><span class="cell-sub" style="display: block;"><?= e(Notes::KINDS[$n['kind']] ?? 'Notes') ?><?= Notes::hasKey($n) ? ' + answer key' : '' ?> · <?= e($n['class_name'] . ' › ' . $n['subject_name'] . ' › ' . ($n['chapter_name'] ?? 'whole subject')) ?> · <?= e(date('j M Y', (int)strtotime((string)$n['created_at']))) ?></span></td>
                        <td><?= e((string)($n['batch_name'] ?? 'Everyone')) ?><?php if (!empty($n['opens_at']) && strtotime((string)$n['opens_at']) > time()): ?><span class="cell-sub" style="display: block;">from <?= e(fmt_datetime((string)$n['opens_at'])) ?></span><?php endif; ?></td>
                        <td><?= $statusPill((string)$n['status']) ?><?php if ($n['status'] === 'rejected' && $n['review_note']): ?><span class="cell-sub" style="display: block;">Why: <?= e((string)$n['review_note']) ?></span><?php endif; ?></td>
                        <td class="actions">
                            <a class="btn btn-sm" href="<?= e(url('teacher/material_file.php?id=' . (int)$n['id'])) ?>" target="_blank" rel="noopener">Open</a>
                            <?php if ($n['status'] !== 'published'): ?>
                                <form method="post" action="materials.php" class="inline-form" onsubmit="return confirm('Delete this upload and its file?');">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$n['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="hint" style="margin: var(--space-3) var(--space-4);">Sent back? Delete it, fix the file, and upload it again.</p>
    <?php endif; ?>
</div>

<script src="<?= e(asset_url('assets/js/note-form.js')) ?>" defer></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
