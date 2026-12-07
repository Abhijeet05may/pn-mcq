<?php

/**
 * Teacher users (Phase 9, migration 063): teachers outside the institute
 * who buy the paper builder and content (decision F13: they never run
 * students here). The only reader and writer of tutors.
 *
 * A teacher user is not a staff account: they have their own door
 * (tutor/), their own session key ($_SESSION['tutor']) and sign in only with
 * a code sent to their email (lib/Otp.php, purpose "tutor"). The same email
 * may also be a student's (decision F7); the two accounts never meet. They
 * never see a student, a mark or a phone number.
 *
 * Off until the super admin switches it on (Control Panel "tutors"). The
 * super admin may block one, with a note; a blocked teacher user is out at
 * once.
 */

declare(strict_types=1);

final class Tutor
{
    public const LOGO_DIR = 'tutors';
    public const LOGO_BYTES = 1024 * 1024;

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tutors'");
            } catch (PDOException $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** Open to teacher users at all: the table is there and the Control Panel switch is on. */
    public static function on(): bool
    {
        return self::ready() && Features::on('tutors');
    }

    private static ?bool $googleReady = null;

    /** Migration 083: tutors.google_sub. */
    public static function googleReady(): bool
    {
        if (self::$googleReady === null) {
            try {
                self::$googleReady = self::ready() && (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tutors' AND COLUMN_NAME = 'google_sub'");
            } catch (PDOException $e) {
                self::$googleReady = false;
            }
        }
        return self::$googleReady;
    }

    /** Whether "Continue with Google" is offered to teachers: the institute's Google keys saved. */
    public static function googleOffered(): bool
    {
        return self::on() && self::googleReady() && Google::configured();
    }

    /**
     * Back from Google with a proven email (decision F84). In order: the
     * teacher account joined to that Google login; else the one with that
     * email, joined now (never one joined to a different Google login); else
     * a new account, made on tutor/signup.php once they agree. A student's
     * account is never looked at (F7: the two stay apart).
     *
     * @param array{sub:string,email:string,name:string} $g from Google::finish()
     * @return string the page to go to next
     * @throws RuntimeException with a message for the teacher
     */
    public static function googleLanding(array $g): string
    {
        if (!self::on() || !self::googleReady()) {
            throw new RuntimeException('Teacher accounts are not open just now.');
        }
        $t = Db::one('SELECT * FROM tutors WHERE google_sub = ?', [$g['sub']]) ?: self::byEmail($g['email']);
        if ($t) {
            if ($t['google_sub'] !== null && $t['google_sub'] !== $g['sub']) {
                throw new RuntimeException('Your teacher account is joined to a different Google account. Use that one, or sign in with a code sent to your email.');
            }
            if ($t['status'] !== 'active') {
                throw new RuntimeException('This teacher account is closed. Please contact the institute.');
            }
            if ($t['google_sub'] === null) {
                Db::update('tutors', ['google_sub' => $g['sub']], 'id = ?', [(int)$t['id']]);
            }
            self::signIn((int)$t['id'], 'google');
            return 'tutor/index.php';
        }
        $_SESSION['tutor_new'] = ['email' => mb_strtolower($g['email']), 'at' => time(), 'name' => (string)$g['name'], 'google_sub' => $g['sub']];
        return 'tutor/signup.php';
    }

    public static function find(int $id): ?array
    {
        return $id > 0 ? (Db::one('SELECT * FROM tutors WHERE id = ?', [$id]) ?: null) : null;
    }

    public static function byEmail(string $email): ?array
    {
        return Db::one('SELECT * FROM tutors WHERE email = ?', [mb_strtolower(trim($email))]) ?: null;
    }

    // ---- making an account and signing in ---------------------------------------------------

    /**
     * Make the account after the email's code was right. $in: name,
     * institute_name, phone (optional), about (optional), and consent
     * (the box that says they read the Privacy Policy and the Terms).
     */
    public static function create(string $email, array $in): int
    {
        $email = mb_strtolower(trim($email));
        if (self::byEmail($email)) {
            throw new InvalidArgumentException('There is already a teacher account with this email. Sign in instead.');
        }
        if (empty($in['consent'])) {
            throw new InvalidArgumentException('Please read and agree to the Privacy Policy and the Terms.');
        }
        $row = self::fields($in);
        // A Google login proved the email (migration 083): joined from the start.
        if (!empty($in['google_sub']) && self::googleReady() && !Db::value('SELECT 1 FROM tutors WHERE google_sub = ?', [(string)$in['google_sub']])) {
            $row['google_sub'] = (string)$in['google_sub'];
        }
        $id = Db::insert('tutors', $row + ['email' => $email, 'consent_version' => Privacy::VERSION, 'consent_at' => date('Y-m-d H:i:s')]);
        Consent::record(['name' => $row['name'], 'email' => $email, 'phone' => $row['phone']], 'tutor', ['age' => 'adult', 'guardian' => null]);
        return $id;
    }

    /**
     * Change their own details (not the email: it is the sign-in). The
     * institute is changed only when the form sent it: since 1.80.0 it is on
     * Paper design, not My profile.
     */
    public static function update(int $id, array $in): void
    {
        Db::update('tutors', self::fields($in), 'id = ?', [$id]);
    }

    /** The name printed at the top of their papers (Paper design). */
    public static function setInstitute(int $id, string $name): void
    {
        Db::update('tutors', ['institute_name' => self::institute($name)], 'id = ?', [$id]);
    }

    private static function institute(string $name): ?string
    {
        $institute = trim((string)preg_replace('/\s+/u', ' ', $name));
        if (mb_strlen($institute) > 160) {
            throw new InvalidArgumentException('The institute name is up to 160 characters.');
        }
        return $institute !== '' ? $institute : null;
    }

    /** @return array<string, mixed> */
    private static function fields(array $in): array
    {
        $name = Validate::name((string)($in['name'] ?? ''));
        $phone = trim((string)($in['phone'] ?? ''));
        $row = [
            'name' => $name,
            'phone' => Validate::phone($phone),
            'about' => mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)($in['about'] ?? ''))), 0, 500) ?: null,
        ];
        if (array_key_exists('institute_name', $in)) {
            $row['institute_name'] = self::institute((string)$in['institute_name']);
        }
        return $row;
    }

    // ---- how their papers look (1.80.0) --------------------------------------------------------------

    /** The look every paper had before Paper design: what a design falls back to. */
    public const DESIGN_DEFAULTS = ['tagline' => '', 'footer' => '', 'columns' => 2, 'font' => 'normal', 'instructions' => '', 'show_marks' => 1];

    private static ?bool $designReady = null;

    /** True once migration 093 has added tutors.paper_design. */
    public static function designReady(): bool
    {
        if (self::$designReady === null) {
            try {
                self::$designReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tutors' AND COLUMN_NAME = 'paper_design'");
            } catch (Throwable $e) {
                self::$designReady = false;
            }
        }
        return self::$designReady;
    }

    /**
     * A design read from its stored JSON (a tutor row's paper_design, or a
     * paper's owner_design), every key present and in range; NULL or broken
     * JSON is the defaults.
     *
     * @return array{tagline:string, footer:string, columns:int, font:string, instructions:string, show_marks:int}
     */
    public static function design(?string $json): array
    {
        $d = $json ? json_decode($json, true) : null;
        $d = is_array($d) ? $d : [];
        return [
            'tagline' => mb_substr(trim((string)($d['tagline'] ?? '')), 0, 160),
            'footer' => mb_substr(trim((string)($d['footer'] ?? '')), 0, 160),
            'columns' => (int)($d['columns'] ?? 2) === 1 ? 1 : 2,
            'font' => ($d['font'] ?? '') === 'large' ? 'large' : 'normal',
            'instructions' => mb_substr(trim((string)($d['instructions'] ?? '')), 0, 2000),
            'show_marks' => (int)($d['show_marks'] ?? 1) === 0 ? 0 : 1,
        ];
    }

    /** Save their design from the Paper design form; the institute and logo are saved beside it. */
    public static function saveDesign(int $id, array $in): void
    {
        if (!self::designReady()) {
            throw new RuntimeException('Paper design needs the database update (migration 093).');
        }
        $oneLine = static fn(string $s): string => trim((string)preg_replace('/\s+/u', ' ', $s));
        foreach (['tagline' => 'The line under the name', 'footer' => 'The footer line'] as $k => $label) {
            if (mb_strlen($oneLine((string)($in[$k] ?? ''))) > 160) {
                throw new InvalidArgumentException($label . ' is up to 160 characters.');
            }
        }
        if (mb_strlen(trim((string)($in['instructions'] ?? ''))) > 2000) {
            throw new InvalidArgumentException('The instructions are up to 2,000 characters.');
        }
        $d = self::design(json_encode([
            'tagline' => $oneLine((string)($in['tagline'] ?? '')), 'footer' => $oneLine((string)($in['footer'] ?? '')),
            'columns' => (int)($in['columns'] ?? 2), 'font' => (string)($in['font'] ?? 'normal'),
            'instructions' => str_replace("\r\n", "\n", trim((string)($in['instructions'] ?? ''))), 'show_marks' => empty($in['show_marks']) ? 0 : 1,
        ]));
        Db::update('tutors', ['paper_design' => json_encode($d, JSON_UNESCAPED_UNICODE)], 'id = ?', [$id]);
    }

    /** Agree again to a changed Privacy Policy. */
    public static function agree(int $id): void
    {
        $t = self::find($id);
        Db::update('tutors', ['consent_version' => Privacy::VERSION, 'consent_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
        Consent::record(['name' => $t['name'] ?? null, 'email' => $t['email'] ?? null, 'phone' => $t['phone'] ?? null], 'tutor', ['age' => 'adult', 'guardian' => null]);
    }

    /**
     * Sign a proven teacher in ('code', 'google', 'signup'). Past their
     * device limit nothing is signed out by itself (1.81.0): the sign-in
     * waits in the session and they choose which device goes on
     * tutor/devices_choose.php, which finishes it with completeSignIn().
     */
    public static function signIn(int $id, string $method = 'code'): void
    {
        session_regenerate_id(true);
        if (TutorSession::full($id)) {
            $_SESSION['tutor_device_pick'] = ['id' => $id, 'method' => $method, 'at' => time()];
            redirect('tutor/devices_choose.php');
        }
        self::completeSignIn($id, $method);
    }

    /** The one place a teacher's session is made: the account, the sign-in time and IP, the device and its history. */
    public static function completeSignIn(int $id, string $method): void
    {
        unset($_SESSION['tutor_device_pick']);
        $t = self::find($id);
        // 'dev': this session was made with its device kept (1.81.0); one without it signed in before.
        $_SESSION['tutor'] = ['id' => $id, 'name' => (string)$t['name'], 'dev' => 1];
        Db::update('tutors', ['last_login_at' => date('Y-m-d H:i:s'), 'last_login_ip' => client_ip() ?: null], 'id = ?', [$id]);
        TutorSession::record($id, $method);
    }

    /** A sign-in waiting for its device to be chosen, still fresh, or null. */
    public static function devicePick(): ?array
    {
        $p = $_SESSION['tutor_device_pick'] ?? null;
        if (!is_array($p) || empty($p['id']) || time() - (int)($p['at'] ?? 0) > TutorSession::PICK_SECONDS) {
            unset($_SESSION['tutor_device_pick']);
            return null;
        }
        return $p;
    }

    public static function signOut(): void
    {
        if (!empty($_SESSION['tutor'])) {
            TutorSession::forget();
        }
        unset($_SESSION['tutor'], $_SESSION['tutor_code'], $_SESSION['tutor_new'], $_SESSION['tutor_device_pick']);
    }

    /**
     * The signed-in teacher user, read again on every page: blocked, or the
     * feature switched off, and they are out at once. A changed Privacy
     * Policy is agreed to first.
     */
    public static function requireTutor(bool $consentPage = false): array
    {
        $id = (int)($_SESSION['tutor']['id'] ?? 0);
        $t = self::on() && $id ? self::find($id) : null;
        if (!$t || $t['status'] !== 'active') {
            self::signOut();
            if ($t && $t['status'] === 'blocked') {
                flash('This teacher account is closed. Please contact the institute.', 'error');
            }
            redirect('tutor/login.php');
        }
        // A device signed out from another one (1.81.0) is out here too. Unset first, so its record is not forgotten twice.
        if (!TutorSession::still($id, !empty($_SESSION['tutor']['dev']))) {
            unset($_SESSION['tutor']);
            flash('You were signed out on this device from another one. Sign in again to carry on.', 'error');
            redirect('tutor/login.php');
        }
        if (!$consentPage && $t['consent_version'] !== Privacy::VERSION) {
            redirect('tutor/consent.php');
        }
        return $t;
    }

    // ---- the logo printed on their papers ------------------------------------------------------

    public static function setLogo(int $id, ?array $file): void
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return;
        }
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('The logo did not upload. Try again.');
        }
        if (filesize($file['tmp_name']) > self::LOGO_BYTES) {
            throw new InvalidArgumentException('The logo is larger than 1 MB.');
        }
        // The type comes from the file itself, never its name (rule 8).
        $info = @getimagesize($file['tmp_name']);
        $ext = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_WEBP => 'webp',
            default        => null,
        };
        if ($info === false || $ext === null) {
            throw new InvalidArgumentException('Only JPG, PNG and WEBP pictures are accepted.');
        }
        $dir = UPLOAD_DIR . '/' . self::LOGO_DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new InvalidArgumentException('Cannot write to the uploads folder.');
        }
        $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $ok = is_uploaded_file($file['tmp_name'])
            ? move_uploaded_file($file['tmp_name'], "$dir/$name")
            : (PHP_SAPI === 'cli' && copy($file['tmp_name'], "$dir/$name")); // tests only
        if (!$ok) {
            throw new InvalidArgumentException('Saving the logo failed.');
        }
        $old = (string)Db::value('SELECT logo_path FROM tutors WHERE id = ?', [$id]);
        Db::update('tutors', ['logo_path' => 'uploads/' . self::LOGO_DIR . '/' . $name], 'id = ?', [$id]);
        self::removeFile($old);
    }

    public static function removeLogo(int $id): void
    {
        $old = (string)Db::value('SELECT logo_path FROM tutors WHERE id = ?', [$id]);
        Db::update('tutors', ['logo_path' => null], 'id = ?', [$id]);
        self::removeFile($old);
    }

    private static function removeFile(?string $stored): void
    {
        if (!$stored || !str_starts_with($stored, 'uploads/' . self::LOGO_DIR . '/') || str_contains($stored, '..')) {
            return;
        }
        $path = APP_ROOT . '/' . $stored;
        if (is_file($path)) {
            @unlink($path);
        }
    }

    // ---- the super admin --------------------------------------------------------------------------

    public static function list(string $status = '', string $q = ''): array
    {
        $where = '1=1';
        $args = [];
        if (in_array($status, ['active', 'blocked'], true)) {
            $where .= ' AND status = ?';
            $args[] = $status;
        }
        if (trim($q) !== '') {
            $where .= ' AND (name LIKE ? OR email LIKE ? OR institute_name LIKE ?)';
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($q)) . '%';
            array_push($args, $like, $like, $like);
        }
        return Db::all("SELECT * FROM tutors WHERE $where ORDER BY created_at DESC LIMIT 500", $args);
    }

    /** Close an account (a note is required) or open it again; a staff log line each. */
    public static function setBlocked(array $staff, int $id, bool $blocked, string $note = ''): void
    {
        $t = self::find($id);
        if (!$t) {
            throw new InvalidArgumentException('That teacher account no longer exists.');
        }
        $note = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $note)), 0, 500);
        if ($blocked && $note === '') {
            throw new InvalidArgumentException('Give the reason for closing the account.');
        }
        Db::update('tutors', ['status' => $blocked ? 'blocked' : 'active', 'blocked_note' => $blocked ? $note : null], 'id = ?', [$id]);
        StaffAudit::log($blocked ? 'tutor.block' : 'tutor.unblock', (string)$t['name'] . ' (' . (string)$t['email'] . ')', $blocked ? ['note' => $note] : [], $staff);
    }

    // ---- papers: access and limits (migration 064) ----------------------------------------------------

    /** The site's limits when a teacher user has none of their own. */
    public const DEFAULT_PAPERS_MONTH = 20;
    public const DEFAULT_PAPER_QUESTIONS = 60;

    /** How lib/PrintPaper.php knows them: an id and the role 'tutor'. */
    public static function who(array $t): array
    {
        return ['id' => (int)$t['id'], 'role' => 'tutor', 'name' => (string)$t['name']];
    }

    /**
     * Papers a month and questions a paper: their own values (set by the super
     * admin), else what the products running today give (TutorShop::today()),
     * else the site's.
     */
    public static function limits(int $id): array
    {
        $t = self::find($id) ?? [];
        $site = static fn(string $k, int $d): int => max(1, (int)(get_setting($k) ?: $d));
        $bought = TutorShop::ready() ? TutorShop::today($id) : null;
        return [
            'papers' => !empty($t['papers_month']) ? (int)$t['papers_month'] : ($bought ? $bought['papers'] : $site('tutor_papers_month', self::DEFAULT_PAPERS_MONTH)),
            'questions' => !empty($t['paper_questions']) ? (int)$t['paper_questions'] : ($bought ? $bought['questions'] : $site('tutor_paper_questions', self::DEFAULT_PAPER_QUESTIONS)),
        ];
    }

    private static ?bool $logReady = null;

    /** True once migration 091 has made tutor_paper_log. */
    public static function logReady(): bool
    {
        if (self::$logReady === null) {
            try {
                self::$logReady = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tutor_paper_log'");
            } catch (Throwable $e) {
                self::$logReady = false;
            }
        }
        return self::$logReady;
    }

    /**
     * Papers started since the first of this month, deleted ones included
     * (migration 091): deleting a paper never gives its place back. Before
     * 091 has run, the papers still kept, as before.
     */
    public static function papersThisMonth(int $id): int
    {
        return self::logReady()
            ? (int)Db::value('SELECT COUNT(*) FROM tutor_paper_log WHERE tutor_id = ? AND created_at >= ?', [$id, date('Y-m-01 00:00:00')])
            : (int)Db::value("SELECT COUNT(*) FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ? AND created_at >= ?", [$id, date('Y-m-01 00:00:00')]);
    }

    /**
     * Make one of their papers: the check of their access and this month's
     * papers, the paper and its line in tutor_paper_log, in one transaction
     * under a lock on their account, so two presses at once cannot both take
     * the last place. $insert makes the paper and returns its id.
     */
    public static function makePaper(int $id, callable $insert): int
    {
        Db::begin();
        try {
            Db::value('SELECT id FROM tutors WHERE id = ? FOR UPDATE', [$id]);
            $why = self::startBlock($id);
            if ($why !== null) {
                throw new InvalidArgumentException($why);
            }
            $paperId = (int)$insert();
            if (self::logReady()) {
                Db::insert('tutor_paper_log', ['tutor_id' => $id, 'paper_id' => $paperId]);
            }
            Db::commit();
            return $paperId;
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /**
     * What the teacher may do with papers now: open (access running), until,
     * per_month, used, max_questions, can_start, and why not when not.
     */
    public static function paperAccess(array $t): array
    {
        $lim = self::limits((int)$t['id']);
        $today = date('Y-m-d');
        $given = $t['access_until'] ?? null;
        $bought = TutorShop::ready() ? TutorShop::today((int)$t['id']) : null;
        // The later of the super admin's own grant and what was bought; either opens it.
        $until = $given;
        if ($bought !== null && ($until === null || $until < $today || $bought['until'] > $until)) {
            $until = $bought['until'];
        }
        if ($until === null && TutorShop::ready()) {
            $until = Db::value('SELECT MAX(ends_on) FROM tutor_purchases WHERE tutor_id = ?', [(int)$t['id']]) ?: null;
        }
        $open = $until !== null && $until >= $today;
        $used = self::papersThisMonth((int)$t['id']);
        $shop = TutorShop::ready() && TutorShop::products(true) ? ' Choose a product under Buy access.' : ' The institute opens it for you.';
        // The free plan (1.79.0): without access, a few papers a month to see on screen only.
        $freeLimit = self::freePapers();
        $free = !$open && $freeLimit > 0 && ($t['status'] ?? 'active') === 'active';
        if ($free) {
            $why = $used >= $freeLimit
                ? 'On the free plan you can make ' . $freeLimit . ' paper' . ($freeLimit === 1 ? '' : 's') . ' a month, and you have. More from the first of next month, or buy a plan for more papers and to download them.'
                : '';
            return ['open' => false, 'free' => true, 'edit' => true, 'until' => $until, 'per_month' => $freeLimit, 'used' => $used, 'max_questions' => $lim['questions'],
                'can_start' => $used < $freeLimit, 'why' => $why];
        }
        $why = !$open
            ? ($until === null ? 'You do not have access to the paper builder yet.' . $shop : 'Your access ended on ' . date('j M Y', (int)strtotime((string)$until)) . '.' . $shop)
            : ($used >= $lim['papers'] ? 'You have started all ' . $lim['papers'] . ' papers for this month. More from the first of next month.' : '');
        return ['open' => $open, 'free' => false, 'edit' => $open, 'until' => $until, 'per_month' => $lim['papers'], 'used' => $used, 'max_questions' => $lim['questions'],
            'can_start' => $open && $used < $lim['papers'], 'why' => $why];
    }

    /** Papers a month on the free plan (setting tutor_free_papers_month, default 1; 0: no free plan). */
    public const DEFAULT_FREE_PAPERS = 1;

    public static function freePapers(): int
    {
        $v = get_setting('tutor_free_papers_month');
        return $v === null || $v === '' ? self::DEFAULT_FREE_PAPERS : max(0, min(100, (int)$v));
    }

    /**
     * True when their papers are to be seen on screen only: the free plan,
     * and printing closed (a paid account in its days after the end still
     * prints). Their print page then becomes the view inside the panel,
     * with their details across it and "NOT TO BE SOLD" for any print.
     */
    public static function viewOnly(array $t): bool
    {
        return self::printBlock($t) !== null && self::paperAccess($t)['free'];
    }

    /** Why they may not start a paper now, or null. */
    public static function startBlock(int $id): ?string
    {
        $t = self::find($id);
        if (!$t || $t['status'] !== 'active') {
            return 'This teacher account is not open.';
        }
        $a = self::paperAccess($t);
        return $a['can_start'] ? null : $a['why'];
    }

    // ---- downloads and the first steps (1.78.0) ------------------------------------------------------

    private static ?bool $downloadsReady = null;

    /** True once migration 092 has added print_papers.printed_at and tutors.first_print_at. */
    public static function downloadsReady(): bool
    {
        if (self::$downloadsReady === null) {
            try {
                self::$downloadsReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tutors' AND COLUMN_NAME = 'first_print_at'");
            } catch (Throwable $e) {
                self::$downloadsReady = false;
            }
        }
        return self::$downloadsReady;
    }

    /**
     * Their paper's print page was opened (to print or save as PDF): the
     * paper's printed_at, for its card, and their first_print_at, the last
     * step of the Home checklist. The paper's own updated_at is kept, so a
     * download never reads as a change. Never stops the print.
     */
    public static function notePrint(int $id, int $paperId): void
    {
        if (!self::downloadsReady()) {
            return;
        }
        try {
            Db::run("UPDATE print_papers SET printed_at = NOW(), updated_at = updated_at WHERE id = ? AND owner_kind = 'tutor' AND owner_id = ?", [$paperId, $id]);
            Db::run('UPDATE tutors SET first_print_at = NOW() WHERE id = ? AND first_print_at IS NULL', [$id]);
        } catch (Throwable $e) {
            error_log('Tutor::notePrint: ' . $e->getMessage());
        }
    }

    /**
     * The Home checklist for a new teacher: access, their institute's name
     * on papers, a first paper, a first download. Each with whether it is
     * done; all done, Home leaves it out.
     *
     * @return list<array{key:string, done:bool}>
     */
    public static function firstSteps(array $t): array
    {
        $id = (int)$t['id'];
        $made = self::logReady()
            ? (bool)Db::value('SELECT 1 FROM tutor_paper_log WHERE tutor_id = ? LIMIT 1', [$id])
            : (bool)Db::value("SELECT 1 FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ? LIMIT 1", [$id]);
        $a = self::paperAccess($t);
        return [
            // The free plan opens the builder too (1.79.0); downloading still waits for a plan.
            ['key' => 'access', 'done' => $a['open'] || $a['free']],
            ['key' => 'profile', 'done' => trim((string)($t['institute_name'] ?? '')) !== ''],
            ['key' => 'paper', 'done' => $made],
            ['key' => 'download', 'done' => !empty($t['first_print_at'])],
        ];
    }

    /**
     * A purchase (not the trial) that started in the last day and that this
     * browser has not been told about yet: Home shows it once, with what it
     * gives and the way to the first paper. Works whether the purchase came
     * back from a gateway, a code or the super admin.
     */
    public static function newPlan(array $t): ?array
    {
        if (!TutorShop::ready()) {
            return null;
        }
        $u = Db::one('SELECT u.*, p.name, p.papers_month, p.paper_questions FROM tutor_purchases u JOIN tutor_products p ON p.id = u.product_id
                       WHERE u.tutor_id = ? AND u.created_at >= NOW() - INTERVAL 1 DAY ORDER BY u.id DESC LIMIT 1', [(int)$t['id']]);
        if (!$u || TutorShop::isTrial($u) || (int)($_SESSION['tutor_plan_seen'] ?? 0) === (int)$u['id']) {
            return null;
        }
        $_SESSION['tutor_plan_seen'] = (int)$u['id'];
        return $u;
    }

    // ---- printing is part of the plan (1.77.0) -------------------------------------------------------

    /** How many days lead up to the end of access before they are reminded. */
    public const RENEW_DAYS = 3;

    /** Days papers still print after access ends (setting tutor_print_grace_days; 0: none). */
    public static function printGraceDays(): int
    {
        $v = get_setting('tutor_print_grace_days');
        return $v === null || $v === '' ? 0 : max(0, min(30, (int)$v));
    }

    /**
     * Why their papers may not be printed now (the paper, Set B and the
     * answer key alike), or null. Printing, like making a paper, is the
     * plan's: once access ends, and the super admin's days after it, nothing
     * prints. The papers stay, to print again on renewing.
     */
    public static function printBlock(array $t): ?string
    {
        if (($t['status'] ?? '') !== 'active') {
            return 'This teacher account is not open.';
        }
        $a = self::paperAccess($t);
        if ($a['open']) {
            return null;
        }
        $grace = self::printGraceDays();
        if ($a['until'] !== null && $grace > 0 && date('Y-m-d') <= date('Y-m-d', (int)strtotime($a['until'] . ' +' . $grace . ' days'))) {
            return null;
        }
        return $a['until'] === null
            ? 'Printing comes with access to the paper builder.'
            : 'Your access ended on ' . date('j M Y', (int)strtotime((string)$a['until'])) . '. Renew it to print your papers again; they are all kept.';
    }

    /**
     * True while what lets them print is only the free trial: no grant of the
     * super admin's own covers today and every purchase running is the trial
     * (or, in the days after access ends, the last one was). Their prints then
     * carry the trial's mark.
     */
    public static function printsAsTrial(array $t): bool
    {
        $today = date('Y-m-d');
        if (!empty($t['access_until']) && $t['access_until'] >= $today) {
            return false;
        }
        if (!TutorShop::ready()) {
            return false;
        }
        $running = TutorShop::active((int)$t['id']);
        if ($running) {
            foreach ($running as $u) {
                if (!TutorShop::isTrial($u)) {
                    return false;
                }
            }
            return true;
        }
        $last = Db::one('SELECT * FROM tutor_purchases WHERE tutor_id = ? AND starts_on <= CURDATE() ORDER BY ends_on DESC, id DESC LIMIT 1', [(int)$t['id']]);
        return $last !== null && TutorShop::isTrial($last) && (empty($t['access_until']) || $t['access_until'] < $last['ends_on']);
    }

    /**
     * Whether to remind them now: 'soon' with RENEW_DAYS or fewer left (0:
     * ends today), 'ended' once it has ended; null otherwise. A renewal
     * waiting to start already carries the end on (TutorShop::today()).
     *
     * @return array{stage: string, until: string, days: int, trial: bool}|null
     */
    public static function renewState(array $t): ?array
    {
        $a = self::paperAccess($t);
        if ($a['until'] === null) {
            return null;
        }
        $days = (int)round(((int)strtotime((string)$a['until']) - (int)strtotime(date('Y-m-d'))) / 86400);
        $trial = self::printsAsTrial($t);
        if ($a['open']) {
            return $days <= self::RENEW_DAYS ? ['stage' => 'soon', 'until' => (string)$a['until'], 'days' => max(0, $days), 'trial' => $trial] : null;
        }
        return ['stage' => 'ended', 'until' => (string)$a['until'], 'days' => $days, 'trial' => $trial];
    }

    /**
     * From cron/mail.php: one email RENEW_DAYS before their access ends and
     * one the day after it ended (or the day after that, should the job miss
     * a day), each once for that end date. Only open accounts, only while
     * teacher users are on.
     */
    public static function queueRenewReminders(): int
    {
        if (!self::on() || !TutorShop::ready()) {
            return 0;
        }
        $from = date('Y-m-d', strtotime('-2 days'));
        $to = date('Y-m-d', strtotime('+' . self::RENEW_DAYS . ' days'));
        $rows = Db::all("SELECT * FROM tutors t WHERE t.status = 'active' AND (t.access_until BETWEEN ? AND ?
                            OR EXISTS (SELECT 1 FROM tutor_purchases u WHERE u.tutor_id = t.id AND u.ends_on BETWEEN ? AND ?))", [$from, $to, $from, $to]);
        $shop = TutorShop::products(true) ? ['Buy access', Notify::siteUrl('tutor/products.php')] : null;
        $n = 0;
        foreach ($rows as $t) {
            $r = self::renewState($t);
            if ($r === null || ($r['stage'] === 'ended' && $r['until'] < $from)) {
                continue;
            }
            $what = $r['trial'] ? 'Your free trial of the paper builder' : 'Your access to the paper builder';
            $when = date('j M Y', (int)strtotime($r['until']));
            $paras = $r['stage'] === 'soon'
                ? ['Hello ' . $t['name'] . ',', $what . ' ends on ' . $when . '. After that you cannot start a paper or print the ones you have made.',
                   $shop ? 'Buy access before then and the new days follow straight on.' : 'Ask the institute to open it again before then.']
                : ['Hello ' . $t['name'] . ',', $what . ' ended on ' . $when . '. Your papers are all kept.',
                   $shop ? 'Buy access to start papers and print them again.' : 'Ask the institute to open it again.'];
            $subject = $r['stage'] === 'soon' ? ($r['trial'] ? 'Your free trial ends on ' : 'Your access ends on ') . date('j M', (int)strtotime($r['until'])) : ($r['trial'] ? 'Your free trial has ended' : 'Your access has ended');
            if (Notify::queue((string)$t['email'], 'tutor_access', $subject, $paras, $shop, ($r['stage'] === 'soon' ? 'tutorend:' : 'tutorended:') . (int)$t['id'] . ':' . $r['until'])) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * The super admin opens papers for a teacher until a day, with their own
     * limits (empty: the site's). A staff log line.
     */
    public static function setAccess(array $staff, int $id, string $until, string $papers, string $questions): void
    {
        $t = self::find($id);
        if (!$t) {
            throw new InvalidArgumentException('That teacher account no longer exists.');
        }
        $day = null;
        if (trim($until) !== '') {
            $d = DateTime::createFromFormat('!Y-m-d', trim($until));
            if (!$d || $d->format('Y-m-d') !== trim($until)) {
                throw new InvalidArgumentException('Choose the last day of access.');
            }
            $day = $d->format('Y-m-d');
        }
        $num = static function (string $v, int $max, string $what): ?int {
            $v = trim($v);
            if ($v === '') {
                return null;
            }
            if (!ctype_digit($v) || (int)$v < 1 || (int)$v > $max) {
                throw new InvalidArgumentException("$what: a number from 1 to $max, or leave it empty for the usual.");
            }
            return (int)$v;
        };
        Db::update('tutors', ['access_until' => $day, 'papers_month' => $num($papers, 1000, 'Papers a month'), 'paper_questions' => $num($questions, PrintPaper::MAX_ITEMS, 'Questions a paper')], 'id = ?', [$id]);
        StaffAudit::log('tutor.access', (string)$t['name'] . ' (' . (string)$t['email'] . ')', ['until' => $day, 'papers' => $papers, 'questions' => $questions], $staff);
    }

    /**
     * The visible chapters of one course ('course', its name; '' for chapters
     * of no course) or one subject ('subject', its id), for "Open all" and
     * "Close all" on the super admin's page. Reads only.
     *
     * @return int[]
     */
    public static function chaptersIn(string $kind, string $key): array
    {
        if ($kind === 'subject') {
            $rows = Db::all('SELECT id FROM chapters WHERE is_visible = 1 AND subject_id = ?', [(int)$key]);
        } elseif ($kind === 'course') {
            $rows = $key === ''
                ? Db::all("SELECT id FROM chapters WHERE is_visible = 1 AND (category IS NULL OR category = '')")
                : Db::all('SELECT id FROM chapters WHERE is_visible = 1 AND category = ?', [$key]);
        } else {
            return [];
        }
        return array_map('intval', array_column($rows, 'id'));
    }

    /** The order of every chapter list for teachers: course, subject, then the chapter's own place. */
    public const CHAPTER_ORDER = 'c.category, s.name, c.sort_order, c.name';

    /**
     * Chapter rows (category, subject_id, subject_name) in groups for a list,
     * order kept: by course, and by course and subject once they span more
     * than one subject. With one subject the lists read as they always did.
     *
     * @return array<string, array[]> label => rows
     */
    public static function chapterGroups(array $rows): array
    {
        $many = count(array_unique(array_map(static fn($c) => (int)($c['subject_id'] ?? 0), $rows))) > 1;
        $out = [];
        foreach ($rows as $c) {
            $label = (string)(($c['category'] ?? '') ?: 'Other');
            if ($many) {
                $label .= ' · ' . (string)(($c['subject_name'] ?? '') ?: 'No subject');
            }
            $out[$label][] = $c;
        }
        return $out;
    }

    /**
     * The chapters teachers may use (decision F4): exactly the ones ticked;
     * the only writer of chapters.tutor_open. A staff log line.
     *
     * @param int[] $chapterIds
     */
    public static function setOpenChapters(array $staff, array $chapterIds): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $chapterIds))));
        Db::run('UPDATE chapters SET tutor_open = 0 WHERE tutor_open = 1' . ($ids ? ' AND id NOT IN (' . implode(',', $ids) . ')' : ''));
        if ($ids) {
            Db::run('UPDATE chapters SET tutor_open = 1 WHERE id IN (' . implode(',', $ids) . ')');
        }
        StaffAudit::log('tutor.chapters', count($ids) . ' chapters open to teachers', ['chapters' => $ids], $staff);
        return count($ids);
    }

    // ---- their own data ------------------------------------------------------------------------------

    /** What we hold about them, for them to keep. */
    public static function export(int $id): array
    {
        $t = self::find($id) ?? [];
        return [
            'account' => array_intersect_key($t, array_flip(['name', 'email', 'phone', 'institute_name', 'about', 'status', 'consent_version', 'consent_at', 'last_login_at', 'created_at'])),
            // How their papers look (1.80.0).
            'paper_design' => self::designReady() ? self::design($t['paper_design'] ?? null) : null,
            // Their devices and sign-ins, with IPs (1.81.0); never a session hash.
            'sign_ins' => TutorSession::export((int)($t['id'] ?? 0)),
            'consents' => Db::all("SELECT version, created_at FROM consents WHERE context = 'tutor' AND email = ? ORDER BY id", [(string)($t['email'] ?? '')]),
            // Whether Google is joined, never Google's number for them.
            'google_joined' => !empty($t['google_sub']),
            'purchases' => TutorShop::ready() ? TutorShop::export($id) : [],
            // What they wrote to the institute from Help & support (1.87.0).
            'support_messages' => ContactMessage::forTutor((string)($t['email'] ?? ''), 500),
        ];
    }

    /** Delete their own account and logo; the record of their agreement loses its identity. */
    public static function deleteSelf(int $id): void
    {
        $t = self::find($id);
        if (!$t) {
            return;
        }
        self::removeFile((string)$t['logo_path']);
        Db::run("UPDATE consents SET name = NULL, email = NULL, phone = NULL, withdrawn_at = NOW() WHERE context = 'tutor' AND email = ?", [(string)$t['email']]);
        Db::run('DELETE FROM otp_codes WHERE target = ?', [(string)$t['email']]);
        // Their Help & support messages go with them (1.87.0).
        ContactMessage::forgetTutor((string)$t['email']);
        // Their papers go with them (migration 064); the bank's questions stay.
        if (Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'print_papers' AND COLUMN_NAME = 'owner_kind'")) {
            Db::run("DELETE FROM print_papers WHERE owner_kind = 'tutor' AND owner_id = ?", [$id]);
        }
        Db::run('DELETE FROM tutors WHERE id = ?', [$id]);
        self::signOut();
    }
}
