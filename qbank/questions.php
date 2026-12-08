<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Chapter.php';
require_once __DIR__ . '/../lib/Question.php';

Auth::require(AREA_QBANK);
if (($listSource ?? '') === 'ai') {
    Features::guard('ai_generator');
}

// qbank/ai_questions.php is this same list limited to the questions the
// AI wrote: it sets $listSource before including this page, so the two
// keep every feature in step.
$listSource = $listSource ?? null;
$listPage   = $listSource === 'ai' ? 'ai_questions.php' : 'questions.php';
$sources    = ['manual' => 'Typed in', 'docx' => 'File import', 'ai' => 'AI'];
$q_source   = $listSource ?? (isset($sources[$_GET['source'] ?? '']) ? (string)$_GET['source'] : '');

$q_search   = trim($_GET['q'] ?? '');
$q_chapter  = (int)($_GET['chapter_id'] ?? 0);
// A subject (1.97.0), offered only once there is more than one.
$manySubjects = Subject::many();
$q_subject  = $manySubjects ? (int)($_GET['subject_id'] ?? 0) : 0;
$q_category = trim($_GET['category'] ?? '');
$q_type     = trim($_GET['type'] ?? '');
$q_diff     = trim($_GET['difficulty'] ?? '');
// A topic of the chosen chapter, or 'none' (migration 061); only with a chapter chosen.
$q_topic    = Question::topicReady() && $q_chapter > 0 && preg_match('/^(none|\d+)$/', (string)($_GET['topic'] ?? '')) ? (string)$_GET['topic'] : '';
// Checked or not (migration 062).
$q_verified = Question::verifyReady() && in_array($_GET['verified'] ?? '', ['yes', 'no', 'back'], true) ? (string)$_GET['verified'] : '';
$chapterTopics = Question::topicReady() && $q_chapter > 0 ? Topic::forChapter($q_chapter) : [];
$topicCounts = $chapterTopics ? Topic::questionCounts($q_chapter) : [];
$q_visible  = trim($_GET['visible'] ?? '');
// One import's questions: the link after a commit (lib/ImportBatch.php).
$q_import   = max(0, (int)($_GET['import'] ?? 0));
// What students' answers say (lib/ItemStats.php): a doubted key, a level the
// results disagree with, a question that hardly tells strong from weak.
$q_results  = ItemStats::ready() && in_array($_GET['results'] ?? '', ['doubt', 'level', 'weak', 'sat', 'unsat'], true) ? (string)$_GET['results'] : '';
// '1' any problem; 'aifix' a fix from the AI fixer waiting; 'aiflag' the
// AI doubts the answer or finds the question ambiguous; 'latex' maths that
// cannot be drawn (the red "LaTeX error" pill).
$q_problem  = in_array($_GET['problem'] ?? '', ['1', 'aifix', 'aiflag', 'latex'], true) ? (string)$_GET['problem'] : '';

