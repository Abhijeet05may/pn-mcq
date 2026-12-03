<?php

/**
 * Chapters: list, add, rename, reorder, hide, delete.
 *
 * A chapter holding questions cannot be deleted. The foreign key is
 * ON DELETE RESTRICT, and orphaned questions are what the old app
 * produced by not having one.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  csrf_check();
  $action = $_POST['action'] ?? '';

  if ($action === 'save') {
    $category = (string)($_POST['category'] ?? '');

    try {
      Chapter::save([
        'name'       => $_POST['name'] ?? '',
        'category'   => $category,
        'is_visible' => !empty($_POST['is_visible']) ? 1 : 0,
        'sort_order' => (int)($_POST['sort_order'] ?? 0),
        'subject_id' => (int)($_POST['subject_id'] ?? 0),
      ], !empty($_POST['id']) ? (int)$_POST['id'] : null);

      flash('Chapter saved.', 'success');
    } catch (Throwable $e) {
      flash(error_text($e), 'error');
    }

    // Back to the tab the chapter belongs to, which is not
    // necessarily the tab it was added from.
    redirect('qbank/chapters.php?category=' . urlencode($category));
  }

  if ($action === 'delete') {
    try {
      Chapter::delete((int)($_POST['id'] ?? 0));
      flash('Chapter deleted.', 'success');
    } catch (Throwable $e) {
      flash(error_text($e), 'error');
    }
    redirect('qbank/chapters.php?category=' . urlencode((string)($_POST['category'] ?? '')));
  }
}

$activeCategory = $_GET['category'] ?? Course::first();
if (!Course::exists($activeCategory)) {
  $activeCategory = Course::first();
}

$chapters = Chapter::all($activeCategory);

// With one subject there is nothing to choose, and the screen stays as
// it always was. Every subject is listed once there is a choice, the
// switched-off ones too: a chapter already filed under one has to be
// able to keep it when it is edited.
$subjects     = Subject::all();
$showSubjects = count($subjects) > 1;

$pageTitle = 'Chapters';
$area      = AREA_QBANK;
$navKey    = 'chapters';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
  <div class="panel-body">

    <div class="tab-row">
      <?php foreach (Course::names() as $cat): ?>
        <a class="btn <?= $cat === $activeCategory ? 'btn-primary' : '' ?>"
          href="?category=<?= urlencode($cat) ?>"><?= e($cat) ?></a>
      <?php endforeach; ?>
    </div>

    <form method="post" action="" class="field-row" id="chapter-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" id="edit-id" value="">

      <div class="form-group grow-2">
        <label class="form-label" for="edit-name">Chapter name</label>
        <input type="text" id="edit-name" name="name" class="form-control" required>
      </div>

      <div class="form-group">
        <label class="form-label" for="edit-category">Category</label>
        <select id="edit-category" name="category" class="form-control" required>
          <?php foreach (Course::names() as $cat): ?>
            <option value="<?= e($cat) ?>" <?= $cat === $activeCategory ? 'selected' : '' ?>>
              <?= e($cat) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <?php if ($showSubjects): ?>
        <div class="form-group">
          <label class="form-label" for="edit-subject">Subject</label>
          <select id="edit-subject" name="subject_id" class="form-control" required>
            <?php foreach ($subjects as $sub): ?>
              <option value="<?= (int)$sub['id'] ?>">
                <?= e($sub['name']) ?><?= $sub['is_active'] ? '' : ' (switched off)' ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
      <?php endif; ?>

      <div class="form-group col-narrow">
        <label class="form-label" for="edit-sort">Order</label>
        <input type="number" id="edit-sort" name="sort_order" class="form-control" value="0">
      </div>

      <div class="form-group col-auto">
        <label class="form-label">Students</label>
        <label class="check-inline">
          <input type="checkbox" id="edit-visible" name="is_visible" value="1" checked>
          <span>Visible</span>
        </label>
      </div>

      <div class="form-group col-auto">
        <button type="submit" class="btn btn-primary" id="btn-save">Add chapter</button>
        <button type="button" class="btn is-hidden" id="btn-cancel">Cancel</button>
      </div>
    </form>

    <p class="hint">
      Turning off <em>Visible</em> keeps a chapter and its questions but takes
      it out of the student's list.
    </p>
  </div>
</div>

<div class="panel">
  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr>
          <th class="col-narrow">Order</th>
          <th>Name</th>
          <th class="cell-center">Single</th>
          <th class="cell-center">Multiple</th>
          <th class="cell-center">Numerical</th>
          <th class="cell-center">Passage</th>
          <th class="cell-center">Students</th>
          <th class="actions">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if ($chapters === []): ?>
          <tr>
            <td colspan="8">
              <div class="empty-state">
                <strong>No chapters in <?= e($activeCategory) ?></strong>
                Add one with the form above.
              </div>
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($chapters as $ch):
            $counts = [
              (int)($ch['count_single']    ?? 0),
              (int)($ch['count_multiple']  ?? 0),
              (int)($ch['count_numerical'] ?? 0),
              (int)($ch['count_passage']   ?? 0),
            ];
            $totalQ = array_sum($counts);
          ?>
            <tr>
              <td class="num"><?= (int)$ch['sort_order'] ?></td>
              <td class="cell-main">
                <?= e($ch['name']) ?>
                <?php if ($showSubjects): ?>
                  <span class="pill"><?= e($ch['subject_name'] ?? '—') ?></span>
                <?php endif; ?>
              </td>
              <?php foreach ($counts as $n): ?>
                <td class="num cell-center"><?= $n ?: '—' ?></td>
              <?php endforeach; ?>
              <td class="cell-center">
                <?php if ($ch['is_visible']): ?>
                  <span class="pill pill-ok">Visible</span>
                <?php else: ?>
                  <span class="pill pill-warn">Hidden</span>
                <?php endif; ?>
              </td>
              <td class="actions">
                <div class="actions-wrap">
                  <?php /* Data attributes rather than json_encode inside an
                          onclick: a chapter name containing a quote or a
                          backslash breaks the inline version, and it breaks
                          as a silent JavaScript error. */ ?>
                  <button type="button" class="btn btn-sm js-edit"
                    data-id="<?= (int)$ch['id'] ?>"
                    data-name="<?= e($ch['name']) ?>"
                    data-category="<?= e($ch['category']) ?>"
                    data-subject="<?= (int)($ch['subject_id'] ?? 1) ?>"
                    data-sort="<?= (int)$ch['sort_order'] ?>"
                    data-visible="<?= (int)$ch['is_visible'] ?>">Edit</button>
                  <a href="<?= e(url('qbank/topics.php?chapter=' . (int)$ch['id'])) ?>" class="btn btn-sm">Topics</a>

                  <?php if ($totalQ > 0): ?>
                    <span class="hint"><?= $totalQ ?> question<?= $totalQ === 1 ? '' : 's' ?></span>
                    <?php if (StaffAccess::allows('bank.publish')): ?><a href="<?= e(url('qbank/publish.php?id=' . (int)$ch['id'])) ?>" class="btn btn-sm">Publish</a><?php endif; ?>
                  <?php else: ?>
                    <form method="post" action="" class="inline-form"
                      onsubmit="return confirm('Delete this chapter?');">
                      <?= csrf_field() ?>
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="id" value="<?= (int)$ch['id'] ?>">
                      <input type="hidden" name="category" value="<?= e($activeCategory) ?>">
                      <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                    </form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
  (function() {
    var save = document.getElementById('btn-save');
    var cancel = document.getElementById('btn-cancel');

    document.querySelectorAll('.js-edit').forEach(function(btn) {
      btn.addEventListener('click', function() {
        var d = btn.dataset;
        document.getElementById('edit-id').value = d.id;
        document.getElementById('edit-name').value = d.name;
        document.getElementById('edit-category').value = d.category;
        var subject = document.getElementById('edit-subject');
        if (subject) subject.value = d.subject;
        document.getElementById('edit-sort').value = d.sort;
        document.getElementById('edit-visible').checked = d.visible === '1';

        save.textContent = 'Save changes';
        cancel.classList.remove('is-hidden');
        document.getElementById('edit-name').focus();
      });
    });

    cancel.addEventListener('click', function() {
      document.getElementById('chapter-form').reset();
      document.getElementById('edit-id').value = '';
      save.textContent = 'Add chapter';
      cancel.classList.add('is-hidden');
    });
  })();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>