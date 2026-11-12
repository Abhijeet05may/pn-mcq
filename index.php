<?php

/**
 * The public homepage: the address a student reaches from Google.
 *
 * Every word comes from includes/home_content.php; this file only reads
 * the live numbers and draws. Signed-in students and staff see the same
 * page with a way back to their own area, never a redirect, so the page
 * Google indexes is the page people land on.
 *
 * Day and night: the page follows the device until the visitor picks
 * one, and the pick is kept in this browser (assets/js/home.js). Only
 * this page has a dark mode; the tests stay light like the real exam.
 *
 * Content is plain text escaped here. The only markup is ours.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';

$brand = brand_name();
$loginMode = Student::loginMode();

// ---- live numbers: only what a student can actually practise ---------
$chapterRows = [];
$mockCount = 0;
try {
    $chapterRows = Db::all(
        "SELECT c.category, c.name, COUNT(q.id) AS n
           FROM chapters c
           JOIN questions q ON q.chapter_id = c.id AND q.is_active = 1
          WHERE c.is_visible = 1
          GROUP BY c.id
          ORDER BY c.category, c.sort_order, c.name"
    );
    $mockCount = (int)Db::value("SELECT COUNT(*) FROM exam_patterns WHERE mode = 'mock' AND is_active = 1");
} catch (Throwable $e) {
    // The page still works without the numbers; the parts that need
    // them hide themselves.
    error_log('homepage counts: ' . $e->getMessage());
}

$byCategory = [];
$questionCount = 0;
foreach ($chapterRows as $r) {
    $byCategory[$r['category']][] = $r;
    $questionCount += (int)$r['n'];
}
$chapterCount = count($chapterRows);

// ---- contact ------------------------------------------------------------
$phone    = trim((string)get_setting('contact_phone'));
$email    = trim((string)get_setting('contact_email'));
$whatsapp = preg_replace('/\D+/', '', (string)get_setting('contact_whatsapp'));
$telHref  = $phone !== '' ? 'tel:' . preg_replace('/[^0-9+]/', '', $phone) : null;
$waHref   = $whatsapp !== ''
    ? 'https://wa.me/' . $whatsapp . '?text=' . rawurlencode('Hello, I have a question about the ' . $brand . ' test portal.')
    : null;
$mailHref = $email !== '' ? 'mailto:' . $email : null;

$build = require __DIR__ . '/includes/home_content.php';
$c = $build([
    'brand'         => $brand,
    'loginMode'     => $loginMode,
    'guestVerify'   => Student::guestMustVerify(),
    'showResult'    => get_setting('show_result_to_student') === '1',
    'showSolutions' => get_setting('show_solutions_after') === '1',
    'ai'            => Ai::enabled(),
    'leaderboard'   => StudentStats::leaderboardOn(),
    'phone'         => $phone,
    'email'         => $email,
    'whatsapp'      => $whatsapp,
]);
$about = $c['about'];
$addr  = array_filter($about['address'] ?? []);
$hasContact = $telHref || $waHref || $mailHref || !empty($addr['street']) || $about['map_url'] !== '';

$fill = static fn(string $s): string => strtr($s, [
    '{brand}'     => $brand,
    '{questions}' => number_format($questionCount),
    '{chapters}'  => (string)$chapterCount,
    '{mocks}'     => (string)$mockCount,
]);
$t = static fn(string $s): string => e($fill($s));

// ---- where the buttons go ---------------------------------------------
$studentSignedIn = Student::id() !== null;
$studentKnown    = $studentSignedIn || !empty($_SESSION['student']);
if ($studentSignedIn) {
    $startUrl = url('student/home.php');
    $startLabel = 'My dashboard';
} elseif ($studentKnown) {
    $startUrl = url('student/select.php');
    $startLabel = 'Choose a test';
} else {
    $startUrl = url($loginMode === Student::LOGIN_REQUIRED ? 'student/login.php' : 'student/info.php');
    $startLabel = $loginMode === Student::LOGIN_REQUIRED ? 'Sign in to start' : 'Start a test';
}
// The guest form sits on this page. Where it is shown, every "Start a
// test" button scrolls to it instead of opening another page.
$guestForm = !$studentKnown && $loginMode !== Student::LOGIN_REQUIRED;
$guestVerify = $guestForm && Student::guestMustVerify();
if ($guestForm) {
    $startUrl = '#start';
}
$guestName = (string)($_SESSION['student']['name'] ?? '');
$practiceUrl = url('student/select.php?mode=practice');
$mockUrl     = url('student/select.php?mode=mock');
$showSignIn  = !$studentSignedIn && $loginMode === Student::LOGIN_OPTIONAL;
$signupOpen  = !$studentSignedIn && Student::signupOpen();
$googleOn    = !$studentKnown && Google::enabled();
require_once __DIR__ . '/includes/google_button.php';
require_once __DIR__ . '/includes/theme.php';
require_once __DIR__ . '/includes/captcha_field.php';
require_once __DIR__ . '/includes/consent_field.php';
$staffHome   = Auth::check() ? url(Auth::homeFor(Auth::role())) : null;

// ---- structured data (schema.org) ---------------------------------------
$home = public_url('');
$logoStored = trim((string)get_setting('brand_logo'));
$logoAbs = $logoStored !== '' ? public_url(ltrim((string)preg_replace('#^(\.\./)+#', '', $logoStored), '/')) : null;

$org = [
    '@type'       => 'EducationalOrganization',
    '@id'         => $home . '#organization',
    'name'        => $brand,
    'url'         => $home,
    'description' => $fill($about['text']),
];
if ($logoAbs) {
    $org['logo'] = $logoAbs;
}
if ($phone !== '') {
    $org['telephone'] = $phone;
}
if ($email !== '') {
    $org['email'] = $email;
}
if ($phone !== '' || $email !== '') {
    $org['contactPoint'] = array_filter([
        '@type'             => 'ContactPoint',
        'contactType'       => 'admissions',
        'telephone'         => $phone !== '' ? $phone : null,
        'email'             => $email !== '' ? $email : null,
        'areaServed'        => 'IN',
        'availableLanguage' => ['English', 'Hindi'],
    ]);
}
if ($about['founded'] !== '') {
    $org['foundingDate'] = $about['founded'];
}
if ($addr) {
    $org['address'] = array_filter([
        '@type'           => 'PostalAddress',
        'streetAddress'   => $addr['street'] ?? null,
        'addressLocality' => $addr['locality'] ?? null,
        'addressRegion'   => $addr['region'] ?? null,
        'postalCode'      => $addr['postcode'] ?? null,
        'addressCountry'  => $addr['country'] ?? null,
    ]);
}
if ($about['map_url'] !== '') {
    $org['hasMap'] = $about['map_url'];
}
if ($about['social']) {
    $org['sameAs'] = array_values($about['social']);
}

$faqLd = [];
foreach ($c['faq'] as [$q, $a]) {
    $faqLd[] = ['@type' => 'Question', 'name' => $fill($q), 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $fill($a)]];
}
$howLd = [];
foreach ($c['steps']['items'] as $i => [$name, $text]) {
    $howLd[] = ['@type' => 'HowToStep', 'position' => $i + 1, 'name' => $fill($name), 'text' => $fill($text)];
}

$graph = [
    '@context' => 'https://schema.org',
    '@graph'   => [
        $org,
        ['@type' => 'WebSite', '@id' => $home . '#website', 'url' => $home, 'name' => $brand,
         'publisher' => ['@id' => $home . '#organization'], 'inLanguage' => 'en-IN'],
        ['@type' => 'WebPage', '@id' => $home . '#webpage', 'url' => $home,
         'name' => $fill($c['meta']['title']), 'description' => $fill($c['meta']['description']),
         'isPartOf' => ['@id' => $home . '#website'], 'about' => ['@id' => $home . '#organization'],
         'dateModified' => $c['updated'], 'inLanguage' => 'en-IN'],
        ['@type' => 'HowTo', '@id' => $home . '#how-it-works', 'name' => 'How to take a test on the ' . $brand . ' portal', 'step' => $howLd],
        ['@type' => 'FAQPage', '@id' => $home . '#faq', 'mainEntity' => $faqLd],
    ],
];

$updatedLabel = date('j F Y', strtotime($c['updated']));

// ---- icons: drawn inline so nothing extra is downloaded ------------------
$icons = [
    'phone'  => '<rect x="7" y="2.5" width="10" height="19" rx="2"/><path d="M11 18.5h2"/>',
    'screen' => '<rect x="2.5" y="4" width="19" height="13" rx="2"/><path d="M8 21h8M12 17v4"/>',
    'wifi'   => '<path d="M2.5 9a14 14 0 0 1 19 0M5.5 12.5a9.5 9.5 0 0 1 13 0M8.8 15.8a4.7 4.7 0 0 1 6.4 0"/><circle cx="12" cy="19" r="1"/>',
    'clock'  => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    'shield' => '<path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z"/><path d="M8.5 12l2.5 2.5 4.5-5"/>',
    'chart'  => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
    'book'   => '<path d="M5 4h11a3 3 0 0 1 3 3v13H8a3 3 0 0 1-3-3z"/><path d="M5 17a3 3 0 0 1 3-3h11"/>',
    'chat'   => '<path d="M4 5h16v11H9l-5 4z"/><path d="M8 9.5h8M8 12.5h5"/>',
    'spark'  => '<path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z"/><path d="M19 16l.7 2.3L22 19l-2.3.7L19 22l-.7-2.3L16 19l2.3-.7z"/>',
    'call'   => '<path d="M5 3h4l2 5-2.5 1.5a11 11 0 0 0 6 6L16 13l5 2v4a2 2 0 0 1-2 2A17 17 0 0 1 3 5a2 2 0 0 1 2-2"/>',
    'whatsapp' => '<path d="M4 20l1.3-4A8.5 8.5 0 1 1 8.4 19z"/><path d="M9 9.2c.3 2.4 2.4 4.6 5 5l1.2-1.2-1.8-1-1 .8c-1-.5-1.6-1.1-2-2l.8-1-1-1.8z"/>',
    'mail'   => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3.5 6l8.5 7 8.5-7"/>',
    'map'    => '<path d="M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/>',
    'sun'    => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
    'moon'   => '<path d="M20 14.5A8 8 0 1 1 9.5 4a6.5 6.5 0 0 0 10.5 10.5z"/>',
    'menu'   => '<path d="M4 7h16M4 12h16M4 17h16"/>',
    'close'  => '<path d="M6 6l12 12M18 6L6 18"/>',
    'check'  => '<path d="M5 12.5l4.5 4.5L19 7.5"/>',
    'up'     => '<path d="M12 19V5M5.5 11.5L12 5l6.5 6.5"/>',
    'arrow'  => '<path d="M5 12h14M13 6l6 6-6 6"/>',
    'search' => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/>',
    'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
];
$icon = static fn(string $name, string $class = 'h-ic'): string =>
    '<svg class="' . $class . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
    . ($icons[$name] ?? '') . '</svg>';

// ---- drawing ------------------------------------------------------------

// A picture of the test screen, drawn in HTML so it costs nothing to
// load. Decorative: the same states are described in words beside it.
ob_start(); ?>
<div class="h-mock" aria-hidden="true">
    <div class="h-mock-bar"><span>Physics · Section A</span><span class="h-mock-time">02:41:16</span></div>
    <div class="h-mock-q">
        <p class="h-mock-qn">Question 7 <span>+4 / −1</span></p>
        <div class="h-mock-line w90"></div>
        <div class="h-mock-line w70"></div>
        <div class="h-mock-opt on"><b>A</b><span class="h-mock-line w50"></span></div>
        <div class="h-mock-opt"><b>B</b><span class="h-mock-line w60"></span></div>
        <div class="h-mock-opt"><b>C</b><span class="h-mock-line w40"></span></div>
        <div class="h-mock-opt"><b>D</b><span class="h-mock-line w55"></span></div>
        <div class="h-mock-btns"><span>Mark for review</span><span class="go">Save &amp; Next</span></div>
    </div>
    <div class="h-mock-pal">
        <?php foreach (['a', 'a', 'n', 'a', 'm', 'a', 'c', 'v', 'v', 'ma', 'v', 'v', 'v', 'v', 'v'] as $i => $s): ?>
            <span class="h-pal p-<?= $s ?>"><?= $i + 1 ?></span>
        <?php endforeach; ?>
    </div>
</div>
<?php
$mockHtml = (string)ob_get_clean();

$renderBlock = null;
$renderBlock = static function (array $b) use (&$renderBlock, $t, $byCategory, $icon, $mockHtml): void {
    switch ($b[0]) {
        case 'mock':
            echo $mockHtml;
            break;
        case 'split':
            echo '<div class="h-split2"><div>';
            foreach ($b[1] as $inner) {
                $renderBlock($inner);
            }
            echo '</div><div>';
            foreach ($b[2] as $inner) {
                $renderBlock($inner);
            }
            echo '</div></div>';
            break;
        case 'p':
            echo '<p>' . $t($b[1]) . '</p>';
            break;
        case 'h3':
            echo '<h3>' . $t($b[1]) . '</h3>';
            break;
        case 'note':
            echo '<p class="h-note">' . $t($b[1]) . '</p>';
            break;
        case 'ul':
        case 'ol':
            echo '<' . $b[0] . '>';
            foreach ($b[1] as $li) {
                echo '<li>' . $t($li) . '</li>';
            }
            echo '</' . $b[0] . '>';
            break;
        case 'checks':
            echo '<ul class="h-checks">';
            foreach ($b[1] as $li) {
                echo '<li>' . $icon('check') . '<span>' . $t($li) . '</span></li>';
            }
            echo '</ul>';
            break;
        case 'table':
            $last = end($b[3]);
            $total = $last && str_starts_with((string)$last[0], 'Total');
            echo '<div class="h-table" role="region" aria-label="' . $t($b[1]) . '" tabindex="0"><table' . ($total ? ' class="has-total"' : '') . '><caption>' . $t($b[1]) . '</caption><thead><tr>';
            foreach ($b[2] as $th) {
                echo '<th scope="col">' . $t($th) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($b[3] as $row) {
                echo '<tr>';
                foreach ($row as $i => $cell) {
                    echo $i === 0 ? '<th scope="row">' . $t($cell) . '</th>' : '<td>' . $t($cell) . '</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table></div>';
            break;
        case 'cards':
            echo '<div class="h-duo">';
            foreach ($b[1] as [$title, $text]) {
                echo '<div class="h-card"><h3>' . $t($title) . '</h3><p>' . $t($text) . '</p></div>';
            }
            echo '</div>';
            break;
        case 'palette':
            $states = [
                ['v', 'Not visited', 'You have not opened the question yet.'],
                ['n', 'Not answered', 'You opened it and left it without an answer.'],
                ['a', 'Answered', 'Your answer is saved.'],
                ['m', 'Marked for review', 'You want to come back to it, with no answer saved.'],
                ['ma', 'Answered and marked', 'An answer is saved and you still want another look.'],
            ];
            echo '<p>The palette uses the same five states as the computer-based exam, so you learn to read it at a glance:</p><ul class="h-legend">';
            foreach ($states as $i => [$cls, $label, $text]) {
                echo '<li><span class="h-pal p-' . $cls . '" aria-hidden="true">' . ($i + 1) . '</span><span><strong>' . e($label) . ':</strong> ' . e($text) . '</span></li>';
            }
            echo '</ul>';
            break;
        case 'links':
            echo '<p class="h-links"><span>Official websites:</span> ';
            $out = [];
            foreach ($b[1] as [$label, $href]) {
                $out[] = '<a href="' . e($href) . '" rel="noopener" target="_blank">' . $t($label) . '<span class="h-sr"> (opens in a new tab)</span></a>';
            }
            echo implode('<span aria-hidden="true"> · </span>', $out) . '</p>';
            break;
        case 'chapters':
            if (!$byCategory) {
                echo '<p>Chapters are being added. Check back soon.</p>';
                break;
            }
            echo '<div class="h-search"><label for="chapter-search" class="h-sr">Find a chapter</label>' . $icon('search')
                . '<input type="search" id="chapter-search" placeholder="Find a chapter, for example Optics" autocomplete="off"></div>'
                . '<p class="h-search-empty" id="chapter-none" hidden>No chapter matches that. Try a shorter word.</p>';
            foreach ($byCategory as $cat => $rows) {
                $sum = array_sum(array_map(static fn($r) => (int)$r['n'], $rows));
                echo '<div class="h-chgroup"><h3>' . e($cat) . ' <span class="h-count">' . count($rows) . ' chapters · '
                    . e(number_format($sum)) . ' questions</span></h3><ul class="h-chapters">';
                foreach ($rows as $r) {
                    echo '<li><span>' . e($r['name']) . '</span><span class="h-n">' . e(number_format((int)$r['n'])) . '</span></li>';
                }
                echo '</ul></div>';
            }
            break;
    }
};

$nav = [
    ['exams', 'Exams'],
    ['how-it-works', 'How it works'],
    ['chapters', 'Chapters'],
    ['guide', 'Study guide'],
    ['faq', 'FAQ'],
];
if ($hasContact) {
    $nav[] = ['contact', 'Contact'];
}

// Alternate band colours down the page without counting by hand.
$band = 0;
$bandClass = static function () use (&$band): string {
    return ($band++ % 2) ? ' alt' : '';
};
?>
<!DOCTYPE html>
<html lang="en-IN" class="no-js">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= $t($c['meta']['title']) ?></title>
    <meta name="description" content="<?= $t($c['meta']['description']) ?>">
    <meta name="robots" content="index, follow, max-snippet:-1, max-image-preview:large">
    <link rel="canonical" href="<?= e($home) ?>">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="<?= e($brand) ?>">
    <meta property="og:title" content="<?= $t($c['meta']['title']) ?>">
    <meta property="og:description" content="<?= $t($c['meta']['description']) ?>">
    <meta property="og:url" content="<?= e($home) ?>">
    <meta property="og:locale" content="en_IN">
    <?php if ($logoAbs): ?>
        <meta property="og:image" content="<?= e($logoAbs) ?>">
    <?php endif; ?>
    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="<?= $t($c['meta']['title']) ?>">
    <meta name="twitter:description" content="<?= $t($c['meta']['description']) ?>">
    <?php /* Before the stylesheet, so a visitor who chose night never
             sees a flash of day. */ ?>
    <?= theme_head() ?>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/home.css')) ?>">
    <script defer src="<?= e(asset_url('assets/js/home.js')) ?>"></script>
    <script defer src="<?= e(asset_url('assets/js/inputs.js')) ?>"></script>
    <script type="application/ld+json"><?= json_encode($graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
</head>
<body class="h-page" id="top">
<a class="h-skip" href="#main">Skip to the content</a>

<header class="h-top">
    <div class="h-wrap h-top-in">
        <a class="h-brand" href="<?= e(url('')) ?>">
            <?php if (brand_logo_url()): ?>
                <img src="<?= e(brand_logo_url()) ?>" alt="" height="32">
            <?php else: ?>
                <span class="h-brand-mark" aria-hidden="true"><?= e(brand_short()) ?></span>
            <?php endif; ?>
            <span class="h-brand-name"><?= e($brand) ?></span>
        </a>

        <nav class="h-nav" aria-label="On this page">
            <?php foreach ($nav as [$id, $label]): ?>
                <a href="#<?= e($id) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>

        <div class="h-top-actions">
            <button type="button" class="h-iconbtn" id="theme-toggle" aria-label="Switch to night mode" title="Day or night">
                <?= $icon('moon', 'h-ic h-ic-moon') ?><?= $icon('sun', 'h-ic h-ic-sun') ?>
            </button>
            <?php if ($staffHome): ?>
                <a class="h-btn ghost sm h-hide-sm" href="<?= e($staffHome) ?>">Staff area</a>
            <?php endif; ?>
            <a class="h-btn sm h-hide-xs" href="<?= e($startUrl) ?>"><?= e($startLabel) ?></a>
            <button type="button" class="h-iconbtn h-menu-btn" id="menu-toggle" aria-expanded="false" aria-controls="menu-panel" aria-label="Open the menu">
                <?= $icon('menu', 'h-ic h-ic-open') ?><?= $icon('close', 'h-ic h-ic-close') ?>
            </button>
        </div>
    </div>

    <div class="h-menu" id="menu-panel" hidden>
        <nav class="h-wrap" aria-label="Menu">
            <?php foreach ($nav as [$id, $label]): ?>
                <a href="#<?= e($id) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
            <div class="h-menu-actions">
                <a class="h-btn" href="<?= e($startUrl) ?>"><?= e($startLabel) ?></a>
                <?php if ($showSignIn): ?>
                    <a class="h-btn ghost" href="<?= e(url('student/login.php')) ?>">Student sign-in</a>
                <?php endif; ?>
                <?php if ($staffHome): ?>
                    <a class="h-btn ghost" href="<?= e($staffHome) ?>">Staff area</a>
                <?php endif; ?>
            </div>
        </nav>
    </div>
</header>

<main id="main">
    <!-- ================= hero ================= -->
    <section class="h-hero" aria-labelledby="hero-title">
        <div class="h-wrap h-hero-in">
            <div class="h-hero-text">
                <p class="h-kicker"><?= $t($c['hero']['kicker']) ?></p>
                <h1 id="hero-title"><?= $t($c['hero']['title']) ?></h1>
                <p class="h-hero-lead"><?= $t($c['hero']['text']) ?></p>

                <div class="h-actions" id="hero-actions">
                    <a class="h-btn lg<?= $guestForm ? ' h-phone-only' : '' ?>" href="<?= e($startUrl) ?>"><?= e($startLabel) ?><?= $icon('arrow') ?></a>
                    <a class="h-btn outline lg" href="<?= e($practiceUrl) ?>">Practise a chapter</a>
                </div>
                <p class="h-hero-more">
                    <a href="<?= e($mockUrl) ?>">See the mock papers</a>
                    <?php if ($showSignIn): ?>
                        <span aria-hidden="true">·</span> <a href="<?= e(url('student/login.php')) ?>"><?= $signupOpen || Google::enabled() ? 'Sign in to your account' : 'Sign in with your roll number' ?></a>
                    <?php endif; ?>
                </p>

                <ul class="h-points">
                    <?php foreach ($c['hero']['points'] as $pt): ?>
                        <li><?= $icon('check') ?><?= $t($pt) ?></li>
                    <?php endforeach; ?>
                </ul>

                <div class="h-exam-chips">
                    <span>Prepare for</span>
                    <?php foreach ($c['exams']['items'] as $ex): ?>
                        <a href="#exam-<?= e($ex['id']) ?>"><?= e($ex['name']) ?></a>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php /* The way in, in the hero itself: the same fields as the
                     student welcome page, posted to it, so its checks and
                     where it leads (choosing a test) stay in one place. */ ?>
            <div class="h-start" id="start">
                <?php if ($guestForm): ?>
                    <h2 class="h-start-title">Start your test</h2>
                    <p class="h-start-sub"><?= $guestVerify ? 'No account or password needed. We email you a code to confirm it is you.' : 'No account or password needed. Type your name and go.' ?></p>
                    <?php if ($googleOn): ?>
                        <?= google_button('h-btn outline lg h-block') ?>
                        <p class="h-or">or type your details</p>
                    <?php endif; ?>
                    <form method="post" action="<?= e(url('student/info.php')) ?>" class="h-form">
                        <?= csrf_field() ?>
                        <div class="h-field">
                            <label for="g-name">Full name</label>
                            <input type="text" id="g-name" name="name" required maxlength="<?= Validate::NAME_MAX ?>" autocomplete="name" autocapitalize="words" data-rule="name">
                        </div>
                        <div class="h-field">
                            <label for="g-phone">Phone number <span>(optional)</span></label>
                            <input type="tel" id="g-phone" name="phone" maxlength="10" autocomplete="tel-national" inputmode="numeric" pattern="[6-9][0-9]{9}" data-rule="phone" aria-describedby="g-phone-hint">
                            <p class="h-field-hint" id="g-phone-hint">Some tests can be taken only a set number of times and need your ten-digit number to count them.</p>
                        </div>
                        <div class="h-field">
                            <label for="g-email">Email<?= $guestVerify ? '' : ' <span>(optional)</span>' ?></label>
                            <input type="email" id="g-email" name="email" maxlength="160" autocomplete="email" autocapitalize="none" spellcheck="false" data-rule="email"<?= $guestVerify ? ' required' : '' ?>>
                        </div>
                        <?= consent_field('home') ?>
                        <?= captcha_field('guest', 'home') ?>
                        <button type="submit" class="h-btn lg h-block">Proceed<?= $icon('arrow') ?></button>
                    </form>
                    <?php if ($showSignIn): ?>
                        <p class="h-start-alt">Have an account? <a href="<?= e(url('student/login.php')) ?>">Sign in</a> to keep all your results in one place.<?php if ($signupOpen): ?>
                            New? <a href="<?= e(url('student/signup.php')) ?>">Create an account</a>.<?php endif; ?></p>
                    <?php endif; ?>
                <?php elseif ($studentKnown): ?>
                    <h2 class="h-start-title">Welcome back<?= $guestName !== '' ? ', ' . e($guestName) : '' ?></h2>
                    <p class="h-start-sub">Pick up where you left off.</p>
                    <div class="h-start-actions">
                        <a class="h-btn lg h-block" href="<?= e($studentSignedIn ? url('student/home.php') : url('student/select.php')) ?>"><?= $studentSignedIn ? 'Open my dashboard' : 'Choose a test' ?><?= $icon('arrow') ?></a>
                        <a class="h-btn outline h-block" href="<?= e($practiceUrl) ?>">Chapter practice</a>
                        <a class="h-btn outline h-block" href="<?= e($mockUrl) ?>">Mock papers</a>
                    </div>
                    <?php if (!$studentSignedIn): ?>
                        <p class="h-start-alt">Not <?= e($guestName) ?>? <a href="<?= e(url('student/info.php')) ?>">Change details</a></p>
                    <?php endif; ?>
                <?php else: ?>
                    <h2 class="h-start-title">Start your test</h2>
                    <p class="h-start-sub"><?= $signupOpen ? 'Sign in to your account, or create one with your email in a minute.' : 'Sign in with the roll number and password given to you by the institute.' ?></p>
                    <div class="h-start-actions">
                        <a class="h-btn lg h-block" href="<?= e(url('student/login.php')) ?>">Sign in to start<?= $icon('arrow') ?></a>
                        <?php if ($googleOn): ?>
                            <?= google_button('h-btn outline h-block') ?>
                        <?php endif; ?>
                        <?php if ($signupOpen): ?>
                            <a class="h-btn outline h-block" href="<?= e(url('student/signup.php')) ?>">Create an account</a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($questionCount > 0): ?>
            <div class="h-wrap">
                <dl class="h-stats">
                    <div><dt>Physics questions</dt><dd><?= e(number_format($questionCount)) ?></dd></div>
                    <div><dt>Chapters to practise</dt><dd><?= $chapterCount ?></dd></div>
                    <?php if ($mockCount > 0): ?>
                        <div><dt>Mock papers</dt><dd><?= $mockCount ?></dd></div>
                    <?php endif; ?>
                    <div><dt>Exam patterns</dt><dd>4</dd></div>
                </dl>
            </div>
        <?php endif; ?>
    </section>

    <!-- ================= in short ================= -->
    <section class="h-sec h-sec-tight" aria-labelledby="summary-title">
        <div class="h-wrap">
            <div class="h-summary">
                <h2 id="summary-title"><?= $t($c['summary']['title']) ?></h2>
                <p><?= $t($c['summary']['text']) ?></p>
                <p class="h-meta"><?= $icon('calendar') ?>Last updated <time datetime="<?= e($c['updated']) ?>"><?= e($updatedLabel) ?></time></p>
            </div>
        </div>
    </section>

    <!-- ================= how it works ================= -->
    <section id="how-it-works" class="h-sec<?= $bandClass() ?>" aria-labelledby="how-title">
        <div class="h-wrap">
            <div class="h-head">
                <h2 id="how-title"><?= $t($c['steps']['title']) ?></h2>
                <p class="h-lead"><?= $t($c['steps']['lead']) ?></p>
            </div>
            <ol class="h-steps">
                <?php foreach ($c['steps']['items'] as $i => [$title, $text]): ?>
                    <li>
                        <span class="h-step-n" aria-hidden="true"><?= $i + 1 ?></span>
                        <h3><?= $t($title) ?></h3>
                        <p><?= $t($text) ?></p>
                    </li>
                <?php endforeach; ?>
            </ol>
            <p class="h-center h-dim"><?= $t($c['steps']['note']) ?></p>
        </div>
    </section>

    <!-- ================= why ================= -->
    <section id="features" class="h-sec<?= $bandClass() ?>" aria-labelledby="features-title">
        <div class="h-wrap">
            <div class="h-head">
                <h2 id="features-title"><?= $t($c['features']['title']) ?></h2>
                <p class="h-lead"><?= $t($c['features']['lead']) ?></p>
            </div>
            <ul class="h-features">
                <?php foreach ($c['features']['items'] as [$ic, $title, $text]): ?>
                    <li>
                        <span class="h-feat-ic"><?= $icon($ic) ?></span>
                        <h3><?= $t($title) ?></h3>
                        <p><?= $t($text) ?></p>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <!-- ================= exams ================= -->
    <section id="exams" class="h-sec<?= $bandClass() ?>" aria-labelledby="exams-title">
        <div class="h-wrap">
            <div class="h-head">
                <h2 id="exams-title"><?= $t($c['exams']['title']) ?></h2>
                <p class="h-lead"><?= $t($c['exams']['lead']) ?></p>
            </div>
            <div class="h-exams">
                <?php foreach ($c['exams']['items'] as $ex): ?>
                    <article class="h-exam" id="exam-<?= e($ex['id']) ?>">
                        <h3><?= e($ex['name']) ?></h3>
                        <p class="h-exam-tag"><?= $t($ex['tag']) ?></p>
                        <dl class="h-chips">
                            <?php foreach ($ex['chips'] as [$value, $label]): ?>
                                <div><dt><?= $t($label) ?></dt><dd><?= $t($value) ?></dd></div>
                            <?php endforeach; ?>
                        </dl>
                        <p><?= $t($ex['summary']) ?></p>
                        <details class="h-more">
                            <summary>Full pattern and marking</summary>
                            <div class="h-more-body">
                                <?php foreach ($ex['blocks'] as $b) $renderBlock($b); ?>
                            </div>
                        </details>
                    </article>
                <?php endforeach; ?>
            </div>
            <div class="h-prose h-after-grid">
                <?php foreach ($c['exams']['intro'] as $b) $renderBlock($b); ?>
                <?php foreach ($c['exams']['after'] as $b) $renderBlock($b); ?>
            </div>
        </div>
    </section>

    <!-- ================= test screen, results, chapters ================= -->
    <?php foreach ($c['sections'] as $id => $s): ?>
        <section id="<?= e($id) ?>" class="h-sec<?= $bandClass() ?>" aria-labelledby="<?= e($id) ?>-title">
            <div class="h-wrap">
                <div class="h-head">
                    <h2 id="<?= e($id) ?>-title"><?= $t($s['title']) ?></h2>
                    <p class="h-lead"><?= $t($s['lead']) ?></p>
                </div>
                <div class="h-prose">
                    <?php foreach ($s['blocks'] as $b) $renderBlock($b); ?>
                </div>
            </div>
        </section>
    <?php endforeach; ?>

    <!-- ================= study guide ================= -->
    <section id="guide" class="h-sec<?= $bandClass() ?>" aria-labelledby="guide-title">
        <div class="h-wrap">
            <div class="h-head">
                <h2 id="guide-title"><?= $t($c['guide']['title']) ?></h2>
                <p class="h-lead"><?= $t($c['guide']['lead']) ?></p>
            </div>
            <div class="h-accordion h-prose">
                <?php foreach ($c['guide']['items'] as $i => [$title, $blocks]): ?>
                    <details class="h-acc"<?= $i === 0 ? ' open' : '' ?>>
                        <summary><span class="h-acc-n"><?= $i + 1 ?></span><h3><?= $t($title) ?></h3></summary>
                        <div class="h-acc-body">
                            <?php foreach ($blocks as $b) $renderBlock($b); ?>
                        </div>
                    </details>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- ================= parents ================= -->
    <section id="parents" class="h-sec<?= $bandClass() ?>" aria-labelledby="parents-title">
        <div class="h-wrap h-split">
            <div>
                <h2 id="parents-title">For parents</h2>
                <p class="h-lead"><?= $t($c['parents']['lead']) ?></p>
                <p><?= $t($c['parents']['text']) ?></p>
                <p><?= $t($c['parents']['close']) ?></p>
            </div>
            <div class="h-card">
                <h3>What parents often ask about</h3>
                <ul class="h-checks">
                    <?php foreach ($c['parents']['points'] as $pt): ?>
                        <li><?= $icon('check') ?><span><?= $t($pt) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </section>

    <!-- ================= FAQ ================= -->
    <section id="faq" class="h-sec<?= $bandClass() ?>" aria-labelledby="faq-title">
        <div class="h-wrap">
            <div class="h-head">
                <h2 id="faq-title">Frequently asked questions</h2>
                <p class="h-lead">Short answers to what students and parents ask most. Tap a question to open it.</p>
            </div>
            <div class="h-accordion h-prose">
                <?php foreach ($c['faq'] as [$q, $a]): ?>
                    <details class="h-acc">
                        <summary><h3><?= $t($q) ?></h3></summary>
                        <div class="h-acc-body"><p><?= $t($a) ?></p></div>
                    </details>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- ================= about and contact ================= -->
    <section id="<?= $hasContact ? 'contact' : 'about' ?>" class="h-sec<?= $bandClass() ?>" aria-labelledby="about-title">
        <div class="h-wrap">
            <div class="h-head">
                <h2 id="about-title"><?= $hasContact ? 'Talk to us' : $t($about['title']) ?></h2>
                <p class="h-lead"><?= $t($about['text']) ?></p>
            </div>

            <?php if ($hasContact): ?>
                <ul class="h-contact">
                    <?php if ($telHref): ?>
                        <li><a href="<?= e($telHref) ?>"><span class="h-feat-ic"><?= $icon('call') ?></span><span><strong>Call</strong><?= e($phone) ?></span></a></li>
                    <?php endif; ?>
                    <?php if ($waHref): ?>
                        <li><a href="<?= e($waHref) ?>" rel="noopener" target="_blank" class="wa"><span class="h-feat-ic"><?= $icon('whatsapp') ?></span><span><strong>WhatsApp</strong>Send us a message<span class="h-sr"> (opens WhatsApp)</span></span></a></li>
                    <?php endif; ?>
                    <?php if ($mailHref): ?>
                        <li><a href="<?= e($mailHref) ?>"><span class="h-feat-ic"><?= $icon('mail') ?></span><span><strong>Email</strong><?= e($email) ?></span></a></li>
                    <?php endif; ?>
                    <?php if (!empty($addr['street']) || $about['map_url'] !== ''): ?>
                        <li>
                            <?php $place = implode(', ', array_filter([$addr['street'] ?? '', $addr['locality'] ?? '', $addr['postcode'] ?? ''])); ?>
                            <?php if ($about['map_url'] !== ''): ?>
                                <a href="<?= e($about['map_url']) ?>" rel="noopener" target="_blank"><span class="h-feat-ic"><?= $icon('map') ?></span><span><strong>Visit</strong><?= e($place !== '' ? $place : 'Open the map') ?></span></a>
                            <?php else: ?>
                                <div><span class="h-feat-ic"><?= $icon('map') ?></span><span><strong>Visit</strong><?= e($place) ?></span></div>
                            <?php endif; ?>
                        </li>
                    <?php endif; ?>
                </ul>
                <?php if ($about['hours'] !== ''): ?>
                    <p class="h-center h-dim"><?= $icon('clock') ?> <?= e($about['hours']) ?></p>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($about['founded'] !== '' || $about['teachers'] || $about['courses'] || $about['social']): ?>
                <div class="h-prose h-about-more">
                    <?php if ($about['founded'] !== ''): ?>
                        <p>Teaching since <?= e($about['founded']) ?>.</p>
                    <?php endif; ?>
                    <?php if ($about['teachers']): ?>
                        <h3>Teachers</h3>
                        <ul>
                            <?php foreach ($about['teachers'] as $tch): ?>
                                <li><strong><?= e($tch['name'] ?? '') ?></strong><?= !empty($tch['about']) ? ' — ' . e($tch['about']) : '' ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($about['courses']): ?>
                        <h3>Courses</h3>
                        <ul>
                            <?php foreach ($about['courses'] as $course): ?>
                                <li><?= e($course) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if ($about['social']): ?>
                        <p class="h-links">
                            <?php foreach ($about['social'] as $label => $href): ?>
                                <a href="<?= e($href) ?>" rel="noopener me" target="_blank"><?= e($label) ?></a>
                            <?php endforeach; ?>
                        </p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- ================= closing call ================= -->
    <section class="h-final" aria-labelledby="final-title">
        <div class="h-wrap h-final-in">
            <h2 id="final-title">Ready for your next test?</h2>
            <p>Pick a chapter you finished this week, or sit a full mock paper on the exam's own clock.</p>
            <div class="h-actions h-center-row">
                <a class="h-btn lg" href="<?= e($startUrl) ?>"><?= e($startLabel) ?><?= $icon('arrow') ?></a>
                <a class="h-btn outline lg" href="<?= e($practiceUrl) ?>">Practise a chapter</a>
            </div>
        </div>
    </section>
</main>

<footer class="h-foot">
    <div class="h-wrap h-foot-grid">
        <div>
            <p class="h-foot-brand"><?= e($brand) ?></p>
            <?php if (trim((string)get_setting('brand_tagline')) !== ''): ?>
                <p class="h-dim"><?= e(get_setting('brand_tagline')) ?></p>
            <?php endif; ?>
            <p class="h-dim">Physics practice and mock tests for JEE Main, JEE Advanced, NEET and BITSAT.</p>
        </div>
        <nav aria-label="Practise">
            <p class="h-foot-h">Practise</p>
            <a href="<?= e($practiceUrl) ?>">Chapter practice</a>
            <a href="<?= e($mockUrl) ?>">Mock papers</a>
            <?php if ($showSignIn): ?>
                <a href="<?= e(url('student/login.php')) ?>">Student sign-in</a>
            <?php endif; ?>
        </nav>
        <nav aria-label="Learn">
            <p class="h-foot-h">Learn</p>
            <a href="#exams">Exam patterns</a>
            <a href="#guide">Study guide</a>
            <a href="#faq">FAQ</a>
        </nav>
        <?php if ($hasContact): ?>
            <div>
                <p class="h-foot-h">Contact</p>
                <?php if ($telHref): ?><a href="<?= e($telHref) ?>"><?= e($phone) ?></a><?php endif; ?>
                <?php if ($waHref): ?><a href="<?= e($waHref) ?>" rel="noopener" target="_blank">WhatsApp</a><?php endif; ?>
                <?php if ($mailHref): ?><a href="<?= e($mailHref) ?>"><?= e($email) ?></a><?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <div class="h-wrap h-foot-base">
        <p>© <?= date('Y') ?> <?= e($brand) ?>. Exam names belong to the bodies that conduct them; this site is not connected with any of them.</p>
        <p><a href="<?= e(url('privacy.php')) ?>">Privacy Policy</a> · <a href="<?= e(url('terms.php')) ?>">Terms</a> · <a href="<?= e(url('login.php')) ?>" rel="nofollow">Staff sign-in</a></p>
    </div>
</footer>

<?php /* Floating help. On a phone: a bar at the bottom once the hero's
         buttons have scrolled away. On a computer: round buttons in the
         corner. Contact buttons appear only for details that are set. */ ?>
<div class="h-dock" id="dock">
    <a class="h-btn" href="<?= e($startUrl) ?>"><?= e($startLabel) ?></a>
    <?php if ($waHref): ?>
        <a class="h-dock-ic wa" href="<?= e($waHref) ?>" rel="noopener" target="_blank" aria-label="WhatsApp us"><?= $icon('whatsapp') ?></a>
    <?php endif; ?>
    <?php if ($telHref): ?>
        <a class="h-dock-ic" href="<?= e($telHref) ?>" aria-label="Call us"><?= $icon('call') ?></a>
    <?php endif; ?>
</div>

<div class="h-fab" id="fab">
    <?php if ($waHref): ?>
        <a class="h-fab-btn wa" href="<?= e($waHref) ?>" rel="noopener" target="_blank" aria-label="WhatsApp us" title="WhatsApp us"><?= $icon('whatsapp') ?></a>
    <?php endif; ?>
    <?php if ($telHref): ?>
        <a class="h-fab-btn" href="<?= e($telHref) ?>" aria-label="Call us" title="Call <?= e($phone) ?>"><?= $icon('call') ?></a>
    <?php endif; ?>
    <?php if ($mailHref): ?>
        <a class="h-fab-btn" href="<?= e($mailHref) ?>" aria-label="Email us" title="Email <?= e($email) ?>"><?= $icon('mail') ?></a>
    <?php endif; ?>
    <a class="h-fab-btn h-fab-top" href="#top" aria-label="Back to the top" title="Back to the top"><?= $icon('up') ?></a>
</div>
</body>
</html>
