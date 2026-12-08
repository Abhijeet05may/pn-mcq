<?php
/**
 * How much each student used the AI helpers (owner's request of 6 Dec 2026):
 * answers and tokens as the providers reported them into ai_usage, an
 * estimated cost at today's provider prices, and today's answers against the
 * student's daily limit. Super admin only: the AI key and its bill are theirs.
 * Reading only (Ai::usageByStudent()).
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

const AIS_PERIODS = [0 => 'Today', 7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'];
$days = array_key_exists((int)($_GET['days'] ?? 30), AIS_PERIODS) ? (int)($_GET['days'] ?? 30) : 30;
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
$sort = safe_sort((string)($_GET['sort'] ?? 'answers'), ['answers', 'tokens'], 'answers');

$rows = Ai::usageByStudent($days, $q, $sort);
$provider = Ai::provider();
$priced = AiGenerator::price($provider, 'in') > 0 || AiGenerator::price($provider, 'out') > 0;
$today = [];
foreach (Db::all("SELECT who, calls FROM ai_usage WHERE who LIKE 'student:%' AND day = CURDATE()") as $t) {
    $today[(int)substr((string)$t['who'], 8)] = (int)$t['calls'];
}
$sum = ['answers' => 0, 'tin' => 0, 'tout' => 0];
foreach ($rows as $r) {
    $sum['answers'] += $r['answers'];
    $sum['tin'] += $r['tin'];
    $sum['tout'] += $r['tout'];
}
$chats = AiTutor::ready() && Features::visible('ai_ask');
// Saved explanations given again (1.103.0): no call, so not in the rows above.
$saved = Ai::cacheReady() ? Ai::savedUse($days) : null;

$pageTitle = 'AI use by student';
$area      = AREA_SUPER;
$navKey    = 'super-ai-students';
require __DIR__ . '/../includes/header.php';
?>
<?php if (!Ai::enabled()): ?>
    <div class="panel"><div class="panel-body">The AI helpers are switched off, so nothing new is being used. Turn them on under <a href="<?= e(url('super/ai.php')) ?>">AI helpers</a>.</div></div>
<?php endif; ?>

<div class="stat-grid">
    <div class="stat-card"><div class="stat-val"><?= number_format(count($rows)) ?></div><div class="stat-label">Students who used AI</div></div>
    <div class="stat-card"><div class="stat-val"><?= number_format($sum['answers']) ?></div><div class="stat-label">AI answers</div></div>
    <div class="stat-card"><div class="stat-val"><?= number_format($sum['tin'] + $sum['tout']) ?></div><div class="stat-label">Tokens (in + out)</div></div>
    <div class="stat-card"><div class="stat-val"><?= $priced ? e(AiGenerator::inr(AiGenerator::cost($provider, $sum['tin'], $sum['tout']))) : '—' ?></div><div class="stat-label">Estimated cost</div></div>
    <?php if ($saved): ?>
        <div class="stat-card"><div class="stat-val"><?= number_format($saved['answers']) ?></div><div class="stat-label">Saved answers given again</div></div>
        <div class="stat-card"><div class="stat-val"><?= $priced ? e(AiGenerator::inr(AiGenerator::cost($provider, $saved['tin'], $saved['tout']))) : '—' ?></div><div class="stat-label">Saved by giving them again</div></div>
    <?php endif; ?>
</div>

<div class="panel">
    <form method="get" action="ai_students.php" class="panel-body field-row" style="align-items: flex-end;">
        <div class="form-group grow-2"><label class="form-label" for="ais-q">Student</label>
            <input type="search" id="ais-q" name="q" class="form-control" value="<?= e($q) ?>" placeholder="Name or roll number"></div>
        <div class="form-group"><label class="form-label" for="ais-days">Period</label>
            <select id="ais-days" name="days" class="form-control">
                <?php foreach (AIS_PERIODS as $d => $label): ?><option value="<?= $d ?>" <?= $days === $d ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
            </select></div>
        <div class="form-group"><label class="form-label" for="ais-sort">Most first</label>
            <select id="ais-sort" name="sort" class="form-control">
                <option value="answers" <?= $sort === 'answers' ? 'selected' : '' ?>>Answers</option>
                <option value="tokens" <?= $sort === 'tokens' ? 'selected' : '' ?>>Tokens</option>
            </select></div>
        <div class="form-group"><button type="submit" class="btn">Show</button></div>
    </form>
</div>

<div class="panel">
    <div class="panel-head"><?= e(AIS_PERIODS[$days]) ?>
        <span class="cell-sub">tokens as <?= e(Ai::PROVIDERS[$provider]['label'] ?? $provider) ?> reported them; a saved answer given again costs nothing and is not counted<?= count($rows) >= 200 ? '; the 200 who used most' : '' ?></span></div>
    <?php if (!$rows): ?>
        <div class="panel-body"><div class="empty-state"><strong>Nothing here</strong>No student used the AI helpers <?= $days === 0 ? 'today' : 'in this period' ?><?= $q !== '' ? ' with that name or roll number' : '' ?>.</div></div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Student</th><th class="num">Answers</th><th class="num">Days used</th><th class="num">Tokens in / out</th><th class="num">Estimated cost</th><th class="num">Today</th><?php if ($chats): ?><th></th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($rows as $r):
                    $used = $today[$r['id']] ?? 0;
                    $left = Ai::remaining($r['id']); ?>
                    <tr>
                        <td><?= e($r['name']) ?><span class="cell-sub" style="display: block;"><?= e($r['roll_no']) ?> · <?= $r['type'] === Student::TYPE_STUDENT ? 'Institute student' : 'User' ?></span></td>
                        <td class="num"><?= number_format($r['answers']) ?></td>
                        <td class="num"><?= number_format($r['days']) ?></td>
                        <td class="num"><?= number_format($r['tin']) ?> / <?= number_format($r['tout']) ?></td>
                        <td class="num"><?= $priced ? e(AiGenerator::inr(AiGenerator::cost($provider, $r['tin'], $r['tout']))) : '—' ?></td>
                        <td class="num"><?= $used ?> used<span class="cell-sub" style="display: block;"><?= $left ?> left</span></td>
                        <?php if ($chats): ?><td><a class="btn btn-sm" href="<?= e(url('admin/ai_chats.php?days=180&q=' . rawurlencode($r['roll_no']))) ?>">Chats</a></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php if (!$priced): ?>
    <p class="cell-sub">For the estimated cost, enter the provider's prices (US $ per million tokens) under <a href="<?= e(url('super/ai.php')) ?>">AI helpers</a> &gt; Question generator.</p>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
