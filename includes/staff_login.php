<?php
/**
 * The sign-in page markup, shared by the staff page (login.php) and the
 * super admin's (super/login.php).
 *
 * Expects $door ('staff' or 'super'), $error, $username and $themeVal;
 * from includes/staff_login_flow.php also $step ('password' or 'code'),
 * $notice and $pending (the sign-in waiting for its email code).
 */
$step = $step ?? 'password';
$notice = $notice ?? '';
$selfUrl = url($door === 'super' ? 'super/login.php' : 'login.php');
?>
<!doctype html>
<html lang="en" <?= theme_attr() ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($door === 'super' ? 'Super admin sign in' : 'Sign in') ?> · <?= e(brand_name()) ?></title>
    <?= favicon_tag() ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/tokens.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/admin.css')) ?>">
    <script>window.BASE_URL = <?= json_encode(url()) ?>;</script>
    <script src="<?= e(asset_url('assets/js/theme.js')) ?>"></script>
    <style>
        html, body { height: 100%; margin: 0; }
        
        :root {
            --bg-base: #f8fafc;
            --glass-bg: rgba(255, 255, 255, 0.75);
            --glass-border: rgba(255, 255, 255, 0.6);
            --glass-shadow: 0 25px 50px -12px rgba(67, 56, 202, 0.15);
            --atom-stroke: rgba(67, 56, 202, 0.1);
            --atom-electron: #4338ca;
            --atom-nucleus: rgba(67, 56, 202, 0.6);
            --glow-1: radial-gradient(circle at 15% 50%, rgba(99, 102, 241, 0.15), transparent 50%);
            --glow-2: radial-gradient(circle at 85% 30%, rgba(236, 72, 153, 0.12), transparent 50%);
        }

        /* The same dark values for "System" on a dark computer. Without
           this the card stayed light while the shared tokens (inputs,
           headings) went dark, and the page name all but vanished. */
        @media (prefers-color-scheme: dark) {
            :root:not([data-theme="light"]) {
                --bg-base: #0b0f19;
                --glass-bg: rgba(15, 23, 42, 0.65);
                --glass-border: rgba(255, 255, 255, 0.12);
                --glass-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.6);
                --atom-stroke: rgba(255, 255, 255, 0.05);
                --atom-electron: rgba(255, 255, 255, 0.8);
                --atom-nucleus: rgba(255, 255, 255, 0.25);
                --glow-1: radial-gradient(circle at 15% 50%, rgba(99, 102, 241, 0.12), transparent 50%);
                --glow-2: radial-gradient(circle at 85% 30%, rgba(139, 92, 246, 0.12), transparent 50%);
            }
        }

        :root[data-theme="dark"] {
            --bg-base: #0b0f19;
            --glass-bg: rgba(15, 23, 42, 0.65);
            --glass-border: rgba(255, 255, 255, 0.12);
            --glass-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.6);
            --atom-stroke: rgba(255, 255, 255, 0.05);
            --atom-electron: rgba(255, 255, 255, 0.8);
            --atom-nucleus: rgba(255, 255, 255, 0.25);
            --glow-1: radial-gradient(circle at 15% 50%, rgba(99, 102, 241, 0.12), transparent 50%);
            --glow-2: radial-gradient(circle at 85% 30%, rgba(139, 92, 246, 0.12), transparent 50%);
        }

        .login-page {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background-color: var(--bg-base);
            background-image: var(--glow-1), var(--glow-2);
            position: relative;
            overflow: hidden;
            padding: var(--space-4);
        }

        /* Ambient physics orbit animation in the background */
        .login-orbit {
            position: absolute;
            top: 50%;
            left: 50%;
            width: 1000px;
            height: 1000px;
            transform: translate(-50%, -50%);
            z-index: 0;
            pointer-events: none;
        }

        .login-orbit ellipse {
            fill: none;
            stroke: var(--atom-stroke);
            stroke-width: 1.5;
        }

        .login-orbit circle.electron {
            fill: var(--atom-electron);
        }

        .login-orbit circle.nucleus {
            fill: var(--atom-nucleus);
        }

        @keyframes orbit-spin {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }

        .login-orbit .ring {
            transform-origin: 500px 500px;
            animation: orbit-spin linear infinite;
        }
        .login-orbit .ring1 { animation-duration: 40s; }
        .login-orbit .ring2 { animation-duration: 55s; animation-direction: reverse; }
        .login-orbit .ring3 { animation-duration: 70s; }

        /* The Glass Card */
        .login-card {
            position: relative;
            z-index: 10;
            width: 100%;
            max-width: 440px;
            background: var(--glass-bg);
            backdrop-filter: blur(24px);
            -webkit-backdrop-filter: blur(24px);
            border: 1px solid var(--glass-border);
            border-radius: 24px;
            box-shadow: var(--glass-shadow);
            padding: var(--space-7);
            animation: card-in 0.8s cubic-bezier(0.16, 1, 0.3, 1) both;
        }

        @keyframes card-in {
            from { opacity: 0; transform: translateY(24px) scale(0.96); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }

        .login-header {
            text-align: center;
            margin-bottom: var(--space-6);
        }

        .login-mark {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 56px;
            height: 56px;
            border-radius: 16px;
            background: var(--accent);
            color: var(--text-on-accent);
            font-size: 22px;
            font-weight: 700;
            margin-bottom: var(--space-4);
            box-shadow: 0 8px 16px -4px rgba(67, 56, 202, 0.4);
            letter-spacing: 0.5px;
        }

        .login-header h1 {
            font-size: 26px;
            font-weight: 700;
            margin: 0 0 var(--space-2);
            color: var(--text-primary);
            letter-spacing: -0.01em;
        }

        .login-header p {
            font-size: 15px;
            color: var(--text-muted);
            margin: 0;
        }

        /* Refined inputs */
        .form-group {
            margin-bottom: var(--space-4);
        }

        .form-label {
            font-size: 13px;
            font-weight: 600;
            color: var(--text-secondary);
            margin-bottom: var(--space-2);
            display: block;
        }

        .field-icon-group {
            position: relative;
            width: 100%;
        }

        .field-icon-group .form-control {
            width: 100%;
            border-radius: 12px;
            padding: 12px 14px 12px 42px;
            font-size: 15px;
            background: var(--surface-raised);
            border: 1px solid var(--border);
            color: var(--text-primary);
            transition: all 0.2s ease;
        }

        .field-icon-group.has-toggle .form-control {
            padding-right: 44px;
        }

        .field-icon-group:focus-within .form-control {
            border-color: var(--accent);
            box-shadow: 0 0 0 3px var(--accent-soft);
        }

        .field-icon-group svg.input-icon {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            width: 18px;
            height: 18px;
            color: var(--text-faint);
            pointer-events: none;
            transition: color 0.2s ease;
            z-index: 2;
        }

        .field-icon-group:focus-within svg.input-icon {
            color: var(--accent);
        }

        .pw-toggle {
            position: absolute;
            right: 6px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            cursor: pointer;
            padding: 8px;
            color: var(--text-faint);
            display: flex;
            border-radius: 8px;
            transition: all 0.2s ease;
            z-index: 2;
        }

        .pw-toggle:hover {
            color: var(--text-secondary);
            background: var(--surface-sunken);
        }

        input[type="password"]::-ms-reveal,
        input[type="password"]::-ms-clear {
            display: none;
        }

        .login-submit {
            width: 100%;
            border-radius: 12px;
            padding: 12px;
            font-size: 15px;
            font-weight: 600;
            margin-top: var(--space-4);
            box-shadow: 0 4px 12px -2px rgba(67, 56, 202, 0.3);
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        @media (prefers-color-scheme: dark) {
            :root:not([data-theme="light"]) .login-submit {
                box-shadow: 0 4px 12px -2px rgba(0, 0, 0, 0.4);
            }
        }
        :root[data-theme="dark"] .login-submit {
            box-shadow: 0 4px 12px -2px rgba(0, 0, 0, 0.4);
        }

        .login-submit:hover {
            transform: translateY(-1px);
            box-shadow: 0 6px 16px -2px rgba(67, 56, 202, 0.4);
        }

        .login-footer {
            margin-top: var(--space-6);
            text-align: center;
            font-size: 13px;
            color: var(--text-faint);
        }

        /* The super admin's page looks different on purpose, so nobody
           types the super password into the staff page by habit. */
        .door-super .login-mark { background: var(--state-danger); }
        .door-badge {
            display: inline-block;
            margin: 0 0 var(--space-2);
            padding: 3px 12px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--state-danger);
            border: 1px solid var(--state-danger);
        }
        .login-footer a { color: var(--text-muted); }

        /* The email code step. */
        .code-sent { margin: 0 0 var(--space-4); font-size: 14px; color: var(--text-secondary); text-align: center; line-height: 1.5; }
        .code-sent b { color: var(--text-primary); }
        .code-input { text-align: center; font-size: 24px !important; letter-spacing: 8px; font-family: var(--font-mono); padding-left: 14px !important; }
        .code-links { display: flex; justify-content: space-between; gap: var(--space-3); flex-wrap: wrap; margin-top: var(--space-4); }
        .link-btn { background: none; border: 0; padding: 0; font: inherit; font-size: 13px; color: var(--accent); cursor: pointer; text-decoration: underline; }
        .link-btn:hover { color: var(--text-primary); }
        .recovery { margin-top: var(--space-4); font-size: 13px; color: var(--text-muted); }
        .recovery summary { cursor: pointer; }
        .recovery .form-control { margin-top: var(--space-2); width: 100%; border-radius: 12px; padding: 10px 14px; font-family: var(--font-mono); text-transform: uppercase; }

        @media (prefers-reduced-motion: reduce) {
            .login-orbit .ring { animation: none; }
            .login-card { animation: none; }
        }
    </style>
</head>
<body class="door-<?= e($door) ?>">

    <div class="login-page">
        <!-- Giant animated physics background -->
        <svg class="login-orbit" viewBox="0 0 1000 1000" aria-hidden="true">
            <g class="ring ring1">
                <ellipse cx="500" cy="500" rx="380" ry="140"></ellipse>
            </g>
            <g class="ring ring2">
                <ellipse cx="500" cy="500" rx="380" ry="140" transform="rotate(60 500 500)"></ellipse>
            </g>
            <g class="ring ring3">
                <ellipse cx="500" cy="500" rx="380" ry="140" transform="rotate(120 500 500)"></ellipse>
            </g>
            <circle class="nucleus" cx="500" cy="500" r="12"></circle>
            <circle class="electron" cx="880" cy="500" r="7"></circle>
            <circle class="electron" cx="310" cy="385" r="7"></circle>
            <circle class="electron" cx="690" cy="615" r="7"></circle>
        </svg>

        <main class="login-card">
            <div class="login-header">
                <?php if (brand_logo_url()): ?>
                    <img src="<?= e(brand_logo_url()) ?>" alt="" style="max-height: 56px; max-width: 100%; margin-bottom: 12px;">
                <?php else: ?>
                    <div class="login-mark" aria-hidden="true"><?= e(brand_short()) ?></div>
                <?php endif; ?>
                <h1><?= e(brand_name()) ?></h1>
                <?php if ($door === 'super'): ?>
                    <span class="door-badge">Super admin</span>
                <?php endif; ?>
                <p><?= e($door === 'super' ? 'For the super admin account only' : 'Use your staff account to continue') ?></p>
            </div>

            <?php if ($error): ?>
                <div class="notice notice-error"><?= e($error) ?><?php if (!empty($errorLink)): ?> <a href="<?= e($errorLink[1]) ?>"><?= e($errorLink[0]) ?></a><?php endif; ?></div>
            <?php endif; ?>
            <?php if ($notice): ?>
                <div class="notice notice-success"><?= e($notice) ?></div>
            <?php endif; ?>
            <?php foreach (flash_take() as $f): ?>
                <div class="notice notice-<?= e($f['type']) ?>"><?= e($f['text']) ?></div>
            <?php endforeach; ?>

            <?php if ($step === 'code' && !empty($pending)): ?>
            <p class="code-sent">We have sent a 6-digit code to <b><?= e(StaffLogin::maskEmail((string)$pending['email'])) ?></b>. It works for <?= (int)(Otp::TTL / 60) ?> minutes.<?php if ($door === 'super'): ?> No email? Type one of your recovery codes instead.<?php endif; ?></p>
            <form method="post" action="<?= e($selfUrl) ?>" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="step" value="code">
                <div class="form-group">
                    <label class="form-label" for="code">Code from the email</label>
                    <div class="field-icon-group">
                        <input class="form-control code-input" type="text" id="code" name="code" inputmode="<?= $door === 'super' ? 'text' : 'numeric' ?>" autocomplete="one-time-code" maxlength="<?= $door === 'super' ? 14 : 6 ?>" required autofocus>
                    </div>
                </div>
                <button class="btn btn-primary login-submit" type="submit">Verify and sign in</button>
            </form>
            <div class="code-links">
                <form method="post" action="<?= e($selfUrl) ?>">
                    <?= csrf_field() ?><input type="hidden" name="step" value="code"><input type="hidden" name="action" value="resend">
                    <button type="submit" class="link-btn">Send a new code</button>
                </form>
                <form method="post" action="<?= e($selfUrl) ?>">
                    <?= csrf_field() ?><input type="hidden" name="step" value="code"><input type="hidden" name="action" value="cancel">
                    <button type="submit" class="link-btn">Use another account</button>
                </form>
            </div>
            <?php else: ?>
            <form method="post" action="<?= e($selfUrl) ?>" novalidate>
                <?= csrf_field() ?>

                <div class="form-group">
                    <label class="form-label" for="username">Username</label>
                    <div class="field-icon-group">
                        <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                            <circle cx="12" cy="7" r="4"></circle>
                        </svg>
                        <input class="form-control" type="text" id="username" name="username" value="<?= e($username) ?>" autocomplete="username" required autofocus>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="password">Password</label>
                    <div class="field-icon-group has-toggle">
                        <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="11" width="18" height="11" rx="2"></rect>
                            <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                        </svg>
                        <input class="form-control" type="password" id="password" name="password" autocomplete="current-password" required>
                        <button type="button" class="pw-toggle" id="pw-toggle" aria-label="Show password">
                            <svg id="pw-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"></path>
                                <circle cx="12" cy="12" r="3"></circle>
                            </svg>
                        </button>
                    </div>
                </div>

                <?php if ($door === 'super'): ?>
                    <details class="recovery"<?= !empty($_POST['recovery']) ? ' open' : '' ?>>
                        <summary>Locked out, or the email code will not come?</summary>
                        <label class="form-label" for="recovery" style="margin-top: var(--space-2);">Recovery code</label>
                        <input class="form-control" type="text" id="recovery" name="recovery" autocomplete="off" placeholder="ABCD-EFGH-JK" maxlength="14">
                        <span>With your password, one of your recovery codes signs you in at once. Each works once.</span>
                    </details>
                <?php endif; ?>

                <button class="btn btn-primary login-submit" type="submit">Sign In</button>
            </form>
            <?php endif; ?>

            <div class="login-footer">
                <?php if ($door === 'super'): ?>
                    <a href="<?= e(url('login.php')) ?>">Staff sign in</a> ·
                <?php endif; ?>
                &copy; <?= date('Y') ?> <?= e(brand_name()) ?>
            </div>
        </main>
    </div>

    <script>
        (function() {
            var toggle = document.getElementById('pw-toggle');
            var pwd = document.getElementById('password');
            var icon = document.getElementById('pw-icon');
            if (!toggle || !pwd) return;

            var openEye = '<path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"></path><circle cx="12" cy="12" r="3"></circle>';
            var closedEye = '<path d="M17.94 17.94A10.94 10.94 0 0 1 12 19c-7 0-11-7-11-7a18.5 18.5 0 0 1 5.06-5.94M9.9 4.24A10.94 10.94 0 0 1 12 5c7 0 11 7 11 7a18.5 18.5 0 0 1-2.16 3.19M14.12 14.12a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line>';

            toggle.addEventListener('click', function() {
                var show = pwd.type === 'password';
                pwd.type = show ? 'text' : 'password';
                icon.innerHTML = show ? closedEye : openEye;
                toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            });
        })();
    </script>
</body>
</html>