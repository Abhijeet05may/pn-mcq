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
// '1' any problem; 'aifix' a fix from the AI fixer waiting; 'aiflag' the
// AI doubts the answer or finds the question ambiguous.
$q_problem  = in_array($_GET['problem'] ?? '', ['1', 'aifix', 'aiflag'], true) ? (string)$_GET['problem'] : '';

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

if ($q_problem !== '') {
    // Asked for by name, so worth the full check rather than the
    // remembered one the dashboard counts from.
    $badIds = match ($q_problem) {
        'aifix'  => AiFixer::pendingQuestionIds(),
        'aiflag' => AiFixer::flaggedQuestionIds(),
        default  => Question::problemIds(true),
    };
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

// Narrowing a filter while on page 40 used to leave you on page 40 of
// a list that now has three, looking at "no questions". Land on the
// last page that exists instead.
if ($page > $totalPages) {
    $page   = $totalPages;
    $offset = ($page - 1) * $limit;
}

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

      <div class="form-group" style="margin-bottom: 0;">
        <label for="f-prob" class="form-label" style="color: var(--state-danger);">Has problem</label>
        <select name="problem" id="f-prob" class="form-control">
          <option value="">—</option>
          <option value="1" <?= $q_problem === '1' ? 'selected' : '' ?>>Any problem</option>
          <option value="aifix" <?= $q_problem === 'aifix' ? 'selected' : '' ?>>AI fix pending</option>
          <option value="aiflag" <?= $q_problem === 'aiflag' ? 'selected' : '' ?>>AI flagged</option>
        </select>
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
  <?php /*
    The tick boxes below belong to this form through their form=""
    attribute. They cannot sit inside it: each row already has a form
    of its own for its Delete button, and forms do not nest.
  */ ?>
  <form method="post" action="questions_bulk.php" id="bulk-form" class="panel-body"
        style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: center; border-bottom: 1px solid var(--border);">
    <?= csrf_field() ?>
    <input type="hidden" name="return" value="<?= e(http_build_query($_GET)) ?>">
    <strong id="bulk-count">0 selected</strong>
    <select name="action" id="bulk-action" class="form-control" style="width: auto;" required>
      <option value="">With selected…</option>
      <option value="hide">Hide from students</option>
      <option value="show">Show to students</option>
      <option value="easy">Set level: Easy</option>
      <option value="medium">Set level: Medium</option>
      <option value="hard">Set level: Hard</option>
      <option value="move">Move to another chapter</option>
      <option value="delete">Move to the recycle bin</option>
    </select>
    <select name="chapter_id" id="bulk-chapter" class="form-control" style="width: auto; display: none;">
      <option value="">Choose the chapter…</option>
      <?php foreach ($chaptersList as $ch): ?>
        <option value="<?= (int)$ch['id'] ?>"><?= e($ch['name']) ?> — <?= e($ch['category']) ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-primary" id="bulk-apply" disabled>Apply</button>
    <a href="trash.php" class="btn" style="margin-left: auto;">Recycle bin</a>
  </form>

  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr>
          <th style="width: 36px; text-align: center;">
            <input type="checkbox" id="bulk-all" aria-label="Select every question on this page">
          </th>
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
          <tr><td colspan="7" class="empty-state">No questions found matching your filters.</td></tr>
        <?php else: ?>
          <?php foreach ($questions as $q): ?>
            <tr>
              <td style="text-align: center;">
                <input type="checkbox" class="bulk-cb" name="ids[]" value="<?= (int)$q['id'] ?>" form="bulk-form"
                       aria-label="Select question <?= (int)$q['id'] ?>">
              </td>
              <td class="num">#<?= $q['id'] ?></td>
              <td><span class="pill pill-type-<?= e($q['question_type']) ?>"><?= e($q['question_type']) ?></span></td>
              <td>
                <div style="max-height: 2.8em; overflow: hidden; text-overflow: ellipsis; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; line-height: 1.4;">
                  <?= e(RichText::plain($q['question'])) ?>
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
                <form method="post" action="question_delete.php" style="display: inline-block; margin-left: 8px;" onsubmit="return confirm('Move this question to the recycle bin?');">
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
  <?php if ($totalPages > 1):
    $pageLink = static function (int $p): string {
        $qs = $_GET;
        $qs['page'] = $p;
        return '?' . http_build_query($qs);
    };
  ?>
    <div class="pager">
      <?php if ($page > 1): ?>
        <a class="btn btn-sm" href="<?= e($pageLink($page - 1)) ?>">&lsaquo; Previous</a>
      <?php endif; ?>

      <?php
      $prev = null;
      foreach (page_window($page, $totalPages) as $p):
        if ($prev !== null && $p > $prev + 1): ?>
          <span class="pager-gap">…</span>
        <?php endif; ?>
        <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>"
          href="<?= e($pageLink($p)) ?>"<?= $p === $page ? ' aria-current="page"' : '' ?>><?= $p ?></a>
      <?php $prev = $p;
      endforeach; ?>

      <?php if ($page < $totalPages): ?>
        <a class="btn btn-sm" href="<?= e($pageLink($page + 1)) ?>">Next &rsaquo;</a>
      <?php endif; ?>

      <?php
      $firstShown = ($page - 1) * $limit + 1;
      $lastShown  = min($page * $limit, $total);
      ?>
      <span class="pager-count">
        <?= number_format($firstShown) ?><?= $lastShown > $firstShown ? '–' . number_format($lastShown) : '' ?>
        of <?= number_format($total) ?> question<?= $total === 1 ? '' : 's' ?>
      </span>
    </div>
  <?php endif; ?>
</div>
<script>
// Bulk actions: count the ticks, show the chapter list only when it is
// needed, and ask before anything that removes questions from view.
document.addEventListener('DOMContentLoaded', function() {
    const form    = document.getElementById('bulk-form');
    const all     = document.getElementById('bulk-all');
    const boxes   = Array.from(document.querySelectorAll('.bulk-cb'));
    const count   = document.getElementById('bulk-count');
    const action  = document.getElementById('bulk-action');
    const chapter = document.getElementById('bulk-chapter');
    const apply   = document.getElementById('bulk-apply');
    if (!form) return;

    function refresh() {
        const n = boxes.filter(b => b.checked).length;
        count.textContent = n + ' selected';
        apply.disabled = n === 0;
        all.checked = n > 0 && n === boxes.length;
        all.indeterminate = n > 0 && n < boxes.length;
        chapter.style.display = action.value === 'move' ? '' : 'none';
        chapter.required = action.value === 'move';
    }
    all.addEventListener('change', () => { boxes.forEach(b => { b.checked = all.checked; }); refresh(); });
    boxes.forEach(b => b.addEventListener('change', refresh));
    action.addEventListener('change', refresh);

    form.addEventListener('submit', function(ev) {
        const n = boxes.filter(b => b.checked).length;
        const ask = {
            delete: 'Move ' + n + ' question(s) to the recycle bin?',
            hide:   'Hide ' + n + ' question(s) from students?',
            move:   'Move ' + n + ' question(s) to the chosen chapter?'
        }[action.value];
        if (ask && !confirm(ask)) ev.preventDefault();
    });
    refresh();
});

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
