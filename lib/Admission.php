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
 * - The public form (admission.php, settings admission_public and
 *   admission_batches, set on admin/control_access.php): only an admin of
 *   every branch opens or closes it; an admin ticks only their own
 *   branches' batches. The applicant proves their email with a code
 *   (student/verify.php, purpose 'admission'); until then the form waits
 *   in $_SESSION['otp_flow'] and its files sit in uploads/applications/
 *   on no application, deleted after a day. An application waits for an
 *   admin of its batch's branch, who opens it as the desk filled in
 *   (admit, the same path as above, its photo and marksheet copied to the
 *   student) or refuses it with a reason (emailed, its files deleted).
 *   Retention deletes an application six months after its last change
 *   (Privacy::APPLICATION_MONTHS).
 * - The Control Panel feature `admission` (own setting, off until switched
 *   on) is above all of it.
 */

declare(strict_types=1);

final class Admission
{
    /** Documents the desk takes with the admission. */
    public const MAX_DOCS = 3;
    /** Where an application's photo and marksheet wait (deny-all). */
    public const DIR = 'applications';
    /** Applications one connection may send in a day. */
    public const PER_IP_DAY = 3;
    /** A refusal's reason, emailed to the applicant. */
    public const REASON_MAX = 500;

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
        $app = $c['app'];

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
        if ($app !== null) {
            $warn = array_merge($warn, self::admitted($staff, $app, $sid, $c['photo'] === null));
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
        StaffAudit::log('admission.make', $c['name'] . ' → ' . $b['name'], ['student' => $sid, 'admission_no' => $admNo, 'fee' => $feeId, 'payment' => $payId]
            + ($app !== null ? ['application' => $app['ref']] : []), $staff);
        return ['student_id' => $sid, 'password' => $password, 'roll_no' => Student::normaliseRoll($roll), 'admission_no' => $admNo,
            'fee_id' => $feeId, 'payment_id' => $payId, 'warnings' => $warn];
    }

    /**
     * Everything the desk will write, checked first, so a mistake in the form
     * stops the admission before the account is made.
     */
    private static function checkDesk(array $in, array $files): array
    {
        $app = null;
        if ((int)($in['app_id'] ?? 0) > 0) {
            $app = self::find((int)$in['app_id']);
            if (!$app || $app['status'] !== 'waiting') {
                throw new InvalidArgumentException('This application is no longer waiting: it was admitted or refused, or it is not of your branches.');
            }
        }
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

        return ['app' => $app, 'batch' => $b, 'name' => $name, 'phone' => $phone, 'email' => $email, 'roll_no' => $roll, 'admission_no' => $number,
            'admitted_on' => $on, 'record' => $record, 'photo' => $photo, 'docs' => $docs, 'parent' => $parent,
            'structure' => $structure, 'pay' => $pay];
    }

    /**
     * An application admitted at the desk: its photo (when the desk took
     * none) and marksheet copied to the student, its agreement joined to
     * the account, the student emailed, and the application closed with
     * its files deleted. A piece that fails is a warning, like the desk's.
     *
     * @return list<string> warnings
     */
    private static function admitted(array $staff, array $app, int $sid, bool $takePhoto): array
    {
        $warn = [];
        foreach (self::files((int)$app['id']) as $f) {
            try {
                if ($f['kind'] === 'photo' && $takePhoto) {
                    StudentRecord::adoptPhoto($sid, (string)$f['file_path'], self::DIR);
                } elseif ($f['kind'] === 'marksheet') {
                    StudentDocs::adopt($staff, $sid, 'marksheet', 'Marksheet (from the admission form)', (string)$f['file_path'], self::DIR, (string)$f['file_name']);
                }
            } catch (RuntimeException $e) {
                $warn[] = 'The ' . ($f['kind'] === 'photo' ? 'photo' : 'marksheet') . ' from the form was not copied (' . error_text($e) . '). Add it on the student\'s page.';
            }
        }
        if ($app['consent_id']) {
            Consent::adopt((int)$app['consent_id'], $sid);
        }
        Db::update('admission_applications', ['status' => 'admitted', 'student_id' => $sid, 'decided_by' => (int)$staff['id'], 'decided_at' => date('Y-m-d H:i:s')],
            'id = ?', [(int)$app['id']]);
        self::dropFiles((int)$app['id']);
        try {
            Notify::welcome($sid);
        } catch (Throwable $e) {
            error_log('admission welcome: ' . $e->getMessage());
        }
        return $warn;
    }

