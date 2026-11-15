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
// The window a refused form came from opens again with what was typed.
$failed = $errors ? match ((string)($_POST['action'] ?? '')) {
    'details' => 'details', 'logo' => 'logo', 'favicon' => 'icon', 'maintenance' => 'maintenance', default => '',
} : '';
$v = static fn(string $k): string => (string)($_POST[$k] ?? ($s[$k] ?? ''));
$show = static fn(string $val): string => $val !== '' ? e($val) : '<span class="is-empty">Not set</span>';
$favicon = get_setting('brand_favicon') ? image_url(get_setting('brand_favicon')) : url('assets/img/favicon.svg');
$ico = static fn(string $p): string => '<span class="ps-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $p . '</svg></span>';

$pageTitle = 'App details';
$area      = AREA_SUPER;
$navKey    = 'super-app';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';
?>
<?= pp_assets() ?>
<style>
    .ap-brand { display: flex; align-items: center; gap: var(--space-4); flex-wrap: wrap; padding: var(--space-5); margin-bottom: var(--space-4); border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface-raised); box-shadow: var(--shadow-sm); }
    .ap-mark { display: grid; place-items: center; min-width: 64px; height: 64px; padding: 0 12px; border-radius: 16px; background: var(--accent-soft); color: var(--accent); font-weight: 800; font-size: 22px; }
    .ap-mark img { max-height: 48px; max-width: 220px; display: block; }
    .ap-brand .grow { flex: 1; min-width: 220px; }
    .ap-brand h2 { margin: 0; font-size: 22px; }
    .ap-brand p { margin: 4px 0 0; color: var(--text-secondary); }
    .ap-tab { display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px; border: 1px solid var(--border); border-radius: 10px 10px 0 0; background: var(--surface-sunken); font-size: 13px; color: var(--text-secondary); max-width: 260px; }
    .ap-tab img { width: 16px; height: 16px; }
    .ap-tab span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .ap-pic { display: grid; place-items: center; height: 96px; border: 1px dashed var(--border-strong); border-radius: var(--radius); background: var(--surface-sunken); margin-bottom: var(--space-2); }
    .ap-pic img { max-height: 64px; max-width: 90%; }
    .ap-pic.is-icon img { width: 48px; height: 48px; }
    .ap-status { display: flex; align-items: center; gap: var(--space-3); padding: var(--space-3) var(--space-4); border-radius: var(--radius); margin-bottom: var(--space-3); }
    .ap-status.is-open { background: var(--state-success-soft); color: var(--state-success); }
    .ap-status.is-closed { background: var(--state-warning-soft); color: var(--state-warning); }
    .ap-status b { font-size: 18px; }
    .ap-switch { display: flex; align-items: flex-start; gap: var(--space-3); cursor: pointer; margin: 0; font-weight: 400; }
    .ap-switch input { margin-top: 4px; width: 18px; height: 18px; }
    .ap-switch b { display: block; color: var(--text-primary); }
    .ap-switch small { display: block; color: var(--text-muted); font-size: 13px; }
    .ap-sec { margin: 0; font-size: 13px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--text-muted); }
</style>

<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<div class="ap-brand">
    <span class="ap-mark"><?php if (brand_logo_url()): ?><img src="<?= e(brand_logo_url()) ?>" alt="Logo"><?php else: ?><?= e(brand_short()) ?><?php endif; ?></span>
    <div class="grow">
        <h2><?= e(brand_name()) ?></h2>
        <p><?= ($s['brand_tagline'] ?? '') !== '' ? e((string)$s['brand_tagline']) : 'No tagline yet.' ?></p>
    </div>
    <span class="ap-tab" title="How the browser tab looks"><img src="<?= e($favicon) ?>" alt=""><span><?= e(brand_name()) ?></span></span>
    <?= pp_button('details', 'Edit details', 'btn btn-primary') ?>
</div>

