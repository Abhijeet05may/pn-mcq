<?php

/**
 * Chapter levels: how many Easy, Medium and Hard questions each chapter
 * of an exam type holds. Read only.
 *
 * The counts are of questions that can go into a paper. Switched-off
 * questions are left out of them but still mentioned, so the bank never
 * looks smaller than it is without saying why.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_QBANK);

$activeCategory = $_GET['category'] ?? Course::first();
if (!Course::exists($activeCategory)) {
  $activeCategory = Course::first();
}

$levels = ['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'];

$rows = Db::all(
  "SELECT c.id, c.name, c.is_visible, c.subject_id, s.name AS subject_name,
          SUM(q.is_active = 1 AND q.difficulty = 'easy')   AS easy,
          SUM(q.is_active = 1 AND q.difficulty = 'medium') AS medium,
          SUM(q.is_active = 1 AND q.difficulty = 'hard')   AS hard,
          SUM(q.is_active = 0)                             AS off_count
     FROM chapters c
     LEFT JOIN subjects s ON s.id = c.subject_id
     LEFT JOIN questions q ON q.chapter_id = c.id AND " . Question::bankSql('q') . "
    WHERE c.category = ?
    GROUP BY c.id
    ORDER BY c.sort_order, c.name",
  [$activeCategory]
);

$showSubjects = count(Subject::all()) > 1;
// One subject's chapters, or all (1.98.0); the totals follow what is shown.
$subjectCounts = [];
foreach ($rows as $r) {
  $subjectCounts[(int)$r['subject_id']] = ($subjectCounts[(int)$r['subject_id']] ?? 0) + 1;
}
$activeSubject = $showSubjects ? (int)($_GET['subject'] ?? 0) : 0;
if ($activeSubject > 0 && !isset($subjectCounts[$activeSubject]) && !isset(Subject::options()[$activeSubject])) {
  $activeSubject = 0;
}
$allRows = $rows;
if ($activeSubject > 0) {
  $rows = array_values(array_filter($rows, static fn($r) => (int)$r['subject_id'] === $activeSubject));
}

$totals = ['easy' => 0, 'medium' => 0, 'hard' => 0, 'off' => 0];
foreach ($rows as $r) {
  foreach ($levels as $key => $_) {
    $totals[$key] += (int)$r[$key];
  }
  $totals['off'] += (int)$r['off_count'];
}
$grandTotal = $totals['easy'] + $totals['medium'] + $totals['hard'];

$listUrl = static function (int $chapterId, array $extra): string {
  return url('qbank/questions.php?' . http_build_query(['chapter_id' => $chapterId] + $extra));
};

$pageTitle = 'Chapter levels';
$area      = AREA_QBANK;
$navKey    = 'chapter-levels';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
  <div class="panel-body">
    <div class="tab-row">
      <?php foreach (Course::names() as $cat): ?>
        <a class="btn <?= $cat === $activeCategory ? 'btn-primary' : '' ?>"
          href="?category=<?= urlencode($cat) ?><?= $activeSubject > 0 ? '&amp;subject=' . $activeSubject : '' ?>"><?= e($cat) ?></a>
      <?php endforeach; ?>
    </div>
    <?php if ($showSubjects): ?>
      <nav class="ch-subjects" aria-label="Subject">
        <a href="?category=<?= urlencode($activeCategory) ?>"<?= $activeSubject === 0 ? ' aria-current="page"' : '' ?>>All subjects <span><?= count($allRows) ?></span></a>
        <?php foreach (Subject::options() as $sbId => $sbName): ?>
          <a href="?category=<?= urlencode($activeCategory) ?>&amp;subject=<?= (int)$sbId ?>"<?= $activeSubject === (int)$sbId ? ' aria-current="page"' : '' ?>><?= e($sbName) ?> <span><?= (int)($subjectCounts[(int)$sbId] ?? 0) ?></span></a>
        <?php endforeach; ?>
      </nav>
    <?php endif; ?>
    <p class="hint">
      Questions that can go into a paper, by level. Click a number to list
      those questions. Switched-off questions are not counted; where a
      chapter has some, they are shown beside its total.
    </p>
  </div>
</div>

<div class="panel">
  <div class="table-wrap">
    <table class="table table-levels">
      <thead>
        <tr>
          <th>Chapter</th>
          <?php foreach ($levels as $label): ?>
            <th class="cell-center"><?= e($label) ?></th>
          <?php endforeach; ?>
          <th class="cell-center">Total</th>
        </tr>
      </thead>
      <tbody>
        <?php if ($rows === []): ?>
          <tr>
            <td colspan="5">
              <div class="empty-state">
                <strong>No chapters in <?= e($activeCategory) ?></strong>
                Add one under Chapters.
              </div>
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($rows as $r):
            $chapterId = (int)$r['id'];
            $off       = (int)$r['off_count'];
            $total     = (int)$r['easy'] + (int)$r['medium'] + (int)$r['hard'];
          ?>
            <tr>
              <td class="cell-main">
                <?= e($r['name']) ?>
                <?php if ($showSubjects && $activeSubject === 0): ?>
                  <span class="pill"><?= e($r['subject_name'] ?? '—') ?></span>
                <?php endif; ?>
                <?php if (!$r['is_visible']): ?>
                  <span class="pill pill-warn">Hidden from students</span>
                <?php endif; ?>
              </td>
              <?php foreach ($levels as $key => $_):
                $n = (int)$r[$key];
              ?>
                <td class="num cell-center">
                  <?php if ($n > 0): ?>
                    <a href="<?= e($listUrl($chapterId, ['difficulty' => $key, 'visible' => '1'])) ?>"><?= $n ?></a>
                  <?php else: ?>—<?php endif; ?>
                </td>
              <?php endforeach; ?>
              <td class="num cell-center level-total">
                <?php if ($total > 0): ?>
                  <a href="<?= e($listUrl($chapterId, ['visible' => '1'])) ?>"><?= $total ?></a>
                <?php else: ?>—<?php endif; ?>
                <?php if ($off > 0): ?>
                  <a class="hint level-off" href="<?= e($listUrl($chapterId, ['visible' => '0'])) ?>"
                    title="Switched off: kept in the bank but never put in a paper">+<?= $off ?> off</a>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
      <?php if ($rows !== []): ?>
        <tfoot>
          <tr>
            <td>Total (<?= count($rows) ?> chapter<?= count($rows) === 1 ? '' : 's' ?>)</td>
            <?php foreach ($levels as $key => $_): ?>
              <td class="num cell-center"><?= $totals[$key] ?: '—' ?></td>
            <?php endforeach; ?>
            <td class="num cell-center level-total">
              <?= $grandTotal ?: '—' ?>
              <?php if ($totals['off'] > 0): ?>
                <span class="hint level-off">+<?= $totals['off'] ?> off</span>
              <?php endif; ?>
            </td>
          </tr>
        </tfoot>
      <?php endif; ?>
    </table>
  </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
