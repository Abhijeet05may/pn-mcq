<?php

declare(strict_types=1);

/**
 * What teacher users buy (migration 065, Phase 9): products and purchases.
 * The only reader and writer of tutor_products, tutor_product_chapters and
 * tutor_purchases. Money is paise, as for plans (Plans::money() shows it).
 *
 * A purchase starts only here: from a confirmed payment (Payments::markPaid())
 * or from the super admin. It runs from starts_on to ends_on, whole days.
 * Buying a product still running adds its days after the end of the one held;
 * two different products run side by side.
 *
 * What a teacher may do with papers (Tutor::paperAccess()) is read from both
 * the super admin's own grant (tutors.access_until and limits, migration 064)
 * and the purchases running today: papers a month are the products' added
 * together, questions a paper the largest, chapters all of theirs.
 */
final class TutorShop
{
    public const MAX_DAYS = 3650;
    public const MAX_PRICE_PAISE = 10000000;    // ₹1,00,000

    private static ?bool $ready = null;
    private static ?bool $payReady = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tutor_purchases'");
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** True once payments can carry a teacher user's payment (payments.tutor_id). */
    public static function payReady(): bool
    {
        if (self::$payReady === null) {
            try {
                self::$payReady = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'tutor_id'");
            } catch (Throwable $e) {
                self::$payReady = false;
            }
        }
        return self::$payReady;
    }

    // ---- products ---------------------------------------------------------------------------------

    /** Products in their order, with how many chapters each names and how many bought it. */
    private static ?bool $notesReady = null;