<div class="ps-cards">
    <section class="ps-card">
        <div class="ps-card-head"><?= $ico('<path d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-6h6v6"/>') ?><div class="grow"><h3>Institute</h3><p>Shown on every page, the browser tab and printed reports.</p></div></div>
        <div class="ps-card-body"><dl class="ps-dl">
            <dt>Name</dt><dd><?= e(brand_name()) ?></dd>
            <dt>Short form</dt><dd><?= $show(brand_short()) ?></dd>
            <dt>Tagline</dt><dd><?= $show((string)($s['brand_tagline'] ?? '')) ?></dd>
        </dl></div>
        <div class="ps-card-foot"><span class="grow"></span><?= pp_button('details', 'Edit', 'btn btn-sm') ?></div>
    </section>

    <section class="ps-card">
        <div class="ps-card-head"><?= $ico('<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2z"/>') ?><div class="grow"><h3>Contact</h3><p>The Call, WhatsApp and Email buttons on the homepage. An empty one hides its button.</p></div></div>
        <div class="ps-card-body"><dl class="ps-dl">
            <dt>Phone</dt><dd><?= $show((string)($s['contact_phone'] ?? '')) ?></dd>
            <dt>Email</dt><dd><?= $show((string)($s['contact_email'] ?? '')) ?></dd>
            <dt>WhatsApp</dt><dd><?= ($s['contact_whatsapp'] ?? '') !== '' ? '+' . e((string)$s['contact_whatsapp']) : '<span class="is-empty">Not set</span>' ?></dd>
        </dl></div>
        <div class="ps-card-foot"><span class="grow"></span><?= pp_button('details', 'Edit', 'btn btn-sm') ?></div>
    </section>

    <section class="ps-card">
        <div class="ps-card-head"><?= $ico('<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>') ?><div class="grow"><h3>Privacy (DPDP Act)</h3><p>Named in the <a href="<?= e(url('privacy.php')) ?>" target="_blank" rel="noopener">Privacy Policy</a> and Terms.</p></div></div>
        <div class="ps-card-body"><dl class="ps-dl">
            <dt>Grievance Officer</dt><dd><?= $show((string)($s['grievance_name'] ?? '')) ?></dd>
            <dt>Their email</dt><dd><?= ($s['grievance_email'] ?? '') !== '' ? e((string)$s['grievance_email']) : '<span class="is-empty">The contact email</span>' ?></dd>
            <dt>Their phone</dt><dd><?= ($s['grievance_phone'] ?? '') !== '' ? e((string)$s['grievance_phone']) : '<span class="is-empty">The contact phone</span>' ?></dd>
            <dt>Postal address</dt><dd><?= $show((string)($s['legal_address'] ?? '')) ?></dd>
        </dl></div>
        <div class="ps-card-foot"><?php if (($s['grievance_name'] ?? '') === ''): ?><span class="grow ps-state is-warn"><i></i>The law asks for a named officer</span><?php else: ?><span class="grow"></span><?php endif; ?><?= pp_button('details', 'Edit', 'btn btn-sm') ?></div>
    </section>

    <section class="ps-card">
        <div class="ps-card-head"><?= $ico('<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-5-5L5 21"/>') ?><div class="grow"><h3>Logo</h3><p>Shown about 40 pixels tall. Without one, the name is shown.</p></div></div>
        <div class="ps-card-body">
            <div class="ap-pic"><?php if (brand_logo_url()): ?><img src="<?= e(brand_logo_url()) ?>" alt="Current logo"><?php else: ?><span class="hint">No logo yet</span><?php endif; ?></div>
        </div>
        <div class="ps-card-foot">
            <span class="grow"></span>
            <?php if (brand_logo_url()): ?>
                <form method="post" action="app.php" data-confirm="Remove the logo? The name is shown in its place." style="margin: 0;">
                    <?= csrf_field() ?><input type="hidden" name="action" value="logo"><input type="hidden" name="remove" value="1">
                    <button type="submit" class="btn btn-sm">Remove</button>
                </form>
            <?php endif; ?>
            <?= pp_button('logo', brand_logo_url() ? 'Replace' : 'Upload', 'btn btn-sm btn-primary') ?>
        </div>
    </section>

    <section class="ps-card">
        <div class="ps-card-head"><?= $ico('<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18"/>') ?><div class="grow"><h3>Browser tab icon</h3><p>The small picture in the browser tab and bookmarks.</p></div></div>
        <div class="ps-card-body">
            <div class="ap-pic is-icon"><img src="<?= e($favicon) ?>" alt="Current icon"></div>
            <span class="hint"><?= get_setting('brand_favicon') ? 'Your icon.' : 'The default icon.' ?></span>
        </div>
        <div class="ps-card-foot">
            <span class="grow"></span>
            <?php if (get_setting('brand_favicon')): ?>
                <form method="post" action="app.php" data-confirm="Go back to the default icon?" style="margin: 0;">
                    <?= csrf_field() ?><input type="hidden" name="action" value="favicon"><input type="hidden" name="remove" value="1">
                    <button type="submit" class="btn btn-sm">Remove</button>
                </form>
            <?php endif; ?>
            <?= pp_button('icon', get_setting('brand_favicon') ? 'Replace' : 'Upload', 'btn btn-sm btn-primary') ?>
        </div>
    </section>

    <section class="ps-card" id="maintenance">
        <div class="ps-card-head"><?= $ico('<path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.5 2.5-2.8-.7-.7-2.8z"/>') ?><div class="grow"><h3>Maintenance mode</h3><p>Close the app to everyone except super admins.</p></div></div>
        <div class="ps-card-body">
            <div class="ap-status <?= $maintenance ? 'is-closed' : 'is-open' ?>"><b><?= $maintenance ? 'Closed' : 'Open' ?></b><span><?= $maintenance ? 'Only a super admin can use the app.' : 'Everyone can use the app.' ?></span></div>
            <?php if (!$maintenance && $inProgress > 0): ?><p class="hint" style="margin: 0;"><?= $inProgress ?> <?= $inProgress === 1 ? 'student is' : 'students are' ?> in a test now.</p><?php endif; ?>
            <?php if ($maintenance && ($s['maintenance_message'] ?? '') !== ''): ?><p class="hint" style="margin: 0;">"<?= e((string)$s['maintenance_message']) ?>"</p><?php endif; ?>
        </div>
        <div class="ps-card-foot"><span class="grow"></span><?= pp_button('maintenance', $maintenance ? 'Open the site' : 'Close the site', 'btn btn-sm' . ($maintenance ? ' btn-primary' : '')) ?></div>
    </section>
