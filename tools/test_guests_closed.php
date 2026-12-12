<?php
// Guests closed (super admin: Student sign-in "Required", 2.12.1): the public
// pages stop offering or explaining the guest's way, say how to make a free
// account while sign-up is open, and point visitors to the demo instead.
// The guest's result link keeps working: tools/test_result_link.php.
//     php tools/test_guests_closed.php
require __DIR__ . '/../config/config.php';
const BASE = 'http://localhost/pn-mcq/';
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok || $d === '' ? '' : "  -- $d") . "\n"; }
function fetch(string $p, ?string &$loc = null): string
{
    $c = curl_init(BASE . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);
    $raw = (string)curl_exec($c);
    $hs = (int)curl_getinfo($c, CURLINFO_HEADER_SIZE);
    curl_close($c);
    preg_match('/^Location:\s*(.+)$/mi', substr($raw, 0, $hs), $m);
    $loc = trim($m[1] ?? '');
    return html_entity_decode(substr($raw, $hs), ENT_QUOTES);
}
function clean(string $h): bool { return !preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|Uncaught |Something went wrong/i', $h); }

$before = get_setting('student_login');
try {
    set_setting('student_login', 'optional');
    $h = fetch('');
    check('guests open: the homepage offers the guest\'s way', str_contains($h, 'Continue as a guest') && clean($h));
    if (PublicSite::has('group-tests')) {
        check('guests open: the group tests page answers the guest\'s question', str_contains(fetch('group-tests'), 'Can a guest join a group test?'));
    }

    set_setting('student_login', 'required');
    $signup = Student::signupOpen();
    $demo = StudentDemo::offered();

    $h = fetch('');
    check('the homepage offers no guest\'s way', !str_contains($h, 'Continue as a guest') && str_contains($h, 'Sign in') && clean($h));
    check('the homepage offers an account while sign-up is open', !$signup || str_contains($h, 'Create an account'));
    check('the homepage offers the demo while it is ready', !$demo || str_contains($h, 'Try the app first'));
    check('the homepage says how to make a free account', !$signup || str_contains($h, 'Make a free account with your email'));
    check('and never that guests may start', !str_contains($h, 'start as a guest') && !str_contains($h, 'Type your name and start'));
    check('the top bar\'s button is not a second "Sign in"', str_contains($h, 'Get started') && !str_contains($h, 'Sign in to start'));

    $h = fetch('student/login.php');
    check('the sign-in page has no guest link', !str_contains($h, 'Continue as a guest') && clean($h));
    check('the sign-in page offers the demo instead', !$demo || str_contains($h, 'Try the app first'));

    fetch('student/info.php', $loc);
    check('the guest form sends to sign-in', str_contains($loc, 'login.php'), $loc);

    if (PublicSite::has('pricing')) {
        $h = fetch('pricing');
        check('pricing has no guest column or guest note', !preg_match('/<th[^>]*>\s*Guest\s*</', $h) && !str_contains($h, 'a guest: in all') && clean($h));
    }
    if (PublicSite::has('faq')) {
        $h = fetch('faq');
        check('the FAQ asks no account of the guest kind', !str_contains($h, 'start as a guest') && !str_contains($h, 'To start as a guest') && clean($h));
        check('the FAQ says an account is free while sign-up is open', !$signup || str_contains($h, 'Yes, a free one.'));
        check('and that a mobile number is optional, as the form says', !$signup || str_contains($h, 'A mobile number is optional.'));
    }
    if (PublicSite::has('how-it-works')) {
        $h = fetch('how-it-works');
        check('how it works leaves out papers sat as a guest', !str_contains($h, 'Papers you sat as a guest') && clean($h));
    }
    if (PublicSite::has('group-tests')) {
        check('the group tests page leaves the guest\'s question out', !str_contains(fetch('group-tests'), 'Can a guest join a group test?'));
    }
    $h = fetch('llms.txt');
    check('llms.txt tells no guest\'s way', !str_contains($h, 'start as a guest') && !str_contains($h, 'Continue as a guest'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $before === null ? Db::run("DELETE FROM app_settings WHERE setting_key = 'student_login'") : set_setting('student_login', (string)$before);
    echo "\n$pass passed, $fail failed\n";
}
