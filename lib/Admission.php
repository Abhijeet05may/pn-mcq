<?php

/**
 * Admission (Phase 15, release 1.64.0, migration 085; FULL_PLATFORM_PLAN.md
 * section 17.2). The only reader and writer of admission_applications and
 * application_files.
 *
 * - The admission desk (admin/admission.php, part people.admission): one
 *   form, one press, and the student is made through the paths that already
 *   own each piece: the account (Student::save()), the record, admission
 *   number and photo (StudentRecord), documents (StudentDocs), the parent
 *   (Guardian::link()), the fee account and first payment (Fees::applyTo(),
 *   Fees::pay()). Everything is checked before anything is written; a later
 *   piece that still fails (a parent's account full, say) does not undo the
 *   student, it is listed for the admin to finish on the student's page,
 *   as Enquiry::admit() does. One admission.make line in Staff activity.
 * - The Control Panel feature `admission` (own setting, off until switched
 *   on) is above all of it.
 */

declare(strict_types=1);

final class Admission
{
    /** Documents the desk takes with the admission. */
    public const MAX_DOCS = 3;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admission_applications'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function on(): bool
    {
        return self::ready() && Features::on('admission');
    }

    /** Active batches the admin may admit into, with their course and branch. */
    public static function batches(): array
    {
        return Db::all('SELECT b.id, b.name, b.category, b.branch_id FROM batches b WHERE b.is_active = 1' . Branch::andIn('b') . ' ORDER BY b.name');
    }

    /** Active fee structures of those batches, for the desk's choice (batch_id => rows). */
    public static function feeChoices(): array
    {
        if (!Fees::on()) {
            return [];
        }
        $out = [];
        foreach (Fees::structures() as $s) {
            if ((int)$s['is_active']) {
                $out[(int)$s['batch_id']][] = ['id' => (int)$s['id'], 'title' => (string)$s['title'], 'total_paise' => (int)$s['total_paise']];
            }
        }
        return $out;
    }

