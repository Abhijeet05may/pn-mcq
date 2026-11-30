<?php

/**
 * Add or edit one student account, and set a new password.
 *
 * A password is shown once, on the page right after it is set, so it
 * can be read out or written on a slip. It is stored only as a hash and
 * cannot be shown again; a forgotten one is replaced, not recovered.
 *
 * Since 1.41.0 the student's record (date of birth, gender, address,
 * school, admission number and date, emergency contact, photo) is its own
 * form, saved by lib/StudentRecord.php, and opening this page is logged
 * for the super admin (staff_data_views).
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
// An admin kept to some branches opens only theirs (lib/Branch.php).
if ($student && !Branch::allows(isset($student['branch_id']) ? (int)$student['branch_id'] : null)) {
    flash('That student belongs to another branch.', 'error');
    redirect('admin/students.php');
}

$errors  = [];
$form    = $student ?? ['roll_no' => '', 'name' => '', 'phone' => '', 'email' => '', 'batch_id' => null, 'is_active' => 1];
$newPass = $_SESSION['_student_pass'] ?? null;
unset($_SESSION['_student_pass']);

// A plan given by staff (paid at the office, a scholarship), or ended.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['plan_give', 'plan_end'], true) && $id > 0) {
    csrf_check();
    $staffName = (string)(Auth::user()['name'] ?? 'Admin');
    try {
        if ($_POST['action'] === 'plan_give') {
            $planId = (int)($_POST['plan_id'] ?? 0);
            $days = (int)($_POST['plan_days'] ?? 0) ?: null;
            Plans::grant($id, $planId, 'staff', 0, null, mb_substr(trim((string)($_POST['plan_note'] ?? '')), 0, 200) ?: null, $staffName, $days);
            flash('Plan given. It runs from now, with any days left on their current plan added.');
        } else {
            Plans::end($id, $staffName);
            flash('Their plan has ended. They now have what a free user has.');
        }
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
    }
    redirect('admin/student_edit.php?id=' . $id . '#plan');
}

// Parents and guardians (lib/Guardian.php, migration 054): added or taken off.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['parent_add', 'parent_remove'], true) && $id > 0) {
    csrf_check();
    StaffAccess::guard('people.parents');
    try {
        if ($_POST['action'] === 'parent_add') {
            Guardian::link(Auth::user(), $id, $_POST);
            flash('Parent added. They are emailed how to sign in.');
        } else {
            Guardian::unlink(Auth::user(), (int)($_POST['parent_id'] ?? 0), $id);
            flash('Parent taken off this student.');
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    }
    redirect('admin/student_edit.php?id=' . $id . '#parents');
}

// The student's record (lib/StudentRecord.php, migration 068).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'record' && $id > 0) {
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        flash('The photo is larger than this server takes. Nothing was saved.', 'error');
        redirect('admin/student_edit.php?id=' . $id . '#record');
    }
    csrf_check();
    try {
        StudentRecord::save(Auth::user(), $id, $_POST, $_FILES['photo'] ?? null, !empty($_POST['remove_photo']));
        flash('Details saved.');
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
    }
    redirect('admin/student_edit.php?id=' . $id . '#record');
}

// The student's documents (lib/StudentDocs.php, migration 069).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['doc_add', 'doc_verify', 'doc_unverify', 'doc_delete'], true) && $id > 0) {
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        flash('The file is larger than this server takes. Nothing was saved.', 'error');
        redirect('admin/student_edit.php?id=' . $id . '#documents');
    }
    csrf_check();
    try {
        $docId = (int)($_POST['doc_id'] ?? 0);
        // A document of another student is never touched from this page.
        if ($docId && (int)(StudentDocs::find($docId)['student_id'] ?? 0) !== $id) {
            throw new InvalidArgumentException('That document is not this student\'s.');
        }
        match ($_POST['action']) {
            'doc_add' => StudentDocs::add(Auth::user(), $id, (string)($_POST['kind'] ?? ''), (string)($_POST['title'] ?? ''), $_FILES['file'] ?? null),
            'doc_verify' => StudentDocs::verify(Auth::user(), $docId, true),
            'doc_unverify' => StudentDocs::verify(Auth::user(), $docId, false),
            default => StudentDocs::delete(Auth::user(), $docId),
        };
        flash(match ($_POST['action']) { 'doc_add' => 'Document added.', 'doc_delete' => 'Document deleted, with its file.', default => 'Saved.' });
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'error');
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
    }
    redirect('admin/student_edit.php?id=' . $id . '#documents');
}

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

    // Several batches (migration 042). The main one stays if still ticked, else the first ticked.
    $batchIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['batch_ids'] ?? [])), static fn($b) => $b > 0)));
    $form['batch_ids'] = $batchIds;
    $form['batch_id'] = in_array((int)($student['batch_id'] ?? 0), $batchIds, true) ? (int)$student['batch_id'] : ($batchIds[0] ?? null);

    try {
        $savedId = Student::save($id, $form, $password);
        Batch::setFor($savedId, $batchIds, (int)(Auth::user()['id'] ?? 0) ?: null);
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

if ($student && $_SERVER['REQUEST_METHOD'] === 'GET') {
    StudentRecord::viewed(Auth::user(), $id, 'admin/student_edit.php');
}
$record = $student ? StudentRecord::of($id) : [];
$batches = Student::batchOptions();
$form['batch_ids'] ??= $student ? Batch::idsOf($id) : [];
// Switched-off batches are offered only to a student already in one.
$activeBatches = Batch::options(true);
$history = $student ? Db::all(
    "SELECT a.id, a.mode, a.status, a.score, a.max_score, a.started_at, a.chapter_ids, p.name AS pattern_name, c.name AS chapter_name
       FROM quiz_attempts a
       LEFT JOIN exam_patterns p ON p.id = a.pattern_id
       LEFT JOIN chapters c ON c.id = a.chapter_id
      WHERE a.student_id = ?
      ORDER BY a.started_at DESC LIMIT 10",
    [$id]
) : [];

// A user (own account) belongs to the Users list, and is named, not numbered.
$isUserRow = $student && Student::type($student) === Student::TYPE_USER;
$pageTitle = $student ? ($isUserRow ? 'User ' . $student['name'] : 'Student ' . $student['roll_no']) : 'Add a student';
$area      = AREA_ADMIN;
$navKey    = $isUserRow ? 'users' : 'students';
require __DIR__ . '/../includes/header.php';
?>

<p><a class="btn btn-sm" href="<?= e(url($isUserRow ? 'admin/users.php' : 'admin/students.php')) ?>">← Back to <?= $isUserRow ? 'users' : 'students' ?></a></p>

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
                <?php if (Branch::on()):
                    $brOptions = Branch::options();
                    $brNow = (int)($form['branch_id'] ?? 0) ?: (Branch::limited() ? (int)array_key_first($brOptions) : 0); ?>
                    <div class="form-group">
                        <label class="form-label" for="s-branch">Branch</label>
                        <select id="s-branch" name="branch_id" class="form-control">
                            <?php if (!Branch::limited()): ?><option value="">No branch</option><?php endif; ?>
                            <?php foreach ($brOptions as $brId => $brName): ?><option value="<?= (int)$brId ?>" <?= $brNow === $brId ? 'selected' : '' ?>><?= e($brName) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <fieldset class="form-group se-batches">
                    <legend class="form-label">Batches <span class="cell-sub">tick every batch they are in</span></legend>
                    <?php $shownBatches = array_filter($batches, static fn($bname, $bid) => isset($activeBatches[$bid]) || in_array($bid, $form['batch_ids'], true), ARRAY_FILTER_USE_BOTH); ?>
                    <?php if (!$shownBatches): ?>
                        <span class="cell-sub">No batches yet. <a href="<?= e(url('admin/batches.php')) ?>">Add one</a>.</span>
                    <?php endif; ?>
                    <div class="se-batch-list">
                        <?php foreach ($shownBatches as $bid => $bname): ?>
                            <label><input type="checkbox" name="batch_ids[]" value="<?= (int)$bid ?>" <?= in_array($bid, $form['batch_ids'], true) ? 'checked' : '' ?>><span><?= e($bname) ?><?= isset($activeBatches[$bid]) ? '' : ' (off)' ?><?= $student && (int)$bid === (int)($student['batch_id'] ?? 0) ? ' · main' : '' ?></span></label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
                <style>
                    .se-batches { border: 0; padding: 0; margin: 0 0 var(--space-3); min-width: 0; }
                    .se-batch-list { display: flex; flex-wrap: wrap; gap: var(--space-2); }
                    .se-batch-list label { margin: 0; cursor: pointer; }
                    .se-batch-list input { position: absolute; opacity: 0; width: 1px; height: 1px; }
                    .se-batch-list span { display: inline-block; padding: 5px 12px; border-radius: var(--radius-pill); border: 1px solid var(--border); background: var(--surface-raised); color: var(--text-secondary); font-size: 13px; }
                    .se-batch-list input:checked + span { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); font-weight: 600; }
                    .se-batch-list input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: 2px; }
                </style>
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

<?php if ($student && StudentRecord::ready()): ?>
    <form method="post" action="student_edit.php?id=<?= $id ?>" enctype="multipart/form-data" class="panel" id="record" style="margin-top: var(--space-5);">
        <div class="panel-head">Details</div>
        <div class="panel-body">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="record"><input type="hidden" name="id" value="<?= $id ?>">
            <div style="display: flex; gap: var(--space-4); flex-wrap: wrap; align-items: flex-start;">
                <div style="width: 120px; text-align: center;">
                    <?php if (!empty($record['photo'])): ?>
                        <img src="<?= e(url('admin/student_photo.php?id=' . $id)) ?>" alt="Photo of <?= e((string)$student['name']) ?>" style="width: 120px; height: 150px; object-fit: cover; border-radius: var(--radius); border: 1px solid var(--border);">
                        <label class="check-inline cell-sub"><input type="checkbox" name="remove_photo" value="1"> <span>Remove</span></label>
                    <?php else: ?>
                        <div class="cell-sub" style="width: 120px; height: 150px; border: 1px dashed var(--border); border-radius: var(--radius); display: flex; align-items: center; justify-content: center;">No photo</div>
                    <?php endif; ?>
                </div>
                <div style="flex: 1; min-width: 260px;">
                    <div class="field-row">
                        <div class="form-group"><label class="form-label" for="r-adm">Admission number <span class="cell-sub">empty: made for you</span></label>
                            <input type="text" id="r-adm" name="admission_no" class="form-control" maxlength="30" value="<?= e((string)($record['admission_no'] ?? '')) ?>" placeholder="<?= e(StudentRecord::nextAdmissionNo()) ?>"></div>
                        <div class="form-group"><label class="form-label" for="r-on">Admitted on</label>
                            <input type="date" id="r-on" name="admitted_on" class="form-control" value="<?= e((string)($record['admitted_on'] ?? '')) ?>"></div>
                        <div class="form-group"><label class="form-label" for="r-dob">Date of birth</label>
                            <input type="date" id="r-dob" name="dob" class="form-control" value="<?= e((string)($record['dob'] ?? '')) ?>" max="<?= e(date('Y-m-d')) ?>"></div>
                        <div class="form-group"><label class="form-label" for="r-g">Gender</label>
                            <select id="r-g" name="gender" class="form-control"><option value="">—</option>
                                <?php foreach (StudentRecord::GENDERS as $gk => $gl): ?><option value="<?= e($gk) ?>" <?= ($record['gender'] ?? '') === $gk ? 'selected' : '' ?>><?= e($gl) ?></option><?php endforeach; ?>
                            </select></div>
                    </div>
                    <div class="field-row">
                        <div class="form-group grow-2"><label class="form-label" for="r-school">School</label>
                            <input type="text" id="r-school" name="school" class="form-control" maxlength="160" value="<?= e((string)($record['school'] ?? '')) ?>"></div>
                        <div class="form-group"><label class="form-label" for="r-class">Class</label>
                            <input type="text" id="r-class" name="class_level" class="form-control" maxlength="40" value="<?= e((string)($record['class_level'] ?? '')) ?>" placeholder="Class 11"></div>
                    </div>
                    <div class="form-group"><label class="form-label" for="r-addr">Address</label>
                        <input type="text" id="r-addr" name="address" class="form-control" maxlength="300" value="<?= e((string)($record['address'] ?? '')) ?>"></div>
                    <div class="field-row">
                        <div class="form-group grow-2"><label class="form-label" for="r-en">Emergency contact</label>
                            <input type="text" id="r-en" name="emergency_name" class="form-control" maxlength="80" value="<?= e((string)($record['emergency_name'] ?? '')) ?>"></div>
                        <div class="form-group"><label class="form-label" for="r-er">Relation</label>
                            <input type="text" id="r-er" name="emergency_relation" class="form-control" maxlength="40" value="<?= e((string)($record['emergency_relation'] ?? '')) ?>" placeholder="Mother"></div>
                        <div class="form-group"><label class="form-label" for="r-ep">Their mobile</label>
                            <input type="tel" id="r-ep" name="emergency_phone" class="form-control" maxlength="10" inputmode="numeric" value="<?= e((string)($record['emergency_phone'] ?? '')) ?>"></div>
                    </div>
                    <div class="form-group"><label class="form-label" for="r-photo">Photo <span class="cell-sub">JPG, PNG or WEBP, up to <?= e(Notes::size(StudentRecord::PHOTO_BYTES)) ?>; a new one replaces the old</span></label>
                        <input type="file" id="r-photo" name="photo" class="form-control" accept=".jpg,.jpeg,.png,.webp"></div>
                    <p class="cell-sub" style="margin-top: 0;">No Aadhaar or other identity number is kept here. Teachers of the student's batches see the photo, nothing else of these details.</p>
                    <button type="submit" class="btn btn-primary">Save details</button>
                </div>
            </div>
        </div>
    </form>
<?php endif; ?>

<?php if ($student && StudentDocs::ready()): $docs = StudentDocs::of($id); ?>
    <div class="panel" id="documents" style="margin-top: var(--space-5);">
        <div class="panel-head">Documents</div>
        <?php if ($docs): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Document</th><th>Added</th><th>Checked</th><th class="actions"></th></tr></thead>
                    <tbody>
                    <?php foreach ($docs as $d): ?>
                        <tr>
                            <td class="cell-main"><a href="<?= e(url('admin/student_doc.php?id=' . (int)$d['id'])) ?>" target="_blank" rel="noopener"><?= e((string)$d['title']) ?></a>
                                <span class="cell-sub" style="display: block;"><?= e(StudentDocs::KINDS[$d['kind']] ?? '') ?> · <?= e(strtoupper((string)$d['file_ext'])) ?></span></td>
                            <td class="cell-sub"><?= e(fmt_datetime((string)$d['created_at'])) ?><?= $d['uploaded_name'] ? '<br>' . e((string)$d['uploaded_name']) : '' ?></td>
                            <td><?= $d['verified_at'] ? '<span class="pill pill-ok">Checked</span><span class="cell-sub" style="display: block;">' . e((string)($d['verified_name'] ?? '')) . '</span>' : '<span class="cell-sub">Not yet</span>' ?></td>
                            <td class="actions">
                                <form method="post" action="student_edit.php?id=<?= $id ?>" class="inline-form">
                                    <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="doc_id" value="<?= (int)$d['id'] ?>">
                                    <button type="submit" name="action" value="<?= $d['verified_at'] ? 'doc_unverify' : 'doc_verify' ?>" class="btn btn-sm"><?= $d['verified_at'] ? 'Take the mark off' : 'Checked against original' ?></button>
                                    <button type="submit" name="action" value="doc_delete" class="btn btn-sm btn-danger" onclick="return confirm('Delete this document and its file?');">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <form method="post" action="student_edit.php?id=<?= $id ?>" enctype="multipart/form-data" class="panel-body">
            <?= csrf_field() ?><input type="hidden" name="action" value="doc_add"><input type="hidden" name="id" value="<?= $id ?>">
            <div class="field-row" style="align-items: flex-end;">
                <div class="form-group"><label class="form-label" for="d-kind">Kind</label>
                    <select id="d-kind" name="kind" class="form-control"><?php foreach (StudentDocs::KINDS as $dk => $dl): ?><option value="<?= e($dk) ?>"><?= e($dl) ?></option><?php endforeach; ?></select></div>
                <div class="form-group grow-2"><label class="form-label" for="d-title">Title <span class="cell-sub">optional</span></label>
                    <input type="text" id="d-title" name="title" class="form-control" maxlength="120" placeholder="Class 10 marksheet"></div>
                <div class="form-group grow-2"><label class="form-label" for="d-file">File <span class="cell-sub">PDF or a picture, up to <?= e(Notes::size(Homework::maxBytes())) ?></span></label>
                    <input type="file" id="d-file" name="file" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp" required></div>
                <div class="form-group"><button type="submit" class="btn btn-primary">Add</button></div>
            </div>
            <p class="cell-sub" style="margin: 0;">Never type an Aadhaar or other identity number, here or in a title. The student and their parents can open these; they cannot change them.</p>
        </form>
    </div>
<?php endif; ?>

<?php if ($student):
    $own = Access::saved('person:' . $id);
    $typeAud = Student::type($student);
    $saved = Access::saved($typeAud);
    $ownUntil = null;
    foreach ($own as $r) { $ownUntil = $r['expires_at'] ?: $ownUntil; }
    $devices = (int)Db::value('SELECT COUNT(*) FROM student_sessions WHERE student_id = ?', [$id]); ?>
    <?php // Teachers' notes on this student (migration 046): staff see every note, with who wrote it.
    $tNotes = [];
    try {
        $tNotes = Db::all("SELECT f.body, f.show_student, f.created_at, COALESCE(NULLIF(u.display_name, ''), u.username) AS who
                             FROM teacher_feedback f LEFT JOIN admin_users u ON u.id = f.admin_user_id WHERE f.student_id = ? ORDER BY f.id DESC LIMIT 20", [$id]);
    } catch (PDOException $e) {
        // Before migration 046.
    }
    if ($tNotes): ?>
        <div class="panel" id="teacher-notes" style="margin-top: var(--space-5);">
            <div class="panel-head">Teachers' notes</div>
            <div class="panel-body">
                <?php foreach ($tNotes as $tn): ?>
                    <div style="padding: 8px 0; border-top: 1px solid var(--border);">
                        <div style="white-space: pre-wrap;"><?= e((string)$tn['body']) ?></div>
                        <span class="cell-sub"><?= e((string)($tn['who'] ?? 'A former teacher')) ?> · <?= e(fmt_datetime((string)$tn['created_at'])) ?> · <?= $tn['show_student'] ? 'shown to the student' : 'staff only' ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
    <?php // Parents and guardians (migration 054): admin only, never a teacher (F8).
    if (Features::visible('parents') && Guardian::ready() && StaffAccess::allows('people.parents')):
        $parents = Guardian::forStudent($id);
        // What the student gave for a parent when agreeing (an email, a mobile or both).
        $gave = Consent::guardianOf($id);
        $guardianHint = implode(', ', array_filter($gave)); ?>
        <div class="panel" id="parents" style="margin-top: var(--space-5);">
            <div class="panel-head">Parents and guardians</div>
            <div class="panel-body">
                <?php if ($parents): ?>
                    <?php foreach ($parents as $p): ?>
                        <div style="display: flex; justify-content: space-between; gap: 10px; align-items: center; padding: 8px 0; border-top: 1px solid var(--border); flex-wrap: wrap;">
                            <span><b><?= e((string)$p['name']) ?></b> <span class="cell-sub"><?= e(Guardian::RELATIONS[$p['relation']] ?? '') ?> · <?= e((string)$p['email']) ?><?= $p['phone'] ? ' · ' . e((string)$p['phone']) : '' ?> · <?= $p['last_login_at'] ? 'last signed in ' . e(fmt_datetime((string)$p['last_login_at'])) : 'not signed in yet' ?></span>
                                <?php // Migration 084: who joined them, and whether the parent has confirmed. ?>
                                <span class="cell-sub" style="display: block;"><?= ($p['source'] ?? 'staff') === 'student'
                                    ? ($p['confirmed_at'] !== null ? 'Named by the student; the parent confirmed on ' . e(fmt_datetime((string)$p['confirmed_at'])) : '<span class="pill pill-warn">Waiting</span> Named by the student; the parent has not confirmed yet, so they see nothing. Add them here to confirm for them.')
                                    : 'Added by the institute' ?></span></span>
                            <form method="post" action="student_edit.php?id=<?= $id ?>" class="inline-form" onsubmit="return confirm('Take this parent off the student?');">
                                <?= csrf_field() ?><input type="hidden" name="action" value="parent_remove"><input type="hidden" name="parent_id" value="<?= (int)$p['id'] ?>">
                                <button type="submit" class="btn btn-sm">Remove</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="cell-sub" style="margin-top: 0;">No parent added. A parent added here signs in at the parent sign-in page with a code sent to their email, and sees this student's attendance, homework, results and the teachers' notes the student sees.</p>
                <?php endif; ?>
                <?php if ($guardianHint !== ''): ?><p class="cell-sub">When agreeing, the student named a parent or guardian: <?= e($guardianHint) ?></p><?php endif; ?>
                <form method="post" action="student_edit.php?id=<?= $id ?>" class="field-row" style="align-items: flex-end; margin-top: var(--space-3);">
                    <?= csrf_field() ?><input type="hidden" name="action" value="parent_add">
                    <div class="form-group"><label class="form-label" for="pa-rel">Relation</label>
                        <select id="pa-rel" name="relation" class="form-control"><?php foreach (Guardian::RELATIONS as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
                    <div class="form-group grow-2"><label class="form-label" for="pa-name">Name</label><input type="text" id="pa-name" name="name" class="form-control" maxlength="80" required></div>
                    <div class="form-group grow-2"><label class="form-label" for="pa-email">Email</label><input type="email" id="pa-email" name="email" class="form-control" maxlength="160" required value="<?= e((string)($gave['email'] ?? '')) ?>"></div>
                    <div class="form-group"><label class="form-label" for="pa-phone">Mobile <span class="cell-sub">optional</span></label><input type="tel" id="pa-phone" name="phone" class="form-control" maxlength="15" value="<?= e((string)($gave['phone'] ?? '')) ?>"></div>
                    <div class="form-group"><button type="submit" class="btn btn-primary">Add parent</button></div>
                </form>
            </div>
        </div>
    <?php endif; ?>
    <?php $nowPlan = Plans::active($id); $planList = Plans::all(); $planHist = Plans::history($id); ?>
    <div class="panel" id="plan" style="margin-top: var(--space-5);">
        <div class="panel-head">Plan</div>
        <div class="panel-body">
            <?php if ($typeAud === Student::TYPE_STUDENT): ?>
                <p class="hint">An institute student needs no plan: what Feature access gives institute students always applies to them.</p>
            <?php endif; ?>
            <p><?= $nowPlan
                ? 'Now on <strong>' . e($nowPlan['plan_name']) . '</strong> until ' . e(fmt_datetime($nowPlan['ends_at'])) . '.'
                : 'No plan now.' ?></p>
            <?php if ($planList): ?>
                <form method="post" action="student_edit.php?id=<?= $id ?>" class="field-row" style="align-items: flex-end;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="plan_give">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <div class="form-group">
                        <label class="form-label" for="pg-plan">Give a plan</label>
                        <select id="pg-plan" name="plan_id" class="form-control">
                            <?php foreach ($planList as $p): ?>
                                <option value="<?= (int)$p['id'] ?>"><?= e($p['name'] . ' · ' . (int)$p['days'] . ' days') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="pg-days">Days (optional)</label>
                        <input type="number" id="pg-days" name="plan_days" class="form-control" min="1" max="3650" placeholder="As the plan" style="width: 130px;">
                    </div>
                    <div class="form-group grow-2">
                        <label class="form-label" for="pg-note">Note (optional)</label>
                        <input type="text" id="pg-note" name="plan_note" class="form-control" maxlength="200" placeholder="Paid at the office, receipt 1042">
                    </div>
                    <div class="form-group"><button type="submit" class="btn btn-primary">Give plan</button></div>
                </form>
            <?php endif; ?>
            <?php if ($nowPlan): ?>
                <form method="post" action="student_edit.php?id=<?= $id ?>" onsubmit="return confirm('End this student\'s plan now?');" style="margin-top: var(--space-2);">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="plan_end">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <button type="submit" class="btn btn-sm btn-danger">End the plan now</button>
                </form>
            <?php endif; ?>
            <?php if ($planHist): ?>
                <div class="table-wrap" style="margin-top: var(--space-3);">
                    <table class="table">
                        <thead><tr><th>Plan</th><th>From</th><th>Until</th><th>How</th><th class="num">Paid</th></tr></thead>
                        <tbody>
                        <?php foreach ($planHist as $h): ?>
                            <tr>
                                <td><?= e($h['plan_name']) ?></td>
                                <td><?= e(fmt_datetime($h['starts_at'])) ?></td>
                                <td><?= e(fmt_datetime($h['ends_at'])) ?></td>
                                <td><?= e(['payment' => 'Paid online', 'redeem' => 'Redeem code', 'staff' => 'Given by ' . ($h['created_by'] ?: 'staff')][$h['source']] ?? $h['source']) ?><?= $h['note'] ? '<div class="cell-sub">' . e($h['note']) . '</div>' : '' ?></td>
                                <td class="num"><?= (int)$h['amount_paise'] ? e(Plans::money((int)$h['amount_paise'])) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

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
