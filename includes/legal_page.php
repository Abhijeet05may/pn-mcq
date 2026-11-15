<?php
/**
 * Draws privacy.php and terms.php: the entry pages' frame (top bar back
 * to the site, day and night, footer) round one long card of text from
 * includes/legal_content.php.
 */

require_once __DIR__ . '/entry_shell.php';

function legal_page(string $which): void
{
    $content = (require __DIR__ . '/legal_content.php')([
        'brand'   => brand_name(),
        'officer' => Privacy::officer(),
        'address' => Privacy::address(),
        'google'  => Google::enabled(),
        'ai'      => Privacy::aiInUse(),
        // Where the institute is, for the courts named in the Terms.
        'city'    => SiteProfile::city() ?: PublicSite::word('city'),
    ]);
    $title = $which === 'terms' ? 'Terms & Conditions' : 'Privacy Policy';
    $other = $which === 'terms' ? ['privacy.php', 'Privacy Policy'] : ['terms.php', 'Terms & Conditions'];
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/student-entry.css')) ?>">
    <?= entry_head() ?>
</head>
<body class="s-themed">
    <?= entry_top() ?>
    <main class="entry-main">
    <article class="card legal">
        <h1><?= e($title) ?></h1>
        <p class="legal-meta">Version <?= e(Privacy::VERSION) ?> · See also our <a href="<?= e(url($other[0])) ?>"><?= e($other[1]) ?></a></p>
        <?php foreach ($content[$which] as [$type, $body]): ?>
            <?php if ($type === 'h2'): ?>
                <h2><?= e($body) ?></h2>
            <?php elseif ($type === 'ul'): ?>
                <ul><?php foreach ($body as $li): ?><li><?= e($li) ?></li><?php endforeach; ?></ul>
            <?php else: ?>
                <p><?= e($body) ?></p>
            <?php endif; ?>
        <?php endforeach; ?>
    </article>
    </main>
    <?= entry_foot() ?>
</body>
</html>
    <?php
}
