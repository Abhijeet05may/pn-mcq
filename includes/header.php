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

require_once __DIR__ . '/nav_icons.php';

// The menu, in small groups. A group with no label sits at the top on its
// own. Keys are what pages pass as $navKey; icons are by key
// (includes/nav_icons.php).
//
// An item may carry 'tabs' (1.90.0): pages that belong to it. They are not
// in the menu; they show as tabs above the page, and the item stays marked
// while one is open. 'tab' names the item's own page in that row when the
// item's name is wider than the page ("Admissions" > "Enquiries"). No page
// moved: every address is as it was.
$navGroups = [];
if (Auth::isAdmin()) {
  $navGroups[] = ['key' => 'top', 'label' => '', 'items' => [
    'dashboard' => ['Dashboard', 'admin/dashboard.php', 'tabs' => ['institute' => ['Institute at a glance', 'admin/institute.php']]],
  ]];
}
// An institute teacher's own pages (migration 043); the bank groups below
// show only the parts opened to them under Control access. Their own
// account comes last, after the bank and study material: work first.
$navTeacherMe = null;
if (Auth::role() === ROLE_TEACHER) {
  $navGroups[] = ['key' => 'top', 'label' => '', 'items' => [
    'teacher-home'    => ['Dashboard', 'teacher/index.php'],
    'teacher-classes' => ['My classes', 'teacher/classes.php'],
    'teacher-punch'   => ['Punch in / out', 'teacher/punch.php'],
    'teacher-calendar' => ['Calendar', 'teacher/calendar.php'],
  ]];
  // 'open': starts open until the person closes it (2.10.5: a teacher's daily work was hidden in closed groups).
  $navGroups[] = ['key' => 'teach-students', 'label' => 'My students', 'open' => true, 'items' => [
    'teacher-at-risk' => ['Students at risk', 'teacher/at_risk.php'],
    'teacher-doubts'  => ['Doubts', 'teacher/doubts.php'],
    'teacher-chat'    => ['Messages', 'teacher/chat.php'],
    'teacher-ptm'     => ['Parent meetings', 'teacher/ptm.php'],
    'teacher-notices' => ['Notices', 'teacher/notices.php'],
  ]];
  $navGroups[] = ['key' => 'teach-work', 'label' => 'Teaching', 'open' => true, 'items' => [
    'teacher-homework' => ['Homework', 'teacher/homework.php'],
    'teacher-dpp'     => ['DPP', 'teacher/dpp.php'],
    'teacher-tests'   => ['Class tests', 'teacher/tests.php', 'tabs' => ['teacher-questions' => ['My questions', 'teacher/questions.php']]],
    'teacher-offline' => ['Offline tests', 'teacher/offline_tests.php'],
    'teacher-print-papers' => ['Papers to print', 'teacher/print_papers.php'],
    'teacher-report-cards' => ['Report cards', 'teacher/report_cards.php'],
    'teacher-syllabus' => ['Syllabus progress', 'teacher/syllabus.php'],
    'teacher-materials' => ['Study material', 'teacher/materials.php'],
    'teacher-lectures' => ['Lectures', 'teacher/lectures.php'],
  ]];
  $navTeacherMe = ['key' => 'teach-me', 'label' => 'My account', 'items' => [
    'teacher-hours'   => ['My hours', 'teacher/hours.php'],
    'teacher-myreport' => ['My report', 'teacher/my_report.php'],
    'teacher-feedback' => ['My feedback', 'teacher/my_feedback.php'],
    // One's own salary slips (migration 077), once there is one, as in the user menu.
  ] + (!Auth::teaching() && Payroll::hasSlips((int)(Auth::user()['id'] ?? 0)) ? [
    'teacher-salary' => ['My salary slips', 'teacher/my_salary.php'],
  ] : []) + (Auth::teaching() ? [] : [
    // An admin who teaches (2.7.0) takes no leave through the teacher panel.
    'teacher-leave'   => ['Leave', 'teacher/leave.php'],
  ]) + [
    'teacher-profile' => ['My profile', 'teacher/profile.php'],
  ]];
}
// The AI items leave the menu while their feature is off (Features::NAV).
$navGroups[] = [
  'key' => 'bank', 'label' => 'Question bank',
  'items' => [
    'questions' => ['Questions',   'qbank/questions.php'],
    'chapters'  => ['Chapters',    'qbank/chapters.php', 'tabs' => [
      'chapter-levels' => ['Chapter levels', 'qbank/chapter_levels.php'],
      'topics'    => ['Topics',      'qbank/topics.php'],
      'topic-tagging' => ['Tag topics', 'qbank/topic_tagging.php'],
      // The admin's subjects page, also reached from the bank (1.97.0); it stays a tab of Courses too.
      'bank-subjects' => ['Subjects', 'admin/subjects.php'],
    ]],
    'passages'  => ['Passages',    'qbank/passages.php'],
    'upload'    => ['Bulk upload', 'qbank/bulk_upload.php'],
    'mock-upload' => ['Mock tests from a file', 'qbank/mock_papers.php'],
    'print-papers' => ['Papers to print', 'qbank/print_papers.php'],
    'verify'    => ['Check questions', 'qbank/verify.php', 'tabs' => [
      'duplicates' => ['Duplicates',  'qbank/duplicate_question.php'],
      'reported'  => ['Reported',    'qbank/question_reports.php'],
      'ai-explanations' => ['AI explanations', 'qbank/ai_explanations.php'],
      'trash'     => ['Recycle bin', 'qbank/trash.php'],
    ]],
    'ai-generate' => ['AI generator', 'qbank/ai_generate.php', 'tabs' => [
      'ai-review'    => ['AI review',    'qbank/ai_review.php'],
      'ai-questions' => ['AI questions', 'qbank/ai_questions.php'],
    ]],
    'ai-fix-run' => ['AI checker', 'qbank/ai_fix_run.php', 'tabs' => ['ai-fixed' => ['AI fixes', 'qbank/ai_fixed.php']]],
  ],
];
// Notes are written by the same people as questions; no student data here.
$navGroups[] = [
  'key' => 'notes', 'label' => 'Study material',
  'items' => [
    'notes' => ['Study material', 'qbank/notes.php', 'tabs' => [
      'note-folders' => ['Classes & subjects', 'qbank/note_folders.php'],
      'notes-review' => ['Review uploads', 'qbank/notes_review.php'],
    ]],
  ],
];
if ($navTeacherMe) {
  $navGroups[] = $navTeacherMe;
}

