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

        if ($action === 'notes') {
            $on = !empty($_POST['notes_enabled']);
            Notes::setEnabled($on);
            flash($on
                ? 'Notes are on. Institute students and paid plans see them under Notes.'
                : 'Notes are off. Students no longer see them; nothing uploaded is lost.', $on ? 'success' : 'warn');
            redirect('super/app.php#features');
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
// The window a refused form came from opens again with what was typed, on its own tab.
$failed = $errors ? match ((string)($_POST['action'] ?? '')) {
    'details' => 'details', 'logo' => 'logo', 'favicon' => 'icon', 'maintenance' => 'maintenance', default => '',
} : '';
$openTab = match ($failed) { 'logo', 'icon' => 'branding', 'maintenance' => 'maintenance', default => 'general' };
$v = static fn(string $k): string => (string)($_POST[$k] ?? ($s[$k] ?? ''));
$show = static fn(string $val, string $empty = 'Not set'): string => $val !== '' ? e($val) : '<span class="is-empty">' . e($empty) . '</span>';
$favicon = get_setting('brand_favicon') ? image_url(get_setting('brand_favicon')) : url('assets/img/favicon.svg');
$officerMissing = ($s['grievance_name'] ?? '') === '';
$notesOn = Notes::enabled();
$notesTotals = Notes::totals();
$icon = static fn(string $p): string => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
$pen = $icon('<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>');
$upload = $icon('<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M17 8l-5-5-5 5M12 3v12"/>');

$pageTitle = 'App details';
$area      = AREA_SUPER;
$navKey    = 'super-app';
require __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/popup.php';
?>
<?= pp_assets() ?>
<style>
    .ad-brand { display: flex; align-items: center; gap: 16px; }
    .ad-mark { display: grid; place-items: center; min-width: 56px; height: 56px; padding: 0 10px; border-radius: 12px; border: 1px solid var(--border); background: var(--surface-sunken); font-weight: 800; font-size: 20px; }
    .ad-mark img { max-height: 40px; max-width: 200px; display: block; }
    .ad-tabchip { display: inline-flex; align-items: center; gap: 8px; height: 32px; padding: 0 12px; border: 1px solid var(--border); border-bottom: 0; border-radius: 8px 8px 0 0; background: var(--surface-sunken); font-size: 13px; color: var(--text-secondary); max-width: 260px; }
    .ad-tabchip img { width: 16px; height: 16px; }
    .ad-tabchip span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .ad-pic { display: grid; place-items: center; height: 140px; border: 1px dashed var(--border); border-radius: 8px; background: var(--surface-sunken); }
    .ad-pic img { max-height: 72px; max-width: 80%; }
    .ad-pic.is-icon img { width: 56px; height: 56px; }
    .ad-pic span { font-size: 13px; color: var(--text-muted); }
    .ad-status { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 16px; border: 1px solid var(--border); border-radius: 8px; }
    .ad-status b { display: block; font-size: 15px; font-weight: 600; }
    .ad-status small { display: block; font-size: 13px; color: var(--text-muted); margin-top: 2px; }
    .ad-quote { margin: 16px 0 0; padding: 12px 16px; border-left: 2px solid var(--border); color: var(--text-secondary); font-size: 14px; font-style: italic; }
</style>

<div class="ui">
    <div class="ui-head">
        <div class="ad-brand">
            <span class="ad-mark"><?php if (brand_logo_url()): ?><img src="<?= e(brand_logo_url()) ?>" alt="Logo"><?php else: ?><?= e(brand_short()) ?><?php endif; ?></span>
            <div>
                <h1><?= e(brand_name()) ?></h1>
                <p><?= ($s['brand_tagline'] ?? '') !== '' ? e((string)$s['brand_tagline']) : 'The name, look and contact details every visitor sees.' ?></p>
            </div>
        </div>
        <div class="ui-head-actions">
            <span class="ui-badge <?= $maintenance ? 'ui-badge-warning' : 'ui-badge-success' ?>"><span class="dot"></span><?= $maintenance ? 'Closed for maintenance' : 'Site open' ?></span>
            <a class="ui-btn ui-btn-outline" href="<?= e(url('')) ?>" target="_blank" rel="noopener">View site</a>
        </div>
    </div>

    <?php foreach ($errors as $err): ?>
        <div class="ui-alert ui-alert-destructive" style="margin-bottom: 20px;" role="alert"><?= $icon('<circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/>') ?><div><b>Not saved</b><?= e($err) ?></div></div>
    <?php endforeach; ?>

    <div class="ui-tabs" id="ad-tabs" data-open="<?= e($openTab) ?>">
        <div class="ui-tabs-list" role="tablist" aria-label="App details">
            <?php foreach (['general' => 'General', 'branding' => 'Branding', 'contact' => 'Contact', 'privacy' => 'Privacy', 'features' => 'Features', 'maintenance' => 'Maintenance'] as $k => $label): ?>
                <a class="ui-tab" role="tab" id="t-<?= $k ?>" href="#<?= $k ?>" aria-controls="p-<?= $k ?>" aria-selected="<?= $k === $openTab ? 'true' : 'false' ?>"><?= e($label) ?><?= $k === 'privacy' && $officerMissing ? ' <span class="ui-badge ui-badge-warning" style="height: 18px; margin-left: 6px; padding: 0 6px;">!</span>' : '' ?></a>
            <?php endforeach; ?>
        </div>

        <section class="ui-tab-panel" id="p-general" role="tabpanel" aria-labelledby="t-general">
            <div class="ui-card">
                <div class="ui-card-header"><div><h2 class="ui-card-title">Institute</h2><p class="ui-card-desc">Shown on every page, in the browser tab and on printed reports.</p></div></div>
                <div class="ui-card-content">
                    <dl class="ui-rows">
                        <div class="ui-row"><dt>Name</dt><dd><?= e(brand_name()) ?></dd></div>
                        <div class="ui-row"><dt>Short form</dt><dd><?= $show(brand_short()) ?><p class="ui-hint">For the collapsed sidebar.</p></dd></div>
                        <div class="ui-row"><dt>Tagline</dt><dd><?= $show((string)($s['brand_tagline'] ?? '')) ?><p class="ui-hint">One line under the name on the welcome and sign-in pages.</p></dd></div>
                    </dl>
                </div>
                <div class="ui-card-footer"><p class="ui-hint">The same window edits the contact and privacy details.</p><?= pp_button('details', 'Edit details', 'ui-btn ui-btn-sm', $pen) ?></div>
            </div>
        </section>

        <section class="ui-tab-panel" id="p-branding" role="tabpanel" aria-labelledby="t-branding">
            <div class="ui-grid-2">
                <div class="ui-card">
                    <div class="ui-card-header"><div><h2 class="ui-card-title">Logo</h2><p class="ui-card-desc">Shown about 40 pixels tall. Without one, the name is shown.</p></div></div>
                    <div class="ui-card-content"><div class="ad-pic"><?php if (brand_logo_url()): ?><img src="<?= e(brand_logo_url()) ?>" alt="Current logo"><?php else: ?><span>No logo yet</span><?php endif; ?></div></div>
                    <div class="ui-card-footer">
                        <?php if (brand_logo_url()): ?>
                            <form method="post" action="app.php" data-confirm="Remove the logo? The name is shown in its place." style="margin: 0;">
                                <?= csrf_field() ?><input type="hidden" name="action" value="logo"><input type="hidden" name="remove" value="1">
                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-destructive-outline">Remove</button>
                            </form>
                        <?php else: ?><span></span><?php endif; ?>
                        <?= pp_button('logo', brand_logo_url() ? 'Replace' : 'Upload logo', 'ui-btn ui-btn-sm', $upload) ?>
                    </div>
                </div>
                <div class="ui-card">
                    <div class="ui-card-header"><div><h2 class="ui-card-title">Browser tab icon</h2><p class="ui-card-desc">The small picture in the browser tab and bookmarks.</p></div><span class="ui-badge ui-badge-secondary"><?= get_setting('brand_favicon') ? 'Yours' : 'Default' ?></span></div>
                    <div class="ui-card-content">
                        <div class="ad-pic is-icon"><img src="<?= e($favicon) ?>" alt="Current icon"></div>
                        <div style="margin-top: 12px;"><span class="ad-tabchip"><img src="<?= e($favicon) ?>" alt=""><span><?= e(brand_name()) ?></span></span></div>
                    </div>
                    <div class="ui-card-footer">
                        <?php if (get_setting('brand_favicon')): ?>
                            <form method="post" action="app.php" data-confirm="Go back to the default icon?" style="margin: 0;">
                                <?= csrf_field() ?><input type="hidden" name="action" value="favicon"><input type="hidden" name="remove" value="1">
                                <button type="submit" class="ui-btn ui-btn-sm ui-btn-destructive-outline">Remove</button>
                            </form>
                        <?php else: ?><span></span><?php endif; ?>
                        <?= pp_button('icon', get_setting('brand_favicon') ? 'Replace' : 'Upload icon', 'ui-btn ui-btn-sm', $upload) ?>
                    </div>
                </div>
            </div>
        </section>

        <section class="ui-tab-panel" id="p-contact" role="tabpanel" aria-labelledby="t-contact">
            <div class="ui-card">
                <div class="ui-card-header"><div><h2 class="ui-card-title">Contact</h2><p class="ui-card-desc">The Call, WhatsApp and Email buttons on the homepage. An empty one hides its button.</p></div></div>
                <div class="ui-card-content">
                    <dl class="ui-rows">
                        <div class="ui-row"><dt>Phone</dt><dd><?= $show((string)($s['contact_phone'] ?? '')) ?></dd></div>
                        <div class="ui-row"><dt>Email</dt><dd><?= $show((string)($s['contact_email'] ?? '')) ?></dd></div>
                        <div class="ui-row"><dt>WhatsApp</dt><dd><?= ($s['contact_whatsapp'] ?? '') !== '' ? '+' . e((string)$s['contact_whatsapp']) : '<span class="is-empty">Not set</span>' ?></dd></div>
                    </dl>
                </div>
                <div class="ui-card-footer"><p class="ui-hint">Phone and email also appear on the student welcome page.</p><?= pp_button('details', 'Edit details', 'ui-btn ui-btn-sm', $pen) ?></div>
            </div>
        </section>

        <section class="ui-tab-panel" id="p-privacy" role="tabpanel" aria-labelledby="t-privacy">
            <div class="ui-grid">
                <?php if ($officerMissing): ?>
                    <div class="ui-alert ui-alert-warning"><?= $icon('<path d="M12 3l10 18H2z"/><path d="M12 10v4M12 17h.01"/>') ?><div><b>No Grievance Officer named</b>The DPDP Act asks for a person students and parents can complain to about their data.</div></div>
                <?php endif; ?>
                <div class="ui-card">
                    <div class="ui-card-header"><div><h2 class="ui-card-title">Privacy (DPDP Act)</h2><p class="ui-card-desc">Named in the <a href="<?= e(url('privacy.php')) ?>" target="_blank" rel="noopener">Privacy Policy</a> and the Terms.</p></div></div>
                    <div class="ui-card-content">
                        <dl class="ui-rows">
                            <div class="ui-row"><dt>Grievance Officer</dt><dd><?= $show((string)($s['grievance_name'] ?? '')) ?></dd></div>
                            <div class="ui-row"><dt>Their email</dt><dd><?= $show((string)($s['grievance_email'] ?? ''), 'The contact email') ?></dd></div>
                            <div class="ui-row"><dt>Their phone</dt><dd><?= $show((string)($s['grievance_phone'] ?? ''), 'The contact phone') ?></dd></div>
                            <div class="ui-row"><dt>Postal address</dt><dd><?= $show((string)($s['legal_address'] ?? '')) ?></dd></div>
                        </dl>
                    </div>
                    <div class="ui-card-footer"><p class="ui-hint">Where the officer's email or phone is empty, the contact ones are used.</p><?= pp_button('details', 'Edit details', 'ui-btn ui-btn-sm', $pen) ?></div>
                </div>
            </div>
        </section>

        <section class="ui-tab-panel" id="p-features" role="tabpanel" aria-labelledby="t-features">
            <div class="ui-card">
                <div class="ui-card-header"><div><h2 class="ui-card-title">Study notes</h2><p class="ui-card-desc">Notes that editors and admins upload under Notes. PDFs open on the site; other files download.</p></div></div>
                <div class="ui-card-content">
                    <div class="ad-status">
                        <div><b><?= $notesOn ? 'Students see notes' : 'Students do not see notes' ?></b><small><?= $notesOn ? 'Institute students and paid plans, as set on Feature access.' : 'Staff can still upload and arrange them.' ?></small></div>
                        <span class="ui-badge <?= $notesOn ? 'ui-badge-success' : 'ui-badge-secondary' ?>"><span class="dot"></span><?= $notesOn ? 'On' : 'Off' ?></span>
                    </div>
                    <dl class="ui-rows" style="margin-top: 12px;">
                        <div class="ui-row"><dt>Notes uploaded</dt><dd><?= number_format($notesTotals['notes']) ?> (<?= number_format($notesTotals['on']) ?> shown)</dd></div>
                        <div class="ui-row"><dt>Space used</dt><dd><?= e(Notes::size($notesTotals['bytes'])) ?></dd></div>
                        <div class="ui-row"><dt>Largest file</dt><dd><?= e(Notes::size(Notes::maxBytes())) ?><p class="ui-hint">The smaller of the app's 25 MB and this server's upload limit.</p></dd></div>
                    </dl>
                </div>
                <div class="ui-card-footer"><p class="ui-hint">Who sees them: <a href="<?= e(url('admin/access.php')) ?>">Feature access</a>, the Study notes line.</p><?= pp_button('notes', $notesOn ? 'Switch off' : 'Switch on', 'ui-btn ui-btn-sm' . ($notesOn ? ' ui-btn-outline' : '')) ?></div>
            </div>
        </section>

        <section class="ui-tab-panel" id="p-maintenance" role="tabpanel" aria-labelledby="t-maintenance">
            <div class="ui-card">
                <div class="ui-card-header"><div><h2 class="ui-card-title">Maintenance mode</h2><p class="ui-card-desc">Close the app to everyone except super admins, for example during an update.</p></div></div>
                <div class="ui-card-content">
                    <div class="ad-status">
                        <div><b><?= $maintenance ? 'The site is closed' : 'The site is open' ?></b><small><?= $maintenance ? 'Students and other staff see your message.' : 'Everyone can use the app.' ?></small></div>
                        <span class="ui-badge <?= $maintenance ? 'ui-badge-warning' : 'ui-badge-success' ?>"><span class="dot"></span><?= $maintenance ? 'Closed' : 'Open' ?></span>
                    </div>
                    <?php if (!$maintenance && $inProgress > 0): ?><p class="ui-hint" style="margin-top: 12px;"><?= $inProgress ?> <?= $inProgress === 1 ? 'student is' : 'students are' ?> in the middle of a test now.</p><?php endif; ?>
                    <?php if (($s['maintenance_message'] ?? '') !== ''): ?><p class="ad-quote">"<?= e((string)$s['maintenance_message']) ?>"</p><?php endif; ?>
                </div>
                <div class="ui-card-footer"><p class="ui-hint">The super admin sign-in stays open while closed.</p><?= pp_button('maintenance', $maintenance ? 'Open the site' : 'Close the site', 'ui-btn ui-btn-sm' . ($maintenance ? '' : ' ui-btn-outline')) ?></div>
            </div>
        </section>
    </div>

    <?= pp_open('details', 'Edit details', 'The name, contact and privacy details every visitor sees.', $failed === 'details', 'wide') ?>
    <form method="post" action="app.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="details">
        <div class="pp-body ui-fields">
            <p class="ui-legend">Institute</p>
            <div class="ui-fields-2" style="grid-template-columns: minmax(0, 3fr) minmax(120px, 1fr);">
                <div class="ui-field"><label class="ui-label" for="a-name">Institute name</label><input type="text" id="a-name" name="institute_name" class="ui-input" maxlength="120" required value="<?= e($_POST['institute_name'] ?? brand_name()) ?>"></div>
                <div class="ui-field"><label class="ui-label" for="a-short">Short form</label><input type="text" id="a-short" name="brand_short" class="ui-input" maxlength="4" value="<?= e($_POST['brand_short'] ?? brand_short()) ?>"><p class="ui-hint">Up to four letters.</p></div>
            </div>
            <div class="ui-field"><label class="ui-label" for="a-tag">Tagline</label><input type="text" id="a-tag" name="brand_tagline" class="ui-input" maxlength="160" value="<?= e($v('brand_tagline')) ?>" placeholder="Optional"></div>
            <hr class="ui-separator">
            <p class="ui-legend">Contact</p>
            <div class="ui-fields-2">
                <div class="ui-field"><label class="ui-label" for="a-phone">Phone</label><input type="text" id="a-phone" name="contact_phone" class="ui-input" maxlength="40" value="<?= e($v('contact_phone')) ?>"></div>
                <div class="ui-field"><label class="ui-label" for="a-email">Email</label><input type="email" id="a-email" name="contact_email" class="ui-input" maxlength="160" value="<?= e($v('contact_email')) ?>"></div>
                <div class="ui-field"><label class="ui-label" for="a-wa">WhatsApp</label><input type="tel" id="a-wa" name="contact_whatsapp" class="ui-input" maxlength="20" placeholder="91 98765 43210" value="<?= e($v('contact_whatsapp')) ?>"><p class="ui-hint">With the country code.</p></div>
            </div>
            <hr class="ui-separator">
            <p class="ui-legend">Privacy (DPDP Act)</p>
            <div class="ui-fields-2">
                <div class="ui-field"><label class="ui-label" for="a-gname">Grievance Officer</label><input type="text" id="a-gname" name="grievance_name" class="ui-input" maxlength="120" value="<?= e($v('grievance_name')) ?>"></div>
                <div class="ui-field"><label class="ui-label" for="a-gemail">Their email</label><input type="email" id="a-gemail" name="grievance_email" class="ui-input" maxlength="160" value="<?= e($v('grievance_email')) ?>"></div>
                <div class="ui-field"><label class="ui-label" for="a-gphone">Their phone</label><input type="text" id="a-gphone" name="grievance_phone" class="ui-input" maxlength="40" value="<?= e($v('grievance_phone')) ?>"></div>
            </div>
            <div class="ui-field"><label class="ui-label" for="a-addr">Institute's postal address</label><input type="text" id="a-addr" name="legal_address" class="ui-input" maxlength="300" value="<?= e($v('legal_address')) ?>"></div>
        </div>
        <div class="pp-foot"><a class="ui-btn ui-btn-outline pp-close" href="app.php">Cancel</a><button type="submit" class="ui-btn">Save changes</button></div>
    </form>
    <?= pp_close() ?>

    <?= pp_open('logo', brand_logo_url() ? 'Replace the logo' : 'Upload a logo', 'PNG, JPG, GIF or WEBP, up to 1 MB. A wide image with a transparent background works best.', $failed === 'logo', 'small') ?>
    <form method="post" action="app.php" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="logo">
        <div class="pp-body ui-fields"><div class="ui-field"><label class="ui-label" for="a-logo">Picture</label><input type="file" id="a-logo" name="image" class="ui-input" accept=".png,.jpg,.jpeg,.gif,.webp" required></div></div>
        <div class="pp-foot"><a class="ui-btn ui-btn-outline pp-close" href="app.php">Cancel</a><button type="submit" class="ui-btn">Save logo</button></div>
    </form>
    <?= pp_close() ?>

    <?= pp_open('icon', get_setting('brand_favicon') ? 'Replace the icon' : 'Upload an icon', 'A square PNG or ICO, up to 1 MB, 64 by 64 pixels or larger.', $failed === 'icon', 'small') ?>
    <form method="post" action="app.php" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="favicon">
        <div class="pp-body ui-fields"><div class="ui-field"><label class="ui-label" for="a-icon">Picture</label><input type="file" id="a-icon" name="image" class="ui-input" accept=".png,.ico" required><p class="ui-hint">Browsers keep the old one for a while; a hard refresh shows the new one.</p></div></div>
        <div class="pp-foot"><a class="ui-btn ui-btn-outline pp-close" href="app.php">Cancel</a><button type="submit" class="ui-btn">Save icon</button></div>
    </form>
    <?= pp_close() ?>

    <?= pp_open('notes', 'Study notes', 'Whether students see the notes staff upload.', false, 'small') ?>
    <form method="post" action="app.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="notes">
        <div class="pp-body ui-fields">
            <label class="ui-switch-row">
                <span><b>Show notes to students</b><small>Off hides the Notes page and every file from students. Nothing uploaded is deleted.</small></span>
                <span class="ui-switch"><input type="checkbox" name="notes_enabled" value="1"<?= $notesOn ? ' checked' : '' ?>><span class="track" aria-hidden="true"></span></span>
            </label>
        </div>
        <div class="pp-foot"><a class="ui-btn ui-btn-outline pp-close" href="app.php#features">Cancel</a><button type="submit" class="ui-btn">Save</button></div>
    </form>
    <?= pp_close() ?>

    <?= pp_open('maintenance', 'Maintenance mode', 'Students and other staff see your message instead of the app.', $failed === 'maintenance') ?>
    <form method="post" action="app.php">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="maintenance">
        <div class="pp-body ui-fields">
            <?php if (!$maintenance && $inProgress > 0): ?>
                <div class="ui-alert ui-alert-warning"><?= $icon('<path d="M12 3l10 18H2z"/><path d="M12 10v4M12 17h.01"/>') ?><div><b><?= $inProgress ?> <?= $inProgress === 1 ? 'student is' : 'students are' ?> in a test</b>Closing the site stops their answers being saved, and their clock keeps running.</div></div>
            <?php endif; ?>
            <label class="ui-switch-row">
                <span><b>Close the app</b><small>To everyone except super admins. Publishing to this server keeps working.</small></span>
                <span class="ui-switch"><input type="checkbox" name="maintenance_mode" value="1"<?= $maintenance ? ' checked' : '' ?>><span class="track" aria-hidden="true"></span></span>
            </label>
            <div class="ui-field"><label class="ui-label" for="a-msg">Message shown while closed</label><textarea id="a-msg" name="maintenance_message" class="ui-textarea" rows="3" maxlength="500" placeholder="We are making some changes. Please come back in a little while."><?= e((string)($s['maintenance_message'] ?? '')) ?></textarea></div>
        </div>
        <div class="pp-foot"><a class="ui-btn ui-btn-outline pp-close" href="app.php">Cancel</a><button type="submit" class="ui-btn">Save</button></div>
    </form>
    <?= pp_close() ?>
</div>

<script>
(function () {
    // Tabs: one panel at a time; the address's #name picks it. Without script every panel shows.
    var box = document.getElementById('ad-tabs');
    if (!box) return;
    var tabs = [].slice.call(box.querySelectorAll('.ui-tab'));
    function show(name) {
        var hit = tabs.some(function (t) { return t.getAttribute('href') === '#' + name; });
        if (!hit) name = box.getAttribute('data-open') || 'general';
        tabs.forEach(function (t) {
            var on = t.getAttribute('href') === '#' + name;
            t.setAttribute('aria-selected', String(on));
            document.getElementById(t.getAttribute('aria-controls')).classList.toggle('is-on', on);
        });
    }
    box.classList.add('ui-tabs-js');
    tabs.forEach(function (t) {
        t.addEventListener('click', function (e) {
            e.preventDefault();
            history.replaceState(null, '', t.getAttribute('href'));
            show(t.getAttribute('href').slice(1));
        });
    });
    show(location.hash.slice(1) || box.getAttribute('data-open'));
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
