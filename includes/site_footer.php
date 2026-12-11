<?php
/**
 * The footer of every student page outside the test screens: how to reach
 * the institute (only the details set in super/app.php), the Privacy Policy
 * and Terms. Styled by assets/css/site.css. Home, practice and mock papers
 * left it in 2.10.2 (owner's request): the menu and tab bar already hold them.
 */

function site_footer(): string
{
    $links = [];
    $phone = trim((string)get_setting('contact_phone'));
    $email = trim((string)get_setting('contact_email'));
    $wa    = preg_replace('/\D+/', '', (string)get_setting('contact_whatsapp'));
    if ($phone !== '') {
        $links[] = ['tel:' . preg_replace('/[^\d+]/', '', $phone), 'Call ' . $phone];
    }
    if ($wa !== '') {
        $links[] = ['https://wa.me/' . $wa, 'WhatsApp'];
    }
    if ($email !== '') {
        $links[] = ['mailto:' . $email, $email];
    }
    $nav = '';
    foreach ($links as [$href, $label]) {
        $ext = str_starts_with($href, 'https://wa.me/') ? ' rel="noopener" target="_blank"' : '';
        $nav .= '<a href="' . e($href) . '"' . $ext . '>' . e($label) . '</a>';
    }
    return '<footer class="site-foot"><div class="site-foot-in">'
        . ($nav !== '' ? '<nav aria-label="Contact">' . $nav . '</nav>' : '')
        . '<p><a href="' . e(url('privacy.php')) . '">Privacy Policy</a> · <a href="' . e(url('terms.php')) . '">Terms</a>'
        . ' · © ' . date('Y') . ' ' . e(brand_name()) . '</p>'
        . '</div></footer>';
}
