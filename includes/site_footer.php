<?php
/**
 * The footer of every student page outside the test screens, in the
 * homepage's words: the way home, practice and mocks, how to reach the
 * institute (only the details set in super/app.php), and the line on
 * exam names. Styled by assets/css/site.css.
 */

function site_footer(): string
{
    $links = [
        [url(''), 'Home'],
        [url('student/select.php?mode=practice'), 'Chapter practice'],
        [url('student/select.php?mode=mock'), 'Mock papers'],
    ];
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
        . '<nav aria-label="Site">' . $nav . '</nav>'
        . '<p><a href="' . e(url('privacy.php')) . '">Privacy Policy</a> · <a href="' . e(url('terms.php')) . '">Terms</a>'
        . ' · © ' . date('Y') . ' ' . e(brand_name()) . '</p>'
        . '</div></footer>';
}
