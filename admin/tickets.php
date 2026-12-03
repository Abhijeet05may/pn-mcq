<?php
/**
 * Tickets (lib/Ticket.php, migration 086; decision F72): students' and
 * parents' complaints and requests, kept to the admin's branches. The list
 * with the office's figures, and one ticket: answer it, give it to an admin,
 * mark it resolved. A parent is shown as "Parent of <child>", never with an
 * email or mobile number.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('tickets');

$me = Auth::user();
$v = Ticket::staffViewer($me);
$errors = [];
if (!Ticket::ready()) {
    $errors[] = 'Tickets need the database update (migration 086).';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$errors) {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    try {
        switch ((string)($_POST['action'] ?? '')) {
            case 'reply':
                Ticket::reply($v, $id, (string)($_POST['body'] ?? ''), Homework::uploads($_FILES['files'] ?? null));
                if (!empty($_POST['resolve'])) {
                    Ticket::resolve($v, $id);
                }
                flash(!empty($_POST['resolve']) ? 'Sent, and marked resolved.' : 'Sent. They are emailed.');
                redirect('admin/tickets.php?id=' . $id);
            case 'resolve':
                Ticket::resolve($v, $id);
                flash('Marked resolved.');
                redirect('admin/tickets.php?id=' . $id);
            case 'assign':
                Ticket::assign($me, $id, (int)($_POST['admin'] ?? 0));
                flash('Saved.');
                redirect('admin/tickets.php?id=' . $id);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$ticket = isset($_GET['id']) && Ticket::ready() ? Ticket::find($v, (int)$_GET['id']) : null;
if (isset($_GET['id']) && !$ticket && !$errors) {
    flash('That ticket is not there.', 'error');
    redirect('admin/tickets.php');
}
$status = (string)($_GET['status'] ?? 'open');
if ($status !== 'all' && !isset(Ticket::STATUS[$status])) {
    $status = 'open';
}
$category = (string)($_GET['category'] ?? '');
$mine = !empty($_GET['mine']);

$pageTitle = $ticket ? 'Ticket: ' . $ticket['subject'] : 'Tickets';
$area      = AREA_ADMIN;
$navKey    = 'tickets';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<?php if ($ticket): ?>
    <p><a href="tickets.php">← Every ticket</a></p>
    <div class="panel"><div class="panel-body">
        <p style="margin: 0 0 var(--space-2);">
            <span class="pill<?= $ticket['status'] === 'open' ? ' pill-warn' : ($ticket['status'] === 'answered' ? ' pill-ok' : '') ?>"><?= e(Ticket::STATUS[$ticket['status']]) ?></span>
            <?= e(Ticket::CATEGORIES[$ticket['category']]) ?> · from <strong><?= e(Ticket::raisedBy($ticket)) ?></strong>
            <?php if ($ticket['roll_no']): ?><span class="cell-sub">(roll <?= e((string)$ticket['roll_no']) ?>)</span><?php endif; ?>
            · raised <?= e(fmt_datetime((string)$ticket['created_at'])) ?>
            <?php if ($ticket['first_reply_at']): ?> · first answer after <?= e(Ticket::span((int)round((strtotime((string)$ticket['first_reply_at']) - strtotime((string)$ticket['created_at'])) / 60))) ?><?php endif; ?>
        </p>
        <form method="post" action="tickets.php" class="field-row" style="align-items: flex-end; flex-wrap: wrap;">
            <?= csrf_field() ?><input type="hidden" name="action" value="assign"><input type="hidden" name="id" value="<?= (int)$ticket['id'] ?>">
            <div class="form-group"><label class="form-label" for="tk-admin">Given to</label>
                <select id="tk-admin" name="admin" class="form-control">
                    <option value="0">Nobody</option>
                    <?php foreach (Ticket::assignees($ticket) as $a): ?><option value="<?= (int)$a['id'] ?>" <?= (int)$ticket['assigned_to'] === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?>
                </select></div>
            <div class="form-group"><button type="submit" class="btn">Save</button></div>
        </form>
    </div></div>

    <div class="panel"><div class="panel-body">
        <?php foreach (Ticket::messages($v, $ticket) as $m): ?>
            <div style="padding: var(--space-3) 0; border-top: 1px solid var(--border);<?= $m['author_kind'] === 'staff' ? ' padding-left: var(--space-3); border-left: 3px solid var(--accent);' : '' ?>">
                <strong><?= e($m['who']) ?></strong> <span class="cell-sub"><?= e(fmt_datetime((string)$m['created_at'])) ?></span>
                <p style="white-space: pre-wrap; margin: 4px 0 0;"><?= e((string)$m['body']) ?></p>
                <?php foreach ($m['files'] as $i => $f): ?>
                    <a class="cell-sub" style="display: block;" href="ticket_file.php?m=<?= (int)$m['id'] ?>&amp;i=<?= (int)$i ?>" target="_blank" rel="noopener"><?= e($f['name']) ?></a>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div></div>

    <form method="post" action="tickets.php" enctype="multipart/form-data" class="panel"><div class="panel-body">
        <?= csrf_field() ?><input type="hidden" name="action" value="reply"><input type="hidden" name="id" value="<?= (int)$ticket['id'] ?>">
        <div class="form-group"><label class="form-label" for="tk-body">Answer <span class="cell-sub">they see it as from "The office"</span></label>
            <textarea id="tk-body" name="body" class="form-control" rows="4" maxlength="<?= Ticket::BODY_MAX ?>" required></textarea></div>
        <div class="form-group"><label class="form-label" for="tk-files">Photos or a PDF <span class="cell-sub">optional, up to <?= Ticket::MAX_FILES ?></span></label>
            <input type="file" id="tk-files" name="files[]" class="form-control" multiple accept="image/jpeg,image/png,image/webp,application/pdf"></div>
        <?php if ($ticket['status'] !== 'resolved'): ?>
            <div class="form-group"><label class="check-inline"><input type="checkbox" name="resolve" value="1"><span>Mark it resolved too</span></label></div>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary">Send</button>
    </div></form>
    <?php if ($ticket['status'] !== 'resolved'): ?>
        <form method="post" action="tickets.php"><?= csrf_field() ?><input type="hidden" name="action" value="resolve"><input type="hidden" name="id" value="<?= (int)$ticket['id'] ?>">
            <button type="submit" class="btn">Mark resolved without an answer</button></form>
    <?php endif; ?>

<?php else:
    $stats = Ticket::ready() ? Ticket::stats(30, $me) : ['raised' => 0, 'unresolved' => 0, 'first_min' => null, 'resolve_min' => null];
    $list = Ticket::list($v, $status === 'all' ? '' : $status, $category, $mine); ?>
    <div class="stat-grid">
        <div class="stat-card"><div class="stat-val"><?= Ticket::waitingCount($me) ?></div><div class="stat-label">Waiting for the office now</div></div>
        <div class="stat-card"><div class="stat-val"><?= (int)$stats['raised'] ?></div><div class="stat-label">Raised in 30 days</div></div>
        <div class="stat-card"><div class="stat-val"><?= e(Ticket::span($stats['first_min'])) ?></div><div class="stat-label">Average time to the first answer</div></div>
        <div class="stat-card"><div class="stat-val"><?= e(Ticket::span($stats['resolve_min'])) ?></div><div class="stat-label">Average time to resolve</div></div>
    </div>

    <form method="get" action="tickets.php" class="panel"><div class="panel-body field-row" style="align-items: flex-end; flex-wrap: wrap;">
        <div class="form-group"><label class="form-label" for="f-status">State</label>
            <select id="f-status" name="status" class="form-control">
                <?php foreach (Ticket::STATUS + ['all' => 'Every state'] as $k => $label): ?><option value="<?= e($k) ?>" <?= $status === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select></div>
        <div class="form-group"><label class="form-label" for="f-cat">About</label>
            <select id="f-cat" name="category" class="form-control">
                <option value="">Everything</option>
                <?php foreach (Ticket::CATEGORIES as $k => $label): ?><option value="<?= e($k) ?>" <?= $category === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select></div>
        <div class="form-group"><label class="check-inline"><input type="checkbox" name="mine" value="1" <?= $mine ? 'checked' : '' ?>><span>Given to me</span></label></div>
        <div class="form-group"><button type="submit" class="btn">Show</button></div>
    </div></form>

    <div class="panel"><div class="panel-body">
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Ticket</th><th>From</th><th>State</th><th>Given to</th><th>Last</th></tr></thead>
            <tbody>
            <?php foreach ($list as $t): ?>
                <tr>
                    <td><a class="cell-main" href="tickets.php?id=<?= (int)$t['id'] ?>"><?= e((string)$t['subject']) ?></a><div class="cell-sub"><?= e(Ticket::CATEGORIES[$t['category']]) ?></div></td>
                    <td><?= e(Ticket::raisedBy($t)) ?><?php if ($t['roll_no']): ?><div class="cell-sub"><?= e((string)$t['roll_no']) ?></div><?php endif; ?></td>
                    <td><span class="pill<?= $t['status'] === 'open' ? ' pill-warn' : ($t['status'] === 'answered' ? ' pill-ok' : '') ?>"><?= e(Ticket::STATUS[$t['status']]) ?></span></td>
                    <td><?= e((string)($t['assigned_name'] ?? '')) ?: '<span class="cell-sub">Nobody</span>' ?></td>
                    <td><?= e(fmt_datetime((string)$t['last_at'])) ?><div class="cell-sub"><?= $t['last_by'] === 'staff' ? 'The office' : 'Them' ?></div></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$list): ?><tr><td colspan="5" class="empty-state">No ticket here.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div></div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
