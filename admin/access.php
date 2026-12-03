<?php
/**
 * Which features each kind of student gets (lib/Access.php): one column
 * per kind (guest, free user, institute student, each paid plan), one row
 * per feature, in groups. The admin decides; nothing is fixed in code but
 * the starting values. One student's own values are on their Edit page.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$plans = Plans::all();
$audiences = Access::BASE;
// Each paid plan is a column of its own (admin/plans.php).
foreach ($plans as $p) {
    $audiences['plan:' . (int)$p['id']] = $p['name'];
}
$who = (string)(Auth::user()['name'] ?? 'Admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save') {
        foreach (array_keys($audiences) as $aud) {
            // Only a column the form sent: a plan added in another tab since
            // this page was opened must not be wiped by a form without it.
            if (!isset($_POST['v'][$aud]) || !is_array($_POST['v'][$aud])) {
                continue;
            }
            $values = (array)$_POST['v'][$aud];
            // Every feature of a column is written, so what the page showed is what is saved.
            $full = [];
            foreach (Access::FEATURES as $f => [, $kind, $accountsOnly]) {
                if ($aud === 'guest' && $accountsOnly) {
                    continue;
                }
                $full[$f] = $kind === 'bool' ? (($values[$f] ?? '0') === '1' ? '1' : '0') : (string)($values[$f] ?? '');
            }
            Access::save($aud, $full, $who);
        }
        flash('Saved. Students see the change on their next page.');
    } elseif ($action === 'defaults' && isset($audiences[$_POST['audience'] ?? ''])) {
        // A plan starts again from what an institute student has.
        Access::save((string)$_POST['audience'], [], $who);
        flash($audiences[$_POST['audience']] . ': back to the starting values.');
    }
    redirect('admin/access.php');
}

// Each column as its own audience: what is saved, else the starting value.
$values = [];
foreach (array_keys($audiences) as $aud) {
    foreach (array_keys(Access::FEATURES) as $f) {
        $values[$aud][$f] = Access::audienceValue($aud, $f);
    }
}

// The rows, in groups, each with a line saying what it means.
$groups = [
    'Tests' => [
        'tests'              => 'Every paper started counts, retries included. A guest: in all, by mobile or email.',
        'first_chapter_only' => 'Only the first chapter of the exam, as listed under Chapters.',
        'multi_chapter'      => 'Tick several chapters for one practice test.',
        'max_questions'      => 'The longest practice test they can choose.',
        'mock_papers'        => 'Full, timed papers under Mock papers.',
        'exam_center'        => 'The computer-based exam\'s own screen. Off: always the Modern screen.',
    ],
    'After a test' => [
        'solutions'          => 'Worked solutions in the answer review (if Settings shows them at all).',
        'leaderboard'        => 'Rank and percentile on the result, and the batch leaderboard.',
        'retry_practice'     => '"Retry the ones I missed", and practice from the notebook.',
        'progress'           => 'The chapter map and "Chapters to revise" on the dashboard.',
        'daily_set'          => 'Ten questions a day from their mistakes and weak chapters.',
    ],
    'Study' => [
        'notes'              => 'Notes uploaded by staff, read on the site. Only while the super admin has notes switched on.',
        'lectures'           => 'Lectures added for every student, not a batch\'s; a batch\'s lectures stay for its students. Only while Recorded lectures is switched on.',
    ],
    'Together' => [
        'group_tests'        => 'Group tests they may make a day. Sitting one counts as a test.',
    ],
    'Teacher and AI' => [
        'ai_per_day'         => 'Answers from the AI teacher a day, never above the site\'s own limit.',
        'doubts_per_day'     => 'Questions they may send to a teacher a day.',
    ],
    'Account' => [
        'devices'            => 'Signing in on one more signs out the oldest.',
    ],
];

// Who is in each column now, for the column's card.
$counts = [];
try {
    $counts['user'] = (int)Db::value('SELECT COUNT(*) FROM students s WHERE s.is_active = 1 AND s.deleted_at IS NULL AND ' . Student::typeSql('user', 's')
        . ' AND NOT EXISTS (SELECT 1 FROM plan_purchases pp WHERE pp.student_id = s.id AND pp.starts_at <= NOW() AND pp.ends_at > NOW())');
    $counts['student'] = (int)Db::value('SELECT COUNT(*) FROM students s WHERE s.is_active = 1 AND s.deleted_at IS NULL AND ' . Student::typeSql('student', 's'));
    foreach (Db::all('SELECT plan_id, COUNT(DISTINCT student_id) n FROM plan_purchases WHERE starts_at <= NOW() AND ends_at > NOW() GROUP BY plan_id') as $r) {
        $counts['plan:' . (int)$r['plan_id']] = (int)$r['n'];
    }
} catch (PDOException $e) {
    error_log('feature access counts: ' . $e->getMessage());
}
$cards = [
    'guest'   => ['No account', null],
    'user'    => ['Made their own account', $counts['user'] ?? 0],
    'student' => ['Assigned by you', $counts['student'] ?? 0],
];
foreach ($plans as $p) {
    $cards['plan:' . (int)$p['id']] = [Plans::money(Plans::price($p)) . ' · ' . (int)$p['days'] . ' days' . ($p['is_active'] ? '' : ' · off sale'), $counts['plan:' . (int)$p['id']] ?? 0];
}

$pageTitle = 'Feature access';
$area      = AREA_ADMIN;
$navKey    = 'access';
require __DIR__ . '/../includes/header.php';
?>
<style>
    /* The grid: features down, kinds of student across. The header row and
       the feature column stay in view while the grid scrolls. */
    .fa-intro { display: flex; gap: var(--space-4); flex-wrap: wrap; align-items: flex-start; justify-content: space-between; margin-bottom: var(--space-4); }
    .fa-intro p { margin: 0; max-width: 760px; color: var(--text-secondary); }
    .fa-legend { display: flex; gap: var(--space-4); flex-wrap: wrap; font-size: 13px; color: var(--text-muted); align-items: center; }
    .fa-legend b { color: var(--text-primary); font-weight: 600; }
    .fa-wrap { position: relative; overflow: auto; max-height: calc(100vh - 220px); max-height: calc(100dvh - 220px); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); }
    .fa-grid { border-collapse: separate; border-spacing: 0; width: 100%; min-width: 760px; }
    .fa-grid th, .fa-grid td { padding: 10px 14px; border-bottom: 1px solid var(--border); text-align: center; vertical-align: middle; background: var(--surface-raised); }
    .fa-grid thead th { position: sticky; top: 0; z-index: 3; background: var(--surface-sunken); vertical-align: top; }
    .fa-grid .fa-feat { position: sticky; left: 0; z-index: 2; text-align: left; min-width: 260px; max-width: 320px; box-shadow: 1px 0 0 var(--border); }
    .fa-grid thead .fa-feat { z-index: 4; }
    .fa-col { min-width: 132px; }
    .fa-col-name { font-weight: 700; color: var(--text-primary); font-size: 14px; line-height: 1.3; }
    .fa-col-sub { font-size: 12px; color: var(--text-muted); font-weight: 400; margin-top: 2px; }
    .fa-col-count { display: inline-block; margin-top: 6px; font-size: 11px; font-weight: 600; padding: 1px 8px; border-radius: var(--radius-pill); background: var(--accent-soft); color: var(--accent); }
    .fa-col-link { display: block; font-size: 12px; font-weight: 400; margin-top: 4px; }
    .fa-group th { position: sticky; left: 0; text-align: left; background: var(--surface-page); font-size: 11px; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted); padding: 8px 14px; }
    .fa-name { font-weight: 600; color: var(--text-primary); font-size: 14px; }
    .fa-help { font-size: 12px; color: var(--text-muted); margin-top: 2px; font-weight: 400; line-height: 1.4; }
    .fa-grid tbody tr:hover td, .fa-grid tbody tr:hover .fa-feat { background: var(--surface-sunken); }
    .fa-na { color: var(--text-faint); font-size: 13px; }

    /* An on/off switch: a real checkbox, drawn as a track and a knob. */
    .fa-switch { position: relative; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; margin: 0; font-weight: 400; }
    .fa-switch input[type="checkbox"] { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .fa-track { width: 38px; height: 22px; border-radius: var(--radius-pill); background: var(--border); position: relative; transition: background .15s ease; flex: none; }
    .fa-track::after { content: ""; position: absolute; top: 3px; left: 3px; width: 16px; height: 16px; border-radius: 50%; background: var(--surface-raised); box-shadow: var(--shadow-sm); transition: transform .15s ease; }
    .fa-switch input:checked + .fa-track { background: var(--state-success); }
    .fa-switch input:checked + .fa-track::after { transform: translateX(16px); }
    .fa-switch input:focus-visible + .fa-track { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
    .fa-state { font-size: 12px; color: var(--text-muted); width: 22px; text-align: left; }
    @media (prefers-reduced-motion: reduce) { .fa-track, .fa-track::after { transition: none; } }

    /* A number, or no limit (∞). */
    .fa-num { display: inline-flex; align-items: stretch; border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; background: var(--surface-raised); }
    .fa-num input { width: 64px; border: 0; padding: 6px 8px; text-align: center; font: inherit; font-size: 14px; color: var(--text-primary); background: transparent; -moz-appearance: textfield; }
    .fa-num input::-webkit-outer-spin-button, .fa-num input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
    .fa-num input::placeholder { color: var(--text-secondary); font-size: 16px; }
    .fa-num input:focus { outline: none; }
    .fa-num:focus-within { border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-soft); }
    .fa-inf { border: 0; border-left: 1px solid var(--border); background: var(--surface-sunken); color: var(--text-muted); padding: 0 10px; cursor: pointer; font-size: 16px; }
    .fa-inf[aria-pressed="true"] { background: var(--accent-soft); color: var(--accent); font-weight: 700; }
    .fa-zero { display: block; font-size: 11px; color: var(--state-danger); margin-top: 3px; }
    .fa-zero[hidden] { display: none; }

    /* What has changed since the page opened. */
    .fa-grid td.is-changed { background: var(--state-warning-soft); }
    .fa-bar { position: sticky; bottom: 0; z-index: 5; margin-top: var(--space-3); display: flex; gap: var(--space-3); align-items: center; justify-content: space-between;
              padding: var(--space-3) var(--space-4); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-overlay); box-shadow: var(--shadow-md); }
    .fa-bar-msg { font-size: 14px; color: var(--text-secondary); }
    .fa-bar.has-changes { border-color: var(--state-warning); }
    .fa-bar.has-changes .fa-bar-msg { color: var(--text-primary); font-weight: 600; }
    .fa-reset { display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: center; margin-top: var(--space-4); font-size: 13px; color: var(--text-muted); }
