<?php

/**
 * Study notes (migration 037): the only reader and writer of
 * note_sections, note_categories, note_chapters, notes and note_views.
 *
 * Staff file notes in a tree of their own, section > category > chapter,
 * and upload one file per note. Files live in uploads/notes/, which the
 * web server refuses to serve, so every read comes through send() after
 * a check: staff on their pages, a student through canRead().
 *
 * Whether students see notes at all is the super admin's switch
 * (setting notes_enabled, off until switched on); who among them is the
 * Feature access value "notes" (institute students and paid plans).
 */

declare(strict_types=1);

final class Notes
{
    public const DIR = 'notes';
    public const THUMB_DIR = 'notes_thumbs';
    /** Our own ceiling; the server's upload limit may be lower (maxBytes()). */
    public const MAX_BYTES = 25 * 1024 * 1024;

    /** What a note may be, by the extension we give it from its content. */
    public const TYPES = [
        'pdf'  => ['PDF', 'application/pdf'],
        'jpg'  => ['Picture', 'image/jpeg'],
        'png'  => ['Picture', 'image/png'],
        'webp' => ['Picture', 'image/webp'],
        'docx' => ['Word', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'pptx' => ['PowerPoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'xlsx' => ['Excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
    ];

    /** What a study file is (migration 047). */
    public const KINDS = [
        'note' => 'Notes', 'dpp' => 'DPP', 'worksheet' => 'Worksheet', 'syllabus' => 'Syllabus',
        'answer_key' => 'Answer key', 'reference' => 'Reference',
    ];

    private static ?bool $materials = null;

    /** Migration 047 has run here (kinds, batches, release time, review). */
    public static function materialsReady(): bool
    {
        if (self::$materials === null) {
            try {
                self::$materials = (bool)Db::value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notes' AND COLUMN_NAME = 'status'");
            } catch (PDOException $e) {
                self::$materials = false;
            }
        }
        return self::$materials;
    }

    /** The batches of the student on this request; [0] for a guest, so a batch's file never matches. */
    private static function myBatches(): array
    {
        $sid = class_exists('Student') ? Student::id() : null;
        return ($sid ? Batch::idsOf((int)$sid) : []) ?: [0];
    }

    /**
     * SQL true for a file a student may see: it and its folders are on, and
     * (since 047) it is approved, its time has come, and it is for everyone or
     * for one of the student's batches.
     */
    private static function openSql(): string
    {
        $sql = 'n.is_active = 1 AND h.is_active = 1 AND c.is_active = 1 AND s.is_active = 1';
        if (self::materialsReady()) {
            $sql .= " AND n.status = 'published' AND (n.opens_at IS NULL OR n.opens_at <= NOW())"
                . ' AND (n.batch_id IS NULL OR n.batch_id IN (' . implode(',', array_map('intval', self::myBatches())) . '))';
        }
        return $sql;
    }

    // ---- the switch -----------------------------------------------------------------------

    public static function enabled(): bool
    {
        return get_setting('notes_enabled') === '1';
    }

    public static function setEnabled(bool $on): void
    {
        set_setting('notes_enabled', $on ? '1' : '0');
    }

    /** Whether the person on this request (or $who) may open notes. */
    public static function canRead(?array $who = null): bool
    {
        return self::enabled() && Access::allows('notes', $who);
    }

    // ---- the tree -------------------------------------------------------------------------

    /** Sections, each with its number of categories and notes. */
    public static function sections(bool $activeOnly = false): array
    {
        return Db::all(
            'SELECT s.*,
                    (SELECT COUNT(*) FROM note_categories c WHERE c.section_id = s.id) AS category_count,
                    (SELECT COUNT(*) FROM notes n JOIN note_chapters h ON h.id = n.note_chapter_id
                       JOIN note_categories c ON c.id = h.category_id WHERE c.section_id = s.id) AS note_count
               FROM note_sections s' . ($activeOnly ? ' WHERE s.is_active = 1' : '') . '
              ORDER BY s.sort_order, s.name'
        );
    }

    public static function categories(bool $activeOnly = false): array
    {
        return Db::all(
            'SELECT c.*, s.name AS section_name,
                    (SELECT COUNT(*) FROM note_chapters h WHERE h.category_id = c.id) AS chapter_count,
                    (SELECT COUNT(*) FROM notes n JOIN note_chapters h ON h.id = n.note_chapter_id WHERE h.category_id = c.id) AS note_count
               FROM note_categories c JOIN note_sections s ON s.id = c.section_id' .
            ($activeOnly ? ' WHERE c.is_active = 1 AND s.is_active = 1' : '') . '
              ORDER BY s.sort_order, s.name, c.sort_order, c.name'
        );
    }

    public static function chapters(bool $activeOnly = false): array
    {
        return Db::all(
            'SELECT h.*, c.name AS category_name, c.section_id, s.name AS section_name, s.colour,
                    b.name AS bank_name,
                    (SELECT COUNT(*) FROM notes n WHERE n.note_chapter_id = h.id) AS note_count
               FROM note_chapters h
               JOIN note_categories c ON c.id = h.category_id
               JOIN note_sections s ON s.id = c.section_id
               LEFT JOIN chapters b ON b.id = h.chapter_id' .
            ($activeOnly ? ' WHERE h.is_active = 1 AND c.is_active = 1 AND s.is_active = 1' : '') . '
              ORDER BY s.sort_order, s.name, c.sort_order, c.name, h.sort_order, h.name'
        );
    }

    /** Sections > categories > chapters, nested, for the folders page and the pickers. */
    public static function tree(bool $activeOnly = false): array
    {
        $out = [];
        foreach (self::sections($activeOnly) as $s) {
            $out[(int)$s['id']] = $s + ['categories' => []];
        }
        foreach (self::categories($activeOnly) as $c) {
            if (isset($out[(int)$c['section_id']])) {
                $out[(int)$c['section_id']]['categories'][(int)$c['id']] = $c + ['chapters' => []];
            }
        }
        foreach (self::chapters($activeOnly) as $h) {
            $s = (int)$h['section_id'];
            $c = (int)$h['category_id'];
            if (isset($out[$s]['categories'][$c])) {
                $out[$s]['categories'][$c]['chapters'][(int)$h['id']] = $h;
            }
        }
        return $out;
    }

    public static function saveSection(int $id, array $in): int
    {
        $data = [
            'name'       => self::name($in['name'] ?? '', 80, 'A section needs a name.'),
            'colour'     => isset(Course::COLOURS[(string)($in['colour'] ?? '')]) ? (string)$in['colour'] : 'blue',
            'sort_order' => (int)($in['sort_order'] ?? 0),
            'is_active'  => !empty($in['is_active']) ? 1 : 0,
        ];
        return self::write('note_sections', $id, $data, 'There is already a section with that name.');
    }

    public static function saveCategory(int $id, array $in): int
    {
        $section = (int)($in['section_id'] ?? 0);
        if (!Db::value('SELECT 1 FROM note_sections WHERE id = ?', [$section])) {
            throw new RuntimeException('Choose the section this category is in.');
        }
        $data = [
            'section_id' => $section,
            'name'       => self::name($in['name'] ?? '', 80, 'A category needs a name.'),
            'sort_order' => (int)($in['sort_order'] ?? 0),
            'is_active'  => !empty($in['is_active']) ? 1 : 0,
        ];
        return self::write('note_categories', $id, $data, 'That section already has a category with that name.');
    }

    public static function saveChapter(int $id, array $in): int
    {
        $category = (int)($in['category_id'] ?? 0);
        if (!Db::value('SELECT 1 FROM note_categories WHERE id = ?', [$category])) {
            throw new RuntimeException('Choose the category this chapter is in.');
        }
        $bank = (int)($in['chapter_id'] ?? 0);
        if ($bank > 0 && !Db::value('SELECT 1 FROM chapters WHERE id = ?', [$bank])) {
            $bank = 0;
        }
        $data = [
            'category_id' => $category,
            'name'        => self::name($in['name'] ?? '', 120, 'A chapter needs a name.'),
            'chapter_id'  => $bank ?: null,
            'sort_order'  => (int)($in['sort_order'] ?? 0),
            'is_active'   => !empty($in['is_active']) ? 1 : 0,
        ];
        return self::write('note_chapters', $id, $data, 'That category already has a chapter with that name.');
    }

    /** A folder holding anything is switched off, never deleted. */
    public static function deleteFolder(string $kind, int $id): void
    {
        [$table, $child, $col, $what] = match ($kind) {
            'section'  => ['note_sections', 'note_categories', 'section_id', 'categories'],
            'category' => ['note_categories', 'note_chapters', 'category_id', 'chapters'],
            'chapter'  => ['note_chapters', 'notes', 'note_chapter_id', 'notes'],
            default    => throw new RuntimeException('Unknown folder.'),
        };
        $n = (int)Db::value("SELECT COUNT(*) FROM $child WHERE $col = ?", [$id]);
        if ($n > 0) {
            throw new RuntimeException("It still holds $n $what. Move or delete them first, or switch it off.");
        }
        Db::run("DELETE FROM $table WHERE id = ?", [$id]);
    }

    /**
     * Fill the tree from the question bank: a section per subject, a
     * category per course, a chapter per bank chapter (joined to it).
     * Adds only what is missing, so it is safe to press again.
     *
     * @return array{sections:int,categories:int,chapters:int}
     */
    public static function importFromBank(): array
    {
        $made = ['sections' => 0, 'categories' => 0, 'chapters' => 0];
        $colours = array_keys(Course::COLOURS);
        $courseOrder = array_flip(Course::names());
        $rows = Db::all(
            'SELECT c.id, c.name, c.category, c.sort_order, s.name AS subject, s.sort_order AS subject_order
               FROM chapters c JOIN subjects s ON s.id = c.subject_id
              WHERE c.is_visible = 1 AND s.is_active = 1
              ORDER BY s.sort_order, s.name, c.category, c.sort_order, c.name'
        );
        Db::pdo()->beginTransaction();
        try {
            foreach ($rows as $r) {
                $sec = (int)Db::value('SELECT id FROM note_sections WHERE name = ?', [$r['subject']]);
                if (!$sec) {
                    $n = (int)Db::value('SELECT COUNT(*) FROM note_sections');
                    $sec = Db::insert('note_sections', ['name' => $r['subject'], 'colour' => $colours[$n % count($colours)], 'sort_order' => (int)$r['subject_order']]);
                    $made['sections']++;
                }
                $cat = (int)Db::value('SELECT id FROM note_categories WHERE section_id = ? AND name = ?', [$sec, $r['category']]);
                if (!$cat) {
                    $cat = Db::insert('note_categories', ['section_id' => $sec, 'name' => mb_substr((string)$r['category'], 0, 80), 'sort_order' => ($courseOrder[$r['category']] ?? 90) + 1]);
                    $made['categories']++;
                }
                $has = Db::value('SELECT 1 FROM note_chapters WHERE category_id = ? AND (chapter_id = ? OR name = ?)', [$cat, (int)$r['id'], $r['name']]);
                if (!$has) {
                    Db::insert('note_chapters', ['category_id' => $cat, 'name' => mb_substr((string)$r['name'], 0, 120), 'chapter_id' => (int)$r['id'], 'sort_order' => (int)$r['sort_order']]);
                    $made['chapters']++;
                }
            }
            Db::pdo()->commit();
        } catch (Throwable $e) {
            Db::pdo()->rollBack();
            throw $e;
        }
        return $made;
    }

    // ---- notes ----------------------------------------------------------------------------

    public static function find(int $id): ?array
    {
        return Db::one(
            'SELECT n.*, h.name AS chapter_name, h.chapter_id AS bank_chapter_id, h.is_active AS chapter_active,
                    c.id AS category_id, c.name AS category_name, c.is_active AS category_active,
                    s.id AS section_id, s.name AS section_name, s.colour, s.is_active AS section_active
               FROM notes n
               JOIN note_chapters h ON h.id = n.note_chapter_id
               JOIN note_categories c ON c.id = h.category_id
               JOIN note_sections s ON s.id = c.section_id
              WHERE n.id = ?',
            [$id]
        ) ?: null;
    }

    /** Whether a student may see this note: it and every folder above it are on. */
    public static function isOpen(array $note): bool
    {
        $on = (int)$note['is_active'] === 1 && (int)$note['chapter_active'] === 1
            && (int)$note['category_active'] === 1 && (int)$note['section_active'] === 1;
        if ($on && self::materialsReady()) {
            $on = ($note['status'] ?? 'published') === 'published'
                && (empty($note['opens_at']) || strtotime((string)$note['opens_at']) <= time())
                && (empty($note['batch_id']) || in_array((int)$note['batch_id'], self::myBatches(), true));
        }
        return $on;
    }

    /**
     * One page of the staff list.
     *
     * @param array{q?:string,section?:int,category?:int,chapter?:int,status?:string} $f
     * @return array{rows:array,total:int}
     */
    public static function search(array $f, int $page, int $perPage): array
    {
        $where = ['1 = 1'];
        $args = [];
        if (($f['q'] ?? '') !== '') {
            $where[] = '(n.title LIKE ? OR n.description LIKE ? OR n.file_name LIKE ?)';
            $like = '%' . $f['q'] . '%';
            array_push($args, $like, $like, $like);
        }
        foreach (['section' => 's.id', 'category' => 'c.id', 'chapter' => 'h.id'] as $k => $col) {
            if (!empty($f[$k])) {
                $where[] = "$col = ?";
                $args[] = (int)$f[$k];
            }
        }
        if (($f['status'] ?? '') === 'on') {
            $where[] = 'n.is_active = 1';
        } elseif (($f['status'] ?? '') === 'off') {
            $where[] = 'n.is_active = 0';
        } elseif (in_array($f['status'] ?? '', ['pending', 'rejected'], true) && self::materialsReady()) {
            $where[] = 'n.status = ?';
            $args[] = (string)$f['status'];
        }
        $from = ' FROM notes n
                  JOIN note_chapters h ON h.id = n.note_chapter_id
                  JOIN note_categories c ON c.id = h.category_id
                  JOIN note_sections s ON s.id = c.section_id
                 WHERE ' . implode(' AND ', $where);
        $total = (int)Db::value('SELECT COUNT(*)' . $from, $args);
        $rows = Db::all(
            'SELECT n.*, h.name AS chapter_name, c.name AS category_name, s.name AS section_name, s.colour' . $from .
            ' ORDER BY n.updated_at IS NULL, COALESCE(n.updated_at, n.created_at) DESC, n.id DESC
              LIMIT ' . max(1, $perPage) . ' OFFSET ' . max(0, ($page - 1) * $perPage),
            $args
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /** @return array{notes:int,bytes:float,views:int,on:int} */
    public static function totals(): array
    {
        $r = Db::one('SELECT COUNT(*) n, COALESCE(SUM(file_bytes), 0) b, COALESCE(SUM(views), 0) v, COALESCE(SUM(is_active), 0) o FROM notes') ?: [];
        return ['notes' => (int)($r['n'] ?? 0), 'bytes' => (float)($r['b'] ?? 0), 'views' => (int)($r['v'] ?? 0), 'on' => (int)($r['o'] ?? 0)];
    }

    /**
     * Save a note. A new note needs its file; an edit may replace it. A
     * replaced or removed file or picture is deleted at once: notes keep
     * no history.
     *
     * @param array $files $_FILES: "file" (the note) and "thumb" (its picture)
     */
    public static function save(int $id, array $in, array $files, string $by): int
    {
        $old = $id > 0 ? Db::one('SELECT * FROM notes WHERE id = ?', [$id]) : null;
        if ($id > 0 && !$old) {
            throw new RuntimeException('That note no longer exists.');
        }
        $chapter = (int)($in['note_chapter_id'] ?? 0);
        if (!Db::value('SELECT 1 FROM note_chapters WHERE id = ?', [$chapter])) {
            throw new RuntimeException('Choose the chapter this note belongs to.');
        }
        $data = [
            'note_chapter_id' => $chapter,
            'title'           => self::name($in['title'] ?? '', 160, 'A note needs a title.'),
            'description'     => mb_substr(trim((string)($in['description'] ?? '')), 0, 500),
            'allow_download'  => !empty($in['allow_download']) ? 1 : 0,
            'is_active'       => !empty($in['is_active']) ? 1 : 0,
            'sort_order'      => (int)($in['sort_order'] ?? 0),
            'updated_by'      => mb_substr($by, 0, 120),
        ];
        if (self::materialsReady()) {
            $data += self::materialFields($in, $old);
        }

        $file = $files['file'] ?? null;
        $newFile = null;
        if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $newFile = self::storeFile($file);
        } elseif (!$old) {
            throw new RuntimeException('Choose the file to upload.');
        }
        $newThumb = null;
        $thumbSource = 'upload';
        try {
            $newThumb = self::storeThumb($files['thumb'] ?? null);
            // No picture chosen: the cover the browser drew from a PDF's first
            // page, kept only when the note's file is a PDF.
            $isPdf = ($newFile['file_ext'] ?? ($old['file_ext'] ?? '')) === 'pdf';
            if (!$newThumb && $isPdf && ($newFile || empty($old['thumb_path']) || ($old['thumb_source'] ?? '') === 'pdf')) {
                $newThumb = self::storeThumb($files['pdf_thumb'] ?? null);
                $thumbSource = 'pdf';
            }
        } catch (RuntimeException $e) {
            self::remove($newFile['file_path'] ?? null);
            throw $e;
        }
        if ($newFile) {
            $data += $newFile;
        }
        if ($newThumb) {
            $data['thumb_path'] = $newThumb;
            $data['thumb_source'] = $thumbSource;
        } elseif (!empty($in['remove_thumb']) && $old) {
            $data['thumb_path'] = null;
            $data['thumb_source'] = null;
        }

        try {
            if ($old) {
                Db::update('notes', $data, 'id = ?', [$id]);
            } else {
                $data['created_by'] = $data['updated_by'];
                $id = Db::insert('notes', $data);
            }
        } catch (Throwable $e) {
            self::remove($newFile['file_path'] ?? null);
            self::remove($newThumb);
            throw $e;
        }
        if ($old && $newFile) {
            self::remove($old['file_path']);
        }
        if ($old && array_key_exists('thumb_path', $data)) {
            self::remove($old['thumb_path']);
        }
        return $id;
    }

    /**
     * Kind, batch, release time, and (when the caller says) status and
     * uploader, checked. A field not sent keeps its value on an edit.
     */
    private static function materialFields(array $in, ?array $old): array
    {
        $out = [];
        if (array_key_exists('kind', $in)) {
            $out['kind'] = isset(self::KINDS[$in['kind']]) ? (string)$in['kind'] : 'note';
        }
        if (array_key_exists('batch_id', $in)) {
            $b = (int)$in['batch_id'];
            if ($b > 0 && !Batch::find($b)) {
                throw new RuntimeException('Choose a batch from the list.');
            }
            $out['batch_id'] = $b > 0 ? $b : null;
        }
        if (array_key_exists('opens_at', $in)) {
            $v = trim((string)$in['opens_at']);
            if ($v === '') {
                $out['opens_at'] = null;
            } else {
                $t = strtotime(str_replace('T', ' ', $v));
                if ($t === false) {
                    throw new RuntimeException('The release time does not look right.');
                }
                $out['opens_at'] = date('Y-m-d H:i:s', $t);
            }
        }
        if (array_key_exists('status', $in) && in_array($in['status'], ['published', 'pending', 'rejected'], true)) {
            $out['status'] = (string)$in['status'];
        }
        if (!$old && isset($in['uploaded_by_id'])) {
            $out['uploaded_by_id'] = (int)$in['uploaded_by_id'] ?: null;
        }
        return $out;
    }

    // ---- review of a teacher's upload (decision F26) -----------------------------------------

    /** Approve or send back a file waiting for review. */
    public static function review(int $id, bool $approve, string $note, array $staff): void
    {
        $row = Db::one('SELECT id, title, status FROM notes WHERE id = ?', [$id]);
        if (!$row) {
            throw new RuntimeException('That file no longer exists.');
        }
        $note = mb_substr(trim($note), 0, 255);
        if (!$approve && $note === '') {
            throw new RuntimeException('Say what should change, so the teacher can fix it.');
        }
        Db::update('notes', ['status' => $approve ? 'published' : 'rejected', 'reviewed_by_id' => (int)($staff['id'] ?? 0) ?: null,
            'reviewed_at' => date('Y-m-d H:i:s'), 'review_note' => $approve ? null : $note], 'id = ?', [$id]);
        StaffAudit::log($approve ? 'material.approve' : 'material.reject', (string)$row['title'], $approve ? [] : ['note' => $note], $staff);
    }

    /** Files waiting for review, oldest first, with who uploaded them. */
    public static function pending(): array
    {
        if (!self::materialsReady()) {
            return [];
        }
        return Db::all("SELECT n.*, h.name AS chapter_name, s.name AS section_name, b.name AS batch_name,
                COALESCE(NULLIF(u.display_name, ''), u.username) AS uploader
                FROM notes n JOIN note_chapters h ON h.id = n.note_chapter_id JOIN note_categories c ON c.id = h.category_id
                JOIN note_sections s ON s.id = c.section_id LEFT JOIN batches b ON b.id = n.batch_id LEFT JOIN admin_users u ON u.id = n.uploaded_by_id
               WHERE n.status = 'pending' ORDER BY n.created_at, n.id");
    }

    public static function pendingCount(): int
    {
        try {
            return self::materialsReady() ? (int)Db::value("SELECT COUNT(*) FROM notes WHERE status = 'pending'") : 0;
        } catch (PDOException $e) {
            return 0;
        }
    }

    /** What one staff member uploaded, newest first, with its review. */
    public static function byUploader(int $staffId): array
    {
        if (!self::materialsReady()) {
            return [];
        }
        return Db::all('SELECT n.*, h.name AS chapter_name, b.name AS batch_name FROM notes n JOIN note_chapters h ON h.id = n.note_chapter_id
                          LEFT JOIN batches b ON b.id = n.batch_id WHERE n.uploaded_by_id = ? ORDER BY n.created_at DESC LIMIT 200', [$staffId]);
    }

    public static function delete(int $id): void
    {
        $n = Db::one('SELECT file_path, thumb_path FROM notes WHERE id = ?', [$id]);
        if (!$n) {
            return;
        }
        Db::run('DELETE FROM notes WHERE id = ?', [$id]);
        self::remove($n['file_path']);
        self::remove($n['thumb_path']);
    }

    // ---- covers ---------------------------------------------------------------------------

    /** PDF notes without a picture, for "Covers from PDFs". */
    public static function pdfsWithoutCover(): array
    {
        return array_map('intval', array_column(Db::all("SELECT id FROM notes WHERE file_ext = 'pdf' AND thumb_path IS NULL ORDER BY id"), 'id'));
    }

    /**
     * A cover the browser drew from a PDF's first page. Never replaces a
     * picture a person uploaded or chose from AI.
     */
    public static function setPdfCover(int $id, array $file, string $by): bool
    {
        $n = Db::one('SELECT file_ext, thumb_path, thumb_source FROM notes WHERE id = ?', [$id]);
        if (!$n || $n['file_ext'] !== 'pdf') {
            throw new RuntimeException('That note is not a PDF.');
        }
        if ($n['thumb_path'] && $n['thumb_source'] !== 'pdf') {
            return false;
        }
        $path = self::storeThumb($file);
        if ($path === null) {
            throw new RuntimeException('No picture was sent.');
        }
        self::setThumb($id, $path, 'pdf', $by, $n['thumb_path']);
        return true;
    }

    /**
     * The SVG from a model's reply, cleaned (SvgSanitizer), or null when
     * there is none or it cannot be made safe.
     */
    public static function coverFromReply(string $reply): ?string
    {
        $a = stripos($reply, '<svg');
        $b = strripos($reply, '</svg>');
        if ($a === false || $b === false || $b < $a) {
            return null;
        }
        return SvgSanitizer::clean(substr($reply, $a, $b - $a + 6));
    }

    /** Store a cleaned AI cover as the note's picture, replacing the old one. */
    public static function useAiCover(int $id, string $svg, string $by): string
    {
        $row = Db::one('SELECT thumb_path FROM notes WHERE id = ?', [$id]);
        if (!$row) {
            throw new RuntimeException('That note no longer exists.');
        }
        $old = $row['thumb_path'];
        $clean = SvgSanitizer::clean($svg);
        if ($clean === null) {
            throw new RuntimeException('The picture could not be used. Make another.');
        }
        $dir = UPLOAD_DIR . '/' . self::THUMB_DIR;
        self::ensureDir($dir);
        $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.svg';
        if (file_put_contents("$dir/$name", $clean) === false) {
            throw new RuntimeException('Saving the picture failed.');
        }
        $path = 'uploads/' . self::THUMB_DIR . '/' . $name;
        self::setThumb($id, $path, 'ai', $by, $old ?: null);
        return $path;
    }

    /** The words a model is given for a section's colour. */
    public static function hue(string $colour): string
    {
        return strtolower(Course::COLOURS[$colour] ?? 'blue') . ' tones';
    }

    private static function setThumb(int $id, string $path, string $source, string $by, ?string $old): void
    {
        Db::run('UPDATE notes SET thumb_path = ?, thumb_source = ?, updated_by = ? WHERE id = ?', [$path, $source, mb_substr($by, 0, 120), $id]);
        if ($old && $old !== $path) {
            self::remove($old);
        }
    }

    public static function setActive(int $id, bool $on, string $by): void
    {
        Db::update('notes', ['is_active' => $on ? 1 : 0, 'updated_by' => mb_substr($by, 0, 120)], 'id = ?', [$id]);
    }

    // ---- the student side -----------------------------------------------------------------

    /** Every condition for a note a student may see, as SQL on n, h, c, s. */
    private const JOIN_SQL = ' FROM notes n
                  JOIN note_chapters h ON h.id = n.note_chapter_id
                  JOIN note_categories c ON c.id = h.category_id
                  JOIN note_sections s ON s.id = c.section_id ';
    private const COLS_SQL = 'n.id, n.title, n.description, n.file_ext, n.file_bytes, n.thumb_path, n.allow_download, n.note_chapter_id, n.*,
                    h.name AS chapter_name, c.name AS category_name, s.name AS section_name, s.colour';

    // ---- teacher users (migration 083, decision F83) --------------------------------------

    /**
     * SQL true for a note a teacher user may read: on, with every folder
     * above it, approved, its time come, for everyone (never a batch's), in
     * the sections their products give ([] every section). Never read from the
     * student session, so a browser signed in as both sees no batch's file.
     */
    private static function tutorSql(array $sections): string
    {
        $sql = 'n.is_active = 1 AND h.is_active = 1 AND c.is_active = 1 AND s.is_active = 1';
        if (self::materialsReady()) {
            $sql .= " AND n.status = 'published' AND (n.opens_at IS NULL OR n.opens_at <= NOW()) AND n.batch_id IS NULL";
        }
        $ids = array_values(array_filter(array_map('intval', $sections)));
        return $sql . ($ids ? ' AND s.id IN (' . implode(',', $ids) . ')' : '');
    }

    /** What a teacher user can browse: sections > categories > chapters with notes for them. */
    public static function tutorLibrary(array $sections): array
    {
        $out = [];
        foreach (Db::all(
            'SELECT s.id AS sid, s.name AS sname, s.colour, c.id AS cid, c.name AS cname, h.id AS hid, h.name AS hname, COUNT(n.id) AS notes' . self::JOIN_SQL . '
              WHERE ' . self::tutorSql($sections) . '
              GROUP BY s.id, c.id, h.id
              ORDER BY s.sort_order, s.name, c.sort_order, c.name, h.sort_order, h.name'
        ) as $r) {
            $sid = (int)$r['sid'];
            $cid = (int)$r['cid'];
            $out[$sid] ??= ['id' => $sid, 'name' => $r['sname'], 'colour' => $r['colour'], 'notes' => 0, 'categories' => []];
            $out[$sid]['categories'][$cid] ??= ['id' => $cid, 'name' => $r['cname'], 'notes' => 0, 'chapters' => []];
            $out[$sid]['categories'][$cid]['chapters'][(int)$r['hid']] = ['id' => (int)$r['hid'], 'name' => $r['hname'], 'notes' => (int)$r['notes']];
            $out[$sid]['categories'][$cid]['notes'] += (int)$r['notes'];
            $out[$sid]['notes'] += (int)$r['notes'];
        }
        return $out;
    }

    /** The notes of one chapter a teacher user may read, in their order. */
    public static function tutorChapter(int $chapterId, array $sections): array
    {
        return Db::all('SELECT ' . self::COLS_SQL . self::JOIN_SQL . ' WHERE ' . self::tutorSql($sections) . ' AND h.id = ? ORDER BY n.sort_order, n.title', [$chapterId]);
    }

    /** Whether a teacher user with these sections may read this note (Notes::find() row). */
    public static function tutorMayRead(array $note, array $sections): bool
    {
        return (bool)Db::value('SELECT 1' . self::JOIN_SQL . ' WHERE n.id = ? AND ' . self::tutorSql($sections), [(int)$note['id']]);
    }

    /**
     * What a student can browse: sections > categories > chapters that
     * hold at least one open note, with their counts.
     */
    public static function library(): array
    {
        $out = [];
        foreach (Db::all(
            'SELECT s.id AS sid, s.name AS sname, s.colour, c.id AS cid, c.name AS cname, h.id AS hid, h.name AS hname, h.chapter_id,
                    COUNT(n.id) AS notes' . self::JOIN_SQL . '
              WHERE ' . self::openSql() . '
              GROUP BY s.id, c.id, h.id
              ORDER BY s.sort_order, s.name, c.sort_order, c.name, h.sort_order, h.name'
        ) as $r) {
            $sid = (int)$r['sid'];
            $cid = (int)$r['cid'];
            $out[$sid] ??= ['id' => $sid, 'name' => $r['sname'], 'colour' => $r['colour'], 'notes' => 0, 'categories' => []];
            $out[$sid]['categories'][$cid] ??= ['id' => $cid, 'name' => $r['cname'], 'notes' => 0, 'chapters' => []];
            $out[$sid]['categories'][$cid]['chapters'][(int)$r['hid']] = ['id' => (int)$r['hid'], 'name' => $r['hname'], 'notes' => (int)$r['notes'], 'bank' => (int)$r['chapter_id']];
            $out[$sid]['categories'][$cid]['notes'] += (int)$r['notes'];
            $out[$sid]['notes'] += (int)$r['notes'];
        }
        return $out;
    }

    /** One open chapter with its section and category, or null. */
    public static function openChapter(int $id): ?array
    {
        return Db::one(
            'SELECT h.id, h.name, h.chapter_id, c.id AS category_id, c.name AS category_name, s.id AS section_id, s.name AS section_name, s.colour
               FROM note_chapters h JOIN note_categories c ON c.id = h.category_id JOIN note_sections s ON s.id = c.section_id
              WHERE h.id = ? AND h.is_active = 1 AND c.is_active = 1 AND s.is_active = 1',
            [$id]
        ) ?: null;
    }

    /**
     * The notes chapters joined to these question-bank chapters that hold
     * open notes, for the result page's "Read the notes".
     *
     * @param int[] $bankIds
     * @return array<int, array{id:int, name:string, notes:int}> by bank chapter id
     */
    public static function forBankChapters(array $bankIds): array
    {
        $bankIds = array_values(array_unique(array_filter(array_map('intval', $bankIds))));
        if (!$bankIds || !self::enabled()) {
            return [];
        }
        $out = [];
        foreach (Db::all(
            'SELECT h.chapter_id AS bank, h.id, h.name, COUNT(n.id) AS notes' . self::JOIN_SQL . '
              WHERE ' . self::openSql() . ' AND h.chapter_id IN (' . implode(',', array_fill(0, count($bankIds), '?')) . ')
              GROUP BY h.id ORDER BY s.sort_order, c.sort_order, h.sort_order',
            $bankIds
        ) as $r) {
            // A bank chapter filed under two categories: the first is enough.
            $out[(int)$r['bank']] ??= ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'notes' => (int)$r['notes']];
        }
        return $out;
    }

    /** The open notes of one chapter, in their order. */
    public static function inChapter(int $chapterId): array
    {
        return Db::all('SELECT ' . self::COLS_SQL . self::JOIN_SQL . ' WHERE ' . self::openSql() . ' AND h.id = ? ORDER BY n.sort_order, n.title', [$chapterId]);
    }

    /** Open notes whose title, description or chapter has the words, at most 60. */
    public static function openSearch(string $q): array
    {
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
        return Db::all(
            'SELECT ' . self::COLS_SQL . self::JOIN_SQL . ' WHERE ' . self::openSql() . '
                AND (n.title LIKE ? OR n.description LIKE ? OR h.name LIKE ?)
              ORDER BY s.sort_order, c.sort_order, h.sort_order, n.sort_order, n.title LIMIT 60',
            [$like, $like, $like]
        );
    }

    /** Open notes uploaded in [$from, $until), oldest first, for the day's email. */
    public static function addedBetween(string $from, string $until): array
    {
        return Db::all('SELECT ' . self::COLS_SQL . ', n.created_at' . self::JOIN_SQL . '
                         WHERE ' . self::openSql() . ' AND n.created_at >= ? AND n.created_at < ?
                         ORDER BY n.created_at, n.id', [$from, $until]);
    }

    /** The notes a student opened last, newest first, still open. */
    public static function recent(int $studentId, int $limit = 4): array
    {
        return Db::all(
            'SELECT ' . self::COLS_SQL . ', v.viewed_at' . self::JOIN_SQL . ' JOIN note_views v ON v.note_id = n.id
              WHERE ' . self::openSql() . ' AND v.student_id = ?
              ORDER BY v.viewed_at DESC LIMIT ' . max(1, $limit),
            [$studentId]
        );
    }

    /** How many notes a student may open now, for the dashboard and public pages. */
    public static function openCount(): int
    {
        return (int)Db::value('SELECT COUNT(*)' . self::JOIN_SQL . ' WHERE ' . self::openSql());
    }

    /**
     * A student opened a note. Counted once an hour per student, so a
     * reload does not inflate the number staff see.
     */
    public static function recordView(int $noteId, ?int $studentId): void
    {
        if (!$studentId) {
            return;
        }
        $last = Db::value('SELECT viewed_at FROM note_views WHERE note_id = ? AND student_id = ?', [$noteId, $studentId]);
        if ($last === null || strtotime((string)$last) < time() - 3600) {
            Db::run('UPDATE notes SET views = views + 1, updated_at = updated_at WHERE id = ?', [$noteId]);
        }
        Db::run(
            'INSERT INTO note_views (note_id, student_id, viewed_at) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE viewed_at = NOW()',
            [$noteId, $studentId]
        );
    }

    /** Whether a student may take the file away (not only read it here). */
    public static function canDownload(array $note): bool
    {
        return !in_array($note['file_ext'], ['pdf', 'jpg', 'png', 'webp'], true) || (int)$note['allow_download'] === 1;
    }

    // ---- files ----------------------------------------------------------------------------

    /** The largest file this server takes: ours, or PHP's limits if lower. */
    public static function maxBytes(): int
    {
        $limit = self::MAX_BYTES;
        foreach (['upload_max_filesize', 'post_max_size'] as $k) {
            $v = self::iniBytes((string)ini_get($k));
            if ($v > 0) {
                $limit = min($limit, $v);
            }
        }
        return $limit;
    }

    /** "12.4 MB" */
    public static function size(float $bytes): string
    {
        if ($bytes < 1024 * 1024) {
            return max(1, (int)round($bytes / 1024)) . ' KB';
        }
        return number_format($bytes / 1048576, 1) . ' MB';
    }

    public static function typeLabel(string $ext): string
    {
        return self::TYPES[$ext][0] ?? strtoupper($ext);
    }

    /**
     * What a file really is, from its content: one of TYPES, or null.
     * The name a person gave it is never asked.
     */
    public static function detect(string $path): ?string
    {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return null;
        }
        $head = (string)fread($fh, 8);
        fclose($fh);
        if (str_starts_with($head, '%PDF-')) {
            return 'pdf';
        }
        $img = @getimagesize($path);
        if ($img !== false) {
            return match ($img[2]) {
                IMAGETYPE_JPEG => 'jpg',
                IMAGETYPE_PNG  => 'png',
                IMAGETYPE_WEBP => 'webp',
                default        => null,
            };
        }
        if (str_starts_with($head, "PK\x03\x04")) {
            return self::officeType($path);
        }
        return null;
    }

    /** A Word, PowerPoint or Excel file is a zip whose main part names it. */
    private static function officeType(string $path): ?string
    {
        $parts = ['word/document.xml' => 'docx', 'ppt/presentation.xml' => 'pptx', 'xl/workbook.xml' => 'xlsx'];
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($path) !== true) {
                return null;
            }
            $found = null;
            foreach ($parts as $name => $ext) {
                if ($zip->locateName($name) !== false) {
                    $found = $ext;
                    break;
                }
            }
            $zip->close();
            return $found;
        }
        // Without the zip extension: the part names sit, uncompressed, in
        // the zip's directory at its end.
        $size = (int)filesize($path);
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return null;
        }
        fseek($fh, max(0, $size - 262144));
        $tail = (string)fread($fh, 262144);
        fclose($fh);
        foreach ($parts as $name => $ext) {
            if (str_contains($tail, $name)) {
                return $ext;
            }
        }
        return null;
    }

    /** @return array{file_path:string,file_name:string,file_ext:string,file_bytes:int} */
    private static function storeFile(array $file): array
    {
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new RuntimeException('The file is larger than this server takes (' . self::size(self::maxBytes()) . ').');
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new RuntimeException('The file did not upload. Try again.');
        }
        $bytes = (int)filesize($file['tmp_name']);
        if ($bytes <= 0) {
            throw new RuntimeException('The file is empty.');
        }
        if ($bytes > self::maxBytes()) {
            throw new RuntimeException('The file is ' . self::size($bytes) . '; the most this server takes is ' . self::size(self::maxBytes()) . '.');
        }
        $ext = self::detect($file['tmp_name']);
        if ($ext === null) {
            throw new RuntimeException('Only PDF, Word (.docx), PowerPoint (.pptx), Excel (.xlsx) and JPG, PNG or WEBP pictures are accepted. An old .doc or .ppt file: save it again as .docx or .pptx.');
        }
        $dir = UPLOAD_DIR . '/' . self::DIR;
        self::ensureDir($dir);
        $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        self::move($file['tmp_name'], "$dir/$name");
        // The name shown on a download: what they called it, with our extension.
        $base = (string)preg_replace('/[^\p{L}\p{N} ._()-]+/u', '', pathinfo((string)($file['name'] ?? ''), PATHINFO_FILENAME));
        $base = trim(mb_substr($base, 0, 120)) ?: 'notes';
        return ['file_path' => 'uploads/' . self::DIR . '/' . $name, 'file_name' => $base . '.' . $ext, 'file_ext' => $ext, 'file_bytes' => $bytes];
    }

