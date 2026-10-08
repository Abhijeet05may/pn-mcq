<?php
require_once __DIR__ . '/../config/config.php';
$instituteName = get_setting('institute_name') ?? 'Physics Navigator';

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $name  = trim($_POST['name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');

    if ($name === '') {
        $errors['name'] = 'Name is required.';
    }

    if (!$errors) {
        $_SESSION['student'] = [
            'name'  => $name,
            'phone' => $phone,
            'email' => $email,
        ];
        redirect('student/select.php');
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Info - <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(url('assets/css/tokens.css')) ?>">
    <style>
        body {
            font-family: var(--font-ui);
            background-color: var(--s-page);
            background-image: radial-gradient(circle at 100% 0%, var(--s-primary-soft), transparent 40%),
                              radial-gradient(circle at 0% 100%, var(--s-primary-soft), transparent 40%);
            color: var(--s-ink);
            margin: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
        }
        .card {
            background: var(--s-card);
            padding: 40px;
            border-radius: var(--s-radius-lg);
            box-shadow: var(--shadow-md);
            width: 100%;
            max-width: 420px;
            box-sizing: border-box;
            transform: translateY(0);
            transition: transform 0.3s ease, box-shadow 0.3s ease;
            border: 1px solid var(--s-line-soft);
        }
        .card:hover {
            transform: translateY(-4px);
        }
        .header-logo {
            text-align: center;
            margin-bottom: 32px;
        }
        .header-logo h2 {
            margin: 0;
            font-weight: 700;
            font-size: 28px;
            background: linear-gradient(135deg, var(--s-primary), var(--accent));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }
        .header-logo p {
            margin: 8px 0 0 0;
            color: var(--s-ink-dim);
            font-size: 15px;
        }
        .form-group {
            position: relative;
            margin-bottom: 24px;
        }
        .form-control {
            width: 100%;
            padding: 14px 16px;
            border: 2px solid var(--s-line-soft);
            border-radius: var(--s-radius);
            box-sizing: border-box;
            font-family: inherit;
            font-size: 15px;
            color: var(--s-ink);
            background: transparent;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }
        .form-control:focus {
            outline: none;
            border-color: var(--s-primary);
            box-shadow: 0 0 0 4px var(--s-primary-soft);
        }
        .form-label {
            position: absolute;
            top: -10px;
            left: 12px;
            background: var(--s-card);
            padding: 0 4px;
            font-size: 13px;
            font-weight: 600;
            color: var(--s-ink-dim);
            transition: color 0.2s ease;
        }
        .form-control:focus ~ .form-label,
        .form-control:not(:placeholder-shown) ~ .form-label {
            color: var(--s-primary);
        }
        .btn {
            background: var(--s-primary);
            color: var(--s-on-primary);
            border: none;
            padding: 16px;
            border-radius: var(--s-radius);
            cursor: pointer;
            width: 100%;
            font-weight: 600;
            font-size: 16px;
            letter-spacing: 0.5px;
            transition: background 0.2s ease, transform 0.1s ease;
        }
        .btn:hover {
            background: var(--s-primary-hover);
            transform: translateY(-2px);
            box-shadow: var(--shadow-sm);
        }
        .btn:active {
            transform: translateY(0);
        }
        .error {
            color: var(--s-danger);
            font-size: 13px;
            margin-top: 6px;
            margin-left: 4px;
            font-weight: 500;
        }
    </style>
</head>
<body>
    <div class="card">
        <div class="header-logo">
            <?php if (brand_logo_url()): ?>
                <img src="<?= e(brand_logo_url()) ?>" alt="" style="max-height: 56px; max-width: 100%; margin-bottom: 8px;">
            <?php endif; ?>
            <h1 style="font-size: 24px; font-weight: 800; color: var(--s-primary); margin-bottom: 8px;"><?= e($instituteName) ?></h1>
            <?php if (trim((string)get_setting('brand_tagline')) !== ''): ?>
                <p style="margin: 0 0 12px;"><?= e(get_setting('brand_tagline')) ?></p>
            <?php endif; ?>
            <h2 style="font-size: 18px; color: var(--s-text-primary); margin-bottom: 4px;">Welcome</h2>
            <p>Please enter your details to proceed</p>
        </div>
        <form method="post" action="">
            <?= csrf_field() ?>
            <div class="form-group">
                <input type="text" name="name" id="name" class="form-control" required placeholder=" " value="<?= e($_POST['name'] ?? '') ?>">
                <label for="name" class="form-label">Full Name</label>
                <?php if (isset($errors['name'])): ?>
                    <div class="error"><?= e($errors['name']) ?></div>
                <?php endif; ?>
            </div>
            <div class="form-group">
                <input type="text" name="phone" id="phone" class="form-control" placeholder=" " value="<?= e($_POST['phone'] ?? '') ?>">
                <label for="phone" class="form-label">Phone Number (Optional)</label>
                <div style="margin: 6px 4px 0; font-size: 12px; color: var(--s-ink-dim);">Some tests can be taken only a set number of times and need your ten-digit number to count them.</div>
            </div>
            <div class="form-group">
                <input type="email" name="email" id="email" class="form-control" placeholder=" " value="<?= e($_POST['email'] ?? '') ?>">
                <label for="email" class="form-label">Email (Optional)</label>
            </div>
            <button type="submit" class="btn">Proceed</button>
        </form>
        <?php
        $contact = array_filter([
            trim((string)get_setting('contact_phone')),
            trim((string)get_setting('contact_email')),
        ]);
        if ($contact): ?>
            <p style="margin: 20px 0 0; text-align: center; font-size: 13px; color: var(--s-ink-dim);">
                Need help? <?= e(implode(' · ', $contact)) ?>
            </p>
        <?php endif; ?>
    </div>
</body>
</html>