</style>

<div class="fa-intro">
    <p>What each kind of student may use. A free user who buys a plan gets that plan's column while it lasts; an institute student is never limited by a plan. Checked on the server every time. For one student only, open them under <a href="<?= e(url('admin/students.php')) ?>">Students</a>.</p>
    <div class="fa-legend" aria-hidden="true">
        <span><b>∞</b> no limit</span>
        <span><b>0</b> switched off</span>
        <span><b>Yellow</b> changed, not saved</span>
    </div>
</div>

<form method="post" action="access.php" id="fa-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <div class="fa-wrap">
        <table class="fa-grid">
            <thead>
                <tr>
                    <th class="fa-feat" scope="col"><span class="fa-col-name">Feature</span></th>
                    <?php foreach ($audiences as $aud => $label): [$sub, $n] = $cards[$aud]; ?>
                        <th class="fa-col" scope="col">
                            <div class="fa-col-name"><?= e($label) ?></div>
                            <div class="fa-col-sub"><?= e($sub) ?></div>
                            <?php if ($n !== null): ?><span class="fa-col-count"><?= (int)$n ?> now</span><?php endif; ?>
                            <?php if (str_starts_with($aud, 'plan:')): ?>
                                <a class="fa-col-link" href="<?= e(url('admin/plans.php?edit=' . (int)substr($aud, 5))) ?>#plan-form">Edit plan</a>
                            <?php endif; ?>
                        </th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($groups as $group => $rows): ?>
                <tr class="fa-group"><th colspan="<?= count($audiences) + 1 ?>" scope="colgroup"><?= e($group) ?></th></tr>
                <?php foreach ($rows as $f => $help): [$label, $kind, $accountsOnly] = Access::FEATURES[$f]; ?>
                    <tr>
                        <th class="fa-feat" scope="row">
                            <div class="fa-name"><?= e($label) ?><?php if (Features::accessOff($f)): ?> <span class="pill pill-warn" title="Switched off for the whole site in the Control Panel: nobody has it, whatever is set here.">Off in Control Panel</span><?php endif; ?></div>
                            <div class="fa-help"><?= e($help) ?></div>
                        </th>
                        <?php foreach (array_keys($audiences) as $aud):
                            $v = $values[$aud][$f];
                            $name = 'v[' . $aud . '][' . $f . ']';
                            $aria = $label . ': ' . $audiences[$aud]; ?>
                            <td>
                                <?php if ($aud === 'guest' && $accountsOnly): ?>
                                    <span class="fa-na" title="Needs an account">Needs an account</span>
                                <?php elseif ($kind === 'bool'): ?>
                                    <label class="fa-switch">
                                        <input type="hidden" name="<?= e($name) ?>" value="0">
                                        <input type="checkbox" name="<?= e($name) ?>" value="1" <?= $v ? 'checked' : '' ?> data-initial="<?= $v ? '1' : '0' ?>" aria-label="<?= e($aria) ?>">
                                        <span class="fa-track" aria-hidden="true"></span>
                                        <span class="fa-state" aria-hidden="true"><?= $v ? 'On' : 'Off' ?></span>
                                    </label>
                                <?php else: ?>
                                    <span class="fa-num">
                                        <input type="number" name="<?= e($name) ?>" min="0" max="100000" inputmode="numeric" placeholder="∞"
                                               value="<?= $v === null ? '' : (int)$v ?>" data-initial="<?= $v === null ? '' : (int)$v ?>" aria-label="<?= e($aria . ' (empty: no limit)') ?>">
                                        <button type="button" class="fa-inf" aria-pressed="<?= $v === null ? 'true' : 'false' ?>" title="No limit" aria-label="No limit: <?= e($aria) ?>">∞</button>
                                    </span>
                                    <span class="fa-zero" <?= $v === 0 ? '' : 'hidden' ?>>Off</span>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="fa-bar" id="fa-bar" aria-live="polite">
        <span class="fa-bar-msg" id="fa-msg">No changes.</span>
        <span style="display: flex; gap: var(--space-2);">
            <button type="button" class="btn" id="fa-undo" disabled>Undo changes</button>
            <button type="submit" class="btn btn-primary" id="fa-save">Save</button>
        </span>
    </div>
