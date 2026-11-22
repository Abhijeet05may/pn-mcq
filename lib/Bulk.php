<?php

/**
 * One message to many at once (Phase 12.2, migration 072): an admin writes to
 * a batch's students or parents, every institute student or parent, or the
 * enquiries in a state, as a notice in the app, an email, or both. The only
 * reader and writer of bulk_messages.
 *
 * - Who it reaches is recipients() and nowhere else, kept to the admin's
 *   branches: a batch must be one of theirs; "every" means every one of
 *   their branches; enquiries of no branch are everyone's (as in Enquiry).
 *   Parents come from Guardian, enquiries from Enquiry.
 * - A notice is an announcement (the one table students' and parents' pages
 *   already read): for a batch audience it is the batch's, so the batch's
 *   students and parents both see it; for every student it has no batch, and
 *   only an admin kept to no branch may post that.
 * - Emails are the optional kind `bulk`, with the stop link, one per address
 *   (ref bulk:<id>), queued for cron/mail.php; at most DAILY_EMAILS a day for
 *   the whole site, so a slip cannot flood the mail server's daily limit.
 * - Sending is two steps on the page: the count first, then Send, with the
 *   form kept in the session (never round-tripped). Each send is a
 *   staff_audit line (bulk.send).
 */

declare(strict_types=1);

final class Bulk
{
    public const AUDIENCES = [
        'batch_students' => "A batch's students",
        'batch_parents'  => "A batch's parents",
        'all_students'   => 'Every institute student',
        'all_parents'    => 'Every parent',
        'leads'          => 'Enquiries',
    ];
    /** Audiences a notice in the app can reach. */
    public const NOTICE_AUDIENCES = ['batch_students', 'batch_parents', 'all_students'];
    public const SUBJECT_MAX = 150;
    public const BODY_MAX = 4000;
    /** Emails a day, for the whole site. */
    public const DAILY_EMAILS = 500;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bulk_messages'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on(): bool
    {
        return self::ready() && Features::on('bulk');
    }

    /** The audiences this admin may choose now. */
    public static function audiences(): array
    {
        $a = self::AUDIENCES;
        if (!Guardian::ready() || !Features::on('parents')) {
            unset($a['batch_parents'], $a['all_parents']);
        }
        if (!Enquiry::on()) {
            unset($a['leads']);
        }
        return $a;
    }