// Absent, not disabled. An editor should not learn from the sidebar
// that a results area exists at all.
if (Auth::isAdmin()) {
  $navGroups[] = ['key' => 'people', 'label' => 'Students', 'items' => [
    'students'  => ['Students',  'admin/students.php', 'tabs' => [
      'users'   => ['Users',     'admin/users.php'],
      'guests'  => ['Guests',    'admin/guests.php'],
      'parents' => ['Parents',   'admin/parents.php'],
      'tutors'  => ['Teacher users', 'admin/tutors.php'],
    ]],
    'at-risk'   => ['Students at risk', 'admin/at_risk.php'],
    'enquiries' => ['Admissions', 'admin/enquiries.php', 'tab' => 'Enquiries', 'tabs' => ['admission' => ['Admission', 'admin/admission.php']]],
    'id-cards'  => ['ID cards',  'admin/id_cards.php'],
  ]];
  $navGroups[] = ['key' => 'talk', 'label' => 'Communication', 'items' => [
    'doubts'    => ['Doubts',    'admin/doubts.php'],
    'chat'      => ['Conversations', 'admin/chat.php'],
    'tickets'   => ['Tickets',   'admin/tickets.php'],
    'messages'  => ['Website messages', 'admin/messages.php'],
    'announcements' => ['Notices', 'admin/announcements.php', 'tabs' => ['bulk' => ['Message to many', 'admin/bulk.php']]],
    'ptm'       => ['Parent meetings', 'admin/ptm.php'],
    'surveys'   => ['Feedback surveys', 'admin/surveys.php'],
    'ai-chats'  => ['AI teacher chats', 'admin/ai_chats.php'],
  ]];
  // The academic spine (migration 042): courses, their subjects, the batches students sit in.
  $navGroups[] = ['key' => 'academic', 'label' => 'Classes', 'items' => [
    'courses'   => ['Courses',   'admin/courses.php', 'tabs' => ['subjects' => ['Subjects', 'admin/subjects.php']]],
    'batches'   => ['Batches',   'admin/batches.php', 'tabs' => ['batch-promote' => ['Move students on', 'admin/batch_promote.php']]],
    'timetable' => ['Timetable', 'admin/timetable.php', 'tabs' => ['calendar' => ['Calendar', 'admin/calendar.php'], 'class-notes' => ['Class notes', 'admin/class_notes.php']]],
    'attendance' => ['Attendance', 'admin/attendance.php', 'tabs' => ['leave' => ['Leave', 'admin/leave.php']]],
    'homework'  => ['Homework',  'admin/homework.php'],
    'lectures'  => ['Recorded lectures', 'admin/lectures.php'],
  ]];
  $navGroups[] = ['key' => 'tests', 'label' => 'Tests & results', 'items' => [
    'patterns'  => ['Exam patterns', 'admin/patterns.php'],
    'attempts'  => ['Attempts',  'admin/attempts.php', 'tabs' => ['challenges' => ['Key challenges', 'admin/challenges.php']]],
    'class-tests' => ['Class tests', 'admin/teacher_tests.php'],
    'group-tests' => ['Group tests', 'admin/group_tests.php'],
    'offline-tests' => ['Offline tests', 'admin/offline_tests.php'],
    'reports'   => ['Reports',   'admin/reports.php', 'tabs' => [
      'batch-sheet' => ['Result sheets', 'admin/batch_sheet.php'],
      'report-cards' => ['Report cards', 'admin/report_cards.php'],
    ]],
  ]];
  $navGroups[] = ['key' => 'money', 'label' => 'Money', 'items' => [
    'fees'      => ['Fees',      'admin/fees.php', 'tabs' => ['fee-structures' => ['Fee structures', 'admin/fee_structures.php']]],
    'payments'  => ['Payments',  'admin/payments.php'],
    'plans'     => ['Plans',     'admin/plans.php'],
    'tutor-products' => ['Teacher products', 'admin/tutor_products.php'],
    'ledger'    => ['Income & expenses', 'admin/ledger.php'],
    'payroll'   => ['Salaries',  'admin/payroll.php'],
  ]];
  $navGroups[] = ['key' => 'web', 'label' => 'Website', 'items' => [
    'posters'   => ['Posters',   'admin/posters.php'],
    'blog'      => ['Blog',      'admin/blog.php'],
    'course-pages' => ['Course pages', 'admin/course_pages.php'],
  ]];
  $navGroups[] = ['key' => 'admin', 'label' => 'Settings', 'items' => [
    'staff'     => ['Staff',     'admin/staff.php', 'tabs' => ['control-access' => ['Control access', 'admin/control_access.php']]],
    'access'    => ['Feature access', 'admin/access.php'],
    'settings'  => ['Settings',  'admin/settings.php'],
  ]];
}

