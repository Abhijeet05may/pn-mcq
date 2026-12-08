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
require_once __DIR__ . '/../includes/popup.php';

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
    $back = (int)($_POST['subject_id'] ?? 0);
    redirect('qbank/chapters.php?category=' . urlencode($category) . ($back > 0 && Subject::many() ? '&subject=' . $back : ''));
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

// A tab per subject (1.97.0): the course's chapters of one subject, or all.
// ?subject= also picks the subject a new chapter starts with (the Subjects page's "Add a chapter").
$subjectCounts = [];
foreach ($chapters as $ch) {
  $subjectCounts[(int)$ch['subject_id']] = ($subjectCounts[(int)$ch['subject_id']] ?? 0) + 1;
}
$subjectTabs = array_values(array_filter($subjects, static fn($sb) => (int)$sb['is_active'] === 1 || isset($subjectCounts[(int)$sb['id']])));
$activeSubject = $showSubjects ? (int)($_GET['subject'] ?? 0) : 0;
if ($activeSubject > 0 && !in_array($activeSubject, array_map(static fn($sb) => (int)$sb['id'], $subjectTabs), true)) {
  $activeSubject = 0;
}
$activeSubjectName = '';
foreach ($subjects as $sb) {
  if ((int)$sb['id'] === $activeSubject) {
    $activeSubjectName = (string)$sb['name'];
  }
}
$shownChapters = $activeSubject > 0 ? array_values(array_filter($chapters, static fn($ch) => (int)$ch['subject_id'] === $activeSubject)) : $chapters;
$newSubject = $activeSubject > 0 ? $activeSubject : Subject::DEFAULT_ID;
$keep = $activeSubject > 0 ? '&amp;subject=' . $activeSubject : '';

$pageTitle = 'Chapters';
$area      = AREA_QBANK;
$navKey    = 'chapters';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<style>
  .ch-subjects { display: flex; flex-wrap: wrap; gap: 6px; margin: var(--space-3) 0 var(--space-2); padding-top: var(--space-3); border-top: 1px solid var(--border); }
  .ch-subjects a { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border: 1px solid var(--border); border-radius: var(--radius-pill); color: var(--text-secondary); font-size: 14px; text-decoration: none; }
  .ch-subjects a:hover { border-color: var(--accent); color: var(--accent); }
  .ch-subjects a[aria-current="page"] { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); font-weight: 600; }
  .ch-subjects span { font-size: 12px; color: var(--text-muted); }
</style>

<div class="panel">
  <div class="panel-body">

    <div class="tab-row">
      <?php foreach (Course::names() as $cat): ?>
        <a class="btn <?= $cat === $activeCategory ? 'btn-primary' : '' ?>"
          href="?category=<?= urlencode($cat) ?><?= $keep ?>"><?= e($cat) ?></a>
      <?php endforeach; ?>
      <span style="flex: 1;"></span>
      <?php if (StaffAccess::allowsPage('admin/subjects.php')): ?><a class="btn" href="<?= e(url('admin/subjects.php')) ?>">Subjects</a><?php endif; ?>
      <a class="btn btn-primary" href="?category=<?= urlencode($activeCategory) ?><?= $keep ?>&amp;open=chapter#pp-chapter" data-pp="pp-chapter" id="btn-add">+ Add a chapter</a>
    </div>

    <?php if ($showSubjects): ?>
      <nav class="ch-subjects" aria-label="Subject">
        <a href="?category=<?= urlencode($activeCategory) ?>"<?= $activeSubject === 0 ? ' aria-current="page"' : '' ?>>All subjects <span><?= count($chapters) ?></span></a>
        <?php foreach ($subjectTabs as $sb): ?>
          <a href="?category=<?= urlencode($activeCategory) ?>&amp;subject=<?= (int)$sb['id'] ?>"<?= $activeSubject === (int)$sb['id'] ? ' aria-current="page"' : '' ?>><?= e($sb['name']) ?> <span><?= (int)($subjectCounts[(int)$sb['id']] ?? 0) ?></span></a>
        <?php endforeach; ?>
      </nav>
    <?php endif; ?>

    <p class="hint" style="margin-bottom: 0;">
      Turning off <em>Visible</em> keeps a chapter and its questions but takes
      it out of the student's list.
    </p>
  </div>
</div>

<?= pp_open('chapter', 'Add a chapter', 'A chapter of a course; its questions, topics and notes hang on it.', false, 'wide') ?>
    <form method="post" action="" id="chapter-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" id="edit-id" value="">
     <div class="pp-body">
      <div class="pp-grid">
      <div class="form-group">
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
              <option value="<?= (int)$sub['id'] ?>"<?= (int)$sub['id'] === $newSubject ? ' selected' : '' ?>>
                <?= e($sub['name']) ?><?= $sub['is_active'] ? '' : ' (switched off)' ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
      <?php endif; ?>

      <div class="form-group">
        <label class="form-label" for="edit-sort">Order</label>
        <input type="number" id="edit-sort" name="sort_order" class="form-control" value="0">
      </div>
      </div>

      <label class="check-inline">
        <input type="checkbox" id="edit-visible" name="is_visible" value="1" checked>
        <span>Visible to students</span>
      </label>
     </div>
     <div class="pp-foot"><a class="btn pp-close" href="?category=<?= urlencode($activeCategory) ?><?= $keep ?>">Cancel</a><button type="submit" class="btn btn-primary" id="btn-save">Add chapter</button></div>
    </form>
<?= pp_close() ?>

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
        <?php if ($shownChapters === []): ?>
          <tr>
            <td colspan="8">
              <div class="empty-state">
                <strong>No <?= e($activeSubjectName !== '' ? $activeSubjectName . ' ' : '') ?>chapters in <?= e($activeCategory) ?> yet</strong>
                Press Add a chapter to add the first one, then add its questions.
              </div>
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($shownChapters as $ch):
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
                <?php if ($showSubjects && $activeSubject === 0): ?>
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
  // One window for adding and changing (1.94.0): Edit fills it from the row's
  // data and opens it; Add empties it first.
  (function() {
    var dlg = document.getElementById('pp-chapter');
    var form = document.getElementById('chapter-form');
    var save = document.getElementById('btn-save');
    var title = document.getElementById('pp-chapter-title');

    document.getElementById('btn-add').addEventListener('click', function() {
      form.reset();
      document.getElementById('edit-id').value = '';
      document.getElementById('edit-category').value = <?= json_encode($activeCategory) ?>;
      save.textContent = 'Add chapter';
      title.textContent = 'Add a chapter';
    });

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
        title.textContent = 'Change "' + d.name + '"';
        if (typeof dlg.showModal === 'function') {
          if (dlg.open) dlg.close();
          dlg.showModal();
        }
        document.getElementById('edit-name').focus();
      });
    });
  })();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>