<?php
/**
 * Which gateway takes payments, and its keys (lib/Payments.php). Owner's
 * choice: the admin sets these, not only the super admin. Secrets are
 * stored encrypted (lib/Secret.php) and never shown again beyond their
 * last four characters; an empty box keeps the saved one.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

Auth::require(AREA_ADMIN);
Features::guard('plans');
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        $g = (string)($_POST['pay_gateway'] ?? '');
        $g = isset(Payments::GATEWAYS[$g]) ? $g : '';
        $mode = ($_POST['pay_mode'] ?? '') === 'live' ? 'live' : 'test';
        $rzpId = trim((string)($_POST['rzp_key_id'] ?? ''));
        if ($rzpId !== '' && !preg_match('/^rzp_(test|live)_[A-Za-z0-9]{6,40}$/', $rzpId)) {
            throw new RuntimeException('A Razorpay Key Id starts with rzp_test_ or rzp_live_. Copy it again from the Razorpay dashboard (Account & Settings → API Keys).');
        }
        if ($rzpId !== '' && $g === 'razorpay' && str_starts_with($rzpId, 'rzp_test_') !== ($mode === 'test')) {
            throw new RuntimeException('The Key Id is a ' . (str_starts_with($rzpId, 'rzp_test_') ? 'test' : 'live') . ' key, but the mode chosen is ' . $mode . '. Make them match.');
        }
        set_setting('pay_gateway', $g);
        set_setting('pay_mode', $mode);
        set_setting('rzp_key_id', $rzpId);
        set_setting('payu_key', mb_substr(trim((string)($_POST['payu_key'] ?? '')), 0, 40));
        foreach (['rzp_key_secret', 'rzp_webhook_secret', 'payu_salt'] as $k) {
            $v = trim((string)($_POST[$k] ?? ''));
            if ($v !== '') {
                set_setting($k, Secret::encrypt($v));
            }
            if (!empty($_POST[$k . '_clear'])) {
                set_setting($k, '');
            }
        }
        if ($g !== '' && !Payments::ready()) {
            flash('Saved, but ' . Payments::GATEWAYS[$g] . ' still needs its keys before students can pay.', 'error');
        } else {
            flash($g === '' ? 'Online payment is off.' : 'Saved. Students can now pay with ' . Payments::GATEWAYS[$g] . ($mode === 'test' ? ' (test mode: no real money)' : '') . '.');
        }
        redirect('admin/payment_settings.php');
    } catch (RuntimeException $e) {
        $errors[] = error_text($e);
    }
}

$s = settings_cache();
$hint = static fn(string $k): ?string => Secret::hint(Secret::setting($k));

$pageTitle = 'Payment settings';
$area      = AREA_ADMIN;
$navKey    = 'payments';
require __DIR__ . '/../includes/header.php';
?>

<p><a class="btn btn-sm" href="<?= e(url('admin/payments.php')) ?>">← Payments</a></p>
<?php foreach ($errors as $err): ?>
    <div class="notice notice-error"><?= e($err) ?></div>
<?php endforeach; ?>

<form method="post" action="payment_settings.php">
    <?= csrf_field() ?>
    <div class="panel">
        <div class="panel-head">Taking payments</div>
        <div class="panel-body">
            <div class="field-row">
                <div class="form-group">
                    <label class="form-label" for="ps-g">Gateway</label>
                    <select id="ps-g" name="pay_gateway" class="form-control">
                        <option value="">Off: students cannot pay online</option>
                        <?php foreach (Payments::GATEWAYS as $k => $label): ?>
                            <option value="<?= e($k) ?>" <?= ($s['pay_gateway'] ?? '') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label class="form-label" for="ps-mode">Mode</label>
                    <select id="ps-mode" name="pay_mode" class="form-control">
                        <option value="test" <?= ($s['pay_mode'] ?? 'test') !== 'live' ? 'selected' : '' ?>>Test: no real money, with the gateway's test keys</option>
                        <option value="live" <?= ($s['pay_mode'] ?? '') === 'live' ? 'selected' : '' ?>>Live: real payments</option>
                    </select>
                </div>
            </div>
            <p class="hint">Try a whole payment in Test mode first, with the gateway's test keys and test card or UPI. Then put in the live keys and choose Live.</p>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">Razorpay</div>
        <div class="panel-body">
            <ol class="hint">
                <li>Razorpay dashboard → Account &amp; Settings → API Keys: generate a key pair, and copy the Key Id and the Key Secret here.</li>
                <li>Account &amp; Settings → Webhooks → Add new webhook. URL: <code><?= e(Payments::webhookUrl('razorpay')) ?></code>, choose a secret of your own, tick the event <strong>payment_link.paid</strong>, and type the same secret below.</li>
            </ol>
            <div class="field-row">
                <div class="form-group grow-2">
                    <label class="form-label" for="ps-rid">Key Id</label>
                    <input type="text" id="ps-rid" name="rzp_key_id" class="form-control" autocomplete="off" spellcheck="false" value="<?= e($s['rzp_key_id'] ?? '') ?>" placeholder="rzp_test_…">
                </div>
                <div class="form-group grow-2">
                    <label class="form-label" for="ps-rsec">Key Secret</label>
                    <input type="password" id="ps-rsec" name="rzp_key_secret" class="form-control" autocomplete="new-password" placeholder="<?= ($h = $hint('rzp_key_secret')) ? 'Saved (' . e($h) . '). Leave empty to keep it.' : '' ?>">
                </div>
                <div class="form-group grow-2">
                    <label class="form-label" for="ps-rwh">Webhook secret</label>
                    <input type="password" id="ps-rwh" name="rzp_webhook_secret" class="form-control" autocomplete="new-password" placeholder="<?= ($h = $hint('rzp_webhook_secret')) ? 'Saved (' . e($h) . '). Leave empty to keep it.' : '' ?>">
                </div>
            </div>
        </div>
    </div>

    <div class="panel">
        <div class="panel-head">PayU</div>
        <div class="panel-body">
            <ol class="hint">
                <li>PayU dashboard → Developers (or Integration) → Key and Salt: copy the merchant Key and the Salt (v1) here.</li>
                <li>Students come back to <code><?= e(Payments::returnUrl('payu')) ?></code>, sent by us with each payment. In the dashboard's Webhooks, add <code><?= e(Payments::webhookUrl('payu')) ?></code> for successful payments, so a plan starts even if the student closes the page.</li>
            </ol>
            <div class="field-row">
                <div class="form-group grow-2">
                    <label class="form-label" for="ps-pk">Merchant Key</label>
                    <input type="text" id="ps-pk" name="payu_key" class="form-control" autocomplete="off" spellcheck="false" value="<?= e($s['payu_key'] ?? '') ?>">
                </div>
                <div class="form-group grow-2">
                    <label class="form-label" for="ps-ps">Salt</label>
                    <input type="password" id="ps-ps" name="payu_salt" class="form-control" autocomplete="new-password" placeholder="<?= ($h = $hint('payu_salt')) ? 'Saved (' . e($h) . '). Leave empty to keep it.' : '' ?>">
                </div>
            </div>
        </div>
    </div>

    <p class="hint">Secrets are stored encrypted and never shown again, beyond their last four characters.</p>
    <div class="row"><button type="submit" class="btn btn-primary">Save</button></div>
</form>

<?php require __DIR__ . '/../includes/footer.php'; ?>
