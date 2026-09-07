<?php
declare(strict_types=1);

$pageTitle = $pageTitle ?? 'Staff';
$area      = $area      ?? AREA_QBANK;
$navKey    = $navKey    ?? '';

$navGroups = [
    [
        'label' => 'QUESTION BANK',
        'items' => [
            'questions' => ['Questions',   'qbank/questions.php'],
            'chapters'  => ['Chapters',    'qbank/chapters.php'],
            'upload'    => ['Bulk upload', 'qbank/bulk_upload.php'],
            'passages'  => ['Passages',    'qbank/passages.php'],
        ]
    ]
];

if (Auth::isAdmin()) {
    $navGroups[] = [
        'label' => 'RESULTS',
        'items' => [
            'dashboard' => ['Dashboard',   'admin/dashboard.php'],
            'attempts'  => ['Attempts',    'admin/attempts.php'],
            'reports'   => ['Reports',     'admin/reports.php'],
            'patterns'  => ['Marking',     'admin/patterns.php'],
            'staff'     => ['Staff',       'admin/staff.php'],
        ]
    ];
}

$themeVal  = $_COOKIE[THEME_COOKIE] ?? 'system';
$isCollapsed = ($_COOKIE['sidebar_collapsed'] ?? '0') === '1';
?><!doctype html>
<html lang="en"<?= theme_attr() ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($pageTitle) ?> · Physics Navigator</title>
<link rel="stylesheet" href="<?= e(url('assets/css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/admin.css')) ?>">
<script>window.BASE_URL = <?= json_encode(url()) ?>;</script>
<script src="<?= e(url('assets/js/theme.js')) ?>"></script>
</head>
<body class="<?= $isCollapsed ? 'sidebar-collapsed' : '' ?>">

<div class="shell">
  <aside class="sidebar" id="sidebar">
    <div class="sidebar-head">
      <span class="brand-short">PN</span>
      <span class="brand-full">Physics Navigator</span>
      <button type="button" class="sidebar-toggle" aria-label="Toggle sidebar" onclick="toggleSidebar()">‹</button>
    </div>
    
    <nav class="sidebar-nav">
      <?php foreach ($navGroups as $group): ?>
        <div class="nav-group">
          <div class="nav-label"><?= e($group['label']) ?></div>
          <ul>
          <?php foreach ($group['items'] as $key => [$label, $href]): ?>
            <li>
              <a href="<?= e(url($href)) ?>"<?= $navKey === $key ? ' aria-current="page"' : '' ?> title="<?= e($label) ?>">
                <span class="nav-icon"><?= e(substr($label, 0, 1)) ?></span>
                <span class="nav-text"><?= e($label) ?></span>
              </a>
            </li>
          <?php endforeach; ?>
          </ul>
        </div>
      <?php endforeach; ?>
    </nav>
  </aside>

  <div class="main-col">
    <header class="header">
      <div class="header-left">
        <button type="button" class="hamburger" aria-label="Open menu" onclick="document.body.classList.add('drawer-open')">☰</button>
        <h1 class="page-title"><?= e($pageTitle) ?></h1>
      </div>
      <div class="header-right">
        <select aria-label="Theme" onchange="setTheme(this.value)" class="theme-select">
          <option value="system" <?= $themeVal === 'system' ? 'selected' : '' ?>>System</option>
          <option value="light" <?= $themeVal === 'light' ? 'selected' : '' ?>>Light</option>
          <option value="dark" <?= $themeVal === 'dark' ? 'selected' : '' ?>>Dark</option>
        </select>
        <?php if ($u = Auth::user()): ?>
          <span class="user-name"><?= e($u['name']) ?></span>
          <form method="post" action="<?= e(url('logout.php')) ?>" style="margin:0; padding:0; display:inline;">
              <?= csrf_field() ?>
              <button class="btn-signout" type="submit" title="Sign out" style="background:none; border:none; cursor:pointer; font-size:inherit;">⏻</button>
          </form>
        <?php endif; ?>
      </div>
    </header>

    <main class="content">
      <div class="flash-messages">
        <?php foreach (flash_take() as $f): ?>
          <div class="notice notice-<?= e($f['type']) ?>"><?= e($f['text']) ?></div>
        <?php endforeach; ?>
      </div>
