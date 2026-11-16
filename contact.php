<?php

/**
 * Contact us: the institute's call, WhatsApp and email (each shown only
 * when set in super/app.php), the address, and a message form.
 *
 * The form posts here (CSRF, CAPTCHA, honeypot, a limit per connection in
 * ContactMessage) and is stored in contact_messages, read by staff in
 * admin/messages.php. A short notice under the form says what the
 * details are for and how long they are kept (Privacy::CONTACT_MONTHS).
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_shell.php';
Features::guard('contact');

$x = PublicSite::ctx();
$c = $x['c'];
$about = $c['about'];
$pg = $c['pages']['contact'];

$known = $_SESSION['student'] ?? [];
$vals = [
    'name'    => (string)($known['name'] ?? ''),
    'email'   => (string)($known['email'] ?? ''),
    'phone'   => preg_match('/^\d{10}$/', (string)($known['phone'] ?? '')) ? (string)$known['phone'] : '',
    'topic'   => isset(ContactMessage::TOPICS[$_GET['topic'] ?? '']) ? (string)$_GET['topic'] : 'general',
    'message' => '',
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach (array_keys($vals) as $k) {
        $vals[$k] = (string)($_POST[$k] ?? '');
    }
    if (!Captcha::check('contact', (string)($_POST['captcha'] ?? ''), (string)($_POST['website'] ?? ''))) {
        $errors[] = Captcha::WRONG;
    } else {
        try {
            ContactMessage::submit($vals, Student::id());
            $_SESSION['contact_sent'] = $vals['email'] !== '' ? 'email' : 'phone';
            redirect('contact?sent=1#form');
        } catch (RuntimeException $e) {
            $errors = explode("\n", error_text($e));
        } catch (Throwable $e) {
            error_log('contact: ' . $e->getMessage());
            $errors[] = 'The message could not be sent just now. Please try again, or call us.';
        }
    }
}
$sent = isset($_GET['sent']) && isset($_SESSION['contact_sent']) ? (string)$_SESSION['contact_sent'] : null;
unset($_SESSION['contact_sent']);

$address = trim((string)get_setting('legal_address'));
$officer = Privacy::officer();
$faq = array_slice(array_values(array_filter($c['faq'], static fn($f) => in_array($f[2], ['start', 'plans'], true))), 0, 6);

pub_open([
    'key'         => 'contact',
    'title'       => $pg['title'],
    'description' => $pg['description'],
    'crumbs'      => ['Contact'],
    'updated'     => $c['updated'],
    'page_type'   => 'ContactPage',
]);
pub_page_head($pg['kicker'], $pg['h1'], $pg['lead']);
?>
    <section id="form" class="h-sec h-sec-tight" aria-label="Ways to reach us">
        <div class="h-wrap h-contact-grid">
            <div>
                <?php if ($x['telHref'] || $x['waHref'] || $x['mailHref'] || $address !== '' || $about['map_url'] !== ''): ?>
                    <h2 class="h-related-title">Reach us directly</h2>
                <?php else: ?>
                    <h2 class="h-related-title">Write to us</h2>
                    <p class="h-dim">Send the form and we will reply on the email or mobile number you give.</p>
                <?php endif; ?>
                <ul class="h-contact-list">
                    <?php if ($x['telHref']): ?>
                        <li><a href="<?= e($x['telHref']) ?>"><span class="h-feat-ic"><?= pub_icon('call') ?></span><span><strong>Call</strong><span><?= e($x['phone']) ?></span></span></a></li>
                    <?php endif; ?>
                    <?php if ($x['waHref']): ?>
                        <li><a href="<?= e($x['waHref']) ?>" rel="noopener" target="_blank"><span class="h-feat-ic"><?= pub_icon('whatsapp') ?></span><span><strong>WhatsApp</strong><span>Send us a message<span class="h-sr"> (opens WhatsApp)</span></span></span></a></li>
                    <?php endif; ?>
                    <?php if ($x['mailHref']): ?>
                        <li><a href="<?= e($x['mailHref']) ?>"><span class="h-feat-ic"><?= pub_icon('mail') ?></span><span><strong>Email</strong><span><?= e($x['email']) ?></span></span></a></li>
                    <?php endif; ?>
                    <?php if ($address !== '' || $about['map_url'] !== ''): ?>
                        <li>
                            <?php if ($about['map_url'] !== ''): ?>
                                <a href="<?= e($about['map_url']) ?>" rel="noopener" target="_blank"><span class="h-feat-ic"><?= pub_icon('map') ?></span><span><strong>Visit</strong><span><?= e($address !== '' ? $address : 'Open the map') ?></span></span></a>
                            <?php else: ?>
                                <div><span class="h-feat-ic"><?= pub_icon('map') ?></span><span><strong>Address</strong><span><?= e($address) ?></span></span></div>
                            <?php endif; ?>
                        </li>
                    <?php endif; ?>
                    <?php if ($about['hours'] !== ''): ?>
                        <li><div><span class="h-feat-ic"><?= pub_icon('clock') ?></span><span><strong>Hours</strong><span><?= e($about['hours']) ?></span></span></div></li>
                    <?php endif; ?>
                </ul>
                <?php if ($officer['name'] !== '' || $officer['email'] !== ''): ?>
                    <p class="h-dim h-small">A complaint about your personal data? Write to our Grievance Officer, <?= e($officer['name']) ?><?php if ($officer['email'] !== ''): ?> (<a href="mailto:<?= e($officer['email']) ?>"><?= e($officer['email']) ?></a>)<?php endif; ?>, as the <a href="<?= e(url('privacy.php')) ?>">Privacy Policy</a> explains.</p>
                <?php endif; ?>
            </div>

            <div class="h-panel">
                <h2 class="h-related-title">Send a message</h2>
                <?php if ($sent !== null): ?>
                    <p class="h-alert ok" role="status">Thank you. Your message has reached us<?= $sent === 'email' ? ', and a copy is on its way to your email' : '' ?>. We will reply soon.</p>
                <?php endif; ?>
                <?php if ($errors): ?>
                    <div class="h-alert bad" role="alert"><strong>Please check the form.</strong><ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
                <?php endif; ?>
                <form method="post" action="<?= e(PublicSite::href('contact')) ?>#form" class="h-form" novalidate>
                    <?= csrf_field() ?>
                    <div class="h-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
                    <label class="h-field"><span>Your name <span class="h-req" aria-hidden="true">*</span></span>
                        <input type="text" name="name" required maxlength="<?= Validate::NAME_MAX ?>" autocomplete="name" value="<?= e($vals['name']) ?>">
                    </label>
                    <div class="h-two">
                        <label class="h-field">Email
                            <input type="email" name="email" maxlength="160" autocomplete="email" inputmode="email" value="<?= e($vals['email']) ?>">
                        </label>
                        <label class="h-field">Mobile
                            <input type="tel" name="phone" maxlength="10" autocomplete="tel-national" inputmode="numeric" pattern="[6-9][0-9]{9}" value="<?= e($vals['phone']) ?>">
                        </label>
                    </div>
                    <span class="h-hint">An email or a mobile number, so we can reply.</span>
                    <label class="h-field">About
                        <select name="topic">
                            <?php foreach (ContactMessage::TOPICS as $k => $label): ?>
                                <option value="<?= e($k) ?>"<?= $vals['topic'] === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="h-field"><span>Message <span class="h-req" aria-hidden="true">*</span></span>
                        <textarea name="message" required minlength="<?= ContactMessage::MESSAGE_MIN ?>" maxlength="<?= ContactMessage::MESSAGE_MAX ?>" rows="6"><?= e($vals['message']) ?></textarea>
                    </label>
                    <div class="h-captcha">
                        <span><?php Captcha::fresh('contact'); echo Captcha::svg('contact'); ?></span>
                        <label class="h-field">Type the letters in the picture
                            <input type="text" name="captcha" required maxlength="8" autocomplete="off" autocapitalize="characters" spellcheck="false">
                        </label>
                    </div>
                    <p class="h-form-notice">We use your name, email or mobile only to reply to this message, and delete the message <?= Privacy::CONTACT_MONTHS ?> months after it arrives. More in the <a href="<?= e(url('privacy.php')) ?>">Privacy Policy</a>.</p>
                    <p><button type="submit" class="h-btn solid lg">Send message<?= pub_icon('arrow') ?></button></p>
                </form>
            </div>
        </div>
    </section>

    <?php if ($faq): ?>
        <section id="faq" class="h-sec" aria-labelledby="faq-title">
            <div class="h-wrap h-narrow">
                <?php pub_h2('faq-title', 'Before you write', 'Quick answers', 'Your question may already be answered here.', true); ?>
                <?php pub_faq_list($faq); ?>
                <?php pub_more('faq', 'All questions', '', true); ?>
            </div>
        </section>
    <?php endif; ?>
<?php
pub_related([
    ['about', 'home', 'The institute behind the portal.'],
    ['pricing', 'tag', 'What each plan includes.'],
    ['faq', 'help', 'Every question students and parents ask.'],
]);
pub_cta();
pub_close();
