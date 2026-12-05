<?php
/**
 * Profile, Devices tab (student/profile.php): the devices this account is
 * signed in on, with their IP, and its last sign-ins. Only the signed-in
 * student's own ($studentId, from the session); never anyone else's.
 */
$pfDevices = Access::devices($studentId);
$pfLimit = Access::deviceLimit($studentId);
$pfLogins = [];
try {
    $pfLogins = Db::all('SELECT method, ip_address, user_agent, created_at FROM student_logins WHERE student_id = ? ORDER BY created_at DESC, id DESC LIMIT 10', [$studentId]);
} catch (PDOException $e) {
}
$pfMethod = ['password' => 'Password', 'code' => 'Email code', 'google' => 'Google'];
?>
    <style>
        .pd-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
        .pd-item { display: grid; grid-template-columns: 40px minmax(0, 1fr) auto; gap: 12px; align-items: center; padding: 12px 14px; border: 1px solid var(--s-line); border-radius: var(--s-radius); }
        .pd-item.is-this { border-color: var(--s-primary); background: var(--s-primary-soft); }
        .pd-ico { display: grid; place-items: center; width: 40px; height: 40px; border-radius: 10px; background: var(--s-sunken); color: var(--s-primary); }
        .pd-ico svg { width: 20px; height: 20px; }
        .pd-name { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; font-weight: 600; color: var(--s-ink); }
        .pd-tag { font-size: 11px; font-weight: 700; padding: 1px 8px; border-radius: 99px; background: var(--s-primary); color: var(--s-on-primary); }
        .pd-meta { display: block; font-size: 13px; color: var(--s-ink-dim); line-height: 1.45; overflow-wrap: anywhere; }
        .pd-count { margin: 0; font-size: 14px; color: var(--s-ink-dim); }
        .pd-count b { color: var(--s-ink); }
        .pd-hist { width: 100%; border-collapse: collapse; font-size: 13px; }
        .pd-hist th, .pd-hist td { text-align: left; padding: 8px 6px; border-bottom: 1px solid var(--s-line-soft); color: var(--s-ink-dim); vertical-align: top; }
        .pd-hist th { color: var(--s-ink); font-weight: 600; }
        .pd-hist td:first-child { color: var(--s-ink); }
        @media (max-width: 560px) { .pd-item { grid-template-columns: 40px minmax(0, 1fr); } .pd-item form { grid-column: 1 / -1; } }
    </style>
    <section class="pf-panel pf-one" id="pf-devices" role="tabpanel" aria-label="Devices">
        <section class="s-card" style="display: flex; flex-direction: column; gap: 12px;">
            <h2 style="margin: 0;">Signed-in devices</h2>
            <p class="pd-count"><b><?= count($pfDevices) ?></b> <?= count($pfDevices) === 1 ? 'device' : 'devices' ?><?= $pfLimit !== null ? ' of the <b>' . $pfLimit . '</b> your account may use at a time' : '' ?>. Signing in on another asks which one to sign out.</p>
            <ul class="pd-list">
                <?php foreach ($pfDevices as $d): $phone = preg_match('/iPhone|Android phone/', $d['label']); ?>
                    <li class="pd-item<?= $d['this'] ? ' is-this' : '' ?>">
                        <span class="pd-ico" aria-hidden="true"><?php if ($phone): ?><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="6" y="2" width="12" height="20" rx="2"/><path d="M11 18h2"/></svg><?php else: ?><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/></svg><?php endif; ?></span>
                        <span>
                            <span class="pd-name"><?= e($d['label']) ?><?php if ($d['this']): ?><span class="pd-tag">This device</span><?php endif; ?></span>
                            <span class="pd-meta">IP <?= e((string)($d['last_ip'] ?: $d['ip_address'] ?: 'not known')) ?><?= $d['ip_address'] && $d['last_ip'] && $d['ip_address'] !== $d['last_ip'] ? ' (signed in from ' . e((string)$d['ip_address']) . ')' : '' ?></span>
                            <span class="pd-meta">Signed in <?= e(fmt_datetime((string)$d['created_at'])) ?><?= isset($pfMethod[(string)$d['method']]) ? ' with ' . e(mb_strtolower($pfMethod[(string)$d['method']])) : '' ?> · last active <?= e(fmt_datetime((string)$d['last_seen_at'])) ?></span>
                        </span>
                        <?php if (!$d['this']): ?>
                            <form method="post" style="margin: 0;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="device_out">
                                <input type="hidden" name="device" value="<?= (int)$d['id'] ?>">
                                <button type="submit" class="s-btn quiet">Sign out</button>
                            </form>
                        <?php else: ?>
                            <?php /* This device: the menu's own Sign out, which also takes it off this list. */ ?>
                            <form method="post" action="<?= e(url('student/logout.php')) ?>" style="margin: 0;">
                                <?= csrf_field() ?>
                                <button type="submit" class="s-btn quiet">Sign out</button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if (count($pfDevices) > 1): ?>
                <form method="post" style="margin: 0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="devices_others">
                    <button type="submit" class="s-btn quiet">Sign out of every other device</button>
                </form>
            <?php endif; ?>
            <p class="s-small" style="margin: 0;">See a device you do not know? Sign it out and change your password; changing it signs out every other device too. A device not used for <?= Access::DEVICE_IDLE_DAYS ?> days is signed out by itself.</p>
        </section>

        <?php if ($pfLogins): ?>
            <section class="s-card" style="display: flex; flex-direction: column; gap: 10px;">
                <h2 style="margin: 0;">Recent sign-ins</h2>
                <div style="overflow-x: auto;">
                    <table class="pd-hist">
                        <thead><tr><th>When</th><th>Device</th><th>IP</th><th>How</th></tr></thead>
                        <tbody>
                            <?php foreach ($pfLogins as $l): ?>
                                <tr>
                                    <td><?= e(fmt_datetime((string)$l['created_at'])) ?></td>
                                    <td><?= e(Access::deviceLabel((string)$l['user_agent'])) ?></td>
                                    <td><?= e((string)$l['ip_address']) ?></td>
                                    <td><?= e($pfMethod[(string)$l['method']] ?? (string)$l['method']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="s-small" style="margin: 0;">Sign-in records are kept for <?= (int)Privacy::LOGIN_RECORD_DAYS ?> days, as the Privacy Policy says.</p>
            </section>
        <?php endif; ?>
    </section>
