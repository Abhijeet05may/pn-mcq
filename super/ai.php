<?php

/**
 * Super admin: the AI helpers. Switch them on, choose the models, the
 * students' daily limit and the language, and see what they cost.
 *
 * The key itself is never entered here. It lives in the credentials
 * file with the database password, where a web form cannot leak it.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save') {
        set_setting('ai_enabled', !empty($_POST['ai_enabled']) && Ai::configured() ? '1' : '0');
        foreach (['ai_model_fast', 'ai_model_smart'] as $k) {
            $v = trim((string)($_POST[$k] ?? ''));
            if (preg_match('/^[a-z0-9.\-]{3,60}$/', $v)) {
                set_setting($k, $v);
            }
        }
        set_setting('ai_daily_limit', (string)max(0, min(500, (int)($_POST['ai_daily_limit'] ?? 20))));
        set_setting('ai_language', in_array($_POST['ai_language'] ?? '', ['hinglish', 'english', 'hindi'], true) ? $_POST['ai_language'] : 'hinglish');
        flash('AI settings saved.');
    } elseif ($action === 'clear_cache') {
        Db::run('DELETE FROM ai_cache');
        flash('Saved AI answers cleared. Each will be written again the next time someone asks.');
    }
    redirect('super/ai.php');
}

$usage = Db::all(
    "SELECT day,
            SUM(CASE WHEN who LIKE 'student:%' THEN calls ELSE 0 END) AS student_calls,
            SUM(CASE WHEN who LIKE 'staff:%' THEN calls ELSE 0 END)   AS staff_calls,
            SUM(input_tokens) AS tin, SUM(output_tokens) AS tout,
            COUNT(DISTINCT CASE WHEN who LIKE 'student:%' THEN who END) AS students
       FROM ai_usage WHERE day >= CURDATE() - INTERVAL 30 DAY
      GROUP BY day ORDER BY day DESC"
);
$cached = (int)Db::value('SELECT COUNT(*) FROM ai_cache');

$pageTitle = 'AI helpers';
$area      = AREA_SUPER;
$navKey    = 'super-ai';
require __DIR__ . '/../includes/header.php';
?>

<?php if (!Ai::configured()): ?>
    <div class="notice notice-warn">
        <strong>No API key yet.</strong> Add a Claude API key to <code>config/credentials.php</code> (on this machine,
        <code>credentials.local.php</code>) as <code>'ai' => ['api_key' => '...']</code>, the same way as in
        <code>credentials.sample.php</code>. Until then every AI feature stays off, whatever is set below.
    </div>
<?php endif; ?>

<div class="panel">
    <div class="panel-head">Settings</div>
    <div class="panel-body">
        <form method="post" action="ai.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <div class="form-group">
                <label class="check-inline">
                    <input type="checkbox" name="ai_enabled" value="1" <?= get_setting('ai_enabled') === '1' ? 'checked' : '' ?> <?= Ai::configured() ? '' : 'disabled' ?>>
                    <span>AI helpers switched on</span>
                </label>
            </div>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="m-fast">Quick model</label>
                    <input type="text" id="m-fast" name="ai_model_fast" class="form-control" value="<?= e((string)get_setting('ai_model_fast')) ?>">
                    <p class="hint">Test reviews, study plans, tags, batch summaries.</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="m-smart">Careful model</label>
                    <input type="text" id="m-smart" name="ai_model_smart" class="form-control" value="<?= e((string)get_setting('ai_model_smart')) ?>">
                    <p class="hint">Explanations, doubts, solutions, question checks.</p>
                </div>
            </div>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="limit">AI answers per student per day</label>
                    <input type="number" id="limit" name="ai_daily_limit" class="form-control" min="0" max="500" value="<?= (int)(get_setting('ai_daily_limit') ?? 20) ?>">
                    <p class="hint">Answers already saved from an earlier student do not count. 0 stops students using it.</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="lang">Language for students</label>
                    <?php $lang = get_setting('ai_language') ?? 'hinglish'; ?>
                    <select id="lang" name="ai_language" class="form-control">
                        <option value="hinglish" <?= $lang === 'hinglish' ? 'selected' : '' ?>>Hinglish</option>
                        <option value="english" <?= $lang === 'english' ? 'selected' : '' ?>>English</option>
                        <option value="hindi" <?= $lang === 'hindi' ? 'selected' : '' ?>>Hindi</option>
                    </select>
                </div>
            </div>
            <button type="submit" class="btn btn-primary">Save</button>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head panel-head-split">
        <span>Use, last 30 days</span>
        <form method="post" action="ai.php" class="inline-form" onsubmit="return confirm('Clear all saved AI answers? They will be written (and paid for) again when asked.');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="clear_cache">
            <button type="submit" class="btn btn-sm">Clear <?= $cached ?> saved answers</button>
        </form>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Day</th><th class="num">Student answers</th><th class="num">Students</th><th class="num">Staff answers</th><th class="num">Tokens in / out</th></tr></thead>
            <tbody>
            <?php if (!$usage): ?>
                <tr><td colspan="5"><div class="empty-state"><strong>Nothing yet</strong>Use appears here once the helpers are on.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($usage as $u): ?>
                <tr>
                    <td><?= e(date('d M Y', (int)strtotime($u['day']))) ?></td>
                    <td class="num"><?= (int)$u['student_calls'] ?></td>
                    <td class="num"><?= (int)$u['students'] ?></td>
                    <td class="num"><?= (int)$u['staff_calls'] ?></td>
                    <td class="num"><?= number_format((int)$u['tin']) ?> / <?= number_format((int)$u['tout']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
