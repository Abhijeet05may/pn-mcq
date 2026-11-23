<?php

/**
 * One question of a sent class test: correct its key and mark the test's
 * papers again, and answer students' challenges of it (lib/Rescore.php,
 * lib/KeyChallenge.php). Only the test's own papers are marked again, before
 * or after publishing; every change is kept and logged. A corrected key goes
 * into the teacher's pool question too.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/rescore_form.php';
require_once __DIR__ . '/../includes/item_stats_view.php';

Auth::require(AREA_TEACHER);
Features::guard('class_tests');

$me = Auth::user();
$tid = (int)$me['id'];
$id = (int)($_REQUEST['id'] ?? 0);
$qid = (int)($_REQUEST['q'] ?? 0);
try {
    $test = TeacherTest::own($tid, $id);
} catch (InvalidArgumentException $e) {
    flash($e->getMessage(), 'error');
    redirect('teacher/tests.php');
}
$copy = Rescore::ready() ? TeacherTest::copyOf($test, $qid) : null;
if (!$copy || $copy['question']['question_type'] === 'subjective') {
    flash('That question\'s key cannot be changed here.', 'error');
    redirect('teacher/test.php?id=' . $id);
}
$q = $copy['question'];
$paperIds = array_map('intval', array_column(Db::all("SELECT id FROM quiz_attempts WHERE teacher_test_id = ? AND status <> 'in_progress'", [$id]), 'id'));
$state = ['decision' => 'key', 'key' => '', 'either' => [], 'reason' => ''];
$plan = null;
$errors = [];
$self = 'teacher/test_key.php?id=' . $id . '&q=' . $qid;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'reject') {
        try {
            $n = KeyChallenge::decide('test', $id, $qid, 'rejected', (string)($_POST['reply'] ?? ''));
            flash($n ? $n . ' challenge' . ($n === 1 ? '' : 's') . ' answered: the key stands.' : 'No challenge was waiting.');
        } catch (RuntimeException $e) {
            flash(error_text($e), 'error');
        }
        redirect($self);
    }
    if ($action === 'plan') {
        $state = rescore_state_from_post($q);
        try {
            if ($state['reason'] === '') {
                throw new RuntimeException('Say why the papers are marked again: students see it beside their marks.');
            }
            $plan = Rescore::plan($qid, $paperIds, $state['decision'], $state['either'], rescore_new_key($q, $state));
            $_SESSION['rescore_t'] = ['id' => $id, 'qid' => $qid, 'state' => $state, 'token' => bin2hex(random_bytes(8)), 'at' => time()];
        } catch (RuntimeException $e) {
            $errors[] = error_text($e);
        }
    } elseif ($action === 'run') {
        $st = $_SESSION['rescore_t'] ?? null;
        unset($_SESSION['rescore_t']);
        if (!is_array($st) || (int)$st['id'] !== $id || (int)$st['qid'] !== $qid || !hash_equals((string)$st['token'], (string)($_POST['token'] ?? '')) || $st['at'] < time() - 900) {
            flash('Check what changes again first: the check is kept for fifteen minutes.', 'error');
            redirect($self);
        }
        try {
            $r = Rescore::run($qid, $paperIds, $st['state']['decision'], $st['state']['either'], $st['state']['reason'], null, rescore_new_key($q, $st['state']));
            if ($st['state']['decision'] === 'key' && $copy['pool_id'] !== null) {
                TeacherTest::keyToPool($tid, $copy['pool_id'], Question::find($qid) ?? $q);
            }
            $n = KeyChallenge::decide('test', $id, $qid, 'accepted', 'Accepted: ' . mb_strtolower(Rescore::DECISIONS[$st['state']['decision']]) . '. ' . $st['state']['reason']);
            flash($r['papers'] . ' paper' . ($r['papers'] === 1 ? '' : 's') . ' marked again: ' . $r['changed'] . ' changed.' . ($n ? ' ' . $n . ' challenge' . ($n === 1 ? '' : 's') . ' answered.' : ''));
            redirect('teacher/test.php?id=' . $id);
        } catch (RuntimeException $e) {
            flash(error_text($e), 'error');
            redirect($self);
        }
    }
}

$stats = $paperIds ? (ItemStats::forAttempts($paperIds)[$qid] ?? null) : null;
$open = array_values(array_filter(KeyChallenge::grouped('test', $id), static fn($c) => $c['question_id'] === $qid));

$pageTitle = 'Key: ' . (string)$test['title'];
$area = AREA_TEACHER;
$navKey = 'teacher-tests';
require __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
<script defer src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
<script defer src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>" onload="document.querySelectorAll('.tt-math').forEach(function (el) { renderMathInElement(el, { delimiters: [{left: '$$', right: '$$', display: true}, {left: '$', right: '$', display: false}, {left: '\\(', right: '\\)', display: false}], throwOnError: false }); });"></script>
<?php foreach ($errors as $err): ?><div class="notice notice-error"><?= e($err) ?></div><?php endforeach; ?>
<p><a href="<?= e(url('teacher/test.php?id=' . $id)) ?>">&larr; <?= e((string)$test['title']) ?></a></p>

<div class="panel">
  <div class="panel-head">The question</div>
  <div class="panel-body">
    <?= rescore_question($q) ?>
    <?= item_stats_box($q, $stats, 'test') ?>
  </div>
</div>

<?php foreach ($open as $c): ?>
  <div class="panel">
    <div class="panel-head"><?= (int)$c['count'] ?> challenge<?= $c['count'] === 1 ? '' : 's' ?> waiting</div>
    <div class="panel-body">
      <p><?= e(implode(', ', array_map(static fn($r, $n) => KeyChallenge::REASONS[$r] . ' (' . $n . ')', array_keys($c['reasons']), $c['reasons']))) ?></p>
      <ul><?php foreach ($c['notes'] as $note): ?><li><?= e($note) ?></li><?php endforeach; ?></ul>
      <form method="post" action="<?= e(url($self)) ?>" class="kc-reject">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reject">
        <label class="visually-hidden" for="kc-reply">Why the key stands</label>
        <input type="text" id="kc-reply" name="reply" class="form-control" maxlength="<?= KeyChallenge::NOTE_MAX ?>" required placeholder="Why the key stands (students read it)">
        <button type="submit" class="btn btn-sm">Reject: the key stands</button>
      </form>
      <p class="hint">To accept, mark the papers again below.</p>
    </div>
  </div>
<?php endforeach; ?>

<form method="post" action="<?= e(url($self)) ?>" class="panel">
  <div class="panel-head">Mark this test's <?= count($paperIds) ?> paper<?= count($paperIds) === 1 ? '' : 's' ?> again</div>
  <div class="panel-body">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="plan">
    <?= rescore_decision($q, $state) ?>
    <button type="submit" class="btn btn-primary"<?= $paperIds ? '' : ' disabled' ?>>Check what changes</button>
    <span class="hint"><?= $paperIds ? 'Nothing is changed until you confirm.' : 'No paper has been handed in yet; change the key in your pool.' ?></span>
  </div>
</form>

<?php if ($plan !== null): ?>
  <form method="post" action="<?= e(url($self)) ?>" class="panel" onsubmit="return confirm('Mark these papers again? Every change is kept and shown to the students.');">
    <div class="panel-head">What changes</div>
    <div class="panel-body">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="run">
      <input type="hidden" name="token" value="<?= e($_SESSION['rescore_t']['token']) ?>">
      <p><?= e(rescore_plan_words($plan)) ?></p>
      <button type="submit" class="btn btn-primary">Mark them again</button>
    </div>
  </form>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
