<?php

declare(strict_types=1);

/**
 * Messages sent from the public Contact page (contact.php), and the staff
 * inbox that reads them (admin/messages.php). The only reader and writer
 * of contact_messages.
 *
 * A teacher user writes from their own Help & support page (tutor/support.php,
 * 1.87.0) through submitTutor(): their topics are TUTOR_TOPICS, which the
 * public form never offers, so a teacher's message is known by its topic and
 * their own list is read by their email and those topics. Replies go by email
 * from the admin's inbox; editors never see it.
 *
 * Personal data: shown in admin/ only, deleted by Retention after
 * Privacy::CONTACT_MONTHS. A sender gives an email or a mobile (or both)
 * so the institute can reply; nothing else is asked.
 */
final class ContactMessage
{
    public const TOPICS = [
        'general'   => 'A question about the test portal',
        'plans'     => 'Plans and payment',
        'classes'   => 'Classes at the institute',
        'technical' => 'Something is not working',
        'other'     => 'Something else',
    ];

    /** A teacher user's topics (tutor/support.php); never on the public form. Each key fits topic VARCHAR(30). */
    public const TUTOR_TOPICS = [
        'tutor_papers'    => 'Making or printing papers',
        'tutor_plan'      => 'My plan and payment',
        'tutor_account'   => 'My account and sign-in',
        'tutor_technical' => 'Something is not working',
        'tutor_other'     => 'Something else',
    ];

    public const STATUSES = ['new' => 'New', 'read' => 'Read', 'replied' => 'Replied'];

    public const MESSAGE_MIN = 10;
    public const MESSAGE_MAX = 3000;

    /** Messages one address (IP) may send in an hour, and a day. */
    public const PER_HOUR = 5;
    public const PER_DAY  = 15;

    /**
     * Check and store one message, then tell staff and the sender.
     *
     * @param array $in name, email, phone, topic, message (from the form)
     * @return int the new message's id
     * @throws RuntimeException with every problem, one per line, for the form
     */
    public static function submit(array $in, ?int $studentId = null): int
    {
        return self::store($in, self::TOPICS, $studentId);
    }

    /**
     * A teacher user's message from Help & support: their name, email and mobile
     * come from the account, never from the form. Same checks and limits as the
     * Contact page.
     */
    public static function submitTutor(array $tutor, string $topic, string $message): int
    {
        $phone = (string)($tutor['phone'] ?? '');
        return self::store([
            'name'    => (string)($tutor['name'] ?? ''),
            'email'   => (string)($tutor['email'] ?? ''),
            'phone'   => preg_match('/^\d{10}$/', $phone) ? $phone : '',
            'topic'   => $topic,
            'message' => $message,
        ], self::TUTOR_TOPICS, null);
    }

    /** The words for a topic of either list. */
    public static function topicLabel(string $topic): string
    {
        return self::TOPICS[$topic] ?? (isset(self::TUTOR_TOPICS[$topic]) ? 'Teacher account: ' . self::TUTOR_TOPICS[$topic] : $topic);
    }

    public static function isTutor(string $topic): bool
    {
        return isset(self::TUTOR_TOPICS[$topic]);
    }

    /** A teacher user's own messages, newest first: what they wrote and its state, never a staff note. */
    public static function forTutor(string $email, int $limit = 20): array
    {
        if ($email === '') {
            return [];
        }
        $in = implode(',', array_fill(0, count(self::TUTOR_TOPICS), '?'));
        return Db::all('SELECT id, topic, message, status, created_at FROM contact_messages WHERE email = ? AND topic IN (' . $in . ') ORDER BY id DESC LIMIT ' . max(1, $limit),
            array_merge([$email], array_keys(self::TUTOR_TOPICS)));
    }

    /** A teacher user's account deleted: their messages go with it (Tutor::deleteSelf). */
    public static function forgetTutor(string $email): int
    {
        if ($email === '') {
            return 0;
        }
        $in = implode(',', array_fill(0, count(self::TUTOR_TOPICS), '?'));
        return Db::run('DELETE FROM contact_messages WHERE email = ? AND topic IN (' . $in . ')', array_merge([$email], array_keys(self::TUTOR_TOPICS)))->rowCount();
    }

