<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Chapter.php';

Auth::require(AREA_QBANK);

$action = $_POST['action'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    
    if ($action === 'save') {
        try {
            Chapter::save([
                'name' => $_POST['name'] ?? '',
                'category' => $_POST['category'] ?? '',
                'is_visible' => !empty($_POST['is_visible']) ? 1 : 0,
                'sort_order' => (int)($_POST['sort_order'] ?? 0),
            ], !empty($_POST['id']) ? (int)$_POST['id'] : null);
            flash('Chapter saved.', 'success');
        } catch (Exception $e) {
            flash($e->getMessage(), 'error');
        }
        redirect('qbank/chapters.php?category=' . urlencode($_POST['category'] ?? ''));
    }
    
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            Chapter::delete($id);
            flash('Chapter deleted.', 'success');
        } catch (Exception $e) {
            flash($e->getMessage(), 'error');
        }
        redirect('qbank/chapters.php');
    }
}

$activeCategory = $_GET['category'] ?? CATEGORIES[0];
$chapters = Chapter::all($activeCategory);

$pageTitle = 'Chapters';
$area = AREA_QBANK;
$navKey = 'chapters';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel" style="margin-bottom: var(--space-6);">
  <div class="panel-body">
    <div style="display: flex; gap: var(--space-2); margin-bottom: var(--space-4); border-bottom: 1px solid var(--border); padding-bottom: var(--space-4);">
      <?php foreach (CATEGORIES as $cat): ?>
        <a href="?category=<?= urlencode($cat) ?>" class="btn <?= $cat === $activeCategory ? 'btn-primary' : '' ?>">
          <?= e($cat) ?>
        </a>
      <?php endforeach; ?>
    </div>

    <form method="post" action="" style="display: flex; gap: var(--space-3); align-items: flex-end; flex-wrap: wrap;">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" id="edit-id" value="">
      
      <div class="form-group" style="margin-bottom: 0; flex: 1; min-width: 200px;">
        <label for="edit-name" class="form-label">Chapter Name</label>
        <input type="text" name="name" id="edit-name" class="form-control" required>
      </div>
      
      <div class="form-group" style="margin-bottom: 0;">
        <label for="edit-category" class="form-label">Category</label>
        <select name="category" id="edit-category" class="form-control" required>
          <?php foreach (CATEGORIES as $cat): ?>
            <option value="<?= e($cat) ?>" <?= $cat === $activeCategory ? 'selected' : '' ?>><?= e($cat) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group" style="margin-bottom: 0; width: 80px;">
        <label for="edit-sort" class="form-label">Order</label>
        <input type="number" name="sort_order" id="edit-sort" class="form-control" value="0">
      </div>

      <div class="form-group" style="margin-bottom: 0; padding-bottom: 8px;">
        <label style="display: flex; align-items: center; gap: var(--space-2); cursor: pointer;">
          <input type="checkbox" name="is_visible" id="edit-visible" value="1" checked>
          <span class="form-label" style="margin: 0;">Visible</span>
        </label>
      </div>

      <div style="padding-bottom: 2px;">
        <button type="submit" class="btn btn-primary" id="btn-save">Add Chapter</button>
        <button type="button" class="btn" id="btn-cancel" style="display: none;" onclick="cancelEdit()">Cancel</button>
      </div>
    </form>
  </div>
</div>

<div class="panel">
  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr>
          <th style="width: 50px;">Order</th>
          <th>Name</th>
          <th style="width: 100px; text-align: center;">Single</th>
          <th style="width: 100px; text-align: center;">Multiple</th>
          <th style="width: 100px; text-align: center;">Numerical</th>
          <th style="width: 100px; text-align: center;">Passage</th>
          <th style="width: 100px; text-align: center;">Visible</th>
          <th style="width: 150px; text-align: right;">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($chapters)): ?>
          <tr><td colspan="8" class="empty-state">No chapters in this category.</td></tr>
        <?php else: ?>
          <?php foreach ($chapters as $ch): 
            $totalQ = (int)$ch['count_single'] + (int)$ch['count_multiple'] + (int)$ch['count_numerical'] + (int)$ch['count_passage'];
          ?>
            <tr>
              <td class="num"><?= e((string)$ch['sort_order']) ?></td>
              <td><strong><?= e($ch['name']) ?></strong></td>
              <td class="num" style="text-align: center;"><?= $ch['count_single'] ?: '-' ?></td>
              <td class="num" style="text-align: center;"><?= $ch['count_multiple'] ?: '-' ?></td>
              <td class="num" style="text-align: center;"><?= $ch['count_numerical'] ?: '-' ?></td>
              <td class="num" style="text-align: center;"><?= $ch['count_passage'] ?: '-' ?></td>
              <td style="text-align: center;">
                <?php if ($ch['is_visible']): ?>
                  <span class="pill" style="color: var(--state-success); border-color: var(--state-success);">Yes</span>
                <?php else: ?>
                  <span class="pill pill-warn">Hidden</span>
                <?php endif; ?>
              </td>
              <td class="actions">
                <button type="button" class="btn" onclick="editChapter(<?= e(json_encode($ch)) ?>)">Edit</button>
                
                <?php if ($totalQ > 0): ?>
                  <span class="hint" style="display:inline-block; margin-left: 8px;" title="<?= $totalQ ?> questions">Has Qs</span>
                <?php else: ?>
                  <form method="post" action="" style="display: inline-block; margin-left: 8px;" onsubmit="return confirm('Delete chapter?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= e((string)$ch['id']) ?>">
                    <button type="submit" class="btn btn-danger">Delete</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
function editChapter(ch) {
    document.getElementById('edit-id').value = ch.id;
    document.getElementById('edit-name').value = ch.name;
    document.getElementById('edit-category').value = ch.category;
    document.getElementById('edit-sort').value = ch.sort_order;
    document.getElementById('edit-visible').checked = (ch.is_visible == 1);
    
    document.getElementById('btn-save').textContent = 'Save Changes';
    document.getElementById('btn-cancel').style.display = 'inline-flex';
    document.getElementById('edit-name').focus();
}

function cancelEdit() {
    document.getElementById('edit-id').value = '';
    document.getElementById('edit-name').value = '';
    document.getElementById('edit-category').value = '<?= e($activeCategory) ?>';
    document.getElementById('edit-sort').value = '0';
    document.getElementById('edit-visible').checked = true;
    
    document.getElementById('btn-save').textContent = 'Add Chapter';
    document.getElementById('btn-cancel').style.display = 'none';
}
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
