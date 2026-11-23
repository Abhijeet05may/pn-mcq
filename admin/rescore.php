<?php

/**
 * Mark closed papers again after a key is put right (lib/Rescore.php,
 * decisions F56–F57). The papers that carry the question are listed by
 * test, every one ticked to begin with; "Check" shows what would change and
 * writes nothing; "Mark them again" applies exactly what was checked, from
 * the session. Opened from a key challenge, accepting it is this.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/rescore_form.php';
require_once __DIR__ . '/../includes/item_stats_view.php';

Auth::require(AREA_ADMIN);

$qid = (int)($_REQUEST['id'] ?? 0);
$q = Question::find($qid);
if (!$q || !Rescore::ready()) {
    flash(Rescore::ready() ? 'That question was not found.' : 'Marking papers again needs the database update (migration 079) first.', 'error');
    redirect('admin/challenges.php');
}
$groups = Rescore::groups($qid);
// Opened from a challenge: that test only to begin with, and accepting it.
$test = (string)($_REQUEST['test'] ?? '');
$test = isset($groups[$test]) && preg_match('/^(pattern|test):\d+$/', $test) ? $test : '';
$state = ['decision' => 'key', 'key' => '', 'either' => [], 'reason' => ''];
$picked = $test !== '' ? [$test] : array_keys($groups);
$errors = [];
$plan = null;
$self = 'admin/rescore.php?id=' . $qid . ($test !== '' ? '&test=' . $test : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'plan') {
        $state = rescore_state_from_post($q);
        $picked = array_values(array_intersect(array_keys($groups), array_map('strval', (array)($_POST['groups'] ?? []))));
        $ids = [];
        foreach ($picked as $k) {
            $ids = array_merge($ids, $groups[$k]['ids']);
        }
        try {
            if (!$ids) {
                throw new RuntimeException('Tick the papers to mark again.');
            }
            if ($state['reason'] === '') {
                throw new RuntimeException('Say why the papers are marked again: students see it beside their marks.');
            }
            $plan = Rescore::plan($qid, $ids, $state['decision'], $state['either'], rescore_new_key($q, $state));
            $_SESSION['rescore'] = ['qid' => $qid, 'test' => $test, 'groups' => $picked, 'state' => $state, 'token' => bin2hex(random_bytes(8)), 'at' => time()];
        } catch (RuntimeException $e) {
            $errors[] = error_text($e);
            $plan = null;
        }
    } elseif ($action === 'run') {
        $st = $_SESSION['rescore'] ?? null;
        unset($_SESSION['rescore']);
        if (!is_array($st) || (int)$st['qid'] !== $qid || !hash_equals((string)$st['token'], (string)($_POST['token'] ?? '')) || $st['at'] < time() - 900) {
            flash('Check what changes again first: the check is kept for fifteen minutes.', 'error');
            redirect($self);
        }
        // The papers as they are now, for the tests that were checked.
        $ids = [];
        foreach ($st['groups'] as $k) {
            $ids = array_merge($ids, $groups[$k]['ids'] ?? []);
        }
        try {
            $r = Rescore::run($qid, $ids, $st['state']['decision'], $st['state']['either'], $st['state']['reason'], null, rescore_new_key($q, $st['state']));
            $msg = $r['papers'] . ' paper' . ($r['papers'] === 1 ? '' : 's') . ' marked again: ' . $r['changed'] . ' changed (' . $r['up'] . ' up, ' . $r['down'] . ' down).';
            if ($st['test'] !== '') {
                [$kind, $ref] = explode(':', $st['test']);
                $n = KeyChallenge::decide($kind, (int)$ref, $qid, 'accepted', 'Accepted: ' . mb_strtolower(Rescore::DECISIONS[$st['state']['decision']]) . '. ' . $st['state']['reason']);
                $msg .= $n ? ' ' . $n . ' challenge' . ($n === 1 ? '' : 's') . ' answered.' : '';
            }
            flash($msg);
            redirect($st['test'] !== '' ? 'admin/challenges.php' : 'admin/rescore.php?id=' . $qid);
        } catch (RuntimeException $e) {
            flash(error_text($e), 'error');
            redirect($self);
        }
    }
}

$stats = ItemStats::of([$qid])[$qid] ?? null;
$challenges = $test !== '' ? array_values(array_filter(KeyChallenge::grouped(explode(':', $test)[0], (int)explode(':', $test)[1]), static fn($c) => $c['question_id'] === $qid)) : [];

$pageTitle = 'Mark papers again';
$area = AREA_ADMIN;
$navKey = 'challenges';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="document.querySelectorAll('.tt-math').forEach(function (el) { renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false }); });"></script>
<?php foreach ($errors as $err): ?><div class="notice notice-error"><?= e($err) ?></div><?php endforeach; ?>

<div class="panel">
  <div class="panel-head">Question #<?= $qid ?><?= ($q['source'] ?? '') === 'teacher' ? ' (a class test\'s copy)' : '' ?></div>
  <div class="panel-body">
    <?= rescore_question($q) ?>
    <?= item_stats_box($q, $stats) ?>
    <?php foreach ($challenges as $c): ?>
      <div class="notice notice-warn" style="margin-top: var(--space-3);">
        <strong><?= (int)$c['count'] ?> challenge<?= $c['count'] === 1 ? '' : 's' ?> waiting:</strong>
        <?= e(implode(', ', array_map(static fn($r, $n) => KeyChallenge::REASONS[$r] . ' (' . $n . ')', array_keys($c['reasons']), $c['reasons']))) ?>
        <ul style="margin: var(--space-2) 0 0;"><?php foreach ($c['notes'] as $note): ?><li><?= e($note) ?></li><?php endforeach; ?></ul>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<?php if (!$groups): ?>
  <div class="panel"><div class="panel-body"><p class="empty-state">No closed paper carries this question<?= Branch::scope() !== null ? ' among your branches\' students' : '' ?>.</p></div></div>
<?php else: ?>
  <form method="post" action="<?= e(url($self)) ?>" class="panel">
    <div class="panel-head">Which papers</div>
    <div class="panel-body">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="plan">
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th style="width: 36px;"></th><th>Test</th><th class="num">Papers</th><th class="num">Not marked with today's key</th></tr></thead>
          <tbody>
            <?php foreach ($groups as $k => $g): ?>
              <tr>
                <td><input type="checkbox" name="groups[]" value="<?= e($k) ?>" aria-label="<?= e($g['label']) ?>"<?= in_array($k, $picked, true) ? ' checked' : '' ?>></td>
                <td><?= e($g['label']) ?></td>
                <td class="num"><?= count($g['ids']) ?></td>
                <td class="num"><?= (int)$g['other'] ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <p class="hint">Every test is ticked to begin with. Untick any whose papers should keep their marks. Papers closed before keys were kept count as not marked with today's key.</p>
      <?= rescore_decision($q, $state) ?>
      <button type="submit" class="btn btn-primary">Check what changes</button>
      <span class="hint">Nothing is changed until you confirm.</span>
    </div>
  </form>

  <?php if ($plan !== null): ?>
    <form method="post" action="<?= e(url($self)) ?>" class="panel" onsubmit="return confirm('Mark these papers again? Every change is kept and shown to the students.');">
      <div class="panel-head">What changes</div>
      <div class="panel-body">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="run">
        <input type="hidden" name="token" value="<?= e($_SESSION['rescore']['token']) ?>">
        <p><?= e(rescore_plan_words($plan)) ?></p>
        <?php if (($nk = rescore_new_key($q, $state)) !== null): ?>
          <p class="notice notice-warn">The question's key becomes <?= e(Rescore::words($q['question_type'] === 'numerical' ? $nk . '|' . (string)$q['numerical_tolerance'] : $nk, (string)$q['question_type'])) ?>, for these papers and every later one. The old key stays in its History.</p>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary">Mark them again</button>
      </div>
    </form>
  <?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