    /** Migration 083: notes in a product, codes, Google. */
    public static function notesReady(): bool
    {
        if (self::$notesReady === null) {
            try {
                self::$notesReady = self::ready() && (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tutor_product_note_sections'");
            } catch (PDOException $e) {
                self::$notesReady = false;
            }
        }
        return self::$notesReady;
    }

    /** The study material classes (note_sections) a product lets its buyer read (none: every class). */
    public static function productNoteSections(int $id): array
    {
        return self::notesReady() ? array_map('intval', array_column(Db::all('SELECT section_id FROM tutor_product_note_sections WHERE product_id = ?', [$id]), 'section_id')) : [];
    }

    /**
     * The study notes a teacher user may read today (decision F83): null for
     * none, [] for every section, else the section ids. From the products
     * running today that carry notes, while notes are on for the site.
     */
    public static function notesAccess(int $tutorId): ?array
    {
        if (!self::notesReady() || !Notes::enabled()) {
            return null;
        }
        $rows = Db::all('SELECT DISTINCT u.product_id FROM tutor_purchases u JOIN tutor_products p ON p.id = u.product_id
                          WHERE u.tutor_id = ? AND u.starts_on <= CURDATE() AND u.ends_on >= CURDATE() AND p.notes = 1', [$tutorId]);
        if (!$rows) {
            return null;
        }
        $sections = [];
        foreach ($rows as $r) {
            $ids = self::productNoteSections((int)$r['product_id']);
            if (!$ids) {
                return [];
            }
            $sections = array_merge($sections, $ids);
        }
        return array_values(array_unique($sections));
    }

    public static function products(bool $onSale = false): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT p.*, (SELECT COUNT(*) FROM tutor_product_chapters c WHERE c.product_id = p.id) AS chapter_count,
                               (SELECT COUNT(*) FROM tutor_purchases u WHERE u.product_id = p.id) AS sold
                          FROM tutor_products p' . ($onSale ? ' WHERE p.is_active = 1' : '') . ' ORDER BY p.sort_order, p.price_paise, p.id');
    }

    public static function product(int $id): ?array
    {
        return self::ready() ? Db::one('SELECT * FROM tutor_products WHERE id = ?', [$id]) : null;
    }

    /** The chapter ids a product names (none: every chapter open to teachers). */
    public static function productChapterIds(int $id): array
    {
        return array_map('intval', array_column(Db::all('SELECT chapter_id FROM tutor_product_chapters WHERE product_id = ?', [$id]), 'chapter_id'));
    }

    /** The names of the chapters a product opens now, for its card. */
    public static function productChapterNames(int $id): array
    {
        return array_column(Db::all('SELECT c.name FROM tutor_product_chapters pc JOIN chapters c ON c.id = pc.chapter_id
                                      WHERE pc.product_id = ? AND c.tutor_open = 1 AND c.is_visible = 1 ORDER BY c.category, c.sort_order, c.name', [$id]), 'name');
    }

    /** The lines on a product's card: from its own numbers, never from free text. */
    public static function lines(array $p): array
    {
        $chapters = self::productChapterIds((int)$p['id']);
        $open = $chapters ? count(self::productChapterNames((int)$p['id'])) : null;
        return array_merge([
            (int)$p['days'] . ' days of the paper builder',
            (int)$p['papers_month'] . ' papers a month',
            'Up to ' . (int)$p['paper_questions'] . ' questions a paper',
            $open === null ? 'Every chapter open to teachers' : $open . ' chosen chapter' . ($open === 1 ? '' : 's'),
            'Your institute\'s name and logo on every paper, with Set B and an answer key',
        ], self::noteLine($p));
    }

    /** "Study notes …" for a product's card, while notes are on: [] or one line. */
    private static function noteLine(array $p): array
    {
        if (empty($p['notes']) || !self::notesReady() || !Notes::enabled()) {
            return [];
        }
        $ids = self::productNoteSections((int)$p['id']);
        $names = $ids ? array_column(Db::all('SELECT name FROM note_sections WHERE id IN (' . implode(',', $ids) . ') ORDER BY sort_order, name'), 'name') : [];
        return ['Study notes to read on the site' . ($names ? ': ' . implode(', ', $names) : ', every class')];
    }

    /**
     * Add or change a product. A price is typed in rupees ("250" or "249.50").
     * Chapters may be only those open to teachers. A staff log line.
     */
    public static function saveProduct(array $staff, array $in, ?int $id = null): int
    {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Give the product a name (up to 120 characters).');
        }
        $desc = trim((string)($in['description'] ?? ''));
        if (mb_strlen($desc) > 500) {
            throw new InvalidArgumentException('Keep the line about it under 500 characters.');
        }
        $price = trim(str_replace([',', '₹', ' '], '', (string)($in['price'] ?? '')));
        if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $price) || (int)round((float)$price * 100) < 100 || (int)round((float)$price * 100) > self::MAX_PRICE_PAISE) {
            throw new InvalidArgumentException('Price: rupees, from ₹1 to ₹1,00,000.');
        }
        $num = static function (string $k, int $max, string $what) use ($in): int {
            $v = trim((string)($in[$k] ?? ''));
            if (!ctype_digit($v) || (int)$v < 1 || (int)$v > $max) {
                throw new InvalidArgumentException("$what: a number from 1 to $max.");
            }
            return (int)$v;
        };
        $row = [
            'name' => $name, 'description' => $desc !== '' ? $desc : null,
            'price_paise' => (int)round((float)$price * 100),
            'days' => $num('days', self::MAX_DAYS, 'Days'),
            'papers_month' => $num('papers_month', 1000, 'Papers a month'),
            'paper_questions' => $num('paper_questions', PrintPaper::MAX_ITEMS, 'Questions a paper'),
            'is_active' => empty($in['is_active']) ? 0 : 1,
            'sort_order' => (int)($in['sort_order'] ?? 0),
        ];
        $noteSections = [];
        if (self::notesReady()) {
            $row['notes'] = empty($in['notes']) ? 0 : 1;
            $wantS = array_values(array_unique(array_filter(array_map('intval', (array)($in['note_section_ids'] ?? [])))));
            $noteSections = $row['notes'] && $wantS ? array_map('intval', array_column(Db::all('SELECT id FROM note_sections WHERE id IN (' . implode(',', $wantS) . ')'), 'id')) : [];
        }
        $want = array_values(array_unique(array_filter(array_map('intval', (array)($in['chapter_ids'] ?? [])))));
        $chapters = $want ? array_map('intval', array_column(Db::all('SELECT id FROM chapters WHERE tutor_open = 1 AND id IN (' . implode(',', $want) . ')'), 'id')) : [];
        if ($want && !$chapters) {
            throw new InvalidArgumentException('None of those chapters is open to teachers. Open them first, or tick none for every open chapter.');
        }
        if ($id !== null && !self::product($id)) {
            throw new InvalidArgumentException('That product no longer exists.');
        }
        Db::begin();
        try {
            if ($id === null) {
                $id = Db::insert('tutor_products', $row);
            } else {
                Db::update('tutor_products', $row, 'id = ?', [$id]);
                Db::run('DELETE FROM tutor_product_chapters WHERE product_id = ?', [$id]);
            }
            foreach ($chapters as $c) {
                Db::insert('tutor_product_chapters', ['product_id' => $id, 'chapter_id' => $c]);
            }
            if (self::notesReady()) {
                Db::run('DELETE FROM tutor_product_note_sections WHERE product_id = ?', [$id]);
                foreach ($noteSections as $s) {
                    Db::insert('tutor_product_note_sections', ['product_id' => $id, 'section_id' => $s]);
                }
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        StaffAudit::log('tutor.product', $name, ['id' => $id, 'price_paise' => $row['price_paise'], 'days' => $row['days'],
            'papers' => $row['papers_month'], 'questions' => $row['paper_questions'], 'on_sale' => $row['is_active'], 'chapters' => $chapters, 'notes' => $row['notes'] ?? 0, 'note_sections' => $noteSections], $staff);
        return $id;
    }

    /** Delete a product nobody bought; one that was bought is taken off sale instead. */
    public static function deleteProduct(array $staff, int $id): void
    {
        $p = self::product($id);
        if (!$p) {
            return;
        }
        if (Db::value('SELECT 1 FROM tutor_purchases WHERE product_id = ? LIMIT 1', [$id])
            || (self::payReady() && Db::value('SELECT 1 FROM payments WHERE product_id = ? LIMIT 1', [$id]))) {
            throw new InvalidArgumentException('Someone has bought or started paying for this product, so it is kept. Take it off sale instead.');
        }
        Db::run('DELETE FROM tutor_products WHERE id = ?', [$id]);
        StaffAudit::log('tutor.product', (string)$p['name'] . ' (deleted)', ['id' => $id, 'deleted' => true], $staff);
    }

    // ---- purchases --------------------------------------------------------------------------------

    /** Purchases running today, with their product's numbers. */
    public static function active(int $tutorId): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT u.*, p.name, p.papers_month, p.paper_questions FROM tutor_purchases u JOIN tutor_products p ON p.id = u.product_id
                         WHERE u.tutor_id = ? AND u.starts_on <= CURDATE() AND u.ends_on >= CURDATE() ORDER BY u.ends_on', [$tutorId]);
    }

    // ---- the free trial (1.76.0) -------------------------------------------------------------

    /**
     * A free trial is a purchase of the product the super admin chose
     * (setting tutor_trial_product), given at sign-up: source 'staff' with no
     * staff member and this note, so no migration was needed. A staff grant
     * always names its staff member, so it is never mistaken for one.
     */
    public const TRIAL_NOTE = 'Free trial on sign-up';

    /** The product a new teacher account starts free, or null while the trial is off. */
    public static function trialProduct(): ?array
    {
        $id = (int)(get_setting('tutor_trial_product') ?? 0);
        return $id > 0 ? self::product($id) : null;
    }

    /** Choose the trial's product (0: no trial). A staff log line. */
    public static function setTrialProduct(array $staff, int $productId): void
    {
        if ($productId > 0 && !self::product($productId)) {
            throw new InvalidArgumentException('That product no longer exists.');
        }
        set_setting('tutor_trial_product', $productId > 0 ? (string)$productId : '');
        $p = $productId > 0 ? self::product($productId) : null;
        StaffAudit::log('tutor.trial', $p ? 'Free trial: ' . (string)$p['name'] : 'Free trial switched off', ['product' => $productId ?: null], $staff);
    }

    /** Whether a purchase row is a free trial. */
    public static function isTrial(array $u): bool
    {
        return ($u['source'] ?? '') === 'staff' && empty($u['created_by']) && (string)($u['note'] ?? '') === self::TRIAL_NOTE;
    }

    /**
     * Start the free trial for a new account: once per account, only while a
     * trial product is chosen. Returns the purchase, or null. Never throws, so
     * a trial problem never stops an account being made.
     */
    public static function startTrial(int $tutorId): ?array
    {
        try {
            $p = self::trialProduct();
            if (!self::ready() || !$p) {
                return null;
            }
            if (Db::value("SELECT 1 FROM tutor_purchases WHERE tutor_id = ? AND source = 'staff' AND created_by IS NULL AND note = ?", [$tutorId, self::TRIAL_NOTE])) {
                return null;
            }
            $id = self::grant($tutorId, (int)$p['id'], 'staff', 0, null, self::TRIAL_NOTE, null);
            return Db::one('SELECT * FROM tutor_purchases WHERE id = ?', [$id]);
        } catch (Throwable $e) {
            error_log('Teacher free trial not started: ' . $e->getMessage());
            return null;
        }
    }

    /** The last day of a free trial running today, or null. */
    public static function trialUntil(int $tutorId): ?string
    {
        foreach (self::active($tutorId) as $u) {
            if (self::isTrial($u)) {
                return (string)$u['ends_on'];
            }
        }
        return null;
    }

    /** Every purchase, newest first: running, waiting to start, and over. */
    public static function purchases(int $tutorId): array
    {
        if (!self::ready()) {
            return [];
        }
        return Db::all('SELECT u.*, p.name FROM tutor_purchases u JOIN tutor_products p ON p.id = u.product_id
                         WHERE u.tutor_id = ? ORDER BY u.ends_on DESC, u.id DESC', [$tutorId]);
    }

    /**
     * What the purchases give today: the last day covered without a gap from
     * today, papers a month (added together), questions a paper (the most),
     * and chapter ids (null: every chapter open to teachers). Null when no
     * purchase runs today.
     */
    public static function today(int $tutorId): ?array
    {
        $rows = self::active($tutorId);
        if (!$rows) {
            return null;
        }
        $papers = 0;
        $questions = 0;
        $chapters = [];
        $all = false;
        foreach ($rows as $r) {
            $papers += (int)$r['papers_month'];
            $questions = max($questions, (int)$r['paper_questions']);
            $ids = self::productChapterIds((int)$r['product_id']);
            if (!$ids) {
                $all = true;
            }
            $chapters = array_merge($chapters, $ids);
        }
        // A renewal waiting to start carries the end on, as long as there is no gap.
        $until = max(array_column($rows, 'ends_on'));
        foreach (Db::all('SELECT starts_on, ends_on FROM tutor_purchases WHERE tutor_id = ? AND starts_on > CURDATE() ORDER BY starts_on', [$tutorId]) as $next) {
            if ($next['starts_on'] <= date('Y-m-d', (int)strtotime($until . ' +1 day'))) {
                $until = max($until, (string)$next['ends_on']);
            }
        }
        return ['until' => $until, 'papers' => $papers, 'questions' => min($questions, PrintPaper::MAX_ITEMS),
            'chapters' => $all ? null : array_values(array_unique($chapters))];
    }

    /**
     * The chapter ids a teacher user may take questions from, or null for
     * every chapter open to teachers: the super admin's own grant opens them
     * all; otherwise the chapters of the purchases running today.
     */
    public static function chapterIds(array $tutor): ?array
    {
        $staffGrant = ($tutor['access_until'] ?? null) !== null && (string)$tutor['access_until'] >= date('Y-m-d');
        if ($staffGrant || !self::ready()) {
            return null;
        }
        $t = self::today((int)$tutor['id']);
        return $t === null ? null : $t['chapters'];
    }

    /**
     * Start a product for a teacher user: today, or the day after the same
     * product now held ends. Locked on the teacher's row so a return and a
     * webhook arriving together start one.
     *
     * @return int the purchase id
     */
    public static function grant(int $tutorId, int $productId, string $source, int $amountPaise = 0, ?int $paymentId = null, string $note = '', ?array $staff = null): int
    {
        // 'coupon': a code left nothing to pay (migration 083).
        if (!in_array($source, ['payment', 'staff', 'coupon'], true)) {
            throw new InvalidArgumentException('Unknown source.');
        }
        $p = self::product($productId);
        if (!$p) {
            throw new InvalidArgumentException('That product no longer exists.');
        }
        Db::begin();
        try {
            $t = Db::one('SELECT id, name, email FROM tutors WHERE id = ? FOR UPDATE', [$tutorId]);
            if (!$t) {
                throw new InvalidArgumentException('That teacher account no longer exists.');
            }
            if ($paymentId !== null && ($had = Db::value('SELECT id FROM tutor_purchases WHERE payment_id = ?', [$paymentId]))) {
                Db::commit();
                return (int)$had;
            }
            $last = Db::value('SELECT MAX(ends_on) FROM tutor_purchases WHERE tutor_id = ? AND product_id = ? AND ends_on >= CURDATE()', [$tutorId, $productId]);
            $start = $last ? date('Y-m-d', (int)strtotime($last . ' +1 day')) : date('Y-m-d');
            $end = date('Y-m-d', (int)strtotime($start . ' +' . ((int)$p['days'] - 1) . ' days'));
            $id = Db::insert('tutor_purchases', [
                'tutor_id' => $tutorId, 'product_id' => $productId, 'starts_on' => $start, 'ends_on' => $end,
                'amount_paise' => max(0, $amountPaise), 'source' => $source, 'payment_id' => $paymentId,
                'note' => trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null,
                'created_by' => $staff ? (int)$staff['id'] : null,
            ]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        if ($staff !== null) {
            StaffAudit::log('tutor.grant', (string)$t['name'] . ' (' . (string)$t['email'] . '): ' . (string)$p['name'],
                ['purchase' => $id, 'from' => $start, 'to' => $end, 'note' => $note], $staff);
        }
        return $id;
    }

    /** The super admin ends a purchase today (it covers up to yesterday). A staff log line. */
    public static function end(array $staff, int $purchaseId, string $note): void
    {
        $note = trim($note);
        if ($note === '') {
            throw new InvalidArgumentException('Say why it is ended.');
        }
        $u = Db::one('SELECT u.*, p.name, t.name AS tutor_name, t.email FROM tutor_purchases u JOIN tutor_products p ON p.id = u.product_id
                        LEFT JOIN tutors t ON t.id = u.tutor_id WHERE u.id = ?', [$purchaseId]);
        if (!$u || $u['ends_on'] < date('Y-m-d')) {
            throw new InvalidArgumentException('That purchase is already over.');
        }
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        Db::run('UPDATE tutor_purchases SET ends_on = ?, starts_on = LEAST(starts_on, ?), note = ? WHERE id = ?',
            [$yesterday, $yesterday, mb_substr(trim(((string)$u['note'] !== '' ? $u['note'] . ' · ' : '') . 'Ended: ' . $note), 0, 255), $purchaseId]);
        StaffAudit::log('tutor.end', (string)($u['tutor_name'] ?? 'Deleted account') . ': ' . (string)$u['name'],
            ['purchase' => $purchaseId, 'was_to' => $u['ends_on'], 'note' => $note], $staff);
    }

    /** Teacher users' payments, newest first, for the super admin. */
    public static function sales(int $limit = 100): array
    {
        if (!self::payReady()) {
            return [];
        }
        return Db::all('SELECT pay.*, p.name AS product_name, t.name AS tutor_name, t.email AS tutor_email
                          FROM payments pay LEFT JOIN tutor_products p ON p.id = pay.product_id LEFT JOIN tutors t ON t.id = pay.tutor_id
                         WHERE pay.tutor_id IS NOT NULL ORDER BY pay.id DESC LIMIT ' . max(1, min(500, $limit)));
    }

    /** Their purchases, for their data download. */
    public static function export(int $tutorId): array
    {
        return array_map(static fn(array $r): array => [
            'product' => $r['name'], 'from' => $r['starts_on'], 'to' => $r['ends_on'],
            'paid' => Plans::money((int)$r['amount_paise']), 'how' => match ($r['source']) { 'payment' => 'online payment', 'coupon' => 'an offer code', default => 'given by the institute' },
        ], self::purchases($tutorId));
    }
}
