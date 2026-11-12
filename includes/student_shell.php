<?php
/**
 * The frame round every student page except the test screen and the
 * entry forms: top bar in the homepage's look with the day/night
 * switch, menu (in the top bar on a desktop, a tab bar on a phone), the
 * site footer, and the closing tags.
 *
 *     student_shell_start('Practice', 'practice');
 *     ... page ...
 *     student_shell_end();
 *
 * A guest has no dashboard or history, so their menu is Practice and
 * Mocks only, with a way to sign in when sign-in is offered.
 */

declare(strict_types=1);

require_once __DIR__ . '/theme.php';
require_once __DIR__ . '/site_footer.php';

/**
 * @param string $active   home | practice | mock | results | ''
 * @param array  $opts     'head' => extra markup for <head>,
 *                         'tabbar' => false to leave the phone tab bar off
 */
function student_shell_start(string $title, string $active = '', array $opts = []): void
{
    $me       = $_SESSION['student'] ?? [];
    $signedIn = Student::id() !== null;

    $icons = [
        'home'     => '<path d="M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
        'practice' => '<path d="M4 5h16M4 12h16M4 19h10"/>',
        'mock'     => '<circle cx="12" cy="13" r="8"/><path d="M12 9v4l2 2M9 2h6"/>',
        'results'  => '<path d="M5 20V10M12 20V4M19 20v-7"/>',
        'notebook' => '<path d="M5 4h11a3 3 0 0 1 3 3v13H8a3 3 0 0 1-3-3z"/><path d="M5 17a3 3 0 0 1 3-3h11"/>',
        'signin'   => '<path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4M10 17l5-5-5-5M15 12H3"/>',
    ];
    $items = [];
    if ($signedIn) {
        $items[] = ['home', 'Home', url('student/home.php')];
    }
    $items[] = ['practice', 'Practice', url('student/select.php?mode=practice')];
    $items[] = ['mock', 'Mocks', url('student/select.php?mode=mock')];
    if ($signedIn) {
        $items[] = ['notebook', 'Notebook', url('student/notebook.php')];
        $items[] = ['results', 'Results', url('student/home.php') . '#results'];
    } elseif (Student::loginMode() === Student::LOGIN_OPTIONAL) {
        $items[] = ['signin', 'Sign in', url('student/login.php')];
    }

    $link = static function (array $it) use ($active, $icons): string {
        [$key, $label, $href] = $it;
        return '<a href="' . e($href) . '"' . ($key === $active ? ' aria-current="page"' : '') . '>'
            . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">'
            . $icons[$key] . '</svg>' . e($label) . '</a>';
    };

    $tabbar = ($opts['tabbar'] ?? true) !== false;
    $GLOBALS['__student_shell'] = ['tabbar' => $tabbar, 'items' => $items, 'link' => $link];
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-ui.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/site.css')) ?>">
    <?= theme_head() ?>
    <script defer src="<?= e(asset_url('assets/js/inputs.js')) ?>"></script>
    <?= $opts['head'] ?? '' ?>
    <?php if ($signedIn && Ai::forStudent(Student::id())): ?>
        <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
        <meta name="ai-endpoint" content="<?= e(url('student/ai.php')) ?>">
        <script defer src="<?= e(asset_url('assets/js/student-ai.js')) ?>"></script>
    <?php endif; ?>
</head>
<body class="s-page s-themed<?= $tabbar ? '' : ' no-tabbar' ?>">
<header class="s-topbar">
    <div class="s-topbar-in">
        <a class="s-brand" href="<?= e($signedIn ? url('student/home.php') : url('student/select.php')) ?>">
            <?php if (brand_logo_url()): ?>
                <img src="<?= e(brand_logo_url()) ?>" alt="">
            <?php else: ?>
                <span class="s-brand-mark" aria-hidden="true"><?= e(brand_short()) ?></span>
            <?php endif; ?>
            <span><?= e(brand_name()) ?></span>
        </a>
        <nav class="s-topnav" aria-label="Student menu">
            <?php foreach ($items as $it) echo $link($it); ?>
        </nav>
        <div class="s-top-right">
            <?= theme_button() ?>
            <?php if (!empty($me['name'])): ?>
                <?php if ($signedIn): ?>
                    <a class="s-user" href="<?= e(url('student/profile.php')) ?>" style="text-decoration: none;" title="Profile">
                        <b><?= e($me['name']) ?></b>
                        Roll <?= e($me['roll_no']) ?>
                    </a>
                <?php else: ?>
                    <div class="s-user"><b><?= e($me['name']) ?></b>Guest</div>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($signedIn): ?>
                <form method="post" action="<?= e(url('student/logout.php')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="s-btn quiet sm">Sign out</button>
                </form>
            <?php elseif (!empty($me['name'])): ?>
                <a class="s-btn quiet sm" href="<?= e(url('student/info.php')) ?>">Change details</a>
            <?php endif; ?>
        </div>
    </div>
</header>
    <?php
    foreach (flash_take() as $f) {
        echo '<div class="s-main" style="padding-bottom:0"><div class="notice-flash">' . e($f['text']) . '</div></div>';
    }
}

function student_shell_end(): void
{
    $s = $GLOBALS['__student_shell'] ?? ['tabbar' => false];
    echo site_footer();
    if ($s['tabbar']): ?>
<nav class="s-tabbar" aria-label="Student menu">
    <?php foreach ($s['items'] as $it) echo ($s['link'])($it); ?>
</nav>
    <?php endif; ?>
</body>
</html>
    <?php
}
