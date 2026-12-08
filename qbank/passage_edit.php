<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Chapter.php';

Auth::require(AREA_QBANK);

$id = (int)($_GET['id'] ?? 0);
$p = $id ? Db::one('SELECT * FROM passages WHERE id = ?', [$id]) : [
    'id' => null, 'chapter_id' => null, 'category' => '', 
    'title' => '', 'content' => '', 'image' => null
];

if ($id && !$p) {
    flash('Passage not found.', 'error');
    redirect('qbank/passages.php');
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $p['title'] = trim($_POST['title'] ?? '');
    $p['content'] = normalize_latex($_POST['content'] ?? '');
    $p['chapter_id'] = !empty($_POST['chapter_id']) ? (int)$_POST['chapter_id'] : null;
    $p['category'] = trim($_POST['category'] ?? '');

    if ($p['content'] === '') {
        $errors[] = 'Passage content cannot be empty.';
    }

    if (empty($errors)) {
        $hasLatex = has_latex($p['content']) ? 1 : 0;
        
        $row = [
            'title' => $p['title'],
            'content' => $p['content'],
            'chapter_id' => $p['chapter_id'],
            'category' => $p['category'],
            'has_latex' => $hasLatex
        ];

        // Handle image
        if (!empty($_POST['remove_image']) && !empty($p['image'])) {
            $path = APP_ROOT . '/' . ltrim($p['image'], '/');
            if (is_file($path)) @unlink($path);
            $row['image'] = null;
        } elseif (!empty($_FILES['image']['name']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
            $tmp = $_FILES['image']['tmp_name'];
            if (filesize($tmp) <= 3 * 1024 * 1024) {
                $info = @getimagesize($tmp);
                if ($info) {
                    $ext = match ($info[2]) {
                        IMAGETYPE_JPEG => 'jpg',
                        IMAGETYPE_PNG  => 'png',
                        IMAGETYPE_GIF  => 'gif',
                        IMAGETYPE_WEBP => 'webp',
                        default => null
                    };
                    if ($ext) {
                        $dir = UPLOAD_DIR . '/passages';
                        if (!is_dir($dir)) @mkdir($dir, 0755, true);
                        $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                        if (move_uploaded_file($tmp, "$dir/$name")) {
                            if (!empty($p['image'])) {
                                $old = APP_ROOT . '/' . ltrim($p['image'], '/');
                                if (is_file($old)) @unlink($old);
                            }
                            $row['image'] = "uploads/passages/$name";
                        }
                    } else {
                        $errors[] = 'Only JPG, PNG, GIF and WEBP images are accepted.';
                    }
                } else {
                    $errors[] = 'File is not a valid image.';
                }
            } else {
                $errors[] = 'Image is larger than 3MB.';
            }
        }

        if (empty($errors)) {
            if ($id) {
                Db::update('passages', $row, 'id = ?', [$id]);
                // Saved AI explanations of its questions were written for the old passage.
                Ai::forgetPassage($id);
                flash('Passage updated.', 'success');
                redirect('qbank/passage_edit.php?id=' . $id);
            } else {
                $newId = Db::insert('passages', $row);
                flash('Passage created.', 'success');
                redirect('qbank/passage_edit.php?id=' . $newId);
            }
        }
    }
}

$chapters = Subject::chapters();
require_once __DIR__ . '/../includes/chapter_options.php';


// Attached questions
$questions = [];
if ($id) {
    $questions = Db::all("SELECT id, question_type, question, difficulty, is_active FROM questions WHERE passage_id = ? ORDER BY passage_order, id", [$id]);
}

$pageTitle = $id ? 'Edit Passage' : 'New Passage';
$area = AREA_QBANK;
$navKey = 'passages';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel" style="max-width: 900px; margin: 0 auto var(--space-6);">
  <div class="panel-body">
    
    <?php if ($errors): ?>
      <div class="notice notice-error" style="margin-bottom: var(--space-5);">
        <strong>Could not save:</strong>
        <ul style="margin: var(--space-2) 0 0 var(--space-4);">
          <?php foreach ($errors as $e): ?>
            <li><?= e($e) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <form method="post" action="" enctype="multipart/form-data">
      <?= csrf_field() ?>

      <div style="display: flex; gap: var(--space-4); flex-wrap: wrap; margin-bottom: var(--space-4);">
        <div class="form-group" style="flex: 2; min-width: 300px;">
          <label for="f-title" class="form-label">Title (Optional)</label>
          <input type="text" name="title" id="f-title" class="form-control" value="<?= e($p['title']) ?>" placeholder="Internal reference name">
        </div>

        <div class="form-group" style="flex: 1; min-width: 200px;">
          <label for="f-chap" class="form-label">Chapter</label>
          <select name="chapter_id" id="f-chap" class="form-control">
            <option value="">-- Optional --</option>
            <?= chapter_options($chapters, (int)($p['chapter_id'] ?? 0)) ?>
          </select>
        </div>

        <div class="form-group" style="flex: 1; min-width: 200px;">
          <label for="f-cat" class="form-label">Category</label>
          <select name="category" id="f-cat" class="form-control">
            <option value="">-- Optional --</option>
            <?php foreach (Course::names() as $cat): ?>
              <option value="<?= e($cat) ?>" <?= $p['category'] === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <div class="form-group">
        <label for="f-content" class="form-label">Passage Content</label>
        <textarea name="content" id="f-content" class="form-control katex-editor" rows="8" required><?= e($p['content']) ?></textarea>
        <div class="katex-preview" id="preview-content"></div>
      </div>

      <div class="form-group" style="background: var(--surface-sunken); padding: var(--space-3); border-radius: var(--radius); display: flex; align-items: center; gap: var(--space-4); flex-wrap: wrap;">
        <div style="flex: 1; min-width: 200px;">
          <label class="form-label">Passage Image (Optional)</label>
          <input type="file" name="image" class="form-control image-upload" accept=".jpg,.jpeg,.png,.gif,.webp" data-preview="img-preview-p">
          <?php if (!empty($p['image'])): ?>
            <div style="margin-top: var(--space-2);">
              <label style="cursor:pointer; color: var(--state-danger);">
                <input type="checkbox" name="remove_image" value="1"> Remove current image
              </label>
            </div>
          <?php endif; ?>
        </div>
        <div id="img-preview-p" style="width: 100px; height: 100px; border: 1px solid var(--border); background: var(--surface-page); display: flex; align-items: center; justify-content: center; overflow: hidden;">
          <?php if (!empty($p['image'])): ?>
            <img src="<?= e(image_url($p['image'])) ?>" style="max-width: 100%; max-height: 100%;">
          <?php else: ?>
            <span style="color: var(--text-faint); font-size: 12px;">No image</span>
          <?php endif; ?>
        </div>
      </div>

      <div style="border-top: 1px solid var(--border); padding-top: var(--space-4); margin-top: var(--space-4);">
        <button type="submit" class="btn btn-primary" style="font-size: 16px; padding: 12px 24px;">Save Passage</button>
        <a href="passages.php" class="btn" style="margin-left: var(--space-3);">Cancel</a>
      </div>
    </form>

  </div>
</div>

<?php if ($id): ?>
<div class="panel" style="max-width: 900px; margin: 0 auto var(--space-6);">
  <div class="panel-body">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-4);">
      <h3 style="margin: 0;">Attached Questions (<?= count($questions) ?>)</h3>
      <a href="question_edit.php?passage_id=<?= $id ?>" class="btn">+ Add Question</a>
    </div>

    <?php if (empty($questions)): ?>
      <p class="empty-state">No questions attached to this passage yet.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table class="table">
          <thead>
            <tr>
              <th style="width: 60px;">ID</th>
              <th>Question</th>
              <th style="width: 100px;">Level</th>
              <th style="width: 150px; text-align: right;">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($questions as $q): ?>
              <tr>
                <td class="num">#<?= $q['id'] ?></td>
                <td>
                  <div style="max-height: 2.8em; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; line-height: 1.4;">
                    <?= e(RichText::plain($q['question'])) ?>
                  </div>
                </td>
                <td>
                  <span style="font-size: 13px; text-transform: capitalize; color: var(--text-secondary);"><?= e($q['difficulty']) ?></span>
                  <?php if (!$q['is_active']): ?>
                    <span class="pill pill-warn" style="margin-top: var(--space-1);">Hidden</span>
                  <?php endif; ?>
                </td>
                <td class="actions">
                  <a href="question_edit.php?id=<?= $q['id'] ?>" class="btn">Edit</a>
                  <form method="post" action="question_delete.php" style="display: inline-block; margin-left: 8px;" onsubmit="return confirm('Delete this question?');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $q['id'] ?>">
                    <button type="submit" class="btn btn-danger">Del</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script src="<?= e(url('assets/js/qbank.js')) ?>"></script>

<style>
.katex-preview {
    margin-top: 8px;
    padding: 8px;
    background: var(--surface-page);
    border: 1px solid var(--border-strong);
    border-radius: var(--radius);
    min-height: 38px;
}
.katex-error {
    color: var(--state-danger);
    font-size: 13px;
    display: block;
    margin-top: 4px;
}
</style>

<?php require __DIR__ . '/../includes/footer.php'; ?>
