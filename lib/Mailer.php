<?php

/**
 * Outgoing email: sign-in codes now, receipts later.
 *
 * No library (no Composer on the host), so this speaks SMTP itself:
 * SSL on 465 or STARTTLS on 587, AUTH LOGIN, one message per call. The
 * host's own mail server (Hostinger: smtp.hostinger.com, 465, the full
 * address as the user) is the expected one. PHP's mail() is the
 * fallback where a server allows nothing else; it lands in spam more.
 *
 * Settings come from super/signin.php, or from 'mail' in the credentials
 * file, which wins:
 *     'mail' => ['host' => ..., 'port' => 465, 'secure' => 'ssl',
 *                'user' => ..., 'pass' => ..., 'from' => ..., 'from_name' => ...]
 * 'driver' => 'file' there writes each message to logs/mail-outbox/
 * instead of sending it (tests). On this machine, with nothing set up,
 * that is what happens too, so a code can be read while building.
 */

declare(strict_types=1);

final class Mailer
{
    private const TIMEOUT = 15;

    /** Every setting, credentials first. */
    public static function config(): array
    {
        $c = MAIL_CRED ?? [
            'driver'    => get_setting('mail_driver') ?: 'smtp',
            'host'      => get_setting('mail_host') ?? '',
            'port'      => (int)(get_setting('mail_port') ?: 465),
            'secure'    => get_setting('mail_secure') ?: 'ssl',
            'user'      => get_setting('mail_user') ?? '',
            'pass'      => Secret::setting('mail_pass') ?? '',
            'from'      => get_setting('mail_from') ?? '',
            'from_name' => get_setting('mail_from_name') ?? '',
        ];
        $c += ['driver' => 'smtp', 'host' => '', 'port' => 465, 'secure' => 'ssl', 'user' => '', 'pass' => '', 'from' => '', 'from_name' => ''];
        $c['from_name'] = trim((string)$c['from_name']) !== '' ? (string)$c['from_name'] : brand_name();
        // Nothing set up on a development machine: keep the mail on disk.
        if (MAIL_CRED === null && APP_ENV === 'development' && $c['driver'] === 'smtp' && trim((string)$c['host']) === '') {
            $c['driver'] = 'file';
        }
        return $c;
    }

    public static function fromCredentials(): bool
    {
        return MAIL_CRED !== null;
    }

    /** Can a message be sent at all? */
    public static function configured(): bool
    {
        $c = self::config();
        return match ($c['driver']) {
            'file'  => true,
            'mail'  => filter_var($c['from'], FILTER_VALIDATE_EMAIL) !== false,
            default => trim((string)$c['host']) !== '' && $c['user'] !== '' && $c['pass'] !== ''
                       && filter_var($c['from'], FILTER_VALIDATE_EMAIL) !== false,
        };
    }

    /**
     * Send one message.
     *
     * @throws RuntimeException with a message safe to show staff
     */
    public static function send(string $to, string $subject, string $text, ?string $html = null): void
    {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) {
            throw new RuntimeException('That email address does not look right.');
        }
        if (!self::configured()) {
            throw new RuntimeException('Email is not set up yet. A super admin sets it up under Sign-in & email.');
        }
        $c = self::config();
        $subject = trim(preg_replace('/[\r\n]+/', ' ', $subject) ?? '');
        $message = self::build($c, $to, $subject, $text, $html);

