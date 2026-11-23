<?php

/**
 * Challenges of a mock paper's keys (lib/KeyChallenge.php, decision F58),
 * by paper and question: how many, why, and the students' words, never
 * who sent them. Accept is marking the papers again (admin/rescore.php,
 * opened on that paper); reject needs a word, which the students read.
 * A class test's challenges are its teacher's, on the test's page.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

if (!KeyChallenge::ready()) {
    flash('Key challenges need the database update (migration 079) first.', 'error');
    redirect('admin/dashboard.php');
}
$view = ($_GET['view'] ?? '') === 'done' ? 'done' : 'open';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reject') {
    csrf_check();
    $ref = (int)($_POST['pattern'] ?? 0);
    $qid = (int)($_POST['question'] ?? 0);
    // Only a challenge this admin can see: one of their branches' papers.
    $mine = array_filter(KeyChallenge::grouped('pattern', $ref), static fn($c) => $c['question_id'] === $qid);
    try {
        if (!$mine) {
            throw new RuntimeException('Those challenges are not waiting any more.');
        }
        $n = KeyChallenge::decide('pattern', $ref, $qid, 'rejected', (string)($_POST['reply'] ?? ''));
        flash($n . ' challenge' . ($n === 1 ? '' : 's') . ' answered: the key stands.');
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
    }
    redirect('admin/challenges.php');
}

$list = KeyChallenge::grouped('pattern', null, $view === 'open');
$qs = $names = [];
if ($list) {
    $ids = array_values(array_unique(array_column($list, 'question_id')));
    foreach (Db::all('SELECT * FROM questions WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $r) {
        $qs[(int)$r['id']] = $r;
    }
    $refs = array_values(array_unique(array_column($list, 'ref')));
    foreach (Db::all('SELECT id, name, closes_at, challenge_hours FROM exam_patterns WHERE id IN (' . implode(',', array_fill(0, count($refs), '?')) . ')', $refs) as $p) {
        $names[(int)$p['id']] = $p;
    }
}

$pageTitle = 'Key challenges';
$area = AREA_ADMIN;
$navKey = 'challenges';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="document.querySelectorAll('.tt-math').forEach(function (el) { renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false }); });"></script>

<div class="panel">
  <div class="panel-body">
    <nav class="tab-row" aria-label="Which challenges">
      <a class="btn<?= $view === 'open' ? ' btn-primary' : '' ?>" href="<?= e(url('admin/challenges.php')) ?>"<?= $view === 'open' ? ' aria-current="page"' : '' ?>>Waiting</a>
      <a class="btn<?= $view === 'done' ? ' btn-primary' : '' ?>" href="<?= e(url('admin/challenges.php') . '?view=done') ?>"<?= $view === 'done' ? ' aria-current="page"' : '' ?>>Answered</a>
    </nav>
    <?php if (!$list): ?>
      <p class="empty-state"><?= $view === 'open' ? 'No challenge is waiting.' : 'No challenge has been answered yet.' ?></p>
    <?php endif; ?>
    <?php foreach ($list as $c):
      $q = $qs[$c['question_id']] ?? null;
      $p = $names[$c['ref']] ?? null;
      if (!$q) continue; ?>
      <article class="kc-card tt-math">
        <div class="kc-head">
          <strong><?= e($p['name'] ?? 'Mock paper #' . $c['ref']) ?></strong>
          <span class="hint">Question #<?= (int)$q['id'] ?> · key now <?= e(Rescore::words(Rescore::keyOf($q), (string)$q['question_type'])) ?></span>
          <?php if ($view === 'open' && $p && $p['closes_at']): $until = (int)strtotime((string)$p['closes_at']) + (int)$p['challenge_hours'] * 3600; ?>
            <span class="hint"> · window <?= $until > time() ? 'open until ' . e(fmt_datetime(date('Y-m-d H:i:s', $until))) : 'closed' ?></span>
          <?php endif; ?>
        </div>
        <div class="kc-question"><?= e(mb_strimwidth(preg_replace('/\s+/u', ' ', RichText::plain((string)$q['question'])) ?? '', 0, 220, '…')) ?></div>
        <p><strong><?= (int)$c['count'] ?> challenge<?= $c['count'] === 1 ? '' : 's' ?></strong>:
          <?= e(implode(', ', array_map(static fn($r, $n) => KeyChallenge::REASONS[$r] . ' (' . $n . ')', array_keys($c['reasons']), $c['reasons']))) ?>
          <?php if ($view === 'done'): ?> · <span class="pill <?= $c['status'] === 'accepted' ? 'pill-ok' : 'pill-warn' ?>"><?= $c['status'] === 'accepted' ? 'Accepted' : 'Rejected' ?></span> <?= e(fmt_datetime((string)$c['decided_at'])) ?><?php endif; ?>
        </p>
        <details><summary>What they wrote</summary><ul><?php foreach ($c['notes'] as $note): ?><li><?= e($note) ?></li><?php endforeach; ?></ul></details>
        <?php if ($view === 'done' && $c['reply']): ?><p class="hint">Answer: <?= e((string)$c['reply']) ?></p><?php endif; ?>
        <?php if ($view === 'open'): ?>
          <div class="kc-actions">
            <a class="btn btn-primary btn-sm" href="<?= e(url('admin/rescore.php') . '?' . http_build_query(['id' => (int)$q['id'], 'test' => 'pattern:' . $c['ref']])) ?>">Accept: mark the papers again…</a>
            <form method="post" action="<?= e(url('admin/challenges.php')) ?>" class="kc-reject">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="reject">
              <input type="hidden" name="pattern" value="<?= (int)$c['ref'] ?>">
              <input type="hidden" name="question" value="<?= (int)$q['id'] ?>">
              <label class="visually-hidden" for="kc-r-<?= (int)$c['ref'] ?>-<?= (int)$q['id'] ?>">Why the key stands</label>
              <input type="text" name="reply" id="kc-r-<?= (int)$c['ref'] ?>-<?= (int)$q['id'] ?>" class="form-control" maxlength="<?= KeyChallenge::NOTE_MAX ?>" required placeholder="Why the key stands (students read it)">
              <button type="submit" class="btn btn-sm">Reject</button>
            </form>
          </div>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