</form>

<div class="fa-reset">
    <span>Put a column back to its starting values:</span>
    <?php foreach ($audiences as $aud => $label): ?>
        <form method="post" action="access.php" style="margin: 0;" onsubmit="return confirm('Put <?= e(addslashes($label)) ?> back to the starting values?');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="defaults">
            <input type="hidden" name="audience" value="<?= e($aud) ?>">
            <button type="submit" class="btn btn-sm"><?= e($label) ?></button>
        </form>
    <?php endforeach; ?>
</div>

<script>
(function () {
    var form = document.getElementById('fa-form');
    var bar = document.getElementById('fa-bar');
    var msg = document.getElementById('fa-msg');
    var undo = document.getElementById('fa-undo');

    function current(el) { return el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value.trim(); }

    function paint(el) {
        var td = el.closest('td');
        if (el.type === 'checkbox') {
            td.querySelector('.fa-state').textContent = el.checked ? 'On' : 'Off';
        } else {
            td.querySelector('.fa-inf').setAttribute('aria-pressed', el.value.trim() === '' ? 'true' : 'false');
            td.querySelector('.fa-zero').hidden = el.value.trim() !== '0';
        }
        td.classList.toggle('is-changed', current(el) !== el.getAttribute('data-initial'));
    }

    function count() {
        var n = form.querySelectorAll('td.is-changed').length;
        msg.textContent = n === 0 ? 'No changes.' : (n === 1 ? '1 change not saved yet.' : n + ' changes not saved yet.');
        bar.classList.toggle('has-changes', n > 0);
        undo.disabled = n === 0;
    }

    form.addEventListener('input', function (ev) { if (ev.target.hasAttribute('data-initial')) { paint(ev.target); count(); } });
    form.addEventListener('change', function (ev) { if (ev.target.hasAttribute('data-initial')) { paint(ev.target); count(); } });

    // ∞: no limit; pressed again, back to the number it had (or 1).
    form.addEventListener('click', function (ev) {
        var btn = ev.target.closest('.fa-inf');
        if (!btn) return;
        var input = btn.parentNode.querySelector('input');
        if (input.value.trim() === '') {
            input.value = input.getAttribute('data-last') || (input.getAttribute('data-initial') || '1');
        } else {
            input.setAttribute('data-last', input.value);
            input.value = '';
        }
        paint(input);
        count();
    });

    undo.addEventListener('click', function () {
        form.querySelectorAll('[data-initial]').forEach(function (el) {
            if (el.type === 'checkbox') el.checked = el.getAttribute('data-initial') === '1';
            else el.value = el.getAttribute('data-initial');
            paint(el);
        });
        count();
    });

    // Leaving with changes not saved asks first.
    var saving = false;
    form.addEventListener('submit', function () { saving = true; });
    window.addEventListener('beforeunload', function (ev) {
        if (!saving && form.querySelector('td.is-changed')) { ev.preventDefault(); ev.returnValue = ''; }
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
