<?php

/**
 * Every attempt, searchable and sortable.
 *
 * Admin only. An editor writes questions and never sees a student's
 * name, phone number or marks — that is the whole reason qbank/ and
 * admin/ are separate directories rather than separate menu items.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

// See admin/dashboard.php: abandoned papers are closed and marked here
// so the list below shows a score for them rather than a blank.
Attempt::expireStale();

$qSearch    = trim($_GET['q'] ?? '');
$qStatus    = trim($_GET['status'] ?? '');
$qMode      = trim($_GET['mode'] ?? '');
$qChapter   = (int)($_GET['chapter_id'] ?? 0);
// Papers with questions of one subject (1.98.0), offered once there is more than one.
$qSubject   = Subject::many() ? (int)($_GET['subject_id'] ?? 0) : 0;
// The course a paper was sat for (quiz_attempts.category), a known name only.
$qCourse    = Course::exists((string)($_GET['course'] ?? '')) ? (string)$_GET['course'] : '';
$qDateStart = trim($_GET['date_start'] ?? '');
$qDateEnd   = trim($_GET['date_end'] ?? '');
$qUi        = in_array($_GET['ui'] ?? '', ExamUi::MODES, true) ? $_GET['ui'] : '';
// From the Tests count on the Students page.
$qStudent   = (int)($_GET['student_id'] ?? 0);

$sortColumn = safe_sort(
  $_GET['sort'] ?? 'started_at',
  ['id', 'student_name', 'started_at', 'submitted_at', 'score', 'status', 'mode'],
  'started_at'
);
$sortDir = safe_dir($_GET['dir'] ?? 'desc');

$page   = max(1, (int)($_GET['page'] ?? 1));
$limit  = 50;
$offset = ($page - 1) * $limit;

// An admin kept to some branches sees only their students' papers (lib/Branch.php).
$where  = ['1=1' . Branch::andStudentIn('a.student_id')];
$params = [];

if ($qSearch !== '') {
  $where[] = '(a.student_name LIKE ? OR a.phone LIKE ? OR a.email LIKE ?)';
  $like = '%' . $qSearch . '%';
  array_push($params, $like, $like, $like);
}

if ($qStatus !== '') {
  if ($qStatus === 'expired') {
    // Two ways an attempt is expired: submit() closed it and wrote
    // the status, or nobody has been back to it since the clock ran
    // out. Filtering on only one of those hides half of them.
    $where[] = "(a.status = 'expired'
                     OR (a.status = 'in_progress'
                         AND a.deadline_at IS NOT NULL
                         AND a.deadline_at < NOW()))";
  } elseif ($qStatus === 'in_progress') {
    $where[] = "a.status = 'in_progress'
                    AND (a.deadline_at IS NULL OR a.deadline_at >= NOW())";
  } else {
    $where[]  = 'a.status = ?';
    $params[] = $qStatus;
  }
}

if ($qMode !== '') {
  $where[]  = 'a.mode = ?';
  $params[] = $qMode;
}
if ($qCourse !== '') {
  $where[]  = 'a.category = ?';
  $params[] = $qCourse;
}
if ($qSubject > 0) {
  $where[]  = 'EXISTS (SELECT 1 FROM attempt_questions sq JOIN questions sqq ON sqq.id = sq.question_id JOIN chapters sqc ON sqc.id = sqq.chapter_id WHERE sq.attempt_id = a.id AND sqc.subject_id = ?)';
  $params[] = $qSubject;
}
if ($qChapter > 0) {
  // A paper from several chapters counts under each of them.
  $where[]  = '(a.chapter_id = ? OR FIND_IN_SET(?, a.chapter_ids))';
  $params[] = $qChapter;
  $params[] = $qChapter;
}
if ($qDateStart !== '') {
  $where[]  = 'DATE(a.started_at) >= ?';
  $params[] = $qDateStart;
}
if ($qDateEnd !== '') {
  $where[]  = 'DATE(a.started_at) <= ?';
  $params[] = $qDateEnd;
}
if ($qStudent > 0) {
  $where[]  = 'a.student_id = ?';
  $params[] = $qStudent;
}
if ($qUi !== '') {
  $where[]  = 'a.ui_mode = ?';
  $params[] = $qUi;
}

$whereClause = implode(' AND ', $where);

$total      = (int)Db::value("SELECT COUNT(*) FROM quiz_attempts a WHERE $whereClause", $params);
$totalPages = max(1, (int)ceil($total / $limit));

$rowParams   = $params;
$rowParams[] = $limit;
$rowParams[] = $offset;

// $sortColumn and $sortDir are whitelisted above; nothing else here is
// interpolated.
$attempts = Db::all(
  "SELECT a.*, c.name AS chapter_name, p.name AS pattern_name, st.roll_no
       FROM quiz_attempts a
       LEFT JOIN chapters c       ON c.id = a.chapter_id
       LEFT JOIN exam_patterns p  ON p.id = a.pattern_id
       LEFT JOIN students st      ON st.id = a.student_id
      WHERE $whereClause
   ORDER BY a.$sortColumn $sortDir, a.id DESC
      LIMIT ? OFFSET ?",
  $rowParams
);

$chaptersList = Subject::chapters();
require_once __DIR__ . '/../includes/chapter_options.php';


/** A link that changes the sort without losing the filters. */
function sort_link(string $col, string $label, string $current, string $dir): string
{
  $qs = $_GET;
  $qs['sort'] = $col;
  $qs['dir']  = ($current === $col && $dir === 'asc') ? 'desc' : 'asc';

  // Re-sorting and staying on page seven shows a stretch of the
  // middle of a list nobody asked for.
  unset($qs['page']);

  $arrow = $current === $col ? ($dir === 'asc' ? ' ↑' : ' ↓') : '';
  return '<a class="sort-link" href="?' . e(http_build_query($qs)) . '">'
    . e($label) . $arrow . '</a>';
}


