<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Chapter.php';
require_once __DIR__ . '/../lib/Question.php';

Auth::require(AREA_QBANK);

// qbank/ai_questions.php is this same list limited to the questions the
// AI wrote: it sets $listSource before including this page, so the two
// keep every feature in step.
$listSource = $listSource ?? null;
$listPage   = $listSource === 'ai' ? 'ai_questions.php' : 'questions.php';
$sources    = ['manual' => 'Typed in', 'docx' => 'Word import', 'ai' => 'AI'];
$q_source   = $listSource ?? (isset($sources[$_GET['source'] ?? '']) ? (string)$_GET['source'] : '');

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

// Shared with the demo test, so "Try a demo test" draws from exactly the
// questions this list shows.
[$whereClause, $params] = Question::listWhere([
    'q' => $q_search, 'chapter_id' => $q_chapter, 'category' => $q_category, 'type' => $q_type,
    'difficulty' => $q_diff, 'visible' => $q_visible, 'problem' => $q_problem, 'source' => $q_source,
]);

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
    SELECT q.*, c.name AS chapter_name, p.content AS passage_content
      FROM questions q
      LEFT JOIN chapters c ON q.chapter_id = c.id
      LEFT JOIN passages p ON p.id = q.passage_id
     WHERE $whereClause
  ORDER BY q.$sortColumn $sortDir, q.id DESC
     LIMIT ? OFFSET ?
";
$questions = Db::all($sql, $qParams);

$chaptersList = Db::all("SELECT id, name, category FROM chapters ORDER BY sort_order, name");

$pageTitle = $listSource === 'ai' ? 'AI questions' : 'Questions';
$area = AREA_QBANK;
$navKey = $listSource === 'ai' ? 'ai-questions' : 'questions';
// Top right: a demo paper of random questions from the list as filtered.
$pageActions = '<form method="post" action="demo_test.php" class="demo-test-bar">' . csrf_field()
    . '<input type="hidden" name="list" value="' . ($listSource === 'ai' ? 'ai' : '') . '">'
    . '<input type="hidden" name="filters" value="' . e(http_build_query(array_diff_key($_GET, ['page' => 1, 'sort' => 1, 'dir' => 1]))) . '">'
    . '<span class="hint">25 random questions' . ($total > 0 ? ' from the ' . number_format($total) . ' listed' : '') . ', on the students\' test screen. Nothing is saved.</span>'
    . '<button type="submit" class="btn btn-primary"' . ($total === 0 ? ' disabled' : '') . '>Try a demo test</button></form>';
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
    <form method="get" action="<?= e($listPage) ?>" class="filter-form" style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: flex-end;">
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

      <?php if ($listSource === null): ?>
        <div class="form-group" style="margin-bottom: 0;">
          <label for="f-src" class="form-label">Came from</label>
          <select name="source" id="f-src" class="form-control">
            <option value="">Anywhere</option>
            <?php foreach ($sources as $s => $label): ?>
              <option value="<?= e($s) ?>" <?= $q_source === $s ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      <?php endif; ?>

      <div style="padding-bottom: 2px; margin-left: auto;">
        <button type="submit" class="btn btn-primary">Filter</button>
        <a href="<?= e($listPage) ?>" class="btn">Clear</a>
        <?php if ($listSource === 'ai'): ?>
          <a href="ai_studio.php" class="btn btn-primary" style="margin-left: var(--space-4);">+ Write more with AI</a>
        <?php else: ?>
          <a href="question_edit.php" class="btn btn-primary" style="margin-left: var(--space-4);">+ New Question</a>
        <?php endif; ?>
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
    <?php if ($listSource === 'ai'): ?><input type="hidden" name="list" value="ai"><?php endif; ?>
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
                <?php if ($listSource === null && ($q['source'] ?? '') === 'ai'): ?>
                  <span class="pill" style="margin-top: var(--space-1);">AI</span>
                <?php endif; ?>
                <?php if (($latexIssue = AiFixer::latexIssue($q, $katexFailures ??= AiFixer::katexFailures())) !== null): ?>
                  <span class="pill pill-danger" style="margin-top: var(--space-1);" title="<?= e($latexIssue) ?>">LaTeX error</span>
                <?php endif; ?>
                <?php /* The whole question with its key and solution, shown in a
                         window. A <template> keeps it inert, so fifty rows of
                         figures are not fetched until one is opened. */ ?>
                <button type="button" class="q-preview-open" data-id="<?= (int)$q['id'] ?>">Preview</button>
                <template class="q-preview-tpl" data-id="<?= (int)$q['id'] ?>"
                          data-title="#<?= (int)$q['id'] ?> · <?= e($q['question_type']) ?> · <?= e($q['chapter_name'] ?: '—') ?> · <?= e($q['difficulty']) ?><?= $q['is_active'] ? '' : ' · hidden' ?>">
                  <div class="q-preview-body">
                    <?php if (!empty($q['passage_content'])): ?>
                      <div class="q-preview-passage"><?= rich((string)$q['passage_content'], true) ?></div>
                    <?php endif; ?>
                    <div><?= rich((string)$q['question'], true) ?></div>
                    <?php if ($q['image']): ?>
                      <img src="<?= e(image_url($q['image'])) ?>" alt="Figure" class="q-preview-img">
                    <?php endif; ?>
                    <?php if ($q['question_type'] === 'numerical'): ?>
                      <p><span class="tag tag-ok">Answer</span> <?= e(rtrim(rtrim((string)$q['numerical_answer'], '0'), '.')) ?><?= (float)$q['numerical_tolerance'] > 0 ? ' ± ' . e(rtrim(rtrim((string)$q['numerical_tolerance'], '0'), '.')) : '' ?></p>
                    <?php else:
                      $keyNos = parse_options((string)$q['correct_options']); ?>
                      <ul class="review-options">
                        <?php for ($o = 1; $o <= MAX_OPTIONS; $o++):
                          $optText = trim((string)($q["option$o"] ?? ''));
                          $optImg = $q["option{$o}_image"] ?? null;
                          if ($optText === '' && !$optImg) continue; ?>
                          <li class="review-option <?= in_array($o, $keyNos, true) ? 'is-correct' : '' ?>">
                            <span class="opt-letter"><?= e(option_letter($o)) ?></span>
                            <span class="opt-body"><?= rich($optText, true) ?><?php if ($optImg): ?><img src="<?= e(image_url($optImg)) ?>" alt="Option <?= e(option_letter($o)) ?>" class="q-preview-img"><?php endif; ?></span>
                            <?php if (in_array($o, $keyNos, true)): ?><span class="opt-tags"><span class="tag tag-ok">Key</span></span><?php endif; ?>
                          </li>
                        <?php endfor; ?>
                      </ul>
                    <?php endif; ?>
                    <?php if (trim((string)$q['solution']) !== '' || $q['solution_image']): ?>
                      <div class="q-preview-solution">
                        <strong>Solution</strong>
                        <div><?= rich((string)$q['solution'], true) ?></div>
                        <?php if ($q['solution_image']): ?><img src="<?= e(image_url($q['solution_image'])) ?>" alt="Solution figure" class="q-preview-img"><?php endif; ?>
                      </div>
                    <?php endif; ?>
                  </div>
                </template>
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
                  <?php if ($listSource === 'ai'): ?><input type="hidden" name="list" value="ai"><?php endif; ?>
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
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/rich-text.js')) ?>"></script>
<dialog class="q-preview-dialog" id="q-preview-dialog" aria-labelledby="q-preview-title">
  <div class="q-preview-head">
    <span id="q-preview-title"></span>
    <button type="button" class="btn btn-sm" id="q-preview-close" aria-label="Close">&times;</button>
  </div>
  <div class="q-preview-scroll" id="q-preview-content"></div>
  <div class="q-preview-foot">
    <button type="button" class="btn btn-sm" id="q-preview-prev">&lsaquo; Previous</button>
    <a class="btn btn-sm btn-primary" id="q-preview-edit" href="#">Edit</a>
    <button type="button" class="btn btn-sm" id="q-preview-next">Next &rsaquo;</button>
  </div>
