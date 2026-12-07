<?php
/**
 * Help & support for a teacher user (1.87.0, owner's request): write to the
 * institute, or call, WhatsApp or email it, and the messages they have sent.
 *
 * The form goes through ContactMessage::submitTutor(): name, email and mobile
 * come from the account, never the form; the same checks and limits as the
 * Contact page. It lands in the admin's Messages inbox (admin/messages.php,
 * marked "Teacher account"; editors never see it) and the reply comes by
 * email. Call, WhatsApp, email and address are the settings of super/app.php,
 * each hidden when empty. The form is offered only while the Contact feature
 * is on, because its inbox is that feature's.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/tutor_shell.php';

$tutor = Tutor::requireTutor();
$email = (string)$tutor['email'];
$formOn = Features::on('contact');
$topic = isset(ContactMessage::TUTOR_TOPICS[$_GET['topic'] ?? '']) ? (string)$_GET['topic'] : '';
$message = '';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $formOn) {
    csrf_check();
    $topic = (string)($_POST['topic'] ?? '');
    $message = (string)($_POST['message'] ?? '');
    try {
        ContactMessage::submitTutor($tutor, $topic, $message);
        flash('Your message is sent. The office replies to ' . $email . '; a copy of your message is on its way there.', 'success');
        redirect('tutor/support.php#mine');
    } catch (RuntimeException $e) {
        $errors = explode("\n", error_text($e));
    } catch (Throwable $e) {
        error_log('tutor support: ' . $e->getMessage());
        $errors[] = 'The message could not be sent just now. Please try again, or call us.';
    }
}

$phone = trim((string)get_setting('contact_phone'));
$whatsapp = preg_replace('/\D+/', '', (string)get_setting('contact_whatsapp'));
$office = trim((string)get_setting('contact_email'));
$address = Privacy::address();
// The WhatsApp message starts written, so the office knows who is asking.
$waText = 'Hi, I am ' . $tutor['name'] . ' (teacher account: ' . $email . '). I need help with ';
$ways = array_filter([
    'call' => $phone !== '' ? ['Call', $phone, 'tel:' . preg_replace('/[^0-9+]/', '', $phone), 'Talk to the office'] : null,
    'chat' => $whatsapp !== '' ? ['WhatsApp', preg_match('/^91(\d{5})(\d{5})$/', $whatsapp, $wm) ? '+91 ' . $wm[1] . ' ' . $wm[2] : '+' . $whatsapp, 'https://wa.me/' . $whatsapp . '?text=' . rawurlencode($waText), 'Your name and email are filled in'] : null,
    'mail' => $office !== '' ? ['Email', $office, 'mailto:' . $office . '?subject=' . rawurlencode('Teacher account: ' . $tutor['name']), 'Write from ' . $email] : null,
]);
$mine = ContactMessage::forTutor($email);
$links = tutor_links($tutor);
$access = Tutor::paperAccess($tutor);
$free = Tutor::freePapers();
$devices = TutorSession::limit();
$state = ['new' => ['Sent', 'Waiting for the office'], 'read' => ['Read', 'The office has seen it'], 'replied' => ['Replied', 'Look in your email']];

tutor_open('Help & support', $tutor, 'support');
?>
<section class="tb-band tsu-band">
    <div>
        <p class="th-hi">Help & support</p>
        <h1>How can we help?</h1>
        <?php // Only the ways the institute has set are named, so the line never offers a number that is not there.
        $named = array_values(array_filter([isset($ways['call']) ? 'call' : null, isset($ways['chat']) ? 'send a WhatsApp message' : null, isset($ways['mail']) ? 'email' : null]));
        $also = $named ? ', or ' . (count($named) > 1 ? implode(', ', array_slice($named, 0, -1)) . ' or ' . end($named) : $named[0]) : ''; ?>
        <p class="tb-sub">Write to the institute's office here<?= e($also) ?>. Replies to messages come to <b><?= e($email) ?></b>.</p>
    </div>
    <?php if ($ways): ?>
        <div class="tsu-quick">
            <?php foreach ($ways as $k => [$label, , $href]): ?>
                <a class="s-btn<?= $k === 'chat' ? '' : ' tf-ghost' ?>" href="<?= e($href) ?>"<?= $k === 'chat' ? ' target="_blank" rel="noopener"' : '' ?>><?= tutor_icon($k) ?> <?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php /* Two columns on a computer, each its own stack, so a short card never leaves a gap; one column on a phone in the order form, ways, messages, answers. */ ?>
