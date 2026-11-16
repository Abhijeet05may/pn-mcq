<?php
/**
 * Posters for the students' carousel (migration 028): set by staff in
 * admin/posters.php, shown by includes/poster_carousel.php at the top of
 * the dashboard and the practice and mock pages.
 *
 * Pictures follow the upload rule: our own name, the type taken from the
 * file's content. A link is either a page of this site (kept as a path,
 * so it survives a move) or a full http(s) address; nothing else.
 */
declare(strict_types=1);

final class Posters
{
    /** Who a poster can be for, as stored in posters.audience. */
    public const AUDIENCES = [
        'student' => 'Institute students',
        'user'    => 'Users (own account)',
        'guest'   => 'Guests',
    ];
    /** Who it is for, in a list: "Everyone" or the short names. */
    public static function audienceLabel(string $set): string
    {
        $short = ['student' => 'Students', 'user' => 'Users', 'guest' => 'Guests'];
        $have = array_values(array_intersect(array_keys($short), explode(',', $set)));
        return count($have) === count($short) ? 'Everyone' : implode(', ', array_map(static fn($k) => $short[$k], $have));
    }

    /** At most this many in the carousel at once. */
    public const MAX_SHOWN = 8;
    private const DIR = 'posters';
    private const MIN_WIDE = 800;
    private const MIN_PHONE = 400;

    /** @return list<array<string,mixed>> every poster, in carousel order */
    public static function all(): array
    {
        return Db::all('SELECT * FROM posters ORDER BY sort_order, id');
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM posters WHERE id = ?', [$id]) ?: null;
    }

    /** The audience the person on this page belongs to. */
    public static function viewer(): string
    {
        if (Student::id() === null) {
            return 'guest';
        }
        return ($_SESSION['student']['type'] ?? Student::TYPE_STUDENT) === Student::TYPE_USER ? 'user' : 'student';
    }

    /** @return list<array<string,mixed>> the posters this viewer sees now */
    public static function forViewer(): array
    {
        if (!Features::on('posters')) {
            return [];
        }
        try {
            return Db::all(
                'SELECT id, title, image, image_mobile, link_url FROM posters
                  WHERE is_active = 1 AND FIND_IN_SET(?, audience)
                    AND (starts_at IS NULL OR starts_at <= NOW())
                    AND (ends_at IS NULL OR ends_at > NOW())
                  ORDER BY sort_order, id
                  LIMIT ' . self::MAX_SHOWN,
                [self::viewer()]
            );
        } catch (PDOException $e) {
            // Before migration 028 there is no table; the pages still open.
            return [];
        }
    }

    /** "Showing", "Starts 4 Dec", "Ended" or "Off", for the staff list. */
    public static function status(array $p): array
    {
        if (!(int)$p['is_active']) {
            return ['Off', ''];
        }
        if ($p['ends_at'] && strtotime((string)$p['ends_at']) <= time()) {
            return ['Ended', ''];
        }
        if ($p['starts_at'] && strtotime((string)$p['starts_at']) > time()) {
            return ['Starts ' . date('j M', strtotime((string)$p['starts_at'])), 'pill-warn'];
        }
        return ['Showing', 'pill-ok'];
    }