</dialog>
<script>
// Preview in a window: the row's template is copied in and its maths
// drawn then, so the list itself stays light. Previous and Next walk the
// rows of this page.
(function () {
    const dlg = document.getElementById('q-preview-dialog');
    const tpls = Array.from(document.querySelectorAll('.q-preview-tpl'));
    if (!dlg || !tpls.length) return;
    let at = -1;
    function show(i) {
        at = i;
        const t = tpls[i];
        const box = document.getElementById('q-preview-content');
        box.replaceChildren(t.content.cloneNode(true));
        document.getElementById('q-preview-title').textContent = t.dataset.title;
        document.getElementById('q-preview-edit').href = 'question_edit.php?id=' + t.dataset.id;
        document.getElementById('q-preview-prev').disabled = i === 0;
        document.getElementById('q-preview-next').disabled = i === tpls.length - 1;
        box.scrollTop = 0;
        if (window.RichText) window.RichText.math(box);
        if (!dlg.open) dlg.showModal();
    }
    document.querySelectorAll('.q-preview-open').forEach(function (b) {
        b.addEventListener('click', function () {
            show(tpls.findIndex(function (t) { return t.dataset.id === b.dataset.id; }));
        });
    });
    document.getElementById('q-preview-close').addEventListener('click', function () { dlg.close(); });
    document.getElementById('q-preview-prev').addEventListener('click', function () { if (at > 0) show(at - 1); });
    document.getElementById('q-preview-next').addEventListener('click', function () { if (at < tpls.length - 1) show(at + 1); });
    // A click on the dimmed page outside the window closes it.
    dlg.addEventListener('click', function (ev) { if (ev.target === dlg) dlg.close(); });
    dlg.addEventListener('keydown', function (ev) {
        if (ev.key === 'ArrowRight' && at < tpls.length - 1) show(at + 1);
        if (ev.key === 'ArrowLeft' && at > 0) show(at - 1);
    });
})();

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
