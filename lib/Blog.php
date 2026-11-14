<?php

declare(strict_types=1);

/**
 * The public blog (blog/, admin/blog.php). The only reader and writer of
 * blog_posts (migration 031).
 *
 * A post's body is a small Markdown of our own, turned into HTML only by
 * render(), which escapes everything first and then adds the few tags it
 * knows:
 *
 *     ## Heading            ### Smaller heading
 *     - item / * item       1. item
 *     > a quote             **bold**  *italic*  `code`
 *     [words](https://…)    ![what it shows](uploads/blog/…)
 *     $E = mc^2$ and $$…$$ are left for KaTeX in the browser.
 *
 * Nothing a writer types can become a tag of its own, an attribute or a
 * script: links must be http(s) or a path on this site, and pictures must
 * be ours (uploads/blog/). A draft is never shown outside admin/ except to
 * staff previewing it.
 */
final class Blog
{
    public const DIR = 'blog';
    public const TITLE_MAX = 160;
    public const SUMMARY_MAX = 300;
    public const PER_PAGE = 9;
    /** Words a minute, for "5 min read". */
    private const WPM = 200;
    /** Addresses under blog/ that are pages, not posts. */
    private const RESERVED = ['index', 'post', 'feed', 'category', 'page', 'search'];

    // ---- reading -------------------------------------------------------------------------

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM blog_posts WHERE id = ?', [$id]) ?: null;
    }

    /** A post by its address; drafts only when asked (staff preview). */
    public static function bySlug(string $slug, bool $withDrafts = false): ?array
    {
        $row = Db::one('SELECT * FROM blog_posts WHERE slug = ?' . ($withDrafts ? '' : " AND status = 'published' AND published_at <= NOW()"), [$slug]);
        return $row ?: null;
    }

    /**
     * One page of published posts, newest first.
     *
     * @return array{rows: array<int, array>, total: int}
     */
    public static function list(int $page = 1, string $category = '', string $search = '', int $perPage = self::PER_PAGE): array
    {
        [$where, $params] = self::where($category, $search);
        $total = (int)Db::value("SELECT COUNT(*) FROM blog_posts WHERE $where", $params);
        $offset = max(0, ($page - 1) * $perPage);
        $rows = Db::all("SELECT * FROM blog_posts WHERE $where ORDER BY published_at DESC, id DESC LIMIT " . (int)$perPage . ' OFFSET ' . (int)$offset, $params);
        return ['rows' => $rows, 'total' => $total];
    }

    private static function where(string $category, string $search): array
    {
        $where = "status = 'published' AND published_at <= NOW()";
        $params = [];
        if ($category !== '') {
            $where .= ' AND category = ?';
            $params[] = $category;
        }
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where .= ' AND (title LIKE ? OR summary LIKE ? OR body LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        return [$where, $params];
    }

    /** @return array<int, array> */
    public static function latest(int $n = 3): array
    {
        try {
            return Db::all("SELECT * FROM blog_posts WHERE status = 'published' AND published_at <= NOW() ORDER BY published_at DESC, id DESC LIMIT " . max(1, $n));
        } catch (PDOException $e) {
            // Before migration 031 the homepage still draws, without posts.
            error_log('blog latest: ' . $e->getMessage());
            return [];
        }
    }

    /** @return array<string,int> category => published posts */
    public static function categories(): array
    {
        $out = [];
        foreach (Db::all("SELECT category, COUNT(*) AS n FROM blog_posts WHERE status = 'published' AND published_at <= NOW() AND category <> '' GROUP BY category ORDER BY category") as $r) {
            $out[(string)$r['category']] = (int)$r['n'];
        }
        return $out;
    }

    /** Other posts to read next: the same category first, then the newest. */
    public static function related(array $post, int $n = 3): array
    {
        $rows = Db::all(
            "SELECT * FROM blog_posts WHERE status = 'published' AND published_at <= NOW() AND id <> ?
              ORDER BY (category = ? AND category <> '') DESC, published_at DESC LIMIT " . max(1, $n),
            [(int)$post['id'], (string)$post['category']]
        );
        return $rows;
    }

    /** @return array<int, array{0:string,1:string}> path, date */
    public static function sitemap(): array
    {
        $out = [];
        foreach (Db::all("SELECT slug, published_at, updated_at FROM blog_posts WHERE status = 'published' AND published_at <= NOW() ORDER BY published_at DESC") as $r) {
            $out[] = [self::path($r), substr((string)($r['updated_at'] ?: $r['published_at']), 0, 10)];
        }
        return $out;
    }

    /** All posts for the staff list, drafts included. */
    public static function all(): array
    {
        return Db::all('SELECT * FROM blog_posts ORDER BY (status = \'draft\') DESC, COALESCE(published_at, created_at) DESC');
    }

    public static function path(array $post): string
    {
        return 'blog/' . $post['slug'];
    }

    public static function href(array $post): string
    {
        return url(self::path($post));
    }

    public static function minutes(string $body): int
    {
        $words = str_word_count(strip_tags((string)preg_replace('/[#*>`\[\]()!$-]/', ' ', $body)));
        return max(1, (int)ceil($words / self::WPM));
    }

    /** The post's sections, for its table of contents: [id, heading]. */
    public static function toc(string $body): array
    {
        $out = [];
        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            if (preg_match('/^##\s+(.+)$/', $line, $m) && !str_starts_with($line, '###')) {
                $text = trim($m[1]);
                $out[] = [self::anchor($text), self::plain($text)];
            }
        }
        return $out;
    }

    // ---- writing --------------------------------------------------------------------------

    /**
     * Save a post from the editor.
     *
     * @param array $in    title, slug, summary, body, category, author_name, status, published_at
     * @param array $files $_FILES, for 'cover'
     * @return int the post's id
     * @throws RuntimeException with every problem, one per line
     */
    public static function save(array $in, array $files, string $by, ?int $id = null): int
    {
        $old = $id ? self::find($id) : null;
        if ($id && !$old) {
            throw new RuntimeException('That post is no longer here.');
        }
        $errors = [];
        $title = trim((string)preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')));
        if (mb_strlen($title) < 5 || mb_strlen($title) > self::TITLE_MAX) {
            $errors[] = 'The title should be between 5 and ' . self::TITLE_MAX . ' characters.';
        }
        $summary = trim((string)preg_replace('/\s+/u', ' ', (string)($in['summary'] ?? '')));
        if (mb_strlen($summary) > self::SUMMARY_MAX) {
            $errors[] = 'Keep the summary under ' . self::SUMMARY_MAX . ' characters; it is what search results show.';
        }
        $body = trim(str_replace("\r\n", "\n", (string)($in['body'] ?? '')));
        if (mb_strlen($body) < 50) {
            $errors[] = 'Write the article itself (at least a few sentences).';
        }
        $status = ($in['status'] ?? '') === 'published' ? 'published' : 'draft';
        if ($status === 'published' && $summary === '') {
            $errors[] = 'A published post needs a summary: one or two sentences for search results and the list.';
        }
        $slug = self::slugify((string)(($in['slug'] ?? '') !== '' ? $in['slug'] : $title));
        if ($slug === '' || in_array($slug, self::RESERVED, true)) {
            $errors[] = 'Choose a different web address for the post.';
        } elseif (Db::value('SELECT 1 FROM blog_posts WHERE slug = ? AND id <> ?', [$slug, (int)$id])) {
            $errors[] = 'Another post already uses the address blog/' . $slug . '. Change the address.';
        }
        $publishedAt = $old['published_at'] ?? null;
        $when = trim((string)($in['published_at'] ?? ''));
        if ($when !== '') {
            $ts = strtotime($when);
            if ($ts === false) {
                $errors[] = 'The publish date is not a date.';
            } else {
                $publishedAt = date('Y-m-d H:i:s', $ts);
            }
        }
        if ($status === 'published' && $publishedAt === null) {
            $publishedAt = date('Y-m-d H:i:s');
        }
        if ($errors) {
            throw new RuntimeException(implode("\n", $errors));
        }

        $cover = $old['cover_image'] ?? null;
        if (!empty($in['remove_cover'])) {
            self::removeFile($cover);
            $cover = null;
        }
        if (!empty($files['cover']['name']) && ($files['cover']['error'] ?? 1) === UPLOAD_ERR_OK) {
            $new = self::storeImage($files['cover'], 600);
            self::removeFile($cover);
            $cover = $new;
        }

        $row = [
            'slug'         => $slug,
            'title'        => $title,
            'summary'      => $summary,
            'body'         => $body,
            'category'     => mb_substr(trim((string)($in['category'] ?? '')), 0, 60),
            'cover_image'  => $cover,
            'author_name'  => mb_substr(trim((string)($in['author_name'] ?? '')), 0, 120),
            'status'       => $status,
            'published_at' => $publishedAt,
        ];
        if ($old) {
            Db::update('blog_posts', $row, 'id = ?', [$id]);
            return (int)$id;
        }
        return (int)Db::insert('blog_posts', $row + ['created_by' => $by]);
    }

    /** Delete a post, its cover and the pictures in its body that are ours. */
    public static function delete(int $id): void
    {
        $p = self::find($id);
        if (!$p) {
            return;
        }
        Db::run('DELETE FROM blog_posts WHERE id = ?', [$id]);
        self::removeFile($p['cover_image']);
        if (preg_match_all('#!\[[^\]]*\]\((uploads/' . self::DIR . '/[A-Za-z0-9_.-]+)\)#', (string)$p['body'], $m)) {
            foreach ($m[1] as $path) {
                // Another post may show the same picture.
                if (!Db::value('SELECT 1 FROM blog_posts WHERE body LIKE ? OR cover_image = ?', ['%' . $path . '%', $path])) {
                    self::removeFile($path);
                }
            }
        }
    }

    /**
     * A picture uploaded from the editor, for the body. Our own file name,
     * the type read from the file itself (rule 8).
     *
     * @return string the stored path, uploads/blog/…
     */
    public static function uploadImage(array $file): string
    {
        return self::storeImage($file, 200);
    }

    public static function slugify(string $s): string
    {
        $s = strtolower(trim($s));
        $s = (string)preg_replace('/[^a-z0-9]+/', '-', $s);
        return substr(trim($s, '-'), 0, 100);
    }

    private static function storeImage(array $file, int $minWidth): string
    {
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_file((string)$file['tmp_name'])) {
            throw new RuntimeException('The picture did not arrive. Try again.');
        }
        if (filesize($file['tmp_name']) > MAX_IMAGE_BYTES) {
            throw new RuntimeException('That picture is larger than 3 MB.');
        }
        $info = @getimagesize($file['tmp_name']);
        $ext = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_WEBP => 'webp',
            IMAGETYPE_GIF  => 'gif',
            default        => null,
        };
        if ($info === false || $ext === null) {
            throw new RuntimeException('Only JPG, PNG, WEBP and GIF pictures are accepted.');
        }
        if ((int)$info[0] < $minWidth) {
            throw new RuntimeException('That picture is ' . (int)$info[0] . ' pixels wide; it needs at least ' . $minWidth . '.');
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

    private static function removeFile(?string $stored): void
    {
        if (!$stored || !preg_match('#^uploads/' . self::DIR . '/[A-Za-z0-9_.-]+$#', $stored)) {
            return;
        }
        $file = UPLOAD_DIR . '/' . self::DIR . '/' . basename($stored);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    // ---- rendering ------------------------------------------------------------------------

    /** The body as safe HTML. */
    public static function render(string $body): string
    {
        $lines = preg_split('/\R/', str_replace("\r\n", "\n", $body)) ?: [];
        $html = '';
        $para = [];
        $list = null;      // 'ul' | 'ol'
        $quote = [];
        $math = null;      // lines of a $$ … $$ block
        $flushPara = static function () use (&$para, &$html): void {
            if ($para) {
                $html .= '<p>' . self::inline(implode(' ', $para)) . '</p>';
                $para = [];
            }
        };
        $flushList = static function () use (&$list, &$html): void {
            if ($list !== null) {
                $html .= '</' . $list . '>';
                $list = null;
            }
        };
        $flushQuote = static function () use (&$quote, &$html): void {
            if ($quote) {
                $html .= '<blockquote><p>' . self::inline(implode(' ', $quote)) . '</p></blockquote>';
                $quote = [];
            }
        };
        $flushAll = static function () use ($flushPara, $flushList, $flushQuote): void {
            $flushPara();
            $flushList();
            $flushQuote();
        };

        foreach ($lines as $raw) {
            $line = rtrim($raw);
            if ($math !== null) {
                $math[] = $line;
                if (str_ends_with(trim($line), '$$')) {
                    $html .= '<p class="h-math">' . e(implode("\n", $math)) . '</p>';
                    $math = null;
                }
                continue;
            }
            $t = trim($line);
            if ($t === '') {
                $flushAll();
                continue;
            }
            if (str_starts_with($t, '$$')) {
                $flushAll();
                if (strlen($t) > 2 && str_ends_with($t, '$$') && strlen($t) >= 4) {
                    $html .= '<p class="h-math">' . e($t) . '</p>';
                } else {
                    $math = [$t];
                }
                continue;
            }
            if (preg_match('/^(#{2,3})\s+(.+)$/', $t, $m)) {
                $flushAll();
                $tag = strlen($m[1]) === 2 ? 'h2' : 'h3';
                $html .= '<' . $tag . ' id="' . e(self::anchor($m[2])) . '">' . self::inline($m[2]) . '</' . $tag . '>';
                continue;
            }
            if (preg_match('/^!\[([^\]]*)\]\(([^)\s]+)\)$/', $t, $m)) {
                $flushAll();
                $src = self::imageSrc($m[2]);
                if ($src !== null) {
                    $html .= '<figure><img src="' . e($src) . '" alt="' . e($m[1]) . '" loading="lazy">'
                        . ($m[1] !== '' ? '<figcaption>' . e($m[1]) . '</figcaption>' : '') . '</figure>';
                }
                continue;
            }
            if (preg_match('/^>\s?(.*)$/', $t, $m)) {
                $flushPara();
                $flushList();
                $quote[] = $m[1];
                continue;
            }
            if (preg_match('/^(?:[-*])\s+(.+)$/', $t, $m) || preg_match('/^\d+[.)]\s+(.+)$/', $t, $m2)) {
                $kind = isset($m[1]) && $m ? 'ul' : 'ol';
                $text = $kind === 'ul' ? $m[1] : $m2[1];
                $flushPara();
                $flushQuote();
                if ($list !== $kind) {
                    $flushList();
                    $html .= '<' . $kind . '>';
                    $list = $kind;
                }
                $html .= '<li>' . self::inline($text) . '</li>';
                continue;
            }
            $flushList();
            $flushQuote();
            $para[] = $t;
        }
        if ($math !== null) {
            $html .= '<p class="h-math">' . e(implode("\n", $math)) . '</p>';
        }
        $flushAll();
        return $html;
    }

    /** One line of text: escaped, then bold, italic, code and links. */
    private static function inline(string $s): string
    {
        $codes = [];
        // Code first, so nothing inside it is read as anything else.
        $s = (string)preg_replace_callback('/`([^`]+)`/', static function ($m) use (&$codes): string {
            $codes[] = '<code>' . e($m[1]) . '</code>';
            return "\x01" . (count($codes) - 1) . "\x01";
        }, $s);
        $links = [];
        $s = (string)preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function ($m) use (&$links): string {
            $href = self::linkHref($m[2]);
            if ($href === null) {
                return $m[1];
            }
            $external = preg_match('#^https?://#i', $href) === 1;
            $links[] = '<a href="' . e($href) . '"' . ($external ? ' rel="noopener" target="_blank"' : '') . '>' . e($m[1]) . '</a>';
            return "\x02" . (count($links) - 1) . "\x02";
        }, $s);
        $s = e($s);
        $s = (string)preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $s);
        $s = (string)preg_replace('/(?<![*\w])\*(?!\s)(.+?)(?<!\s)\*(?![*\w])/', '<em>$1</em>', $s);
        $s = (string)preg_replace_callback("/\x02(\d+)\x02/", static fn($m) => $links[(int)$m[1]] ?? '', $s);
        return (string)preg_replace_callback("/\x01(\d+)\x01/", static fn($m) => $codes[(int)$m[1]] ?? '', $s);
    }

    /** A link may go to an http(s) address or a page of this site; nothing else. */
    private static function linkHref(string $href): ?string
    {
        if (preg_match('#^https?://[^\s"<>]+$#i', $href)) {
            return $href;
        }
        if (preg_match('#^/?[A-Za-z0-9][A-Za-z0-9_./-]*(\?[A-Za-z0-9_=&.-]*)?(\#[A-Za-z0-9_-]*)?$#', $href) && !str_contains($href, '..')) {
            return url(ltrim($href, '/'));
        }
        if (preg_match('/^#[A-Za-z0-9_-]+$/', $href)) {
            return $href;
        }
        return null;
    }

    /** Pictures in a post must be ours. */
    private static function imageSrc(string $src): ?string
    {
        return preg_match('#^uploads/' . self::DIR . '/[A-Za-z0-9_.-]+$#', $src) ? image_url($src) : null;
    }

    private static function anchor(string $text): string
    {
        $a = self::slugify(self::plain($text));
        return $a !== '' ? $a : 'section';
    }

    /** Text without the Markdown marks, for anchors and the contents list. */
    public static function plain(string $s): string
    {
        $s = (string)preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $s);
        return trim(str_replace(['**', '*', '`'], '', $s));
    }
}
