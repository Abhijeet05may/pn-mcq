<?php

/**
 * The admission form for the public (lib/Admission.php, migration 085).
 * Offered only while an admin has opened it for at least one batch
 * (Admission::publicOpen(), set on admin/control_access.php); otherwise
 * the address answers 404 and no menu names it.
 *
 * The form posts here: CSRF, CAPTCHA (form 'admission'), the honeypot,
 * then Admission::prepare() checks everything and keeps the photo and
 * marksheet under our own names. The applicant then proves their email
 * with a code on student/verify.php (purpose 'admission'), which makes
 * the application; the form waits in $_SESSION['otp_flow'] until then,
 * never in the browser.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/public_shell.php';

$sentRef = isset($_GET['sent']) ? (string)($_SESSION['admission_sent'] ?? '') : '';
if ($sentRef === '' && !PublicSite::has('admission')) {
    Features::notAvailable();
}

$x = PublicSite::ctx();
$c = $x['c'];
$pg = $c['pages']['admission'];
$batches = Admission::openBatches();

$keys = ['batch_id', 'name', 'email', 'phone', 'dob', 'gender', 'address', 'school', 'class_level',
    'age', 'parent_name', 'parent_relation', 'parent_email', 'parent_phone', 'agree'];
$vals = array_fill_keys($keys, '');
if (count($batches) === 1) {
    $vals['batch_id'] = (string)$batches[0]['id'];
}
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $sentRef === '') {
    csrf_check();
    foreach ($keys as $k) {
        $vals[$k] = trim((string)($_POST[$k] ?? ''));
    }
    if (!Captcha::check('admission', (string)($_POST['captcha'] ?? ''), (string)($_POST['website'] ?? ''))) {
        $errors[] = Captcha::WRONG;
    } else {
        try {
            $d = Admission::prepare($vals, $_FILES);
            try {
                Otp::send('email', $d['email'], 'admission');
            } catch (RuntimeException $e) {
                Admission::discard($d);
                throw new InvalidArgumentException(error_text($e));
            }
            // A form started earlier in this browser and never confirmed: its files go.
            $prev = $_SESSION['otp_flow'] ?? null;
            if (is_array($prev) && ($prev['purpose'] ?? '') === 'admission') {
                Admission::discard((array)($prev['data'] ?? []));
            }
            $_SESSION['otp_flow'] = ['purpose' => 'admission', 'channel' => 'email', 'target' => $d['email'], 'data' => $d];
            redirect('student/verify.php');
        } catch (InvalidArgumentException $e) {
            $errors = explode("\n", $e->getMessage());
        } catch (Throwable $e) {
            error_log('admission form: ' . $e->getMessage());
            $errors[] = 'The form could not be sent just now. Please try again, or call us.';
        }
    }
}
if ($sentRef !== '') {
    unset($_SESSION['admission_sent']);
}

pub_open([
    'key'         => 'admission',
    'title'       => $pg['title'],
    'description' => $pg['description'],
    'crumbs'      => ['Admission'],
    'updated'     => $c['updated'],
    'page_type'   => 'WebPage',
]);
pub_page_head($pg['kicker'], $pg['h1'], $pg['lead']);
$sel = static fn(string $k, string $v): string => $vals[$k] === $v ? ' selected' : '';
?>
    <section id="form" class="h-sec h-sec-tight" aria-label="Admission form">
        <div class="h-wrap h-narrow">
            <div class="h-panel">
                <?php if ($sentRef !== ''): ?>
                    <p class="h-alert ok" role="status">Thank you. Your form has reached us; its reference is <strong><?= e($sentRef) ?></strong>.
                        A copy is on its way to your email, and the office will get in touch once it has looked at the form.</p>
                    <p><a class="h-btn" href="<?= e(url('')) ?>">Back to the home page</a></p>
                <?php else: ?>
                    <?php if ($errors): ?>
                        <div class="h-alert bad" role="alert"><strong>Please check the form.</strong><ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div>
                    <?php endif; ?>
                    <form method="post" action="<?= e(PublicSite::href('admission')) ?>#form" class="h-form" enctype="multipart/form-data" novalidate>
                        <?= csrf_field() ?>
                        <div class="h-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

                        <fieldset>
                            <legend>The batch</legend>
                            <label class="h-field"><span>Batch you want to join <span class="h-req" aria-hidden="true">*</span></span>
                                <select name="batch_id" required>
                                    <?php if (count($batches) !== 1): ?><option value="">Choose a batch</option><?php endif; ?>
                                    <?php foreach ($batches as $b): ?>
                                        <option value="<?= (int)$b['id'] ?>"<?= $sel('batch_id', (string)$b['id']) ?>><?= e($b['name']) ?><?= $b['category'] ? ' (' . e($b['category']) . ')' : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        </fieldset>

                        <fieldset>
                            <legend>The student</legend>
                            <label class="h-field"><span>Full name <span class="h-req" aria-hidden="true">*</span></span>
                                <input type="text" name="name" required maxlength="<?= Validate::NAME_MAX ?>" autocomplete="name" value="<?= e($vals['name']) ?>">
                            </label>
                            <div class="h-two">
                                <label class="h-field"><span>Email <span class="h-req" aria-hidden="true">*</span></span>
                                    <input type="email" name="email" required maxlength="160" autocomplete="email" inputmode="email" value="<?= e($vals['email']) ?>">
                                </label>
                                <label class="h-field">Mobile
                                    <input type="tel" name="phone" maxlength="10" autocomplete="tel-national" inputmode="numeric" pattern="[6-9][0-9]{9}" value="<?= e($vals['phone']) ?>">
                                </label>
                            </div>
                            <span class="h-hint">We send a code to this email to confirm it.</span>
                            <div class="h-two">
                                <label class="h-field"><span>Date of birth <span class="h-req" aria-hidden="true">*</span></span>
                                    <input type="date" name="dob" required max="<?= e(date('Y-m-d')) ?>" value="<?= e($vals['dob']) ?>">
                                </label>
                                <label class="h-field">Gender
                                    <select name="gender">
                                        <option value="">Choose</option>
                                        <?php foreach (StudentRecord::GENDERS as $k => $label): ?>
                                            <option value="<?= e($k) ?>"<?= $sel('gender', $k) ?>><?= e($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            </div>
                            <label class="h-field">Address
                                <input type="text" name="address" maxlength="300" autocomplete="street-address" value="<?= e($vals['address']) ?>">
                            </label>
                            <div class="h-two">
                                <label class="h-field">School
                                    <input type="text" name="school" maxlength="160" value="<?= e($vals['school']) ?>">
                                </label>
                                <label class="h-field">Class
                                    <input type="text" name="class_level" maxlength="40" placeholder="Class 11" value="<?= e($vals['class_level']) ?>">
                                </label>
                            </div>
                        </fieldset>

                        <fieldset>
                            <legend>Parent or guardian</legend>
                            <div class="h-two">
                                <label class="h-field">Name
                                    <input type="text" name="parent_name" maxlength="<?= Validate::NAME_MAX ?>" autocomplete="off" value="<?= e($vals['parent_name']) ?>">
                                </label>
                                <label class="h-field">Relation
                                    <select name="parent_relation">
                                        <?php foreach (Guardian::RELATIONS as $k => $label): ?>
                                            <option value="<?= e($k) ?>"<?= $sel('parent_relation', $k) ?>><?= e($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            </div>
                            <div class="h-two">
                                <label class="h-field">Email
                                    <input type="email" name="parent_email" maxlength="160" autocomplete="off" inputmode="email" value="<?= e($vals['parent_email']) ?>">
                                </label>
                                <label class="h-field">Mobile
                                    <input type="tel" name="parent_phone" maxlength="10" autocomplete="off" inputmode="numeric" pattern="[6-9][0-9]{9}" value="<?= e($vals['parent_phone']) ?>">
                                </label>
                            </div>
                            <span class="h-hint">Needed for a student under 18: the name, and an email or a mobile.</span>
                        </fieldset>

                        <fieldset>
                            <legend>Photo and marksheet</legend>
                            <label class="h-field"><span>A recent photo of the student <span class="h-req" aria-hidden="true">*</span></span>
                                <input type="file" name="photo" required accept="image/jpeg,image/png,image/webp">
                            </label>
                            <span class="h-hint">JPG, PNG or WEBP, up to <?= e(Notes::size(StudentRecord::PHOTO_BYTES)) ?>.</span>
                            <label class="h-field">Last marksheet (if you have it)
                                <input type="file" name="marksheet" accept="application/pdf,image/jpeg,image/png,image/webp">
                            </label>
                            <span class="h-hint">PDF or a picture, up to <?= e(Notes::size(Homework::maxBytes())) ?>.</span>
                        </fieldset>

                        <fieldset>
                            <legend>Agreement <span class="h-req" aria-hidden="true">*</span></legend>
                            <p class="h-form-notice">We use these details only to decide the admission and to contact you. A form is deleted <?= Privacy::APPLICATION_MONTHS ?> months after it was last changed; if the student is admitted, the details become their record. More in the <a href="<?= e(url('privacy.php')) ?>" target="_blank" rel="noopener">Privacy Policy</a>.</p>
                            <label class="h-opt"><input type="radio" name="age" value="adult" required<?= $vals['age'] === 'adult' ? ' checked' : '' ?>> <span>The student is 18 or older</span></label>
                            <label class="h-opt"><input type="radio" name="age" value="guardian"<?= $vals['age'] === 'guardian' ? ' checked' : '' ?>> <span>The student is under 18, and the parent or guardian above agrees</span></label>
                            <label class="h-opt"><input type="checkbox" name="agree" value="1" required<?= $vals['agree'] === '1' ? ' checked' : '' ?>>
                                <span>I have read and agree to the <a href="<?= e(url('terms.php')) ?>" target="_blank" rel="noopener">Terms &amp; Conditions</a> and the <a href="<?= e(url('privacy.php')) ?>" target="_blank" rel="noopener">Privacy Policy</a>.</span></label>
                        </fieldset>

                        <div class="h-captcha">
                            <span><?php Captcha::fresh('admission'); echo Captcha::svg('admission'); ?></span>
                            <label class="h-field">Type the letters in the picture
                                <input type="text" name="captcha" required maxlength="8" autocomplete="off" autocapitalize="characters" spellcheck="false">
                            </label>
                        </div>
                        <p><button type="submit" class="h-btn solid lg">Send the form<?= pub_icon('arrow') ?></button></p>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </section>
<?php
pub_related([
    ['about', 'home', 'The institute behind the portal.'],
    ['contact', 'mail', 'Call, WhatsApp or write to us.'],
    ['faq', 'help', 'Every question students and parents ask.'],
]);
pub_close();
