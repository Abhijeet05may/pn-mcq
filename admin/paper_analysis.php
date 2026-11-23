<?php

/**
 * One paper's questions as its sitters answered them: a mock paper (or a
 * practice pattern), question by question, from its closed papers only,
 * worked out now (ItemStats::forAttempts). Every paper counts here: each is
 * a sitting of this test. Counts only; no student is named, and an admin
 * kept to branches counts only their branches' students' papers.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/item_stats_view.php';

Auth::require(AREA_ADMIN);

$pattern = Db::one("SELECT * FROM exam_patterns WHERE id = ? AND mode <> 'teacher'", [(int)($_GET['pattern'] ?? 0)]);
if (!$pattern) {
    flash('That paper was not found.', 'error');
    redirect('admin/patterns.php');
}
$order = in_array($_GET['order'] ?? '', ['paper', 'right', 'weak'], true) ? (string)$_GET['order'] : 'doubt';

$attempts = Db::all("SELECT a.id, a.score, a.max_score FROM quiz_attempts a
                      WHERE a.pattern_id = ? AND a.status <> 'in_progress' AND a.mode <> 'daily'" . Branch::andStudentIn('a.student_id'),
    [(int)$pattern['id']]);
$stats = ItemStats::forAttempts(array_column($attempts, 'id'));

$questions = [];
if ($stats) {
    $ids = array_keys($stats);
    $in = implode(',', array_fill(0, count($ids), '?'));
    foreach (Db::all("SELECT * FROM questions WHERE id IN ($in)", $ids) as $q) {
        $questions[(int)$q['id']] = $q;
    }
}
// Where each question sat in the paper the most, for "paper order".
$position = [];
foreach (Db::all('SELECT aq.question_id, MIN(aq.q_order) AS o FROM attempt_questions aq JOIN quiz_attempts a ON a.id = aq.attempt_id
                   WHERE a.pattern_id = ? GROUP BY aq.question_id', [(int)$pattern['id']]) as $r) {
    $position[(int)$r['question_id']] = (int)$r['o'];
}
$right = static fn(array $s): float => (int)$s['sitters'] > 0 ? ((int)$s['correct'] + 0.5 * (int)$s['partial']) / (int)$s['sitters'] : 0.0;
uksort($stats, static function (int $a, int $b) use ($stats, $order, $right, $position): int {
    $sa = $stats[$a];
    $sb = $stats[$b];
    return match ($order) {
        'paper' => ($position[$a] ?? 0) <=> ($position[$b] ?? 0),
        'right' => $right($sa) <=> $right($sb),
        'weak'  => ($sa['discrimination'] ?? 9) <=> ($sb['discrimination'] ?? 9),
        default => ((int)$sb['key_doubt'] <=> (int)$sa['key_doubt']) ?: ($right($sa) <=> $right($sb)),
    } ?: ($a <=> $b);
});

$avg = $attempts ? array_sum(array_map(static fn($a) => (float)$a['max_score'] > 0 ? (float)$a['score'] / (float)$a['max_score'] : 0, $attempts)) / count($attempts) : 0;
$doubted = count(array_filter($stats, static fn($s) => $s['key_doubt']));
$canOpen = StaffAccess::allowsPage('qbank/question_edit.php');

$pageTitle = 'Questions of ' . $pattern['name'];
$area = AREA_ADMIN;
$navKey = 'patterns';
require __DIR__ . '/../includes/header.php';
$orderLink = static fn(string $o): string => '?' . http_build_query(['pattern' => (int)$pattern['id'], 'order' => $o === 'doubt' ? null : $o]);
?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="renderMathInElement(document.getElementById('pa-math'), { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false });"></script>
<div class="panel">
  <div class="panel-body" id="pa-math">
    <p><a href="<?= e(url('admin/patterns.php')) ?>">&larr; Exam patterns</a></p>
    <div class="stat-grid">
      <div class="stat-card"><div class="stat-val"><?= number_format(count($attempts)) ?></div><div class="stat-label">Papers closed</div></div>
      <div class="stat-card"><div class="stat-val"><?= (int)round($avg * 100) ?>%</div><div class="stat-label">Average share of marks</div></div>
      <div class="stat-card"><div class="stat-val"><?= count($stats) ?></div><div class="stat-label">Questions served</div></div>
      <div class="stat-card"><div class="stat-val"<?= $doubted ? ' style="color: var(--state-warning);"' : '' ?>><?= $doubted ?></div><div class="stat-label">Keys in doubt</div></div>
    </div>

    <?php if (!$stats): ?>
      <p class="empty-state">No closed paper of this pattern yet.</p>
    <?php else: ?>
      <nav class="tab-row" aria-label="Order">
        <?php foreach (['doubt' => 'Doubts first', 'right' => 'Hardest first', 'weak' => 'Least telling first', 'paper' => 'Paper order'] as $o => $label): ?>
          <a class="btn btn-sm<?= $order === $o ? ' btn-primary' : '' ?>" href="<?= e($orderLink($o)) ?>"<?= $order === $o ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
      </nav>
      <?php if (count($attempts) < ItemStats::MIN_SITTERS): ?>
        <p class="hint">Fewer than <?= ItemStats::MIN_SITTERS ?> papers: the figures are early, and no level or doubt about a key is given.</p>
      <?php endif; ?>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>ID</th><th>Question</th><th class="num">Sat</th><th class="num">Right</th><th class="num">Time</th><th class="num">Telling</th></tr></thead>
          <tbody>
            <?php foreach ($stats as $qid => $s):
              $q = $questions[$qid] ?? null;
              if (!$q) continue; ?>
              <tr>
                <td class="num"><?= $canOpen ? '<a href="' . e(url('qbank/question_edit.php?id=' . $qid)) . '">#' . $qid . '</a>' : '#' . $qid ?></td>
                <td>
                  <details>
                    <summary><?= e(mb_strimwidth(preg_replace('/\s+/u', ' ', RichText::plain((string)$q['question'])) ?? '', 0, 140, '…')) ?>
                      <?php if ($s['key_doubt']): ?> <span class="pill pill-danger">Key in doubt</span><?php endif; ?></summary>
                    <?= item_stats_box($q, $s, 'test') ?>
                  </details>
                </td>
                <td class="num"><?= (int)$s['sitters'] ?></td>
                <td class="num"><?= (int)round($right($s) * 100) ?>%</td>
                <td class="num"><?= $s['avg_time_sec'] !== null ? e(ItemStats::duration((int)$s['avg_time_sec'])) : '—' ?></td>
                <td class="num"><?= $s['discrimination'] !== null ? e(($s['discrimination'] > 0 ? '+' : '') . number_format((float)$s['discrimination'], 2)) : '—' ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