    // ---- the public form ----------------------------------------------------------

    /** Has an admin opened the form (settings, read only here)? */
    public static function publicOn(): bool
    {
        return get_setting('admission_public') === '1';
    }

    /** @return list<int> the batches ticked for the form */
    private static function openIds(): array
    {
        return array_values(array_unique(array_filter(array_map('intval', explode(',', (string)get_setting('admission_batches'))))));
    }

    /** Batches the form offers: ticked and still active. */
    public static function openBatches(): array
    {
        if (!self::ready() || !($ids = self::openIds())) {
            return [];
        }
        return Db::all('SELECT b.id, b.name, b.category, b.branch_id FROM batches b WHERE b.is_active = 1 AND b.id IN (' . implode(',', $ids) . ') ORDER BY b.name');
    }

    /**
     * Is the public form open: the feature, the admin's switch, a batch to
     * apply to, and email working (the applicant proves theirs with a code).
     * The page, the menu and the sitemap all ask this.
     */
    public static function publicOpen(): bool
    {
        return self::on() && self::publicOn() && Mailer::configured() && self::openBatches() !== [];
    }

    /**
     * Open or close the form ($on null: leave it) and tick its batches.
     * Only an admin of every branch opens or closes it; an admin kept to
     * branches changes only their own branches' batches, the rest stay.
     */
    public static function setPublic(array $staff, ?bool $on, array $batchIds): void
    {
        if (!self::on()) {
            throw new InvalidArgumentException('Admission is switched off.');
        }
        if ($on !== null && Branch::limited($staff)) {
            throw new InvalidArgumentException('Only an admin of every branch opens or closes the admission form.');
        }
        $mine = array_map(static fn($b): int => (int)$b['id'], self::batches());
        $keep = array_diff(self::openIds(), $mine);
        $want = array_intersect(array_map('intval', $batchIds), $mine);
        $ids = array_values(array_unique(array_merge($keep, $want)));
        sort($ids);
        $was = [self::publicOn(), self::openIds()];
        set_setting('admission_batches', implode(',', $ids));
        if ($on !== null) {
            set_setting('admission_public', $on ? '1' : '0');
        }
        if ($was !== [self::publicOn(), $ids]) {
            StaffAudit::log('admission.public', self::publicOn() ? 'Form open' : 'Form closed', ['batches' => $ids], $staff);
        }
    }