    /**
     * Where a tap goes: [address, opens another site] or null.
     *
     * @return array{0:string,1:bool}|null
     */
    public static function href(?string $link): ?array
    {
        $link = trim((string)$link);
        if ($link === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $link)) {
            return [$link, true];
        }
        return [url(ltrim($link, '/')), false];
    }

    /** A link as typed, checked: '' for none, else a site path or an http(s) address. */
    public static function cleanLink(string $link): string
    {
        $link = trim($link);
        if ($link === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $link)) {
            if (!filter_var($link, FILTER_VALIDATE_URL) || mb_strlen($link) > 500) {
                throw new RuntimeException('The link is not a valid web address.');
            }
            return $link;
        }
        // A page of this site: a plain path, never another scheme or host.
        $path = ltrim($link, '/');
        if (str_starts_with($link, '//') || !preg_match('#^[A-Za-z0-9_\-./?=&%\#]+$#', $path) || str_contains($path, '..') || str_contains($path, '//')) {
            throw new RuntimeException('Give the link as a page of this site (for example student/plans.php) or a full address starting with https://.');
        }
        return $path;
    }

    /**
     * Add ($id 0) or change a poster. Pictures are replaced only when a new
     * one is sent; the old files go once the row is saved.
     *
     * @return int the poster's id
     */
    public static function save(int $id, array $in, array $files, string $by): int
    {
        $old = $id > 0 ? self::find($id) : null;
        if ($id > 0 && !$old) {
            throw new RuntimeException('That poster no longer exists.');
        }

        $title = trim(preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if (mb_strlen($title) < 2 || mb_strlen($title) > 120) {
            throw new RuntimeException('Give the poster a title of 2 to 120 characters. It is read out to students who cannot see the picture.');
        }
        $audience = array_values(array_intersect(array_keys(self::AUDIENCES), (array)($in['audience'] ?? [])));
        if (!$audience) {
            throw new RuntimeException('Tick at least one group of students to show it to.');
        }
        $starts = self::day((string)($in['starts'] ?? ''), '00:00:00');
        $ends   = self::day((string)($in['ends'] ?? ''), '23:59:59');
        if ($starts && $ends && $ends < $starts) {
            throw new RuntimeException('The last day is before the first day.');
        }
        $link = self::cleanLink((string)($in['link_url'] ?? ''));

        $wide = self::store($files['image'] ?? null, self::MIN_WIDE);
        if (!$old && $wide === null) {
            throw new RuntimeException('Choose the wide picture.');
        }
        $phone = self::store($files['image_mobile'] ?? null, self::MIN_PHONE);
        $dropPhone = !empty($in['remove_mobile']) && $phone === null;

        $row = [
            'title'     => $title,
            'link_url'  => $link === '' ? null : $link,
            'audience'  => implode(',', $audience),
            'starts_at' => $starts,
            'ends_at'   => $ends,
            'is_active' => !empty($in['is_active']) ? 1 : 0,
        ];
        if ($wide !== null) {
            $row['image'] = $wide;
        }
        if ($phone !== null) {
            $row['image_mobile'] = $phone;
        } elseif ($dropPhone) {
            $row['image_mobile'] = null;
        }

        try {
            if ($old) {
                Db::update('posters', $row, 'id = ?', [$id]);
            } else {
                $row['sort_order'] = (int)Db::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM posters');
                $row['created_by'] = $by;
                $id = (int)Db::insert('posters', $row);
            }
        } catch (Throwable $e) {
            // The row did not change: the new pictures belong to nothing.
            self::removeFile($wide);
            self::removeFile($phone);
            throw $e;
        }
        if ($old) {
            if ($wide !== null) {
                self::removeFile($old['image']);
            }
            if ($phone !== null || $dropPhone) {
                self::removeFile($old['image_mobile']);
            }
        }
        return $id;
    }

    public static function delete(int $id): void
    {
        $p = self::find($id);
        if (!$p) {
            return;
        }
        Db::run('DELETE FROM posters WHERE id = ?', [$id]);
        self::removeFile($p['image']);
        self::removeFile($p['image_mobile']);
    }

    /** One place earlier ($dir -1) or later (+1) in the carousel. */
    public static function move(int $id, int $dir): void
    {
        $ids = array_map('intval', array_column(self::all(), 'id'));
        $at = array_search($id, $ids, true);
        $to = $at === false ? false : $at + ($dir < 0 ? -1 : 1);
        if ($at === false || $to < 0 || $to >= count($ids)) {
            return;
        }
        [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
        foreach ($ids as $i => $pid) {
            Db::run('UPDATE posters SET sort_order = ? WHERE id = ?', [$i + 1, $pid]);
        }
    }

    /** A date from the form as a DATETIME at the given time, or null. */
    private static function day(string $d, string $time): ?string
    {
        $d = trim($d);
        if ($d === '') {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4))) {
            throw new RuntimeException('A date is not a real date.');
        }
        return $d . ' ' . $time;
    }

    /** Store one uploaded picture; null when none was sent. */
    private static function store(?array $file, int $minWidth): ?string
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('A picture did not upload. Try again.');
        }
        if (filesize($file['tmp_name']) > MAX_IMAGE_BYTES) {
            throw new RuntimeException('A picture is larger than 3 MB. Save it as a JPG or WEBP to make it smaller.');
        }
        // The type from the file's content, never its name.
        $info = @getimagesize($file['tmp_name']);
        $ext = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_WEBP => 'webp',
            default        => null,
        };
        if ($info === false || $ext === null) {
            throw new RuntimeException('Only JPG, PNG and WEBP pictures are accepted.');
        }
        if ((int)$info[0] < $minWidth) {
            throw new RuntimeException('A picture is ' . (int)$info[0] . ' pixels wide; it needs at least ' . $minWidth . ' to look sharp.');
        }
        $dir = UPLOAD_DIR . '/' . self::DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot write to the uploads folder.');
        }
        $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        $ok = is_uploaded_file($file['tmp_name'])
            ? move_uploaded_file($file['tmp_name'], "$dir/$name")
            : (PHP_SAPI === 'cli' && copy($file['tmp_name'], "$dir/$name")); // tests only
        if (!$ok) {
            throw new RuntimeException('Saving the picture failed.');
        }
        return 'uploads/' . self::DIR . '/' . $name;
    }

    /** Delete one of our poster pictures, and nothing else. */
    private static function removeFile(?string $stored): void
    {
        if (!$stored || !str_starts_with($stored, 'uploads/' . self::DIR . '/') || str_contains($stored, '..')) {
            return;
        }
        $path = APP_ROOT . '/' . $stored;
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
