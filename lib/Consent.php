<?php

/**
 * Agreement to the Privacy Policy and Terms (DPDP Act 2023), and the
 * proof of it in `consents`.
 *
 * Every way into the site asks for it once per version of the notice
 * (Privacy::VERSION): the guest form and the homepage's, sign-up, and
 * student/consent.php for a Google newcomer and for any account whose
 * agreement is missing or older (Student::requireStudent() sends them
 * there; nothing else opens until they agree or sign out).
 *
 * The form asks for the tick and for the basis of age: 18 or older, or
 * a parent or guardian agreeing for a student under 18, with the
 * guardian's email or mobile (or both). For an account, while parent
 * accounts are open, the email becomes the parent's account to confirm
 * (Guardian::fromStudent(), migration 084), and the parent's own
 * agreement is kept when they confirm (recordParent(), context 'parent').
 * Otherwise a guardian's email gets a short notice, so the agreement is
 * not only the child's word.
 */

declare(strict_types=1);

final class Consent
{
    /**
     * Read and check the consent part of a posted form.
     *
     * @param array<string,string> $errors filled under 'agree', 'age', 'guardian', 'guardian_phone'
     * @return array{age:string,guardian:?string,guardian_email:?string,guardian_phone:?string}|null
     *         null when not given properly; 'guardian' is what was given, for the record
     */
    public static function fromPost(array $post, array &$errors): ?array
    {
        $ok = true;
        if (($post['agree'] ?? '') !== '1') {
            $errors['agree'] = 'Please tick the box to agree to the Terms and the Privacy Policy. You cannot continue without it.';
            $ok = false;
        }
        $age = (string)($post['age'] ?? '');
        if (!in_array($age, ['adult', 'guardian'], true)) {
            $errors['age'] = 'Please say whether you are 18 or older, or under 18 with a parent\'s or guardian\'s agreement.';
            $ok = false;
        }
        $email = null;
        $phone = null;
        if ($age === 'guardian') {
            $g = trim((string)($post['guardian'] ?? ''));
            $gp = trim((string)($post['guardian_phone'] ?? ''));
            // A mobile in the email box (one box held either before 084): taken as the mobile.
            if ($g !== '' && !str_contains($g, '@') && $gp === '') {
                [$g, $gp] = ['', $g];
            }
            if ($g === '' && $gp === '') {
                $errors['guardian'] = 'Enter your parent\'s or guardian\'s email or 10-digit mobile number.';
                $ok = false;
            }
            try {
                $email = $g !== '' ? Validate::email($g) : null;
            } catch (RuntimeException $e) {
                $errors['guardian'] = 'Enter your parent\'s or guardian\'s email as name@example.com, or leave it empty and give their mobile.';
                $ok = false;
            }
            try {
                $phone = $gp !== '' ? Validate::phone($gp, true) : null;
            } catch (RuntimeException $e) {
                $errors['guardian_phone'] = 'Enter a 10-digit mobile number starting with 6, 7, 8 or 9, or leave it empty.';
                $ok = false;
            }
        }
        $given = implode(', ', array_filter([$email, $phone]));
        return $ok ? ['age' => $age, 'guardian' => $given !== '' ? $given : null, 'guardian_email' => $email, 'guardian_phone' => $phone] : null;
    }

    /**
     * The email and mobile in what was given (a record before 084 holds one
     * of the two; a newer one may hold both).
     *
     * @return array{email:?string,phone:?string}
     */
    public static function guardianParts(?string $given): array
    {
        $out = ['email' => null, 'phone' => null];
        foreach (preg_split('/\s*,\s*/', trim((string)$given)) ?: [] as $part) {
            $k = str_contains($part, '@') ? 'email' : 'phone';
            if ($part !== '' && $out[$k] === null) {
                $out[$k] = $part;
            }
        }
        return $out;
    }

