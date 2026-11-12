<?php
// A stand-in mail server for tools/test_otp.php: plain SMTP on 127.0.0.1,
// one connection, AUTH LOGIN with the password "right", and the message
// it receives written to a file. Never used by the app itself.
//
//     php tools/fake_smtp.php <port> <out-file>

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$port = (int)($argv[1] ?? 2525);
$out  = (string)($argv[2] ?? sys_get_temp_dir() . '/fake_smtp.eml');

$srv = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if (!$srv) {
    fwrite(STDERR, "cannot listen: $errstr\n");
    exit(1);
}
$c = @stream_socket_accept($srv, 20);
if (!$c) {
    exit(1);
}
$say = static fn(string $s) => fwrite($c, $s . "\r\n");
$say('220 fake.local ESMTP ready');
$step = '';
$log = [];
while (($line = fgets($c)) !== false) {
    $line = rtrim($line, "\r\n");
    $log[] = $line;
    if ($step === 'user') { $step = 'pass'; $say('334 UGFzc3dvcmQ6'); continue; }
    if ($step === 'pass') {
        $step = '';
        base64_decode($line) === 'right' ? $say('235 2.7.0 Authentication successful') : $say('535 5.7.8 Authentication failed');
        continue;
    }
    if ($step === 'data') {
        $data = $line . "\r\n";
        while (($l = fgets($c)) !== false) {
            if ($l === ".\r\n") break;
            $data .= $l;
        }
        file_put_contents($out, implode("\n", $log) . "\n---DATA---\n" . $data);
        $step = '';
        $say('250 2.0.0 queued');
        continue;
    }
    $cmd = strtoupper(substr($line, 0, 4));
    match (true) {
        $cmd === 'EHLO' => $say("250-fake.local\r\n250 AUTH LOGIN PLAIN"),
        $line === 'AUTH LOGIN' => ($step = 'user') && $say('334 VXNlcm5hbWU6'),
        str_starts_with($line, 'MAIL FROM:') => $say('250 2.1.0 ok'),
        str_starts_with($line, 'RCPT TO:') => $say('250 2.1.5 ok'),
        $line === 'DATA' => ($step = 'data') && $say('354 go ahead'),
        $line === 'QUIT' => $say('221 bye'),
        default => $say('502 unknown'),
    };
    if ($line === 'QUIT') break;
}
fclose($c);
