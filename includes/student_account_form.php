<?php
/**
 * A student's account fields (roll number, name, contact, branch, batches,
 * type, sign-in, password), in two columns. One copy, drawn inside the Add /
 * Edit window on admin/students.php (and the Edit window on admin/users.php,
 * 1.92.1) and on the full admin/student_edit.php page (1.92.0). It draws fields only: the caller prints the <form>, the
 * token, the id and the buttons. Saving is admin/student_edit.php's.
 *
 * $form    what to show (the account, or what was typed and came back)
 * $student the account as stored, or null for a new one
 * $choice  the password choice: keep (an account only), generate or type
 * $px      the start of the fields' ids, so two forms on one page do not share them
 */
function student_account_fields(array $form, ?array $student, string $choice, string $px = 's'): void
{
    $id = (int)($student['id'] ?? 0);
    $batches = Student::batchOptions();
    // Switched-off batches are offered only to a student already in one.
    $activeBatches = Batch::options(true);
    $ticked = array_map('intval', (array)($form['batch_ids'] ?? []));
    $shownBatches = array_filter($batches, static fn($bname, $bid) => isset($activeBatches[$bid]) || in_array($bid, $ticked, true), ARRAY_FILTER_USE_BOTH);
    $type = Student::type($form + ['signup_source' => $student['signup_source'] ?? 'staff']);
    ?>
    <div class="sa-cols">
      <div class="sa-col">
        <div class="sa-grid">
            <div class="form-group">
                <label class="form-label" for="<?= $px ?>-roll">Roll number</label>
                <input type="text" id="<?= $px ?>-roll" name="roll_no" class="form-control" maxlength="30" required value="<?= e((string)$form['roll_no']) ?>" placeholder="JEE27-014">
            </div>
            <div class="form-group">
                <label class="form-label" for="<?= $px ?>-name">Name</label>
                <input type="text" id="<?= $px ?>-name" name="name" class="form-control" maxlength="120" required value="<?= e((string)$form['name']) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="<?= $px ?>-phone">Phone</label>
                <input type="text" id="<?= $px ?>-phone" name="phone" class="form-control" maxlength="30" value="<?= e((string)($form['phone'] ?? '')) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="<?= $px ?>-email">Email</label>
                <input type="email" id="<?= $px ?>-email" name="email" class="form-control" maxlength="160" value="<?= e((string)($form['email'] ?? '')) ?>">
            </div>
            <?php if (Branch::on()):
                $brOptions = Branch::options();
                $brNow = (int)($form['branch_id'] ?? 0) ?: (Branch::limited() ? (int)array_key_first($brOptions) : 0); ?>
                <div class="form-group">
                    <label class="form-label" for="<?= $px ?>-branch">Branch</label>
                    <select id="<?= $px ?>-branch" name="branch_id" class="form-control">
                        <?php if (!Branch::limited()): ?><option value="">No branch</option><?php endif; ?>
                        <?php foreach ($brOptions as $brId => $brName): ?><option value="<?= (int)$brId ?>" <?= $brNow === $brId ? 'selected' : '' ?>><?= e($brName) ?></option><?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="form-group sa-wide">
                <label class="form-label" for="<?= $px ?>-type">Type</label>
                <select id="<?= $px ?>-type" name="account_type" class="form-control">
                    <option value="student" <?= $type === Student::TYPE_STUDENT ? 'selected' : '' ?>>Institute student — no limits, no plan needed</option>
                    <option value="user" <?= $type === Student::TYPE_USER ? 'selected' : '' ?>>User — free limits or a paid plan</option>
                </select>
            </div>
        </div>
        <?php if ($student && ($student['signup_source'] ?? 'staff') !== 'staff'): ?>
            <p class="hint">Made their own account (<?= e($student['signup_source'] === 'google' ? 'Google' : 'sign-up') ?>). Make them an institute student when they join a course; their tests and notebook stay as they are.</p>
        <?php endif; ?>
        <label class="check-inline sa-active">
            <input type="checkbox" name="is_active" value="1" <?= !empty($form['is_active']) ? 'checked' : '' ?>>
            <span>Account active: they can sign in</span>
        </label>
      </div>

      <div class="sa-col">
        <fieldset class="se-batches">
            <legend class="form-label">Batches <span class="cell-sub">tick every batch they are in</span></legend>
            <?php if (!$shownBatches): ?>
                <span class="cell-sub">No batches yet. <a href="<?= e(url('admin/batches.php')) ?>">Add one</a>.</span>
            <?php endif; ?>
            <div class="se-batch-list">
                <?php foreach ($shownBatches as $bid => $bname): ?>
                    <label><input type="checkbox" name="batch_ids[]" value="<?= (int)$bid ?>" <?= in_array($bid, $ticked, true) ? 'checked' : '' ?>><span><?= e($bname) ?><?= isset($activeBatches[$bid]) ? '' : ' (off)' ?><?= $student && (int)$bid === (int)($student['batch_id'] ?? 0) ? ' · main' : '' ?></span></label>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <fieldset class="se-batches sa-pass">
            <legend class="form-label">Password</legend>
            <?php if ($id > 0): ?>
                <label class="check-inline"><input type="radio" name="password_choice" value="keep" <?= $choice === 'keep' ? 'checked' : '' ?>> <span>Keep the current password</span></label>
            <?php endif; ?>
            <label class="check-inline"><input type="radio" name="password_choice" value="generate" <?= $choice === 'generate' ? 'checked' : '' ?>> <span><?= $id > 0 ? 'Make a new password for me' : 'Make a password for me' ?></span></label>
            <label class="check-inline"><input type="radio" name="password_choice" value="type" <?= $choice === 'type' ? 'checked' : '' ?>> <span>I will type one</span></label>
            <div class="form-group">
                <label class="form-label" for="<?= $px ?>-pass">Password <span class="cell-sub">at least six characters</span></label>
                <input type="text" id="<?= $px ?>-pass" name="password" class="form-control" autocomplete="new-password"
                       onfocus="this.form.querySelector('input[name=password_choice][value=type]').checked = true;">
            </div>
            <p class="hint">A student who forgets their password cannot see it again here. Make a new one and give them that.</p>
        </fieldset>
      </div>
    </div>
    <?php
}

