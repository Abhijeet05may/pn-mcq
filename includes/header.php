<?php

/**
 * Shared chrome for the qbank and admin areas.
 *
 * Set these before including:
 *     $pageTitle  — browser title and the h1 in the header
 *     $area       — AREA_QBANK or AREA_ADMIN
 *     $navKey     — which sidebar item is current
 *     $pageActions — optional HTML (already escaped by the page) shown at
 *                    the top right of the content, above the help box
 *
 * Nothing is echoed before this file, so redirects still work from the
 * page logic above it.
 */

declare(strict_types=1);

$pageTitle = $pageTitle ?? 'Staff';
$area      = $area      ?? AREA_QBANK;
$navKey    = $navKey    ?? '';

$navGroups = [
  [
    'label' => 'Question bank',
    'items' => [
      'questions' => ['Questions',   'qbank/questions.php'],
      'chapters'  => ['Chapters',    'qbank/chapters.php'],
      'chapter-levels' => ['Chapter levels', 'qbank/chapter_levels.php'],
      'topics'    => ['Topics',      'qbank/topics.php'],
      'upload'    => ['Bulk upload', 'qbank/bulk_upload.php'],
      'passages'  => ['Passages',    'qbank/passages.php'],
      'duplicates'=> ['Duplicates',  'qbank/duplicate_question.php'],
      'reported'  => ['Reported',    'qbank/question_reports.php'],
      'trash'     => ['Recycle bin', 'qbank/trash.php'],
    ],
  ],
];

// Shown only while the super admin has the generator switched on.
if (AiGenerator::enabled()) {
  $navGroups[0]['items']['ai-generate'] = ['AI generator', 'qbank/ai_generate.php'];
  $navGroups[0]['items']['ai-review']   = ['AI review',    'qbank/ai_review.php'];
  $navGroups[0]['items']['ai-questions'] = ['AI questions', 'qbank/ai_questions.php'];
}
if (AiFixer::enabled()) {
  $navGroups[0]['items']['ai-fixed'] = ['AI fixes', 'qbank/ai_fixed.php'];
}

// Absent, not disabled. An editor should not learn from the sidebar
// that a results area exists at all.
if (Auth::isAdmin()) {
  $navGroups[] = [
    'label' => 'Results',
    'items' => [
      'dashboard' => ['Dashboard', 'admin/dashboard.php'],
      'attempts'  => ['Attempts',  'admin/attempts.php'],
      'students'  => ['Students',  'admin/students.php'],
      'guests'    => ['Guests',    'admin/guests.php'],
      'doubts'    => ['Doubts',    'admin/doubts.php'],
      'announcements' => ['Notices', 'admin/announcements.php'],
      'reports'   => ['Reports',   'admin/reports.php'],
      'batch-sheet' => ['Result sheets', 'admin/batch_sheet.php'],
      'patterns'  => ['Marking',   'admin/patterns.php'],
      'plans'     => ['Plans',     'admin/plans.php'],
      'payments'  => ['Payments',  'admin/payments.php'],
      'access'    => ['Feature access', 'admin/access.php'],
      'staff'     => ['Staff',     'admin/staff.php'],
      'settings'  => ['Settings',  'admin/settings.php'],
    ],
  ];
}

// The same rule one level up: an admin is not shown that these exist.
if (Auth::isSuper()) {
  $navGroups[] = [
    'label' => 'Super admin',
    'items' => [
      'super-home'   => ['Overview',    'super/index.php'],
      'super-app'    => ['App details', 'super/app.php'],
      'super-signin' => ['Sign-in & email', 'super/signin.php'],
      'super-admins' => ['Admins',      'super/admins.php'],
      'super-subjects' => ['Subjects',  'super/subjects.php'],
      'super-ai'     => ['AI helpers',  'super/ai.php'],
      'super-aibank' => ['AI bank review', 'super/ai_bank_review.php'],
      'super-aifix'  => ['AI fixer',    'super/ai_fix_run.php'],
      'super-logs'   => ['Error log',   'super/logs.php'],
      'super-backup' => ['Backup',      'super/backup.php'],
    ],
  ];
}

$themeVal    = $_COOKIE[THEME_COOKIE] ?? 'system';
$isCollapsed = ($_COOKIE['pnq_sidebar'] ?? '0') === '1';
?>
<!doctype html>
<html lang="en" <?= theme_attr() ?>>

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title><?= e($pageTitle) ?> · <?= e(brand_name()) ?></title>
  <?= favicon_tag() ?>
  <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
  <link rel="stylesheet" href="<?= e(asset_url('assets/css/admin.css')) ?>">
  <script>
    window.BASE_URL = <?= json_encode(url()) ?>;
  </script>
  <script src="<?= e(url('assets/js/theme.js')) ?>"></script>
</head>

