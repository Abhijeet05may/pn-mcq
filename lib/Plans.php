<?php

/**
 * Paid plans (migration 025): what the admin sells, and who holds which.
 *
 * Money is in paise throughout; only the pages show rupees. What a plan
 * includes is its column in feature_access ("plan:<id>", lib/Access.php),
 * not a field here.
 *
 * Owner's rules (13 November 2026): a plan is for a "user" account (an
 * institute student needs none and is never limited by one); a new plan
 * starts at once and the days left on the current one are added to it;
 * no refund once a plan has started.
 */

declare(strict_types=1);

final class Plans
{
    /** @var array<int,?array> active purchase per student, per request */
    private static array $active = [];

    // ---- the plans ------------------------------------------------------------------

    /** @return array<int,array> */
    public static function all(bool $activeOnly = false): array
    {
        // On sale means plans switched on (Control Panel); staff lists ($activeOnly false) still show every plan.
        if ($activeOnly && !Features::on('plans')) {
            return [];
        }
        try {
            return Db::all('SELECT * FROM plans' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, id');
        } catch (PDOException $e) {
            // A database without 025: no plans to offer.
            return [];
        }
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM plans WHERE id = ?', [$id]);
    }

    /** What the plan costs now: the sale price while the sale lasts. */
    public static function price(array $plan): int
    {
        $sale = $plan['sale_price_paise'] !== null ? (int)$plan['sale_price_paise'] : null;
        $on = $sale !== null && $sale < (int)$plan['price_paise']
            && ($plan['sale_ends_at'] === null || strtotime((string)$plan['sale_ends_at']) > time());
        return $on ? $sale : (int)$plan['price_paise'];
    }

    public static function onSale(array $plan): bool
    {
        return self::price($plan) < (int)$plan['price_paise'];
    }

    /** "₹250", or "₹249.50". */
    public static function money(int $paise): string
    {
        return '₹' . ($paise % 100 === 0 ? number_format(intdiv($paise, 100)) : number_format($paise / 100, 2));
    }

    /** Rupees as typed ("250", "249.5") to paise; null when it is not a sum of money. */
    public static function paise(string $rupees): ?int
    {
        $rupees = trim(str_replace([',', '₹', ' '], '', $rupees));
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $rupees)) {
            return null;
        }
        return (int)round((float)$rupees * 100);
    }

    /**
     * Add or change a plan from the admin's form.
     *
     * @throws RuntimeException with a message for the admin
     */
    public static function save(int $id, array $in, string $by): int
    {
        $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 80);
        if (mb_strlen($name) < 2) {
            throw new RuntimeException('Give the plan a name.');
        }
        $price = self::paise((string)($in['price'] ?? ''));
        if ($price === null || $price < 100) {
            throw new RuntimeException('The price is in rupees, at least ₹1, for example 250.');
        }
        $saleRaw = trim((string)($in['sale_price'] ?? ''));
        $sale = $saleRaw === '' ? null : self::paise($saleRaw);
        if ($saleRaw !== '' && ($sale === null || $sale < 100 || $sale >= $price)) {
            throw new RuntimeException('A sale price is lower than the price, and at least ₹1. Leave it empty for no sale.');
        }
        $until = trim((string)($in['sale_ends'] ?? ''));
        $saleEnds = $sale !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) ? $until . ' 23:59:59' : null;
        $days = (int)($in['days'] ?? 0);
        if ($days < 1 || $days > 3650) {
            throw new RuntimeException('A plan lasts between 1 and 3650 days.');
        }
        $data = [
            'name'             => $name,
            'description'      => mb_substr(trim((string)($in['description'] ?? '')), 0, 2000) ?: null,
            'price_paise'      => $price,
            'sale_price_paise' => $sale,
            'sale_ends_at'     => $saleEnds,
            'days'             => $days,
            'is_active'        => !empty($in['is_active']) ? 1 : 0,
            'sort_order'       => max(0, min(999, (int)($in['sort_order'] ?? 0))),
        ];
        // Only a form that showed the course boxes changes them.
        $courses = isset($in['courses_sent']) ? (array)($in['course_ids'] ?? []) : null;
        if ($id > 0) {
            Db::update('plans', $data, 'id = ?', [$id]);
            if ($courses !== null) {
                self::setCourses($id, $courses);
            }
            return $id;
        }
        $id = Db::insert('plans', $data);
        // A new plan starts with what an institute student has; the admin
        // then sets its column on Feature access. Access::PLAN_START names
        // what a plan starts without.
        $start = [];
        foreach (Access::FEATURES as $f => [, $kind]) {
            $v = array_key_exists($f, Access::PLAN_START) ? Access::PLAN_START[$f] : Access::audienceValue('student', $f);
            $start[$f] = $kind === 'bool' ? ($v ? '1' : '0') : ($v === null ? '' : (string)$v);
        }
        Access::save('plan:' . $id, $start, $by);
        if ($courses !== null) {
            self::setCourses($id, $courses);
        }
        return $id;
    }

    /** A plan someone has held is switched off, never deleted: its receipts point at it. */
    public static function delete(int $id): bool
    {
        if (Db::value('SELECT 1 FROM plan_purchases WHERE plan_id = ? LIMIT 1', [$id])) {
            Db::update('plans', ['is_active' => 0], 'id = ?', [$id]);
            return false;
        }
        Db::run('DELETE FROM feature_access WHERE audience = ?', ['plan:' . $id]);
        Db::run('DELETE FROM plans WHERE id = ?', [$id]);
        return true;
    }

    /**
     * What a plan includes, in words, for its card: from its column on
     * Feature access, so the card never says more than the plan gives.
     * First, where the site has more than one course, the courses it is
     * for (migration 034), so every card and receipt page says so.
     *
     * @return string[]
     */
    public static function features(int $planId, bool $withCourses = true): array
    {
        $lines = self::lines(static fn(string $f): ?int => Access::audienceValue('plan:' . $planId, $f));
        if ($withCourses && count(Course::all(true)) > 1) {
            array_unshift($lines, self::coverageLine($planId));
        }
        return $lines;
    }

    /**
     * A free account in the same words, for the homepage's pricing: from
     * the "user" column, with the two limits a free account feels most.
     *
     * @return string[]
     */
    public static function freeFeatures(): array
    {
        $v = static fn(string $f): ?int => Access::audienceValue('user', $f);
        $out = self::lines($v);
        $max = $v('max_questions');
        if ($max !== null) {
            array_splice($out, 1, 0, ['Up to ' . $max . ' questions in a test']);
        }
        if ($v('daily_set')) {
            $out[] = 'Daily revision set of ten';
        }
        return $out;
    }

    /** @param callable(string): ?int $v one audience's value of a feature */
    private static function lines(callable $v): array
    {
        // A card never promises a feature switched off for the whole site.
        $raw = $v;
        $v = static fn(string $f): ?int => Features::accessOff($f) ? 0 : $raw($f);
        $out = [];
        $tests = $v('tests');
        $out[] = $tests === null ? 'Unlimited tests' : ($tests . ' test' . ($tests === 1 ? '' : 's') . ' a day');
        $out[] = $v('first_chapter_only') ? 'The first chapter' : 'Every chapter' . ($v('multi_chapter') ? ', several in one test' : '');
        if ($v('mock_papers')) {
            $out[] = 'Full mock papers';
        }
        if ($v('solutions')) {
            $out[] = 'Worked solutions to every question';
        }
        if ($v('retry_practice')) {
            $out[] = 'Retry wrong answers and practise from your notebook';
        }
        if ($v('progress')) {
            $out[] = 'Progress map and weak chapters';
        }
        // Only while notes are on: a card never promises what is switched off.
        if ($v('notes') && Notes::enabled()) {
            $out[] = 'Study notes for every chapter';
        }
        // Videos off is already a 0 through Features::ACCESS.
        if ($v('lectures') && Lectures::ready()) {
            $out[] = 'Recorded lectures';
        }
        $g = $v('group_tests');
        if ($g === null || $g > 0) {
            $out[] = 'Group tests with friends' . ($g === null ? '' : ': make ' . $g . ' a day');
        }
        $ai = $v('ai_per_day');
        if ($ai === null || $ai > 0) {
            $out[] = 'AI teacher' . ($ai === null ? '' : ': ' . $ai . ' answers a day');
        }
        // A student's own DPP written by the AI (2.8.0); off in the Control Panel is a 0 already.
        $od = $v('own_dpp');
        if (($od === null || $od > 0) && OwnDpp::ready()) {
            $out[] = 'Your own DPPs made by the AI' . ($od === null ? '' : ': ' . $od . ' a day');
        }
        $d = $v('doubts_per_day');
        if ($d === null || $d > 0) {
            $out[] = 'Ask a teacher' . ($d === null ? '' : ': ' . $d . ' doubt' . ($d === 1 ? '' : 's') . ' a day');
        }
        $dev = $v('devices');
        if ($dev !== null) {
            $out[] = 'On ' . $dev . ' device' . ($dev === 1 ? '' : 's') . ' at once';
        }
        return $out;
    }

    // ---- who holds which -------------------------------------------------------------------

    /** The student's plan now (purchase row with the plan's name), or null. */
    public static function active(int $studentId): ?array
    {
        if (!array_key_exists($studentId, self::$active)) {
            try {
                self::$active[$studentId] = Db::one(
                    'SELECT pp.*, p.name AS plan_name FROM plan_purchases pp JOIN plans p ON p.id = pp.plan_id
                      WHERE pp.student_id = ? AND pp.starts_at <= NOW() AND pp.ends_at > NOW()
                      ORDER BY pp.ends_at DESC, pp.id DESC LIMIT 1',
                    [$studentId]
                );
            } catch (PDOException $e) {
                self::$active[$studentId] = null;
            }
        }
        return self::$active[$studentId];
    }

    /** @return array<int,array> every plan the student has held, newest first */
    public static function history(int $studentId): array
    {
        return Db::all(
            'SELECT pp.*, p.name AS plan_name FROM plan_purchases pp JOIN plans p ON p.id = pp.plan_id
              WHERE pp.student_id = ? ORDER BY pp.id DESC',
            [$studentId]
        );
    }

    /**
     * Give a student a plan: from now, for the plan's days (or $days), plus
     * the days left on the plan they hold, which ends now.
     *
     * @return int the purchase id
     */
    public static function grant(int $studentId, int $planId, string $source, int $amountPaise = 0,
                                 ?int $paymentId = null, ?string $note = null, string $by = '', ?int $days = null): int
    {
        $plan = self::find($planId);
        if (!$plan) {
            throw new RuntimeException('That plan no longer exists.');
        }
        if (!in_array($source, ['payment', 'redeem', 'staff'], true)) {
            throw new InvalidArgumentException('Unknown source.');
        }
        $days = max(1, $days ?? (int)$plan['days']);
        Db::begin();
        try {
            $now = time();
            $left = 0;
            foreach (Db::all('SELECT id, ends_at FROM plan_purchases WHERE student_id = ? AND starts_at <= NOW() AND ends_at > NOW() FOR UPDATE', [$studentId]) as $cur) {
                $left = max($left, strtotime((string)$cur['ends_at']) - $now);
                Db::run('UPDATE plan_purchases SET ends_at = ? WHERE id = ?', [date('Y-m-d H:i:s', $now), (int)$cur['id']]);
            }
            $id = Db::insert('plan_purchases', [
                'student_id'   => $studentId,
                'plan_id'      => $planId,
                'starts_at'    => date('Y-m-d H:i:s', $now),
                'ends_at'      => date('Y-m-d H:i:s', $now + $days * 86400 + $left),
                'source'       => $source,
                'payment_id'   => $paymentId,
                'amount_paise' => max(0, $amountPaise),
                'note'         => $note !== null ? mb_substr($note, 0, 255) : null,
                'created_by'   => $by !== '' ? mb_substr($by, 0, 120) : null,
            ]);
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        unset(self::$active[$studentId]);
        Access::forget();
        return $id;
    }

    /** Staff end a student's plan now (a mistake, a chargeback). */
    public static function end(int $studentId, string $by): void
    {
        Db::run("UPDATE plan_purchases SET ends_at = NOW(), note = CONCAT(COALESCE(note, ''), ?) WHERE student_id = ? AND ends_at > NOW()",
            [' · ended by ' . mb_substr($by, 0, 60), $studentId]);
        unset(self::$active[$studentId]);
        Access::forget();
    }

    // ---- which courses a plan is for (migration 034) -----------------------------------

    /** @var array<int,list<string>>|null plan id => course names, per request */
    private static ?array $courseMap = null;

    /**
     * The course names a plan is for; [] means every course (no rows, as
     * every plan made before 034 is).
     *
     * @return list<string>
     */
    public static function courses(int $planId): array
    {
        if (self::$courseMap === null) {
            self::$courseMap = [];
            try {
                foreach (Db::all('SELECT pc.plan_id, c.name FROM plan_courses pc JOIN courses c ON c.id = pc.course_id ORDER BY c.sort_order, c.name') as $r) {
                    self::$courseMap[(int)$r['plan_id']][] = (string)$r['name'];
                }
            } catch (PDOException $e) {
                // Before 034: every plan is for every course.
            }
        }
        return self::$courseMap[$planId] ?? [];
    }

    /**
     * Whether a plan applies to a test in this course. Decided here and
     * nowhere else. An empty course (not known, or not about a course,
     * such as the AI teacher) is always covered.
     */
    public static function covers(int $planId, string $course): bool
    {
        $list = self::courses($planId);
        return $course === '' || $list === [] || in_array($course, $list, true);
    }

    /** "For SSC CGL and SSC CHSL" or "Every course", for a plan's card. */
    public static function coverageLine(int $planId): string
    {
        $list = self::courses($planId);
        return $list === [] ? 'Every course' : 'For ' . SiteProfile::listWords(array_map([Course::class, 'label'], $list));
    }

    /**
     * How many users hold, today, a plan that is for this course: one for
     * every course or one with this course ticked. For the reports.
     */
    public static function holders(string $course): int
    {
        try {
            return (int)Db::value(
                "SELECT COUNT(DISTINCT pp.student_id)
                   FROM plan_purchases pp
                  WHERE pp.starts_at <= NOW() AND pp.ends_at > NOW()
                    AND (NOT EXISTS (SELECT 1 FROM plan_courses pc WHERE pc.plan_id = pp.plan_id)
                         OR EXISTS (SELECT 1 FROM plan_courses pc JOIN courses c ON c.id = pc.course_id
                                     WHERE pc.plan_id = pp.plan_id AND c.name = ?))",
                [$course]
            );
        } catch (PDOException $e) {
            return 0;
        }
    }

    /** Sets the courses a plan is for; none ticked means every course. */
    public static function setCourses(int $planId, array $courseIds): void
    {
        $known = array_map('intval', array_column(Course::all(), 'id'));
        $ids = array_values(array_unique(array_filter(array_map('intval', $courseIds), static fn($i) => in_array($i, $known, true))));
        Db::begin();
        try {
            Db::run('DELETE FROM plan_courses WHERE plan_id = ?', [$planId]);
            foreach ($ids as $cid) {
                Db::insert('plan_courses', ['plan_id' => $planId, 'course_id' => $cid]);
            }
            Db::commit();
        } catch (Throwable $e) {
            Db::rollback();
            throw $e;
        }
        self::$courseMap = null;
        Access::forget();
    }

    public static function forget(): void
    {
        self::$active = [];
        self::$courseMap = null;
    }
}