/** The lists the window opens from (1.92.1): the value posted as `list` => the page it goes back to. */
const STUDENT_WINDOW_LISTS = ['students' => 'admin/students.php', 'users' => 'admin/users.php'];

/** The list page named by a posted or asked-for `list`, else the Students list. */
function student_window_list(string $list): string
{
    return STUDENT_WINDOW_LISTS[$list] ?? STUDENT_WINDOW_LISTS['students'];
}

/**
 * The Add / Edit window's form for the Students and Users lists: the fields
 * above, the reasons it came back, and the buttons. It posts to
 * admin/student_edit.php with from_list and list, which send the person back
 * to that list ($back, the list's own query) when it is saved, and back to
 * this window when it is not.
 */
function student_account_window(array $form, ?array $student, string $choice, array $errors, string $back, string $list = 'students'): void
{
    $id = (int)($student['id'] ?? 0);
    $list = isset(STUDENT_WINDOW_LISTS[$list]) ? $list : 'students';
    $close = url(student_window_list($list)) . $back;
    // A user (own account) is named, not numbered, as on their full page.
    $isUser = $student && Student::type($student) === Student::TYPE_USER;
    $sub = !$id ? 'An institute student. Their details, documents and parents are added after, on their page.'
        : ($isUser ? 'Their own account (sign-up or Google). Details, documents, parents, plan and access are on the full page.'
            : 'Roll number ' . (string)$student['roll_no'] . '. Details, documents, parents, plan and access are on the full page.');
    ?>
    <form method="post" action="<?= e(url('admin/student_edit.php') . ($id ? '?id=' . $id : '')) ?>" class="sa-form">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="from_list" value="1">
        <input type="hidden" name="list" value="<?= e($list) ?>">
        <input type="hidden" name="back" value="<?= e($back) ?>">
        <div class="pp-head">
            <div>
                <h2 id="pp-stu-title"><?= $id ? 'Edit ' . e((string)$student['name']) : 'Add a student' ?></h2>
                <p><?= e($sub) ?></p>
            </div>
            <a class="pp-x pp-close" href="<?= e($close) ?>" aria-label="Close">&times;</a>
        </div>
        <div class="pp-body">
            <?php foreach ($errors as $err): ?>
                <div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div>
            <?php endforeach; ?>
            <?php student_account_fields($form, $student, $choice, $id ? 'se' : 'sa'); ?>
        </div>
        <div class="pp-foot">
            <?php if ($id): ?><a class="grow sa-more" href="<?= e(url('admin/student_edit.php?id=' . $id)) ?>">More: details, documents, parents, plan, access →</a><?php else: ?><span class="grow"></span><?php endif; ?>
            <a class="btn pp-close" href="<?= e($close) ?>">Cancel</a>
            <button type="submit" class="btn btn-primary"><?= $id ? 'Save changes' : 'Add student' ?></button>
        </div>
    </form>
    <?php
}