// The same rule one level up: an admin is not shown that these exist.
if (Auth::isSuper()) {
  $navGroups[] = ['key' => 'super', 'label' => 'Super admin', 'items' => [
    'super-home'   => ['Overview',    'super/index.php'],
    'super-control' => ['Control Panel', 'super/control.php', 'tabs' => ['super-access-guide' => ['Access guide', 'super/access_guide.php']]],
    'super-app'    => ['App details', 'super/app.php'],
    'super-setup'  => ['Site profile', 'super/setup.php'],
    'super-branches' => ['Branches', 'super/branches.php'],
    'super-signin' => ['Sign-in & email', 'super/signin.php'],
    'super-integrations' => ['Integrations', 'super/integrations.php'],
  ]];
  $navGroups[] = ['key' => 'super-security', 'label' => 'Security', 'items' => [
    'super-admins' => ['Admins',      'super/admins.php'],
    'super-staff-logins' => ['Staff security', 'super/staff_logins.php'],
    'super-staff-activity' => ['Staff activity', 'super/staff_activity.php'],
    'super-data-views' => ['Who opened records', 'super/data_views.php'],
  ]];
  $navGroups[] = ['key' => 'super-ai', 'label' => 'AI settings', 'items' => [
    'super-ai'     => ['AI helpers',  'super/ai.php'],
    'super-ai-students' => ['AI use by student', 'super/ai_students.php'],
    'super-aibank' => ['AI bank review', 'super/ai_bank_review.php'],
  ]];
  $navGroups[] = ['key' => 'super-system', 'label' => 'System', 'items' => [
    'super-revenue' => ['Revenue',    'super/revenue.php'],
    'super-mail-log' => ['Email log', 'super/mail_log.php'],
    'super-logs'   => ['Error log',   'super/logs.php'],
    'super-backup' => ['Backup',      'super/backup.php'],
  ]];
}

// Features switched off in the Control Panel (lib/Features.php) leave the
// menu for admins and staff; the super admin still sees them, marked.
// A part locked for this account (lib/StaffAccess.php) leaves it too, and
// so does a tab. When an item's own page is locked, its first open tab
// takes its place in the menu.
$navTabsOf = [];   // a menu item's key => its tabs, the item's own page first
$navParentOf = []; // a tab's key => the menu item it belongs to
foreach ($navGroups as $navGi => $navG) {
  $navGroupItems = [];
  foreach ($navG['items'] as $navK => $navItem) {
    $navEntries = [$navK => [$navItem['tab'] ?? $navItem[0], $navItem[1]]] + ($navItem['tabs'] ?? []);
    $navKeep = [];
    foreach ($navEntries as $navEk => $navEntry) {
      if (!StaffAccess::allowsPage($navEntry[1]) || Features::navHidden($navEk)) {
        continue;
      }
      if (Features::navOff($navEk)) {
        $navEntry[0] .= ' (off)';
      }
      $navKeep[$navEk] = $navEntry;
    }
    if (!$navKeep) {
      continue;
    }
    $navFirst = (string)array_key_first($navKeep);
    $navLabel = $navFirst === $navK ? $navItem[0] . (Features::navOff($navK) ? ' (off)' : '') : $navKeep[$navFirst][0];
    $navGroupItems[$navFirst] = [$navLabel, $navKeep[$navFirst][1]];
    if (count($navKeep) > 1) {
      $navTabsOf[$navFirst] = $navKeep;
      foreach (array_keys($navKeep) as $navEk) {
        $navParentOf[$navEk] = $navFirst;
      }
    }
  }
  if ($navGroupItems) {
    $navGroups[$navGi]['items'] = $navGroupItems;
  } else {
    unset($navGroups[$navGi]);
  }
}
// The menu item of the page open now: its own, or the one its tab belongs to.
$navHereKey = $navParentOf[$navKey] ?? $navKey;

