<?php

/**
 * A student's full record (Phase 11.1, migration 068, decision F29) and the
 * log of who opened it. The only writer of the record columns of students
 * (dob, gender, address, school, class_level, admission_no, admitted_on,
 * emergency_name / relation / phone, photo) and the only reader and writer
 * of staff_data_views. The account itself (roll number, name, mobile,
 * email, batch, password) stays Student::save()'s.
 *
 * - Staff write the whole record (admin/student_edit.php); a student may
 *   correct only their address, school and class (selfUpdate()).
 * - An admission number is the admin's or made here: the setting
 *   admission_prefix (ADM), the year admitted and a running number, under
 *   a lock (nextAdmissionNo()). Unique when set. No Aadhaar or other
 *   identity number is ever kept.
 * - The photo: JPG, PNG or WEBP by its content (rule 8), our own name, up to
 *   PHOTO_BYTES, in uploads/students/ (deny-all); read only through the
 *   student_photo.php pages of admin/, teacher/ (decision: teachers see the
 *   photo and nothing more of the record) and student/photo.php.
 * - Every opening of a student's record by staff is a line in
 *   staff_data_views (viewed()), at most one per staff member, student and
 *   page in VIEW_GAP_MIN minutes. The super admin reads it
 *   (super/data_views.php); Retention deletes lines older than
 *   Privacy::DATA_VIEW_MONTHS.
 */

declare(strict_types=1);

final class StudentRecord
{
    public const DIR = 'students';
    public const GENDERS = ['female' => 'Female', 'male' => 'Male', 'other' => 'Other', 'undisclosed' => 'Prefer not to say'];
    public const PHOTO_TYPES = ['jpg', 'png', 'webp'];
    public const PHOTO_BYTES = 2 * 1024 * 1024;
    public const VIEW_GAP_MIN = 10;
    /** The record's columns, as the forms name them. */
    public const FIELDS = ['dob', 'gender', 'address', 'school', 'class_level', 'admission_no', 'admitted_on', 'emergency_name', 'emergency_relation', 'emergency_phone'];
    /** What a student corrects themselves. */
    public const SELF_FIELDS = ['address', 'school', 'class_level'];
    /** Pages that log an opening, => what the super admin reads. */
    public const PAGES = [
        'admin/student_edit.php' => 'Student details (admin)', 'admin/student_view.php' => 'Student window (admin)',
        'admin/attempt_view.php' => 'A paper (admin)', 'teacher/student.php' => 'Student page (teacher)', 'teacher/attempt.php' => 'A paper (teacher)',
        'admin/student_doc.php' => 'A document (admin)', 'admin/chat.php' => 'A conversation (admin)',
        'admin/ai_chats.php' => 'AI teacher conversation (admin)',
    ];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_data_views'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** The record of one student (the columns above and photo), or an empty one. */
    public static function of(int $sid): array
    {
        $blank = array_fill_keys(array_merge(self::FIELDS, ['photo']), null);
        if (!self::ready()) {
            return $blank;
        }
        return (Db::one('SELECT ' . implode(', ', array_keys($blank)) . ' FROM students WHERE id = ?', [$sid]) ?: []) + $blank;
    }