$sortColumn = safe_sort($_GET['sort'] ?? 'updated_at', ['id', 'created_at', 'updated_at', 'difficulty', 'question_type'], 'updated_at');
$sortDir    = ($_GET['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 50;
$offset = ($page - 1) * $limit;

// Shared with the demo test, so "Try a demo test" draws from exactly the
// questions this list shows.
[$whereClause, $params] = Question::listWhere([
    'q' => $q_search, 'chapter_id' => $q_chapter, 'subject_id' => $q_subject, 'category' => $q_category, 'type' => $q_type,
    'difficulty' => $q_diff, 'visible' => $q_visible, 'problem' => $q_problem, 'source' => $q_source, 'topic' => $q_topic, 'verified' => $q_verified,
    'import' => $q_import, 'results' => $q_results,
]);

$countRow = Db::one("
    SELECT COUNT(*) AS c 
      FROM questions q
      LEFT JOIN chapters c ON q.chapter_id = c.id
     WHERE $whereClause
", $params);
$total = (int)$countRow['c'];
$totalPages = max(1, (int)ceil($total / $limit));

// With a chapter or an exam type chosen: how many questions at each level.
// Every other filter applies, but not the level itself, so all three stay
// in view whichever one is picked.
$levelCounts = null;
if ($q_chapter > 0 || $q_category !== '') {
    [$lw, $lp] = Question::listWhere([
        'q' => $q_search, 'chapter_id' => $q_chapter, 'subject_id' => $q_subject, 'category' => $q_category, 'type' => $q_type,
        'difficulty' => '', 'visible' => $q_visible, 'problem' => $q_problem, 'source' => $q_source, 'topic' => $q_topic, 'verified' => $q_verified,
        'import' => $q_import, 'results' => $q_results,
    ]);
    $levelCounts = ['easy' => 0, 'medium' => 0, 'hard' => 0];
    foreach (Db::all("SELECT q.difficulty, COUNT(*) AS n FROM questions q LEFT JOIN chapters c ON q.chapter_id = c.id
                       WHERE $lw GROUP BY q.difficulty", $lp) as $r) {
        $levelCounts[$r['difficulty']] = (int)$r['n'];
    }
    $levelScope = $q_chapter > 0
        ? (string)(Db::value('SELECT name FROM chapters WHERE id = ?', [$q_chapter]) ?? 'This chapter')
        : $q_category;
    $levelLink = static fn(string $d): string => $listPage . '?' . http_build_query(array_merge(array_diff_key($_GET, ['page' => 1]), ['difficulty' => $d]));
}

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
    SELECT q.*, c.name AS chapter_name, sj.name AS subject_name, p.content AS passage_content" . (Question::topicReady() ? ', tp.name AS topic_name' : '') . "
      FROM questions q
      LEFT JOIN chapters c ON q.chapter_id = c.id
      LEFT JOIN subjects sj ON sj.id = c.subject_id
      LEFT JOIN passages p ON p.id = q.passage_id
      " . (Question::topicReady() ? 'LEFT JOIN topics tp ON tp.id = q.topic_id' : '') . "
     WHERE $whereClause
  ORDER BY q.$sortColumn $sortDir, q.id DESC
     LIMIT ? OFFSET ?
";
$questions = Db::all($sql, $qParams);

// Questions on this page whose text an AI fix has changed (and that was
// not undone), for the "AI fixed" mark. A check that found nothing is
// stored as accepted with no fix, so it does not count.
$aiFixed = [];
if ($questions) {
    $pageIds = array_map(static fn($r) => (int)$r['id'], $questions);
    $rows = Db::all(
        "SELECT DISTINCT question_id FROM ai_fixes
          WHERE status IN ('accepted', 'edited', 'auto_applied') AND fixed IS NOT NULL
            AND question_id IN (" . implode(',', array_fill(0, count($pageIds), '?')) . ')',
        $pageIds
    );
    $aiFixed = array_flip(array_map('intval', array_column($rows, 'question_id')));
}
$itemStats = $questions ? ItemStats::of(array_column($questions, 'id')) : [];
require_once __DIR__ . '/../includes/item_stats_view.php';

$chaptersList = Subject::chapters();
require_once __DIR__ . '/../includes/chapter_options.php';

$importsWaiting = StaffAccess::allows('bank.edit') ? ImportBatch::waiting($q_chapter, $q_import) : [];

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

<?php // Imports that came in hidden: look through them, then show each in one press.
foreach ($importsWaiting as $w): ?>
  <div class="notice notice-warn" style="display: flex; gap: var(--space-3); flex-wrap: wrap; align-items: center;">
    <span style="flex: 1 1 280px; min-width: 0; overflow-wrap: anywhere;">
      <strong><?= e($w['filename']) ?></strong> (<?= e($w['chapter_name']) ?>, <?= e(fmt_datetime($w['created_at'])) ?>):
      <?= number_format($w['ready']) ?> question<?= $w['ready'] === 1 ? '' : 's' ?> hidden until checked<?= $w['held'] ? '. ' . number_format($w['held']) . ' more stay hidden: a figure is missing or a checker sent them back' : '' ?>.
    </span>
    <?php if ($q_import !== $w['id']): ?>
      <a class="btn" href="questions.php?<?= e(http_build_query(['chapter_id' => $w['chapter_id'], 'import' => $w['id']])) ?>">Look through them</a>
    <?php endif; ?>
    <form method="post" action="questions_bulk.php" style="margin: 0;"
          onsubmit="return confirm('Show these <?= (int)$w['ready'] ?> questions to students? Move any you do not want to the recycle bin first.');">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="show_import">
      <input type="hidden" name="import" value="<?= (int)$w['id'] ?>">
      <input type="hidden" name="return" value="<?= e(http_build_query($_GET)) ?>">
      <?php if ($listSource === 'ai'): ?><input type="hidden" name="list" value="ai"><?php endif; ?>
      <button type="submit" class="btn btn-primary">Show to students (<?= number_format($w['ready']) ?>)</button>
    </form>
  </div>
<?php endforeach; ?>
<?php if ($q_import > 0): ?>
  <p class="hint" style="margin-bottom: var(--space-3);">Only one import's questions are listed. <a href="<?= e($listPage . ($q_chapter > 0 ? '?chapter_id=' . $q_chapter : '')) ?>">List them all</a></p>
<?php endif; ?>

<?php if ($levelCounts !== null): ?>
  <section class="level-counts" aria-label="Questions by level">
    <div class="level-counts-title"><?= e($levelScope) ?><?= $q_type !== '' || $q_visible !== '' || $q_search !== '' || $q_problem !== '' || ($listSource === null && $q_source !== '') ? ' <span class="hint">· with the other filters applied</span>' : '' ?></div>
    <div class="stat-grid level-grid">
      <?php foreach (['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'] as $lv => $label): ?>
        <a class="stat-card level-card level-<?= $lv ?><?= $q_diff === $lv ? ' is-on' : '' ?>" href="<?= e($levelLink($lv)) ?>"<?= $q_diff === $lv ? ' aria-current="true"' : '' ?>>
          <div class="stat-val"><?= number_format($levelCounts[$lv]) ?></div>
          <div class="stat-label"><?= $label ?></div>
        </a>
      <?php endforeach; ?>
      <a class="stat-card level-card level-total<?= $q_diff === '' ? ' is-on' : '' ?>" href="<?= e($levelLink('')) ?>"<?= $q_diff === '' ? ' aria-current="true"' : '' ?>>
        <div class="stat-val"><?= number_format(array_sum($levelCounts)) ?></div>
        <div class="stat-label">Total questions</div>
      </a>
    </div>
  </section>
<?php endif; ?>

<?php
// The filters on a phone fold away behind one button (assets/css/admin.css,
// "Questions list on a phone"); it says how many are set.
$activeFilters = count(array_filter([$q_search, $q_subject ?: '', $q_category, $q_chapter ?: '', $q_topic, $q_type, $q_diff, $q_visible, $q_verified, $q_problem, $q_results,
    $listSource === null ? $q_source : ''], static fn($v): bool => (string)$v !== ''));
$newHref = $listSource === 'ai' ? 'ai_studio.php' : (StaffAccess::allows('bank.edit') ? 'question_edit.php' : '');
$newLabel = $listSource === 'ai' ? '+ Write more with AI' : '+ New Question';
?>
<div class="panel ql-filters" id="ql-filters" style="margin-bottom: var(--space-6);">
  <div class="panel-body">
    <div class="ql-phone-bar">
      <button type="button" class="btn ql-filter-toggle" aria-expanded="false" aria-controls="ql-filter-form">Filters<?= $activeFilters ? ' · ' . $activeFilters . ' on' : '' ?></button>
      <?php if ($activeFilters): ?><a href="<?= e($listPage) ?>" class="btn">Clear</a><?php endif; ?>
      <?php if ($newHref !== ''): ?><a href="<?= e($newHref) ?>" class="btn btn-primary ql-phone-new"><?= e($newLabel) ?></a><?php endif; ?>
    </div>
    <form method="get" action="<?= e($listPage) ?>" class="filter-form ql-filter-form" id="ql-filter-form">
      <?php if ($q_import > 0): ?><input type="hidden" name="import" value="<?= $q_import ?>"><?php endif; ?>
      <div class="form-group ql-wide" style="margin-bottom: 0;">
        <label for="f-q" class="form-label">Search</label>
        <input type="text" name="q" id="f-q" value="<?= e($q_search) ?>" class="form-control" placeholder="Keywords...">
      </div>
      
      <?php if ($manySubjects): ?>
      <div class="form-group" style="margin-bottom: 0;">
        <label for="f-subject" class="form-label">Subject</label>
        <select name="subject_id" id="f-subject" class="form-control">
          <option value="">Any subject</option>
          <?php foreach (Subject::options() as $sid => $sname): ?>
            <option value="<?= (int)$sid ?>" <?= $q_subject === (int)$sid ? 'selected' : '' ?>><?= e($sname) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>

      <div class="form-group" style="margin-bottom: 0;">
        <label for="f-cat" class="form-label">Category</label>
        <select name="category" id="f-cat" class="form-control">
          <option value="">Any Category</option>
          <?php foreach (Course::names() as $cat): ?>
            <option value="<?= e($cat) ?>" <?= $q_category === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group ql-wide" style="margin-bottom: 0;">
        <label for="f-chapter" class="form-label">Chapter</label>
        <select name="chapter_id" id="f-chapter" class="form-control">
          <option value="">Any Chapter</option>
          <?= chapter_options($chaptersList, $q_chapter, 'name') ?>
        </select>
      </div>

      <?php if ($chapterTopics): ?>
        <div class="form-group ql-wide" style="margin-bottom: 0;">
          <label for="f-topic" class="form-label">Topic</label>
          <select name="topic" id="f-topic" class="form-control">
            <option value="">Any topic</option>
            <?php foreach ($chapterTopics as $t): ?>
              <option value="<?= (int)$t['id'] ?>" <?= $q_topic === (string)$t['id'] ? 'selected' : '' ?>><?= e((string)$t['name']) ?> (<?= (int)($topicCounts[(int)$t['id']] ?? 0) ?>)</option>
            <?php endforeach; ?>
            <option value="none" <?= $q_topic === 'none' ? 'selected' : '' ?>>No topic yet (<?= (int)($topicCounts[0] ?? 0) ?>)</option>
          </select>
        </div>
      <?php endif; ?>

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

      <?php if (Question::verifyReady()): ?>
        <div class="form-group" style="margin-bottom: 0;">
          <label for="f-verified" class="form-label">Checked</label>
          <select name="verified" id="f-verified" class="form-control">
            <option value="">Any</option>
            <option value="yes" <?= $q_verified === 'yes' ? 'selected' : '' ?>>Verified</option>
            <option value="no" <?= $q_verified === 'no' ? 'selected' : '' ?>>Not checked yet</option>
            <option value="back" <?= $q_verified === 'back' ? 'selected' : '' ?>>Sent back</option>
          </select>
        </div>
      <?php endif; ?>

      <div class="form-group" style="margin-bottom: 0;">
        <label for="f-prob" class="form-label" style="color: var(--state-danger);">Has problem</label>
        <select name="problem" id="f-prob" class="form-control">
          <option value="">—</option>
          <option value="1" <?= $q_problem === '1' ? 'selected' : '' ?>>Any problem</option>
          <option value="aifix" <?= $q_problem === 'aifix' ? 'selected' : '' ?>>AI fix pending</option>
          <option value="aiflag" <?= $q_problem === 'aiflag' ? 'selected' : '' ?>>AI flagged</option>
          <option value="latex" <?= $q_problem === 'latex' ? 'selected' : '' ?>>LaTeX error</option>
        </select>
      </div>

      <?php if (ItemStats::ready()): ?>
        <div class="form-group ql-wide" style="margin-bottom: 0;">
          <label for="f-results" class="form-label">Students' results</label>
          <select name="results" id="f-results" class="form-control">
            <option value="">—</option>
            <option value="doubt" <?= $q_results === 'doubt' ? 'selected' : '' ?>>Key in doubt</option>
            <option value="level" <?= $q_results === 'level' ? 'selected' : '' ?>>Level differs from results</option>
            <option value="weak" <?= $q_results === 'weak' ? 'selected' : '' ?>>Hardly tells strong from weak</option>
            <option value="sat" <?= $q_results === 'sat' ? 'selected' : '' ?>>Sat at least once</option>
            <option value="unsat" <?= $q_results === 'unsat' ? 'selected' : '' ?>>Not sat yet</option>
          </select>
        </div>
      <?php endif; ?>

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

      <div class="ql-filter-actions">
        <button type="submit" class="btn btn-primary">Filter</button>
        <a href="<?= e($listPage) ?>" class="btn">Clear</a>
        <?php if ($listSource === 'ai'): ?>
          <a href="ai_studio.php" class="btn btn-primary ql-new">+ Write more with AI</a>
        <?php elseif (StaffAccess::allows('bank.edit')): ?>
          <a href="question_edit.php" class="btn btn-primary ql-new">+ New Question</a>
        <?php endif; ?>
      </div>
    </form>
    <?php if (ItemStats::ready()): $statsAt = ItemStats::refreshedAt(); ?>
      <form method="post" action="item_stats_refresh.php" class="hint ql-stats-form" style="margin-top: var(--space-3); display: flex; gap: var(--space-2); align-items: center; flex-wrap: wrap;">
        <?= csrf_field() ?>
        <input type="hidden" name="return" value="<?= e(http_build_query(array_diff_key($_GET, ['page' => 1]))) ?>">
        <?php if ($listSource === 'ai'): ?><input type="hidden" name="list" value="ai"><?php endif; ?>
        <span>Students' results <?= $statsAt ? 'worked out ' . e(fmt_datetime($statsAt)) : 'not worked out yet' ?>; again each night.</span>
        <?php if (ItemStats::mayRefresh()): ?><button type="submit" class="btn btn-sm">Work them out now</button><?php endif; ?>
      </form>
    <?php endif; ?>
  </div>
</div>

<script>
// On a phone the filters fold away behind "Filters"; without this script they simply show.
(function () {
  var box = document.getElementById('ql-filters');
  var btn = box && box.querySelector('.ql-filter-toggle');
  if (!btn) return;
  box.classList.add('js-ready');
  btn.addEventListener('click', function () {
    var open = box.classList.toggle('is-open');
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
  });
})();
</script>

<div class="panel">
  <?php /*
    The tick boxes below belong to this form through their form=""
    attribute. They cannot sit inside it: each row already has a form
    of its own for its Delete button, and forms do not nest.
  */ ?>
  <?php // Only what this account may do (lib/StaffAccess.php); questions_bulk.php checks again.
    $canEdit = StaffAccess::allows('bank.edit');
    $canDelete = StaffAccess::allows('bank.delete');
    $canAiFix = Features::visible('ai_fixer') && AiFixer::enabled() && StaffAccess::allows('ai.checker'); ?>
  <form method="post" action="questions_bulk.php" id="bulk-form" class="panel-body ql-bulk"
        <?= ($canEdit || $canDelete || $canAiFix) ? '' : 'hidden' ?>>
    <?= csrf_field() ?>
    <input type="hidden" name="return" value="<?= e(http_build_query($_GET)) ?>">
    <?php if ($listSource === 'ai'): ?><input type="hidden" name="list" value="ai"><?php endif; ?>
    <strong id="bulk-count">0 selected</strong>
    <select name="action" id="bulk-action" class="form-control" required>
      <option value="">With selected…</option>
      <?php if ($canEdit): ?>
        <option value="hide">Hide from students</option>
        <option value="show">Show to students</option>
        <option value="easy">Set level: Easy</option>
        <option value="medium">Set level: Medium</option>
        <option value="hard">Set level: Hard</option>
        <option value="move">Move to another chapter</option>
        <?php if ($chapterTopics): ?><option value="topic">Set the topic…</option><?php endif; ?>
      <?php endif; ?>
      <?php if ($canDelete): ?>
        <option value="delete">Move to the recycle bin</option>
      <?php endif; ?>
      <?php if ($canAiFix): ?>
        <option value="aifix">Fix with AI (up to <?= AiFixer::SELECT_MAX ?>)…</option>
      <?php endif; ?>
    </select>
    <select name="chapter_id" id="bulk-chapter" class="form-control" style="display: none;">
      <option value="">Choose the chapter…</option>
      <?= chapter_options($chaptersList) ?>
    </select>
    <?php if ($chapterTopics): ?>
      <select name="topic_id" id="bulk-topic" class="form-control" style="display: none;">
        <option value="">Choose the topic…</option>
        <?php foreach ($chapterTopics as $t): ?><option value="<?= (int)$t['id'] ?>"><?= e((string)$t['name']) ?></option><?php endforeach; ?>
        <option value="none">No topic</option>
      </select>
    <?php endif; ?>
    <button type="submit" class="btn btn-primary" id="bulk-apply" disabled>Apply</button>
    <?php if ($canDelete): ?><a href="trash.php" class="btn ql-trash">Recycle bin</a><?php endif; ?>
  </form>

  <div class="table-wrap ql-wrap">
    <table class="table ql-table">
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
          <tr class="ql-empty"><td colspan="7" class="empty-state">No questions found matching your filters.</td></tr>
        <?php else: ?>
          <?php foreach ($questions as $q): ?>
            <tr>
              <td class="ql-cb" style="text-align: center;">
                <input type="checkbox" class="bulk-cb" name="ids[]" value="<?= (int)$q['id'] ?>" form="bulk-form"
                       aria-label="Select question <?= (int)$q['id'] ?>">
              </td>
              <td class="num ql-id">#<?= $q['id'] ?></td>
              <td class="ql-type"><span class="pill pill-type-<?= e($q['question_type']) ?>"><?= e($q['question_type']) ?></span></td>
              <td class="ql-q">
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
                <?php if (isset($aiFixed[(int)$q['id']])): ?>
                  <a class="pill" style="margin-top: var(--space-1);" href="<?= e(url('qbank/question_history.php?id=' . (int)$q['id'])) ?>"
                     title="An AI fix changed this question. Open History to see or undo it.">AI fixed</a>
                <?php endif; ?>
                <?php if (!empty($q['verified_at'])): ?>
                  <span class="pill pill-ok" style="margin-top: var(--space-1);" title="Checked and passed by another person">Verified</span>
                <?php elseif (!empty($q['verify_note'])): ?>
                  <span class="pill pill-warn" style="margin-top: var(--space-1);" title="<?= e((string)$q['verify_note']) ?>">Sent back</span>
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
                    <?php if (ItemStats::ready()): ?><?= item_stats_box($q, $itemStats[(int)$q['id']] ?? null) ?><?php endif; ?>
                  </div>
                </template>
              </td>
              <td class="ql-ch"><?php if ($manySubjects && !empty($q['subject_name'])): ?><span class="pill ql-subject"><?= e((string)$q['subject_name']) ?></span> <?php endif; ?><?= e($q['chapter_name'] ?: '—') ?><?php if (!empty($q['topic_name'])): ?><span class="cell-sub" style="display: block;"><?= e((string)$q['topic_name']) ?></span><?php endif; ?></td>
              <td class="ql-lv">
                <span style="font-size: 13px; text-transform: capitalize; color: var(--text-secondary);"><?= e($q['difficulty']) ?></span>
                <?php if (!$q['is_active']): ?>
                  <span class="pill pill-warn" style="margin-top: var(--space-1);">Hidden</span>
                <?php endif; ?>
                <?php if ($st = $itemStats[(int)$q['id']] ?? null): ?>
                  <span class="cell-sub" style="display: block;" title="From students' first papers with it"><?= e(ItemStats::line($st)) ?></span>
                  <?php if ((int)$st['key_doubt']): ?><span class="pill pill-danger" style="margin-top: var(--space-1);" title="<?= e(ItemStats::doubtWords($st + ['question_type' => $q['question_type']])) ?>">Key in doubt</span><?php endif; ?>
                  <?php if ($st['level_hint'] !== null && $st['level_hint'] !== $q['difficulty']): ?><span class="cell-sub" style="display: block;">Plays <?= e((string)$st['level_hint']) ?></span><?php endif; ?>
                <?php endif; ?>
              </td>
              <td class="actions ql-act">
                <?php if ($canEdit): ?><a href="question_edit.php?id=<?= $q['id'] ?>" class="btn">Edit</a><?php endif; ?>
                <?php if ($canDelete): ?>
                <form method="post" action="question_delete.php" style="display: inline-block; margin-left: 8px;" onsubmit="return confirm('Move this question to the recycle bin?');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="id" value="<?= $q['id'] ?>">
                  <?php if ($listSource === 'ai'): ?><input type="hidden" name="list" value="ai"><?php endif; ?>
                  <button type="submit" class="btn btn-danger">Del</button>
                </form>
                <?php endif; ?>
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
  <div class="q-preview-scroll">
    <div id="q-preview-content"></div>
    <?php if (AiFixer::enabled()): ?>
    <section class="q-fix" id="q-fix" aria-labelledby="q-fix-title">
      <h3 id="q-fix-title">Fix with AI</h3>
      <label class="form-label" for="q-fix-note">What looks wrong? <span class="hint">(optional: the AI checks this first)</span></label>
      <textarea id="q-fix-note" class="form-control" rows="2" maxlength="500" placeholder="For example: option C should be 2√3, or the solution skips the last step"></textarea>
      <button type="button" class="btn btn-primary btn-sm" id="q-fix-go">Fix with AI</button>
      <div id="q-fix-result" aria-live="polite"></div>
    </section>
    <?php endif; ?>
  </div>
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
        resetFix();
        document.getElementById('q-preview-title').textContent = t.dataset.title;
        document.getElementById('q-preview-edit').href = 'question_edit.php?id=' + t.dataset.id;
        document.getElementById('q-preview-prev').disabled = i === 0;
        document.getElementById('q-preview-next').disabled = i === tpls.length - 1;
        box.parentNode.scrollTop = 0;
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
        // Arrows move between questions, except while typing the note.
        if (ev.target.tagName === 'TEXTAREA') return;
        if (ev.key === 'ArrowRight' && at < tpls.length - 1) show(at + 1);
        if (ev.key === 'ArrowLeft' && at > 0) show(at - 1);
    });

    // ---- Fix with AI: this one question, with the teacher's note ----------
    // The fix is recorded like any other (it also appears under AI fixes);
    // accepting it here writes it with a revision, then the page reloads
    // and opens this question again so the change can be seen.
    const csrf = <?= json_encode(csrf_token()) ?>;
    const fixGo = document.getElementById('q-fix-go');
    const fixNote = document.getElementById('q-fix-note');
    const fixOut = document.getElementById('q-fix-result');
    function resetFix() {
        if (!fixGo) return;
        busy(false);
        fixNote.value = '';
        fixOut.replaceChildren();
    }
    function esc(s) { return window.RichText ? window.RichText.esc(String(s)) : String(s); }
    function post(data) {
        const fd = new FormData();
        fd.append('_csrf', csrf);
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        return fetch('ai_fix_one.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .catch(function () { return { ok: false, error: 'Could not reach the server.' }; });
    }
    function act(action, fixId, qid) {
        fixOut.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
        post({ action: action, fix_id: fixId }).then(function (r) {
            if (!r.ok) { fixOut.insertAdjacentHTML('beforeend', '<p class="q-fix-bad">' + esc(r.error) + '</p>'); return; }
            if (action === 'reject') {
                fixOut.innerHTML = '<p class="hint">Rejected. The question is unchanged.</p>';
                return;
            }
            try { sessionStorage.setItem('pnq_reopen_preview', qid); } catch (e) { }
            location.reload();
        });
    }
    // While the AI works: a busy button, a moving bar and the seconds
    // so far, so it is plain the click did something. The server makes
    // one call, so there are no real stages to show; the clock is honest.
    let waitTimer = null;
    function busy(on) {
        clearInterval(waitTimer);
        fixGo.disabled = on;
        fixNote.disabled = on;
        fixGo.innerHTML = on ? '<span class="q-fix-spin" aria-hidden="true"></span> Working…' : 'Fix with AI';
        if (!on) return;
        const started = Date.now();
        fixOut.innerHTML = '<div class="q-fix-wait" role="status">'
            + '<span class="q-fix-spin q-fix-spin-lg" aria-hidden="true"></span>'
            + '<div><strong>The AI is checking this question…</strong>'
            + '<div class="hint">It reads the question, options, key and figures, solves it and looks for mistakes. Usually under a minute; when Google is slow it moves to a backup model, which can take up to 3 minutes.<br>'
            + 'Time so far: <span class="q-fix-secs">0 s</span></div></div></div>'
            + '<div class="q-fix-bar" aria-hidden="true"><i></i></div>';
        waitTimer = setInterval(function () {
            const el = fixOut.querySelector('.q-fix-secs');
            if (el) el.textContent = Math.round((Date.now() - started) / 1000) + ' s';
        }, 1000);
    }
    if (fixGo) fixGo.addEventListener('click', function () {
        const qid = tpls[at].dataset.id;
        busy(true);
        post({ question_id: qid, note: fixNote.value }).then(function (r) {
            busy(false);
            if (tpls[at].dataset.id !== qid) return;
            if (!r.ok) { fixOut.innerHTML = '<p class="q-fix-bad">' + esc(r.error) + '</p>'; return; }
            let h = '';
            if (!r.changes.length && r.issues.length === 0) {
                h += '<p class="q-fix-good">The AI found nothing to fix in this question.</p>';
            }
            if (r.issues.length) {
                h += '<ul class="q-fix-issues">' + r.issues.map(function (i) { return '<li>' + esc(i) + '</li>'; }).join('') + '</ul>';
            }
            if (r.ai_answer !== null) {
                h += '<p class="' + (r.agrees ? 'q-fix-good' : 'q-fix-bad') + '">AI\'s own answer: ' + esc(r.ai_answer)
                    + ' · key: ' + esc(r.key) + (r.agrees ? ' (they agree)' : ' (they differ: read the solution before using the AI\x27s answer)') + '</p>';
            }
            if (r.figure) {
                h += '<p class="q-fix-bad">' + esc(r.figure) + ' <a href="' + esc(r.review) + '">Draw a new figure on the AI fixes page</a>.</p>';
            }
            r.changes.forEach(function (c) {
                h += '<div class="q-fix-change"><div class="q-fix-label">' + esc(c.label) + ' · '
                    + (c.kind === 'fix' ? 'safe fix (LaTeX, wording, format)' : 'proposed rewrite') + '</div>'
                    + '<div class="q-fix-cols"><div><span class="hint">Now</span><div class="q-fix-text">' + c.before + '</div></div>'
                    + '<div><span class="hint">AI</span><div class="q-fix-text">' + c.after + '</div></div></div></div>';
            });
            if (r.proposal && r.reason) h += '<p class="hint">Why: ' + esc(r.reason) + '</p>';
            if (r.changes.length || r.issues.length || r.agrees === false) {
                h += '<div class="q-fix-actions">';
                if (r.fixes > 0) h += '<button type="button" class="btn btn-sm btn-primary" data-act="accept">Accept fixes</button>';
                if (r.proposal) h += '<button type="button" class="btn btn-sm btn-primary" data-act="accept_proposal">Accept proposal</button>';
                if (r.agrees === false && r.ai_answer !== null) h += '<button type="button" class="btn btn-sm" data-act="accept_key" data-confirm="Make ' + esc(r.ai_answer) + ' the answer key? Papers already sat keep their marks.">Use the AI\'s answer as the key</button>';
                if (r.changes.length) h += '<a class="btn btn-sm" href="' + esc(r.edit) + '">Edit then accept</a>';
                h += '<button type="button" class="btn btn-sm" data-act="reject">' + (r.changes.length ? 'Reject' : 'Close it') + '</button></div>';
                h += '<p class="hint">Also listed under AI fixes. The type, chapter and level are never changed by the AI, and the key only when you press its button.</p>';
            }
            fixOut.innerHTML = h;
            fixOut.querySelectorAll('[data-act]').forEach(function (b) {
                b.addEventListener('click', function () {
                    if (b.dataset.confirm && !confirm(b.dataset.confirm)) return;
                    act(b.dataset.act, r.fix_id, qid);
                });
            });
            if (window.RichText) window.RichText.math(fixOut);
        });
    });

    // Back from accepting a fix: open the same question again.
    try {
        const again = sessionStorage.getItem('pnq_reopen_preview');
        if (again) {
            sessionStorage.removeItem('pnq_reopen_preview');
            const i = tpls.findIndex(function (t) { return t.dataset.id === again; });
            if (i >= 0) window.addEventListener('load', function () { show(i); });
        }
    } catch (e) { }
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
        const topic = document.getElementById('bulk-topic');
        if (topic) { topic.style.display = action.value === 'topic' ? '' : 'none'; topic.required = action.value === 'topic'; }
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
    // The chapter list narrows to the course and subject chosen, keeping its subject headings (1.97.0).
    const catSelect = document.getElementById('f-cat');
    const subSelect = document.getElementById('f-subject');
    const chSelect = document.getElementById('f-chapter');
    if (!chSelect || (!catSelect && !subSelect)) return;

    function filterChapters() {
        const cat = catSelect ? catSelect.value : '';
        const sub = subSelect ? subSelect.value : '';
        let keep = false;
        chSelect.querySelectorAll('option').forEach(function (opt) {
            if (!opt.value) return;
            const show = (!cat || opt.dataset.category === cat) && (!sub || opt.dataset.subject === sub);
            opt.hidden = !show;
            opt.disabled = !show;
            if (show && opt.selected) keep = true;
        });
        chSelect.querySelectorAll('optgroup').forEach(function (g) { g.hidden = !g.querySelector('option:not([hidden])'); });
        if (!keep) chSelect.value = '';
    }

    if (catSelect) catSelect.addEventListener('change', filterChapters);
    if (subSelect) subSelect.addEventListener('change', filterChapters);
    filterChapters();
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