</div>

<?= pp_open('details', 'App details', 'The name, contact and privacy details every visitor sees.', $failed === 'details', 'wide') ?>
<form method="post" action="app.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="details">
    <div class="pp-body">
        <p class="ap-sec">Institute</p>
        <div class="pp-grid" style="grid-template-columns: minmax(0, 3fr) minmax(120px, 1fr);">
            <div class="form-group">
                <label class="form-label" for="a-name">Institute name</label>
                <input type="text" id="a-name" name="institute_name" class="form-control" maxlength="120" required value="<?= e($_POST['institute_name'] ?? brand_name()) ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="a-short">Short form</label>
                <input type="text" id="a-short" name="brand_short" class="form-control" maxlength="4" value="<?= e($_POST['brand_short'] ?? brand_short()) ?>">
                <span class="pp-sub">Up to four letters.</span>
            </div>
        </div>
        <div class="form-group">
            <label class="form-label" for="a-tag">Tagline</label>
            <input type="text" id="a-tag" name="brand_tagline" class="form-control" maxlength="160" value="<?= e($v('brand_tagline')) ?>">
            <span class="pp-sub">Optional. One line under the name on the welcome and sign-in pages.</span>
        </div>
        <p class="ap-sec">Contact</p>
        <div class="pp-grid">
            <div class="form-group"><label class="form-label" for="a-phone">Phone</label><input type="text" id="a-phone" name="contact_phone" class="form-control" maxlength="40" value="<?= e($v('contact_phone')) ?>"></div>
            <div class="form-group"><label class="form-label" for="a-email">Email</label><input type="email" id="a-email" name="contact_email" class="form-control" maxlength="160" value="<?= e($v('contact_email')) ?>"></div>
            <div class="form-group"><label class="form-label" for="a-wa">WhatsApp</label><input type="tel" id="a-wa" name="contact_whatsapp" class="form-control" maxlength="20" placeholder="91 98765 43210" value="<?= e($v('contact_whatsapp')) ?>"><span class="pp-sub">With the country code; ten digits are taken as Indian.</span></div>
        </div>
        <p class="ap-sec">Privacy (DPDP Act)</p>
        <div class="pp-grid">
            <div class="form-group"><label class="form-label" for="a-gname">Grievance Officer's name</label><input type="text" id="a-gname" name="grievance_name" class="form-control" maxlength="120" value="<?= e($v('grievance_name')) ?>"></div>
            <div class="form-group"><label class="form-label" for="a-gemail">Their email</label><input type="email" id="a-gemail" name="grievance_email" class="form-control" maxlength="160" value="<?= e($v('grievance_email')) ?>"></div>
            <div class="form-group"><label class="form-label" for="a-gphone">Their phone</label><input type="text" id="a-gphone" name="grievance_phone" class="form-control" maxlength="40" value="<?= e($v('grievance_phone')) ?>"></div>
        </div>
        <div class="form-group">
            <label class="form-label" for="a-addr">Institute's postal address</label>
            <input type="text" id="a-addr" name="legal_address" class="form-control" maxlength="300" value="<?= e($v('legal_address')) ?>">
            <span class="pp-sub">Where the officer's email or phone is empty, the contact email and phone are used.</span>
        </div>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save details</button></div>
