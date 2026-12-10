<?php

/**
 * Emails with news: queued by the page that has the news, sent by
 * cron/mail.php (migration 021). The only reader and writer of
 * mail_queue and mail_optouts.
 *
 * A page never waits on the mail server: queue() writes a row and
 * returns. sendDue() sends what is due, a batch at a time, and retries a
 * failure twice, a quarter of an hour apart, then gives up and keeps the
 * error for staff. The same news is never queued twice for one address:
 * (kind, ref, to_email) is unique.
 *
 * Every optional email carries a link that stops that kind for that
 * address, with no sign-in (a parent has none). The link is signed with
 * APP_KEY, so nobody can stop someone else's emails by editing it.
 * Essential emails (a receipt, the answer to a request) have no such
 * link and ignore the stop list.
 *
 * Sign-in codes are not queued; Otp sends them at once.
 */

declare(strict_types=1);

final class Notify
{
    /**
     * What we send. "optional" ones can be stopped by the person;
     * "student" ones appear as switches on the student's profile.
     */
    public const KINDS = [
        'test_result'    => ['label' => 'I finish a test (my result)',     'optional' => true,  'student' => true],
        'doubt_answered' => ['label' => 'A teacher answers my doubt',      'optional' => true,  'student' => true],
        'mock_open'      => ['label' => 'A new mock paper opens',          'optional' => true,  'student' => true],
        'plan_expiry'    => ['label' => 'My plan is about to end',         'optional' => true,  'student' => true],
        // A teacher user's paper builder access ending (1.77.0); not a student's switch.
        'tutor_access'   => ['label' => 'My paper builder access is about to end', 'optional' => true, 'student' => false],
        'new_notes'      => ['label' => 'New study notes are added (once a day)', 'optional' => true, 'student' => true],
        'group_reminder' => ['label' => 'A group test I am in is about to start', 'optional' => true, 'student' => true],
        'new_device'     => ['label' => 'My account is signed in on a new device', 'optional' => true, 'student' => true],
        // Classes of the student's batches (lib/Timetable.php, Phase 10.1).
        'class_today'    => ['label' => 'Today\'s classes (one email each morning)', 'optional' => true, 'student' => true],
        'class_changed'  => ['label' => 'A class of mine is cancelled or moved', 'optional' => true, 'student' => true],
        // Homework and class tests (lib/Homework.php, lib/TeacherTest.php, Phase 10.2).
        'homework_new'   => ['label' => 'Homework is set for me', 'optional' => true, 'student' => true],
        'homework_due'   => ['label' => 'Homework I have not handed in is due within a day', 'optional' => true, 'student' => true],
        'class_test_new' => ['label' => 'A class test or DPP is set for me', 'optional' => true, 'student' => true],
        'class_test_due' => ['label' => 'A class test or DPP I have not done closes within a day', 'optional' => true, 'student' => true],
        // Conversations (lib/Chat.php, migration 071): at most one an hour per conversation.
        'ptm'            => ['label' => 'Parent-teacher meetings: a new one to book, a reminder the day before, and one called off', 'optional' => true, 'student' => false],
        'bulk'           => ['label' => 'Messages from the institute to many students or parents', 'optional' => true, 'student' => true],
        'chat_unread'    => ['label' => 'A message is waiting for me (at most one email an hour)', 'optional' => true, 'student' => true],
        'group_invite'   => ['label' => 'A teacher invites me to a group test', 'optional' => false, 'student' => false],
        // To a parent or guardian (lib/Guardian.php, migration 054).
        'parent_invite'  => ['label' => 'A parent account is made for a student', 'optional' => false, 'student' => false],
        'parent_added'   => ['label' => 'A student named this email as their parent\'s', 'optional' => false, 'student' => false],
        'absent_alert'   => ['label' => 'A parent: my child was marked absent', 'optional' => true, 'student' => false],
        // Institute fees (lib/Fees.php, migration 055): a service message, so no stop link.
        'fee_reminder'   => ['label' => 'A fee instalment is due or late', 'optional' => false, 'student' => false],
        'staff_digest'   => ['label' => 'Daily summary for staff',         'optional' => true,  'student' => false],
        'risk_weekly'    => ['label' => 'Students at risk: the week\'s counts, for staff', 'optional' => true, 'student' => false],
        'survey_open'    => ['label' => 'A feedback survey is open for me', 'optional' => true, 'student' => true],
        'ticket_reply'   => ['label' => 'The office answers my ticket', 'optional' => true, 'student' => true],
        'welcome'        => ['label' => 'Welcome to a new account',        'optional' => false, 'student' => false],
        'result_link'    => ['label' => 'A guest\'s link to their result', 'optional' => false, 'student' => false],
        'receipt'        => ['label' => 'A receipt for a payment',         'optional' => false, 'student' => false],
        'contact_receipt' => ['label' => 'We have your message (Contact page)', 'optional' => false, 'student' => false],
        'contact_staff'  => ['label' => 'A new Contact page message, for staff', 'optional' => false, 'student' => false],
        // The admission form (lib/Admission.php, migration 085).
        'admission_received' => ['label' => 'We have your admission form', 'optional' => false, 'student' => false],
        'admission_staff'    => ['label' => 'A new admission form, for staff', 'optional' => false, 'student' => false],
        'admission_refused'  => ['label' => 'An admission form is refused', 'optional' => false, 'student' => false],
        'staff_alert'    => ['label' => 'Staff sign-ins and locks, for the super admin', 'optional' => false, 'student' => false],
        // Sent at once (sendNow), kept only as a record in the Email log.
        'signin_code'    => ['label' => 'A sign-in code (the code is not kept)', 'optional' => false, 'student' => false],
        'parent_notice'  => ['label' => 'A parent told their child uses the site', 'optional' => false, 'student' => false],
        'mail_test'      => ['label' => 'A test email from the super admin', 'optional' => false, 'student' => false],
    ];

