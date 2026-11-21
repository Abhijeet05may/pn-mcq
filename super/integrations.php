<?php
/**
 * Outside services (Phase 8, migration 057): video hosts for recorded
 * lectures (lib/VideoHost.php), Zoom for classes (lib/Zoom.php), and SMS or
 * WhatsApp to parents (lib/Messaging.php). Keys are stored only encrypted
 * (lib/Secret.php), shown again as their last four characters, and never
 * logged. Each service is used only once its Control Panel switch is on.
 * Super admin only: these accounts cost money and carry personal data.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_SUPER);

const INT_PLAIN = ['bunny_library_id', 'zoom_account_id', 'zoom_client_id', 'msg91_absent_template', 'whatsapp_phone_id', 'whatsapp_absent_template', 'whatsapp_lang'];
const INT_SECRET = ['bunny_api_key', 'bunny_token_key', 'vdocipher_api_secret', 'zoom_client_secret', 'zoom_webhook_secret', 'msg91_authkey', 'whatsapp_token'];
$notice = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? 'save');
    try {
        if ($action === 'save') {
            foreach (INT_PLAIN as $k) {
                if (array_key_exists($k, $_POST)) {
                    set_setting($k, mb_substr(trim((string)$_POST[$k]), 0, 120));
                }
            }
            foreach (INT_SECRET as $k) {
                $v = trim((string)($_POST[$k] ?? ''));
                if (!empty($_POST['clear_' . $k])) {
                    set_setting($k, '');
                } elseif ($v !== '') {
                    set_setting($k, Secret::encrypt($v));
                }
            }
            if (array_key_exists('messaging_provider', $_POST)) {
                set_setting('messaging_provider', isset(Messaging::PROVIDERS[$_POST['messaging_provider']]) ? (string)$_POST['messaging_provider'] : '');
            }
            settings_cache(true);
            $notice = 'Saved. Switch each service on in the Control Panel when it is ready.';
        } elseif ($action === 'zoom_check') {
            Zoom::token();
            $notice = 'Zoom accepted the account details.';
        } elseif ($action === 'message_test') {
            $to = Messaging::mobile((string)($_POST['test_phone'] ?? ''));
            if ($to === '' || !Messaging::configured()) {
                throw new RuntimeException('Save the provider\'s details first, and give a ten-digit mobile.');
            }
            $ok = Messaging::send($to, Messaging::provider() === 'msg91' ? (string)get_setting('msg91_absent_template') : (string)get_setting('whatsapp_absent_template'),
                ['child' => 'Test student', 'class' => 'a test message from ' . brand_name()]);
            $ok ? $notice = 'The provider took the test message.' : $error = 'The provider refused the message. Check the key and the template, and the error log.';
        }
    } catch (RuntimeException $e) {
        $error = error_text($e);
    }
}

$plain = static fn(string $k): string => (string)get_setting($k);
$hint = static fn(string $k): ?string => Secret::hint(Secret::setting($k));
$switch = static fn(string $f): string => Features::on($f) ? '<span class="pill pill-ok">On</span>' : '<span class="pill">Off</span>';
$secretField = static function (string $k, string $label, string $help = '') use ($hint): string {
    $h = $hint($k);
    return '<div class="form-group grow-2"><label class="form-label" for="i-' . e($k) . '">' . e($label) . ($h ? ' <span class="cell-sub">saved ' . e($h) . '</span>' : '') . '</label>'
        . '<input type="password" id="i-' . e($k) . '" name="' . e($k) . '" class="form-control" autocomplete="new-password" spellcheck="false" placeholder="' . ($h ? 'Leave empty to keep it' : 'Paste it here') . '">'
        . ($h ? '<label class="check-inline" style="margin-top: 4px;"><input type="checkbox" name="clear_' . e($k) . '" value="1"> <span>Remove it</span></label>' : '')
        . ($help !== '' ? '<div class="cell-sub">' . e($help) . '</div>' : '') . '</div>';
};
$plainField = static fn(string $k, string $label, string $ph = '') => '<div class="form-group"><label class="form-label" for="i-' . e($k) . '">' . e($label) . '</label>'
    . '<input type="text" id="i-' . e($k) . '" name="' . e($k) . '" class="form-control" maxlength="120" placeholder="' . e($ph) . '" value="' . e($plain($k)) . '"></div>';

$pageTitle = 'Integrations';
$area      = AREA_SUPER;
$navKey    = 'super-integrations';
require __DIR__ . '/../includes/header.php';
?>
<?php if ($notice): ?><div class="notice notice-success"><?= e($notice) ?></div><?php endif; ?>
<?php if ($error): ?><div class="notice notice-error"><?= e($error) ?></div><?php endif; ?>

<div class="panel">
    <div class="panel-head">What each service needs from you</div>
    <div class="panel-body">
        <ul style="margin: 0; padding-left: 18px; display: grid; gap: 6px;">
            <li><b>Recorded lectures</b> <?= $switch('videos') ?>: unlisted YouTube links work with no account. For videos that cannot be downloaded from the page: a <b>Bunny Stream</b> library (its library id, API key and the token authentication key) or a <b>VdoCipher</b> account (its API secret). Both are paid by the minute stored and watched.</li>
            <li><b>Zoom classes</b> <?= $switch('zoom') ?>: a Zoom <b>Pro or higher</b> plan with cloud recording, and a <b>Server-to-Server OAuth</b> app made in Zoom's App Marketplace with the meeting and recording scopes: its account id, client id, client secret, and its event secret token. In the app, turn on the event "All recordings have completed" and give it the address below. Recordings reach students only with Bunny Stream set up.</li>
            <li><b>SMS to parents</b> <?= $switch('messaging') ?>: an <b>MSG91</b> account and <b>DLT registration</b> (entity id, sender id) with the absent alert template approved, with variables <code>child</code> and <code>class</code>; its auth key and the template's flow id.</li>
            <li><b>WhatsApp to parents</b>: a Meta business account, a WhatsApp Business phone number on the <b>Cloud API</b>, a permanent access token and an approved template with two body variables (the child, the class).</li>
            <li><b>GST tax invoices</b> are not built: they need your GSTIN, the SAC code and your accountant's rules for CGST, SGST and IGST.</li>
        </ul>
        <p class="cell-sub" style="margin-bottom: 0;">Switch a service on in the <a href="<?= e(url('super/control.php')) ?>">Control Panel</a> once its details are saved and checked. The Privacy Policy already names these providers.</p>
    </div>
</div>

<form method="post" action="integrations.php">
    <?= csrf_field() ?><input type="hidden" name="action" value="save">
    <div class="panel">
        <div class="panel-head">Video hosts</div>
        <div class="panel-body">
            <h4 style="margin: 0 0 8px;">Bunny Stream <?= VideoHost::configured('bunny') ? '<span class="pill pill-ok">ready</span>' : '' ?></h4>
            <div class="field-row"><?= $plainField('bunny_library_id', 'Video library id', '123456') ?><?= $secretField('bunny_api_key', 'API key') ?><?= $secretField('bunny_token_key', 'Token authentication key', 'Signs each player link so it runs out after two hours.') ?></div>
            <h4 style="margin: 12px 0 8px;">VdoCipher <?= VideoHost::configured('vdocipher') ? '<span class="pill pill-ok">ready</span>' : '' ?></h4>
            <div class="field-row"><?= $secretField('vdocipher_api_secret', 'API secret', 'Each view gets a one-time code with the student\'s name drawn on the video.') ?></div>
        </div>
    </div>
    <div class="panel">
        <div class="panel-head">Zoom <?= Zoom::configured() ? '<span class="pill pill-ok">ready</span>' : '' ?></div>
        <div class="panel-body">
            <div class="field-row"><?= $plainField('zoom_account_id', 'Account id') ?><?= $plainField('zoom_client_id', 'Client id') ?></div>
            <div class="field-row"><?= $secretField('zoom_client_secret', 'Client secret') ?><?= $secretField('zoom_webhook_secret', 'Event secret token') ?></div>
            <p class="cell-sub" style="margin-bottom: 0;">Event notification address for the Zoom app: <code><?= e(public_url('hooks/zoom.php')) ?></code></p>
        </div>
    </div>
    <div class="panel">
        <div class="panel-head">SMS and WhatsApp <?= Messaging::configured() ? '<span class="pill pill-ok">ready</span>' : '' ?></div>
        <div class="panel-body">
            <div class="form-group"><label class="form-label" for="i-prov">Provider</label>
                <select id="i-prov" name="messaging_provider" class="form-control" style="max-width: 320px;"><option value="">None</option>
                    <?php foreach (Messaging::PROVIDERS as $k => $label): ?><option value="<?= e($k) ?>" <?= Messaging::provider() === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
            <h4 style="margin: 8px 0;">MSG91</h4>
            <div class="field-row"><?= $secretField('msg91_authkey', 'Auth key') ?><?= $plainField('msg91_absent_template', 'Absent alert flow id') ?></div>
            <h4 style="margin: 8px 0;">WhatsApp Cloud API</h4>
            <div class="field-row"><?= $secretField('whatsapp_token', 'Access token') ?><?= $plainField('whatsapp_phone_id', 'Phone number id') ?><?= $plainField('whatsapp_absent_template', 'Absent alert template name') ?><?= $plainField('whatsapp_lang', 'Template language', 'en') ?></div>
        </div>
    </div>
    <button type="submit" class="btn btn-primary">Save</button>
</form>

<div class="panel" style="margin-top: var(--space-5);">
    <div class="panel-head">Checks</div>
    <div class="panel-body" style="display: flex; gap: 16px; flex-wrap: wrap; align-items: flex-end;">
        <form method="post" action="integrations.php"><?= csrf_field() ?><input type="hidden" name="action" value="zoom_check">
            <button type="submit" class="btn" <?= Zoom::configured() ? '' : 'disabled' ?>>Check the Zoom account</button></form>
        <form method="post" action="integrations.php" class="field-row" style="align-items: flex-end;"><?= csrf_field() ?><input type="hidden" name="action" value="message_test">
            <div class="form-group"><label class="form-label" for="i-tp">Send a test to</label><input type="tel" id="i-tp" name="test_phone" class="form-control" maxlength="15" placeholder="10-digit mobile"></div>
            <div class="form-group"><button type="submit" class="btn" <?= Messaging::configured() ? '' : 'disabled' ?>>Send a test message</button></div></form>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