/**
 * At the top of a list, under the header: the window's styles and script, and
 * a password just set from the window, shown this once (read from the session
 * and forgotten there).
 */
function student_window_top(): void
{
    $pass = $_SESSION['_student_pass'] ?? null;
    unset($_SESSION['_student_pass']);
    $row = $pass ? Student::find((int)$pass['id']) : null;
    echo pp_assets();
    if (!$row) {
        return;
    }
    $isUser = Student::type($row) === Student::TYPE_USER; ?>
    <div class="notice notice-info">
        Password for <strong><?= e((string)$row['name']) ?></strong><?= $isUser ? '' : ' (' . e((string)$row['roll_no']) . ')' ?>:
        <code style="font-size: 1.15em; user-select: all;"><?= e((string)$pass['password']) ?></code>
        — give it to the <?= $isUser ? 'person' : 'student' ?> now. It will not be shown again.
    </div>
    <?php
}

/**
 * At the foot of a list: the Add window (drawn here, when $withAdd), the Edit
 * window (fetched for the row pressed, from admin/student_edit.php?part=1),
 * either printed open when a save from it came back refused, and the script.
 * A [data-stu-edit] link opens Edit; without script it opens the full page.
 */
function student_window_dialogs(string $list, string $back, bool $withAdd): void
{
    $came = $_SESSION['_student_form'] ?? null;
    unset($_SESSION['_student_form']);
    $cameAdd = $came && (int)$came['id'] === 0;
    $cameEdit = $came && (int)$came['id'] > 0 ? Student::find((int)$came['id']) : null;
    if ($withAdd): ?>
        <dialog class="pp pp-stu" id="pp-stu-add" aria-labelledby="pp-stu-title"<?= $cameAdd ? ' open' : '' ?>>
            <?php student_account_window($cameAdd ? $came['form'] : ['roll_no' => '', 'name' => '', 'phone' => '', 'email' => '', 'batch_ids' => [], 'is_active' => 1],
                null, $cameAdd ? (string)$came['choice'] : 'generate', $cameAdd ? $came['errors'] : [], $back, $list); ?>
        </dialog>
    <?php endif; ?>
    <dialog class="pp pp-stu" id="pp-stu-edit" aria-labelledby="pp-stu-title"<?= $cameEdit ? ' open' : '' ?>>
        <?php if ($cameEdit) { student_account_window($came['form'] + ['batch_ids' => []], $cameEdit, (string)$came['choice'], $came['errors'], $back, $list); } ?>
    </dialog>
    <script>
      // Edit opens the person's own form in the window; without script, or if it
      // cannot be fetched, the link opens the full page as before.
      (function () {
        var dlg = document.getElementById('pp-stu-edit');
        if (!dlg || typeof dlg.showModal !== 'function') return;
        var back = <?= json_encode($back) ?>, list = <?= json_encode($list) ?>;
        document.addEventListener('click', function (e) {
          var a = e.target.closest('[data-stu-edit]');
          if (!a || e.ctrlKey || e.metaKey || e.shiftKey) return;
          e.preventDefault();
          var src = <?= json_encode(url('admin/student_edit.php')) ?> + '?part=1&id=' + encodeURIComponent(a.getAttribute('data-stu-edit'))
            + '&list=' + encodeURIComponent(list) + '&back=' + encodeURIComponent(back);
          fetch(src, { credentials: 'same-origin', headers: { 'Accept': 'text/html' } })
            .then(function (r) { return r.ok ? r.text() : ''; })
            .catch(function () { return ''; })
            .then(function (html) {
              if (html.indexOf('class="sa-form"') === -1) { location.href = a.href; return; }
              dlg.innerHTML = html;
              if (dlg.open) dlg.close();
              dlg.showModal();
              var first = dlg.querySelector('input[name=roll_no]');
              if (first) first.focus();
            });
        });
      })();
    </script>
    <?php
}