// Things waiting, as a count beside the menu item. Cheap counts; a
// database that lacks a table shows none rather than failing the page.
$navBadges = [];
try {
  $navBadges['reported'] = (int)Db::value("SELECT COUNT(*) FROM question_reports WHERE status = 'open'");
  if (Ai::cacheReady() && Features::visible('ai_teacher')) {
    $navBadges['ai-explanations'] = Ai::savedCounts()['flagged'];
  }
  $navBadges['notes-review'] = Notes::pendingCount();
  if (Auth::role() === ROLE_TEACHER) {
    // Only their own students' doubts (lib/Teacher.php).
    $navBadges['teacher-doubts'] = Teacher::doubtCounts((int)(Auth::user()['id'] ?? 0))['open'];
    // Messages not yet read (lib/Chat.php, migration 071).
    $navBadges['teacher-chat'] = Chat::unreadCount(Chat::staffViewer(Auth::user()));
  }
  if (Auth::isAdmin()) {
    $navBadges['doubts'] = (int)Db::value("SELECT COUNT(*) FROM doubts WHERE status = 'open'" . Branch::andStudentIn('student_id'));
    $navBadges['messages'] = ContactMessage::waiting();
    $navBadges['challenges'] = KeyChallenge::waitingCount();
    $navBadges['tickets'] = Ticket::waitingCount();
    $navBadges['chat'] = Chat::unreadCount(Chat::staffViewer(Auth::user())) + count(Chat::officeWaiting(Chat::staffViewer(Auth::user())));
  }
} catch (PDOException $navErr) {
  error_log('menu counts: ' . $navErr->getMessage());
}
// An item with tabs counts what waits on every one of them; a tab keeps its own.
$navOwnBadges = $navBadges;
$navTabBadges = [];
foreach ($navTabsOf as $navK => $navTabs) {
  $navTabBadges[$navK] = 0;
  foreach (array_keys($navTabs) as $navEk) {
    $navTabBadges[$navK] += $navBadges[$navEk] ?? 0;
  }
}
$navBadges = $navTabBadges + $navBadges;

