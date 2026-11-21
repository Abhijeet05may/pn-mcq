<?php
/**
 * One enquiry (lib/Enquiry.php, Phase 7): its details, its story of notes
 * and calls, what happens next (follow-up day, demo class, lost with a
 * reason), and admission into a student account. Kept to the admin's
 * branches.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('crm');

$me = Auth::user();
$id = (int)($_GET['id'] ?? 0);
$en = Enquiry::find($id);
if (!$en) {
    flash('That enquiry is not one you can open.', 'error');
    redirect('admin/enquiries.php');
}
$errors = [];
$newPass = $_SESSION['_enquiry_pass'] ?? null;
unset($_SESSION['_enquiry_pass']);
$back = 'admin/enquiry.php?id=' . $id;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        switch ($action) {
            case 'note':
                Enquiry::note($me, $id, (string)($_POST['body'] ?? ''), ($_POST['kind'] ?? '') === 'call' ? 'call' : 'note');
                redirect($back . '#story');
            case 'status':
                Enquiry::setStatus($me, $id, (string)($_POST['status'] ?? ''), $_POST);
                flash('Saved.');
                redirect($back);
            case 'edit':
                Enquiry::update($me, $id, $_POST);
                flash('Details saved.');
                redirect($back);
            case 'admit':
                $r = Enquiry::admit($me, $id, $_POST);
                $_SESSION['_enquiry_pass'] = $r;
                flash('Admitted: the student account is made.');
                redirect($back);
            case 'delete':
                Enquiry::delete($me, $id);
                flash('Enquiry deleted.');
                redirect('admin/enquiries.php');
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
    $en = Enquiry::find($id);
}

$notes = Enquiry::notes($id);
$batches = Db::all('SELECT b.id, b.name FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
$staffList = Db::all("SELECT id, display_name FROM admin_users WHERE is_active = 1 AND role IN ('admin','superadmin') ORDER BY display_name");
$open = in_array($en['status'], Enquiry::OPEN, true);

$pageTitle = 'Enquiry: ' . $en['name'];
$navKey    = 'enquiries';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>
<?php if ($newPass && (int)$newPass['student_id'] === (int)$en['student_id']): ?>
    <div class="notice notice-success">
        Give the student their sign-in: roll number <b><?= e((string)$en['roll_no']) ?></b>, password <b><?= e((string)$newPass['password']) ?></b>. It is shown only now; they can change it after signing in.
    </div>
<?php endif; ?>

<p style="margin-top: 0;"><a href="<?= e(url('admin/enquiries.php')) ?>">&lsaquo; All enquiries</a></p>

<div class="panel">
    <div class="panel-body" style="display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap;">
        <div>
            <span class="pill <?= $en['status'] === 'admitted' ? 'pill-ok' : ($en['status'] === 'lost' ? 'pill-danger' : '') ?>"><?= e(Enquiry::STATUS[$en['status']]) ?></span>
            <span class="cell-sub"><?= e(Enquiry::SOURCES[$en['source']] ?? '') ?> · came on <?= e(fmt_datetime((string)$en['created_at'])) ?></span>
            <p style="margin: 8px 0 0;"><?= e(implode(' · ', array_filter([(string)$en['phone'], (string)$en['email'], $en['parent_name'] ? 'Parent: ' . $en['parent_name'] : '']))) ?></p>
            <p class="cell-sub" style="margin: 4px 0 0;">
                <?= e(implode(' · ', array_filter([(string)$en['course'], (string)$en['batch_name'], $en['assigned_name'] ? 'Looked after by ' . $en['assigned_name'] : '',
                    $en['next_follow_up'] && $open ? 'Follow up on ' . date('j M Y', (int)strtotime((string)$en['next_follow_up'])) : '',
                    $en['demo_at'] ? 'Demo class ' . date('j M, g:i a', (int)strtotime((string)$en['demo_at'])) : '',
                    $en['status'] === 'lost' ? 'Lost: ' . $en['lost_reason'] : '']))) ?>
            </p>
            <?php if ($en['student_id']): ?><p style="margin: 6px 0 0;">Student account: <a href="<?= e(url('admin/student_edit.php?id=' . (int)$en['student_id'])) ?>"><?= e((string)$en['student_name']) ?> (<?= e((string)$en['roll_no']) ?>)</a></p><?php endif; ?>
        </div>
        <?php if ($en['status'] !== 'admitted'): ?>
            <form method="post" action="enquiry.php?id=<?= $id ?>" onsubmit="return confirm('Delete this enquiry and its notes?');">
                <?= csrf_field() ?><input type="hidden" name="action" value="delete">
                <button type="submit" class="btn btn-sm btn-danger">Delete</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($en['status'] !== 'admitted'): ?>
    <div class="panel">
        <div class="panel-head">What happens next</div>
        <div class="panel-body">
            <div class="enq-steps">
                <form method="post" action="enquiry.php?id=<?= $id ?>" class="enq-step">
                    <?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="status" value="follow_up">
                    <label class="form-label" for="s-fu">Follow up on</label>
                    <input type="date" id="s-fu" name="next_follow_up" class="form-control" required value="<?= e(date('Y-m-d', strtotime('+2 days'))) ?>">
                    <button type="submit" class="btn btn-sm">Set follow-up</button>
                </form>
                <form method="post" action="enquiry.php?id=<?= $id ?>" class="enq-step">
                    <?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="status" value="demo">
                    <label class="form-label" for="s-demo">Demo class on</label>
                    <input type="datetime-local" id="s-demo" name="demo_at" class="form-control" required>
                    <button type="submit" class="btn btn-sm">Book demo class</button>
                </form>
                <form method="post" action="enquiry.php?id=<?= $id ?>" class="enq-step">
                    <?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="status" value="lost">
                    <label class="form-label" for="s-lost">Lost, because</label>
                    <input type="text" id="s-lost" name="lost_reason" class="form-control" maxlength="200" required placeholder="Fees, distance, joined elsewhere...">
                    <button type="submit" class="btn btn-sm">Mark lost</button>
                </form>
            </div>
        </div>
    </div>

    <div class="panel" id="admit">
        <div class="panel-head">Admit</div>
        <div class="panel-body">
            <?php if (!$batches): ?>
                <span class="cell-sub">Make a batch first, under Courses &amp; batches.</span>
            <?php else: ?>
                <form method="post" action="enquiry.php?id=<?= $id ?>#admit">
                    <?= csrf_field() ?><input type="hidden" name="action" value="admit">
                    <div class="field-row">
                        <div class="form-group"><label class="form-label" for="a-batch">Batch</label>
                            <select id="a-batch" name="batch_id" class="form-control" required><option value="">Choose</option>
                                <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$en['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?></select></div>
                        <div class="form-group"><label class="form-label" for="a-roll">Roll number</label><input type="text" id="a-roll" name="roll_no" class="form-control" maxlength="30" required placeholder="JEE27-014"></div>
                    </div>
                    <p class="cell-sub" style="margin: 0 0 8px;">A parent account too, if you have the parent's email (they sign in with a code sent to it):</p>
                    <div class="field-row">
                        <div class="form-group"><label class="form-label" for="a-rel">Relation</label>
                            <select id="a-rel" name="relation" class="form-control"><?php foreach (Guardian::RELATIONS as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
                        <div class="form-group grow-2"><label class="form-label" for="a-pname">Parent's name</label><input type="text" id="a-pname" name="parent_name" class="form-control" maxlength="80" value="<?= e((string)$en['parent_name']) ?>"></div>
                        <div class="form-group grow-2"><label class="form-label" for="a-pemail">Parent's email <span class="cell-sub">optional</span></label><input type="email" id="a-pemail" name="parent_email" class="form-control" maxlength="160"></div>
                    </div>
                    <button type="submit" class="btn btn-primary" onclick="return confirm('Make the student account now?');">Admit and make the account</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<div class="panel" id="story">
    <div class="panel-head">The story</div>
    <div class="panel-body">
        <form method="post" action="enquiry.php?id=<?= $id ?>#story" class="field-row" style="align-items: flex-end;">
            <?= csrf_field() ?><input type="hidden" name="action" value="note">
            <div class="form-group"><label class="form-label" for="n-kind">What</label>
                <select id="n-kind" name="kind" class="form-control"><option value="call">A call</option><option value="note">A note</option></select></div>
            <div class="form-group grow-2"><label class="form-label" for="n-body">What was said</label><input type="text" id="n-body" name="body" class="form-control" maxlength="2000" required></div>
            <div class="form-group"><button type="submit" class="btn">Add</button></div>
        </form>
        <?php foreach ($notes as $n): ?>
            <div style="padding: 8px 0; border-top: 1px solid var(--border);">
                <span class="pill"><?= $n['kind'] === 'call' ? 'Call' : ($n['kind'] === 'status' ? 'State' : 'Note') ?></span>
                <span style="white-space: pre-wrap;"><?= e((string)$n['body']) ?></span>
                <span class="cell-sub" style="display: block;"><?= e((string)($n['staff_name'] ?? '')) ?> · <?= e(fmt_datetime((string)$n['created_at'])) ?></span>
            </div>
        <?php endforeach; ?>
        <?php if (!$notes): ?><span class="cell-sub">Nothing noted yet.</span><?php endif; ?>
    </div>
</div>

<details class="panel">
    <summary class="panel-head" style="cursor: pointer;">Change the details</summary>
    <div class="panel-body">
        <form method="post" action="enquiry.php?id=<?= $id ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="edit">
            <div class="field-row">
                <div class="form-group grow-2"><label class="form-label" for="d-name">Name</label><input type="text" id="d-name" name="name" class="form-control" maxlength="80" required value="<?= e((string)$en['name']) ?>"></div>
                <div class="form-group"><label class="form-label" for="d-phone">Mobile</label><input type="tel" id="d-phone" name="phone" class="form-control" maxlength="15" value="<?= e((string)$en['phone']) ?>"></div>
                <div class="form-group grow-2"><label class="form-label" for="d-email">Email</label><input type="email" id="d-email" name="email" class="form-control" maxlength="160" value="<?= e((string)$en['email']) ?>"></div>
                <div class="form-group grow-2"><label class="form-label" for="d-parent">Parent's name</label><input type="text" id="d-parent" name="parent_name" class="form-control" maxlength="80" value="<?= e((string)$en['parent_name']) ?>"></div>
            </div>
            <div class="field-row">
                <div class="form-group"><label class="form-label" for="d-course">Course</label>
                    <select id="d-course" name="course" class="form-control"><option value="">Not sure yet</option>
                        <?php foreach (Course::names(true) as $c): ?><option value="<?= e($c) ?>" <?= $en['course'] === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="form-label" for="d-batch">Batch</label>
                    <select id="d-batch" name="batch_id" class="form-control"><option value="0">—</option>
                        <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$en['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="form-label" for="d-src">How they came</label>
                    <select id="d-src" name="source" class="form-control"><?php foreach (Enquiry::SOURCES as $k => $label): ?><option value="<?= e($k) ?>" <?= $en['source'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="form-label" for="d-next">Follow up on</label><input type="date" id="d-next" name="next_follow_up" class="form-control" value="<?= e((string)$en['next_follow_up']) ?>"></div>
                <div class="form-group"><label class="form-label" for="d-who">Looked after by</label>
                    <select id="d-who" name="assigned_to" class="form-control"><option value="0">—</option>
                        <?php foreach ($staffList as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$en['assigned_to'] === (int)$s['id'] ? 'selected' : '' ?>><?= e((string)$s['display_name']) ?></option><?php endforeach; ?></select></div>
            </div>
            <button type="submit" class="btn">Save details</button>
        </form>
    </div>
</details>

<style>
    .enq-steps { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px; }
    .enq-step { display: grid; gap: 6px; align-content: start; padding: 12px; background: var(--surface-sunken); border: 1px solid var(--border); border-radius: var(--radius); }
    .enq-step .btn { justify-self: start; }
</style>

<?php require __DIR__ . '/../includes/footer.php'; ?>
