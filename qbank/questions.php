<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Chapter.php';
require_once __DIR__ . '/../lib/Question.php';

Auth::require(AREA_QBANK);

$q_search   = trim($_GET['q'] ?? '');
$q_chapter  = (int)($_GET['chapter_id'] ?? 0);
$q_category = trim($_GET['category'] ?? '');
$q_type     = trim($_GET['type'] ?? '');
$q_diff     = trim($_GET['difficulty'] ?? '');
$q_visible  = trim($_GET['visible'] ?? '');
$q_problem  = (int)($_GET['problem'] ?? 0);

$sortColumn = safe_sort($_GET['sort'] ?? 'updated_at', ['id', 'created_at', 'updated_at', 'difficulty', 'question_type'], 'updated_at');
$sortDir    = ($_GET['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 50;
$offset = ($page - 1) * $limit;

$where = ['1=1'];
$params = [];

if ($q_search !== '') {
    $where[] = '(q.question LIKE ? OR q.option1 LIKE ? OR q.option2 LIKE ? OR q.option3 LIKE ? OR q.option4 LIKE ?)';
    $like = '%' . $q_search . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
if ($q_chapter > 0) {
    $where[] = 'q.chapter_id = ?';
    $params[] = $q_chapter;
}
if ($q_category !== '') {
    $where[] = 'c.category = ?';
    $params[] = $q_category;
}
if ($q_type !== '') {
    $where[] = 'q.question_type = ?';
    $params[] = $q_type;
}
if ($q_diff !== '') {
    $where[] = 'q.difficulty = ?';
    $params[] = $q_diff;
}
if ($q_visible !== '') {
    $where[] = 'q.is_active = ?';
    $params[] = $q_visible === '1' ? 1 : 0;
}

if ($q_problem) {
    $badIds = [];
    
    // Missing files
    $allQ = Db::all("SELECT id, image, solution_image, option1_image, option2_image, option3_image, option4_image, option5_image, option6_image FROM questions");
    foreach ($allQ as $q) {
        $files = [
            $q['image'], $q['solution_image'],
            $q['option1_image'], $q['option2_image'], $q['option3_image'],
            $q['option4_image'], $q['option5_image'], $q['option6_image']
        ];
        foreach ($files as $f) {
            if ($f && !file_exists(APP_ROOT . '/' . $f)) {
                $badIds[] = $q['id'];
                break;
            }
        }
    }
    
    // Duplicates
    $dups = Db::all("
        SELECT id FROM questions 
        WHERE (chapter_id, fingerprint) IN (
            SELECT chapter_id, fingerprint 
            FROM questions 
            WHERE fingerprint IS NOT NULL AND fingerprint != ''
            GROUP BY chapter_id, fingerprint 
            HAVING COUNT(*) > 1
        )
    ");
    foreach ($dups as $d) {
        $badIds[] = $d['id'];
    }

    // Missing correct answer or option text
    $sqlErrors = Db::all("
        SELECT id FROM questions
        WHERE question_type != 'passage' AND (
            correct_options IS NULL OR correct_options = ''
            OR (options_in_figure = 0 AND (
                (FIND_IN_SET('1', correct_options) > 0 AND (option1 IS NULL OR option1 = '') AND (option1_image IS NULL OR option1_image = ''))
             OR (FIND_IN_SET('2', correct_options) > 0 AND (option2 IS NULL OR option2 = '') AND (option2_image IS NULL OR option2_image = ''))
             OR (FIND_IN_SET('3', correct_options) > 0 AND (option3 IS NULL OR option3 = '') AND (option3_image IS NULL OR option3_image = ''))
             OR (FIND_IN_SET('4', correct_options) > 0 AND (option4 IS NULL OR option4 = '') AND (option4_image IS NULL OR option4_image = ''))
             OR (FIND_IN_SET('5', correct_options) > 0 AND (option5 IS NULL OR option5 = '') AND (option5_image IS NULL OR option5_image = ''))
             OR (FIND_IN_SET('6', correct_options) > 0 AND (option6 IS NULL OR option6 = '') AND (option6_image IS NULL OR option6_image = ''))
            ))
        )
    ");
    foreach ($sqlErrors as $s) {
        $badIds[] = $s['id'];
    }

    $badIds = array_unique($badIds);
    if (empty($badIds)) {
        $where[] = '1=0';
    } else {
        $placeholders = implode(',', array_fill(0, count($badIds), '?'));
        $where[] = "q.id IN ($placeholders)";
        $params = array_merge($params, $badIds);
    }
}

$whereClause = implode(' AND ', $where);

$countRow = Db::one("
    SELECT COUNT(*) AS c 
      FROM questions q
      LEFT JOIN chapters c ON q.chapter_id = c.id
     WHERE $whereClause
", $params);
$total = (int)$countRow['c'];
$totalPages = max(1, (int)ceil($total / $limit));

$qParams = $params;
$qParams[] = $limit;
$qParams[] = $offset;

$sql = "
    SELECT q.*, c.name AS chapter_name 
      FROM questions q
      LEFT JOIN chapters c ON q.chapter_id = c.id
     WHERE $whereClause
  ORDER BY q.$sortColumn $sortDir, q.id DESC
     LIMIT ? OFFSET ?
";
$questions = Db::all($sql, $qParams);

$chaptersList = Db::all("SELECT id, name, category FROM chapters ORDER BY sort_order, name");

$pageTitle = 'Questions';
$area = AREA_QBANK;
$navKey = 'questions';
require __DIR__ . '/../includes/header.php';
?>

<?php if (isset($_SESSION['import_result'])): ?>
  <?php $res = $_SESSION['import_result']; unset($_SESSION['import_result']); ?>
  <div class="panel" style="margin-bottom: var(--space-6); background: var(--surface-sunken); border-color: var(--accent);">
    <div class="panel-head" style="background: var(--accent-soft); color: var(--accent); display: flex; gap: var(--space-4);">
      <strong>Import Complete</strong>
      <span><?= (int)($res['imported'] ?? 0) ?> imported</span>
      <span><?= (int)($res['skipped'] ?? 0) ?> skipped</span>
      <span><?= (int)($res['hidden'] ?? 0) ?> hidden</span>
      <?php if (!empty($res['lost'])): ?>
        <span style="color: var(--state-danger);"><?= (int)$res['lost'] ?> figures lost</span>
      <?php endif; ?>
    </div>
    <?php if (!empty($res['failures']) && is_array($res['failures'])): ?>
      <div class="panel-body">
        <ul style="margin: 0; padding-left: var(--space-5); color: var(--state-danger); font-family: monospace; font-size: 13px;">
          <?php foreach ($res['failures'] as $fail): ?>
            <li style="margin-bottom: 4px;">
              <strong>Question <?= (int)($fail['index'] ?? 0) ?>:</strong> <?= e($fail['reason'] ?? 'Unknown error') ?>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<div class="panel" style="margin-bottom: var(--space-6);">
  <div class="panel-body">
    <form method="get" action="questions.php" class="filter-form" style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: flex-end;">
      <div class="form-group" style="margin-bottom: 0;">
        <label for="f-q" class="form-label">Search</label>
        <input type="text" name="q" id="f-q" value="<?= e($q_search) ?>" class="form-control" placeholder="Keywords...">
      </div>
      
      <div class="form-group" style="margin-bottom: 0;">
        <label for="f-cat" class="form-label">Category</label>
        <select name="category" id="f-cat" class="form-control">
          <option value="">Any Category</option>
          <?php foreach (CATEGORIES as $cat): ?>
            <option value="<?= e($cat) ?>" <?= $q_category === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group" style="margin-bottom: 0;">
        <label for="f-chapter" class="form-label">Chapter</label>
        <select name="chapter_id" id="f-chapter" class="form-control">
          <option value="">Any Chapter</option>
          <?php foreach ($chaptersList as $ch): ?>
            <option value="<?= e((string)$ch['id']) ?>" data-category="<?= e($ch['category']) ?>" <?= $q_chapter === (int)$ch['id'] ? 'selected' : '' ?>><?= e($ch['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group" style="margin-bottom: 0;">
        <label for="f-type" class="form-label">Type</label>
        <select name="type" id="f-type" class="form-control">
          <option value="">Any Type</option>
          <option value="single" <?= $q_type === 'single' ? 'selected' : '' ?>>Single</option>
          <option value="multiple" <?= $q_type === 'multiple' ? 'selected' : '' ?>>Multiple</option>
          <option value="numerical" <?= $q_type === 'numerical' ? 'selected' : '' ?>>Numerical</option>
          <option value="passage" <?= $q_type === 'passage' ? 'selected' : '' ?>>Passage</option>
        </select>
      </div>

      <div class="form-group" style="margin-bottom: 0;">
        <label for="f-diff" class="form-label">Difficulty</label>
        <select name="difficulty" id="f-diff" class="form-control">
          <option value="">Any</option>
          <option value="easy" <?= $q_diff === 'easy' ? 'selected' : '' ?>>Easy</option>
          <option value="medium" <?= $q_diff === 'medium' ? 'selected' : '' ?>>Medium</option>
          <option value="hard" <?= $q_diff === 'hard' ? 'selected' : '' ?>>Hard</option>
        </select>
      </div>

      <div class="form-group" style="margin-bottom: 0;">
        <label for="f-vis" class="form-label">Status</label>
        <select name="visible" id="f-vis" class="form-control">
          <option value="">Any</option>
          <option value="1" <?= $q_visible === '1' ? 'selected' : '' ?>>Active</option>
          <option value="0" <?= $q_visible === '0' ? 'selected' : '' ?>>Hidden</option>
        </select>
      </div>

      <div class="form-group" style="margin-bottom: 0; padding-bottom: 8px;">
        <label style="display: flex; align-items: center; gap: var(--space-2); cursor: pointer;">
          <input type="checkbox" name="problem" value="1" <?= $q_problem ? 'checked' : '' ?>>
          <span class="form-label" style="margin: 0; color: var(--state-danger);">Has problem</span>
        </label>
      </div>

      <div style="padding-bottom: 2px; margin-left: auto;">
        <button type="submit" class="btn btn-primary">Filter</button>
        <a href="questions.php" class="btn">Clear</a>
        <a href="question_edit.php" class="btn btn-primary" style="margin-left: var(--space-4);">+ New Question</a>
      </div>
    </form>
  </div>
</div>

<div class="panel">
  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr>
          <th style="width: 60px;">ID</th>
          <th style="width: 100px;">Type</th>
          <th>Question</th>
          <th style="width: 200px;">Chapter</th>
          <th style="width: 100px;">Level</th>
          <th style="width: 150px; text-align: right;">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($questions)): ?>
          <tr><td colspan="6" class="empty-state">No questions found matching your filters.</td></tr>
        <?php else: ?>
          <?php foreach ($questions as $q): ?>
            <tr>
              <td class="num">#<?= $q['id'] ?></td>
              <td><span class="pill pill-type-<?= e($q['question_type']) ?>"><?= e($q['question_type']) ?></span></td>
              <td>
                <div style="max-height: 2.8em; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; line-height: 1.4;">
                  <?= e(strip_tags($q['question'])) ?>
                </div>
                <?php if ($q['image']): ?>
                  <div style="margin-top: var(--space-1);">
                    <img src="<?= e(image_url($q['image'])) ?>" style="max-height: 40px; border-radius: var(--radius); border: 1px solid var(--border);">
                  </div>
                <?php endif; ?>
              </td>
              <td><?= e($q['chapter_name'] ?: '—') ?></td>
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
        <?php endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($totalPages > 1): ?>
    <div style="padding: var(--space-4); border-top: 1px solid var(--border); display: flex; justify-content: center; gap: var(--space-2);">
      <?php for ($i = 1; $i <= $totalPages; $i++): ?>
        <?php
          $qs = $_GET;
          $qs['page'] = $i;
        ?>
        <a href="?<?= http_build_query($qs) ?>" class="btn <?= $i === $page ? 'btn-primary' : '' ?>"><?= $i ?></a>
      <?php endfor; ?>
    </div>
  <?php endif; ?>
</div>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const catSelect = document.getElementById('f-cat');
    const chSelect = document.getElementById('f-chapter');
    if (!catSelect || !chSelect) return;
    
    const chOptions = Array.from(chSelect.options);
    
    function filterChapters() {
        const selectedCat = catSelect.value;
        const currentSelectedCh = chSelect.value;
        
        // Remove all options except the first "Any Chapter"
        while (chSelect.options.length > 1) {
            chSelect.remove(1);
        }
        
        let stillHasCurrent = false;
        
        for (let i = 1; i < chOptions.length; i++) {
            const opt = chOptions[i];
            const optCat = opt.getAttribute('data-category');
            
            if (!selectedCat || optCat === selectedCat) {
                chSelect.add(opt.cloneNode(true));
                if (opt.value === currentSelectedCh) {
                    stillHasCurrent = true;
                }
            }
        }
        
        chSelect.value = stillHasCurrent ? currentSelectedCh : '';
    }
    
    catSelect.addEventListener('change', filterChapters);
    filterChapters();
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
