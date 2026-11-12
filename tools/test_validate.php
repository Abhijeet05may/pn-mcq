<?php
// What a student may type (lib/Validate.php): names of letters and
// spaces, ten-digit Indian mobiles, ordinary emails, passwords of eight
// or more typed twice.
//
//     php tools/test_validate.php

declare(strict_types=1);

require __DIR__ . '/../config/config.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
}
/** The cleaned value, or "!message" when refused. */
function v(callable $f): string
{
    try {
        return (string)$f();
    } catch (RuntimeException $e) {
        return '!' . $e->getMessage();
    }
}

check('a name with spaces', v(fn() => Validate::name('  Abhijeet   Kumar ')) === 'Abhijeet Kumar');
check('a Hindi name', v(fn() => Validate::name('अभिजीत कुमार')) === 'अभिजीत कुमार');
check('no digits in a name', str_starts_with(v(fn() => Validate::name('Abhi 2')), '!'));
check('no symbols in a name', str_starts_with(v(fn() => Validate::name('A. Kumar')), '!') && str_starts_with(v(fn() => Validate::name('<b>x</b>')), '!'));
check('a name is needed', str_starts_with(v(fn() => Validate::name('   ')), '!'));
check('one letter is not a name', str_starts_with(v(fn() => Validate::name('A')), '!'));

check('a ten-digit mobile', v(fn() => Validate::phone('9876543210')) === '9876543210');
check('an empty optional mobile', v(fn() => Validate::phone('')) === '');
check('an empty required mobile', str_starts_with(v(fn() => Validate::phone('', true)), '!'));
check('nine digits: all 10 needed', str_contains(v(fn() => Validate::phone('987654321')), 'all 10'));
check('eleven digits refused', str_contains(v(fn() => Validate::phone('98765432101')), 'more than 10'));
check('spaces or +91 refused', str_starts_with(v(fn() => Validate::phone('98765 43210')), '!') && str_starts_with(v(fn() => Validate::phone('+919876543210')), '!'));
check('must start 6 to 9', str_contains(v(fn() => Validate::phone('1234567890')), 'starts with'));

check('an email with digits and a dot', v(fn() => Validate::email(' AbhijeetKumar.05May@Gmail.com ')) === 'abhijeetkumar.05may@gmail.com');
check('plus, underscore and hyphen', v(fn() => Validate::email('a_b-c+tag@my-site.co.in')) === 'a_b-c+tag@my-site.co.in');
foreach (['plain', 'a@b', 'a b@c.com', 'a@b..com', '.a@b.com', 'a.@b.com', 'a@b.c', "a@b.com\nBcc:x@y.com", 'a<b>@c.com', 'a@@b.com'] as $bad) {
    check('refused: ' . json_encode($bad), str_starts_with(v(fn() => Validate::email($bad)), '!'));
}
check('an empty optional email', v(fn() => Validate::email('', false)) === '');

check('a good password', v(fn() => Validate::password('secret-123', 'secret-123')) === 'secret-123');
check('seven characters are too few', str_contains(v(fn() => Validate::password('1234567', '1234567')), 'at least 8'));
check('the two must match', str_contains(v(fn() => Validate::password('secret-123', 'secret-124')), 'not the same'));
check('more than 72 bytes refused', str_starts_with(v(fn() => Validate::password(str_repeat('a', 73), str_repeat('a', 73))), '!'));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