<div class="tsu-grid">
<div class="tsu-main">
<section class="s-card tsu-form-card" id="write">
    <div class="th-card-head"><div class="s-label">Write to the office</div></div>
    <?php if (!$formOn): ?>
        <p class="th-note" style="margin: 0;">Messages from this page are switched off just now. Please call, send a WhatsApp message or email the office.</p>
    <?php else: ?>
        <?php if ($errors): ?><div class="notice notice-error" role="alert"><?php foreach ($errors as $er): ?><div><?= e($er) ?></div><?php endforeach; ?></div><?php endif; ?>
        <form method="post" action="<?= e(url('tutor/support.php')) ?>#write" id="tsu-form">
            <?= csrf_field() ?>
            <fieldset class="tsu-topics">
                <legend>What is it about?</legend>
                <?php foreach (ContactMessage::TUTOR_TOPICS as $k => $label): ?>
                    <label class="tsu-topic"><input type="radio" name="topic" value="<?= e($k) ?>" required<?= $topic === $k ? ' checked' : '' ?>><span><?= e($label) ?></span></label>
                <?php endforeach; ?>
            </fieldset>
            <div class="t-field">
                <label for="tsu-msg">Your message</label>
                <textarea id="tsu-msg" name="message" class="s-input" rows="6" required minlength="<?= ContactMessage::MESSAGE_MIN ?>" maxlength="<?= ContactMessage::MESSAGE_MAX ?>"
                          placeholder="Tell us what you were doing and what happened. The paper's name helps."><?= e($message) ?></textarea>
                <span class="s-small s-muted tsu-count" id="tsu-count" aria-live="polite"></span>
            </div>
            <div class="tsu-from">
                <span><?= tutor_icon('account') ?><b><?= e((string)$tutor['name']) ?></b></span>
                <span><?= tutor_icon('mail') ?><?= e($email) ?></span>
                <?php if (preg_match('/^\d{10}$/', (string)$tutor['phone'])): ?><span><?= tutor_icon('call') ?>+91 <?= e((string)$tutor['phone']) ?></span><?php endif; ?>
                <a href="<?= e(url('tutor/profile.php')) ?>">Change</a>
            </div>
            <div class="tsu-actions">
                <span class="s-small s-muted">Sent from your account, so you need not type your details. Kept for <?= (int)Privacy::CONTACT_MONTHS ?> months.</span>
                <button type="submit" class="s-btn"><?= tutor_icon('send') ?> Send message</button>
            </div>
        </form>
    <?php endif; ?>
</section>

<section class="s-card tsu-mine" id="mine">
    <div class="th-card-head"><div class="s-label">Your messages</div><?php if ($mine): ?><span class="s-small s-muted"><?= count($mine) ?> sent</span><?php endif; ?></div>
    <?php if (!$mine): ?>
        <p class="th-note" style="margin: 0;">Messages you send from here are listed with their state: sent, read by the office, or replied.</p>
    <?php else: ?>
        <ul class="tsu-list">
            <?php foreach ($mine as $m): [$st, $stHint] = $state[$m['status']] ?? [$m['status'], '']; ?>
                <li>
                    <div class="tsu-list-head">
                        <b><?= e(ContactMessage::TUTOR_TOPICS[$m['topic']] ?? $m['topic']) ?></b>
                        <span class="tsu-pill is-<?= e((string)$m['status']) ?>" title="<?= e($stHint) ?>"><?= e($st) ?></span>
                    </div>
                    <p><?= e(mb_strimwidth((string)$m['message'], 0, 220, '…')) ?></p>
                    <span class="s-small s-muted"><?= e(date('j M Y, g:i a', (int)strtotime((string)$m['created_at']))) ?> · <?= e($stHint) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
