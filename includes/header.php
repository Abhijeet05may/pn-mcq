<?php
/**
 * Shared chrome for the qbank and admin areas.
 *
 * Set these before including:
 *     $pageTitle  — browser title and h1 source
 *     $area       — AREA_QBANK or AREA_ADMIN
 *     $navKey     — which nav item is current
 *
 * Nothing is echoed before this file, so redirects still work from the
 * page logic above it.
 */

declare(strict_types=1);

$pageTitle = $pageTitle ?? 'Staff';
$area      = $area      ?? AREA_QBANK;
$navKey    = $navKey    ?? '';

$navByArea = [
    AREA_QBANK => [
        'questions' => ['Questions',   'qbank/questions.php'],
        'chapters'  => ['Chapters',    'qbank/chapters.php'],
        'upload'    => ['Bulk upload', 'qbank/bulk_upload.php'],
        'passages'  => ['Passages',    'qbank/passages.php'],
        'orphans'   => ['Unassigned',  'qbank/orphans.php'],
    ],
    AREA_ADMIN => [
        'dashboard' => ['Dashboard',   'admin/dashboard.php'],
        'attempts'  => ['Results',     'admin/attempts.php'],
        'reports'   => ['Reports',     'admin/reports.php'],
        'patterns'  => ['Marking',     'admin/patterns.php'],
        'staff'     => ['Staff',       'admin/staff.php'],
    ],
];

$areaLabel = [AREA_QBANK => 'Question bank', AREA_ADMIN => 'Results'];
$themeVal  = $_COOKIE['pnq_theme'] ?? 'system';
?><!doctype html>
<html lang="en"<?= theme_attr() ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($pageTitle) ?> · Physics Navigator</title>
<link rel="stylesheet" href="<?= e(url('assets/css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/admin.css')) ?>">
<script src="<?= e(url('assets/js/theme.js')) ?>"></script>
</head>
<body>

<header class="topbar">
  <span class="brand">
    Physics <span>Navigator</span>
    <em class="area-tag"><?= e($areaLabel[$area]) ?></em>
  </span>

  <nav class="nav">
    <?php foreach ($navByArea[$area] as $key => [$label, $href]): ?>
      <a href="<?= e(url($href)) ?>"<?= $navKey === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
  </nav>

  <div class="topbar-end">
    <?php if (Auth::isAdmin()): ?>
      <?php $other = $area === AREA_QBANK ? AREA_ADMIN : AREA_QBANK; ?>
      <a class="btn btn-sm" href="<?= e(url(
          $other === AREA_ADMIN ? 'admin/dashboard.php' : 'qbank/questions.php'
      )) ?>">Go to <?= e(strtolower($areaLabel[$other])) ?></a>
    <?php endif; ?>
    <?php if ($u = Auth::user()): ?>
      <span><?= e($u['name']) ?></span>
      <select aria-label="Theme" onchange="setTheme(this.value)" style="width:auto; padding:3px 8px; font-size:13px; margin:0 8px">
        <option value="system" <?= $themeVal === 'system' ? 'selected' : '' ?>>System</option>
        <option value="light" <?= $themeVal === 'light' ? 'selected' : '' ?>>Light</option>
        <option value="dark" <?= $themeVal === 'dark' ? 'selected' : '' ?>>Dark</option>
      </select>
      <a class="btn btn-sm" href="<?= e(url('logout.php')) ?>">Sign out</a>
    <?php endif; ?>
  </div>
</header>

<main class="wrap">
<?php foreach (flash_take() as $f): ?>
  <div class="notice notice-<?= e($f['type']) ?>"><?= e($f['text']) ?></div>
<?php endforeach; ?>
