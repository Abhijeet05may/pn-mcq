<?php
/**
 * Off to the payment company's own page, from what Payments::start*()
 * returned: a redirect for Razorpay's link, or PayU's hosted form posted on
 * from the payer's browser. Never returns.
 */

function pay_go(array $go): void
{
    if (($go['kind'] ?? '') === 'redirect') {
        header('Location: ' . $go['url'], true, 303);
        exit;
    }
    ?>
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Opening PayU…</title></head>
<body>
    <form method="post" action="<?= e((string)$go['action']) ?>" id="payu">
        <?php foreach ((array)$go['fields'] as $k => $v): ?>
            <input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>">
        <?php endforeach; ?>
        <p>Opening PayU to take the payment…</p>
        <button type="submit">Continue to PayU</button>
    </form>
    <script>document.getElementById('payu').submit();</script>
</body>
</html>
    <?php
    exit;
}