</div>

<aside class="tsu-side" aria-label="Ways to reach the office, and quick answers">
    <section class="s-card tsu-ways-card">
        <div class="s-label">Reach us directly</div>
        <?php if (!$ways && $address === ''): ?>
            <p class="th-note">The institute has not added a phone number or address yet. Use the form and the office will reply by email.</p>
        <?php else: ?>
            <ul class="tf-links tsu-ways">
                <?php foreach ($ways as $k => [$label, $value, $href, $hint]): ?>
                    <li><a href="<?= e($href) ?>"<?= $k === 'chat' ? ' target="_blank" rel="noopener"' : '' ?>><span class="th-ico"><?= tutor_icon($k) ?></span><span><b><?= e($label) ?></b><small class="tsu-value"><?= e($value) ?></small><small><?= e($hint) ?></small></span></a></li>
                <?php endforeach; ?>
                <?php if ($address !== ''): ?>
                    <li><a href="https://www.google.com/maps/search/?api=1&amp;query=<?= e(rawurlencode($address)) ?>" target="_blank" rel="noopener"><span class="th-ico"><?= tutor_icon('place') ?></span><span><b>Address</b><small class="tsu-value tsu-address"><?= e($address) ?></small><small>Open in maps</small></span></a></li>
                <?php endif; ?>
            </ul>
        <?php endif; ?>
    </section>

<section class="s-card tsu-faq">
    <div class="s-label">Quick answers</div>
    <details>
        <summary>How do I save a paper as a PDF?</summary>
        <p>Open the paper from <a href="<?= e(url('tutor/papers.php')) ?>">My papers</a> and press Download PDF. In the print window, choose "Save as PDF" as the printer and press Save. The page shows these steps the first time.</p>
    </details>
    <details>
        <summary>Why can I not download on the free plan?</summary>
        <p><?php if ($free > 0): ?>The free plan lets you make <?= $free ?> paper<?= $free === 1 ? '' : 's' ?> a month and see <?= $free === 1 ? 'it' : 'them' ?> here, marked "Not to be sold". <?php endif; ?>Printing and clean PDFs come with a plan.<?php if (isset($links['products'])): ?> <a href="<?= e(url('tutor/products.php')) ?>"><?= $access['open'] ? 'See your plan' : 'See the plans' ?></a>.<?php endif; ?></p>
    </details>
    <details>
        <summary>I was signed out on another device</summary>
        <p>Your account can be signed in on <?= $devices ?> device<?= $devices === 1 ? '' : 's' ?> at once. A new sign-in past that asks which one to sign out. See where you are signed in under <a href="<?= e(url('tutor/settings.php')) ?>#devices">Settings, Devices</a>.</p>
    </details>
    <details>
        <summary>How do I renew my access?</summary>
        <p>Buy the same product again before it ends: the new days start when the current ones end, so nothing is lost.<?php if (isset($links['products'])): ?> <a href="<?= e(url('tutor/products.php')) ?>">Buy access</a>.<?php endif; ?></p>
    </details>
    <details>
        <summary>How do I change my email?</summary>
        <p>Your email is how you sign in, so the office changes it. <?php if ($formOn): ?><a href="<?= e(url('tutor/support.php?topic=tutor_account')) ?>#write">Write to us</a> with the new address.<?php else: ?>Call or email the office with the new address.<?php endif; ?></p>
    </details>
</section>
</aside>
</div>
<script>
    (function () {
        // A count of what is typed, against the shortest and longest the office takes.
        var box = document.getElementById('tsu-msg'), out = document.getElementById('tsu-count');
        if (!box || !out) { return; }
        var min = +box.getAttribute('minlength'), max = +box.getAttribute('maxlength');
        var show = function () {
            var n = box.value.trim().length;
            out.textContent = n < min ? 'At least ' + min + ' letters (' + n + ' so far)' : n + ' of ' + max;
        };
        box.addEventListener('input', show);
        show();
    })();
</script>
<?php tutor_close(); ?>
