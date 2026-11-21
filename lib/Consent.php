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
 * guardian's email or mobile. A guardian's email gets a short notice,
 * so the agreement is not only the child's word.
 */

declare(strict_types=1);

final class Consent
{
    /**
     * Read and check the consent part of a posted form.
     *
     * @param array<string,string> $errors filled under 'agree', 'age', 'guardian'
     * @return array{age:string,guardian:?string}|null null when not given properly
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
        $guardian = null;
        if ($age === 'guardian') {
            $g = trim((string)($post['guardian'] ?? ''));
            try {
                $guardian = str_contains($g, '@') ? Validate::email($g) : Validate::phone($g, true);
            } catch (RuntimeException $e) {
                $errors['guardian'] = 'Enter your parent\'s or guardian\'s email or 10-digit mobile number.';
                $ok = false;
            }
        }
        return $ok ? ['age' => $age, 'guardian' => $guardian] : null;
    }

    /**
     * Keep the proof. For an account, also mark it as agreeing to this
     * version, and tell a guardian by email.
     *
     * @param array $who student_id (or null for a guest), name, email, phone
     * @return int the consents id
     */
    public static function record(array $who, string $context, array $given): int
    {
        $id = Db::insert('consents', [
            'student_id'       => $who['student_id'] ?? null,
            'name'             => self::cut($who['name'] ?? null, 120),
            'email'            => self::cut($who['email'] ?? null, 160),
            'phone'            => self::cut($who['phone'] ?? null, 30),
            'context'          => in_array($context, ['guest', 'signup', 'google', 'account', 'tutor'], true) ? $context : 'account',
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
        if ($given['age'] === 'guardian' && str_contains((string)$given['guardian'], '@')) {
            self::tellGuardian((string)$given['guardian'], (string)($who['name'] ?? ''));
        }
        return $id;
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
