<?php
/**
 * The admission desk (lib/Admission.php, release 1.64.0): one form admits
 * a student, with the record and photo, documents, the parent, the batch's
 * fee and the first payment. The password is shown once, from the session.
 * Kept to the admin's branches through Admission::batches().
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('admission');

$me = Auth::user();
$errors = [];
$old = [];
$done = $_SESSION['_admission_done'] ?? null;
unset($_SESSION['_admission_done']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        $r = Admission::desk($me, $_POST, $_FILES);
        $_SESSION['_admission_done'] = $r + ['name' => (string)($_POST['name'] ?? '')];
        flash('Admitted: the student account is made.');
        redirect('admin/admission.php');
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
        $old = $_POST;
    }
}

$v = static fn(string $k, string $default = ''): string => (string)($old[$k] ?? $default);
$batches = Admission::batches();
$fees = Admission::feeChoices();
$withParent = Guardian::on();

$pageTitle = 'Admission desk';
$navKey    = 'admission';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if ($done): ?>
    <div class="panel">
        <div class="panel-head">Admitted: <?= e((string)$done['name']) ?></div>
        <div class="panel-body">
            <p style="margin-top: 0;">Give the student their sign-in: roll number <b><?= e((string)$done['roll_no']) ?></b>, password <b><?= e((string)$done['password']) ?></b>. It is shown only now; they can change it after signing in.</p>
            <p>Admission number <b><?= e((string)$done['admission_no']) ?></b>.</p>
            <?php foreach ($done['warnings'] as $w): ?>
                <div class="notice notice-warn"><?= e($w) ?></div>
            <?php endforeach; ?>
            <p style="margin-bottom: 0; display: flex; gap: 8px; flex-wrap: wrap;">
                <a class="btn" href="<?= e(url('admin/student_edit.php?id=' . (int)$done['student_id'])) ?>">The student's page</a>
                <?php if ($done['payment_id'] && StaffAccess::allowsPage('admin/fee_receipt.php')): ?><a class="btn" href="<?= e(url('admin/fee_receipt.php?id=' . (int)$done['payment_id'])) ?>" target="_blank" rel="noopener">Print the receipt</a><?php endif; ?>
                <a class="btn btn-primary" href="<?= e(url('admin/admission.php')) ?>">Admit another</a>
            </p>
        </div>
    </div>
<?php endif; ?>

<?php if (!$batches): ?>
    <div class="panel"><div class="panel-body"><span class="cell-sub">Make a batch first, under Courses &amp; batches: a student is admitted into a batch.</span></div></div>
<?php else: ?>
<form method="post" action="admission.php" enctype="multipart/form-data" class="adm-form">
    <?= csrf_field() ?>

    <div class="panel">
        <div class="panel-head">The student</div>
        <div class="panel-body">
            <div class="field-row">
                <div class="form-group grow-2"><label class="form-label" for="a-name">Name</label>
                    <input type="text" id="a-name" name="name" class="form-control" maxlength="80" required data-rule="name" value="<?= e($v('name')) ?>"></div>
                <div class="form-group"><label class="form-label" for="a-phone">Mobile</label>
                    <input type="tel" id="a-phone" name="phone" class="form-control" maxlength="10" inputmode="numeric" data-rule="phone" value="<?= e($v('phone')) ?>"></div>
                <div class="form-group grow-2"><label class="form-label" for="a-email">Email</label>
                    <input type="email" id="a-email" name="email" class="form-control" maxlength="160" data-rule="email" value="<?= e($v('email')) ?>"></div>
            </div>
            <p class="cell-sub" style="margin: 0 0 12px;">A mobile number or an email, or both.</p>
            <div class="field-row">
                <div class="form-group"><label class="form-label" for="a-dob">Date of birth</label>
                    <input type="date" id="a-dob" name="dob" class="form-control" max="<?= e(date('Y-m-d')) ?>" value="<?= e($v('dob')) ?>"></div>
                <div class="form-group"><label class="form-label" for="a-g">Gender</label>
                    <select id="a-g" name="gender" class="form-control"><option value="">—</option>
                        <?php foreach (StudentRecord::GENDERS as $gk => $gl): ?><option value="<?= e($gk) ?>" <?= $v('gender') === $gk ? 'selected' : '' ?>><?= e($gl) ?></option><?php endforeach; ?>
                    </select></div>
                <div class="form-group grow-2"><label class="form-label" for="a-school">School</label>
                    <input type="text" id="a-school" name="school" class="form-control" maxlength="160" value="<?= e($v('school')) ?>"></div>
                <div class="form-group"><label class="form-label" for="a-class">Class</label>
                    <input type="text" id="a-class" name="class_level" class="form-control" maxlength="40" placeholder="Class 11" value="<?= e($v('class_level')) ?>"></div>
            </div>
            <div class="form-group"><label class="form-label" for="a-addr">Address</label>
                <input type="text" id="a-addr" name="address" class="form-control" maxlength="300" value="<?= e($v('address')) ?>"></div>
            <div class="field-row">
                <div class="form-group grow-2"><label class="form-label" for="a-en">Emergency contact</label>
                    <input type="text" id="a-en" name="emergency_name" class="form-control" maxlength="80" value="<?= e($v('emergency_name')) ?>"></div>
                <div class="form-group"><label class="form-label" for="a-er">Relation</label>
                    <input type="text" id="a-er" name="emergency_relation" class="form-control" maxlength="40" placeholder="Mother" value="<?= e($v('emergency_relation')) ?>"></div>
                <div class="form-group"><label class="form-label" for="a-ep">Their mobile</label>
                    <input type="tel" id="a-ep" name="emergency_phone" class="form-control" maxlength="10" inputmode="numeric" value="<?= e($v('emergency_phone')) ?>"></div>
            </div>
            <div class="form-group"><label class="form-label" for="a-photo">Photo <span class="cell-sub">JPG, PNG or WEBP, up to <?= e(Notes::size(StudentRecord::PHOTO_BYTES)) ?></span></label>
                <input type="file" id="a-photo" name="photo" class="form-control" accept=".jpg,.jpeg,.png,.webp"></div>
            <p class="cell-sub" style="margin: 0;">No Aadhaar or other identity number is kept, in a field or a document's title.</p>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">Batch and numbers</div>
        <div class="panel-body">
            <div class="field-row">
                <div class="form-group grow-2"><label class="form-label" for="a-batch">Batch</label>
                    <select id="a-batch" name="batch_id" class="form-control" required><option value="">Choose</option>
                        <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$v('batch_id') === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?><?= $b['category'] ? ' · ' . e((string)$b['category']) : '' ?></option><?php endforeach; ?>
                    </select></div>
                <div class="form-group"><label class="form-label" for="a-adm">Admission number <span class="cell-sub">empty: made for you</span></label>
                    <input type="text" id="a-adm" name="admission_no" class="form-control" maxlength="30" placeholder="<?= e(StudentRecord::nextAdmissionNo()) ?>" value="<?= e($v('admission_no')) ?>"></div>
                <div class="form-group"><label class="form-label" for="a-roll">Roll number <span class="cell-sub">empty: the admission number</span></label>
                    <input type="text" id="a-roll" name="roll_no" class="form-control" maxlength="30" value="<?= e($v('roll_no')) ?>"></div>
                <div class="form-group"><label class="form-label" for="a-on">Admitted on</label>
                    <input type="date" id="a-on" name="admitted_on" class="form-control" value="<?= e($v('admitted_on', date('Y-m-d'))) ?>"></div>
            </div>
        </div>
    </div>

    <?php if ($withParent): ?>
    <div class="panel">
        <div class="panel-head">Parent <span class="cell-sub">optional: with an email, the parent gets an account and signs in with a code sent to it</span></div>
        <div class="panel-body">
            <div class="field-row">
                <div class="form-group"><label class="form-label" for="a-rel">Relation</label>
                    <select id="a-rel" name="relation" class="form-control"><?php foreach (Guardian::RELATIONS as $k => $label): ?><option value="<?= e($k) ?>" <?= $v('relation') === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="form-group grow-2"><label class="form-label" for="a-pname">Parent's name</label>
                    <input type="text" id="a-pname" name="parent_name" class="form-control" maxlength="80" data-rule="name" value="<?= e($v('parent_name')) ?>"></div>
                <div class="form-group grow-2"><label class="form-label" for="a-pemail">Parent's email</label>
                    <input type="email" id="a-pemail" name="parent_email" class="form-control" maxlength="160" data-rule="email" value="<?= e($v('parent_email')) ?>"></div>
                <div class="form-group"><label class="form-label" for="a-pphone">Parent's mobile</label>
                    <input type="tel" id="a-pphone" name="parent_phone" class="form-control" maxlength="10" inputmode="numeric" data-rule="phone" value="<?= e($v('parent_phone')) ?>"></div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="panel">
        <div class="panel-head">Documents <span class="cell-sub">optional, PDF or a picture, up to <?= Admission::MAX_DOCS ?></span></div>
        <div class="panel-body">
            <?php for ($i = 0; $i < Admission::MAX_DOCS; $i++): ?>
                <div class="field-row">
                    <div class="form-group"><label class="form-label" for="a-dk<?= $i ?>">Kind</label>
                        <select id="a-dk<?= $i ?>" name="doc_kind[<?= $i ?>]" class="form-control"><?php foreach (StudentDocs::KINDS as $k => $label): ?><option value="<?= e($k) ?>" <?= $k === ($i === 0 ? 'marksheet' : 'other') ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                    <div class="form-group grow-2"><label class="form-label" for="a-df<?= $i ?>">File</label>
                        <input type="file" id="a-df<?= $i ?>" name="docs[<?= $i ?>]" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp"></div>
                </div>
            <?php endfor; ?>
            <p class="cell-sub" style="margin: 0;">Files are not kept when the form has a mistake: choose them again.</p>
        </div>
    </div>

    <?php if (Fees::on()): ?>
    <div class="panel">
        <div class="panel-head">Fees</div>
        <div class="panel-body">
            <div class="field-row">
                <div class="form-group grow-2"><label class="form-label" for="a-fee">The batch's fee</label>
                    <select id="a-fee" name="structure_id" class="form-control"><option value="0">No fee now</option>
                        <?php foreach ($batches as $b): foreach ($fees[(int)$b['id']] ?? [] as $s): ?>
                            <option value="<?= $s['id'] ?>" data-batch="<?= (int)$b['id'] ?>" <?= (int)$v('structure_id') === $s['id'] ? 'selected' : '' ?>><?= e($s['title']) ?> · <?= e(Fees::money($s['total_paise'])) ?> (<?= e((string)$b['name']) ?>)</option>
                        <?php endforeach; endforeach; ?>
                    </select></div>
                <div class="form-group"><label class="form-label" for="a-amt">First payment, ₹ <span class="cell-sub">empty: none now</span></label>
                    <input type="text" id="a-amt" name="pay_amount" class="form-control" inputmode="decimal" value="<?= e($v('pay_amount')) ?>"></div>
                <div class="form-group"><label class="form-label" for="a-meth">Paid by</label>
                    <select id="a-meth" name="pay_method" class="form-control"><?php foreach (Fees::officeMethods() as $k => $label): ?><option value="<?= e($k) ?>" <?= $v('pay_method') === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="form-label" for="a-ref">Reference <span class="cell-sub">not for cash</span></label>
                    <input type="text" id="a-ref" name="pay_reference" class="form-control" maxlength="80" value="<?= e($v('pay_reference')) ?>"></div>
            </div>
            <p class="cell-sub" style="margin: 0;">Only the fees of the chosen batch can be taken. The receipt is numbered like every other and printed from the next page.</p>
        </div>
    </div>
    <?php endif; ?>

    <button type="submit" class="btn btn-primary" onclick="return confirm('Admit this student now?');">Admit and make the account</button>
</form>

<script>
// Only the chosen batch's fees are offered; the server checks it again.
(function () {
    var batch = document.getElementById('a-batch'), fee = document.getElementById('a-fee');
    if (!batch || !fee) return;
    function sync() {
        Array.prototype.forEach.call(fee.options, function (o) {
            if (!o.dataset.batch) return;
            o.hidden = o.disabled = o.dataset.batch !== batch.value;
            if (o.disabled && o.selected) fee.value = '0';
        });
    }
    batch.addEventListener('change', sync);
    sync();
})();
</script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
