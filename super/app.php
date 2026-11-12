<?php

/**
 * Super admin: what the app is called, how it looks, and whether it
 * is open.
 *
 * These live here rather than under admin/ because each one is seen by
 * every student and every member of staff. An admin sets marking
 * rules; renaming the institute or closing the site is a different
 * size of decision.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

const BRAND_IMAGE_MAX_BYTES = 1024 * 1024;

/**
 * Store an uploaded logo or icon and return its path.
 *
 * Same rule as every other upload: the name is ours and the extension
 * comes from the file's own content, never from what was submitted.
 *
 * @param int[] $allowedTypes IMAGETYPE_* constants
 */
function store_brand_image(array $file, array $allowedTypes): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('The file did not upload. Try again.');
    }
    if (filesize($file['tmp_name']) > BRAND_IMAGE_MAX_BYTES) {
        throw new RuntimeException('That image is larger than 1 MB.');
    }

    $info = @getimagesize($file['tmp_name']);
    $ext  = match ($info[2] ?? null) {
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_GIF  => 'gif',
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_ICO  => 'ico',
        default        => null,
    };
    if ($info === false || $ext === null || !in_array($info[2], $allowedTypes, true)) {
        throw new RuntimeException('That file is not an image this accepts.');
    }

    $dir = UPLOAD_DIR . '/branding';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot write to the uploads folder.');
    }

    $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], "$dir/$name")) {
        throw new RuntimeException('Saving the image failed.');
    }
    return "uploads/branding/$name";
}