</form>
<?= pp_close() ?>

<?= pp_open('logo', brand_logo_url() ? 'Replace the logo' : 'Upload a logo', 'PNG, JPG, GIF or WEBP, up to 1 MB.', $failed === 'logo', 'small') ?>
<form method="post" action="app.php" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="logo">
    <div class="pp-body">
        <div class="form-group">
            <label class="form-label" for="a-logo">Logo</label>
            <input type="file" id="a-logo" name="image" class="form-control" accept=".png,.jpg,.jpeg,.gif,.webp" required>
            <span class="pp-sub">A wide image with a transparent background works best.</span>
        </div>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save logo</button></div>
</form>
<?= pp_close() ?>

<?= pp_open('icon', get_setting('brand_favicon') ? 'Replace the icon' : 'Upload an icon', 'A square PNG or ICO, up to 1 MB, 64 by 64 pixels or larger.', $failed === 'icon', 'small') ?>
<form method="post" action="app.php" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="favicon">
    <div class="pp-body">
        <div class="form-group">
            <label class="form-label" for="a-icon">Icon</label>
            <input type="file" id="a-icon" name="image" class="form-control" accept=".png,.ico" required>
            <span class="pp-sub">Browsers keep the old one for a while; a hard refresh shows the new one.</span>
        </div>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save icon</button></div>
</form>
<?= pp_close() ?>

<?= pp_open('maintenance', 'Maintenance mode', 'Students and other staff see your message instead of the app.', $failed === 'maintenance') ?>
<form method="post" action="app.php">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="maintenance">
    <div class="pp-body">
        <?php if (!$maintenance && $inProgress > 0): ?>
            <div class="pp-warn"><?= $inProgress ?> <?= $inProgress === 1 ? 'student is' : 'students are' ?> in the middle of a test right now. Closing the site stops their answers being saved, and their clock keeps running.</div>
        <?php endif; ?>
        <label class="ap-switch">
            <input type="checkbox" name="maintenance_mode" value="1"<?= $maintenance ? ' checked' : '' ?>>
            <span><b>Close the app to everyone except super admins</b><small>The super admin sign-in stays open so you can get back in, and publishing to this server keeps working.</small></span>
        </label>
        <div class="form-group">
            <label class="form-label" for="a-msg">Message shown while closed</label>
            <textarea id="a-msg" name="maintenance_message" class="form-control" rows="3" maxlength="500" placeholder="We are making some changes. Please come back in a little while."><?= e((string)($s['maintenance_message'] ?? '')) ?></textarea>
        </div>
    </div>
    <div class="pp-foot"><?= pp_cancel() ?><button type="submit" class="btn btn-primary">Save</button></div>
</form>
<?= pp_close() ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