    /** The batches this admin may write to (their branches, active). */
    public static function batches(): array
    {
        return Db::all('SELECT b.id, b.name FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
    }

    /** Whether a notice can go to this audience from this admin. */
    public static function noticeAllowed(string $aud): bool
    {
        return in_array($aud, self::NOTICE_AUDIENCES, true) && ($aud !== 'all_students' || Branch::scope() === null);
    }

    /**
     * Who a message reaches: ['people' => how many, 'emails' => [[name, email], ...]]
     * with each address once. Throws when the choice is not allowed.
     */
    public static function recipients(string $aud, int $batchId = 0, string $leadStatus = ''): array
    {
        if (!isset(self::audiences()[$aud])) {
            throw new RuntimeException('Choose who the message is for.');
        }
        $people = [];
        if ($aud === 'batch_students' || $aud === 'batch_parents') {
            $b = Batch::find($batchId);
            if (!$b || !(int)$b['is_active'] || !Branch::allows($b['branch_id'] !== null ? (int)$b['branch_id'] : null)) {
                throw new RuntimeException('Choose a batch of yours.');
            }
            $students = Db::all('SELECT s.id, s.name, s.email FROM students s WHERE s.is_active = 1 AND s.deleted_at IS NULL AND ' . Batch::memberSql('s'), [$batchId]);
            $people = $aud === 'batch_students' ? $students : Guardian::ofStudents(array_map('intval', array_column($students, 'id')));
        } elseif ($aud === 'all_students') {
            $people = Db::all('SELECT s.id, s.name, s.email FROM students s WHERE s.is_active = 1 AND s.deleted_at IS NULL AND '
                . Student::typeSql(Student::TYPE_STUDENT, 's') . Branch::andIn('s'));
        } elseif ($aud === 'all_parents') {
            $ids = Db::all('SELECT s.id FROM students s WHERE s.is_active = 1 AND s.deleted_at IS NULL' . Branch::andIn('s'));
            $people = Guardian::ofStudents(array_map('intval', array_column($ids, 'id')));
        } else {
            if ($leadStatus !== '' && (!isset(Enquiry::STATUS[$leadStatus]) || $leadStatus === 'admitted')) {
                throw new RuntimeException('Choose which enquiries.');
            }
            $people = Enquiry::forBulk($leadStatus);
        }
        $emails = [];
        foreach ($people as $p) {
            $em = mb_strtolower(trim((string)($p['email'] ?? '')));
            if ($em !== '' && filter_var($em, FILTER_VALIDATE_EMAIL) && !isset($emails[$em])) {
                $emails[$em] = [(string)$p['name'], $em];
            }
        }
        return ['people' => count($people), 'emails' => array_values($emails)];
    }

    /** Emails queued by messages to many today, for the whole site. */
    public static function emailedToday(): int
    {
        return self::ready() ? (int)Db::value('SELECT COALESCE(SUM(emailed), 0) FROM bulk_messages WHERE created_at >= CURDATE()') : 0;
    }

    /**
     * Check a form and say who it reaches, without sending:
     * the cleaned input plus 'people' and 'emails' (a count).
     */
    public static function check(array $in): array
    {
        if (!self::on()) {
            throw new RuntimeException('Messages to many are switched off.');
        }
        $aud = (string)($in['audience'] ?? '');
        $c = [
            'audience'    => $aud,
            'batch_id'    => in_array($aud, ['batch_students', 'batch_parents'], true) ? (int)($in['batch_id'] ?? 0) : 0,
            'lead_status' => $aud === 'leads' ? (string)($in['lead_status'] ?? '') : '',
            'as_notice'   => !empty($in['as_notice']) ? 1 : 0,
            'as_email'    => !empty($in['as_email']) ? 1 : 0,
            'subject'     => trim(preg_replace('/\s+/u', ' ', (string)($in['subject'] ?? ''))),
            'body'        => trim(str_replace("\r\n", "\n", (string)($in['body'] ?? ''))),
        ];
        if ($c['subject'] === '' || mb_strlen($c['subject']) > self::SUBJECT_MAX) {
            throw new RuntimeException('Write a subject of up to ' . self::SUBJECT_MAX . ' characters.');
        }
        if ($c['body'] === '' || mb_strlen($c['body']) > self::BODY_MAX) {
            throw new RuntimeException('Write the message, up to ' . self::BODY_MAX . ' characters.');
        }
        if (!$c['as_notice'] && !$c['as_email']) {
            throw new RuntimeException('Choose a notice in the app, an email, or both.');
        }
        $r = self::recipients($aud, $c['batch_id'], $c['lead_status']);
        if ($c['as_notice'] && !self::noticeAllowed($aud)) {
            throw new RuntimeException($aud === 'all_students'
                ? 'A notice to every student is for an admin of every branch. Send it to each batch instead, or by email.'
                : 'A notice in the app reaches students and their parents through a batch. Send this one by email.');
        }
        if ($c['as_email']) {
            if (!$r['emails']) {
                throw new RuntimeException('Nobody here has an email address.');
            }
            $left = self::DAILY_EMAILS - self::emailedToday();
            if (count($r['emails']) > $left) {
                throw new RuntimeException('That is ' . count($r['emails']) . ' emails; ' . max(0, $left) . ' more can go today (' . self::DAILY_EMAILS . ' a day). Send it tomorrow, or to fewer people.');
            }
        }
        if (!$c['as_email'] && $r['people'] === 0) {
            throw new RuntimeException('Nobody is in this batch now.');
        }
        return $c + ['people' => $r['people'], 'emails' => count($r['emails'])];
    }

    /** Send a checked message. Returns the bulk_messages id. */
    public static function send(array $in, array $staff): int
    {
        $c = self::check($in);
        $r = self::recipients($c['audience'], $c['batch_id'], $c['lead_status']);
        $id = 0;
        Db::begin();
        try {
            $annId = null;
            if ($c['as_notice']) {
                $annId = Db::insert('announcements', [
                    'title' => $c['subject'], 'body' => $c['body'], 'batch_id' => $c['batch_id'] ?: null,
                    'created_by' => $staff['name'] ?? null, 'created_by_id' => (int)$staff['id'],
                ]);
            }
            $id = Db::insert('bulk_messages', [
                'audience' => $c['audience'], 'batch_id' => $c['batch_id'] ?: null, 'lead_status' => $c['lead_status'] ?: null,
                'as_notice' => $c['as_notice'], 'as_email' => $c['as_email'], 'subject' => $c['subject'], 'body' => $c['body'],
                'recipients' => $r['people'], 'announcement_id' => $annId, 'sent_by' => (int)$staff['id'],
            ]);
            $sent = 0;
            if ($c['as_email']) {
                $paras = array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/', $c['body'])), 'strlen'));
                $paras[] = '— ' . brand_name();
                foreach ($r['emails'] as [$name, $email]) {
                    if (Notify::queue($email, 'bulk', $c['subject'], array_merge(['Dear ' . $name . ','], $paras), null, 'bulk:' . $id)) {
                        $sent++;
                    }
                }
                Db::update('bulk_messages', ['emailed' => $sent], 'id = ?', [$id]);
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        StaffAudit::log('bulk.send', 'message #' . $id . ': ' . $c['subject'], [
            'to' => self::AUDIENCES[$c['audience']], 'batch' => $c['batch_id'] ?: null, 'enquiries' => $c['lead_status'] ?: null,
            'reached' => $r['people'], 'emails' => $sent ?? 0, 'notice' => (bool)$c['as_notice'],
        ], $staff);
        return $id;
    }

    /** Messages sent, newest first: an admin kept to branches sees their own. */
    public static function history(int $limit = 50): array
    {
        if (!self::ready()) {
            return [];
        }
        $mine = Branch::scope() !== null ? ' WHERE m.sent_by = ' . (int)(Auth::user()['id'] ?? 0) : '';
        return Db::all('SELECT m.*, b.name AS batch_name, au.display_name AS sender FROM bulk_messages m
                          LEFT JOIN batches b ON b.id = m.batch_id LEFT JOIN admin_users au ON au.id = m.sent_by'
            . $mine . ' ORDER BY m.id DESC LIMIT ' . max(1, $limit));
    }
}
