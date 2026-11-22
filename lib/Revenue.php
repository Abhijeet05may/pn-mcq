<?php

declare(strict_types=1);

/**
 * Money from plans, for the super admin's Revenue page (super/revenue.php).
 * Reads only. Income is payments with status "paid" (a refunded one is
 * counted apart), dated by when the money came in. Payments made in the
 * gateway's test mode are no money and are left out unless asked for.
 * Plans given by a redeem code or by staff are not income; they are
 * counted apart and never decide the best-selling plan.
 */
final class Revenue
{
    /** The WHERE for payments in a period, and its parameters. */
    private static function scope(string $from, string $to, bool $withTest, string $status = 'paid'): array
    {
        $where = ['pay.status = ?', 'pay.paid_at >= ?', 'pay.paid_at < DATE_ADD(?, INTERVAL 1 DAY)'];
        $params = [$status, $from, $to];
        // Teacher users' products are counted on their own page (super/tutor_products.php), not as plans.
        if (TutorShop::payReady()) {
            $where[] = 'pay.tutor_id IS NULL';
        }
        // Institute fees paid online (migration 074) are the fees' own money (admin/fees.php).
        $where[] = 'pay.plan_id IS NOT NULL';
        if (!$withTest) {
            $where[] = "pay.mode = 'live'";
        }
        return [implode(' AND ', $where), $params];
    }