    /** Kinds whose stored copy is not the email sent, so it cannot be sent again. */
    public const NOT_RESENDABLE = ['signin_code'];

    /** Settings cron/mail.php writes about itself. */
    public const CRON_STARTED = 'mail_cron_started_at';
    public const CRON_DONE    = 'mail_cron_done_at';
    public const CRON_ERROR   = 'mail_cron_error';

    /**
     * How the mail job is doing, for the Email log.
     *
     * @return array{started:?string,done:?string,error:?string,error_at:?string,state:string}
     *         state: 'never', 'ok', 'late' (not finished for 15 minutes), 'failing'
     */
    public static function cronStatus(): array
    {
        $started = get_setting(self::CRON_STARTED) ?: null;
        $done = get_setting(self::CRON_DONE) ?: null;
        [$errAt, $err] = array_pad(explode('|', (string)get_setting(self::CRON_ERROR), 2), 2, null);
        $errAt = $errAt ?: null;
        $state = match (true) {
            $started === null                                                         => 'never',
            $errAt !== null && ($done === null || strtotime($errAt) > strtotime($done)) => 'failing',
            $done === null || strtotime($done) < time() - 900                         => 'late',
            default                                                                   => 'ok',
        };
        return ['started' => $started, 'done' => $done, 'error' => $err ?: null, 'error_at' => $errAt, 'state' => $state];
    }

    /** Every optional kind at once, on the stop list. */
    public const ALL = 'all';

    public const MAX_TRIES = 3;
    public const BATCH = 40;

    /** Set by a test that has switched the mail driver to "file", to queue example.com addresses. */
    public static bool $allowExampleDomains = false;

    // ---- queueing ------------------------------------------------------------

    /**
     * Put one email in the queue.
     *
     * @param string[] $paras plain-text paragraphs, escaped for the HTML copy
     * @param array{0:string,1:string}|null $button [label, full address]
     * @return bool false when not queued: a bad address, stopped, or already queued
     */
    public static function queue(string $to, string $kind, string $subject, array $paras, ?array $button = null, ?string $ref = null): bool
    {
        $to = mb_strtolower(trim($to));
        if (!isset(self::KINDS[$kind]) || !filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) {
            return false;
        }
        // Domains kept for examples and tests (RFC 2606) never receive mail;
        // the test suites use them, and this machine's mail server is real.
        if (!self::$allowExampleDomains && self::reserved($to)) {
            return false;
        }
        $optional = self::KINDS[$kind]['optional'];
        if ($optional && self::stopped($to, $kind)) {
            return false;
        }
        [$text, $html] = self::render($subject, $paras, $button, $optional ? self::stopUrl($to, $kind) : null);
        $stmt = Db::run(
            'INSERT IGNORE INTO mail_queue (to_email, kind, ref, subject, body_text, body_html) VALUES (?, ?, ?, ?, ?, ?)',
            [$to, $kind, $ref, mb_substr($subject, 0, 200), $text, $html]
        );
        return $stmt->rowCount() > 0;
    }

    /**
     * Send one email now, not through the queue, and keep a record of it
     * in mail_queue as via 'direct', so the Email log shows every email
     * that went out. Sign-in codes, staff alerts, tests and a parent's
     * notice come this way.
     *
     * @param array{subject?:string,text?:string} $keep what to keep instead
     *        of the email itself: a sign-in code is never stored
     * @param bool $queueOnFail when sending fails, leave the record queued
     *        for cron/mail.php to try again (and do not throw)
     * @throws RuntimeException when sending fails and $queueOnFail is false
     */
    public static function sendNow(string $to, string $kind, string $subject, string $text, ?string $html = null, array $keep = [], bool $queueOnFail = false): void
    {
        $err = null;
        try {
            Mailer::send($to, $subject, $text, $html);
        } catch (Throwable $e) {
            $err = $e;
        }
        $hidden = array_key_exists('text', $keep);
        // A test address (example.com and the like) is never a real inbox:
        // the test suites send there, and their codes would fill the log.
        if (!self::$allowExampleDomains && self::reserved($to)) {
            if ($err !== null && !$queueOnFail) {
                throw $err instanceof RuntimeException ? $err : new RuntimeException($err->getMessage(), 0, $err);
            }
            return;
        }
        try {
            Db::insert('mail_queue', [
                'to_email'   => mb_substr(mb_strtolower(trim($to)), 0, 160),
                'kind'       => $kind,
                'via'        => 'direct',
                'subject'    => mb_substr((string)($keep['subject'] ?? $subject), 0, 200),
                'body_text'  => $hidden ? (string)$keep['text'] : $text,
                'body_html'  => $hidden ? null : $html,
                'status'     => $err === null ? 'sent' : ($queueOnFail ? 'queued' : 'failed'),
                'tries'      => 1,
                'last_error' => $err === null ? null : mb_substr($err->getMessage(), 0, 250),
                'send_after' => date('Y-m-d H:i:s', time() + ($err !== null && $queueOnFail ? 300 : 0)),
                'sent_at'    => $err === null ? date('Y-m-d H:i:s') : null,
            ]);
        } catch (Throwable $e) {
            // A record that cannot be written (a copy before migration 040)
            // never stops an email: the sign-in code matters more than its log.
            error_log('Email log not written: ' . $e->getMessage());
        }
        if ($err !== null && !$queueOnFail) {
            throw $err instanceof RuntimeException ? $err : new RuntimeException($err->getMessage(), 0, $err);
        }
    }

    /** An address at a domain kept for examples and tests (RFC 2606, RFC 6761). */
    private static function reserved(string $to): bool
    {
        return (bool)preg_match('/@(?:[^@]+\.)?(?:example\.(?:com|net|org)|[^@]+\.(?:test|invalid|example|localhost))$/', mb_strtolower(trim($to)));
    }