// A teacher's class on now, or next today, in the top bar of every page
// (lib/Timetable.php; assets/js/teacher-today.js keeps it current). A page
// that has read today's classes already passes them as $navTeacherToday.
$navNextClass = [];
if (Auth::role() === ROLE_TEACHER && Features::on('timetable') && StaffAccess::allowsPage('teacher/classes.php')) {
  try {
    if (Timetable::ready()) {
      $navTeacherToday ??= Timetable::forTeacher((int)(Auth::user()['id'] ?? 0), date('Y-m-d'), date('Y-m-d'));
      foreach ($navTeacherToday as $navC) {
        $navEnd = (int)strtotime($navC['date'] . ' ' . $navC['ends_at']);
        if ($navC['status'] === 'scheduled' && $navEnd > time()) {
          $navNextClass[] = ['s' => (int)strtotime($navC['date'] . ' ' . $navC['starts_at']), 'e' => $navEnd,
            't' => Timetable::time($navC['starts_at']), 'u' => Timetable::time($navC['ends_at']), 'b' => (string)$navC['batch_name']];
        }
      }
    }
  } catch (PDOException $navErr) {
    error_log('top bar class: ' . $navErr->getMessage());
  }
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
  <?php // The super admin's pages, and any page that sets $uiShadcn, wear shadcn/ui's look
        // (assets/css/shadcn.css, scoped to .ui on <main>). ?>
  <?php if (($area ?? '') === AREA_SUPER || !empty($uiShadcn)): ?><link rel="stylesheet" href="<?= e(asset_url('assets/css/shadcn.css')) ?>"><?php endif; ?>
  <script>
    window.BASE_URL = <?= json_encode(url()) ?>;
  </script>
  <script src="<?= e(asset_url('assets/js/theme.js')) ?>"></script>
  <script src="<?= e(asset_url('assets/js/notices.js')) ?>" defer></script>
  <?php if (Auth::role() === ROLE_TEACHER): ?><script src="<?= e(asset_url('assets/js/teacher-today.js')) ?>" defer></script><?php endif; ?>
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

      <div class="nav-search">
        <label class="visually-hidden" for="nav-search">Search the menu</label>
        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
        <input type="search" id="nav-search" placeholder="Search menu" autocomplete="off">
      </div>

      <nav class="sidebar-nav" aria-label="Main" id="sidebar-nav">
        <?php foreach ($navGroups as $navGroup):
          $navHere = array_key_exists($navHereKey, $navGroup['items']);
          $navWaiting = array_sum(array_map(static fn($k) => $navBadges[$k] ?? 0, array_keys($navGroup['items']))); ?>
          <div class="nav-group<?= $navGroup['label'] === '' ? ' nav-group-top' : '' ?><?= $navHere ? ' is-here' : '' ?>" data-group="<?= e($navGroup['key']) ?>"<?= !empty($navGroup['open']) ? ' data-open="1"' : '' ?>>
            <?php if ($navGroup['label'] !== ''): ?>
              <button type="button" class="nav-head" aria-expanded="true" aria-controls="nav-<?= e($navGroup['key']) ?>">
                <span class="nav-chev" aria-hidden="true"></span>
                <span class="nav-head-text"><?= e($navGroup['label']) ?></span>
                <?php if ($navWaiting > 0): ?><span class="nav-badge nav-head-badge" title="<?= $navWaiting ?> waiting"><?= $navWaiting ?></span><?php endif; ?>
              </button>
            <?php endif; ?>
            <ul id="nav-<?= e($navGroup['key']) ?>">
              <?php foreach ($navGroup['items'] as $navItemKey => [$navItemLabel, $navItemHref]): ?>
                <li>
                  <a href="<?= e(url($navItemHref)) ?>" <?= $navHereKey === $navItemKey ? ' aria-current="page"' : '' ?>
                    title="<?= e($navItemLabel) ?>" data-search="<?= e(mb_strtolower($navItemLabel . ' ' . implode(' ', array_column($navTabsOf[$navItemKey] ?? [], 0)) . ' ' . $navGroup['label'])) ?>">
                    <span class="nav-icon" aria-hidden="true"><?= nav_icon($navItemKey) ?></span>
                    <span class="nav-text"><?= e($navItemLabel) ?></span>
                    <?php if (($navBadges[$navItemKey] ?? 0) > 0): ?>
                      <span class="nav-badge" title="<?= (int)$navBadges[$navItemKey] ?> waiting"><?= (int)$navBadges[$navItemKey] ?></span>
                    <?php endif; ?>
                  </a>
                </li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endforeach; ?>
        <p class="nav-none" id="nav-none" hidden>Nothing in the menu matches.</p>
      </nav>
      <script>
        // Groups open and close, remembered in this browser; one never
        // touched starts closed, unless it is marked data-open. The group of the page you are on is always
        // open. Typing in the search box shows only matching items, from
        // every group; Enter opens the first.
        (function () {
          var nav = document.getElementById('sidebar-nav');
          var state = {};
          try { state = JSON.parse(localStorage.getItem('pnq_nav') || '{}') || {}; } catch (e) {}
          function set(group, open) {
            group.classList.toggle('is-closed', !open);
            var head = group.querySelector('.nav-head');
            if (head) head.setAttribute('aria-expanded', open ? 'true' : 'false');
          }
          nav.querySelectorAll('.nav-group').forEach(function (g) {
            if (!g.querySelector('.nav-head')) return;
            var was = state[g.getAttribute('data-group')];
            set(g, g.classList.contains('is-here') || was === 'open' || (was === undefined && g.hasAttribute('data-open')));
          });
          nav.addEventListener('click', function (ev) {
            var head = ev.target.closest('.nav-head');
            if (!head) return;
            var g = head.closest('.nav-group');
            var open = g.classList.contains('is-closed');
            set(g, open);
            state[g.getAttribute('data-group')] = open ? 'open' : 'closed';
            try { localStorage.setItem('pnq_nav', JSON.stringify(state)); } catch (e) {}
          });
          var search = document.getElementById('nav-search');
          var none = document.getElementById('nav-none');
          search.addEventListener('input', function () {
            var q = search.value.trim().toLowerCase();
            nav.classList.toggle('is-searching', q !== '');
            var any = false;
            nav.querySelectorAll('.nav-group').forEach(function (g) {
              var shown = 0;
              g.querySelectorAll('li').forEach(function (li) {
                var hit = q === '' || li.querySelector('a').getAttribute('data-search').indexOf(q) !== -1;
                li.hidden = !hit;
                if (hit) shown++;
              });
              g.hidden = q !== '' && shown === 0;
              if (shown) any = true;
            });
            none.hidden = q === '' || any;
          });
          search.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') {
              var first = nav.querySelector('.is-searching li:not([hidden]) a');
              if (first) { ev.preventDefault(); location.href = first.href; }
            } else if (ev.key === 'Escape') {
              search.value = '';
              search.dispatchEvent(new Event('input'));
            }
          });
        })();
      </script>
    </aside>

    <!-- Tapping outside is how most people expect to dismiss a drawer.
       Without it the menu opens and there is no way back. -->
    <div class="drawer-scrim" id="drawer-scrim" hidden></div>

    <div class="main-col">
      <?php
      // Where this page sits in the menu, for the line above its title.
      $navCrumb = '';
      foreach ($navGroups as $navGroup) {
          if ($navGroup['label'] !== '' && array_key_exists($navHereKey, $navGroup['items'])) {
              $navCrumb = $navGroup['label'];
              break;
          }
      }
      $headerUser = Auth::user();
      $headerRole = Auth::teaching() ? 'Admin · Teacher panel' : StaffLogin::roleLabel((string)Auth::role());
      // An admin who teaches (2.7.0): the way between the two panels.
      $panelSwitch = null;
      if (Auth::teaching()) {
          $panelSwitch = ['Admin panel', url('admin/dashboard.php'), 'Back to your admin pages', '<path d="M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>'];
      } elseif (Auth::realRole() === ROLE_ADMIN && Teaching::allowed()) {
          $panelSwitch = ['Teacher panel', url('teacher/index.php'), 'Your batches: classes, attendance, homework and tests', '<path d="M2 9l10-5 10 5-10 5z"/><path d="M6 11v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"/>'];
      }
      $ntAs = Auth::teaching() ? '?as=teacher' : '';
      $headerInitials = '';
      if ($headerUser) {
          foreach (array_slice(preg_split('/\s+/u', trim((string)$headerUser['name'])) ?: [], 0, 2) as $headerWord) {
              $headerInitials .= mb_strtoupper(mb_substr($headerWord, 0, 1));
          }
      }
      $headerIc = static fn(string $d): string =>
          '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $d . '</svg>';
      ?>
      <header class="header">
        <div class="header-left">
          <button type="button" class="hamburger" id="drawer-open"
            aria-label="Open menu" aria-controls="sidebar">
            <?= $headerIc('<path d="M4 6h16M4 12h16M4 18h16"/>') ?>
          </button>
          <div class="header-titles">
            <?php if ($navCrumb !== ''): ?>
              <div class="header-crumb"><span><?= e($navCrumb) ?></span><span class="header-crumb-sep" aria-hidden="true">›</span><span><?= e($pageTitle) ?></span></div>
            <?php endif; ?>
            <h1 class="page-title"><?= e($pageTitle) ?></h1>
          </div>
        </div>

        <div class="header-right">
          <?php
          // The class chip: in the top bar on a computer, as a strip under it on a phone (no room beside the title).
          $navChip = static function (string $navWhere) use ($navNextClass): string {
              if (!$navNextClass) {
                  return '';
              }
              $navFirst = $navNextClass[0];
              $navOn = $navFirst['s'] <= time();
              return '<a class="tt-chip ' . $navWhere . ($navOn ? ' is-now' : '') . '" href="' . e(url('teacher/index.php')) . '#today" data-tt-chip data-tt-now="' . time() . '"'
                  . ' data-tt-list="' . e((string)json_encode($navNextClass)) . '" title="Today\'s classes">'
                  . '<span class="tt-chip-dot" aria-hidden="true"></span>'
                  . '<span class="tt-chip-lead">' . ($navOn ? 'On now' : 'Next class') . '</span>'
                  . '<span class="tt-chip-time">' . e($navOn ? 'till ' . $navFirst['u'] : $navFirst['t']) . '</span>'
                  . '<span class="tt-chip-batch">' . e($navFirst['b']) . '</span></a>';
          };
          echo $navChip('tt-in-bar');
          ?>
          <div class="theme-switch" role="group" aria-label="Theme">
            <?php foreach ([
                'light'  => ['Light', '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>'],
                'dark'   => ['Dark', '<path d="M20 14.5A8 8 0 1 1 9.5 4a6.5 6.5 0 0 0 10.5 10.5z"/>'],
                'system' => ['Same as this device', '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>'],
            ] as $themeKey => [$themeLabel, $themeIcon]): ?>
              <button type="button" data-theme-set="<?= $themeKey ?>" aria-pressed="<?= $themeVal === $themeKey ? 'true' : 'false' ?>" title="<?= e($themeLabel) ?>" aria-label="<?= e($themeLabel) ?>"><?= $headerIc($themeIcon) ?></button>
            <?php endforeach; ?>
          </div>

          <?php if ($headerUser): ?>
            <?php // The bell (lib/Notices.php, assets/js/notices.js). Without script it is a link to the full list. ?>
            <div class="nt-menu" id="nt-menu">
              <a class="nt-btn" id="nt-btn" href="<?= e(url('qbank/notifications.php') . $ntAs) ?>" role="button" aria-expanded="false" aria-controls="nt-pop"
                 aria-label="Notifications" title="Notifications"
                 data-src="<?= e(url('qbank/notices.php') . $ntAs) ?>" data-csrf="<?= e(csrf_token()) ?>">
                <?= $headerIc('<path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 0 1-3.4 0"/>') ?>
                <span class="nt-badge" id="nt-badge" hidden></span>
              </a>
              <div class="nt-pop" id="nt-pop" hidden>
                <div class="nt-head"><b>Notifications</b><a href="<?= e(url('qbank/notifications.php') . $ntAs) ?>">See all</a></div>
                <ul class="nt-list" id="nt-list" aria-live="polite"><li class="nt-empty">Loading…</li></ul>
              </div>
            </div>
          <?php endif; ?>

          <?php if ($panelSwitch): ?>
            <a class="header-link panel-switch<?= Auth::teaching() ? ' is-teaching' : '' ?>" href="<?= e($panelSwitch[1]) ?>" title="<?= e($panelSwitch[2]) ?>">
              <?= $headerIc($panelSwitch[3]) ?><span><?= e($panelSwitch[0]) ?></span>
            </a>
          <?php endif; ?>

          <a class="header-link" href="<?= e(url('')) ?>" target="_blank" rel="noopener" title="Open the student site in a new tab">
            <?= $headerIc('<path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/>') ?>
            <span>Student site</span>
          </a>

          <?php if ($headerUser): ?>
            <div class="user-menu" id="user-menu">
              <button type="button" class="user-btn" id="user-btn" aria-expanded="false" aria-controls="user-pop">
                <span class="user-avatar<?= Auth::isSuper() ? ' is-super' : '' ?>" aria-hidden="true"><?= e($headerInitials ?: '?') ?></span>
                <span class="user-meta">
                  <b><?= e($headerUser['name']) ?></b>
                  <?php // Which panel this is, at a glance: the super admin sees more, and should know it. ?>
                  <small class="<?= Auth::isSuper() ? 'is-super' : '' ?>"><?= e($headerRole) ?></small>
                </span>
                <span class="user-chev" aria-hidden="true"><?= $headerIc('<path d="M6 9l6 6 6-6"/>') ?></span>
              </button>
              <div class="user-pop" id="user-pop" hidden>
                <div class="user-pop-head">
                  <span class="user-avatar lg<?= Auth::isSuper() ? ' is-super' : '' ?>" aria-hidden="true"><?= e($headerInitials ?: '?') ?></span>
                  <div>
                    <b><?= e($headerUser['name']) ?></b>
                    <span class="pill <?= Auth::isSuper() ? 'pill-warn' : '' ?>"><?= e($headerRole) ?></span>
                  </div>
                </div>
                <?php if ($panelSwitch): ?>
                  <a class="user-pop-item" href="<?= e($panelSwitch[1]) ?>"><?= $headerIc($panelSwitch[3]) ?><?= e($panelSwitch[0]) ?></a>
                <?php endif; ?>
                <a class="user-pop-item" href="<?= e(url('')) ?>" target="_blank" rel="noopener">
                  <?= $headerIc('<path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/>') ?>Open the student site
                </a>
                <?php // One's own salary slips (migration 077), once there is one. ?>
                <?php if (!Auth::isSuper() && Payroll::hasSlips((int)$headerUser['id'])): ?>
                  <a class="user-pop-item" href="<?= e(url(Auth::role() === ROLE_TEACHER ? 'teacher/my_salary.php' : 'qbank/my_salary.php')) ?>">
                    <?= $headerIc('<rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/>') ?>My salary slips
                  </a>
                <?php endif; ?>
                <form method="post" action="<?= e(url('logout.php')) ?>" id="signout-form">
                  <?= csrf_field() ?>
                  <button type="submit" class="user-pop-item is-danger" id="signout-btn">
                    <?= $headerIc('<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>') ?>Sign out
                  </button>
                </form>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </header>
      <?= $navChip('tt-strip') ?>

      <?php if ($headerUser): ?>
        <dialog class="confirm-dialog" id="signout-dialog" aria-labelledby="signout-title" aria-describedby="signout-text">
          <div class="confirm-icon" aria-hidden="true"><?= $headerIc('<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>') ?></div>
          <h2 id="signout-title">Sign out of <?= e(brand_name()) ?>?</h2>
          <p id="signout-text">Anything not saved on this page will be lost. You will need your username and password to come back in.</p>
          <div class="confirm-actions">
            <button type="button" class="btn" id="signout-no">Stay signed in</button>
            <button type="button" class="btn btn-danger-fill" id="signout-yes">Sign out</button>
          </div>
        </dialog>
      <?php endif; ?>

      <?php
      // What is new since they last looked, once after signing in (lib/SignInNews.php).
      if ($headerUser):
          require_once __DIR__ . '/signin_news.php';
          signin_news_window(
              SignInNews::take('staff', static fn(): array => Notices::forStaff($headerUser), SignInNews::since(Notices::seenAt((int)$headerUser['id']), 'staff', (int)$headerUser['id'])),
              'staff', url('qbank/notifications.php'), url('qbank/news_seen.php'), app_page()
          );
      endif; ?>

      <main class="content<?= (($area ?? '') === AREA_SUPER || !empty($uiShadcn)) ? ' ui' : '' ?>">
        <?php // The pages that belong to this menu item (1.90.0), as tabs. ?>
        <?php if (isset($navTabsOf[$navHereKey])): ?>
          <nav class="page-tabs" aria-label="Pages of <?= e($navTabsOf[$navHereKey][$navHereKey][0] ?? '') ?>">
            <?php foreach ($navTabsOf[$navHereKey] as $navTabKey => [$navTabLabel, $navTabHref]): ?>
              <a href="<?= e(url($navTabHref)) ?>"<?= $navTabKey === $navKey ? ' aria-current="page"' : '' ?>><?= e($navTabLabel) ?><?php if (($navOwnBadges[$navTabKey] ?? 0) > 0): ?><span class="nav-badge" title="<?= (int)$navOwnBadges[$navTabKey] ?> waiting"><?= (int)$navOwnBadges[$navTabKey] ?></span><?php endif; ?></a>
            <?php endforeach; ?>
          </nav>
        <?php endif; ?>
        <?php if (!empty($pageActions)): ?>
          <div class="page-actions"><?= $pageActions ?></div>
        <?php endif; ?>
        <?php // Names no page uses: a page's own variables live on after this file. ?>
        <?php foreach (flash_take() as $headerFlash): ?>
          <div class="notice notice-<?= e($headerFlash['type']) ?>"><?= e($headerFlash['text']) ?></div>
        <?php endforeach; ?>
        <?php foreach (Features::shownOff() as $headerOffFeature): ?>
          <div class="notice notice-warn"><strong><?= e($headerOffFeature) ?> is switched off</strong> in the <a href="<?= e(url('super/control.php')) ?>">Control Panel</a>. Only you, as super admin, can open this page; students, admins and staff cannot.</div>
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
              <?php
              // A long list shows its first tips and folds the rest, so the box
              // a first visit opens does not push the page's own work out of sight.
              $helpFirst = count($helpTips) > Help::SHOWN + 1 ? array_slice($helpTips, 0, Help::SHOWN) : $helpTips;
              $helpRest  = array_slice($helpTips, count($helpFirst)); ?>
              <ul>
                <?php foreach ($helpFirst as $helpTip): ?>
                  <li><?= e($helpTip) ?></li>
                <?php endforeach; ?>
              </ul>
              <?php if ($helpRest): ?>
                <details class="page-help-more">
                  <summary><?= count($helpRest) ?> more tips</summary>
                  <ul>
                    <?php foreach ($helpRest as $helpTip): ?>
                      <li><?= e($helpTip) ?></li>
                    <?php endforeach; ?>
                  </ul>
                </details>
              <?php endif; ?>
            </div>
          </details>
          <script>
            // Open on the first visit to each page, closed after (2.10.5:
            // ten tips at the top of every page pushed the page's own work
            // out of sight); a press on it opens it any time. Somebody who
            // closed the box before 2.10.5 (old key 'pnq_help') keeps it
            // closed. Set here, straight after the box, so it does not open
            // and then snap shut once the page has loaded.
            (function () {
              var box = document.getElementById('page-help');
              var page = <?= json_encode(app_page()) ?>;
              var closed = false, seen = {};
              try {
                closed = localStorage.getItem('pnq_help') === 'closed';
                seen = JSON.parse(localStorage.getItem('pnq_help_seen') || '{}') || {};
              } catch (e) {}
              box.open = !closed && !seen[page];
              seen[page] = 1;
              try { localStorage.setItem('pnq_help_seen', JSON.stringify(seen)); } catch (e) {}
            })();
          </script>
        <?php endif; ?>