<?php
/**
 * Control Panel: every feature that can be switched off for the whole
 * site, with its switch (lib/Features.php). Off takes it out of every
 * menu, its pages answer "not available" and its emails stop, for
 * students, admins and staff alike; only the super admin still opens it.
 * Nothing is deleted. Switching off something in use asks first.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $key = (string)($_POST['feature'] ?? '');
    if (!isset(Features::LIST[$key])) {
        flash('Unknown feature.', 'error');
        redirect('super/control.php');
    }
    $on = ($_POST['on'] ?? '') === '1';
    Features::set($key, $on);
    $label = Features::LIST[$key][0];
    flash($on
        ? $label . ' is on. Everyone it is for can use it again.'
        : $label . ' is off. Students, admins and staff no longer see it; nothing is deleted.', $on ? 'success' : 'warn');
    redirect('super/control.php#f-' . $key);
}

$byGroup = [];
$onCount = 0;
foreach (Features::LIST as $key => [$label, $group, $what, $who]) {
    $on = Features::on($key);
    $onCount += $on ? 1 : 0;
    $byGroup[$group][$key] = ['label' => $label, 'what' => $what, 'who' => $who, 'on' => $on];
}
$total = count(Features::LIST);

// What a switch leans on, said beside it so an "on" that does nothing is not a surprise.
$needs = [];
if (!Ai::enabled()) {
    $needs['ai_teacher'] = 'The AI helper itself is off or has no key (AI helpers), so this does nothing yet.';
}
if (!Features::on('plans')) {
    $needs['pricing'] = 'Plans are off, so this page has nothing to show.';
    $needs['coupons'] = 'Plans are off, so codes have nothing to apply to.';
}

$pageTitle = 'Control Panel';
$area      = AREA_SUPER;
$navKey    = 'super-control';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .cp-groups { display: grid; gap: 20px; }
    .cp-row { display: flex; align-items: center; gap: 16px; padding: 16px 24px; border-top: 1px solid var(--border); scroll-margin-top: 80px; }
    .cp-row:first-child { border-top: 0; }
    .cp-row.is-off .cp-name { color: var(--text-secondary); }
    .cp-text { flex: 1; min-width: 0; }
    .cp-name { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin: 0; font-size: 15px; font-weight: 600; color: var(--text-primary); }
    .cp-what { margin: 4px 0 0; font-size: 14px; color: var(--text-muted); line-height: 1.5; }
    .cp-need { margin: 6px 0 0; font-size: 13px; color: var(--state-warning); }
    .cp-form { margin: 0; flex: none; }
    .cp-switch { position: relative; display: inline-flex; align-items: center; width: 44px; height: 24px; padding: 0; border: 0; border-radius: 999px; background: var(--border); cursor: pointer; transition: background .15s; }
    .cp-switch::after { content: ""; position: absolute; left: 3px; width: 18px; height: 18px; border-radius: 50%; background: var(--surface-raised); box-shadow: var(--shadow-sm); transition: transform .15s; }
    .cp-switch[aria-checked="true"] { background: var(--text-primary); }
    .cp-switch[aria-checked="true"]::after { transform: translateX(20px); }
    .cp-switch:focus-visible { outline: 2px solid var(--ui-ring); outline-offset: 2px; }
    .cp-group-card .ui-card-content { padding: 0; }
    .cp-count { font-weight: 500; color: var(--text-muted); font-size: 14px; }
    @media (max-width: 600px) { .cp-row { padding: 14px 16px; } }
</style>

<div class="ui-head">
  <div>
    <h1>Control Panel</h1>
    <p>Switch a feature off and it is gone for students, admins and staff: out of every menu, its pages and emails stop. You alone can still open it, to prepare it. Nothing is deleted; switching it on brings it back.</p>
  </div>
  <div class="ui-head-actions">
    <span class="ui-badge ui-badge-secondary"><?= $onCount ?> of <?= $total ?> on</span>
  </div>
</div>

<div class="cp-groups">
  <?php foreach (Features::GROUPS as $group => $groupLabel):
      if (empty($byGroup[$group])) continue;
      $groupOn = count(array_filter($byGroup[$group], static fn(array $f): bool => $f['on'])); ?>
    <section class="ui-card cp-group-card" id="g-<?= e($group) ?>">
      <div class="ui-card-header" style="padding-bottom: 14px;">
        <div><h2 class="ui-card-title"><?= e($groupLabel) ?> <span class="cp-count">· <?= $groupOn ?> of <?= count($byGroup[$group]) ?> on</span></h2></div>
      </div>
      <div class="ui-card-content" style="border-top: 1px solid var(--border);">
        <?php foreach ($byGroup[$group] as $key => $f):
            $warn = $f['on'] ? Features::inUse($key) : [];
            $confirm = $f['on']
                ? 'Switch off ' . $f['label'] . '?' . ($warn ? "\n\n" . implode("\n", $warn) : '') . "\n\nNothing is deleted; switching it on brings it back."
                : ''; ?>
          <div class="cp-row<?= $f['on'] ? '' : ' is-off' ?>" id="f-<?= e($key) ?>">
            <div class="cp-text">
              <p class="cp-name">
                <?= e($f['label']) ?>
                <span class="ui-badge <?= $f['on'] ? 'ui-badge-success' : 'ui-badge-outline' ?>"><?= $f['on'] ? 'On' : 'Off' ?></span>
                <span class="ui-badge ui-badge-outline"><?= e($f['who']) ?></span>
              </p>
              <p class="cp-what"><?= e($f['what']) ?></p>
              <?php if ($f['on'] && $warn): ?><p class="cp-need"><?= e(implode(' ', $warn)) ?></p><?php endif; ?>
              <?php if (isset($needs[$key]) && $f['on']): ?><p class="cp-need"><?= e($needs[$key]) ?></p><?php endif; ?>
            </div>
            <form method="post" action="control.php" class="cp-form"<?= $confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '' ?>>
              <?= csrf_field() ?>
              <input type="hidden" name="feature" value="<?= e($key) ?>">
              <input type="hidden" name="on" value="<?= $f['on'] ? '0' : '1' ?>">
              <button type="submit" class="cp-switch" role="switch" aria-checked="<?= $f['on'] ? 'true' : 'false' ?>"
                      aria-label="<?= e($f['label']) ?>: <?= $f['on'] ? 'on, press to switch off' : 'off, press to switch on' ?>"></button>
            </form>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endforeach; ?>
</div>

<p class="ui-hint" style="margin-top: 20px;">Always on, so they are not listed here: practice tests, mock papers, results, the question bank, students and accounts, settings and the super admin's pages. Who among the students gets a feature that is on is set on <a href="<?= e(url('admin/access.php')) ?>">Feature access</a>.</p>

<script>
// A switch that asks first (data-confirm) is answered here, since this page does not load popups.js.
document.querySelectorAll('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (e) {
        if (!window.confirm(f.getAttribute('data-confirm'))) e.preventDefault();
    });
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