    private static function store(array $in, array $topics, ?int $studentId): int
    {
        $errors = [];
        $name  = Validate::collect($errors, 'name', static fn() => Validate::name((string)($in['name'] ?? '')));
        $email = Validate::collect($errors, 'email', static fn() => Validate::email((string)($in['email'] ?? ''), false));
        $phone = Validate::collect($errors, 'phone', static fn() => Validate::phone((string)($in['phone'] ?? '')));
        if (!isset($errors['email']) && !isset($errors['phone']) && $email === null && $phone === null) {
            $errors['email'] = 'Give an email address or a mobile number, so we can reply.';
        }
        $topic = (string)($in['topic'] ?? '');
        if (!isset($topics[$topic])) {
            $errors['topic'] = 'Choose what your message is about.';
        }
        $message = trim(str_replace("\r\n", "\n", (string)($in['message'] ?? '')));
        $len = mb_strlen($message);
        if ($len < self::MESSAGE_MIN) {
            $errors['message'] = 'Write a little more, so we know how to help (at least ' . self::MESSAGE_MIN . ' letters).';
        } elseif ($len > self::MESSAGE_MAX) {
            $errors['message'] = 'Keep the message under ' . self::MESSAGE_MAX . ' letters.';
        }
        if ($errors) {
            throw new RuntimeException(implode("\n", $errors));
        }

        $ip = client_ip();
        $hour = (int)Db::value('SELECT COUNT(*) FROM contact_messages WHERE ip_address = ? AND created_at >= NOW() - INTERVAL 1 HOUR', [$ip]);
        $day  = (int)Db::value('SELECT COUNT(*) FROM contact_messages WHERE ip_address = ? AND created_at >= NOW() - INTERVAL 1 DAY', [$ip]);
        if ($hour >= self::PER_HOUR || $day >= self::PER_DAY) {
            throw new RuntimeException('Many messages have come from this connection today. Please call or send a WhatsApp message instead, or try again later.');
        }

        $id = (int)Db::insert('contact_messages', [
            'topic'      => $topic,
            'name'       => $name,
            'email'      => $email,
            'phone'      => $phone,
            'message'    => $message,
            'student_id' => $studentId,
            'ip_address' => $ip,
        ]);

        // A mail problem never loses the message: it is already stored.
        try {
            self::tellStaff($id);
            if ($email !== null) {
                Notify::queue($email, 'contact_receipt', 'We have your message, ' . brand_name(), [
                    'Hello ' . $name . ',',
                    'Thank you for writing to ' . brand_name() . '. We have your message about "' . $topics[$topic] . '" and will reply soon.',
                    'Your message:',
                    mb_strimwidth($message, 0, 600, '…'),
                ], null, 'contact:' . $id);
            }
        } catch (Throwable $e) {
            error_log('contact mail: ' . $e->getMessage());
        }
        return $id;
    }

    private static function tellStaff(int $id): void
    {
        $m = self::find($id);
        if (!$m) {
            return;
        }
        $lines = [
            self::isTutor((string)$m['topic']) ? 'A new message from a teacher account (Help & support).' : 'A new message from the Contact page.',
            'From: ' . $m['name'] . ($m['email'] ? ' · ' . $m['email'] : '') . ($m['phone'] ? ' · ' . $m['phone'] : ''),
            'About: ' . self::topicLabel((string)$m['topic']),
            $m['message'],
        ];
        foreach (Notify::staffAddresses() as $to) {
            Notify::queue($to, 'contact_staff', 'New message: ' . self::topicLabel((string)$m['topic']) . ' (' . brand_name() . ')',
                $lines, ['Open the messages', Notify::siteUrl('admin/messages.php?id=' . $id)], 'contact:' . $id);
        }
    }

    // ---- the staff inbox ------------------------------------------------------------

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM contact_messages WHERE id = ?', [$id]) ?: null;
    }

    /** @return array<int, array> newest first */
    public static function list(string $status, int $limit = 100): array
    {
        if (isset(self::STATUSES[$status])) {
            return Db::all('SELECT * FROM contact_messages WHERE status = ? ORDER BY created_at DESC LIMIT ' . max(1, $limit), [$status]);
        }
        return Db::all('SELECT * FROM contact_messages ORDER BY created_at DESC LIMIT ' . max(1, $limit));
    }

    /** @return array<string,int> */
    public static function counts(): array
    {
        $out = array_fill_keys(array_keys(self::STATUSES), 0);
        foreach (Db::all('SELECT status, COUNT(*) AS n FROM contact_messages GROUP BY status') as $r) {
            $out[$r['status']] = (int)$r['n'];
        }
        return $out;
    }

    public static function waiting(): int
    {
        return (int)Db::value("SELECT COUNT(*) FROM contact_messages WHERE status = 'new'");
    }

    public static function mark(int $id, string $status, string $by): void
    {
        if (!isset(self::STATUSES[$status])) {
            throw new RuntimeException('Unknown status.');
        }
        Db::update('contact_messages', ['status' => $status, 'handled_by' => $by, 'handled_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
    }

    public static function note(int $id, string $note, string $by): void
    {
        Db::update('contact_messages', ['staff_note' => mb_substr(trim($note), 0, 500), 'handled_by' => $by, 'handled_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
    }

    public static function delete(int $id): void
    {
        Db::run('DELETE FROM contact_messages WHERE id = ?', [$id]);
    }

    /** Retention: messages older than the notice says are deleted. */
    public static function purgeOld(string $before): int
    {
        return Db::run('DELETE FROM contact_messages WHERE created_at < ?', [$before])->rowCount();
    }

    /** Erasing an account: its messages go with it (MyData::erase). */
    public static function forgetStudent(int $studentId): int
    {
        return Db::run('DELETE FROM contact_messages WHERE student_id = ?', [$studentId])->rowCount();
    }
}
