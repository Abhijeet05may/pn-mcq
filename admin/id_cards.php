<?php
/**
 * ID cards for a batch (Phase 11.2, decision F30: ID cards, no certificates
 * yet): choose the batch, the last day the cards hold and the students
 * (every one by default), then print eight cards to an A4 page from the
 * browser (includes/id_card_doc.php). An admin kept to some branches prints
 * their batches only. Each print is a staff_audit line.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$batches = Db::all('SELECT b.id, b.name, b.category, b.ends_on FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
$batchId = (int)($_GET['batch'] ?? ($batches[0]['id'] ?? 0));
$batch = null;
foreach ($batches as $b) {
    if ((int)$b['id'] === $batchId) {
        $batch = $b;
    }
}
$members = $batch ? Batch::members((int)$batch['id']) : [];
$validDefault = $batch && !empty($batch['ends_on']) ? (string)$batch['ends_on'] : date('Y-m-d', strtotime('+1 year'));
$valid = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['valid'] ?? '')) ? (string)$_GET['valid'] : $validDefault;

if ($batch && isset($_GET['print'])) {
    $want = array_map('intval', (array)($_GET['s'] ?? []));
    $chosen = $want ? array_values(array_filter($members, static fn($m) => in_array((int)$m['id'], $want, true))) : $members;
    $cards = [];
    foreach ($chosen as $m) {
        $rec = StudentRecord::of((int)$m['id']);
        $cards[] = ['id' => (int)$m['id'], 'name' => (string)$m['name'], 'roll_no' => (string)$m['roll_no'], 'admission_no' => (string)($rec['admission_no'] ?? ''),
            'emergency' => (string)($rec['emergency_phone'] ?? ''), 'photo' => !empty($rec['photo']) ? url('admin/student_photo.php?id=' . (int)$m['id']) : null];
    }
    if ($cards) {
        StaffAudit::log('idcards.print', (string)$batch['name'], ['cards' => count($cards), 'valid' => $valid]);
    }
    $cardBatch = (string)$batch['name'];
    $cardCourse = (string)($batch['category'] ?? '');
    $back = url('admin/id_cards.php?batch=' . (int)$batch['id']);
    require __DIR__ . '/../includes/id_card_doc.php';
    exit;
}

$pageTitle = 'ID cards';
$area      = AREA_ADMIN;
$navKey    = 'id-cards';
require __DIR__ . '/../includes/header.php';
?>
<?php if (!$batches): ?>
    <div class="panel"><div class="panel-body"><span class="cell-sub">Make a batch first, under Batches.</span></div></div>
<?php else: ?>
    <form method="get" action="id_cards.php" class="panel"><div class="panel-body field-row" style="align-items: flex-end;">
        <div class="form-group"><label class="form-label" for="ic-batch">Batch</label>
            <select id="ic-batch" name="batch" class="form-control" onchange="this.form.submit()">
                <?php foreach ($batches as $b): ?><option value="<?= (int)$b['id'] ?>" <?= $batchId === (int)$b['id'] ? 'selected' : '' ?>><?= e((string)$b['name']) ?></option><?php endforeach; ?>
            </select></div>
        <noscript><div class="form-group"><button type="submit" class="btn">Show</button></div></noscript>
    </div></form>

    <?php if ($batch): ?>
        <form method="get" action="id_cards.php" target="_blank" class="panel">
            <div class="panel-head">Cards for <?= e((string)$batch['name']) ?></div>
            <div class="panel-body">
                <input type="hidden" name="batch" value="<?= (int)$batch['id'] ?>"><input type="hidden" name="print" value="1">
                <div class="field-row">
                    <div class="form-group"><label class="form-label" for="ic-valid">Valid until</label>
                        <input type="date" id="ic-valid" name="valid" class="form-control" required value="<?= e($valid) ?>"></div>
                </div>
                <?php if (!$members): ?>
                    <span class="cell-sub">No students in this batch.</span>
                <?php else: ?>
                    <p class="cell-sub" style="margin-top: 0;">Tick the students to print, or leave all unticked for everyone. A card shows the photo, name, roll and admission number, batch, course, the last day and the emergency number from the student's details.</p>
                    <div style="display: flex; gap: 4px 14px; flex-wrap: wrap; max-height: 260px; overflow: auto; border: 1px solid var(--border); border-radius: var(--radius); padding: 8px;">
                        <?php foreach ($members as $m): $hasPhoto = StudentRecord::hasPhoto((int)$m['id']); ?>
                            <label class="check-inline"><input type="checkbox" name="s[]" value="<?= (int)$m['id'] ?>">
                                <span><?= e((string)$m['name']) ?> <span class="cell-sub"><?= e((string)$m['roll_no']) ?><?= $hasPhoto ? '' : ' · no photo' ?></span></span></label>
                        <?php endforeach; ?>
                    </div>
                    <button type="submit" class="btn btn-primary" style="margin-top: 12px;">Open the cards to print</button>
                <?php endif; ?>
            </div>
        </form>
    <?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