    /**
     * Check a filled-in form and keep its files under names of ours, before
     * the code is sent. Nothing is in the database yet: the result waits in
     * the session until the email is proved, then submit() makes it.
     *
     * @throws InvalidArgumentException every problem, one a line
     */
    public static function prepare(array $in, array $files): array
    {
        if (!self::publicOpen()) {
            throw new InvalidArgumentException('The admission form is closed just now. Please ask the institute.');
        }
        $err = [];
        $b = null;
        foreach (self::openBatches() as $row) {
            if ((int)$row['id'] === (int)($in['batch_id'] ?? 0)) {
                $b = $row;
            }
        }
        if (!$b) {
            $err[] = 'Choose the batch you want to join.';
        }
        $name = $email = $phone = null;
        try {
            $name = Validate::name((string)($in['name'] ?? ''));
        } catch (RuntimeException $e) {
            $err[] = 'Student: ' . lcfirst($e->getMessage());
        }
        try {
            $email = Validate::email((string)($in['email'] ?? ''), true);
        } catch (RuntimeException $e) {
            $err[] = 'Student: ' . lcfirst($e->getMessage());
        }
        try {
            $phone = Validate::phone((string)($in['phone'] ?? ''), false);
        } catch (RuntimeException $e) {
            $err[] = 'Student: ' . lcfirst($e->getMessage());
        }
        $keys = array_flip(['dob', 'gender', 'address', 'school', 'class_level']);
        $record = [];
        try {
            if (trim((string)($in['dob'] ?? '')) === '') {
                throw new InvalidArgumentException('Give the date of birth.');
            }
            $record = array_intersect_key(StudentRecord::check(array_intersect_key($in, $keys)), $keys);
        } catch (InvalidArgumentException $e) {
            $err[] = $e->getMessage();
        }

        $age = (string)($in['age'] ?? '');
        if (!in_array($age, ['adult', 'guardian'], true)) {
            $err[] = 'Say whether the student is 18 or older, or under 18 with a parent\'s or guardian\'s agreement.';
        }
        $parent = ['name' => null, 'email' => null, 'phone' => null,
            'relation' => isset(Guardian::RELATIONS[$in['parent_relation'] ?? '']) ? (string)$in['parent_relation'] : 'guardian'];
        try {
            $v = trim((string)($in['parent_name'] ?? ''));
            $parent['name'] = $v !== '' ? Validate::name($v) : null;
            $v = trim((string)($in['parent_email'] ?? ''));
            $parent['email'] = $v !== '' ? Validate::email($v, true) : null;
            $v = trim((string)($in['parent_phone'] ?? ''));
            $parent['phone'] = $v !== '' ? Validate::phone($v, true) : null;
        } catch (RuntimeException $e) {
            $err[] = 'Parent: ' . lcfirst($e->getMessage());
        }
        if ($age === 'guardian' && ($parent['name'] === null || ($parent['email'] === null && $parent['phone'] === null))) {
            $err[] = 'For a student under 18, give the parent\'s or guardian\'s name and their email or mobile.';
        }
        if ($parent['email'] !== null && $email !== null && mb_strtolower($parent['email']) === mb_strtolower($email)) {
            $err[] = 'The parent\'s email must be their own, not the student\'s.';
        }
        if (($in['agree'] ?? '') !== '1') {
            $err[] = 'Tick the box to agree to the Terms and the Privacy Policy.';
        }

        $photo = $files['photo'] ?? null;
        if (!$photo || ($photo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $err[] = 'Add a recent photo of the student.';
            $photo = null;
        } else {
            try {
                self::checkFile($photo, StudentRecord::PHOTO_TYPES, StudentRecord::PHOTO_BYTES, 'The photo must be a JPG, PNG or WEBP picture.');
            } catch (InvalidArgumentException $e) {
                $err[] = 'Photo: ' . lcfirst($e->getMessage());
            }
        }
        $sheet = $files['marksheet'] ?? null;
        if ($sheet && ($sheet['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $sheet = null;
        }
        if ($sheet) {
            try {
                self::checkFile($sheet, StudentDocs::TYPES, Homework::maxBytes(), 'The marksheet must be a PDF or a JPG, PNG or WEBP picture.');
            } catch (InvalidArgumentException $e) {
                $err[] = 'Marksheet: ' . lcfirst($e->getMessage());
            }
        }
        if ($err) {
            throw new InvalidArgumentException(implode("\n", $err));
        }
        $email = mb_strtolower((string)$email);
        if (Db::value("SELECT 1 FROM admission_applications WHERE email = ? AND status = 'waiting'", [$email])) {
            throw new InvalidArgumentException('A form with this email is already waiting. The institute will be in touch.');
        }
        if ((int)Db::value('SELECT COUNT(*) FROM admission_applications WHERE ip_address = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)', [client_ip()]) >= self::PER_IP_DAY) {
            throw new InvalidArgumentException('Too many forms have been sent from this connection today. Please try again tomorrow, or call the institute.');
        }

        $kept = [];
        try {
            $kept[] = ['kind' => 'photo'] + Homework::store($photo, StudentRecord::PHOTO_TYPES, 'photo', self::DIR);
            if ($sheet) {
                $kept[] = ['kind' => 'marksheet'] + Homework::store($sheet, StudentDocs::TYPES, 'marksheet', self::DIR);
            }
        } catch (RuntimeException $e) {
            self::discard(['files' => $kept]);
            throw new InvalidArgumentException(error_text($e));
        }
        $guardian = implode(', ', array_filter([$parent['email'], $parent['phone']]));
        return ['batch_id' => (int)$b['id'], 'name' => $name, 'email' => $email, 'phone' => $phone] + $record + [
            'parent'  => $parent,
            'consent' => ['age' => $age, 'guardian' => $age === 'guardian' && $guardian !== '' ? $guardian : null,
                'guardian_email' => $age === 'guardian' ? $parent['email'] : null, 'guardian_phone' => $age === 'guardian' ? $parent['phone'] : null],
            'files'   => $kept,
        ];
    }

    /** A form given up before its code: its files go. */
    public static function discard(array $data): void
    {
        foreach ((array)($data['files'] ?? []) as $f) {
            Homework::remove((string)($f['path'] ?? ''), self::DIR);
        }
    }

    /**
     * The email was proved (student/verify.php): make the application from
     * what prepare() kept, and tell the applicant and the staff.
     *
     * @throws RuntimeException with a message for the applicant
     * @return string the application's reference
     */
    public static function submit(array $d, string $email): string
    {
        $b = null;
        foreach (self::publicOpen() ? self::openBatches() : [] as $row) {
            if ((int)$row['id'] === (int)($d['batch_id'] ?? 0)) {
                $b = $row;
            }
        }
        if (!$b) {
            self::discard($d);
            throw new RuntimeException('The admission form for this batch closed in the meantime. Please ask the institute.');
        }
        foreach ((array)($d['files'] ?? []) as $f) {
            if (!str_starts_with((string)$f['path'], 'uploads/' . self::DIR . '/') || !is_file(APP_ROOT . '/' . $f['path'])) {
                self::discard($d);
                throw new RuntimeException('The photo was not kept. Please fill in the form again.');
            }
        }
        $email = mb_strtolower(trim($email));
        if (Db::value("SELECT 1 FROM admission_applications WHERE email = ? AND status = 'waiting'", [$email])) {
            self::discard($d);
            throw new RuntimeException('A form with this email is already waiting. The institute will be in touch.');
        }
        $p = (array)($d['parent'] ?? []);
        $consent = Consent::record(['name' => $d['name'], 'email' => $email, 'phone' => $d['phone'] ?? null], 'admission', (array)$d['consent'], false);
        Db::begin();
        try {
            $ref = self::newRef();
            $id = Db::insert('admission_applications', [
                'ref' => $ref, 'batch_id' => (int)$b['id'], 'branch_id' => $b['branch_id'] !== null ? (int)$b['branch_id'] : null,
                'name' => (string)$d['name'], 'email' => $email, 'phone' => $d['phone'] ?? null,
                'dob' => $d['dob'] ?? null, 'gender' => $d['gender'] ?? null, 'address' => $d['address'] ?? null,
                'school' => $d['school'] ?? null, 'class_level' => $d['class_level'] ?? null,
                'parent_name' => $p['name'] ?? null, 'parent_email' => $p['email'] ?? null, 'parent_phone' => $p['phone'] ?? null,
                'parent_relation' => ($p['name'] ?? null) !== null || ($p['email'] ?? null) !== null ? ($p['relation'] ?? 'guardian') : null,
                'consent_id' => $consent, 'ip_address' => client_ip(),
            ]);
            foreach ((array)($d['files'] ?? []) as $f) {
                Db::insert('application_files', ['application_id' => $id, 'kind' => $f['kind'], 'file_path' => $f['path'],
                    'file_name' => mb_substr((string)$f['name'], 0, 160), 'file_ext' => $f['ext']]);
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            self::discard($d);
            throw $e;
        }
        try {
            self::tellReceived($id);
        } catch (Throwable $e) {
            error_log('admission mail: ' . $e->getMessage());
        }
        return $ref;
    }

    private static function newRef(): string
    {
        $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $ref = '';
            for ($i = 0; $i < 8; $i++) {
                $ref .= $abc[random_int(0, strlen($abc) - 1)];
            }
        } while (Db::value('SELECT 1 FROM admission_applications WHERE ref = ?', [$ref]));
        return $ref;
    }

    private static function tellReceived(int $id): void
    {
        $a = Db::one('SELECT a.*, b.name AS batch_name FROM admission_applications a LEFT JOIN batches b ON b.id = a.batch_id WHERE a.id = ?', [$id]);
        if (!$a) {
            return;
        }
        $brand = brand_name();
        Notify::queue((string)$a['email'], 'admission_received', 'We have your admission form, ' . $brand, [
            'Hello ' . $a['name'] . ',',
            'Thank you for applying to ' . $brand . ' for ' . $a['batch_name'] . '. Your form\'s reference is ' . $a['ref'] . '.',
            'The office will look at it and get in touch on this email' . ($a['phone'] ? ' or your mobile' : '') . '. Nothing is due until then.',
        ], null, 'admission:' . $id);
        if ($a['parent_email'] && $a['parent_email'] !== $a['email']) {
            Notify::queue((string)$a['parent_email'], 'admission_received', $a['name'] . '\'s admission form, ' . $brand, [
                'Hello' . ($a['parent_name'] ? ' ' . $a['parent_name'] : '') . ',',
                $a['name'] . ' has sent an admission form to ' . $brand . ' for ' . $a['batch_name'] . ' and gave this email as their parent\'s or guardian\'s. The form\'s reference is ' . $a['ref'] . '.',
                'The office will get in touch. If you did not expect this, reply to this email.',
            ], null, 'admission:' . $id);
        }
        $lines = ['A new admission form.', 'From: ' . $a['name'] . ' · ' . $a['email'] . ($a['phone'] ? ' · ' . $a['phone'] : ''),
            'Batch: ' . $a['batch_name'], 'Reference: ' . $a['ref']];
        foreach (Notify::staffAddresses() as $to) {
            Notify::queue($to, 'admission_staff', 'New admission form: ' . $a['name'] . ' (' . $brand . ')', $lines,
                ['Open the form', Notify::siteUrl('admin/admission.php?app=' . $id)], 'admission:' . $id);
        }
    }

    // ---- applications, for the admin ------------------------------------------------

    /** SQL: applications the admin may see (their branches, and those of no branch). */
    private static function scopeSql(string $alias = 'a'): string
    {
        $scope = Branch::scope();
        if ($scope === null) {
            return '';
        }
        $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
        return " AND ($a.branch_id IS NULL OR $a.branch_id IN (" . implode(',', array_map('intval', $scope)) . '))';
    }

    /** @return list<array> newest first, with the batch's name */
    public static function applications(string $status = 'waiting', int $limit = 200): array
    {
        if (!self::ready() || !in_array($status, ['waiting', 'admitted', 'refused'], true)) {
            return [];
        }
        return Db::all('SELECT a.*, b.name AS batch_name, s.roll_no FROM admission_applications a LEFT JOIN batches b ON b.id = a.batch_id
                        LEFT JOIN students s ON s.id = a.student_id
                        WHERE a.status = ?' . self::scopeSql('a') . ' ORDER BY a.id DESC LIMIT ' . max(1, $limit), [$status]);
    }

    /** Forms waiting, in the admin's branches. */
    public static function waitingCount(): int
    {
        return self::ready() ? (int)Db::value("SELECT COUNT(*) FROM admission_applications a WHERE a.status = 'waiting'" . self::scopeSql('a')) : 0;
    }

    /** One application the admin may see, with its batch's name. */
    public static function find(int $id): ?array
    {
        return self::ready() ? Db::one('SELECT a.*, b.name AS batch_name FROM admission_applications a LEFT JOIN batches b ON b.id = a.batch_id
                                         WHERE a.id = ?' . self::scopeSql('a'), [$id]) : null;
    }

    public static function files(int $appId): array
    {
        return Db::all("SELECT * FROM application_files WHERE application_id = ? ORDER BY kind = 'photo' DESC, id", [$appId]);
    }

    /** One file of an application the admin may see, or null. */
    public static function file(int $fileId): ?array
    {
        return self::ready() ? Db::one('SELECT f.* FROM application_files f JOIN admission_applications a ON a.id = f.application_id
                                         WHERE f.id = ?' . self::scopeSql('a'), [$fileId]) : null;
    }

    public static function sendFile(array $f, bool $inline): void
    {
        Homework::send((string)$f['file_path'], (string)$f['file_name'], (string)$f['file_ext'], $inline, self::DIR);
    }

    /** The admin says no, with a reason the applicant is sent. The files go at once. */
    public static function refuse(array $staff, int $id, string $reason): void
    {
        $a = self::find($id);
        if (!$a || $a['status'] !== 'waiting') {
            throw new InvalidArgumentException('This application is no longer waiting.');
        }
        $reason = trim((string)preg_replace('/\s+/u', ' ', $reason));
        if (mb_strlen($reason) < 3) {
            throw new InvalidArgumentException('Give the reason: the applicant is sent it.');
        }
        $reason = mb_substr($reason, 0, self::REASON_MAX);
        $n = Db::run("UPDATE admission_applications SET status = 'refused', refuse_reason = ?, decided_by = ?, decided_at = NOW()
                       WHERE id = ? AND status = 'waiting'", [$reason, (int)$staff['id'], $id])->rowCount();
        if ($n !== 1) {
            throw new InvalidArgumentException('This application is no longer waiting.');
        }
        self::dropFiles($id);
        StaffAudit::log('admission.refuse', $a['name'] . ' (' . $a['ref'] . ')', ['application' => $id, 'reason' => $reason], $staff);
        try {
            Notify::queue((string)$a['email'], 'admission_refused', 'Your admission form, ' . brand_name(), [
                'Hello ' . $a['name'] . ',',
                'Thank you for applying to ' . brand_name() . ' for ' . $a['batch_name'] . ' (reference ' . $a['ref'] . '). We cannot offer a place this time.',
                'The office says: ' . $reason,
                'If you have a question, reply to this email or contact the institute.',
            ], null, 'admission:refused:' . $id);
        } catch (Throwable $e) {
            error_log('admission refuse mail: ' . $e->getMessage());
        }
    }

    private static function dropFiles(int $appId): void
    {
        foreach (self::files($appId) as $f) {
            Homework::remove((string)$f['file_path'], self::DIR);
        }
        Db::run('DELETE FROM application_files WHERE application_id = ?', [$appId]);
    }

    /**
     * Retention: applications untouched since $cut go with their files, and
     * files of forms whose code never came (on no application) after a day.
     */
    public static function purgeOld(string $cut): int
    {
        if (!self::ready()) {
            return 0;
        }
        $n = 0;
        foreach (Db::all('SELECT id FROM admission_applications WHERE updated_at < ?', [$cut]) as $r) {
            self::dropFiles((int)$r['id']);
            $n += Db::run('DELETE FROM admission_applications WHERE id = ?', [(int)$r['id']])->rowCount();
        }
        $known = array_flip(array_column(Db::all('SELECT file_path FROM application_files'), 'file_path'));
        foreach (glob(UPLOAD_DIR . '/' . self::DIR . '/*.*') ?: [] as $path) {
            $base = basename($path);
            if ($base === 'index.html' || isset($known['uploads/' . self::DIR . '/' . $base])) {
                continue;
            }
            if ((int)filemtime($path) < time() - 86400) {
                @unlink($path);
            }
        }
        return $n;
    }

    /** An account erased: the application it came from goes too. */
    public static function eraseStudent(int $sid): void
    {
        if (!self::ready()) {
            return;
        }
        foreach (Db::all('SELECT id FROM admission_applications WHERE student_id = ?', [$sid]) as $r) {
            self::dropFiles((int)$r['id']);
            Db::run('DELETE FROM admission_applications WHERE id = ?', [(int)$r['id']]);
        }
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
