<?php
/**
 * Feedback surveys (lib/Survey.php, migration 086; decision F71): make an
 * anonymous survey for a batch's students, parents or both, open and close
 * it, and read what everyone said together. Nothing is shown before
 * Survey::MIN_SHOW answers, and never who said what. Kept to the admin's
 * branches; a survey of every batch is for an admin of every branch only.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('surveys');

$me = Auth::user();
$errors = [];
if (!Survey::ready()) {
    $errors[] = 'Feedback surveys need the database update (migration 086).';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$errors) {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    try {
        switch ((string)($_POST['action'] ?? '')) {
            case 'create':
                $id = Survey::create($me, $_POST);
                flash('Saved as a draft. Check the questions, then open it.');
                redirect('admin/surveys.php?id=' . $id);
            case 'open':
                $n = Survey::open($me, $id);
                flash('Open. ' . ($n ? $n . ' email' . ($n === 1 ? '' : 's') . ' on the way.' : 'Nobody had an email to send to; it shows on their pages.'));
                redirect('admin/surveys.php?id=' . $id);
            case 'close':
                Survey::close($me, $id);
                flash('Closed. Nobody can answer it now.');
                redirect('admin/surveys.php?id=' . $id);
            case 'delete':
                Survey::delete($me, $id);
                flash('Deleted, with its answers.');
                redirect('admin/surveys.php');
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$survey = isset($_GET['id']) && !$errors ? Survey::forAdmin((int)$_GET['id'], $me) : null;
if (isset($_GET['id']) && !$survey && !$errors) {
    flash('That survey is not there.', 'error');
    redirect('admin/surveys.php');
}
$batches = Db::all('SELECT b.id, b.name FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
$wide = !Branch::limited($me);

// The new survey form is a window (1.93.0), open again when its save came back refused.
$formOpen = $errors && ($_POST['action'] ?? '') === 'create';

$pageTitle = $survey ? (string)$survey['title'] : 'Feedback surveys';
$area      = AREA_ADMIN;
$navKey    = 'surveys';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>

<?php if ($survey):
    $results = Survey::results($survey); ?>
    <p><a href="surveys.php">← Every survey</a></p>
    <div class="panel"><div class="panel-body">
        <p style="margin: 0 0 var(--space-2);">
            <span class="pill<?= $survey['status'] === 'open' ? ' pill-ok' : '' ?>"><?= e(Survey::STATUS[$survey['status']]) ?></span>
            <?= e(Survey::AUDIENCES[$survey['audience']]) ?> of <?= e($survey['batch_name'] ? (string)$survey['batch_name'] : 'every batch') ?>
            <?php if ($survey['closes_at']): ?> · closes <?= e(fmt_datetime((string)$survey['closes_at'])) ?><?php endif; ?>
            · <strong><?= (int)$survey['answers'] ?></strong> answer<?= (int)$survey['answers'] === 1 ? '' : 's' ?>
        </p>
        <?php if ($survey['intro']): ?><p class="cell-sub" style="white-space: pre-line;"><?= e((string)$survey['intro']) ?></p><?php endif; ?>
        <div style="display: flex; gap: var(--space-2); flex-wrap: wrap;">
            <?php if ($survey['status'] === 'draft'): ?>
                <form method="post" action="surveys.php"><?= csrf_field() ?><input type="hidden" name="action" value="open"><input type="hidden" name="id" value="<?= (int)$survey['id'] ?>">
                    <button type="submit" class="btn btn-primary">Open and email them</button></form>
            <?php elseif ($survey['status'] === 'open'): ?>
                <form method="post" action="surveys.php"><?= csrf_field() ?><input type="hidden" name="action" value="close"><input type="hidden" name="id" value="<?= (int)$survey['id'] ?>">
                    <button type="submit" class="btn">Close now</button></form>
            <?php endif; ?>
            <?php if ($survey['status'] !== 'open'): ?>
                <form method="post" action="surveys.php" onsubmit="return confirm('Delete this survey and every answer to it?');"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$survey['id'] ?>">
                    <button type="submit" class="btn btn-danger">Delete</button></form>
            <?php endif; ?>
        </div>
    </div></div>

    <?php if ($survey['status'] !== 'draft' && $results === null): ?>
        <div class="notice">Results show from <?= Survey::MIN_SHOW ?> answers, so that no one answer can be told apart. <?= (int)$survey['answers'] ?> so far.</div>
    <?php endif; ?>

    <?php foreach ($survey['questions'] as $i => $q):
        $r = $results[(int)$q['id']] ?? null; ?>
        <div class="panel"><div class="panel-body">
            <h2 style="font-size: 15px; margin: 0 0 var(--space-2);"><?= $i + 1 ?>. <?= e((string)$q['prompt']) ?> <span class="cell-sub"><?= e(Survey::KINDS[$q['kind']]) ?></span></h2>
            <?php if ($r === null): ?>
                <p class="cell-sub" style="margin: 0;"><?= $survey['status'] === 'draft' ? 'Not open yet.' : 'Waiting for ' . Survey::MIN_SHOW . ' answers.' ?></p>
            <?php elseif ($q['kind'] === 'text'): ?>
                <?php if (!$r['texts']): ?><p class="cell-sub" style="margin: 0;">Nobody wrote anything.</p><?php endif; ?>
                <ul style="margin: 0; padding-left: 18px; display: grid; gap: 6px;">
                    <?php foreach ($r['texts'] as $t): ?><li style="white-space: pre-line;"><?= e($t) ?></li><?php endforeach; ?>
                </ul>
                <?php if ($r['texts']): ?><p class="cell-sub" style="margin: var(--space-2) 0 0;">In no particular order.</p><?php endif; ?>
            <?php else:
                $max = max(1, (int)$r['n']); ?>
                <p style="margin: 0 0 var(--space-2);">
                    <?php if ($q['kind'] === 'nps'): ?>
                        Score <strong><?= $r['score'] === null ? '—' : ($r['score'] > 0 ? '+' : '') . (int)$r['score'] ?></strong>
                        <span class="cell-sub">(<?= (int)$r['promoters'] ?> would recommend, 9 or 10; <?= (int)$r['passives'] ?> 7 or 8; <?= (int)$r['detractors'] ?> 6 or under. Score: the first share less the last, −100 to +100.)</span>
                    <?php else: ?>
                        Average <strong><?= $r['avg'] === null ? '—' : e(number_format((float)$r['avg'], 1)) ?></strong> of 5 <span class="cell-sub">from <?= (int)$r['n'] ?> answers</span>
                    <?php endif; ?>
                </p>
                <ul class="istat-bars" aria-label="How many gave each number">
                    <?php foreach ($r['dist'] as $val => $cnt): $pct = (int)round(100 * $cnt / $max); ?>
                        <li><span class="istat-label"><?= (int)$val ?></span><span class="istat-track"><span class="istat-fill" style="width: <?= $pct ?>%"></span></span><span class="istat-num"><?= (int)$cnt ?> · <?= $pct ?>%</span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div></div>
    <?php endforeach; ?>

<?php else:
    $list = Survey::listForAdmin(); ?>
    <div class="ps-head"><span class="grow"></span><a class="btn btn-primary" href="surveys.php?open=survey#pp-survey" data-pp="pp-survey">+ A new survey</a></div>
    <div class="panel"><div class="panel-body">
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Survey</th><th>For</th><th>State</th><th class="num">Answers</th></tr></thead>
            <tbody>
            <?php foreach ($list as $s): ?>
                <tr>
                    <td><a class="cell-main" href="surveys.php?id=<?= (int)$s['id'] ?>"><?= e((string)$s['title']) ?></a>
                        <div class="cell-sub"><?= $s['opened_at'] ? 'Opened ' . e(fmt_datetime((string)$s['opened_at'])) : 'Made ' . e(fmt_datetime((string)$s['created_at'])) ?></div></td>
                    <td><?= e(Survey::AUDIENCES[$s['audience']]) ?><div class="cell-sub"><?= e($s['batch_name'] ? (string)$s['batch_name'] : 'Every batch') ?></div></td>
                    <td><?= e(Survey::STATUS[$s['status']]) ?><?php if ($s['status'] === 'open' && $s['closes_at']): ?><div class="cell-sub">until <?= e(fmt_datetime((string)$s['closes_at'])) ?></div><?php endif; ?></td>
                    <td class="num"><?= (int)$s['answers'] ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$list): ?><tr><td colspan="4" class="empty-state">No survey yet. Press A new survey.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div></div>

    <?= pp_open('survey', 'A new survey', 'Saved as a draft first: check the questions, then open it.', $formOpen, 'xwide') ?>
    <form method="post" action="surveys.php"><div class="pp-body">
        <?= csrf_field() ?><input type="hidden" name="action" value="create">
        <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
      <div class="pp-cols"><div class="pp-col">
        <div class="form-group"><label class="form-label" for="sv-title">Title</label>
            <input type="text" id="sv-title" name="title" class="form-control" maxlength="150" required value="<?= e((string)($_POST['title'] ?? '')) ?>" placeholder="End of term feedback"></div>
        <div class="form-group"><label class="form-label" for="sv-intro">Opening words <span class="cell-sub">optional</span></label>
            <textarea id="sv-intro" name="intro" class="form-control" rows="2" maxlength="2000"><?= e((string)($_POST['intro'] ?? '')) ?></textarea></div>
        <div class="pp-grid">
            <div class="form-group"><label class="form-label" for="sv-batch">Batch</label>
                <select id="sv-batch" name="batch_id" class="form-control">
                    <?php if ($wide): ?><option value="0">Every batch</option><?php endif; ?>
                    <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)($_POST['batch_id'] ?? 0) === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                </select></div>
            <div class="form-group"><label class="form-label" for="sv-aud">Who answers</label>
                <select id="sv-aud" name="audience" class="form-control">
                    <?php foreach (Survey::AUDIENCES as $k => $label): if ($k !== 'students' && !Guardian::on()) { continue; } ?>
                        <option value="<?= e($k) ?>" <?= ($_POST['audience'] ?? 'students') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select></div>
            <div class="form-group"><label class="form-label" for="sv-close">Closes <span class="cell-sub">optional</span></label>
                <input type="datetime-local" id="sv-close" name="closes_at" class="form-control" value="<?= e((string)($_POST['closes_at'] ?? '')) ?>"></div>
        </div>
      </div><div class="pp-col">
        <div class="form-group"><label class="check-inline"><input type="checkbox" name="teachers" value="1" <?= !empty($_POST['teachers']) ? 'checked' : '' ?>>
            <span>Rate each teacher on duty in the batch, 1 to 5 (one batch only). Each teacher sees their own average once <?= Survey::MIN_SHOW ?> have answered.</span></label></div>
        <div class="form-group"><label class="check-inline"><input type="checkbox" name="nps" value="1" <?= $_SERVER['REQUEST_METHOD'] !== 'POST' || !empty($_POST['nps']) ? 'checked' : '' ?>>
            <span>Ask "<?= e(Survey::NPS_PROMPT) ?>"</span></label></div>
        <div class="form-group"><label class="form-label" for="sv-ratings">Questions rated 1 to 5 <span class="cell-sub">one a line, at most <?= Survey::MAX_RATINGS ?></span></label>
            <textarea id="sv-ratings" name="ratings" class="form-control" rows="3" placeholder="How useful are the study materials?&#10;How well does the office answer your questions?"><?= e((string)($_POST['ratings'] ?? '')) ?></textarea></div>
        <div class="form-group"><label class="form-label" for="sv-texts">Written questions <span class="cell-sub">one a line, at most <?= Survey::MAX_TEXTS ?>; answering them is optional</span></label>
            <textarea id="sv-texts" name="texts" class="form-control" rows="2" placeholder="What should we do better?"><?= e((string)($_POST['texts'] ?? '')) ?></textarea></div>
      </div></div>
        <p class="cell-sub" style="margin: 0;">Answers are anonymous: the app keeps who answered (so nobody answers twice) apart from what they said, with no time on either. Results show from <?= Survey::MIN_SHOW ?> answers; written answers come in no particular order.</p>
    </div>
    <div class="pp-foot"><a class="btn pp-close" href="surveys.php">Cancel</a><button type="submit" class="btn btn-primary">Save as a draft</button></div>
    </form>
    <?= pp_close() ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