$pageTitle = 'Attempts';
$area      = AREA_ADMIN;
$navKey    = 'attempts';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
  <div class="panel-body">
    <form method="get" action="attempts.php" class="filter-bar">
      <div class="form-group">
        <label class="form-label" for="f-q">Search</label>
        <input type="text" name="q" id="f-q" class="form-control"
          value="<?= e($qSearch) ?>" placeholder="Name, phone or email">
      </div>

      <div class="form-group">
        <label class="form-label" for="f-status">Status</label>
        <select name="status" id="f-status" class="form-control">
          <option value="">Any</option>
          <option value="in_progress" <?= $qStatus === 'in_progress' ? 'selected' : '' ?>>In progress</option>
          <option value="submitted" <?= $qStatus === 'submitted'   ? 'selected' : '' ?>>Submitted</option>
          <option value="expired" <?= $qStatus === 'expired'     ? 'selected' : '' ?>>Expired</option>
        </select>
      </div>

      <div class="form-group">
        <label class="form-label" for="f-mode">Mode</label>
        <select name="mode" id="f-mode" class="form-control">
          <option value="">Any</option>
          <option value="practice" <?= $qMode === 'practice' ? 'selected' : '' ?>>Practice</option>
          <option value="mock" <?= $qMode === 'mock'     ? 'selected' : '' ?>>Mock</option>
        </select>
      </div>

      <?php if (count(Course::all()) > 1): ?>
      <div class="form-group">
        <label class="form-label" for="f-course">Course</label>
        <select name="course" id="f-course" class="form-control">
          <option value="">Any</option>
          <?php foreach (Course::all() as $co): ?>
            <option value="<?= e($co['name']) ?>" <?= $qCourse === $co['name'] ? 'selected' : '' ?>><?= e(Course::pickerLabel($co)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>

      <?php if (Subject::many()): ?>
      <div class="form-group">
        <label class="form-label" for="f-subject-filter">Subject</label>
        <select name="subject_id" id="f-subject-filter" class="form-control">
          <option value="">Any</option>
          <?php foreach (Subject::options() as $sbId => $sbName): ?>
            <option value="<?= (int)$sbId ?>" <?= $qSubject === (int)$sbId ? 'selected' : '' ?>><?= e($sbName) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>

      <div class="form-group">
        <label class="form-label" for="f-chapter">Chapter</label>
        <select name="chapter_id" id="f-chapter" class="form-control">
          <option value="">Any</option>
          <?= chapter_options($chaptersList, $qChapter) ?>
        </select>
      </div>

      <div class="form-group">
        <label class="form-label" for="f-ui">Test screen</label>
        <select name="ui" id="f-ui" class="form-control">
          <option value="">Any</option>
          <option value="modern" <?= $qUi === 'modern' ? 'selected' : '' ?>>Modern</option>
          <option value="exam_center" <?= $qUi === 'exam_center' ? 'selected' : '' ?>>Exam Center</option>
        </select>
      </div>

      <div class="form-group">
        <label class="form-label" for="f-ds">From</label>
        <input type="date" name="date_start" id="f-ds" class="form-control" value="<?= e($qDateStart) ?>">
      </div>

      <div class="form-group">
        <label class="form-label" for="f-de">To</label>
        <input type="date" name="date_end" id="f-de" class="form-control" value="<?= e($qDateEnd) ?>">
      </div>

      <div class="filter-actions">
        <?php if ($qStudent > 0): ?>
          <input type="hidden" name="student_id" value="<?= $qStudent ?>">
        <?php endif; ?>
        <button type="submit" class="btn btn-primary">Filter</button>
        <a href="attempts.php" class="btn">Clear</a>
      </div>
    </form>
  </div>
</div>

<div class="panel">
  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr>
          <th class="col-id"><?= sort_link('id', 'ID', $sortColumn, $sortDir) ?></th>
          <th><?= sort_link('student_name', 'Student', $sortColumn, $sortDir) ?></th>
          <th>Paper</th>
          <th><?= sort_link('score', 'Score', $sortColumn, $sortDir) ?></th>
          <th><?= sort_link('started_at', 'Started', $sortColumn, $sortDir) ?></th>
          <th><?= sort_link('status', 'Status', $sortColumn, $sortDir) ?></th>
          <th class="actions">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if ($attempts === []): ?>
          <tr>
            <td colspan="7">
              <div class="empty-state">
                <strong>No attempts found</strong>
                Nothing matches these filters.
              </div>
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($attempts as $a):
            $status   = $a['status'];
            $timeLeft = 0;

            // An attempt whose clock ran out while nobody was looking
            // still reads as in_progress in the table. Showing it as
            // submitted would be a lie, and the difference is exactly
            // what matters when a student rings up.
            if ($status === 'in_progress' && $a['deadline_at']) {
              $left = strtotime($a['deadline_at']) - time();
              if ($left <= 0) {
                $status = 'expired';
              } else {
                $timeLeft = $left;
              }
            }
          ?>
            <tr>
              <td class="num">#<?= (int)$a['id'] ?></td>

              <td>
                <div class="cell-main"><?= e($a['student_name']) ?></div>
                <div class="cell-sub">
                  <?php if (!empty($a['roll_no'])): ?>Roll <?= e($a['roll_no']) ?> · <?php endif; ?>
                  <?= e($a['phone'] ?: '—') ?> · <?= e($a['email'] ?: '—') ?>
                </div>
              </td>

              <td>
                <span class="pill"><?= e(ucfirst($a['mode'])) ?></span>
                <div class="cell-sub">
                  <?= e($a['mode'] === 'daily' ? 'Daily revision' : ($a['mode'] === 'group' ? Attempt::title($a) : ($a['mode'] === 'practice'
                    ? ($a['chapter_name'] ? Attempt::chapterLabel($a['chapter_name'], $a['chapter_ids'] ?? null) : '—')
                    : ($a['pattern_name'] ?? '—')))) ?>
                </div>
              </td>

              <td>
                <div class="cell-main num-strong">
                  <?= (float)$a['score'] ?> / <?= (float)$a['max_score'] ?>
                </div>
                <div class="cell-sub">
                  <span class="tally-correct"><?= (int)$a['correct_count'] ?></span> correct ·
                  <span class="tally-wrong"><?= (int)$a['wrong_count'] ?></span> wrong ·
                  <?= (int)$a['attempted_count'] ?> attempted
                </div>
              </td>

              <td>
                <div><?= e(fmt_datetime($a['started_at'])) ?></div>
                <?php if ($a['submitted_at']): ?>
                  <div class="cell-sub">Submitted <?= e(fmt_datetime($a['submitted_at'])) ?></div>
                <?php endif; ?>
              </td>

              <td>
                <?php if ($status === 'expired'): ?>
                  <span class="pill pill-warn">Expired</span>
                <?php elseif ($status === 'submitted'): ?>
                  <span class="pill pill-ok">Submitted</span>
                <?php else: ?>
                  <span class="pill pill-live">In progress</span>
                  <?php if ($timeLeft > 0): ?>
                    <div class="cell-sub"><?= (int)ceil($timeLeft / 60) ?> min left</div>
                  <?php endif; ?>
                <?php endif; ?>
              </td>

              <td class="actions">
                <div class="actions-wrap">
                  <a class="btn btn-sm" href="attempt_view.php?id=<?= (int)$a['id'] ?>">View</a>
                  <form method="post" action="attempt_delete.php" class="inline-form"
                    onsubmit="return confirm('Delete this attempt permanently? The paper and its answers go with it.');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>

  <?php if ($totalPages > 1): ?>
    <div class="pager">
      <?php
      $prev = null;
      foreach (page_window($page, $totalPages) as $p):
        if ($prev !== null && $p > $prev + 1): ?>
          <span class="pager-gap">…</span>
        <?php endif;
        $qs = $_GET;
        $qs['page'] = $p;
        ?>
        <a class="btn btn-sm <?= $p === $page ? 'btn-primary' : '' ?>"
          href="?<?= e(http_build_query($qs)) ?>"><?= $p ?></a>
      <?php $prev = $p;
      endforeach; ?>
      <span class="pager-count"><?= $total ?> attempt<?= $total === 1 ? '' : 's' ?></span>
    </div>
  <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>