    /** Teachers' products sold between two days (live payments), for the income book (lib/Ledger.php). */
    public static function tutorIncome(string $from, string $to): int
    {
        if (!TutorShop::payReady()) {
            return 0;
        }
        return (int)Db::value("SELECT COALESCE(SUM(amount_paise), 0) FROM payments WHERE tutor_id IS NOT NULL AND status = 'paid' AND mode = 'live'
                                 AND paid_at >= ? AND paid_at < DATE_ADD(?, INTERVAL 1 DAY)", [$from, $to]);
    }

    /** The day of the first payment or account, for "All time". */
    public static function firstDay(): string
    {
        $d = Db::value("SELECT LEAST(COALESCE((SELECT MIN(DATE(paid_at)) FROM payments WHERE paid_at IS NOT NULL), CURDATE()),
                                     COALESCE((SELECT MIN(DATE(created_at)) FROM students), CURDATE()))");
        return $d ? (string)$d : date('Y-m-d');
    }

    /**
     * The figures for the cards: paying users, income, sales, list price
     * (so the discount shows), refunds, new user accounts and free plans.
     */
    public static function summary(string $from, string $to, bool $withTest = false): array
    {
        [$w, $p] = self::scope($from, $to, $withTest);
        $paid = Db::one(
            "SELECT COUNT(*) AS sales, COUNT(DISTINCT pay.student_id) AS payers,
                    COALESCE(SUM(pay.amount_paise), 0) AS income, COALESCE(SUM(pay.list_paise), 0) AS list
               FROM payments pay WHERE $w",
            $p
        ) ?? [];
        [$wr, $pr] = self::scope($from, $to, $withTest, 'refunded');
        $refunds = Db::one("SELECT COUNT(*) AS n, COALESCE(SUM(pay.amount_paise), 0) AS total FROM payments pay WHERE $wr", $pr) ?? [];
        $newUsers = (int)Db::value(
            'SELECT COUNT(*) FROM students s WHERE ' . Student::typeSql(Student::TYPE_USER) . '
                AND s.deleted_at IS NULL AND s.created_at >= ? AND s.created_at < DATE_ADD(?, INTERVAL 1 DAY)',
            [$from, $to]
        );
        // Of the accounts made in the period, those that paid in it too.
        $newPayers = (int)Db::value(
            "SELECT COUNT(DISTINCT s.id) FROM students s JOIN payments pay ON pay.student_id = s.id
              WHERE $w AND " . Student::typeSql(Student::TYPE_USER) . '
                AND s.deleted_at IS NULL AND s.created_at >= ? AND s.created_at < DATE_ADD(?, INTERVAL 1 DAY)',
            array_merge($p, [$from, $to])
        );
        $free = [];
        foreach (Db::all(
            "SELECT source, COUNT(*) AS n FROM plan_purchases
              WHERE source IN ('redeem', 'staff') AND created_at >= ? AND created_at < DATE_ADD(?, INTERVAL 1 DAY)
              GROUP BY source",
            [$from, $to]
        ) as $r) {
            $free[(string)$r['source']] = (int)$r['n'];
        }
        return [
            'sales'       => (int)($paid['sales'] ?? 0),
            'payers'      => (int)($paid['payers'] ?? 0),
            'income'      => (int)($paid['income'] ?? 0),
            'list'        => (int)($paid['list'] ?? 0),
            'refunds'     => (int)($refunds['n'] ?? 0),
            'refunded'    => (int)($refunds['total'] ?? 0),
            'new_users'   => $newUsers,
            'new_payers'  => $newPayers,
            'free_redeem' => $free['redeem'] ?? 0,
            'free_staff'  => $free['staff'] ?? 0,
        ];
    }

    /** Each plan sold in the period, most sold first (ties: more income first). */
    public static function byPlan(string $from, string $to, bool $withTest = false): array
    {
        [$w, $p] = self::scope($from, $to, $withTest);
        return Db::all(
            "SELECT pl.id, pl.name, pl.is_active, COUNT(*) AS sales, COUNT(DISTINCT pay.student_id) AS payers,
                    COALESCE(SUM(pay.amount_paise), 0) AS income
               FROM payments pay JOIN plans pl ON pl.id = pay.plan_id
              WHERE $w
              GROUP BY pl.id, pl.name, pl.is_active
              ORDER BY sales DESC, income DESC, pl.name",
            $p
        );
    }

    /** Income and new user accounts per day ("Y-m-d" => [income, sales, users]). */
    public static function daily(string $from, string $to, bool $withTest = false): array
    {
        [$w, $p] = self::scope($from, $to, $withTest);
        $out = [];
        foreach (Db::all("SELECT DATE(pay.paid_at) AS d, SUM(pay.amount_paise) AS income, COUNT(*) AS sales FROM payments pay WHERE $w GROUP BY DATE(pay.paid_at)", $p) as $r) {
            $out[(string)$r['d']] = ['income' => (int)$r['income'], 'sales' => (int)$r['sales'], 'users' => 0];
        }
        foreach (Db::all(
            'SELECT DATE(s.created_at) AS d, COUNT(*) AS n FROM students s WHERE ' . Student::typeSql(Student::TYPE_USER) . '
                AND s.deleted_at IS NULL AND s.created_at >= ? AND s.created_at < DATE_ADD(?, INTERVAL 1 DAY) GROUP BY DATE(s.created_at)',
            [$from, $to]
        ) as $r) {
            $out[(string)$r['d']] ??= ['income' => 0, 'sales' => 0, 'users' => 0];
            $out[(string)$r['d']]['users'] = (int)$r['n'];
        }
        return $out;
    }

    /** The payments in the period, newest first, a page at a time. */
    public static function payments(string $from, string $to, bool $withTest, string $q, int $page, int $perPage = 25): array
    {
        [$w, $p] = self::scope($from, $to, $withTest);
        if ($q !== '') {
            $w .= ' AND (s.name LIKE ? OR s.email LIKE ? OR s.phone LIKE ? OR pl.name LIKE ? OR pay.order_ref LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($p, $like, $like, $like, $like, $like);
        }
        $from_ = "FROM payments pay JOIN plans pl ON pl.id = pay.plan_id LEFT JOIN students s ON s.id = pay.student_id
                  LEFT JOIN coupons c ON c.id = pay.coupon_id WHERE $w";
        $total = (int)Db::value("SELECT COUNT(*) $from_", $p);
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        $rows = Db::all(
            "SELECT pay.id, pay.order_ref, pay.student_id, pay.list_paise, pay.amount_paise, pay.gateway, pay.mode, pay.paid_at,
                    pl.name AS plan_name, s.name AS student_name, s.email, s.phone, s.deleted_at, c.code AS coupon_code
             $from_ ORDER BY pay.paid_at DESC, pay.id DESC LIMIT " . (int)$perPage . ' OFFSET ' . (int)(($page - 1) * $perPage),
            $p
        );
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }
}
