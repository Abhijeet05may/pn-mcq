<?php
/**
 * Access guide (owner's request, 4 Dec 2026): every part of Control access,
 * every Control Panel feature and every Feature access value, explained in
 * Hinglish or English, with how each is set today. Reads only; changes
 * nothing.
 *
 * Names, groups, pages, who may hold a part and today's values come from the
 * code (StaffAccess, Features, Access, Plans); only the explanations are
 * words, in includes/access_guide_content.php. tools/test_access_guide.php
 * fails when a part, feature or value has no words there.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

// The language: asked for in the address, else the last one picked, else Hinglish.
$langs = ['hi' => 'Hinglish', 'en' => 'English'];
$asked = (string)($_GET['lang'] ?? '');
if (isset($langs[$asked])) {
    $_SESSION['access_guide_lang'] = $asked;
}
$lang = $_SESSION['access_guide_lang'] ?? 'hi';
$lang = isset($langs[$lang]) ? $lang : 'hi';

$G = require __DIR__ . '/../includes/access_guide_content.php';
$T = $G['ui'][$lang];

// ---- Control access: today's value for each role ------------------------------------------
$roleCell = static function (string $key): array {
    $admin = StaffAccess::mayHold(ROLE_ADMIN, $key) ? StaffAccess::roleValue(ROLE_ADMIN, $key) === 1 : null;
    $editor = StaffAccess::mayHold(ROLE_EDITOR, $key)
        ? StaffAccess::roleValue(ROLE_EDITOR, $key) === 1 && StaffAccess::roleValue(ROLE_ADMIN, $key) === 1
        : null;
    // A teacher's own parts have no admin above them; their other parts sit under the admins' value.
    $teacher = StaffAccess::mayHold(ROLE_TEACHER, $key)
        ? StaffAccess::roleValue(ROLE_TEACHER, $key) === 1 && (!StaffAccess::mayHold(ROLE_ADMIN, $key) || StaffAccess::roleValue(ROLE_ADMIN, $key) === 1)
        : null;
    return ['admins' => $admin, 'editors' => $editor, 'teachers' => $teacher];
};

$pagesOf = [];
foreach (StaffAccess::PAGES as $page => $key) {
    $pagesOf[$key][] = $page;
}
$partsOf = [];
foreach (StaffAccess::FEATURE as $key => $feature) {
    $partsOf[$feature][] = $key;
}
$valuesOf = [];
foreach (Features::ACCESS as $value => $feature) {
    $valuesOf[$feature][] = $value;
}

$perms = [];
foreach (StaffAccess::PERMS as $key => [$label, $group]) {
    $feature = StaffAccess::FEATURE[$key] ?? null;
    $perms[$group][$key] = [
        'label' => $label,
        'words' => $G['perms'][$key][$lang] ?? ['', ''],
        'now' => $roleCell($key),
        'needs' => StaffAccess::needs($key),
        'feature' => $feature,
        'featureOn' => $feature === null || Features::on($feature),
        'pages' => $pagesOf[$key] ?? [],
    ];
}

$features = [];
foreach (Features::LIST as $key => [$label, $group, , $who]) {
    $features[$group][$key] = ['label' => $label, 'who' => $who, 'on' => Features::on($key), 'words' => $G['features'][$key][$lang] ?? ['', '']];
}

// ---- Feature access: guests, free users, institute students, then each plan -------------
$audiences = [];
foreach (['guest', 'user', 'student'] as $a) {
    $audiences[$a] = $T[$a];
}
foreach (Plans::all() as $p) {
    $audiences['plan:' . (int)$p['id']] = $T['plan'] . ': ' . $p['name'] . ((int)$p['is_active'] === 1 ? '' : ' ' . $T['plan_off']);
}
$showValue = static function (?int $v, string $type) use ($T): string {
    if ($type === 'bool') {
        return $v ? $T['yes'] : $T['no'];
    }
    return $v === null ? $T['no_limit'] : (string)$v;
};

$here = static fn(string $l): string => url('super/access_guide.php') . '?lang=' . $l;
$onOff = static fn(?bool $v): string => $v === null ? '' : ($v ? 'on' : 'off');

$pageTitle = 'Access guide';
$area      = AREA_SUPER;
$navKey    = 'super-access-guide';
require __DIR__ . '/../includes/header.php';
?>
<style>
    .ag-top { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; margin-bottom: 16px; }
    .ag-top .ui-tabs-list { margin: 0; }
    .ag-search { flex: 1 1 280px; max-width: 460px; }
    .ag-toc { display: flex; flex-wrap: wrap; gap: 8px 16px; margin: 0 0 20px; padding: 0; list-style: none; font-size: 14px; }
    .ag-sec { margin-bottom: 28px; scroll-margin-top: 80px; }
    .ag-sec > h2 { margin: 0 0 4px; font-size: 20px; }
    .ag-lead { margin: 0 0 16px; color: var(--text-muted); font-size: 14px; line-height: 1.55; }
    .ag-how { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 16px; }
    .ag-how p { margin: 0 0 8px; font-size: 14px; line-height: 1.6; }
    .ag-groups { display: grid; gap: 16px; }
    .ag-card .ui-card-content { padding: 0; border-top: 1px solid var(--border); }
    .ag-row { padding: 14px 24px; border-top: 1px solid var(--border); scroll-margin-top: 80px; }
    .ag-row:first-child { border-top: 0; }
    .ag-name { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0; font-size: 15px; font-weight: 600; color: var(--text-primary); }
    .ag-key { font-family: var(--font-mono, monospace); font-size: 12px; font-weight: 400; color: var(--text-muted); }
    .ag-text { margin: 6px 0 0; font-size: 14px; line-height: 1.55; color: var(--text-secondary); }
    .ag-text b { color: var(--text-primary); font-weight: 600; }
    .ag-meta { display: flex; flex-wrap: wrap; gap: 6px 14px; margin: 8px 0 0; font-size: 13px; color: var(--text-muted); }
    .ag-now { display: inline-flex; flex-wrap: wrap; gap: 6px; align-items: center; }
    .ag-warn { margin: 6px 0 0; font-size: 13px; color: var(--state-warning); }
    .ag-pages { margin: 8px 0 0; font-size: 13px; }
    .ag-pages summary { cursor: pointer; color: var(--text-muted); }
    .ag-pages code { display: inline-block; margin: 4px 6px 0 0; font-size: 12px; }
    .ag-vals { width: 100%; }
    .ag-vals td, .ag-vals th { vertical-align: top; }
    .ag-filter[hidden], .ag-group[hidden] { display: none !important; }
    .ag-empty { display: none; }
    .ag-filtering .ag-empty.is-shown { display: block; }
    @media (max-width: 600px) { .ag-row { padding: 12px 16px; } }
    @media print { .ag-top, .ag-toc { display: none; } .ag-pages[open] summary { display: none; } }
</style>

<div class="ui-head">
  <div>
    <h1><?= e($T['title']) ?></h1>
    <p><?= e($T['lead']) ?></p>
  </div>
  <div class="ui-head-actions">
    <button type="button" class="btn btn-sm" onclick="window.print()"><?= e($T['print']) ?></button>
  </div>
</div>

<div class="ag-top">
  <div class="ui-tabs-list" role="tablist" aria-label="Language">
    <?php foreach ($langs as $l => $name): ?>
      <a class="ui-tab" role="tab" href="<?= e($here($l)) ?>" aria-selected="<?= $l === $lang ? 'true' : 'false' ?>" lang="<?= $l === 'hi' ? 'hi-Latn' : 'en' ?>"><?= e($name) ?></a>
    <?php endforeach; ?>
  </div>
  <input type="search" class="form-control ag-search" id="ag-search" placeholder="<?= e($T['search']) ?>" aria-label="<?= e($T['search']) ?>" hidden>
</div>

<ul class="ag-toc" aria-label="<?= e($T['toc']) ?>">
  <li><a href="#how"><?= e($T['how']) ?></a></li>
  <li><a href="#perms"><?= e($T['perms']) ?></a></li>
  <li><a href="#features"><?= e($T['features']) ?></a></li>
  <li><a href="#access"><?= e($T['access']) ?></a></li>
</ul>
<p class="ag-empty notice" id="ag-empty"><?= e($T['none_found']) ?></p>

<section class="ag-sec" id="how" lang="<?= $lang === 'hi' ? 'hi-Latn' : 'en' ?>">
  <h2><?= e($T['how']) ?></h2>
  <div class="ag-how">
    <?php foreach ($G['how'][$lang] as [$head, $paras]): ?>
      <div class="ui-card ag-filter" data-q="<?= e(mb_strtolower($head . ' ' . implode(' ', $paras))) ?>">
        <div class="ui-card-header"><h3 class="ui-card-title"><?= e($head) ?></h3></div>
        <div class="ui-card-content"><?php foreach ($paras as $p): ?><p><?= e($p) ?></p><?php endforeach; ?></div>
      </div>
    <?php endforeach; ?>
  </div>
</section>

<section class="ag-sec" id="perms" lang="<?= $lang === 'hi' ? 'hi-Latn' : 'en' ?>">
  <h2><?= e($T['perms']) ?></h2>
  <p class="ag-lead"><?= e($T['perms_lead']) ?> <a href="<?= e(url('admin/control_access.php')) ?>"><?= e($T['edit_perms']) ?></a></p>
  <div class="ag-groups">
    <?php foreach (StaffAccess::GROUPS as $group => $groupLabel):
        if (empty($perms[$group])) continue; ?>
      <section class="ui-card ag-card ag-group">
        <div class="ui-card-header"><h3 class="ui-card-title"><?= e($groupLabel) ?> <span class="ag-key">· <?= count($perms[$group]) ?></span></h3></div>
        <div class="ui-card-content">
          <?php foreach ($perms[$group] as $key => $p):
              [$what, $off] = $p['words'];
              $holds = array_keys(array_filter($p['now'], static fn($v) => $v !== null)); ?>
            <div class="ag-row ag-filter" id="p-<?= e($key) ?>" data-q="<?= e(mb_strtolower($p['label'] . ' ' . $key . ' ' . $what . ' ' . $off . ' ' . implode(' ', $p['pages']))) ?>">
              <p class="ag-name"><?= e($p['label']) ?> <span class="ag-key"><?= e($key) ?></span></p>
              <p class="ag-text"><b><?= e($T['what']) ?>:</b> <?= e($what) ?></p>
              <p class="ag-text"><b><?= e($T['off']) ?>:</b> <?= e($off) ?></p>
              <div class="ag-meta">
                <span><?= e($T['who_holds']) ?>: <?= e(implode(', ', array_map(static fn($r) => $T[$r], $holds))) ?></span>
                <span class="ag-now"><?= e($T['now']) ?>:
                  <?php foreach ($p['now'] as $r => $v): if ($v === null) continue; ?>
                    <span class="ui-badge <?= $v && $p['featureOn'] ? 'ui-badge-success' : 'ui-badge-outline' ?>" data-now="<?= e($r . '-' . $onOff($v)) ?>"><?= e($T[$r]) ?> <?= e($v ? $T['on'] : $T['off_short']) ?></span>
                  <?php endforeach; ?>
                </span>
                <?php if ($p['needs']): ?>
                  <span><?= e($T['needs']) ?>: <a href="#p-<?= e($p['needs']) ?>"><?= e(StaffAccess::PERMS[$p['needs']][0]) ?></a></span>
                <?php endif; ?>
                <?php if ($p['feature']): ?>
                  <span><?= e($T['feature']) ?>: <a href="#f-<?= e($p['feature']) ?>"><?= e(Features::LIST[$p['feature']][0]) ?></a> (<?= e($p['featureOn'] ? $T['on'] : $T['off_short']) ?>)</span>
                <?php endif; ?>
              </div>
              <?php if (!$p['featureOn']): ?><p class="ag-warn"><?= e($T['feat_off']) ?>.</p><?php endif; ?>
              <?php if (in_array($key, StaffAccess::ADMIN_OFF, true)): ?><p class="ag-warn"><?= e($T['admin_off']) ?></p><?php endif; ?>
              <?php if (Branch::on() && in_array($key, StaffAccess::WHOLE_INSTITUTE, true)): ?><p class="ag-text"><?= e($T['whole']) ?></p><?php endif; ?>
              <?php if ($p['pages']): ?>
                <details class="ag-pages"><summary><?= e($T['pages']) ?> (<?= count($p['pages']) ?>)</summary>
                  <?php foreach ($p['pages'] as $pg): ?><code><?= e($pg) ?></code><?php endforeach; ?>
                </details>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endforeach; ?>
  </div>
</section>

<section class="ag-sec" id="features" lang="<?= $lang === 'hi' ? 'hi-Latn' : 'en' ?>">
  <h2><?= e($T['features']) ?></h2>
  <p class="ag-lead"><?= e($T['features_lead']) ?> <a href="<?= e(url('super/control.php')) ?>"><?= e($T['edit_features']) ?></a></p>
  <div class="ag-groups">
    <?php foreach (Features::GROUPS as $group => $groupLabel):
        if (empty($features[$group])) continue; ?>
      <section class="ui-card ag-card ag-group">
        <div class="ui-card-header"><h3 class="ui-card-title"><?= e($groupLabel) ?> <span class="ag-key">· <?= count($features[$group]) ?></span></h3></div>
        <div class="ui-card-content">
          <?php foreach ($features[$group] as $key => $f):
              [$what, $off] = $f['words']; ?>
            <div class="ag-row ag-filter" id="f-<?= e($key) ?>" data-q="<?= e(mb_strtolower($f['label'] . ' ' . $key . ' ' . $what . ' ' . $off . ' ' . $f['who'])) ?>">
              <p class="ag-name"><?= e($f['label']) ?>
                <span class="ui-badge <?= $f['on'] ? 'ui-badge-success' : 'ui-badge-outline' ?>" data-feature="<?= e($key . '-' . ($f['on'] ? 'on' : 'off')) ?>"><?= e($T['now']) ?>: <?= e($f['on'] ? $T['on'] : $T['off_short']) ?></span>
                <span class="ag-key"><?= e($key) ?></span></p>
              <p class="ag-text"><b><?= e($T['what']) ?>:</b> <?= e($what) ?></p>
              <p class="ag-text"><b><?= e($T['off']) ?>:</b> <?= e($off) ?></p>
              <div class="ag-meta">
                <span><?= e($T['who']) ?>: <?= e($f['who']) ?></span>
                <?php if (!empty($partsOf[$key])): ?>
                  <span><?= e($T['parts']) ?>: <?php foreach ($partsOf[$key] as $i => $pk): ?><?= $i ? ', ' : '' ?><a href="#p-<?= e($pk) ?>"><?= e(StaffAccess::PERMS[$pk][0]) ?></a><?php endforeach; ?></span>
                <?php endif; ?>
                <?php if (!empty($valuesOf[$key])): ?>
                  <span><?= e($T['access_vals']) ?>: <?php foreach ($valuesOf[$key] as $i => $ak): ?><?= $i ? ', ' : '' ?><a href="#a-<?= e($ak) ?>"><?= e(Access::FEATURES[$ak][0]) ?></a><?php endforeach; ?></span>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endforeach; ?>
  </div>
</section>

<section class="ag-sec" id="access" lang="<?= $lang === 'hi' ? 'hi-Latn' : 'en' ?>">
  <h2><?= e($T['access']) ?></h2>
  <p class="ag-lead"><?= e($T['access_lead']) ?> <a href="<?= e(url('admin/access.php')) ?>"><?= e($T['edit_access']) ?></a></p>
  <section class="ui-card ag-card ag-group">
    <div class="ui-card-content">
      <?php foreach (Access::FEATURES as $key => [$label, $type]):
          [$what, $tip] = $G['access'][$key][$lang] ?? ['', ''];
          $held = Features::accessOff($key); ?>
        <div class="ag-row ag-filter" id="a-<?= e($key) ?>" data-q="<?= e(mb_strtolower($label . ' ' . $key . ' ' . $what . ' ' . $tip)) ?>">
          <p class="ag-name"><?= e($label) ?> <span class="ag-key"><?= e($key) ?> · <?= e($T[$type]) ?></span></p>
          <p class="ag-text"><b><?= e($T['what']) ?>:</b> <?= e($what) ?></p>
          <p class="ag-text"><b><?= e($T['tip']) ?>:</b> <?= e($tip) ?></p>
          <?php if ($held): ?>
            <p class="ag-warn"><?= e($T['feat_off']) ?>: <a href="#f-<?= e(Features::ACCESS[$key]) ?>"><?= e(Features::LIST[Features::ACCESS[$key]][0]) ?></a>.</p>
          <?php endif; ?>
          <div class="table-wrap" style="margin-top: 8px;">
            <table class="table ag-vals">
              <thead><tr><th><?= e($T['audience']) ?></th><th><?= e($T['now']) ?></th></tr></thead>
              <tbody>
                <?php foreach ($audiences as $aud => $audLabel): ?>
                  <tr><td><?= e($audLabel) ?></td><td data-val="<?= e($aud) ?>"><?= e($showValue(Access::audienceValue($aud, $key), $type)) ?></td></tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
</section>

<script>
// Search: hides the rows and cards that do not mention every word typed. Without script, everything shows.
(function () {
    var box = document.getElementById('ag-search');
    var empty = document.getElementById('ag-empty');
    if (!box) return;
    box.hidden = false;
    var rows = Array.prototype.slice.call(document.querySelectorAll('.ag-filter'));
    var groups = Array.prototype.slice.call(document.querySelectorAll('.ag-group'));
    box.addEventListener('input', function () {
        var words = box.value.toLowerCase().split(/\s+/).filter(Boolean);
        var shown = 0;
        rows.forEach(function (r) {
            var q = r.getAttribute('data-q') || '';
            var ok = words.every(function (w) { return q.indexOf(w) !== -1; });
            r.hidden = !ok;
            if (ok) shown++;
        });
        groups.forEach(function (g) {
            g.hidden = words.length > 0 && !g.querySelector('.ag-filter:not([hidden])');
        });
        document.body.classList.toggle('ag-filtering', words.length > 0);
        empty.classList.toggle('is-shown', words.length > 0 && shown === 0);
    });
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
