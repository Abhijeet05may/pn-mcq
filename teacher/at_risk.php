<?php
/**
 * A teacher's students who need a look (lib/AtRisk.php, release 1.65.0):
 * attendance, marks, no test lately, homework not handed in, each with the
 * reasons. Only the students of their own batches; never a fee reason, a
 * mobile number or an email (F8). The limits are the admin's.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_TEACHER);
Features::guard('at_risk');
require_once __DIR__ . '/../includes/at_risk_view.php';

$tid = (int)Auth::user()['id'];
$batches = Batch::ofTeacher($tid);
$batchId = (int)($_GET['batch'] ?? 0);
if (!in_array($batchId, array_map('intval', array_column($batches, 'id')), true)) {
    $batchId = 0;
}
$reasons = array_values(array_filter(array_keys(AtRisk::REASONS), static fn($k) => $k !== 'fees'));
$reason = in_array((string)($_GET['reason'] ?? ''), $reasons, true) ? (string)$_GET['reason'] : '';
$list = AtRisk::forTeacher($tid, $batchId);

$pageTitle = 'Students at risk';
$area      = AREA_TEACHER;
$navKey    = 'teacher-at-risk';
require __DIR__ . '/../includes/header.php';
?>
<?php at_risk_render($list, $batches, $batchId, $reason, 'teacher/at_risk.php', 'teacher/student.php', $reasons); ?>
<p class="cell-sub">The admin sets the limits. A student new to your batches is not held to "no test" in their first days.</p>
<?php require __DIR__ . '/../includes/footer.php'; ?>