    /**
     * Staff save the record. $in: the FIELDS (admission_no empty: kept, or
     * made when $in['admission_auto'] is set or the student has none and is
     * given an admission date). $photo: an upload to replace the photo;
     * $removePhoto drops it.
     */
    public static function save(array $staff, int $sid, array $in, ?array $photo = null, bool $removePhoto = false): void
    {
        if (!self::ready()) {
            throw new InvalidArgumentException('The student record needs the database update (migration 068).');
        }
        $old = self::of($sid);
        $row = self::clean($in, self::FIELDS);
        $number = (string)($row['admission_no'] ?? '');
        unset($row['admission_no']);
        if ($number !== '') {
            if (Db::value('SELECT 1 FROM students WHERE admission_no = ? AND id <> ?', [$number, $sid])) {
                throw new InvalidArgumentException('Admission number ' . $number . ' is already another student\'s.');
            }
            $row['admission_no'] = $number;
        } elseif (empty($old['admission_no']) && (!empty($in['admission_auto']) || $row['admitted_on'] !== null)) {
            $row['admission_no'] = self::nextAdmissionNo($row['admitted_on']);
        }
        $oldPhoto = null;
        if ($photo && ($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if (($photo['error'] ?? 0) === UPLOAD_ERR_OK && (int)filesize((string)$photo['tmp_name']) > self::PHOTO_BYTES) {
                throw new InvalidArgumentException('The photo is larger than ' . Notes::size(self::PHOTO_BYTES) . '. Use a smaller one.');
            }
            $f = Homework::store($photo, self::PHOTO_TYPES, 'photo', self::DIR);
            $row['photo'] = $f['path'];
            $oldPhoto = $old['photo'];
        } elseif ($removePhoto) {
            $row['photo'] = null;
            $oldPhoto = $old['photo'];
        }
        try {
            Db::update('students', $row, 'id = ?', [$sid]);
        } catch (PDOException $e) {
            if (isset($row['photo'])) {
                Homework::remove($row['photo'], self::DIR);
            }
            if ($e->getCode() === '23000') {
                throw new InvalidArgumentException('That admission number is already another student\'s.');
            }
            throw $e;
        }
        if ($oldPhoto) {
            Homework::remove($oldPhoto, self::DIR);
        }
    }

    /** Check a record before anything is written (the admission desk): throws as save() would. */
    public static function check(array $in): array
    {
        return self::clean($in, self::FIELDS);
    }

    /** A free admission number typed by staff, or an error. */
    public static function checkNumber(string $number): string
    {
        $v = (string)(self::clean(['admission_no' => $number], ['admission_no'])['admission_no'] ?? '');
        if ($v !== '' && self::ready() && Db::value('SELECT 1 FROM students WHERE admission_no = ?', [$v])) {
            throw new InvalidArgumentException('Admission number ' . $v . ' is already another student\'s.');
        }
        return $v;
    }

    /** Take a stored picture of ours (an admission application's) as the student's photo. */
    public static function adoptPhoto(int $sid, string $stored, string $fromDir): void
    {
        $f = Homework::adopt($stored, $fromDir, self::PHOTO_TYPES, self::DIR, 'photo');
        $old = self::of($sid)['photo'];
        Db::update('students', ['photo' => $f['path']], 'id = ?', [$sid]);
        if ($old) {
            Homework::remove($old, self::DIR);
        }
    }

    /** A student corrects their own address, school and class. */
    public static function selfUpdate(int $sid, array $in): void
    {
        if (!self::ready()) {
            throw new InvalidArgumentException('Not available yet.');
        }
        Db::update('students', self::clean($in, self::SELF_FIELDS), 'id = ?', [$sid]);
    }

    /**
     * The next admission number: the prefix, the year and a running number
     * (ADM-2026-0001), taken under a lock so two admissions never share one.
     */
    public static function nextAdmissionNo(?string $date = null): string
    {
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)(get_setting('admission_prefix') ?: 'ADM'))) ?: 'ADM';
        $year = $date ? substr($date, 0, 4) : date('Y');
        $stem = substr($prefix, 0, 12) . '-' . $year . '-';
        Db::value('SELECT GET_LOCK(?, 5)', ['pn_admission_no']);
        try {
            $last = (string)(Db::value('SELECT admission_no FROM students WHERE admission_no LIKE ? ORDER BY LENGTH(admission_no) DESC, admission_no DESC LIMIT 1', [$stem . '%']) ?: '');
            $n = $last !== '' ? (int)substr($last, strlen($stem)) + 1 : 1;
            return $stem . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
        } finally {
            Db::value('SELECT RELEASE_LOCK(?)', ['pn_admission_no']);
        }
    }

    /** Give a student an admission number and date when they have none (an admission from an enquiry). */
    public static function admit(int $sid, ?string $on = null): void
    {
        if (!self::ready() || Db::value('SELECT admission_no FROM students WHERE id = ?', [$sid])) {
            return;
        }
        $on ??= date('Y-m-d');
        for ($try = 0; $try < 3; $try++) {
            try {
                Db::update('students', ['admission_no' => self::nextAdmissionNo($on), 'admitted_on' => $on], 'id = ? AND admission_no IS NULL', [$sid]);
                return;
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
            }
        }
    }

    /** @return array<string, string|null> the given fields, checked */
    private static function clean(array $in, array $fields): array
    {
        $row = [];
        $text = static fn(string $k, int $max): ?string => ($v = mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)($in[$k] ?? ''))), 0, $max)) !== '' ? $v : null;
        foreach ($fields as $k) {
            switch ($k) {
                case 'dob':
                    $row[$k] = self::date((string)($in[$k] ?? ''), 'The date of birth');
                    if ($row[$k] !== null && ($row[$k] > date('Y-m-d', strtotime('-2 years')) || $row[$k] < date('Y-m-d', strtotime('-100 years')))) {
                        throw new InvalidArgumentException('The date of birth does not look right.');
                    }
                    break;
                case 'admitted_on':
                    $row[$k] = self::date((string)($in[$k] ?? ''), 'The admission date');
                    if ($row[$k] !== null && $row[$k] > date('Y-m-d', strtotime('+60 days'))) {
                        throw new InvalidArgumentException('The admission date is too far ahead.');
                    }
                    break;
                case 'gender':
                    $g = (string)($in[$k] ?? '');
                    $row[$k] = isset(self::GENDERS[$g]) ? $g : null;
                    break;
                case 'admission_no':
                    $v = strtoupper(trim((string)($in[$k] ?? '')));
                    if ($v !== '' && !preg_match('/^[A-Z0-9][A-Z0-9\-\/]{0,29}$/', $v)) {
                        throw new InvalidArgumentException('An admission number: letters, digits, - and / only, up to 30.');
                    }
                    $row[$k] = $v !== '' ? $v : null;
                    break;
                case 'emergency_name':
                    $v = $text($k, 80);
                    if ($v !== null) {
                        try {
                            $v = Validate::name($v);
                        } catch (RuntimeException $e) {
                            throw new InvalidArgumentException('Emergency contact: use letters and spaces only in the name.');
                        }
                    }
                    $row[$k] = $v;
                    break;
                case 'emergency_phone':
                    try {
                        $row[$k] = Validate::phone((string)($in[$k] ?? ''));
                    } catch (RuntimeException $e) {
                        throw new InvalidArgumentException('Emergency contact: ' . lcfirst($e->getMessage()));
                    }
                    break;
                case 'address':
                    $row[$k] = $text($k, 300);
                    break;
                case 'school':
                    $row[$k] = $text($k, 160);
                    break;
                case 'class_level':
                    $row[$k] = $text($k, 40);
                    break;
                case 'emergency_relation':
                    $row[$k] = $text($k, 40);
                    break;
            }
        }
        return $row;
    }

    private static function date(string $v, string $what): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        $d = DateTime::createFromFormat('!Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) {
            throw new InvalidArgumentException($what . ' does not look right.');
        }
        return $v;
    }

    // ---- the photo ------------------------------------------------------------------------

    /** Send a student's photo; the caller has checked who is asking. */
    public static function sendPhoto(int $sid): void
    {
        $p = self::ready() ? (string)(Db::value('SELECT photo FROM students WHERE id = ?', [$sid]) ?: '') : '';
        if ($p === '') {
            http_response_code(404);
            exit('No photo.');
        }
        $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION));
        Homework::send($p, 'photo.' . $ext, $ext, true, self::DIR);
    }

    public static function hasPhoto(int $sid): bool
    {
        return self::ready() && (bool)Db::value('SELECT photo FROM students WHERE id = ? AND photo IS NOT NULL', [$sid]);
    }

    // ---- who opened a record ---------------------------------------------------------------

    /** A staff member opened this student's record on $page (a key of PAGES). Never stops the page. */
    public static function viewed(?array $staff, int $sid, string $page): void
    {
        if (!self::ready() || $sid <= 0 || empty($staff['id'])) {
            return;
        }
        try {
            if (Db::value('SELECT 1 FROM staff_data_views WHERE staff_id = ? AND student_id = ? AND page = ? AND viewed_at > NOW() - INTERVAL ' . self::VIEW_GAP_MIN . ' MINUTE',
                [(int)$staff['id'], $sid, $page])) {
                return;
            }
            Db::insert('staff_data_views', ['staff_id' => (int)$staff['id'], 'student_id' => $sid, 'page' => mb_substr($page, 0, 60),
                'ip_address' => PHP_SAPI === 'cli' ? null : (client_ip() ?: null)]);
        } catch (PDOException $e) {
            error_log('data view log: ' . $e->getMessage());
        }
    }

    /**
     * Lines for the super admin, newest first. $f: q (student's name, roll
     * or admission number), staff (id), from, to (Y-m-d).
     *
     * @return array{rows:list<array>,total:int}
     */
    public static function views(array $f, int $page = 1, int $per = 50): array
    {
        if (!self::ready()) {
            return ['rows' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $args = [];
        if (($q = trim((string)($f['q'] ?? ''))) !== '') {
            $where[] = '(s.name LIKE ? OR s.roll_no LIKE ? OR s.admission_no LIKE ?)';
            array_push($args, "%$q%", "%$q%", "%$q%");
        }
        if (!empty($f['staff'])) {
            $where[] = 'v.staff_id = ?';
            $args[] = (int)$f['staff'];
        }
        foreach (['from' => '>=', 'to' => '<'] as $k => $op) {
            if (!empty($f[$k]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f[$k])) {
                $where[] = "v.viewed_at $op " . ($k === 'to' ? '? + INTERVAL 1 DAY' : '?');
                $args[] = $f[$k];
            }
        }
        $w = implode(' AND ', $where);
        $from = 'FROM staff_data_views v JOIN students s ON s.id = v.student_id LEFT JOIN admin_users au ON au.id = v.staff_id';
        $total = (int)Db::value("SELECT COUNT(*) $from WHERE $w", $args);
        $page = max(1, $page);
        $rows = Db::all("SELECT v.*, s.name AS student_name, s.roll_no, au.display_name AS staff_name, au.role AS staff_role $from WHERE $w
                          ORDER BY v.viewed_at DESC, v.id DESC LIMIT " . (int)$per . ' OFFSET ' . (($page - 1) * (int)$per), $args);
        return ['rows' => $rows, 'total' => $total];
    }

    /** Retention: lines older than the date go. */
    public static function purgeViews(string $before): int
    {
        return self::ready() ? Db::run('DELETE FROM staff_data_views WHERE viewed_at < ?', [$before])->rowCount() : 0;
    }

    // ---- data rights ------------------------------------------------------------------------

    /** For the student's data download: the record (the photo by name only). */
    public static function export(int $sid): array
    {
        if (!self::ready()) {
            return [];
        }
        $r = self::of($sid);
        $r['photo'] = $r['photo'] ? 'kept (download it from your Profile)' : null;
        return $r;
    }

    /** Erasing an account: the record is emptied and the photo deleted. */
    public static function erase(int $sid): void
    {
        if (!self::ready()) {
            return;
        }
        $photo = Db::value('SELECT photo FROM students WHERE id = ?', [$sid]);
        Db::update('students', array_fill_keys(array_merge(self::FIELDS, ['photo']), null), 'id = ?', [$sid]);
        if ($photo) {
            Homework::remove((string)$photo, self::DIR);
        }
    }
}
