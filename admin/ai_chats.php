<?php

/**
 * What students asked the AI teacher on its own page, and what it answered
 * (lib/AiTutor.php, migration 088). Reading only: staff never write here.
 *
 * In admin/ because each conversation names its student (the owner chose
 * that the office may read them). Kept to the admin's branches; opening
 * one is noted for the super admin like opening a record.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('ai_ask');

$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
$days = in_array((int)($_GET['days'] ?? 30), [1, 7, 30, 180], true) ? (int)($_GET['days'] ?? 30) : 30;
$open = (int)($_GET['id'] ?? 0);
$chat = $open && AiTutor::ready() ? AiTutor::oneForStaff($open) : null;
if ($open && !$chat) {
    flash('That conversation is not here, or not one of your branches\' students.', 'error');
    redirect('admin/ai_chats.php');
}
if ($chat) {
    StudentRecord::viewed(Auth::user(), (int)$chat['student_id'], 'admin/ai_chats.php');
}

$pageTitle = 'AI teacher chats';
$area      = AREA_ADMIN;
$navKey    = 'ai-chats';
require __DIR__ . '/../includes/header.php';
?>
<?php if (!AiTutor::ready()): ?>
    <div class="panel"><div class="panel-body"><div class="empty-state"><strong>Database update needed</strong>Run migration 088 to keep the AI teacher's conversations.</div></div></div>
<?php elseif ($chat):
    $topic = AiTutor::topicLabel($chat); ?>
    <p><a href="<?= e(url('admin/ai_chats.php')) ?>">‹ All conversations</a></p>
    <div class="panel">
        <div class="panel-head panel-head-split">
            <span><?= e((string)$chat['title']) ?><?php if ($topic !== ''): ?> <span class="cell-sub"><?= e($topic) ?></span><?php endif; ?></span>
            <span class="cell-sub"><?= e((string)$chat['student_name']) ?> (<?= e((string)$chat['roll_no']) ?>) · started <?= e(fmt_datetime((string)$chat['created_at'])) ?></span>
        </div>
        <div class="panel-body">
            <?php foreach (AiTutor::messages((int)$chat['id']) as $m): ?>
                <div class="aic-msg <?= $m['role'] === 'ai' ? 'ai' : 'me' ?>">
                    <div class="aic-who"><?= $m['role'] === 'ai' ? 'AI teacher' : e((string)$chat['student_name']) ?>
                        <span class="cell-sub"><?= e(fmt_datetime((string)$m['created_at'])) ?></span>
                        <?php if ($m['had_photo']): ?><span class="pill">Sent a photo (not kept)</span><?php endif; ?>
                        <?php if ($m['doubt_id'] !== null): ?><span class="pill pill-ok">Sent to a teacher as a doubt</span><?php endif; ?>
                    </div>
                    <div class="aic-body"><?= trim((string)$m['body']) !== '' ? preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', e(trim((string)$m['body']))) : '<em class="cell-sub">(only a photo)</em>' ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <link rel="stylesheet" href="<?= e(url('assets/vendor/katex/katex.min.css')) ?>">
    <script src="<?= e(url('assets/vendor/katex/katex.min.js')) ?>"></script>
    <script src="<?= e(url('assets/vendor/katex/contrib/auto-render.min.js')) ?>"></script>
    <script>
        document.querySelectorAll('.aic-body').forEach(function (el) {
            try {
                renderMathInElement(el, { delimiters: [{ left: '$$', right: '$$', display: true }, { left: '$', right: '$', display: false }], throwOnError: false });
            } catch (e) { /* the text stays as written */ }
        });
    </script>
<?php else:
    $stats = AiTutor::stats();
    $rows = AiTutor::forStaff(['q' => $q, 'days' => $days]); ?>
    <div class="stat-grid">
        <div class="stat-card"><div class="stat-val"><?= $stats['today'] ?></div><div class="stat-label">Questions today</div></div>
        <div class="stat-card"><div class="stat-val"><?= $stats['week'] ?></div><div class="stat-label">In the last 7 days</div></div>
        <div class="stat-card"><div class="stat-val"><?= $stats['month'] ?></div><div class="stat-label">In the last 30 days</div></div>
        <div class="stat-card"><div class="stat-val"><?= $stats['students'] ?></div><div class="stat-label">Students who asked in 30 days</div></div>
    </div>

    <div class="panel"><div class="panel-body">
        <form method="get" action="ai_chats.php" class="filter-bar">
            <div class="form-group">
                <label class="form-label" for="f-q">Search</label>
                <input type="text" name="q" id="f-q" class="form-control" value="<?= e($q) ?>" placeholder="Student, roll number or question">
            </div>
            <div class="form-group">
                <label class="form-label" for="f-days">Last asked</label>
                <select name="days" id="f-days" class="form-control">
                    <?php foreach ([1 => 'Today', 7 => 'Last 7 days', 30 => 'Last 30 days', 180 => 'Last 6 months'] as $d => $l): ?>
                        <option value="<?= $d ?>" <?= $days === $d ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group"><button type="submit" class="btn">Show</button></div>
        </form>
    </div></div>

    <?php if (!$rows): ?>
        <div class="panel"><div class="panel-body"><div class="empty-state"><strong>No conversations here</strong>What students ask the AI teacher on its page appears here.</div></div></div>
    <?php else: ?>
        <div class="panel"><div class="table-wrap"><table class="table">
            <thead><tr><th>Student</th><th>Question</th><th>Messages</th><th>Last asked</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $topic = AiTutor::topicLabel($r); ?>
                <tr>
                    <td><?= e((string)$r['student_name']) ?><div class="cell-sub"><?= e((string)$r['roll_no']) ?></div></td>
                    <td><?= e((string)$r['title']) ?><?php if ($topic !== ''): ?><div class="cell-sub"><?= e($topic) ?></div><?php endif; ?></td>
                    <td><?= (int)$r['messages'] ?><?php if ((int)$r['to_teacher'] > 0): ?> <span class="pill pill-ok"><?= (int)$r['to_teacher'] ?> to a teacher</span><?php endif; ?></td>
                    <td><?= e(fmt_datetime((string)$r['updated_at'])) ?></td>
                    <td><a class="btn btn-sm" href="<?= e(url('admin/ai_chats.php?id=' . (int)$r['id'])) ?>">Read</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div></div>
    <?php endif; ?>
<?php endif; ?>
<style>
    .aic-msg { padding: var(--space-3) var(--space-4); border-radius: var(--radius); margin-bottom: var(--space-3); border: 1px solid var(--border); }
    .aic-msg.me { background: var(--accent-soft); border-color: transparent; margin-left: 10%; }
    .aic-msg.ai { background: var(--surface-raised); margin-right: 10%; }
    .aic-who { font-weight: 600; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 4px; }
    .aic-body { white-space: pre-wrap; overflow-wrap: anywhere; line-height: 1.55; }
</style>
<?php require __DIR__ . '/../includes/footer.php'; ?>
