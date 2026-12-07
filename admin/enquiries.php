<?php
/**
 * Enquiries (lib/Enquiry.php, Phase 7): who asked about joining, what
 * happens next, and a quick form for a walk-in or a call. A Contact page
 * message becomes one from admin/messages.php. Kept to the admin's branches.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/popup.php';

Auth::require(AREA_ADMIN);
Features::guard('crm');

$me = Auth::user();
$errors = [];
$blank = ['name' => '', 'phone' => '', 'email' => '', 'parent_name' => '', 'course' => '', 'batch_id' => 0, 'source' => 'walk_in', 'next_follow_up' => date('Y-m-d', strtotime('+1 day')), 'assigned_to' => 0, 'note' => ''];
$form = $blank;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if (($_POST['action'] ?? '') === 'from_message') {
            $id = Enquiry::fromMessage($me, (int)($_POST['message_id'] ?? 0));
            flash('The message is an enquiry now. Call or write, then note what happened.');
            redirect('admin/enquiry.php?id=' . $id);
        }
        if (($_POST['action'] ?? '') === 'add') {
            $form = array_merge($blank, array_intersect_key($_POST, $blank));
            $id = Enquiry::create($me, $form);
            flash('Enquiry saved.');
            redirect('admin/enquiry.php?id=' . $id);
        }
    } catch (InvalidArgumentException $e) {
        $errors[] = $e->getMessage();
    }
}

$state = (string)($_GET['state'] ?? 'open');
$source = (string)($_GET['source'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));
$list = Enquiry::list($state, $source, $q);
$counts = Enquiry::counts();
$month = Enquiry::funnel(date('Y-m-01'), date('Y-m-d'));
$batches = Db::all('SELECT b.id, b.name FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
$staffList = Db::all("SELECT id, display_name FROM admin_users WHERE is_active = 1 AND role IN ('admin','superadmin') ORDER BY display_name");
$tabs = ['open' => 'Open', 'due' => 'Follow-ups due', 'new' => 'New', 'demo' => 'Demo class', 'admitted' => 'Admitted', 'lost' => 'Lost', 'all' => 'All'];

// The new enquiry form is a window (1.93.0), open again when its save came back refused.
$formOpen = $errors && ($_POST['action'] ?? '') === 'add';

$pageTitle = 'Enquiries';
$navKey    = 'enquiries';
require __DIR__ . '/../includes/header.php';
?>
<?= pp_assets() ?>
<?php if (!$formOpen): foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; endif; ?>
<div class="ps-head"><span class="grow"></span><a class="btn btn-primary" href="enquiries.php?open=enquiry#pp-enquiry" data-pp="pp-enquiry">+ New enquiry</a></div>

<div class="panel">
    <div class="panel-body" style="display: flex; gap: 24px; flex-wrap: wrap;">
        <div><div class="cell-sub">Follow-ups due</div><b style="font-size: 22px; color: <?= $counts['due'] ? 'var(--state-warning)' : 'inherit' ?>;"><?= $counts['due'] ?></b></div>
        <div><div class="cell-sub">Open</div><b style="font-size: 22px;"><?= $counts['new'] + $counts['contacted'] + $counts['follow_up'] + $counts['demo'] ?></b></div>
        <div><div class="cell-sub">This month: new / admitted / lost</div><b style="font-size: 22px;"><?= $month['made'] ?> / <?= $month['admitted'] ?> / <?= $month['lost'] ?></b></div>
    </div>
</div>

<div style="display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: var(--space-4);">
    <?php foreach ($tabs as $k => $label): ?>
        <a class="btn btn-sm <?= $state === $k ? 'btn-primary' : '' ?>" href="<?= e(url('admin/enquiries.php?state=' . $k)) ?>"><?= e($label) ?><?= $k === 'due' && $counts['due'] ? ' (' . $counts['due'] . ')' : '' ?></a>
    <?php endforeach; ?>
</div>

<div class="panel">
    <div class="panel-body">
        <form method="get" action="enquiries.php" class="field-row" style="align-items: flex-end;">
            <input type="hidden" name="state" value="<?= e($state) ?>">
            <div class="form-group"><label class="form-label" for="f-src">From</label>
                <select id="f-src" name="source" class="form-control"><option value="">Anywhere</option>
                    <?php foreach (Enquiry::SOURCES as $k => $label): ?><option value="<?= e($k) ?>" <?= $source === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
            <div class="form-group grow-2"><label class="form-label" for="f-q">Name, mobile, email or course</label><input type="search" id="f-q" name="q" class="form-control" value="<?= e($q) ?>" maxlength="80"></div>
            <div class="form-group"><button type="submit" class="btn">Show</button></div>
        </form>
    </div>
    <?php if (!$list): ?>
        <div class="panel-body"><span class="cell-sub">No enquiries here.</span></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Name</th><th>Contact</th><th>Course</th><th>From</th><th>State</th><th>Next follow-up</th><th class="actions"></th></tr></thead>
                <tbody>
                <?php foreach ($list as $en):
                    $late = $en['next_follow_up'] !== null && $en['next_follow_up'] <= date('Y-m-d') && in_array($en['status'], Enquiry::OPEN, true); ?>
                    <tr>
                        <td class="cell-main"><a href="<?= e(url('admin/enquiry.php?id=' . (int)$en['id'])) ?>"><?= e((string)$en['name']) ?></a><?= $en['parent_name'] ? '<span class="cell-sub" style="display: block;">Parent: ' . e((string)$en['parent_name']) . '</span>' : '' ?></td>
                        <td class="cell-sub"><?= e(implode(' · ', array_filter([(string)$en['phone'], (string)$en['email']]))) ?></td>
                        <td><?= e((string)($en['course'] ?? '')) ?><?= $en['batch_name'] ? '<span class="cell-sub" style="display: block;">' . e((string)$en['batch_name']) . '</span>' : '' ?></td>
                        <td class="cell-sub"><?= e(Enquiry::SOURCES[$en['source']] ?? $en['source']) ?></td>
                        <td><span class="pill <?= $en['status'] === 'admitted' ? 'pill-ok' : ($en['status'] === 'lost' ? 'pill-danger' : '') ?>"><?= e(Enquiry::STATUS[$en['status']] ?? $en['status']) ?></span></td>
                        <td><?= $en['next_follow_up'] ? '<span class="' . ($late ? 'pill pill-warn' : '') . '">' . e(date('j M', (int)strtotime((string)$en['next_follow_up']))) . '</span>' : '<span class="cell-sub">—</span>' ?></td>
                        <td class="actions"><a class="btn btn-sm" href="<?= e(url('admin/enquiry.php?id=' . (int)$en['id'])) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?= pp_open('enquiry', 'New enquiry', 'A walk-in or a call: who asked, about what, and when to follow up.', $formOpen, 'xwide') ?>
        <form method="post" action="enquiries.php">
            <?= csrf_field() ?><input type="hidden" name="action" value="add">
          <div class="pp-body">
            <?php if ($formOpen): foreach ($errors as $err): ?><div class="notice notice-error" style="margin: 0;"><?= e($err) ?></div><?php endforeach; endif; ?>
            <div class="pp-grid">
                <div class="form-group grow-2"><label class="form-label" for="e-name">Student's name</label><input type="text" id="e-name" name="name" class="form-control" maxlength="80" required value="<?= e((string)$form['name']) ?>"></div>
                <div class="form-group"><label class="form-label" for="e-phone">Mobile</label><input type="tel" id="e-phone" name="phone" class="form-control" maxlength="15" value="<?= e((string)$form['phone']) ?>"></div>
                <div class="form-group grow-2"><label class="form-label" for="e-email">Email</label><input type="email" id="e-email" name="email" class="form-control" maxlength="160" value="<?= e((string)$form['email']) ?>"></div>
                <div class="form-group grow-2"><label class="form-label" for="e-parent">Parent's name <span class="cell-sub">optional</span></label><input type="text" id="e-parent" name="parent_name" class="form-control" maxlength="80" value="<?= e((string)$form['parent_name']) ?>"></div>
            </div>
            <div class="pp-grid">
                <div class="form-group"><label class="form-label" for="e-course">Course</label>
                    <select id="e-course" name="course" class="form-control"><option value="">Not sure yet</option>
                        <?php foreach (Course::names(true) as $c): ?><option value="<?= e($c) ?>" <?= $form['course'] === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="form-label" for="e-batch">Batch <span class="cell-sub">optional</span></label>
                    <select id="e-batch" name="batch_id" class="form-control"><option value="0">—</option>
                        <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= (int)$form['batch_id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="form-label" for="e-src">How they came</label>
                    <select id="e-src" name="source" class="form-control"><?php foreach (Enquiry::SOURCES as $k => $label): ?><option value="<?= e($k) ?>" <?= $form['source'] === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                <div class="form-group"><label class="form-label" for="e-next">Follow up on</label><input type="date" id="e-next" name="next_follow_up" class="form-control" value="<?= e((string)$form['next_follow_up']) ?>"></div>
                <div class="form-group"><label class="form-label" for="e-who">Looked after by</label>
                    <select id="e-who" name="assigned_to" class="form-control"><option value="0">—</option>
                        <?php foreach ($staffList as $s): ?><option value="<?= (int)$s['id'] ?>" <?= (int)$form['assigned_to'] === (int)$s['id'] ? 'selected' : '' ?>><?= e((string)$s['display_name']) ?></option><?php endforeach; ?></select></div>
            </div>
            <div class="form-group"><label class="form-label" for="e-note">What they asked <span class="cell-sub">optional</span></label><textarea id="e-note" name="note" class="form-control" rows="2" maxlength="2000"><?= e((string)$form['note']) ?></textarea></div>
          </div>
          <div class="pp-foot"><a class="btn pp-close" href="enquiries.php">Cancel</a><button type="submit" class="btn btn-primary">Save the enquiry</button></div>
        </form>
<?= pp_close() ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
