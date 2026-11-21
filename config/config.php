<?php
/**
 * Application config and bootstrap.
 * Every entry point includes this file first.
 *
 * Nothing here is tied to one domain or one folder. The same copy of
 * the app runs from http://localhost/pn-quiz and from
 * https://example.com/quiz without editing a line — the base
 * URL and the environment are both worked out at runtime.
 */

declare(strict_types=1);

// ---- paths --------------------------------------------------------
define('APP_ROOT', dirname(__DIR__));
define('UPLOAD_DIR', APP_ROOT . '/uploads');
define('APP_VERSION', (string)require __DIR__ . '/version.php');

// ---- environment --------------------------------------------------
/**
 * 'development' on localhost, 'production' everywhere else.
 * In production PHP errors are logged, never printed — the old pages
 * printed SQL and file paths straight to students.
 */
$__host = strtolower((string)($_SERVER['HTTP_HOST'] ?? 'cli'));
$__isLocal = $__host === 'cli'
    || str_starts_with($__host, 'localhost')
    || str_starts_with($__host, '127.0.0.1')
    || str_starts_with($__host, '[::1]')
    || str_ends_with($__host, '.local')
    || str_ends_with($__host, '.test');

// The Host header is whatever the visitor typed. A local name only
// counts when the request also came from this machine; otherwise
// sending "Host: localhost" to the live server would be enough to
// switch error display on.
if ($__isLocal && $__host !== 'cli'
    && !in_array((string)($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true)) {
    $__isLocal = false;
}

define('APP_ENV', $__isLocal ? 'development' : 'production');

date_default_timezone_set('Asia/Kolkata');
mb_internal_encoding('UTF-8');

error_reporting(E_ALL);
ini_set('log_errors', '1');
ini_set('display_errors', APP_ENV === 'development' ? '1' : '0');

/**
 * The app keeps its own error log, in logs/, so the super admin can
 * read it from a browser. Where PHP logs by default differs on every
 * host and on shared hosting is often somewhere the account cannot
 * open at all. If logs/ is missing or not writable, PHP's own setting
 * stays as it is and nothing is lost.
 */
define('APP_LOG', is_dir(APP_ROOT . '/logs') && is_writable(APP_ROOT . '/logs')
    ? APP_ROOT . '/logs/app-error.log'
    : null);
if (APP_LOG !== null) {
    ini_set('error_log', APP_LOG);
}

set_exception_handler(static function (Throwable $e): void {
    error_log('Uncaught exception: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    
    if (APP_ENV === 'development') {
        echo '<b>Fatal error</b>: ' . htmlspecialchars($e->getMessage()) . '<br>';
        echo nl2br(htmlspecialchars($e->getTraceAsString()));
    } else {
        echo 'Something went wrong. Please try again later.';
    }
    exit;
});

// ---- base URL -----------------------------------------------------
/**
 * Worked out by comparing the app folder against the document root,
 * so it follows the app wherever you put it.
 *
 * Set BASE_URL_OVERRIDE only if your host does something unusual with
 * DOCUMENT_ROOT — symlinked web roots occasionally need it.
 */
const BASE_URL_OVERRIDE = null;   // e.g. '/quiz'

if (BASE_URL_OVERRIDE !== null) {
    define('BASE_URL', rtrim((string)BASE_URL_OVERRIDE, '/'));
} else {
    $__docRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $__appRoot = realpath(APP_ROOT);
    $__base = '';

    if ($__docRoot && $__appRoot) {
        $__docRoot = rtrim(str_replace('\\', '/', $__docRoot), '/');
        $__appRoot = rtrim(str_replace('\\', '/', $__appRoot), '/');
        if ($__appRoot !== $__docRoot && str_starts_with($__appRoot . '/', $__docRoot . '/')) {
            $__base = substr($__appRoot, strlen($__docRoot));
        }
    }
    define('BASE_URL', rtrim($__base, '/'));
}

/** Absolute origin. Only for the rare place a full URL is unavoidable. */
define('APP_ORIGIN',
    (empty($_SERVER['HTTPS']) ? 'http' : 'https')
    . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));

unset($__host, $__isLocal, $__docRoot, $__appRoot, $__base);

// ---- secrets ------------------------------------------------------
/**
 * credentials.local.php wins when present, so a local database config
 * can sit beside the live one and simply never get uploaded.
 */
$__credFile = is_readable(__DIR__ . '/credentials.local.php')
    ? __DIR__ . '/credentials.local.php'
    : __DIR__ . '/credentials.php';

if (!is_readable($__credFile)) {
    http_response_code(500);
    exit('config/credentials.php is missing. Copy credentials.sample.php '
       . 'to credentials.php and fill it in.');
}
$__cred = require $__credFile;

define('DB_HOST',    $__cred['db']['host']);
define('DB_NAME',    $__cred['db']['name']);
define('DB_USER',    $__cred['db']['user']);
define('DB_PASS',    $__cred['db']['pass']);
define('DB_CHARSET', $__cred['db']['charset'] ?? 'utf8mb4');
define('APP_KEY',    $__cred['app_key']);
define('SYNC_SECRET', $__cred['sync_secret'] ?? null);

// Where this machine publishes to. Lives with the secret because it is
// the same kind of fact: true of one install, not of the code.
define('SYNC_URL', !empty($__cred['sync_url'])
    ? rtrim((string)$__cred['sync_url'], '/') . '/'
    : null);

// An AI key here wins over one saved from super/ai.php, for the provider
// named beside it (Claude when none is named). The address is
// overridable only so a test can point it at a stand-in; leave it unset
// in real use.
define('AI_API_KEY', !empty($__cred['ai']['api_key']) ? (string)$__cred['ai']['api_key'] : null);
define('AI_API_PROVIDER', in_array($__cred['ai']['provider'] ?? 'claude', ['claude', 'openai', 'gemini'], true)
    ? (string)($__cred['ai']['provider'] ?? 'claude') : 'claude');
define('AI_API_URL', !empty($__cred['ai']['api_url']) ? (string)$__cred['ai']['api_url'] : null);
// Where cron/backup.php keeps its nightly copies; unset means a folder
// beside the app's own (outside public_html on the host). See lib/Backup.php.
define('BACKUP_DIR', !empty($__cred['backup']['dir']) ? (string)$__cred['backup']['dir'] : null);
// Proxies in front of the site whose X-Forwarded-For may be believed
// ('trusted_proxies' => ['10.0.0.1', ...]). Empty: the connection's own
// address is the client's, and the header, which anyone can send, is ignored.
define('TRUSTED_PROXIES', array_values(array_filter((array)($__cred['trusted_proxies'] ?? []), 'is_string')));
// Outgoing email. Set here, it wins over super/signin.php and cannot be
// changed from the page. See lib/Mailer.php for the keys.
define('MAIL_CRED', is_array($__cred['mail'] ?? null) ? $__cred['mail'] : null);
// Sign in with Google: 'client_id' and 'client_secret' here win over
// super/signin.php. 'auth_url' and 'token_url' exist only so a test can
// point them at tools/google_mock.php; leave them unset in real use.
define('GOOGLE_CRED', is_array($__cred['google'] ?? null) ? $__cred['google'] : null);
// Payments: the keys are the admin's (admin/payment_settings.php). Only
// the gateways' addresses may be set here, 'razorpay_api' and 'payu_url',
// so a test can point them at tools/pay_mock.php; leave them unset in real use.
define('PAY_CRED', is_array($__cred['pay'] ?? null) ? $__cred['pay'] : null);
// Video hosts, Zoom and SMS / WhatsApp (super/integrations.php): the keys
// are the super admin's. Only the services' addresses may be set here
// ('bunny_api', 'vdocipher_api', 'zoom_api', 'zoom_oauth', 'msg91_api',
// 'whatsapp_api'), so a test can point them at tools/integrations_mock.php;
// leave them unset in real use.
define('INTEG_CRED', is_array($__cred['integrations'] ?? null) ? $__cred['integrations'] : null);
// 'staff_2step' => false switches the staff email code off whatever the
// super admin set (lib/StaffLogin.php): the way back in for whoever holds
// the server when mail is broken and no recovery code is left.
define('STAFF_2STEP_OFF', ($__cred['staff_2step'] ?? null) === false);
unset($__cred, $__credFile);

// ---- areas --------------------------------------------------------
/**
 * The app has three doors.
 *
 *   qbank/    writing questions   — role: editor or admin
 *   admin/    results & reports   — role: admin
 *   student/  taking the quiz     — no login
 *
 * Keeping authoring apart from results means an assistant can load a
 * chapter without ever seeing a student's phone number or marks.
 */
const AREA_QBANK  = 'qbank';
const AREA_ADMIN  = 'admin';

// A fourth door, super/, for the few things that can lock everyone out
// or take the site down: other admins' passwords, maintenance mode,
// the app's name and logo, error logs and backups.
const AREA_SUPER  = 'super';

// Institute teachers (migration 043): their own door, teacher/, and only
// their own batches' students. Also defined in lib/Helpers.php for a
// server still on an older copy of this file.
const AREA_TEACHER = 'teacher';

const ROLE_EDITOR = 'editor';
const ROLE_ADMIN  = 'admin';
const ROLE_SUPER  = 'superadmin';
const ROLE_TEACHER = 'teacher';

// ---- exam defaults ------------------------------------------------
// The exams and classes (once the CATEGORIES constant) are courses in the
// database since migration 032: Course::names(), set on super/courses.php.

/**
 * Most questions have four options. Some multiple-correct ones carry
 * five, and rarely six. Columns option1..option6 exist; only the ones
 * actually filled in are ever shown.
 */
const MIN_OPTIONS = 4;
const MAX_OPTIONS = 6;

const QUESTION_TYPES = [
    'single'    => 'Single correct',
    'multiple'  => 'One or more correct',
    'numerical' => 'Numerical value',
    'passage'   => 'Passage based',
];

const ALLOWED_IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
const MAX_IMAGE_BYTES   = 3 * 1024 * 1024;

// ---- session ------------------------------------------------------
if (session_status() === PHP_SESSION_NONE) {
    // Scope the cookie to the app folder so two installs on one host
    // (live plus a staging copy) don't overwrite each other's login.
    session_set_cookie_params([
        'path'     => BASE_URL === '' ? '/' : BASE_URL . '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']),
    ]);
    session_name('pnq_' . substr(md5(BASE_URL . DB_NAME), 0, 8));
    session_start();
}

// ---- autoload lib/ ------------------------------------------------
spl_autoload_register(static function (string $class): void {
    $file = APP_ROOT . '/lib/' . $class . '.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

require_once APP_ROOT . '/lib/Helpers.php';

// Only the public pages (PublicSite::PAGES: the homepage, features,
// pricing, blog and the rest) and the files that describe the site to
// crawlers belong in search results. Every other page (sign-in, tests,
// results, staff) says so in a header, which also covers pages
// robots.txt lets a crawler fetch.
if (PHP_SAPI !== 'cli' && !headers_sent() && !PublicSite::indexable(app_page())) {
    header('X-Robots-Tag: noindex, nofollow');
}

// No other site may show our pages in a frame, where a hidden staff
// button could be clicked for someone (clickjacking); our own windows
// (the student view, the notes reader) are same-origin and still work.
// The PHP version is not announced. HSTS only over HTTPS: sent over
// plain HTTP, a browser ignores it, and localhost stays on HTTP.
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header_remove('X-Powered-By');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

// Last, because it needs the session, the database and Auth.
maintenance_gate();
