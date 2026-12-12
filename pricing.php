<?php

/**
 * Pricing: the free account and each paid plan on sale, then every
 * feature compared. Every line and every cell is read from the settings
 * (feature_access through Access and Plans), never typed here, so a limit
 * changed in admin/access.php changes this page. Offered only while a
 * plan is on sale; otherwise the address answers 404.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_shell.php';

if (!PublicSite::has('pricing')) {
    Features::notAvailable();
}

$x = PublicSite::ctx();
$c = $x['c'];
$pg = $c['pages']['pricing'];
$self = PublicSite::abs('pricing');
$plans = $x['plans'];
$faq = array_values(array_filter($c['faq'], static fn($f) => $f[2] === 'plans'));

// Columns of the comparison: who, and whose values.
$cols = [];
if ($x['loginMode'] !== Student::LOGIN_REQUIRED) {
    $cols[] = ['Guest', 'guest', false];
}
$cols[] = ['Free account', 'user', false];
foreach ($plans as $i => $p) {
    $cols[] = [(string)$p['name'], 'plan:' . (int)$p['id'], $i === 0];
}
$cols[] = ['Institute student', 'student', false];

// One row per feature. "Only the first chapter" reads better turned round.
$cell = static function (string $feature, string $type, ?int $v): string {
    if ($feature === 'first_chapter_only') {
        $v = $v ? 0 : 1;
    }
    if ($type === 'bool') {
        return $v ? '<span class="yes">' . pub_icon('check') . '<span class="h-sr">Yes</span></span>'
                  : '<span class="no">' . pub_icon('cross') . '<span class="h-sr">No</span></span>';
    }
    if ($v === null) {
        return 'No limit';
    }
    return $v === 0 ? '<span class="no">' . pub_icon('cross') . '<span class="h-sr">None</span></span>' : e((string)$v);
};
$labels = ['first_chapter_only' => 'Every chapter of the exam', 'tests' => $x['loginMode'] !== Student::LOGIN_REQUIRED ? 'Tests a day (a guest: in all)' : 'Tests a day'];

$offers = [];
foreach ($plans as $p) {
    $offers[] = [
        '@type' => 'Product', '@id' => $self . '#plan-' . (int)$p['id'], 'name' => PublicSite::fill('{brand} ') . $p['name'],
        'description' => trim((string)$p['description']) !== '' ? (string)$p['description'] : implode('; ', Plans::features((int)$p['id'])),
        'brand' => ['@id' => public_url('') . '#organization'],
        'offers' => ['@type' => 'Offer', 'price' => number_format(Plans::price($p) / 100, 2, '.', ''), 'priceCurrency' => 'INR',
                     'availability' => 'https://schema.org/InStock', 'url' => public_url('student/plans.php')],
    ];
}

pub_open([
    'key'         => 'pricing',
    'title'       => $pg['title'],
    'description' => $pg['description'],
    'crumbs'      => ['Pricing'],
    'updated'     => $c['updated'],
    'ld'          => array_merge($offers, [PublicSite::faqNode($self . '#faq', $faq)]),
]);
pub_page_head($pg['kicker'], $pg['h1'], $pg['lead']);
?>
    <section id="plans" class="h-sec h-sec-tight" aria-label="Plans">
        <div class="h-wrap"><?php pub_plans(); ?></div>
    </section>

    <section id="compare" class="h-sec" aria-labelledby="compare-title">
        <div class="h-wrap">
            <?php pub_h2('compare-title', 'Line by line', 'Every plan compared', "Read straight from the institute's current settings."); ?>
            <div class="h-table h-matrix" role="region" aria-label="Plans compared" tabindex="0">
                <table>
                    <caption>What each kind of account includes</caption>
                    <thead><tr><th scope="col">Feature</th>
                        <?php foreach ($cols as [$name, , $hl]): ?><th scope="col"<?= $hl ? ' class="hl"' : '' ?>><?= e($name) ?></th><?php endforeach; ?>
                    </tr></thead>
                    <tbody>
                        <tr><th scope="row">Price</th>
                            <?php foreach ($cols as [$name, $aud, $hl]): ?>
                                <td<?= $hl ? ' class="hl"' : '' ?>><?php
                                    if (str_starts_with($aud, 'plan:')) {
                                        $p = Plans::find((int)substr($aud, 5));
                                        echo $p ? e(Plans::money(Plans::price($p))) . ' / ' . (int)$p['days'] . ' days' : '';
                                    } elseif ($aud === 'student') {
                                        echo 'Through the institute';
                                    } else {
                                        echo e(Plans::money(0));
                                    }
                                ?></td>
                            <?php endforeach; ?>
                        </tr>
                        <?php foreach (Access::FEATURES as $f => [$label, $type]):
                            // Never promise a feature switched off for the whole site.
                            if (Features::accessOff($f)) {
                                continue;
                            } ?>
                            <tr><th scope="row"><?= e($labels[$f] ?? $label) ?></th>
                                <?php foreach ($cols as [, $aud, $hl]): ?>
                                    <td<?= $hl ? ' class="hl"' : '' ?>><?= $cell($f, $type, Access::audienceValue($aud, $f)) ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <section id="how-to-buy" class="h-sec" aria-labelledby="buy-title">
        <div class="h-wrap">
            <?php pub_h2('buy-title', 'Buying a plan', 'How a plan works', ''); ?>
            <ol class="h-steps">
                <li><span class="h-step-n" aria-hidden="true">01</span><h3>Make a free account</h3><p>Sign up with your email, or with Google where it is offered. Free limits apply at once.</p></li>
                <li><span class="h-step-n" aria-hidden="true">02</span><h3>Choose a plan</h3><p>Pick a plan on the Plans page. An offer code changes the price before you pay.</p></li>
                <?php if (Payments::ready()): ?>
                    <li><span class="h-step-n" aria-hidden="true">03</span><h3>Pay once</h3><p>On the payment partner's secure page. The plan starts the moment the payment is confirmed.</p></li>
                <?php else: ?>
                    <li><span class="h-step-n" aria-hidden="true">03</span><h3>Use a code</h3><p>A redeem code from the institute, or an offer code that covers the full price, starts the plan at once.</p></li>
                <?php endif; ?>
                <li><span class="h-step-n" aria-hidden="true">04</span><h3>No renewal</h3><p>When the days are over the account returns to the free limits. Buying again before then adds the days.</p></li>
            </ol>
        </div>
    </section>

    <?php if ($faq): ?>
        <section id="faq" class="h-sec" aria-labelledby="faq-title">
            <div class="h-wrap h-narrow">
                <?php pub_h2('faq-title', 'Questions', 'Questions about plans and payment', '', true); ?>
                <?php pub_faq_list($faq); ?>
            </div>
        </section>
    <?php endif; ?>
<?php
pub_related([
    ['features', 'spark', 'What each feature in the table does.'],
    ['why-us', 'shield', 'Why a score from here can be trusted.'],
    ['contact', 'chat', 'A question about a plan or a payment? Write to us.'],
]);
pub_cta('Start free today', 'Make a free account and sit your first test. Upgrade only if you need more.');
pub_close();