/** Delete a previously stored branding file, and nothing else. */
function delete_brand_image(?string $stored): void
{
    if (!$stored || !str_starts_with($stored, 'uploads/branding/') || str_contains($stored, '..')) {
        return;
    }
    $path = APP_ROOT . '/' . $stored;
    if (is_file($path)) {
        @unlink($path);
    }
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    try {
        if ($action === 'details') {
            $name = trim((string)($_POST['institute_name'] ?? ''));
            if ($name === '') {
                throw new RuntimeException('The institute needs a name.');
            }
            $email = trim((string)($_POST['contact_email'] ?? ''));
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('That contact email does not look like an email address.');
            }

            set_setting('institute_name', mb_substr($name, 0, 120));
            set_setting('brand_short', mb_substr(trim((string)($_POST['brand_short'] ?? '')), 0, 4));
            set_setting('brand_tagline', mb_substr(trim((string)($_POST['brand_tagline'] ?? '')), 0, 160));
            set_setting('contact_phone', mb_substr(trim((string)($_POST['contact_phone'] ?? '')), 0, 40));
            set_setting('contact_email', mb_substr($email, 0, 160));

            // Stored as digits with the country code, the form a wa.me
            // link needs. A bare ten-digit number is an Indian mobile.
            $wa = preg_replace('/\D+/', '', (string)($_POST['contact_whatsapp'] ?? ''));
            if (strlen($wa) === 10) {
                $wa = '91' . $wa;
            }
            if ($wa !== '' && (strlen($wa) < 11 || strlen($wa) > 15)) {
                throw new RuntimeException('Write the WhatsApp number with its country code, for example 91 98765 43210.');
            }
            set_setting('contact_whatsapp', $wa);

            // Named in the Privacy Policy (DPDP Act): who answers complaints, and where we are.
            $gEmail = trim((string)($_POST['grievance_email'] ?? ''));
            if ($gEmail !== '' && !filter_var($gEmail, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('The Grievance Officer\'s email does not look like an email address.');
            }
            set_setting('grievance_name', mb_substr(trim((string)($_POST['grievance_name'] ?? '')), 0, 120));
            set_setting('grievance_email', mb_substr($gEmail, 0, 160));
            set_setting('grievance_phone', mb_substr(trim((string)($_POST['grievance_phone'] ?? '')), 0, 40));
            set_setting('legal_address', mb_substr(trim((string)($_POST['legal_address'] ?? '')), 0, 300));
            flash('App details saved.');
        }

        if ($action === 'logo' || $action === 'favicon') {
            $key = $action === 'logo' ? 'brand_logo' : 'brand_favicon';

            if (!empty($_POST['remove'])) {
                delete_brand_image(get_setting($key));
                set_setting($key, '');
                flash($action === 'logo' ? 'Logo removed. The name is shown in its place.' : 'Icon removed. The default icon is back.');
            } else {
                $types = $action === 'logo'
                    ? [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP]
                    : [IMAGETYPE_PNG, IMAGETYPE_ICO];
                $stored = store_brand_image($_FILES['image'] ?? [], $types);
                delete_brand_image(get_setting($key));
                set_setting($key, $stored);
                flash($action === 'logo' ? 'Logo saved.' : 'Icon saved. Browsers keep the old one for a while; a hard refresh shows the new one.');
            }
        }

        if ($action === 'maintenance') {
            $on = !empty($_POST['maintenance_mode']) ? '1' : '0';
            set_setting('maintenance_mode', $on);
            set_setting('maintenance_message', mb_substr(trim((string)($_POST['maintenance_message'] ?? '')), 0, 500));
            flash(
                $on === '1'
                    ? 'Maintenance mode is on. Only you can use the app until you switch it off.'
                    : 'Maintenance mode is off. The app is open again.',
                $on === '1' ? 'warn' : 'success'
            );
        }

        redirect('super/app.php');
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$s = settings_cache();
$maintenance = ($s['maintenance_mode'] ?? '0') === '1';
$inProgress  = (int)Db::value(
    "SELECT COUNT(*) FROM quiz_attempts
      WHERE status = 'in_progress' AND (deadline_at IS NULL OR deadline_at > NOW())"
);

$pageTitle = 'App details';
$area      = AREA_SUPER;
$navKey    = 'super-app';
require __DIR__ . '/../includes/header.php';
?>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="panel">
    <div class="panel-head">App details</div>
    <div class="panel-body">
        <form method="post" action="app.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="details">

            <div class="field-row">
                <div class="form-group grow-2">
                    <label class="form-label" for="a-name">Institute name</label>
                    <input type="text" id="a-name" name="institute_name" class="form-control" maxlength="120" required
                        value="<?= e($_POST['institute_name'] ?? brand_name()) ?>">
                    <p class="hint">Shown on every page, in the browser tab, and on the printable report.</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="a-short">Short form</label>
                    <input type="text" id="a-short" name="brand_short" class="form-control" maxlength="4"
                        value="<?= e($_POST['brand_short'] ?? brand_short()) ?>">
                    <p class="hint">Up to four letters, for the collapsed sidebar.</p>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label" for="a-tag">Tagline</label>
                <input type="text" id="a-tag" name="brand_tagline" class="form-control" maxlength="160"
                    value="<?= e($_POST['brand_tagline'] ?? ($s['brand_tagline'] ?? '')) ?>">
                <p class="hint">Optional. One line under the name on the student welcome page and the sign-in page.</p>
            </div>

            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="a-phone">Contact phone</label>
                    <input type="text" id="a-phone" name="contact_phone" class="form-control" maxlength="40"
                        value="<?= e($_POST['contact_phone'] ?? ($s['contact_phone'] ?? '')) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="a-email">Contact email</label>
                    <input type="email" id="a-email" name="contact_email" class="form-control" maxlength="160"
                        value="<?= e($_POST['contact_email'] ?? ($s['contact_email'] ?? '')) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="a-wa">WhatsApp number</label>
                    <input type="tel" id="a-wa" name="contact_whatsapp" class="form-control" maxlength="20"
                        placeholder="91 98765 43210"
                        value="<?= e($_POST['contact_whatsapp'] ?? ($s['contact_whatsapp'] ?? '')) ?>">
                </div>
            </div>
            <p class="hint">Optional. Shown on the homepage as Call, WhatsApp and Email buttons; phone and email also appear on the student welcome page. Write the WhatsApp number with its country code; a ten-digit number is taken as Indian. Leave a box empty and its button is not shown.</p>

            <h3 style="margin: var(--space-4) 0 var(--space-2);">Privacy (DPDP Act)</h3>
            <p class="hint" style="margin-top: 0;">Named in the <a href="<?= e(url('privacy.php')) ?>" target="_blank" rel="noopener">Privacy Policy</a> and the Terms. The law asks for a person students and parents can complain to about their data. Where the officer's email or phone is empty, the contact email and phone above are used.</p>
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="a-gname">Grievance Officer's name</label>
                    <input type="text" id="a-gname" name="grievance_name" class="form-control" maxlength="120"
                        value="<?= e($_POST['grievance_name'] ?? ($s['grievance_name'] ?? '')) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="a-gemail">Their email</label>
                    <input type="email" id="a-gemail" name="grievance_email" class="form-control" maxlength="160"
                        value="<?= e($_POST['grievance_email'] ?? ($s['grievance_email'] ?? '')) ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="a-gphone">Their phone</label>
                    <input type="text" id="a-gphone" name="grievance_phone" class="form-control" maxlength="40"
                        value="<?= e($_POST['grievance_phone'] ?? ($s['grievance_phone'] ?? '')) ?>">
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="a-addr">Institute's postal address</label>
                <input type="text" id="a-addr" name="legal_address" class="form-control" maxlength="300"
                    value="<?= e($_POST['legal_address'] ?? ($s['legal_address'] ?? '')) ?>">
            </div>

            <div class="row">
                <button type="submit" class="btn btn-primary">Save details</button>
            </div>
        </form>
    </div>
</div>

<div class="panel">
    <div class="panel-head">Logo</div>
    <div class="panel-body">
        <?php if (brand_logo_url()): ?>
            <p><img src="<?= e(brand_logo_url()) ?>" alt="Current logo" style="max-height: 64px; max-width: 100%;"></p>
        <?php else: ?>
            <p class="hint">No logo yet. The institute name is shown as text.</p>
        <?php endif; ?>

        <form method="post" action="app.php" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="logo">
            <div class="form-group">
                <label class="form-label" for="a-logo">Upload a logo</label>
                <input type="file" id="a-logo" name="image" class="form-control" accept=".png,.jpg,.jpeg,.gif,.webp" required>
                <p class="hint">PNG, JPG, GIF or WEBP, up to 1 MB. A wide image with a transparent background works best; it is shown about 40 pixels tall.</p>
            </div>
            <div class="row">
                <button type="submit" class="btn btn-primary">Save logo</button>
            </div>
        </form>

        <?php if (brand_logo_url()): ?>
            <form method="post" action="app.php" style="margin-top: var(--space-3);">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="logo">
                <input type="hidden" name="remove" value="1">
                <button type="submit" class="btn btn-danger" onclick="return confirm('Remove the logo?');">Remove logo</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="panel">
    <div class="panel-head">Browser tab icon</div>
    <div class="panel-body">
        <p>
            <img src="<?= e(get_setting('brand_favicon') ? image_url(get_setting('brand_favicon')) : url('assets/img/favicon.svg')) ?>"
                alt="Current icon" width="32" height="32">
            <span class="hint"><?= get_setting('brand_favicon') ? 'Your icon.' : 'The default icon.' ?></span>
        </p>

        <form method="post" action="app.php" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="favicon">
            <div class="form-group">
                <label class="form-label" for="a-icon">Upload an icon</label>
                <input type="file" id="a-icon" name="image" class="form-control" accept=".png,.ico" required>
                <p class="hint">A square PNG or ICO, up to 1 MB. 64 by 64 pixels or larger.</p>
            </div>
            <div class="row">
                <button type="submit" class="btn btn-primary">Save icon</button>
            </div>
        </form>

        <?php if (get_setting('brand_favicon')): ?>
            <form method="post" action="app.php" style="margin-top: var(--space-3);">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="favicon">
                <input type="hidden" name="remove" value="1">
                <button type="submit" class="btn btn-danger" onclick="return confirm('Go back to the default icon?');">Remove icon</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="panel" id="maintenance">
    <div class="panel-head">Maintenance mode</div>
    <div class="panel-body">
        <?php if ($maintenance): ?>
            <div class="notice notice-warn">Maintenance mode is on. Only a super admin can use the app.</div>
        <?php elseif ($inProgress > 0): ?>
            <div class="notice notice-warn">
                <?= $inProgress ?> student<?= $inProgress === 1 ? ' is' : 's are' ?> in the middle of a test right now.
                Switching this on stops their answers being saved, and their clock keeps running.
            </div>
        <?php endif; ?>

        <form method="post" action="app.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="maintenance">

            <div class="form-group">
                <label style="display: flex; align-items: center; gap: 8px; font-weight: 600;">
                    <input type="checkbox" name="maintenance_mode" value="1" <?= $maintenance ? 'checked' : '' ?>>
                    Close the app to everyone except super admins
                </label>
                <p class="hint">
                    Students and other staff see the message below instead of the app. The sign-in page stays
                    open so you can get back in, and publishing to this server keeps working.
                </p>
            </div>

            <div class="form-group">
                <label class="form-label" for="a-msg">Message shown while closed</label>
                <textarea id="a-msg" name="maintenance_message" class="form-control" rows="2" maxlength="500"
                    placeholder="We are making some changes. Please come back in a little while."><?= e($s['maintenance_message'] ?? '') ?></textarea>
            </div>

            <div class="row">
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