    /** A note's picture (JPG, PNG or WEBP); null when none was sent. */
    private static function storeThumb(?array $file): ?string
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('The picture did not upload. Try again.');
        }
        if (filesize($file['tmp_name']) > MAX_IMAGE_BYTES) {
            throw new RuntimeException('The picture is larger than 3 MB. Save it as a JPG or WEBP to make it smaller.');
        }
        $info = @getimagesize($file['tmp_name']);
        $ext = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_WEBP => 'webp',
            default        => null,
        };
        if ($info === false || $ext === null) {
            throw new RuntimeException('The picture must be a JPG, PNG or WEBP.');
        }
        $dir = UPLOAD_DIR . '/' . self::THUMB_DIR;
        self::ensureDir($dir);
        $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        self::move($file['tmp_name'], "$dir/$name");
        return 'uploads/' . self::THUMB_DIR . '/' . $name;
    }

    /**
     * Send a note's file. $inline shows it in the browser (a PDF in the
     * viewer, a picture); otherwise it downloads under its own name.
     * The caller has already checked who is asking.
     */
    public static function send(array $note, bool $inline): void
    {
        $path = self::path((string)$note['file_path']);
        if ($path === null || !is_file($path)) {
            http_response_code(404);
            exit('This file is missing.');
        }
        $ext = (string)$note['file_ext'];
        $mime = self::TYPES[$ext][1] ?? 'application/octet-stream';
        $name = (string)$note['file_name'];
        $ascii = (string)preg_replace('/[^A-Za-z0-9 ._()-]+/', '_', $name);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . (string)filesize($path));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        // A sandboxed PDF is refused by Chrome's own viewer; a PDF is
        // checked as one by its content, and the viewer runs no page script.
        if ($ext !== 'pdf') {
            header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
        }
        readfile($path);
        exit;
    }

    // ---- helpers --------------------------------------------------------------------------

    private static function name(mixed $v, int $max, string $empty): string
    {
        $s = mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)$v)), 0, $max);
        if ($s === '') {
            throw new RuntimeException($empty);
        }
        return $s;
    }

    private static function write(string $table, int $id, array $data, string $dupe): int
    {
        try {
            if ($id > 0) {
                Db::update($table, $data, 'id = ?', [$id]);
                return $id;
            }
            return Db::insert($table, $data);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new RuntimeException($dupe);
            }
            throw $e;
        }
    }

    /** The full path of one of our files, or null for anything else. */
    private static function path(?string $stored): ?string
    {
        if (!$stored || str_contains($stored, '..')
            || !(str_starts_with($stored, 'uploads/' . self::DIR . '/') || str_starts_with($stored, 'uploads/' . self::THUMB_DIR . '/'))) {
            return null;
        }
        return APP_ROOT . '/' . $stored;
    }

    private static function remove(?string $stored): void
    {
        $path = self::path($stored);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    private static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot write to the uploads folder.');
        }
    }

    private static function move(string $from, string $to): void
    {
        $ok = is_uploaded_file($from)
            ? move_uploaded_file($from, $to)
            : (PHP_SAPI === 'cli' && copy($from, $to)); // tests only
        if (!$ok) {
            throw new RuntimeException('Saving the file failed.');
        }
    }

    private static function iniBytes(string $v): int
    {
        $v = trim($v);
        if ($v === '') {
            return 0;
        }
        $n = (int)$v;
        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