    // ---- the Email log (super/mail_log.php) ----------------------------------------

    /**
     * One page of the log, newest first.
     *
     * @param array{status?:string,kind?:string,q?:string,from?:string,to?:string} $f
     * @return array{rows:array,total:int}
     */
    public static function log(array $f, int $page, int $per = 50): array
    {
        $w = ['1=1'];
        $p = [];
        $status = (string)($f['status'] ?? '');
        if ($status === 'waiting') {
            $w[] = "status = 'queued'";
        } elseif (in_array($status, ['sent', 'failed'], true)) {
            $w[] = 'status = ?';
            $p[] = $status;
        }
        if (!empty($f['kind']) && isset(self::KINDS[$f['kind']])) {
            $w[] = 'kind = ?';
            $p[] = $f['kind'];
        }
        if (($q = trim((string)($f['q'] ?? ''))) !== '') {
            $w[] = '(to_email LIKE ? OR subject LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($p, $like, $like);
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (!empty($f[$k]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f[$k])) {
                $w[] = "created_at $op ?";
                $p[] = $f[$k] . ($k === 'from' ? ' 00:00:00' : ' 23:59:59');
            }
        }
        $where = implode(' AND ', $w);
        $total = (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE $where", $p);
        $off = max(0, ($page - 1) * $per);
        $rows = Db::all(
            "SELECT id, to_email, kind, via, ref, subject, status, tries, last_error, send_after, sent_at, created_at
               FROM mail_queue WHERE $where ORDER BY id DESC LIMIT $per OFFSET $off",
            $p
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /** One email with its body, for the preview. */
    public static function one(int $id): ?array
    {
        return Db::one('SELECT * FROM mail_queue WHERE id = ?', [$id]);
    }

    /** Send a failed email again: back in the queue, its tries counted afresh. */
    public static function retry(int $id): bool
    {
        $row = self::one($id);
        if (!$row || $row['status'] !== 'failed' || in_array($row['kind'], self::NOT_RESENDABLE, true)) {
            return false;
        }
        return Db::run("UPDATE mail_queue SET status = 'queued', tries = 0, last_error = NULL, send_after = NOW() WHERE id = ? AND status = 'failed'",
            [$id])->rowCount() === 1;
    }

    /** Stop a waiting email. Kept, marked failed with who stopped it. */
    public static function cancel(int $id, string $by): bool
    {
        return Db::run("UPDATE mail_queue SET status = 'failed', last_error = ? WHERE id = ? AND status = 'queued'",
            [mb_substr('Cancelled by ' . $by, 0, 250), $id])->rowCount() === 1;
    }

    /** The plain and HTML copies of one email, in one plain layout. */
    private static function render(string $subject, array $paras, ?array $button, ?string $stopUrl): array
    {
        $brand = brand_name();
        $text = implode("\n\n", $paras);
        $html = '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.5;color:#1f2937;max-width:520px">';
        foreach ($paras as $p) {
            $html .= '<p style="margin:0 0 14px">' . nl2br(e($p)) . '</p>';
        }
        if ($button) {
            $text .= "\n\n" . $button[0] . ': ' . $button[1];
            $html .= '<p style="margin:20px 0"><a href="' . e($button[1]) . '" style="background:#0f6e8c;color:#ffffff;text-decoration:none;'
                . 'padding:11px 18px;border-radius:8px;font-weight:600;display:inline-block">' . e($button[0]) . '</a></p>';
        }
        $text .= "\n\n— $brand";
        $html .= '<p style="color:#6b7280;margin:18px 0 0">— ' . e($brand) . '</p>';
        if ($stopUrl) {
            $text .= "\n\nTo stop these emails: $stopUrl";
            $html .= '<p style="color:#9ca3af;font-size:12px;margin:18px 0 0">You get this email because of your account or a test on ' . e($brand)
                . '. <a href="' . e($stopUrl) . '" style="color:#9ca3af">Stop these emails</a>.</p>';
        }
        $html .= '</div>';
        return [$text, $html];
    }

    // ---- the stop list -----------------------------------------------------------

    public static function stopped(string $email, string $kind): bool
    {
        return (bool)Db::value('SELECT 1 FROM mail_optouts WHERE email = ? AND kind IN (?, ?) LIMIT 1',
            [mb_strtolower(trim($email)), $kind, self::ALL]);
    }

    public static function stop(string $email, string $kind): void
    {
        if ($kind === self::ALL || (isset(self::KINDS[$kind]) && self::KINDS[$kind]['optional'])) {
            Db::run('INSERT IGNORE INTO mail_optouts (email, kind) VALUES (?, ?)', [mb_strtolower(trim($email)), $kind]);
        }
    }

    public static function resume(string $email, string $kind): void
    {
        Db::run('DELETE FROM mail_optouts WHERE email = ? AND kind = ?', [mb_strtolower(trim($email)), $kind]);
    }

    /** Signs a stop link, so only the person the email went to can use it. */
    public static function token(string $email, string $kind): string
    {
        return substr(hash_hmac('sha256', 'stop|' . mb_strtolower(trim($email)) . '|' . $kind, APP_KEY), 0, 32);
    }

    public static function stopUrl(string $email, string $kind): string
    {
        return self::siteUrl('unsubscribe.php?' . http_build_query(['e' => mb_strtolower(trim($email)), 'k' => $kind, 't' => self::token($email, $kind)]));
    }

    /**
     * A full address for a link in an email. The cron job has no web
     * address of its own, so it uses the one saved on Sign-in & email
     * ("site_address"); a page falls back to its own.
     */
    public static function siteUrl(string $path = ''): string
    {
        $base = rtrim(trim((string)get_setting('site_address')), '/');
        return $base !== '' ? $base . '/' . ltrim($path, '/') : public_url($path);
    }

    /**
     * Can links be written here? On a web page always (its own address);
     * from the cron job only once the site address is saved, because a
     * command line does not know the site's address or folder.
     */
    public static function canLink(): bool
    {
        return PHP_SAPI !== 'cli' || trim((string)get_setting('site_address')) !== '';
    }

    // ---- sending -------------------------------------------------------------------

    /**
     * Send what is due, oldest first. One run at a time (a lock), so two
     * overlapping cron runs never send the same row twice.
     *
     * @return array{sent:int,failed:int,retry:int,note:?string}
     */
    public static function sendDue(int $limit = self::BATCH): array
    {
        $out = ['sent' => 0, 'failed' => 0, 'retry' => 0, 'note' => null];
        if (!Mailer::configured()) {
            $out['note'] = 'Email is not set up; nothing sent.';
            return $out;
        }
        if (!(int)Db::value("SELECT GET_LOCK('pn_mail_queue', 0)")) {
            $out['note'] = 'Another run is sending.';
            return $out;
        }
        try {
            $rows = Db::all("SELECT * FROM mail_queue WHERE status = 'queued' AND send_after <= NOW() ORDER BY id LIMIT " . max(1, $limit));
            foreach ($rows as $r) {
                try {
                    Mailer::send((string)$r['to_email'], (string)$r['subject'], (string)$r['body_text'], $r['body_html'] ?: null);
                    Db::run("UPDATE mail_queue SET status = 'sent', sent_at = NOW(), tries = tries + 1, last_error = NULL WHERE id = ?", [(int)$r['id']]);
                    $out['sent']++;
                } catch (Throwable $e) {
                    // The server's words, never the address: logs are not for personal data.
                    $why = mb_substr($e->getMessage(), 0, 250);
                    error_log('mail queue #' . (int)$r['id'] . ' (' . $r['kind'] . '): ' . $why);
                    $tries = (int)$r['tries'] + 1;
                    if ($tries >= self::MAX_TRIES) {
                        Db::run("UPDATE mail_queue SET status = 'failed', tries = ?, last_error = ? WHERE id = ?", [$tries, $why, (int)$r['id']]);
                        $out['failed']++;
                    } else {
                        Db::run('UPDATE mail_queue SET tries = ?, last_error = ?, send_after = NOW() + INTERVAL ? MINUTE WHERE id = ?',
                            [$tries, $why, 15 * $tries, (int)$r['id']]);
                        $out['retry']++;
                    }
                }
            }
        } finally {
            Db::value("SELECT RELEASE_LOCK('pn_mail_queue')");
        }
        set_setting('last_mail_run_at', date('Y-m-d H:i:s'));
        return $out;
    }

    /** For the super admin's page: what is waiting, what failed, what went today. */
    public static function status(): array
    {
        return [
            'queued'  => (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE status = 'queued'"),
            'failed'  => (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE status = 'failed' AND created_at >= NOW() - INTERVAL 7 DAY"),
            'sent24'  => (int)Db::value("SELECT COUNT(*) FROM mail_queue WHERE status = 'sent' AND sent_at >= NOW() - INTERVAL 1 DAY"),
            'lastRun' => get_setting('last_mail_run_at'),
            'lastError' => Db::value("SELECT last_error FROM mail_queue WHERE last_error IS NOT NULL ORDER BY id DESC LIMIT 1"),
        ];
    }

    // ---- the news ---------------------------------------------------------------------

    /** A teacher answered a doubt: tell the student, once per doubt. */
    public static function doubtAnswered(int $doubtId): bool
    {
        $d = Db::one(
            'SELECT d.id, d.reply, s.name, s.email, q.question
               FROM doubts d JOIN students s ON s.id = d.student_id LEFT JOIN questions q ON q.id = d.question_id
              WHERE d.id = ? AND s.deleted_at IS NULL',
            [$doubtId]
        );
        if (!$d || trim((string)$d['email']) === '' || trim((string)$d['reply']) === '') {
            return false;
        }
        // A doubt with no test question (migration 067) is quoted by what the student wrote.
        $q = mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $d['question'] !== null ? RichText::plain((string)$d['question']) : (string)Db::value('SELECT body FROM doubts WHERE id = ?', [$doubtId]))), 0, 160, '…');
        return self::queue((string)$d['email'], 'doubt_answered', 'Your doubt has an answer', [
            'Hello ' . $d['name'] . ',',
            $d['question'] !== null ? 'A teacher has answered your doubt about this question:' : 'A teacher has answered your doubt:',
            '"' . $q . '"',
            // Who answered is for the admin only (Phase 1.2), never in the student's email.
            'Your teacher wrote: ' . mb_strimwidth((string)$d['reply'], 0, 1200, '…'),
        ], ['Open my doubts', self::siteUrl('student/doubts.php')], 'doubt:' . $doubtId);
    }

    /** A signed-in student finished a paper: their score, once per paper. */
    public static function testResult(array $attempt): bool
    {
        $s = Db::one('SELECT name, email FROM students WHERE id = ? AND deleted_at IS NULL', [(int)$attempt['student_id']]);
        if (!$s || trim((string)$s['email']) === '' || $attempt['status'] === 'in_progress') {
            return false;
        }
        $title = Attempt::title($attempt);
        $mins = max(1, (int)round((strtotime((string)$attempt['submitted_at']) - strtotime((string)$attempt['started_at'])) / 60));
        return self::queue((string)$s['email'], 'test_result', 'Your result: ' . $title, [
            'Hello ' . $s['name'] . ',',
            'Your test "' . $title . '" is marked.',
            Attempt::scoreLine($attempt) . ' Time taken: ' . $mins . ' min.',
            'Every answer, with its solution and where your marks went, is on your dashboard.',
        ], ['See my result', self::siteUrl('student/home.php')], 'result:' . (int)$attempt['id']);
    }

    /** A parent added to a student: how to sign in. Once per parent and child. */
    public static function parentInvite(string $email, string $name, string $child): bool
    {
        return self::queue($email, 'parent_invite', 'Your parent account on ' . brand_name(), [
            'Hello ' . $name . ',',
            brand_name() . ' has made a parent account for you, so you can follow ' . $child . '\'s classes, attendance, homework and test results.',
            'To sign in, open the parent sign-in page and enter this email address. We send you a code each time; there is no password to remember.',
        ], self::canLink() ? ['Parent sign-in', self::siteUrl('parent/login.php')] : null, 'parent:' . md5(mb_strtolower($email) . '|' . $child));
    }

    /**
     * A student named this email as their parent's or guardian's
     * (Guardian::fromStudent(), migration 084): how to sign in, and that
     * nothing is shown until they confirm. Once per student and address,
     * so taking the parent off and adding them again sends nothing more.
     */
    public static function parentAdded(string $email, string $child, int $studentId): bool
    {
        $page = self::canLink() ? self::siteUrl('parent/login.php') : public_url('parent/login.php');
        return self::queue($email, 'parent_added', $child . ' added you as their parent on ' . brand_name(), [
            'Hello,',
            $child . ' gave this email address as their parent\'s or guardian\'s on ' . brand_name() . ', the test website they use.',
            'With a parent account you can follow ' . $child . '\'s tests and results. Open the parent sign-in page (' . $page . ') and enter this email address: we send you a code each time, and there is no password. You will be asked to confirm that you are ' . $child . '\'s parent or guardian before anything is shown to you.',
            'If you are not, choose "Not my child" after signing in, or ignore this email: nothing about ' . $child . ' is shown to you, and you will not be emailed about them again.',
            'We keep ' . $child . '\'s name, email, mobile, test answers and marks to run their tests and results. The Privacy Policy is at ' . public_url('privacy.php') . '.',
        ], ['Parent sign-in', $page], 'parent:student:' . $studentId);
    }

    /** A parent told their child was marked absent from a class. Once per class and child. */
    public static function absentAlert(string $email, string $name, string $child, string $class, string $ref): bool
    {
        return self::queue($email, 'absent_alert', $child . ' was absent: ' . $class, [
            'Hello ' . $name . ',',
            $child . ' was marked absent from ' . $class . '.',
            'If this is a mistake, please contact the institute.',
        ], self::canLink() ? ['See attendance', self::siteUrl('parent/index.php')] : null, $ref);
    }

    /**
     * A class coming up was cancelled ($what 'cancelled') or moved
     * ('moved', $to the new day and time): every student of the batch now,
     * once per class, change and new time. $note is the word the students
     * read on their timetable.
     *
     * @return int emails queued
     */
    public static function classChanged(array $c, string $what, string $note, string $to = ''): int
    {
        if (!Features::on('timetable')) {
            return 0;
        }
        $label = trim(($c['subject_name'] ? $c['subject_name'] . ' ' : '') . 'class') . ' on ' . date('D j M', (int)strtotime($c['date'])) . ' at ' . Timetable::time($c['starts_at']);
        $subject = ($what === 'moved' ? 'Class moved: ' : 'Class cancelled: ') . $label;
        $ref = mb_substr('class:' . (int)$c['batch_id'] . ':' . $c['date'] . ':' . $c['starts_at'] . ':' . $what . ($to !== '' ? ':' . $to : ''), 0, 80);
        $n = 0;
        foreach (Db::all("SELECT s.id, s.name, s.email FROM students s WHERE s.is_active = 1 AND s.deleted_at IS NULL AND s.email IS NOT NULL AND s.email <> '' AND "
                         . Batch::memberSql('s'), [(int)$c['batch_id']]) as $st) {
            if (self::queue((string)$st['email'], 'class_changed', $subject, [
                'Hello ' . $st['name'] . ',',
                'Your ' . $label . ' (' . $c['batch_name'] . ') ' . ($what === 'moved' ? 'has been moved.' : 'is cancelled.'),
                $note,
            ], self::canLink() ? ['See my timetable', self::siteUrl('student/timetable.php')] : null, $ref)) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * New homework, to each student it is for ($to: id, name, email).
     *
     * @return int emails queued
     */
    public static function homeworkNew(array $hw, array $to): int
    {
        if (!Features::on('homework')) {
            return 0;
        }
        $n = 0;
        foreach ($to as $st) {
            if (self::queue((string)$st['email'], 'homework_new', 'New homework: ' . $hw['title'], [
                'Hello ' . $st['name'] . ',',
                'Your teacher has set homework' . ($hw['subject_name'] ? ' in ' . $hw['subject_name'] : '') . ': ' . $hw['title'] . '.',
                'It is due on ' . date('l j M, g:i a', (int)strtotime((string)$hw['due_at'])) . '.',
            ], self::canLink() ? ['See the homework', self::siteUrl('student/homework.php')] : null, 'hw:new:' . (int)$hw['id'])) {
                $n++;
            }
        }
        return $n;
    }

    /** Homework due within a day, to each student who has not handed it in. */
    public static function homeworkDue(array $hw, array $to): int
    {
        $n = 0;
        foreach ($to as $st) {
            if (self::queue((string)$st['email'], 'homework_due', 'Homework due ' . date('D g:i a', (int)strtotime((string)$hw['due_at'])) . ': ' . $hw['title'], [
                'Hello ' . $st['name'] . ',',
                'You have not handed in "' . $hw['title'] . '" yet. It is due on ' . date('l j M, g:i a', (int)strtotime((string)$hw['due_at'])) . '.',
            ], self::canLink() ? ['Hand it in', self::siteUrl('student/homework.php')] : null, 'hw:due:' . (int)$hw['id'])) {
                $n++;
            }
        }
        return $n;
    }

    /** A class test or DPP sent, to each student it is for. */
    public static function classTestNew(array $t, array $to): int
    {
        if (!Features::on(TeacherTest::feature($t))) {
            return 0;
        }
        $dpp = TeacherTest::kindOf($t) === 'dpp';
        // "DPP: Friction" is not sent as "DPP: DPP: Friction".
        $subject = stripos((string)$t['title'], TeacherTest::label($t)) === 0 ? (string)$t['title'] : TeacherTest::label($t) . ': ' . $t['title'];
        $n = 0;
        foreach ($to as $st) {
            if (self::queue((string)$st['email'], 'class_test_new', $subject, [
                'Hello ' . $st['name'] . ',',
                $dpp ? 'Your teacher has set a DPP to practise: ' . $t['title'] . '.' : 'Your teacher has set a class test: ' . $t['title'] . '.',
                'It opens on ' . date('l j M, g:i a', (int)strtotime((string)$t['opens_at'])) . ' and closes on ' . date('l j M, g:i a', (int)strtotime((string)$t['closes_at']))
                    . (TeacherTest::untimed($t) ? '. There is no time limit: hand it in before it closes.' : '. You get ' . (int)$t['duration_min'] . ' minutes once you start.'),
            ], self::canLink() ? [$dpp ? 'See my DPPs' : 'See my class tests', self::siteUrl(TeacherTest::listPage($t))] : null, 'ctest:new:' . (int)$t['id'])) {
                $n++;
            }
        }
        return $n;
    }

    /** A class test or DPP closing within a day, to each student who has not started it. */
    public static function classTestDue(array $t, array $to): int
    {
        $dpp = TeacherTest::kindOf($t) === 'dpp';
        $n = 0;
        foreach ($to as $st) {
            if (self::queue((string)$st['email'], 'class_test_due', TeacherTest::label($t) . ' closes ' . date('D g:i a', (int)strtotime((string)$t['closes_at'])) . ': ' . $t['title'], [
                'Hello ' . $st['name'] . ',',
                'You have not ' . ($dpp ? 'done' : 'sat') . ' "' . $t['title'] . '" yet. It closes on ' . date('l j M, g:i a', (int)strtotime((string)$t['closes_at'])) . '.',
            ], self::canLink() ? [$dpp ? 'Do the DPP' : 'Sit the test', self::siteUrl(TeacherTest::listPage($t))] : null, 'ctest:due:' . (int)$t['id'])) {
                $n++;
            }
        }
        return $n;
    }

    /** The hour the day's classes are sent (decision F42: one email each morning). */
    public const CLASS_HOUR = 7;

    /**
     * Once a day, from CLASS_HOUR: each student with an email gets the day's
     * classes of their batches in one email (none on a day without classes).
     * The day is remembered (setting class_today_sent), so the job does the
     * work once however often it runs.
     *
     * @return int emails queued
     */
    public static function queueClassToday(?int $now = null): int
    {
        $now ??= time();
        $today = date('Y-m-d', $now);
        if (!Features::on('timetable') || !Timetable::ready() || (int)date('G', $now) < self::CLASS_HOUR || get_setting('class_today_sent') === $today) {
            return 0;
        }
        $ids = array_map('intval', array_column(Db::all('SELECT id FROM batches WHERE is_active = 1'), 'id'));
        $byBatch = [];
        foreach (Timetable::classes($ids, $today, $today) as $c) {
            if ($c['status'] !== 'cancelled') {
                $byBatch[$c['batch_id']][] = $c;
            }
        }
        $people = [];
        foreach ($byBatch as $batchId => $list) {
            foreach (Db::all("SELECT s.id, s.name, s.email FROM students s WHERE s.is_active = 1 AND s.deleted_at IS NULL AND s.email IS NOT NULL AND s.email <> '' AND "
                             . Batch::memberSql('s'), [$batchId]) as $st) {
                $people[(int)$st['id']] ??= ['name' => (string)$st['name'], 'email' => (string)$st['email'], 'classes' => []];
                array_push($people[(int)$st['id']]['classes'], ...$list);
            }
        }
        $n = 0;
        foreach ($people as $p) {
            usort($p['classes'], static fn($a, $b) => [$a['starts_at'], $a['batch_name']] <=> [$b['starts_at'], $b['batch_name']]);
            $lines = [];
            foreach ($p['classes'] as $c) {
                $lines[] = '• ' . Timetable::time($c['starts_at']) . ' – ' . Timetable::time($c['ends_at']) . '  '
                    . implode(', ', array_filter([(string)($c['subject_name'] ?? ''), (string)$c['batch_name'], (string)($c['room'] ?? '')]))
                    . ($c['live_link'] ? ' (live)' : '');
            }
            $count = count($p['classes']);
            if (self::queue($p['email'], 'class_today', $count === 1 ? 'Your class today' : 'Your ' . $count . ' classes today', [
                'Hello ' . $p['name'] . ',',
                'Your classes for ' . date('l j M', $now) . ':',
                implode("\n", $lines),
                'A live class link opens ' . Timetable::LIVE_BEFORE_MIN . ' minutes before the class, on your timetable.',
            ], ['See my timetable', self::siteUrl('student/timetable.php')], 'classes:' . $today)) {
                $n++;
            }
        }
        set_setting('class_today_sent', $today);
        return $n;
    }

    /** A fee instalment coming due ($stage 'soon') or a day late ('late'). Once per instalment, stage and address. */
    public static function feeReminder(string $email, string $name, string $child, string $fee, string $label, string $owed, string $due, string $stage, string $ref, string $note = ''): bool
    {
        $when = date('j M Y', (int)strtotime($due));
        $whose = mb_strtolower(trim($name)) === mb_strtolower(trim($child)) ? 'your' : $child . '\'s';
        return self::queue($email, 'fee_reminder', $stage === 'soon' ? 'Fee due on ' . $when . ': ' . $owed : 'Fee overdue since ' . $when . ': ' . $owed, [
            'Hello ' . $name . ',',
            $stage === 'soon'
                ? 'This is a reminder that ' . $owed . ' of ' . $whose . ' ' . $fee . ' (' . $label . ') is due on ' . $when . '.'
                : $owed . ' of ' . $whose . ' ' . $fee . ' (' . $label . ') was due on ' . $when . ' and is still to be paid.',
            ...($note !== '' ? [$note] : []),
            (Fees::onlineOn() ? 'Pay online from the fees page, or at the institute office.' : 'Please pay at the institute office.') . ' If you have already paid, thank you, and please ignore this email.',
        ], null, $ref);
    }

    /** A new account: say hello and where things are. Once per account. */
    public static function welcome(int $studentId): bool
    {
        $s = Db::one('SELECT id, name, email, roll_no, signup_source, account_type FROM students WHERE id = ? AND deleted_at IS NULL', [$studentId]);
        if (!$s || trim((string)$s['email']) === '') {
            return false;
        }
        return self::queue((string)$s['email'], 'welcome', 'Welcome to ' . brand_name(), [
            'Hello ' . $s['name'] . ',',
            // A user's number is the system's own and is never shown to them.
            Student::showsRoll($s)
                ? 'Your account is ready. Your roll number is ' . $s['roll_no'] . '; you can also sign in with this email.'
                : 'Your account is ready. Sign in with this email and your password, a code sent to this email, or Google.',
            'Every test you take, its result and the questions you got wrong are kept in your account, on your dashboard and in your notebook.',
        ], ['Go to my dashboard', self::siteUrl('student/home.php')], 'welcome:' . $studentId);
    }

    /**
     * A sign-in from a browser this account has not used before: its
     * owner hears, with the device and IP, and where to sign it out.
     */
    public static function newDevice(int $studentId, string $device, string $ip): bool
    {
        $s = Db::one('SELECT id, name, email FROM students WHERE id = ? AND deleted_at IS NULL', [$studentId]);
        if (!$s || trim((string)$s['email']) === '') {
            return false;
        }
        return self::queue((string)$s['email'], 'new_device', 'New sign-in to your ' . brand_name() . ' account', [
            'Hello ' . $s['name'] . ',',
            'Your account was just signed in on ' . $device . ($ip !== '' ? ' (IP address ' . $ip . ')' : '') . ', on ' . date('j M Y \a\t g:i a') . '.',
            'If this was you, there is nothing to do. If it was not, open Devices on your profile, sign that device out and change your password.',
        ], ['See my devices', self::siteUrl('student/profile.php#devices')], 'device:' . $studentId . ':' . date('YmdHis'));
    }

    /**
     * Mock papers that opened in the last day (a timetable's opening
     * time passed, or a new paper with no timetable), to every student
     * account with an email that may take it (its batches, when it has
     * any). Safe to run every few minutes: each student hears once.
     *
     * @return int emails queued
     */
    public static function queueMockOpenings(): int
    {
        $papers = Db::all(
            "SELECT id, name, duration_min, closes_at FROM exam_patterns
              WHERE mode = 'mock' AND is_active = 1
                AND (closes_at IS NULL OR closes_at > NOW())
                AND ((opens_at IS NOT NULL AND opens_at <= NOW() AND opens_at >= NOW() - INTERVAL 1 DAY)
                     OR (opens_at IS NULL AND created_at >= NOW() - INTERVAL 1 DAY))"
        );
        $n = 0;
        foreach ($papers as $p) {
            $batches = array_map('intval', array_column(Db::all('SELECT batch_id FROM pattern_batches WHERE pattern_id = ?', [(int)$p['id']]), 'batch_id'));
            $sql = "SELECT s.id, s.name, s.email FROM students s WHERE s.is_active = 1 AND s.deleted_at IS NULL AND s.email IS NOT NULL AND s.email <> ''";
            $params = [];
            if ($batches) {
                $sql .= ' AND ' . Batch::memberOfAnySql('s', count($batches));
                $params = $batches;
            }
            $close = $p['closes_at'] ? ' It closes on ' . date('j M Y, g:i a', strtotime((string)$p['closes_at'])) . '.' : '';
            foreach (Db::all($sql, $params) as $s) {
                if (self::queue((string)$s['email'], 'mock_open', 'New mock paper: ' . $p['name'], [
                    'Hello ' . $s['name'] . ',',
                    $p['name'] . ' is open now: ' . (int)$p['duration_min'] . ' minutes, marked like the real exam.' . $close,
                ], ['See mock papers', self::siteUrl('student/select.php?mode=mock')], 'mock:' . (int)$p['id'])) {
                    $n++;
                }
            }
        }
        return $n;
    }

    /** The hour the day's new notes are sent (an evening's reading). */
    public const NOTES_HOUR = 18;

    /**
     * Once a day, from NOTES_HOUR: the study files uploaded in the day
     * before (from yesterday's NOTES_HOUR to today's), to every account with
     * an email that may read notes, each listing only the files that
     * account may open (a class or file kept for batches reaches only
     * students of those batches). One email a day, whatever the number;
     * none to an account with nothing new, or while notes are switched off.
     * Safe to run every few minutes: the ref is the day.
     *
     * @return int emails queued
     */
    public static function queueNewNotes(?int $now = null): int
    {
        $now ??= time();
        if (!Notes::enabled() || (int)date('G', $now) < self::NOTES_HOUR) {
            return 0;
        }
        $until = date('Y-m-d', $now) . sprintf(' %02d:00:00', self::NOTES_HOUR);
        $from = date('Y-m-d H:i:s', strtotime($until) - 86400);
        $all = Notes::addedBetween($from, $until);
        if (!$all) {
            return 0;
        }
        $n = 0;
        foreach (Db::all("SELECT id, name, email FROM students WHERE is_active = 1 AND deleted_at IS NULL AND email IS NOT NULL AND email <> ''") as $s) {
            if (!Access::allows('notes', ['id' => (int)$s['id']])) {
                continue;
            }
            // Each student is told only of the files their own pages show:
            // a class or file kept for batches reaches only those batches.
            $mine = Batch::idsOf((int)$s['id']);
            $fresh = array_values(array_filter($all, static fn(array $f): bool => Notes::openToBatches($f, $mine)));
            if (!$fresh) {
                continue;
            }
            $lines = [];
            foreach (array_slice($fresh, 0, 8) as $f) {
                $lines[] = '• ' . $f['title'] . ' (' . (Notes::KINDS[$f['kind']] ?? 'Notes') . ', ' . ($f['chapter_name'] ?? $f['subject_name']) . ')';
            }
            if (count($fresh) > 8) {
                $lines[] = 'and ' . (count($fresh) - 8) . ' more.';
            }
            $count = count($fresh);
            $subject = $count === 1 ? 'New study notes: ' . $fresh[0]['title'] : $count . ' new study notes';
            if (self::queue((string)$s['email'], 'new_notes', $subject, array_merge(
                ['Hello ' . $s['name'] . ',', ($count === 1 ? 'A new note was' : $count . ' new notes were') . ' added for you today:'],
                [implode("\n", $lines)]
            ), ['Open it', self::siteUrl(Notes::PAGES[Notes::pageOf((string)$fresh[0]['kind'])][2])], 'notes:' . date('Y-m-d', $now))) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * A plan ending within three days, and one that ended in the last day,
     * each told once, to a personal account with an email. A plan replaced
     * by a newer one (an upgrade) is not "ending".
     *
     * @return int emails queued
     */
    public static function queuePlanReminders(): int
    {
        $n = 0;
        try {
            $rows = Db::all(
                "SELECT pp.id, pp.ends_at, pp.student_id, p.name AS plan_name, s.name, s.email
                   FROM plan_purchases pp JOIN plans p ON p.id = pp.plan_id JOIN students s ON s.id = pp.student_id
                  WHERE s.deleted_at IS NULL AND s.is_active = 1 AND s.email IS NOT NULL AND s.email <> ''
                    AND pp.ends_at > NOW() - INTERVAL 1 DAY AND pp.ends_at <= NOW() + INTERVAL 3 DAY
                    AND NOT EXISTS (SELECT 1 FROM plan_purchases nx WHERE nx.student_id = pp.student_id AND nx.id > pp.id)"
            );
        } catch (PDOException) {
            return 0;    // No plans tables yet.
        }
        foreach ($rows as $r) {
            $ended = strtotime((string)$r['ends_at']) <= time();
            $when = date('j M Y, g:i a', strtotime((string)$r['ends_at']));
            if (self::queue((string)$r['email'], 'plan_expiry',
                $ended ? 'Your plan has ended' : 'Your plan ends on ' . date('j M', strtotime((string)$r['ends_at'])), [
                    'Hello ' . $r['name'] . ',',
                    $ended
                        ? 'Your plan ' . $r['plan_name'] . ' ended on ' . $when . '. Your account is back on the free plan; your results, notebook and progress are all kept.'
                        : 'Your plan ' . $r['plan_name'] . ' ends on ' . $when . '. Buying a plan before then adds the days you have left to the new one.',
                ], ['See plans', self::siteUrl('student/plans.php')], ($ended ? 'planended:' : 'planend:') . (int)$r['id'])) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Once a day, from 8 in the morning: what is waiting for staff (new
     * doubts, question reports). Nothing waiting, no email.
     */
    public static function queueStaffDigest(?int $now = null): bool
    {
        $now ??= time();
        $today = date('Y-m-d', $now);
        if ((int)date('G', $now) < 8 || get_setting('last_staff_digest') === $today) {
            return false;
        }
        set_setting('last_staff_digest', $today);

        $lines = [];
        $doubts = (int)Db::value("SELECT COUNT(*) FROM doubts WHERE status = 'open'");
        if ($doubts > 0) {
            $new = (int)Db::value("SELECT COUNT(*) FROM doubts WHERE status = 'open' AND created_at >= NOW() - INTERVAL 1 DAY");
            $lines[] = "Doubts waiting for an answer: $doubts ($new new since yesterday). Admin → Doubts.";
        }
        $reports = (int)Db::value("SELECT COUNT(*) FROM question_reports WHERE status = 'open'");
        if ($reports > 0) {
            $new = (int)Db::value("SELECT COUNT(*) FROM question_reports WHERE status = 'open' AND created_at >= NOW() - INTERVAL 1 DAY");
            $lines[] = "Questions reported by students: $reports open ($new new). Question bank → Reported.";
        }
        if (!$lines) {
            return false;
        }
        $sent = false;
        foreach (self::staffAddresses() as $to) {
            $sent = self::queue($to, 'staff_digest', 'Waiting for you on ' . brand_name() . ' (' . date('j M', $now) . ')',
                array_merge(['Good morning,'], $lines), ['Open the admin dashboard', self::siteUrl('admin/dashboard.php')], 'digest:' . $today) || $sent;
        }
        return $sent;
    }

    /** Where the staff summary goes: the saved list, else the contact email. */
    public static function staffAddresses(): array
    {
        $raw = trim((string)get_setting('staff_digest_to')) ?: trim((string)get_setting('contact_email'));
        return array_values(array_filter(array_map('trim', preg_split('/[,\s;]+/', $raw) ?: []),
            static fn(string $a): bool => (bool)filter_var($a, FILTER_VALIDATE_EMAIL)));
    }
}