        match ($c['driver']) {
            'file'  => self::toFile($to, $message),
            'mail'  => self::phpMail($c, $to, $subject, $message),
            default => self::smtp($c, $to, $message),
        };
    }

    /** Where the file driver writes. Under logs/, which is never served. */
    public static function outboxDir(): string
    {
        return (string)(MAIL_CRED['dir'] ?? APP_ROOT . '/logs/mail-outbox');
    }

    // ---- the message ----------------------------------------------------

    /** Headers and body, CRLF throughout, ready for DATA. */
    private static function build(array $c, string $to, string $subject, string $text, ?string $html): string
    {
        $domain = substr(strrchr((string)$c['from'], '@') ?: '@localhost', 1);
        $h = [
            'Date: ' . date('r'),
            'From: ' . self::encodeHeader((string)$c['from_name']) . ' <' . $c['from'] . '>',
            'To: <' . $to . '>',
            'Subject: ' . self::encodeHeader($subject),
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
            'MIME-Version: 1.0',
        ];
        $part = static fn(string $type, string $body): string =>
            "Content-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . rtrim(chunk_split(base64_encode($body), 76, "\r\n"));
        if ($html === null) {
            return implode("\r\n", $h) . "\r\n" . $part('text/plain', $text) . "\r\n";
        }
        $b = 'b_' . bin2hex(random_bytes(8));
        $h[] = 'Content-Type: multipart/alternative; boundary="' . $b . '"';
        return implode("\r\n", $h) . "\r\n\r\n"
            . "--$b\r\n" . $part('text/plain', $text) . "\r\n"
            . "--$b\r\n" . $part('text/html', $html) . "\r\n"
            . "--$b--\r\n";
    }

    private static function encodeHeader(string $s): string
    {
        return preg_match('/^[\x20-\x7E]*$/', $s) ? $s : '=?UTF-8?B?' . base64_encode($s) . '?=';
    }

    // ---- drivers --------------------------------------------------------

    private static function toFile(string $to, string $message): void
    {
        $dir = self::outboxDir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('The test mailbox folder cannot be written.');
        }
        // Microseconds in the name, so files sort in the order sent even
        // when two go to one address within a second.
        $name = date('Ymd_His') . sprintf('%06d', (int)(fmod(microtime(true), 1) * 1e6)) . '_' . bin2hex(random_bytes(3))
            . '_' . preg_replace('/[^a-z0-9.@_-]/i', '_', $to) . '.eml';
        if (@file_put_contents($dir . '/' . $name, $message) === false) {
            throw new RuntimeException('The test mailbox folder cannot be written.');
        }
    }

    private static function phpMail(array $c, string $to, string $subject, string $message): void
    {
        // mail() takes the subject and To apart from the other headers.
        [$head, $body] = explode("\r\n\r\n", $message, 2) + [1 => ''];
        $headers = array_filter(explode("\r\n", $head), static fn($l) => !preg_match('/^(To|Subject):/i', $l));
        if (!@mail($to, self::encodeHeader($subject), $body, implode("\r\n", $headers), '-f' . $c['from'])) {
            throw new RuntimeException('The server would not send the email (PHP mail). Try the SMTP setting instead.');
        }
    }

    private static function smtp(array $c, string $to, string $message): void
    {
        if (!function_exists('stream_socket_client')) {
            throw new RuntimeException('This server cannot open a connection to a mail server. Try the PHP mail setting.');
        }
        $secure = in_array($c['secure'], ['ssl', 'tls', 'none'], true) ? $c['secure'] : 'ssl';
        $host = (string)$c['host'];
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . (int)$c['port'],
            $errno, $errstr, self::TIMEOUT, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            throw new RuntimeException('Could not reach the mail server ' . $host . ' on port ' . (int)$c['port'] . '. Check the server name, port and security.');
        }
        stream_set_timeout($fp, self::TIMEOUT);
        try {
            $helo = preg_replace('/[^a-z0-9.-]/i', '', substr(strrchr((string)$c['from'], '@') ?: '@localhost', 1)) ?: 'localhost';
            self::expect($fp, 220, 'greeting');
            self::cmd($fp, "EHLO $helo", 250, 'EHLO');
            if ($secure === 'tls') {
                self::cmd($fp, 'STARTTLS', 220, 'STARTTLS');
                if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('The secure connection to the mail server failed (STARTTLS).');
                }
                self::cmd($fp, "EHLO $helo", 250, 'EHLO');
            }
            self::cmd($fp, 'AUTH LOGIN', 334, 'sign-in');
            self::cmd($fp, base64_encode((string)$c['user']), 334, 'sign-in');
            self::cmd($fp, base64_encode((string)$c['pass']), 235, 'sign-in (check the email address and password)');
            self::cmd($fp, 'MAIL FROM:<' . $c['from'] . '>', 250, 'sender');
            self::cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251], 'recipient');
            self::cmd($fp, 'DATA', 354, 'message');
            // A line that starts with a dot gets a second one (RFC 5321).
            $data = preg_replace('/^\./m', '..', $message);
            self::cmd($fp, rtrim($data, "\r\n") . "\r\n.", 250, 'message');
            @fwrite($fp, "QUIT\r\n");
        } finally {
            fclose($fp);
        }
    }

    /** @param int|int[] $want */
    private static function cmd($fp, string $line, int|array $want, string $step): void
    {
        if (@fwrite($fp, $line . "\r\n") === false) {
            throw new RuntimeException("The mail server closed the connection ($step).");
        }
        self::expect($fp, $want, $step);
    }

    /** Read a reply (several lines, the last with a space after the code). */
    private static function expect($fp, int|array $want, string $step): void
    {
        $reply = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $reply .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        $code = (int)substr($reply, 0, 3);
        if (!in_array($code, (array)$want, true)) {
            $said = trim(preg_replace('/\s+/', ' ', $reply) ?? '');
            throw new RuntimeException("The mail server refused the $step: " . ($said !== '' ? mb_substr($said, 0, 160) : 'no answer') . '.');
        }
    }
}
