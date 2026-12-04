<?php
/**
 * Control access (lib/StaffAccess.php): which parts of the staff side
 * editors may open, set by the admin; and, for the super admin, which
 * parts admins may open. Below, one person's own values until a date.
 *
 * What an admin cannot open they cannot give: refused on the server
 * (StaffAccess::refuse()), the switch is only drawn disabled to say so.
 *
 * At the foot, the admission form on the website (decision F85,
 * Admission::setPublic()): an admin of every branch opens or closes it;
 * any admin with the Admission part ticks their own branches' batches.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);

$me = Auth::user();
$isSuper = Auth::isSuper();
$self = 'admin/control_access.php';

// Whom the person picker offers: editors and teachers to an admin; admins too to the super admin.
$pickRoles = $isSuper ? [ROLE_EDITOR, ROLE_TEACHER, ROLE_ADMIN] : [ROLE_EDITOR, ROLE_TEACHER];
// The columns an actor sets beside Admins (the super admin's alone).
$giveRoles = [ROLE_EDITOR, ROLE_TEACHER];
$staffList = Db::all(
    'SELECT id, username, display_name, role, is_active FROM admin_users WHERE role IN (' . implode(',', array_fill(0, count($pickRoles), '?')) . ')
      ORDER BY role, is_active DESC, display_name, username',
    $pickRoles
);
$staffById = [];
foreach ($staffList as $s) {
    $staffById[(int)$s['id']] = $s;
}

$report = static function (array $r, string $done): void {
    if ($r['changed'] > 0) {
        flash($done . ' ' . $r['changed'] . ' ' . ($r['changed'] === 1 ? 'change' : 'changes') . ' saved; they apply on the next page each person opens.');
    } elseif (!$r['refused']) {
        flash('Nothing was changed.', 'info');
    }
    if ($r['refused']) {
        flash('Not changed: ' . implode(' · ', $r['refused']), 'error');
    }
};

// The public admission form (migration 085): whoever may open the desk, while the feature is on.
require_once __DIR__ . '/../includes/admission_public.php';
$admissionHere = admission_public_here();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'roles') {
        $sent = (array)($_POST['v'] ?? []);
        foreach ($isSuper ? [ROLE_ADMIN, ROLE_EDITOR, ROLE_TEACHER] : [ROLE_EDITOR, ROLE_TEACHER] as $role) {
            if (!isset($sent[$role]) || !is_array($sent[$role])) {
                continue;
            }
            $values = [];
            foreach ((array)$sent[$role] as $key => $v) {
                if (isset(StaffAccess::PERMS[$key]) && StaffAccess::mayHold($role, $key)) {
                    $values[$key] = $v === '1';
                }
            }
            $report(StaffAccess::saveRole($role, $values, $me), StaffLogin::roleLabel($role) . 's:');
        }
        redirect($self);
    }

    if ($action === 'admission_public') {
        admission_public_save($me, $self . '#admission');
    }

    $pid = (int)($_POST['person'] ?? 0);
    if (!isset($staffById[$pid])) {
        flash('Choose a staff member from the list.', 'error');
        redirect($self);
    }
    if ($action === 'person') {
        $values = [];
        foreach ((array)($_POST['p'] ?? []) as $key => $v) {
            if (isset(StaffAccess::PERMS[$key])) {
                $values[$key] = match ((string)$v) { '1' => true, '0' => false, default => null };
            }
        }
        $ends = trim((string)($_POST['ends'] ?? ''));
        $report(StaffAccess::savePerson($pid, $values, $ends === '' ? null : $ends, $me), 'Saved for this person:');
    } elseif ($action === 'clear') {
        $report(StaffAccess::clearPerson($pid, $me), 'Back to their role:');
    }
    redirect($self . '?person=' . $pid . '#person');
}

// ---- the page ---------------------------------------------------------------

$byGroup = [];
foreach (StaffAccess::PERMS as $key => [$label, $group, $what]) {
    $byGroup[$group][$key] = [$label, $what];
}
$featureOff = static fn(string $key): bool => isset(StaffAccess::FEATURE[$key]) && !Features::on(StaffAccess::FEATURE[$key]);

$person = isset($_GET['person'], $staffById[(int)$_GET['person']]) ? $staffById[(int)$_GET['person']] : null;
$personOwn = $person ? StaffAccess::personValues((int)$person['id']) : [];
$personEnds = null;
foreach ($personOwn as [, $ends]) {
    $personEnds = $ends !== null ? max((string)$personEnds, $ends) : $personEnds;
}
$withOwn = StaffAccess::peopleWithOwn();
$recent = StaffAudit::recentAccess(8);
$nameOf = static fn(array $s): string => (string)($s['display_name'] ?: $s['username']);

$pageTitle = 'Control access';
$area      = AREA_ADMIN;
$navKey    = 'control-access';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .ca-intro { margin: 0 0 var(--space-4); max-width: 820px; color: var(--text-secondary); }
    .ca-wrap { overflow-x: auto; border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); }
    .ca-grid { border-collapse: separate; border-spacing: 0; width: 100%; min-width: 560px; }
    .ca-grid th, .ca-grid td { padding: 10px 14px; border-bottom: 1px solid var(--border); text-align: center; vertical-align: middle; }
    .ca-grid thead th { background: var(--surface-sunken); font-size: 13px; color: var(--text-primary); }
    .ca-grid .ca-part { text-align: left; min-width: 240px; }
    .ca-grid tbody tr:last-child td, .ca-grid tbody tr:last-child th { border-bottom: 0; }
    .ca-group th { text-align: left; background: var(--surface-page); font-size: 11px; letter-spacing: .08em; text-transform: uppercase; color: var(--text-muted); padding: 8px 14px; }
    .ca-name { font-weight: 600; color: var(--text-primary); font-size: 14px; }
    .ca-what { font-size: 12px; color: var(--text-muted); margin-top: 2px; font-weight: 400; line-height: 1.4; }
    .ca-na, .ca-note { color: var(--text-faint); font-size: 12px; display: block; }
    .ca-note { color: var(--text-muted); margin-top: 4px; }
    .ca-switch { position: relative; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; margin: 0; font-weight: 400; }
    .ca-switch input[type="checkbox"] { position: absolute; opacity: 0; width: 1px; height: 1px; }
    .ca-track { width: 38px; height: 22px; border-radius: var(--radius-pill); background: var(--border); position: relative; transition: background .15s ease; flex: none; }
    .ca-track::after { content: ""; position: absolute; top: 3px; left: 3px; width: 16px; height: 16px; border-radius: 50%; background: var(--surface-raised); box-shadow: var(--shadow-sm); transition: transform .15s ease; }
    .ca-switch input:checked + .ca-track { background: var(--state-success); }
    .ca-switch input:checked + .ca-track::after { transform: translateX(16px); }
    .ca-switch input:focus-visible + .ca-track { outline: 2px solid var(--focus-ring); outline-offset: 2px; }
    .ca-switch input:disabled + .ca-track { opacity: .45; cursor: not-allowed; }
    .ca-state { font-size: 12px; color: var(--text-muted); width: 44px; text-align: left; }
    @media (prefers-reduced-motion: reduce) { .ca-track, .ca-track::after { transition: none; } }
    .ca-bar { display: flex; gap: var(--space-3); align-items: center; justify-content: flex-end; margin-top: var(--space-3); flex-wrap: wrap; }
    .ca-section { margin-top: var(--space-6); scroll-margin-top: 80px; }
    .ca-section h2 { font-size: 18px; margin: 0 0 var(--space-2); }
    .ca-pick { display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: center; margin-bottom: var(--space-4); }
    .ca-pick select { width: auto; min-width: 240px; }
    .ca-ends { display: flex; gap: var(--space-2); align-items: center; flex-wrap: wrap; margin-top: var(--space-3); }
    .ca-ends input { width: auto; }
    .ca-own td { background: var(--state-warning-soft); }
    .ca-log { list-style: none; margin: 0; padding: 0; border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); }
    .ca-log li { padding: 10px 14px; border-top: 1px solid var(--border); font-size: 14px; }
    .ca-log li:first-child { border-top: 0; }
    .ca-log small { color: var(--text-muted); }
    .ca-log ul { margin: 4px 0 0; padding-left: 18px; color: var(--text-secondary); font-size: 13px; }
</style>

<p class="ca-intro">
    Lock a part and it leaves that person's menu, and its pages tell them it is locked. Nothing is deleted.
    <?php if ($isSuper): ?>
        The <b>Admins</b> column is yours alone. It is also the most editors can have: an admin cannot give what admins lack.
        What each part opens, in Hinglish or English: <a href="<?= e(url('super/access_guide.php')) ?>#perms">Access guide</a>.
    <?php else: ?>
        You can give editors and teachers only what you can open yourself (a teacher's own parts are yours to give). The super admin decides what admins have.
    <?php endif; ?>
    A switched-off feature in the super admin's Control Panel stays off for everyone, whatever is set here.
</p>

<form method="post" action="control_access.php" id="ca-roles">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="roles">
    <div class="ca-wrap">
        <table class="ca-grid">
            <thead>
                <tr>
                    <th class="ca-part" scope="col">Part of the staff side</th>
                    <?php if ($isSuper): ?><th scope="col">Admins</th><?php endif; ?>
                    <th scope="col">Editors</th>
                    <th scope="col">Teachers</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach (StaffAccess::GROUPS as $group => $groupLabel): if (empty($byGroup[$group])) continue; ?>
                <tr class="ca-group"><th colspan="<?= $isSuper ? 4 : 3 ?>" scope="colgroup"><?= e($groupLabel) ?></th></tr>
                <?php foreach ($byGroup[$group] as $key => [$label, $what]):
                    $adminV = StaffAccess::roleValue(ROLE_ADMIN, $key); ?>
                    <tr>
                        <th class="ca-part" scope="row">
                            <div class="ca-name"><?= e($label) ?>
                                <?php if ($featureOff($key)): ?><span class="pill pill-warn" title="Switched off for the whole site in the Control Panel.">Off in Control Panel</span><?php endif; ?>
                            </div>
                            <div class="ca-what"><?= e($what) ?></div>
                        </th>
                        <?php if ($isSuper && !StaffAccess::mayHold(ROLE_ADMIN, $key)): ?>
                            <td><span class="ca-na">Teachers only</span></td>
                        <?php elseif ($isSuper): ?>
                            <td>
                                <label class="ca-switch">
                                    <input type="hidden" name="v[admin][<?= e($key) ?>]" value="0">
                                    <input type="checkbox" name="v[admin][<?= e($key) ?>]" value="1" <?= $adminV ? 'checked' : '' ?> aria-label="<?= e($label . ': admins') ?>">
                                    <span class="ca-track" aria-hidden="true"></span>
                                    <span class="ca-state" aria-hidden="true"><?= $adminV ? 'Open' : 'Locked' ?></span>
                                </label>
                            </td>
                        <?php endif; ?>
                        <?php foreach ($giveRoles as $gRole):
                            // An admin may turn off what is on, and turn on only what they have themselves
                            // (a teacher's own parts belong to no admin).
                            $gV = StaffAccess::roleValue($gRole, $key);
                            $underAdmin = StaffAccess::mayHold(ROLE_ADMIN, $key);
                            $mayGive = $isSuper || !$underAdmin || StaffAccess::allows($key);
                            $locked = !$isSuper && $underAdmin && $adminV !== 1;
                            $disabled = $locked || (!$gV && !$mayGive);
                            $gName = $gRole === ROLE_TEACHER ? 'teachers' : 'editors'; ?>
                        <td>
                            <?php if (!StaffAccess::mayHold($gRole, $key)): ?>
                                <span class="ca-na"><?= $gRole === ROLE_EDITOR && $underAdmin ? 'Admin side only' : '—' ?></span>
                            <?php else: ?>
                                <label class="ca-switch">
                                    <?php if (!$disabled): ?><input type="hidden" name="v[<?= e($gRole) ?>][<?= e($key) ?>]" value="0"><?php endif; ?>
                                    <input type="checkbox" name="v[<?= e($gRole) ?>][<?= e($key) ?>]" value="1" <?= ($gV && !$locked) ? 'checked' : '' ?> <?= $disabled ? 'disabled' : '' ?> aria-label="<?= e($label . ': ' . $gName) ?>">
                                    <span class="ca-track" aria-hidden="true"></span>
                                    <span class="ca-state" aria-hidden="true"><?= ($gV && !$locked) ? 'Open' : 'Locked' ?></span>
                                </label>
                                <?php if ($locked): ?>
                                    <span class="ca-note">Locked for admins by the super admin</span>
                                <?php elseif ($isSuper && $gV && $underAdmin && $adminV !== 1): ?>
                                    <span class="ca-note">Locked: admins do not have it</span>
                                <?php elseif (!$gV && !$mayGive): ?>
                                    <span class="ca-note">You do not have this yourself</span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="ca-bar">
        <button type="submit" class="btn btn-primary">Save</button>
    </div>
</form>

<section class="ca-section" id="person">
    <h2>One person</h2>
    <p class="ca-intro">Give one <?= $isSuper ? 'editor, teacher or admin' : 'editor or teacher' ?> more or less than their role, until a date or for ever. "As their role" follows the table above.</p>

    <form method="get" action="control_access.php" class="ca-pick">
        <label class="visually-hidden" for="ca-person">Staff member</label>
        <select name="person" id="ca-person" class="form-control" onchange="this.form.submit()">
            <option value="">Choose a staff member…</option>
            <?php foreach ($staffList as $s): ?>
                <option value="<?= (int)$s['id'] ?>" <?= $person && (int)$person['id'] === (int)$s['id'] ? 'selected' : '' ?>>
                    <?= e($nameOf($s)) ?> · <?= e(StaffLogin::roleLabel((string)$s['role'])) ?><?= $s['is_active'] ? '' : ' · switched off' ?><?= isset($withOwn[(int)$s['id']]) ? ' · ' . (int)$withOwn[(int)$s['id']] . ' of their own' : '' ?>
                </option>
            <?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="btn">Open</button></noscript>
    </form>

    <?php if ($person):
        $prole = (string)$person['role'];
        $keys = StaffAccess::keysFor($prole); ?>
        <form method="post" action="control_access.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="person">
            <input type="hidden" name="person" value="<?= (int)$person['id'] ?>">
            <div class="ca-wrap">
                <table class="ca-grid">
                    <thead>
                        <tr>
                            <th class="ca-part" scope="col">Part</th>
                            <th scope="col">Their role gives</th>
                            <th scope="col"><?= e($nameOf($person)) ?></th>
                            <th scope="col">Now</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($keys as $key):
                        $roleGives = $prole === ROLE_ADMIN
                            ? StaffAccess::roleValue(ROLE_ADMIN, $key) === 1
                            : (!StaffAccess::mayHold(ROLE_ADMIN, $key) || StaffAccess::roleValue(ROLE_ADMIN, $key) === 1) && StaffAccess::roleValue($prole, $key) === 1;
                        $own = $personOwn[$key][0] ?? null;
                        $now = StaffAccess::allows($key, ['id' => (int)$person['id'], 'role' => $prole]);
                        $label = StaffAccess::PERMS[$key][0]; ?>
                        <tr class="<?= $own !== null ? 'ca-own' : '' ?>">
                            <th class="ca-part" scope="row"><div class="ca-name"><?= e($label) ?></div></th>
                            <td><?= $roleGives ? 'Open' : 'Locked' ?></td>
                            <td>
                                <select name="p[<?= e($key) ?>]" class="form-control" style="width: auto;" aria-label="<?= e($label . ': ' . $nameOf($person)) ?>">
                                    <option value="" <?= $own === null ? 'selected' : '' ?>>As their role</option>
                                    <option value="1" <?= $own === 1 ? 'selected' : '' ?>>Open</option>
                                    <option value="0" <?= $own === 0 ? 'selected' : '' ?>>Locked</option>
                                </select>
                            </td>
                            <td><?= $now ? '<span class="tag tag-ok">Open</span>' : '<span class="tag">Locked</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="ca-ends">
                <label for="ca-ends">Their own values last until</label>
                <input type="date" id="ca-ends" name="ends" class="form-control" min="<?= e(date('Y-m-d')) ?>" value="<?= e($personEnds ? substr($personEnds, 0, 10) : '') ?>">
                <span class="ca-what">Empty: until someone changes them.</span>
            </div>
            <div class="ca-bar">
                <button type="submit" class="btn btn-primary">Save for <?= e($nameOf($person)) ?></button>
            </div>
        </form>
        <?php if ($personOwn): ?>
            <form method="post" action="control_access.php" class="ca-bar" onsubmit="return confirm('Put every part back to what their role gives?');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="clear">
                <input type="hidden" name="person" value="<?= (int)$person['id'] ?>">
                <button type="submit" class="btn">Back to their role for everything</button>
            </form>
        <?php endif; ?>
    <?php endif; ?>
</section>

<?php if ($admissionHere): ?>
<section class="ca-section" id="admission">
    <h2>The admission form on the website</h2>
    <?php admission_public_form($me, 'control_access.php#admission'); ?>
</section>
<?php endif; ?>

<section class="ca-section">
    <h2>Latest changes</h2>
    <?php if (!$recent): ?>
        <p class="ca-intro">Nothing has been changed here yet.</p>
    <?php else: ?>
        <ul class="ca-log">
            <?php foreach ($recent as $r): ?>
                <li>
                    <b><?= e($r['staff_name'] ?: 'Someone') ?></b> · <?= e(StaffAudit::ACTIONS[$r['action']] ?? $r['action']) ?>: <?= e($r['target']) ?>
                    <small>· <?= e(date('j M Y, H:i', strtotime((string)$r['created_at']))) ?></small>
                    <?php if ($lines = StaffAudit::describe($r)): ?>
                        <ul><?php foreach ($lines as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($isSuper): ?><p style="margin-top: var(--space-2);"><a href="<?= e(url('super/staff_activity.php')) ?>">Every change, with filters</a></p><?php endif; ?>
    <?php endif; ?>
</section>

<script>
(function () {
    // The word beside a switch follows it.
    document.querySelectorAll('.ca-switch input[type="checkbox"]').forEach(function (cb) {
        cb.addEventListener('change', function () {
            var s = cb.parentNode.querySelector('.ca-state');
            if (s) s.textContent = cb.checked ? 'Open' : 'Locked';
        });
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