    /** What a student under 18 last gave for a parent when agreeing, for their Profile and staff. */
    public static function guardianOf(int $studentId): array
    {
        return self::guardianParts((string)Db::value("SELECT guardian_contact FROM consents WHERE student_id = ? AND age_basis = 'guardian'
                                                        AND context <> 'parent' AND guardian_contact IS NOT NULL ORDER BY id DESC LIMIT 1", [$studentId]));
    }

    /**
     * Keep the proof. For an account, also mark it as agreeing to this
     * version, and tell a guardian by email.
     *
     * @param array $who student_id (or null for a guest), name, email, phone
     * @param bool  $tell a guardian's email gets the short notice; an admission
     *                    application emails the parent itself (lib/Admission.php)
     * @return int the consents id
     */
    public static function record(array $who, string $context, array $given, bool $tell = true): int
    {
        $id = Db::insert('consents', [
            'student_id'       => $who['student_id'] ?? null,
            'name'             => self::cut($who['name'] ?? null, 120),
            'email'            => self::cut($who['email'] ?? null, 160),
            'phone'            => self::cut($who['phone'] ?? null, 30),
            // 'parent' is recordParent()'s alone: it must not mark the child's account as agreeing.
            'context'          => in_array($context, ['guest', 'signup', 'google', 'account', 'tutor', 'admission'], true) ? $context : 'account',
            'version'          => Privacy::VERSION,
            'age_basis'        => $given['age'] === 'guardian' ? 'guardian' : 'adult',
            'guardian_contact' => self::cut($given['guardian'] ?? null, 160),
            'ip_address'       => client_ip(),
            'user_agent'       => self::cut($_SERVER['HTTP_USER_AGENT'] ?? null, 255),
        ]);
        if (!empty($who['student_id'])) {
            Db::update('students', ['consent_version' => Privacy::VERSION, 'consent_at' => date('Y-m-d H:i:s')],
                'id = ?', [(int)$who['student_id']]);
        }
        $parts = isset($given['guardian_email']) || isset($given['guardian_phone'])
            ? ['email' => $given['guardian_email'] ?? null, 'phone' => $given['guardian_phone'] ?? null]
            : self::guardianParts($given['guardian'] ?? null);
        if ($tell && $given['age'] === 'guardian' && $parts['email'] !== null) {
            // An account: the parent gets their own account to confirm. A guest, or parents
            // shut, or an address that cannot be joined: the notice, as before.
            $joined = false;
            if (!empty($who['student_id'])) {
                try {
                    $joined = Guardian::fromStudent((int)$who['student_id'], (string)$parts['email'], $parts['phone']);
                } catch (Throwable $e) {
                    error_log('parent from consent: ' . $e->getMessage());
                }
            }
            if (!$joined) {
                self::tellGuardian((string)$parts['email'], (string)($who['name'] ?? ''));
            }
        }
        return $id;
    }

    /**
     * A parent confirms a child who named them (Guardian::confirm()): their
     * own agreement, for that child. The child's account is not marked by it.
     */
    public static function recordParent(array $parent, int $studentId): int
    {
        return Db::insert('consents', [
            'student_id'       => $studentId,
            'name'             => self::cut($parent['name'] ?? null, 120),
            'email'            => self::cut($parent['email'] ?? null, 160),
            'phone'            => self::cut($parent['phone'] ?? null, 30),
            'context'          => 'parent',
            'version'          => Privacy::VERSION,
            'age_basis'        => 'guardian',
            'guardian_contact' => self::cut($parent['email'] ?? null, 160),
            'ip_address'       => client_ip(),
            'user_agent'       => self::cut($_SERVER['HTTP_USER_AGENT'] ?? null, 255),
        ]);
    }

    /**
     * An admission form's agreement, once the applicant is admitted
     * (lib/Admission.php): it becomes the account's, and holds for it while
     * it is of the current notice.
     */
    public static function adopt(int $consentId, int $studentId): void
    {
        $c = Db::one("SELECT version, created_at FROM consents WHERE id = ? AND context = 'admission' AND student_id IS NULL", [$consentId]);
        if (!$c) {
            return;
        }
        Db::update('consents', ['student_id' => $studentId], 'id = ?', [$consentId]);
        if ($c['version'] === Privacy::VERSION) {
            Db::update('students', ['consent_version' => $c['version'], 'consent_at' => $c['created_at']], 'id = ?', [$studentId]);
        }
    }

    /** A parent's account deleted: their agreements keep the fact and date, not who they were. */
    public static function withdrawParent(string $email): void
    {
        Db::run("UPDATE consents SET withdrawn_at = COALESCE(withdrawn_at, NOW()), name = NULL, email = NULL, phone = NULL, guardian_contact = NULL
                  WHERE context = 'parent' AND email = ?", [mb_strtolower(trim($email))]);
    }

    /** Does this account agree to the current notice? */
    public static function accountCurrent(?string $version): bool
    {
        return $version === Privacy::VERSION;
    }

    /** Withdrawn (the account was deleted): the fact and date stay, the identity goes. */
    public static function withdrawAccount(int $studentId): void
    {
        Db::run('UPDATE consents SET withdrawn_at = COALESCE(withdrawn_at, NOW()), name = NULL, email = NULL, phone = NULL, guardian_contact = NULL
                  WHERE student_id = ?', [$studentId]);
    }

    /** A short notice to the parent or guardian a student under 18 named. Never blocks the student if mail fails. */
    private static function tellGuardian(string $email, string $student): void
    {
        if (!Mailer::configured()) {
            return;
        }
        $brand = brand_name();
        $who = $student !== '' ? $student : 'A student';
        $text = "$who has started using the $brand test website and said that you, as their parent or guardian, agree to it.\n\n"
            . "We keep their name, email, mobile, test answers and marks to run their tests and results, and record the IP address and device for security. "
            . "The Privacy Policy is at " . public_url('privacy.php') . ".\n\n"
            . "If you do not agree, or want to see, correct or delete their data, reply to this email or write to the address in the Privacy Policy.\n\n— $brand";
        try {
            Notify::sendNow($email, 'parent_notice', "Your ward is using $brand", $text);
        } catch (RuntimeException $e) {
            error_log('Guardian notice not sent: ' . $e->getMessage());
        }
    }

    private static function cut(?string $s, int $len): ?string
    {
        $s = trim((string)$s);
        return $s === '' ? null : mb_substr($s, 0, $len);
    }
}