    /**
     * Admit a student at the desk.
     *
     * $in: batch_id, roll_no and admission_no (empty: made), admitted_on
     * (empty: today), name, phone, email, the StudentRecord fields,
     * parent_name / parent_email / parent_phone / relation, structure_id
     * (0: no fee now), pay_amount / pay_method / pay_reference / paid_on.
     * $files: photo (one upload), docs (uploads, with $in['doc_kind'][i]).
     *
     * @return array{student_id:int, password:string, roll_no:string, admission_no:string, fee_id:int, payment_id:int, warnings:list<string>}
     */
    public static function desk(array $staff, array $in, array $files = []): array
    {
        if (!self::on()) {
            throw new InvalidArgumentException('Admission is switched off.');
        }
        $c = self::checkDesk($in, $files);
        $b = $c['batch'];

        $admNo = $c['admission_no'] !== '' ? $c['admission_no'] : StudentRecord::nextAdmissionNo($c['admitted_on']);
        $roll = $c['roll_no'] !== '' ? $c['roll_no'] : $admNo;
        $password = substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(9))), 0, 10);
        try {
            $sid = Student::save(0, ['roll_no' => $roll, 'name' => $c['name'], 'phone' => $c['phone'], 'email' => $c['email'],
                'batch_id' => (int)$b['id'], 'is_active' => 1]
                + ($b['branch_id'] !== null ? ['branch_id' => (int)$b['branch_id']] : []), $password);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException(error_text($e));
        }

        $warn = [];
        // The record and photo were checked above; an admission number taken
        // by someone else in the same second is the only way this fails.
        try {
            StudentRecord::save($staff, $sid, $c['record'] + ['admission_no' => $admNo, 'admitted_on' => $c['admitted_on']], $c['photo']);
        } catch (InvalidArgumentException $e) {
            StudentRecord::admit($sid, $c['admitted_on']);
            $warn[] = 'The record was not saved (' . $e->getMessage() . '). Fill it in on the student\'s page.';
        }
        foreach ($c['docs'] as [$kind, $file]) {
            try {
                StudentDocs::add($staff, $sid, $kind, '', $file);
            } catch (InvalidArgumentException $e) {
                $warn[] = 'A document was not kept (' . $e->getMessage() . '). Add it on the student\'s page.';
            }
        }
        if ($c['parent'] !== null) {
            try {
                Guardian::link($staff, $sid, $c['parent']);
            } catch (InvalidArgumentException $e) {
                $warn[] = 'The parent was not added (' . $e->getMessage() . '). Add them on the student\'s page.';
            }
        }
        $feeId = $payId = 0;
        if ($c['structure'] !== null) {
            try {
                $feeId = Fees::applyTo($staff, (int)$c['structure']['id'], $sid);
                if ($c['pay'] !== null) {
                    $payId = Fees::pay($staff, $feeId, $c['pay']);
                }
            } catch (InvalidArgumentException $e) {
                $warn[] = ($feeId ? 'The first payment was not recorded' : 'The fee account was not made') . ' (' . $e->getMessage() . '). Do it under Fees.';
            }
        }
        $admNo = (string)(Db::value('SELECT admission_no FROM students WHERE id = ?', [$sid]) ?: $admNo);
        StaffAudit::log('admission.make', $c['name'] . ' → ' . $b['name'], ['student' => $sid, 'admission_no' => $admNo, 'fee' => $feeId, 'payment' => $payId], $staff);
        return ['student_id' => $sid, 'password' => $password, 'roll_no' => Student::normaliseRoll($roll), 'admission_no' => $admNo,
            'fee_id' => $feeId, 'payment_id' => $payId, 'warnings' => $warn];
    }

    /**
     * Everything the desk will write, checked first, so a mistake in the form
     * stops the admission before the account is made.
     */
    private static function checkDesk(array $in, array $files): array
    {
        $b = null;
        foreach (self::batches() as $row) {
            if ((int)$row['id'] === (int)($in['batch_id'] ?? 0)) {
                $b = $row;
            }
        }
        if (!$b) {
            throw new InvalidArgumentException('Choose the batch the student joins.');
        }
        try {
            $name = Validate::name((string)($in['name'] ?? ''));
            $phone = Validate::phone((string)($in['phone'] ?? ''), false);
            $email = Validate::email((string)($in['email'] ?? ''), false);
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException('Student: ' . lcfirst($e->getMessage()));
        }
        if ($phone === null && $email === null) {
            throw new InvalidArgumentException('Give the student\'s mobile number or email, so the institute can reach them.');
        }
        $roll = Student::normaliseRoll((string)($in['roll_no'] ?? ''));
        if ($roll !== '') {
            if (!preg_match('/^[A-Z0-9\-\/_.]{1,30}$/', $roll)) {
                throw new InvalidArgumentException('A roll number: letters, digits and - / _ . only, up to 30.');
            }
            if (Db::value('SELECT 1 FROM students WHERE roll_no = ?', [$roll])) {
                throw new InvalidArgumentException('Roll number ' . $roll . ' is already in use.');
            }
        }
        $number = StudentRecord::checkNumber((string)($in['admission_no'] ?? ''));
        if ($roll === '' && $number !== '' && Db::value('SELECT 1 FROM students WHERE roll_no = ?', [$number])) {
            throw new InvalidArgumentException('Roll number ' . $number . ' (the admission number) is already in use. Type a roll number.');
        }
        $on = trim((string)($in['admitted_on'] ?? '')) ?: date('Y-m-d');
        $record = array_intersect_key($in, array_flip(StudentRecord::FIELDS));
        unset($record['admission_no'], $record['admitted_on']);
        StudentRecord::check($record + ['admitted_on' => $on]);

        $photo = $files['photo'] ?? null;
        if ($photo && ($photo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $photo = null;
        }
        if ($photo) {
            self::checkFile($photo, StudentRecord::PHOTO_TYPES, StudentRecord::PHOTO_BYTES, 'The photo must be a JPG, PNG or WEBP picture.');
        }
        $docs = [];
        foreach (Homework::uploads($files['docs'] ?? null) as $i => $f) {
            if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $kind = (string)($in['doc_kind'][$i] ?? 'other');
            if (!isset(StudentDocs::KINDS[$kind])) {
                $kind = 'other';
            }
            self::checkFile($f, StudentDocs::TYPES, Homework::maxBytes(), 'A document must be a PDF or a JPG, PNG or WEBP picture.');
            $docs[] = [$kind, $f];
        }
        if (count($docs) > self::MAX_DOCS) {
            throw new InvalidArgumentException('At most ' . self::MAX_DOCS . ' documents at the desk; add more on the student\'s page.');
        }

        $parent = null;
        $pEmail = trim((string)($in['parent_email'] ?? ''));
        if ($pEmail !== '') {
            if (!Guardian::on()) {
                throw new InvalidArgumentException('Parent accounts are switched off. Leave the parent\'s email empty.');
            }
            try {
                $parent = ['name' => Validate::name((string)($in['parent_name'] ?? '')), 'email' => (string)Validate::email($pEmail, true),
                    'phone' => Validate::phone((string)($in['parent_phone'] ?? ''), false),
                    'relation' => isset(Guardian::RELATIONS[$in['relation'] ?? '']) ? (string)$in['relation'] : 'guardian'];
            } catch (RuntimeException $e) {
                throw new InvalidArgumentException('Parent: ' . lcfirst($e->getMessage()));
            }
            if ($email !== null && mb_strtolower($parent['email']) === mb_strtolower($email)) {
                throw new InvalidArgumentException('The parent\'s email must be their own, not the student\'s.');
            }
        }

        $structure = $pay = null;
        $sidOf = (int)($in['structure_id'] ?? 0);
        if ($sidOf > 0) {
            foreach (self::feeChoices()[(int)$b['id']] ?? [] as $s) {
                if ($s['id'] === $sidOf) {
                    $structure = $s;
                }
            }
            if ($structure === null) {
                throw new InvalidArgumentException('Choose a fee of the batch chosen, or no fee now.');
            }
            $amount = trim((string)($in['pay_amount'] ?? ''));
            if ($amount !== '' && $amount !== '0') {
                $paise = Fees::paise($amount);
                if ($paise === null || $paise <= 0) {
                    throw new InvalidArgumentException('Give the first payment in rupees, or leave it empty.');
                }
                if ($paise > $structure['total_paise']) {
                    throw new InvalidArgumentException('The first payment is more than the fee of ' . Fees::money($structure['total_paise']) . '.');
                }
                $method = (string)($in['pay_method'] ?? '');
                if (!isset(Fees::officeMethods()[$method])) {
                    throw new InvalidArgumentException('Choose how the first payment was made.');
                }
                $ref = trim((string)($in['pay_reference'] ?? ''));
                if (in_array($method, ['upi', 'cheque', 'bank', 'card'], true) && $ref === '') {
                    throw new InvalidArgumentException('Give the payment\'s reference: the UPI or bank transaction number, or the cheque number.');
                }
                $pay = ['amount' => $amount, 'method' => $method, 'reference' => $ref, 'paid_on' => date('Y-m-d'), 'note' => 'At admission'];
            }
        }

        return ['batch' => $b, 'name' => $name, 'phone' => $phone, 'email' => $email, 'roll_no' => $roll, 'admission_no' => $number,
            'admitted_on' => $on, 'record' => $record, 'photo' => $photo, 'docs' => $docs, 'parent' => $parent,
            'structure' => $structure, 'pay' => $pay];
    }

    /** An upload's type from its content (rule 8) and its size, before anything is stored. */
    private static function checkFile(array $f, array $types, int $max, string $wrong): void
    {
        if (($f['error'] ?? 0) !== UPLOAD_ERR_OK || !is_file((string)$f['tmp_name'])) {
            throw new InvalidArgumentException('A file did not upload. Try again.');
        }
        if ((int)filesize((string)$f['tmp_name']) > $max) {
            throw new InvalidArgumentException('A file is larger than ' . Notes::size($max) . '.');
        }
        $ext = Notes::detect((string)$f['tmp_name']);
        if ($ext === null || !in_array($ext, $types, true)) {
            throw new InvalidArgumentException($wrong);
        }
    }
}
