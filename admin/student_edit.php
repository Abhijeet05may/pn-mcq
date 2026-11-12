<?php

/**
 * Add or edit one student account, and set a new password.
 *
 * A password is shown once, on the page right after it is set, so it
 * can be read out or written on a slip. It is stored only as a hash and
 * cannot be shown again; a forgotten one is replaced, not recovered.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$id      = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$student = $id > 0 ? Student::find($id) : null;
if ($id > 0 && !$student) {
    flash('That student no longer exists.', 'error');
    redirect('admin/students.php');
}

$errors  = [];
$form    = $student ?? ['roll_no' => '', 'name' => '', 'phone' => '', 'email' => '', 'batch_id' => null, 'is_active' => 1];
$newPass = $_SESSION['_student_pass'] ?? null;
unset($_SESSION['_student_pass']);

// This student's own feature values, apart from their type (lib/Access.php).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'access' && $id > 0) {
    csrf_check();
    $until = trim((string)($_POST['access_until'] ?? ''));
    $expires = $until !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) ? $until . ' 23:59:59' : null;
    $vals = [];
    foreach ((array)($_POST['acc'] ?? []) as $f => $v) {
        if (isset(Access::FEATURES[$f]) && ($_POST['acc_set'][$f] ?? '') === '1') {
            $vals[$f] = (string)$v;
        }
    }
    Access::save('person:' . $id, $vals, (string)(Auth::user()['name'] ?? 'Admin'), $expires);
    flash($vals ? 'Feature access for this student saved' . ($expires ? ', until ' . date('j M Y', (int)strtotime($expires)) : '') . '.' : 'This student now has what their type gives.');
    redirect('admin/student_edit.php?id=' . $id . '#access');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form = array_merge($form, $_POST);
    $form['is_active'] = !empty($_POST['is_active']) ? 1 : 0;

    $choice   = (string)($_POST['password_choice'] ?? ($id > 0 ? 'keep' : 'generate'));
    $password = match ($choice) {
        'generate' => Student::generatePassword(),
        'type'     => (string)($_POST['password'] ?? ''),
        default    => null,
    };

    try {
        $savedId = Student::save($id, $form, $password);
        if ($password !== null) {
            // Through the session, not the address bar, so it is not
            // left in the browser history or a server log.
            $_SESSION['_student_pass'] = ['id' => $savedId, 'password' => $password];
        }
        flash($id > 0 ? 'Student saved.' : 'Student added.');
        redirect('admin/student_edit.php?id=' . $savedId);
    } catch (RuntimeException $e) {
        if ($e instanceof PDOException) {
            throw $e;
        }
        $errors[] = $e->getMessage();
    }
}

$batches = Student::batchOptions();
$history = $student ? Db::all(
    "SELECT a.id, a.mode, a.status, a.score, a.max_score, a.started_at, a.chapter_ids, p.name AS pattern_name, c.name AS chapter_name
       FROM quiz_attempts a
       LEFT JOIN exam_patterns p ON p.id = a.pattern_id
       LEFT JOIN chapters c ON c.id = a.chapter_id
      WHERE a.student_id = ?
      ORDER BY a.started_at DESC LIMIT 10",
    [$id]
) : [];

$pageTitle = $student ? 'Student ' . $student['roll_no'] : 'Add a student';
$area      = AREA_ADMIN;
$navKey    = 'students';
require __DIR__ . '/../includes/header.php';
?>

<p><a class="btn btn-sm" href="<?= e(url('admin/students.php')) ?>">← Back to students</a></p>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if ($newPass && (int)$newPass['id'] === $id): ?>
    <div class="notice notice-info">
        Password for <strong><?= e($student['roll_no']) ?></strong>:
        <code style="font-size: 1.15em; user-select: all;"><?= e($newPass['password']) ?></code>
        — give it to the student now. It will not be shown again.
    </div>
<?php endif; ?>

<form method="post" action="student_edit.php<?= $id > 0 ? '?id=' . $id : '' ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">

    <div class="panel">
        <div class="panel-head">Account</div>
        <div class="panel-body">
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="s-roll">Roll number</label>
                    <input type="text" id="s-roll" name="roll_no" class="form-control" maxlength="30" required
                           value="<?= e((string)$form['roll_no']) ?>" placeholder="JEE27-014">
                </div>
                <div class="form-group grow-2">
                    <label class="form-label" for="s-name">Name</label>
                    <input type="text" id="s-name" name="name" class="form-control" maxlength="120" required
                           value="<?= e((string)$form['name']) ?>">
                </div>
            </div>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="s-phone">Phone</label>
                    <input type="text" id="s-phone" name="phone" class="form-control" maxlength="30"
                           value="<?= e((string)($form['phone'] ?? '')) ?>">
                </div>
                <div class="form-group grow-2">
                    <label class="form-label" for="s-email">Email</label>
                    <input type="email" id="s-email" name="email" class="form-control" maxlength="160"
                           value="<?= e((string)($form['email'] ?? '')) ?>">
                </div>
            </div>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="s-batch">Batch</label>
                    <select id="s-batch" name="batch_id" class="form-control">
                        <option value="">No batch</option>
                        <?php foreach ($batches as $bid => $bname): ?>
                            <option value="<?= (int)$bid ?>" <?= (int)($form['batch_id'] ?? 0) === $bid ? 'selected' : '' ?>><?= e($bname) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <?php $type = Student::type($form + ['signup_source' => $student['signup_source'] ?? 'staff']); ?>
                    <label class="form-label" for="s-type">Type</label>
                    <select id="s-type" name="account_type" class="form-control">
                        <option value="student" <?= $type === Student::TYPE_STUDENT ? 'selected' : '' ?>>Institute student — no limits, no plan needed</option>
                        <option value="user" <?= $type === Student::TYPE_USER ? 'selected' : '' ?>>User — free limits or a paid plan</option>
                    </select>
                    <?php if ($student && ($student['signup_source'] ?? 'staff') !== 'staff'): ?>
                        <p class="hint">Made their own account (<?= e($student['signup_source'] === 'google' ? 'Google' : 'sign-up') ?>). Make them an institute student when they join a course; their tests and notebook stay as they are.</p>
                    <?php endif; ?>
                </div>
                <div class="form-group col-auto">
                    <label class="form-label">Sign-in</label>
                    <label class="check-inline">
                        <input type="checkbox" name="is_active" value="1" <?= !empty($form['is_active']) ? 'checked' : '' ?>>
                        <span>Account active</span>
                    </label>
                </div>
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">Password</div>
        <div class="panel-body">
            <?php $choice = (string)($_POST['password_choice'] ?? ($id > 0 ? 'keep' : 'generate')); ?>
            <?php if ($id > 0): ?>
                <label class="check-inline" style="display: flex; margin-bottom: var(--space-2);">
                    <input type="radio" name="password_choice" value="keep" <?= $choice === 'keep' ? 'checked' : '' ?>>
                    <span>Keep the current password</span>
                </label>
            <?php endif; ?>
            <label class="check-inline" style="display: flex; margin-bottom: var(--space-2);">
                <input type="radio" name="password_choice" value="generate" <?= $choice === 'generate' ? 'checked' : '' ?>>
                <span><?= $id > 0 ? 'Make a new password for me' : 'Make a password for me' ?></span>
            </label>
            <label class="check-inline" style="display: flex; margin-bottom: var(--space-2);">
                <input type="radio" name="password_choice" value="type" <?= $choice === 'type' ? 'checked' : '' ?>>
                <span>I will type one</span>
            </label>
            <div class="form-group" style="max-width: 320px;">
                <label class="form-label" for="s-pass">Password (at least six characters)</label>
                <input type="text" id="s-pass" name="password" class="form-control" autocomplete="new-password"
                       onfocus="document.querySelector('input[name=password_choice][value=type]').checked = true;">
            </div>
            <p class="hint">A student who forgets their password cannot see it again here. Make a new one and give them that.</p>
        </div>
    </div>

    <div class="row">
        <button type="submit" class="btn btn-primary"><?= $id > 0 ? 'Save changes' : 'Add student' ?></button>
    </div>
</form>

<?php if ($student):
    $own = Access::saved('person:' . $id);
    $typeAud = Student::type($student);
    $saved = Access::saved($typeAud);
    $ownUntil = null;
    foreach ($own as $r) { $ownUntil = $r['expires_at'] ?: $ownUntil; }
    $devices = (int)Db::value('SELECT COUNT(*) FROM student_sessions WHERE student_id = ?', [$id]); ?>
    <div class="panel" id="access" style="margin-top: var(--space-5);">
        <div class="panel-head">Feature access for this student</div>
        <div class="panel-body">
            <p class="hint">As a<?= $typeAud === Student::TYPE_STUDENT ? 'n institute student' : ' user' ?>, they get what <a href="<?= e(url('admin/access.php')) ?>">Feature access</a> gives that kind. Tick a feature to give this student something else, for example mock papers for a week.
                Signed in on <?= $devices ?> device<?= $devices === 1 ? '' : 's' ?> now.</p>
            <form method="post" action="student_edit.php?id=<?= $id ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="access">
                <input type="hidden" name="id" value="<?= $id ?>">
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Their own</th><th>Feature</th><th>Value</th><th>From their type</th></tr></thead>
                        <tbody>
                        <?php foreach (Access::FEATURES as $f => [$label, $kind]):
                            $set = array_key_exists($f, $own);
                            $mine = $set ? ($own[$f]['value'] === null ? null : (int)$own[$f]['value']) : null;
                            $base =array_key_exists($f, $saved) ? ($saved[$f]['value'] === null ? null : (int)$saved[$f]['value']) : (Access::DEFAULTS[$typeAud][$f] ?? null);
                            $show = static fn($v) => $kind === 'bool' ? ($v ? 'On' : 'Off') : ($v === null ? 'No limit' : (string)$v); ?>
                            <tr>
                                <td><input type="checkbox" name="acc_set[<?= e($f) ?>]" value="1" <?= $set ? 'checked' : '' ?> aria-label="Give this student their own value for <?= e($label) ?>"></td>
                                <td><?= e($label) ?></td>
                                <td>
                                    <?php if ($kind === 'bool'): ?>
                                        <select name="acc[<?= e($f) ?>]" class="form-control" aria-label="<?= e($label) ?>">
                                            <option value="1" <?= ($set ? $mine : $base) ? 'selected' : '' ?>>On</option>
                                            <option value="0" <?= ($set ? $mine : $base) ? '' : 'selected' ?>>Off</option>
                                        </select>
                                    <?php else: ?>
                                        <input type="number" name="acc[<?= e($f) ?>]" class="form-control" min="0" style="width: 110px;" placeholder="No limit" aria-label="<?= e($label) ?>"
                                               value="<?= ($set ? $mine : $base) === null ? '' : (int)($set ? $mine : $base) ?>">
                                    <?php endif; ?>
                                </td>
                                <td class="hint"><?= e($show($base)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="field-row" style="align-items: flex-end; margin-top: var(--space-3);">
                    <div class="form-group">
                        <label class="form-label" for="acc-until">Until (optional)</label>
                        <input type="date" id="acc-until" name="access_until" class="form-control" value="<?= $ownUntil ? e(substr((string)$ownUntil, 0, 10)) : '' ?>">
                        <p class="hint">After this day they go back to what their type gives. Empty: until you change it.</p>
                    </div>
                    <div class="form-group">
                        <button type="submit" class="btn btn-primary">Save feature access</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="panel" style="margin-top: var(--space-5);">
        <div class="panel-head panel-head-split">
            <span>Recent tests</span>
            <?php if ($history): ?>
                <a class="btn btn-sm" href="<?= e(url('admin/attempts.php?student_id=' . $id)) ?>">All of them</a>
            <?php endif; ?>
        </div>
        <?php if (!$history): ?>
            <div class="panel-body"><p class="hint" style="margin: 0;">None yet.</p></div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Started</th><th>Paper</th><th>Score</th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($history as $a): ?>
                        <tr>
                            <td><?= e(fmt_datetime($a['started_at'])) ?></td>
                            <td>
                                <span class="pill"><?= e(ucfirst($a['mode'])) ?></span>
                                <span class="cell-sub"><?= e($a['mode'] === 'mock' ? ($a['pattern_name'] ?? '—') : ($a['chapter_name'] ? Attempt::chapterLabel($a['chapter_name'], $a['chapter_ids']) : '—')) ?></span>
                            </td>
                            <td class="num-strong"><?= $a['status'] === 'in_progress' ? 'In progress' : e((float)$a['score'] . ' / ' . (float)$a['max_score']) ?></td>
                            <td class="actions"><a class="btn btn-sm" href="<?= e(url('admin/attempt_view.php?id=' . (int)$a['id'])) ?>">View</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