<body class="<?= $isCollapsed ? 'sidebar-collapsed' : '' ?>">

  <div class="shell">
    <aside class="sidebar" id="sidebar">
      <div class="sidebar-head">
        <span class="brand-short" aria-hidden="true"><?= e(brand_short()) ?></span>
        <span class="brand-full">
          <?php if (brand_logo_url()): ?>
            <img src="<?= e(brand_logo_url()) ?>" alt="<?= e(brand_name()) ?>" style="max-height: 32px; max-width: 100%; display: block;">
          <?php else: ?>
            <?= e(brand_name()) ?>
          <?php endif; ?>
        </span>

        <button type="button" class="sidebar-toggle" id="sidebar-toggle"
          aria-label="Collapse sidebar" aria-expanded="<?= $isCollapsed ? 'false' : 'true' ?>">
          <span aria-hidden="true">&lsaquo;</span>
        </button>

        <!-- Only reachable while the drawer is open, which is the only
           time the sidebar covers the page. -->
        <button type="button" class="drawer-close" id="drawer-close"
          aria-label="Close menu"><span aria-hidden="true">&times;</span></button>
      </div>

      <nav class="sidebar-nav" aria-label="Main">
        <?php foreach ($navGroups as $navGroup): ?>
          <div class="nav-group">
            <div class="nav-label"><?= e($navGroup['label']) ?></div>
            <ul>
              <?php foreach ($navGroup['items'] as $navItemKey => [$navItemLabel, $navItemHref]): ?>
                <li>
                  <a href="<?= e(url($navItemHref)) ?>" <?= $navKey === $navItemKey ? ' aria-current="page"' : '' ?>
                    title="<?= e($navItemLabel) ?>">
                    <span class="nav-icon" aria-hidden="true"><?= e(mb_substr($navItemLabel, 0, 1)) ?></span>
                    <span class="nav-text"><?= e($navItemLabel) ?></span>
                  </a>
                </li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endforeach; ?>
      </nav>
    </aside>

    <!-- Tapping outside is how most people expect to dismiss a drawer.
       Without it the menu opens and there is no way back. -->
    <div class="drawer-scrim" id="drawer-scrim" hidden></div>

    <div class="main-col">
      <header class="header">
        <div class="header-left">
          <button type="button" class="hamburger" id="drawer-open"
            aria-label="Open menu" aria-controls="sidebar">
            <span aria-hidden="true">&#9776;</span>
          </button>
          <h1 class="page-title"><?= e($pageTitle) ?></h1>
        </div>

        <div class="header-right">
          <label class="visually-hidden" for="theme-select">Theme</label>
          <select id="theme-select" class="theme-select" onchange="setTheme(this.value)">
            <option value="system" <?= $themeVal === 'system' ? 'selected' : '' ?>>System</option>
            <option value="light" <?= $themeVal === 'light'  ? 'selected' : '' ?>>Light</option>
            <option value="dark" <?= $themeVal === 'dark'   ? 'selected' : '' ?>>Dark</option>
          </select>

          <?php if ($headerUser = Auth::user()): ?>
            <span class="user-name"><?= e($headerUser['name']) ?></span>
            <?php // Which panel this is, at a glance: the super admin sees more, and should know it. ?>
            <span class="pill <?= Auth::isSuper() ? 'pill-warn' : '' ?>"><?= e(match (Auth::role()) { ROLE_SUPER => 'Super admin', ROLE_ADMIN => 'Admin', default => 'Editor' }) ?></span>
            <form method="post" action="<?= e(url('logout.php')) ?>" class="signout-form">
              <?= csrf_field() ?>
              <button type="submit" class="btn-signout" title="Sign out" onclick="return confirm('Sign out?');">
                <span aria-hidden="true">&#9096;</span>
                <span>Sign out</span>
              </button>
            </form>
          <?php endif; ?>
        </div>
      </header>

      <main class="content">
        <?php if (!empty($pageActions)): ?>
          <div class="page-actions"><?= $pageActions ?></div>
        <?php endif; ?>
        <?php // Names no page uses: a page's own variables live on after this file. ?>
        <?php foreach (flash_take() as $headerFlash): ?>
          <div class="notice notice-<?= e($headerFlash['type']) ?>"><?= e($headerFlash['text']) ?></div>
        <?php endforeach; ?>

        <?php
        // "How this page works". The wording for every page is in
        // lib/Help.php; a page with nothing there gets no box.
        $pageHelp = Help::forPage(app_page());
        if ($pageHelp !== null):
            [$helpIntro, $helpTips] = $pageHelp; ?>
          <details class="page-help" id="page-help">
            <summary>
              <span class="page-help-mark" aria-hidden="true">?</span>
              <span>How this page works</span>
              <span class="page-help-toggle" aria-hidden="true"></span>
            </summary>
            <div class="page-help-body">
              <p><?= e($helpIntro) ?></p>
              <ul>
                <?php foreach ($helpTips as $helpTip): ?>
                  <li><?= e($helpTip) ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
          </details>
          <script>
            // Open until somebody closes it, then closed on every page
            // until they open it again. New staff see the tips; people
            // who know the app are not shown them forty times a day.
            // Set here, straight after the box, so it does not open and
            // then snap shut once the page has loaded.
            (function () {
              var box = document.getElementById('page-help');
              var saved = null;
              try { saved = localStorage.getItem('pnq_help'); } catch (e) {}
              box.open = saved !== 'closed';
              box.addEventListener('toggle', function () {
                try { localStorage.setItem('pnq_help', box.open ? 'open' : 'closed'); } catch (e) {}
              });
            })();
          </script>
        <?php endif; ?>