<?php

/**
 * Messages sent from the public Contact page, and from teacher users'
 * Help & support page (tutor/support.php, marked "Teacher account").
 *
 * In admin/ because each message names its sender and carries their
 * email or mobile. Deleted after Privacy::CONTACT_MONTHS by Retention.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('contact');

$who = Auth::user()['name'] ?? 'Staff';
$filter = (string)($_GET['status'] ?? $_POST['status_filter'] ?? 'new');
$filter = isset(ContactMessage::STATUSES[$filter]) || $filter === 'all' ? $filter : 'new';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    $action = (string)($_POST['action'] ?? '');
    try {
        if (!ContactMessage::find($id)) {
            throw new RuntimeException('That message is no longer here.');
        }
        if ($action === 'status') {
            $to = (string)($_GET['to'] ?? '');
            ContactMessage::mark($id, $to, $who);
            flash('Marked ' . strtolower(ContactMessage::STATUSES[$to]) . '.');
        } elseif ($action === 'note') {
            ContactMessage::note($id, (string)($_POST['note'] ?? ''), $who);
            flash('Note saved.');
        } elseif ($action === 'delete') {
            ContactMessage::delete($id);
            flash('Message deleted.');
        }
    } catch (RuntimeException $e) {
        flash(error_text($e), 'error');
    }
    redirect('admin/messages.php?status=' . urlencode($filter));
}

// Opening one message from the staff email marks it read.
$open = (int)($_GET['id'] ?? 0);
if ($open > 0) {
    $m = ContactMessage::find($open);
    if ($m && $m['status'] === 'new') {
        ContactMessage::mark($open, 'read', $who);
    }
    $filter = 'all';
}

$rows = ContactMessage::list($filter);
$counts = ContactMessage::counts();

$pageTitle = 'Website messages';
$area      = AREA_ADMIN;
$navKey    = 'messages';
require __DIR__ . '/../includes/header.php';
?>

<div class="panel">
    <div class="panel-body" style="display: flex; gap: 8px; flex-wrap: wrap;">
        <?php foreach (ContactMessage::STATUSES + ['all' => 'All'] as $k => $l): ?>
            <a class="btn btn-sm <?= $filter === $k ? 'btn-primary' : '' ?>" href="?status=<?= e($k) ?>">
                <?= e($l) ?><?= $k !== 'all' ? ' (' . (int)($counts[$k] ?? 0) . ')' : '' ?>
            </a>
        <?php endforeach; ?>
    </div>
</div>

<?php if (!$rows): ?>
    <div class="panel"><div class="panel-body"><div class="empty-state"><strong>No messages here</strong>Messages sent from the public Contact page and from teacher accounts' Help & support page appear here.</div></div></div>
<?php endif; ?>

<?php foreach ($rows as $m): ?>
    <div class="panel" id="m<?= (int)$m['id'] ?>">
        <div class="panel-head panel-head-split">
            <span><?= e($m['name']) ?> <?php if (ContactMessage::isTutor((string)$m['topic'])): ?><span class="pill">Teacher account</span> <?php endif; ?><span class="cell-sub"><?= e(ContactMessage::topicLabel((string)$m['topic'])) ?></span></span>
            <span><span class="pill<?= $m['status'] === 'replied' ? ' pill-ok' : ($m['status'] === 'new' ? ' pill-warn' : '') ?>"><?= e(ContactMessage::STATUSES[$m['status']] ?? $m['status']) ?></span>
                <span class="cell-sub"><?= e(fmt_datetime($m['created_at'])) ?></span></span>
        </div>
        <div class="panel-body">
            <p class="hint" style="margin-top: 0;">
                <?php if ($m['email']): ?><a href="mailto:<?= e($m['email']) ?>?subject=<?= rawurlencode('Re: your message to ' . brand_name()) ?>"><?= e($m['email']) ?></a><?php endif; ?>
                <?php if ($m['email'] && $m['phone']): ?> · <?php endif; ?>
                <?php if ($m['phone']): ?><a href="tel:<?= e($m['phone']) ?>"><?= e($m['phone']) ?></a> · <a href="https://wa.me/91<?= e($m['phone']) ?>" rel="noopener" target="_blank">WhatsApp</a><?php endif; ?>
                <?php if ($m['student_id']): ?> · sent while signed in<?php endif; ?>
            </p>
            <div class="notice notice-info" style="white-space: pre-wrap;"><?= e($m['message']) ?></div>
            <?php if ($m['handled_by']): ?>
                <p class="hint">Last handled by <?= e($m['handled_by']) ?><?= $m['handled_at'] ? ', ' . e(fmt_datetime($m['handled_at'])) : '' ?>.</p>
            <?php endif; ?>

            <form method="post" action="messages.php" style="margin-top: var(--space-3);">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                <input type="hidden" name="status_filter" value="<?= e($filter) ?>">
                <div class="form-group">
                    <label class="form-label" for="n-<?= (int)$m['id'] ?>">Staff note (not sent to the sender)</label>
                    <input type="text" id="n-<?= (int)$m['id'] ?>" name="note" class="form-control" maxlength="500" value="<?= e((string)$m['staff_note']) ?>">
                </div>
                <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                    <button type="submit" name="action" value="note" class="btn btn-sm">Save note</button>
                    <?php foreach (ContactMessage::STATUSES as $k => $l): if ($k === $m['status']) continue; ?>
                        <button type="submit" name="action" value="status" class="btn btn-sm<?= $k === 'replied' ? ' btn-primary' : '' ?>" formaction="messages.php?to=<?= e($k) ?>">Mark <?= e(strtolower($l)) ?></button>
                    <?php endforeach; ?>
                </div>
            </form>
            <form method="post" action="messages.php" class="inline-form" style="margin-top: var(--space-2);" onsubmit="return confirm('Delete this message for good?');">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                <input type="hidden" name="status_filter" value="<?= e($filter) ?>">
                <button type="submit" name="action" value="delete" class="btn btn-sm btn-danger">Delete</button>
            </form>
            <?php if (Features::visible('crm') && Enquiry::ready() && StaffAccess::allows('people.enquiries')): ?>
                <form method="post" action="<?= e(url('admin/enquiries.php')) ?>" class="inline-form" style="margin-top: var(--space-2);">
                    <?= csrf_field() ?><input type="hidden" name="action" value="from_message"><input type="hidden" name="message_id" value="<?= (int)$m['id'] ?>">
                    <button type="submit" class="btn btn-sm">Make it an enquiry</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
