<?php
/**
 * One message to many at once (Phase 12.2, migration 072, lib/Bulk.php): a
 * batch's students or parents, every institute student or parent, or the
 * enquiries in a state, as a notice in the app, an email, or both. Two steps:
 * the count first, then Send, with the checked form kept in the session.
 * Kept to the admin's branches.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('bulk');

$me = Auth::user();
$errors = [];
$form = ['audience' => 'batch_students', 'batch_id' => 0, 'lead_status' => '', 'as_notice' => 1, 'as_email' => 0, 'subject' => '', 'body' => ''];
$checked = null;

if (!Bulk::ready()) {
    $errors[] = 'Run migration 072 first (pn_db_update.php).';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'check') {
            $form = array_merge($form, array_intersect_key($_POST, $form));
            $form['as_notice'] = !empty($_POST['as_notice']) ? 1 : 0;
            $form['as_email'] = !empty($_POST['as_email']) ? 1 : 0;
            $checked = Bulk::check($_POST);
            $checked['token'] = bin2hex(random_bytes(12));
            $_SESSION['bulk_check'] = $checked;
        } elseif ($action === 'send') {
            $s = $_SESSION['bulk_check'] ?? null;
            if (!is_array($s) || !hash_equals((string)$s['token'], (string)($_POST['token'] ?? ''))) {
                throw new RuntimeException('Check the message again before sending.');
            }
            unset($_SESSION['bulk_check']);
            Bulk::send($s, $me);
            $parts = array_filter([$s['as_notice'] ? 'the notice is up' : '', $s['as_email'] ? $s['emails'] . ' email' . ($s['emails'] === 1 ? '' : 's') . ' queued' : '']);
            flash('Sent: ' . implode(', ', $parts) . '.');
            redirect('admin/bulk.php');
        } elseif ($action === 'edit') {
            $s = $_SESSION['bulk_check'] ?? null;
            if (is_array($s)) {
                $form = array_merge($form, array_intersect_key($s, $form));
            }
        }
    } catch (RuntimeException | InvalidArgumentException $e) {
        $errors[] = error_text($e);
    }
}

$audiences = Bulk::ready() ? Bulk::audiences() : [];
$batches = Bulk::ready() ? Bulk::batches() : [];
$history = Bulk::history();
$leadStates = array_diff_key(Enquiry::STATUS, ['admitted' => 1]);

$pageTitle = 'Message to many';
$area      = AREA_ADMIN;
$navKey    = 'bulk';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if ($checked): ?>
    <form method="post" action="bulk.php" class="panel">
        <div class="panel-head">Ready to send</div>
        <div class="panel-body">
            <?= csrf_field() ?><input type="hidden" name="token" value="<?= e($checked['token']) ?>">
            <p style="margin-top: 0;"><b><?= e($checked['subject']) ?></b></p>
            <p class="cell-sub" style="white-space: pre-line;"><?= e($checked['body']) ?></p>
            <ul>
                <li>To: <?= e(Bulk::AUDIENCES[$checked['audience']]) ?><?php
                    foreach ($batches as $b) { if ((int)$b['id'] === (int)$checked['batch_id']) { echo ' — ' . e((string)$b['name']); } }
                    if ($checked['audience'] === 'leads') { echo ' — ' . e($checked['lead_status'] !== '' ? Enquiry::STATUS[$checked['lead_status']] : 'every open one'); } ?></li>
                <li><?= (int)$checked['people'] ?> <?= $checked['people'] === 1 ? 'person' : 'people' ?></li>
                <?php if ($checked['as_notice']): ?><li>A notice in the app<?= $checked['batch_id'] ? ' (the batch\'s students and their parents see it)' : '' ?></li><?php endif; ?>
                <?php if ($checked['as_email']): ?><li><?= (int)$checked['emails'] ?> email<?= $checked['emails'] === 1 ? '' : 's' ?>, sent over the next minutes; anyone who stopped these emails is left out</li><?php endif; ?>
            </ul>
            <button type="submit" name="action" value="send" class="btn btn-primary">Send now</button>
            <button type="submit" name="action" value="edit" class="btn">Change it</button>
        </div>
    </form>
<?php elseif (Bulk::ready()): ?>
    <form method="post" action="bulk.php" class="panel">
        <div class="panel-head">Write a message</div>
        <div class="panel-body">
            <?= csrf_field() ?>
            <div class="field-row">
                <div class="form-group grow-2"><label class="form-label" for="bk-aud">To</label>
                    <select id="bk-aud" name="audience" class="form-control">
                        <?php foreach ($audiences as $k => $label): ?><option value="<?= e($k) ?>" <?= $form['audience'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                    </select></div>
                <div class="form-group grow-2"><label class="form-label" for="bk-batch">Batch <span class="cell-sub">(for a batch's students or parents)</span></label>
                    <select id="bk-batch" name="batch_id" class="form-control">
                        <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
                    </select></div>
                <?php if (isset($audiences['leads'])): ?>
                    <div class="form-group"><label class="form-label" for="bk-lead">Enquiries <span class="cell-sub">(for enquiries)</span></label>
                        <select id="bk-lead" name="lead_status" class="form-control">
                            <option value="">Every open one</option>
                            <?php foreach ($leadStates as $k => $label): ?><option value="<?= e($k) ?>" <?= $form['lead_status'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                        </select></div>
                <?php endif; ?>
            </div>
            <div class="form-group"><label class="form-label" for="bk-subj">Subject</label>
                <input type="text" id="bk-subj" name="subject" class="form-control" maxlength="<?= Bulk::SUBJECT_MAX ?>" required value="<?= e((string)$form['subject']) ?>"></div>
            <div class="form-group"><label class="form-label" for="bk-body">Message</label>
                <textarea id="bk-body" name="body" class="form-control" rows="7" maxlength="<?= Bulk::BODY_MAX ?>" required><?= e((string)$form['body']) ?></textarea>
                <span class="cell-sub">Plain text. A blank line starts a new paragraph. Never put a password or anyone's marks here.</span></div>
            <label class="check-inline"><input type="checkbox" name="as_notice" value="1" <?= $form['as_notice'] ? 'checked' : '' ?>> <span>A notice in the app (a batch, or every student)</span></label>
            <label class="check-inline"><input type="checkbox" name="as_email" value="1" <?= $form['as_email'] ? 'checked' : '' ?>> <span>An email (at most <?= Bulk::DAILY_EMAILS ?> a day for the site; <?= max(0, Bulk::DAILY_EMAILS - Bulk::emailedToday()) ?> left today)</span></label>
            <div style="margin-top: 12px;"><button type="submit" name="action" value="check" class="btn btn-primary">Check who it reaches</button></div>
        </div>
    </form>
<?php endif; ?>

<?php if ($history): ?>
    <div class="panel">
        <div class="panel-head">Messages sent</div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>When</th><th>To</th><th>Subject</th><th>Reached</th><th>Emails</th><th>By</th></tr></thead>
                <tbody>
                <?php foreach ($history as $h): ?>
                    <tr>
                        <td><?= e(fmt_datetime((string)$h['created_at'])) ?></td>
                        <td><?= e(Bulk::AUDIENCES[$h['audience']] ?? (string)$h['audience']) ?><?= $h['batch_name'] ? ' — ' . e((string)$h['batch_name']) : '' ?><?= $h['lead_status'] ? ' — ' . e(Enquiry::STATUS[$h['lead_status']] ?? '') : '' ?><?= (int)$h['as_notice'] ? ' <span class="pill">notice</span>' : '' ?></td>
                        <td><?= e((string)$h['subject']) ?></td>
                        <td><?= (int)$h['recipients'] ?></td>
                        <td><?= (int)$h['as_email'] ? (int)$h['emailed'] : '—' ?></td>
                        <td class="cell-sub"><?= e((string)($h['sender'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
