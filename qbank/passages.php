<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $p = Db::one('SELECT image FROM passages WHERE id = ?', [$id]);
        if ($p) {
            if (!empty($p['image'])) {
                $path = APP_ROOT . '/' . ltrim($p['image'], '/');
                if (is_file($path) && str_starts_with(realpath($path) ?: '', realpath(UPLOAD_DIR) ?: UPLOAD_DIR)) {
                    @unlink($path);
                }
            }
            Db::run('DELETE FROM passages WHERE id = ?', [$id]);
            flash('Passage deleted. Any attached questions have been unlinked.', 'success');
        }
        redirect('qbank/passages.php');
    }
}

$passages = Db::all("
    SELECT p.*, c.name AS chapter_name, sj.name AS subject_name,
           (SELECT COUNT(*) FROM questions WHERE passage_id = p.id) AS q_count 
      FROM passages p
      LEFT JOIN chapters c ON p.chapter_id = c.id
      LEFT JOIN subjects sj ON sj.id = c.subject_id
     ORDER BY p.updated_at DESC
");

$pageTitle = 'Passages';
$area = AREA_QBANK;
$navKey = 'passages';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
  <div class="panel-body" style="padding-bottom: 0; display: flex; justify-content: flex-end; margin-bottom: var(--space-4);">
    <a href="passage_edit.php" class="btn btn-primary">+ New Passage</a>
  </div>
  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr>
          <th style="width: 60px;">ID</th>
          <th>Title / Content excerpt</th>
          <th style="width: 200px;">Chapter</th>
          <th style="width: 100px; text-align: center;">Questions</th>
          <th style="width: 150px; text-align: right;">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($passages)): ?>
          <tr><td colspan="5" class="empty-state">No passages found.</td></tr>
        <?php else: ?>
          <?php foreach ($passages as $p): ?>
            <tr>
              <td class="num">#<?= $p['id'] ?></td>
              <td>
                <strong style="display:block; margin-bottom: 4px;"><?= e($p['title'] ?: 'Untitled') ?></strong>
                <div style="font-size: 13px; color: var(--text-secondary); max-height: 2.8em; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical;">
                  <?= e(RichText::plain($p['content'])) ?>
                </div>
              </td>
              <td><?php if (Subject::many() && !empty($p['subject_name'])): ?><span class="pill"><?= e((string)$p['subject_name']) ?></span> <?php endif; ?><?= e($p['chapter_name'] ?: '—') ?></td>
              <td class="num" style="text-align: center;"><?= $p['q_count'] ?></td>
              <td class="actions">
                <a href="passage_edit.php?id=<?= $p['id'] ?>" class="btn">Edit</a>
                <form method="post" action="" style="display: inline-block; margin-left: 8px;" onsubmit="return confirm('Delete this passage? Attached questions will NOT be deleted, but they will be unlinked.');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= $p['id'] ?>">
                  <button type="submit" class="btn btn-danger">Del</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
