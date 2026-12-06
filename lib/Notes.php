<?php

/**
 * Study notes (migration 037): the only reader and writer of
 * note_sections, note_categories, note_chapters, notes and note_views.
 *
 * and note_class_batches.
 *
 * Editors and admins file study material in a tree of their own, kept
 * apart from the question bank (since 090): a class or exam
 * (note_sections) > a subject (note_categories, with its colour) >
 * a chapter (note_chapters) > a file. A syllabus or reference may sit on
 * the subject alone. A class names the batches it is for
 * (note_class_batches; none: everyone who may read notes), so every batch
 * of Class 8 sees the same files. Each kind of file has its student page
 * (PAGES), shown only while it holds an open file. A worksheet carries its
 * answer key in the same row (key_file_*), uploaded and shown with it.
 *
 * Files live in uploads/notes/, which the web server refuses to serve, so
 * every read comes through send() after a check: staff on their pages, a
 * student through canRead().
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

    /**
     * What is uploaded now. An answer key comes with its worksheet (090);
     * the kind answer_key stays only for files uploaded before.
     */
    public const UPLOAD_KINDS = ['note', 'dpp', 'worksheet', 'syllabus', 'reference'];

    /** Kinds that may sit on the subject alone, without a chapter. */
    public const NO_CHAPTER = ['syllabus', 'reference'];

    /**
     * Each student page: its name, the kinds it shows, its address, and
     * whether it is read chapter by chapter. Shown only while it holds a
     * file the student may open (pageCounts()).
     */
    public const PAGES = [
        'notes'      => ['Notes', ['note'], 'student/notes.php', true],
        'dpp'        => ['DPP', ['dpp'], 'student/dpp.php', true],
        'worksheets' => ['Worksheets', ['worksheet', 'answer_key'], 'student/worksheets.php', true],
        'syllabus'   => ['Syllabus', ['syllabus'], 'student/syllabus.php', false],
        'reference'  => ['Reference', ['reference'], 'student/reference.php', false],
    ];

    /** The page a kind of file is shown on. */
    public static function pageOf(string $kind): string
    {
        foreach (self::PAGES as $key => $p) {
            if (in_array($kind, $p[1], true)) {
                return $key;
            }
        }
        return 'notes';
    }

    /** A student page's address, with a query. */
    public static function pageUrl(string $page, string $query = ''): string
    {
        $p = self::PAGES[$page] ?? self::PAGES['notes'];
        return url($p[2] . ($query !== '' ? '?' . $query : ''));
    }

    private static ?bool $materials = null;
    private static ?bool $tree090 = null;
    private static ?array $counts = null;

    /** Migration 090 has run here (class > subject tree, batches, answer keys). */
    public static function treeReady(): bool
    {
        if (self::$tree090 === null) {
            try {
                self::$tree090 = (bool)Db::value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'note_class_batches'");
            } catch (PDOException $e) {
                self::$tree090 = false;
            }
        }
        return self::$tree090;
    }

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

    /** SQL true when every folder above a file (n, h, c, s) is on; a file without a chapter has no h. */
    private const FOLDERS_ON = 'n.is_active = 1 AND (h.id IS NULL OR h.is_active = 1) AND c.is_active = 1 AND s.is_active = 1';

    /**
     * SQL true for a file a student may see: it and its folders are on; it
     * is approved, its time has come and it is for everyone or one of the
     * student's batches (047); its class is for everyone or for one of the
     * student's batches (090); and, with a page, it is of that page's kinds.
     */
    private static function openSql(?string $page = null): string
    {
        $mine = implode(',', array_map('intval', self::myBatches()));
        $sql = self::FOLDERS_ON
            . " AND n.status = 'published' AND (n.opens_at IS NULL OR n.opens_at <= NOW())"
            . ' AND (n.batch_id IS NULL OR n.batch_id IN (' . $mine . '))'
            . ' AND (NOT EXISTS (SELECT 1 FROM note_class_batches x WHERE x.section_id = s.id)'
            . ' OR EXISTS (SELECT 1 FROM note_class_batches x WHERE x.section_id = s.id AND x.batch_id IN (' . $mine . ')))';
        return $sql . self::kindSql($page);
    }

    /** " AND n.kind IN (...)" for a page, '' for none. */
    private static function kindSql(?string $page): string
    {
        if ($page === null || !isset(self::PAGES[$page])) {
            return '';
        }
        return " AND n.kind IN ('" . implode("','", self::PAGES[$page][1]) . "')";
    }

    /**
     * Open files per student page, for the menu: a page with none is not
     * offered. Worked out once a request.
     *
     * @return array<string,int> page key => files
     */
    public static function pageCounts(): array
    {
        if (self::$counts !== null) {
            return self::$counts;
        }
        $out = array_fill_keys(array_keys(self::PAGES), 0);
        if (self::enabled() && self::treeReady()) {
            try {
                foreach (Db::all('SELECT n.kind, COUNT(*) AS n' . self::JOIN_SQL . ' WHERE ' . self::openSql() . ' GROUP BY n.kind') as $r) {
                    $out[self::pageOf((string)$r['kind'])] += (int)$r['n'];
                }
            } catch (PDOException $e) {
                // A broken count must never take the student menu down.
            }
        }
        return self::$counts = $out;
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

    /**
     * Classes and exams, each with its number of subjects and files and the
     * batches it is for (batch_ids, an empty list for everyone).
     */
    public static function classes(bool $activeOnly = false): array
    {
        $rows = Db::all(
            'SELECT s.*,
                    (SELECT COUNT(*) FROM note_categories c WHERE c.section_id = s.id) AS subject_count,
                    (SELECT COUNT(*) FROM notes n JOIN note_categories c ON c.id = n.category_id WHERE c.section_id = s.id) AS note_count
               FROM note_sections s' . ($activeOnly ? ' WHERE s.is_active = 1' : '') . '
              ORDER BY s.sort_order, s.name'
        );
        $batches = [];
        foreach (Db::all('SELECT section_id, batch_id FROM note_class_batches') as $r) {
            $batches[(int)$r['section_id']][] = (int)$r['batch_id'];
        }
        foreach ($rows as &$r) {
            $r['batch_ids'] = $batches[(int)$r['id']] ?? [];
        }
        unset($r);
        return $rows;
    }

    public static function subjects(bool $activeOnly = false): array
    {
        return Db::all(
            'SELECT c.*, s.name AS class_name,
                    (SELECT COUNT(*) FROM note_chapters h WHERE h.category_id = c.id) AS chapter_count,
                    (SELECT COUNT(*) FROM notes n WHERE n.category_id = c.id) AS note_count,
                    (SELECT COUNT(*) FROM notes n WHERE n.category_id = c.id AND n.note_chapter_id IS NULL) AS loose_count
               FROM note_categories c JOIN note_sections s ON s.id = c.section_id' .
            ($activeOnly ? ' WHERE c.is_active = 1 AND s.is_active = 1' : '') . '
              ORDER BY s.sort_order, s.name, c.sort_order, c.name'
        );
    }

    public static function chapters(bool $activeOnly = false): array
    {
        return Db::all(
            'SELECT h.*, c.name AS subject_name, c.section_id AS class_id, s.name AS class_name, c.colour,
                    (SELECT COUNT(*) FROM notes n WHERE n.note_chapter_id = h.id) AS note_count
               FROM note_chapters h
               JOIN note_categories c ON c.id = h.category_id
               JOIN note_sections s ON s.id = c.section_id' .
            ($activeOnly ? ' WHERE h.is_active = 1 AND c.is_active = 1 AND s.is_active = 1' : '') . '
              ORDER BY s.sort_order, s.name, c.sort_order, c.name, h.sort_order, h.name'
        );
    }

    /** Classes > subjects > chapters, nested, for the folders page and the pickers. */
    public static function tree(bool $activeOnly = false): array
    {
        $out = [];
        foreach (self::classes($activeOnly) as $s) {
            $out[(int)$s['id']] = $s + ['subjects' => []];
        }
        foreach (self::subjects($activeOnly) as $c) {
            if (isset($out[(int)$c['section_id']])) {
                $out[(int)$c['section_id']]['subjects'][(int)$c['id']] = $c + ['chapters' => []];
            }
        }
        foreach (self::chapters($activeOnly) as $h) {
            $s = (int)$h['class_id'];
            $c = (int)$h['category_id'];
            if (isset($out[$s]['subjects'][$c])) {
                $out[$s]['subjects'][$c]['chapters'][(int)$h['id']] = $h;
            }
        }
        return $out;
    }

    /**
     * Where a file goes, from a picker's value: "h:<chapter>" or
     * "s:<subject>" (the subject alone, for a syllabus or reference).
     *
     * @return array{note_chapter_id:int, category_id:int}
     */
    public static function parsePlace(string $place): array
    {
        if (preg_match('/^([hs]):(\d+)$/', $place, $m)) {
            return $m[1] === 'h' ? ['note_chapter_id' => (int)$m[2], 'category_id' => 0] : ['note_chapter_id' => 0, 'category_id' => (int)$m[2]];
        }
        return ['note_chapter_id' => 0, 'category_id' => 0];
    }

    /** A file's place as a picker's value. */
    public static function placeOf(array $note): string
    {
        if ((int)($note['note_chapter_id'] ?? 0) > 0) {
            return 'h:' . (int)$note['note_chapter_id'];
        }
        return (int)($note['category_id'] ?? 0) > 0 ? 's:' . (int)$note['category_id'] : '';
    }

    /**
     * A class or exam, and the batches it is for (batch_ids; none: everyone
     * who may read notes). Only batches that exist are kept. $shown is
     * the batches the form offered (an admin kept to branches sees only
     * theirs): only those are changed, the others stay as they were.
     *
     * @param int[]|null $shown null: every batch
     */
    public static function saveClass(int $id, array $in, ?array $shown = null): int
    {
        $data = [
            'name'       => self::name($in['name'] ?? '', 80, 'A class or exam needs a name.'),
            'sort_order' => (int)($in['sort_order'] ?? 0),
            'is_active'  => !empty($in['is_active']) ? 1 : 0,
        ];
        $want = array_values(array_unique(array_filter(array_map('intval', (array)($in['batch_ids'] ?? [])))));
        if ($shown !== null) {
            $shown = array_values(array_filter(array_map('intval', $shown)));
            $want = array_values(array_intersect($want, $shown));
        }
        $batches = $want ? array_map('intval', array_column(Db::all('SELECT id FROM batches WHERE id IN (' . implode(',', $want) . ')'), 'id')) : [];
        Db::pdo()->beginTransaction();
        try {
            $id = self::write('note_sections', $id, $data, 'There is already a class or exam with that name.');
            if ($shown === null) {
                Db::run('DELETE FROM note_class_batches WHERE section_id = ?', [$id]);
            } elseif ($shown) {
                Db::run('DELETE FROM note_class_batches WHERE section_id = ? AND batch_id IN (' . implode(',', $shown) . ')', [$id]);
            }
            foreach ($batches as $b) {
                Db::insert('note_class_batches', ['section_id' => $id, 'batch_id' => $b]);
            }
            Db::pdo()->commit();
        } catch (Throwable $e) {
            Db::pdo()->rollBack();
            throw $e;
        }
        return $id;
    }

    public static function saveSubject(int $id, array $in): int
    {
        $class = (int)($in['section_id'] ?? 0);
        if (!Db::value('SELECT 1 FROM note_sections WHERE id = ?', [$class])) {
            throw new RuntimeException('Choose the class or exam this subject is in.');
        }
        $data = [
            'section_id' => $class,
            'name'       => self::name($in['name'] ?? '', 80, 'A subject needs a name.'),
            'colour'     => isset(Course::COLOURS[(string)($in['colour'] ?? '')]) ? (string)$in['colour'] : 'blue',
            'sort_order' => (int)($in['sort_order'] ?? 0),
            'is_active'  => !empty($in['is_active']) ? 1 : 0,
        ];
        return self::write('note_categories', $id, $data, 'That class already has a subject with that name.');
    }

    /**
     * A chapter of a subject. Moved to another subject, its files go with
     * it. The link to a question bank chapter (made before 090) is kept as
     * it is: the form no longer sends one.
     */
    public static function saveChapter(int $id, array $in): int
    {
        $subject = (int)($in['category_id'] ?? 0);
        if (!Db::value('SELECT 1 FROM note_categories WHERE id = ?', [$subject])) {
            throw new RuntimeException('Choose the subject this chapter is in.');
        }
        $data = [
            'category_id' => $subject,
            'name'        => self::name($in['name'] ?? '', 120, 'A chapter needs a name.'),
            'sort_order'  => (int)($in['sort_order'] ?? 0),
            'is_active'   => !empty($in['is_active']) ? 1 : 0,
        ];
        $id = self::write('note_chapters', $id, $data, 'That subject already has a chapter with that name.');
        Db::run('UPDATE notes SET category_id = ?, updated_at = updated_at WHERE note_chapter_id = ? AND category_id <> ?', [$subject, $id, $subject]);
        return $id;
    }

    /** A folder holding anything is switched off, never deleted. */
    public static function deleteFolder(string $kind, int $id): void
    {
        $holds = match ($kind) {
            'class'   => [(int)Db::value('SELECT COUNT(*) FROM note_categories WHERE section_id = ?', [$id]), 'subjects'],
            'subject' => [(int)Db::value('SELECT (SELECT COUNT(*) FROM note_chapters WHERE category_id = ?) + (SELECT COUNT(*) FROM notes WHERE category_id = ?)', [$id, $id]), 'chapters or files'],
            'chapter' => [(int)Db::value('SELECT COUNT(*) FROM notes WHERE note_chapter_id = ?', [$id]), 'files'],
            default   => throw new RuntimeException('Unknown folder.'),
        };
        if ($holds[0] > 0) {
            throw new RuntimeException("It still holds {$holds[0]} {$holds[1]}. Move or delete them first, or switch it off.");
        }
        $table = ['class' => 'note_sections', 'subject' => 'note_categories', 'chapter' => 'note_chapters'][$kind];
        Db::run("DELETE FROM $table WHERE id = ?", [$id]);
    }

    // ---- notes ----------------------------------------------------------------------------

    public static function find(int $id): ?array
    {
        $row = Db::one(
            'SELECT n.*, h.name AS chapter_name, h.chapter_id AS bank_chapter_id, COALESCE(h.is_active, 1) AS chapter_active,
                    c.name AS subject_name, c.colour, c.is_active AS subject_active,
                    s.id AS class_id, s.name AS class_name, s.is_active AS class_active' . self::JOIN_SQL . '
              WHERE n.id = ?',
            [$id]
        );
        if (!$row) {
            return null;
        }
        $row['class_batches'] = array_map('intval', array_column(Db::all('SELECT batch_id FROM note_class_batches WHERE section_id = ?', [(int)$row['class_id']]), 'batch_id'));
        return $row;
    }

    /**
     * Whether a student may see this note (a find() row): the same rules
     * as openSql(), in PHP.
     */
    public static function isOpen(array $note): bool
    {
        $mine = self::myBatches();
        return (int)$note['is_active'] === 1 && (int)$note['chapter_active'] === 1
            && (int)$note['subject_active'] === 1 && (int)$note['class_active'] === 1
            && ($note['status'] ?? 'published') === 'published'
            && (empty($note['opens_at']) || strtotime((string)$note['opens_at']) <= time())
            && (empty($note['batch_id']) || in_array((int)$note['batch_id'], $mine, true))
            && (empty($note['class_batches']) || array_intersect($note['class_batches'], $mine));
    }

    /** Whether a note carries a worksheet's answer key. */
    public static function hasKey(array $note): bool
    {
        return !empty($note['key_file_path']);
    }

    /** The answer key of a note as a file of its own, for send() and canDownload(). */
    public static function keyFile(array $note): array
    {
        return ['file_path' => $note['key_file_path'], 'file_name' => $note['key_file_name'], 'file_ext' => $note['key_file_ext'],
            'file_bytes' => $note['key_file_bytes'], 'allow_download' => $note['allow_download']];
    }

    /**
     * One page of the staff list.
     *
     * @param array{q?:string,class?:int,subject?:int,chapter?:int,status?:string,page?:string} $f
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
        foreach (['class' => 's.id', 'subject' => 'c.id', 'chapter' => 'h.id'] as $k => $col) {
            if (!empty($f[$k])) {
                $where[] = "$col = ?";
                $args[] = (int)$f[$k];
            }
        }
        $where[] = '1 = 1' . self::kindSql($f['page'] ?? null);
        if (($f['status'] ?? '') === 'on') {
            $where[] = 'n.is_active = 1';
        } elseif (($f['status'] ?? '') === 'off') {
            $where[] = 'n.is_active = 0';
        } elseif (in_array($f['status'] ?? '', ['pending', 'rejected'], true) && self::materialsReady()) {
            $where[] = 'n.status = ?';
            $args[] = (string)$f['status'];
        }
        $from = self::JOIN_SQL . ' WHERE ' . implode(' AND ', $where);
        $total = (int)Db::value('SELECT COUNT(*)' . $from, $args);
        $rows = Db::all(
            'SELECT ' . self::COLS_SQL . $from .
            ' ORDER BY n.updated_at IS NULL, COALESCE(n.updated_at, n.created_at) DESC, n.id DESC
              LIMIT ' . max(1, $perPage) . ' OFFSET ' . max(0, ($page - 1) * $perPage),
            $args
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Files per staff tab (Notes, DPP, Worksheets...), for the list's tabs.
     *
     * @return array<string,int>
     */
    public static function staffPageCounts(): array
    {
        $out = array_fill_keys(array_keys(self::PAGES), 0);
        foreach (Db::all('SELECT kind, COUNT(*) AS n FROM notes GROUP BY kind') as $r) {
            $out[self::pageOf((string)$r['kind'])] += (int)$r['n'];
        }
        return $out;
    }

    /** @return array{notes:int,bytes:float,views:int,on:int} */
    public static function totals(): array
    {
        $r = Db::one('SELECT COUNT(*) n, COALESCE(SUM(file_bytes), 0) + COALESCE(SUM(key_file_bytes), 0) b, COALESCE(SUM(views), 0) v, COALESCE(SUM(is_active), 0) o FROM notes') ?: [];
        return ['notes' => (int)($r['n'] ?? 0), 'bytes' => (float)($r['b'] ?? 0), 'views' => (int)($r['v'] ?? 0), 'on' => (int)($r['o'] ?? 0)];
    }

    /**
     * Save a note. A new note needs its file; an edit may replace it. A
     * worksheet may carry its answer key (key_file), uploaded and shown
     * with it. A replaced or removed file, key or picture is deleted at
     * once: notes keep no history.
     *
     * Where it goes: "place" (parsePlace()), or note_chapter_id, or for a
     * syllabus or reference category_id alone (NO_CHAPTER).
     *
     * @param array $files $_FILES: "file" (the note), "key_file" (a worksheet's answer key) and "thumb" (its picture)
     */
    public static function save(int $id, array $in, array $files, string $by): int
    {
        $old = $id > 0 ? Db::one('SELECT * FROM notes WHERE id = ?', [$id]) : null;
        if ($id > 0 && !$old) {
            throw new RuntimeException('That note no longer exists.');
        }
        $kind = array_key_exists('kind', $in) ? (string)$in['kind'] : (string)($old['kind'] ?? 'note');
        if (!isset(self::KINDS[$kind])) {
            $kind = 'note';
        }
        // A key comes with its worksheet now; an old one may still be edited.
        if (!in_array($kind, self::UPLOAD_KINDS, true) && ($old['kind'] ?? '') !== $kind) {
            throw new RuntimeException('Upload an answer key with its worksheet: choose Worksheet and add the key below the file.');
        }
        $data = [
            'kind'            => $kind,
            'title'           => self::name($in['title'] ?? '', 160, 'A note needs a title.'),
            'description'     => mb_substr(trim((string)($in['description'] ?? '')), 0, 500),
            'allow_download'  => !empty($in['allow_download']) ? 1 : 0,
            'is_active'       => !empty($in['is_active']) ? 1 : 0,
            'sort_order'      => (int)($in['sort_order'] ?? 0),
            'updated_by'      => mb_substr($by, 0, 120),
        ];
        $data += self::placeFields($in, $kind, $old);
        $data += self::materialFields($in, $old);

        $file = $files['file'] ?? null;
        $newFile = null;
        if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $newFile = self::storeFile($file);
        } elseif (!$old) {
            throw new RuntimeException('Choose the file to upload.');
        }
        $newKey = null;
        $newThumb = null;
        $thumbSource = 'upload';
        try {
            $key = $files['key_file'] ?? null;
            if ($kind === 'worksheet' && $key && ($key['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $newKey = self::storeFile($key, 'answer key');
            }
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
            self::remove($newKey['file_path'] ?? null);
            self::remove($newThumb);
            throw $e;
        }
        if ($newFile) {
            $data += $newFile;
        }
        // The old key goes when a new one comes, when asked, or when it is no longer a worksheet.
        $dropKey = $old && !empty($old['key_file_path']) && ($newKey || $kind !== 'worksheet' || !empty($in['remove_key']));
        if ($newKey) {
            $data += ['key_file_path' => $newKey['file_path'], 'key_file_name' => $newKey['file_name'], 'key_file_ext' => $newKey['file_ext'], 'key_file_bytes' => $newKey['file_bytes']];
        } elseif ($dropKey) {
            $data += ['key_file_path' => null, 'key_file_name' => null, 'key_file_ext' => null, 'key_file_bytes' => null];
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
            self::remove($newKey['file_path'] ?? null);
            self::remove($newThumb);
            throw $e;
        }
        if ($old && $newFile) {
            self::remove($old['file_path']);
        }
        if ($dropKey) {
            self::remove($old['key_file_path']);
        }
        if ($old && array_key_exists('thumb_path', $data)) {
            self::remove($old['thumb_path']);
        }
        return $id;
    }

    /**
     * The chapter and subject a file goes in, checked. Nothing sent on an
     * edit keeps where it is (when that still suits its kind).
     */
    private static function placeFields(array $in, string $kind, ?array $old): array
    {
        if (isset($in['place'])) {
            $in = self::parsePlace((string)$in['place']) + $in;
        } elseif ($old && !isset($in['note_chapter_id']) && !isset($in['category_id'])) {
            $in = ['note_chapter_id' => (int)$old['note_chapter_id'], 'category_id' => (int)$old['category_id']];
        }
        $chapter = (int)($in['note_chapter_id'] ?? 0);
        $subject = (int)($in['category_id'] ?? 0);
        if ($chapter > 0) {
            $subject = (int)Db::value('SELECT category_id FROM note_chapters WHERE id = ?', [$chapter]);
            if (!$subject) {
                throw new RuntimeException('Choose the chapter this file belongs to.');
            }
            return ['note_chapter_id' => $chapter, 'category_id' => $subject];
        }
        if ($subject > 0 && !in_array($kind, self::NO_CHAPTER, true)) {
            throw new RuntimeException('A ' . strtolower(self::KINDS[$kind]) . ' goes in a chapter. Choose one; only a syllabus or a reference may sit on the subject alone.');
        }
        if ($subject <= 0 || !Db::value('SELECT 1 FROM note_categories WHERE id = ?', [$subject])) {
            throw new RuntimeException('Choose where this file goes: a chapter, or for a syllabus or reference the whole subject.');
        }
        return ['note_chapter_id' => null, 'category_id' => $subject];
    }

    /**
     * Batch, release time, and (when the caller says) status and uploader,
     * checked. A field not sent keeps its value on an edit. The staff form
     * sends no batch since 090 (a class names its batches); a teacher's
     * upload still does.
     */
    private static function materialFields(array $in, ?array $old): array
    {
        $out = [];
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
        if (!self::treeReady()) {
            return [];
        }
        return Db::all('SELECT ' . self::COLS_SQL . ", b.name AS batch_name, COALESCE(NULLIF(u.display_name, ''), u.username) AS uploader" . self::JOIN_SQL . "
                LEFT JOIN batches b ON b.id = n.batch_id LEFT JOIN admin_users u ON u.id = n.uploaded_by_id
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
        if (!self::treeReady()) {
            return [];
        }
        return Db::all('SELECT ' . self::COLS_SQL . ', b.name AS batch_name' . self::JOIN_SQL . '
                          LEFT JOIN batches b ON b.id = n.batch_id WHERE n.uploaded_by_id = ? ORDER BY n.created_at DESC LIMIT 200', [$staffId]);
    }

    public static function delete(int $id): void
    {
        $n = Db::one('SELECT file_path, key_file_path, thumb_path FROM notes WHERE id = ?', [$id]);
        if (!$n) {
            return;
        }
        Db::run('DELETE FROM notes WHERE id = ?', [$id]);
        self::remove($n['file_path']);
        self::remove($n['key_file_path']);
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

    /** A file with its subject and class, and its chapter when it has one (n, c, s, h). */
    private const JOIN_SQL = ' FROM notes n
                  JOIN note_categories c ON c.id = n.category_id
                  JOIN note_sections s ON s.id = c.section_id
                  LEFT JOIN note_chapters h ON h.id = n.note_chapter_id ';
    private const COLS_SQL = 'n.*, h.name AS chapter_name, h.sort_order AS chapter_sort, c.name AS subject_name, c.colour, s.id AS class_id, s.name AS class_name';

    /** The classes kept for one of the student's batches, to open on first. */
    public static function myClasses(): array
    {
        if (!self::treeReady()) {
            return [];
        }
        return array_map('intval', array_column(Db::all('SELECT DISTINCT section_id FROM note_class_batches WHERE batch_id IN ('
            . implode(',', array_map('intval', self::myBatches())) . ')'), 'section_id'));
    }

    /** SQL true when class s is for everyone, or for one of the student's batches. */
    private static function classOpenSql(): string
    {
        $mine = implode(',', array_map('intval', self::myBatches()));
        return '(NOT EXISTS (SELECT 1 FROM note_class_batches x WHERE x.section_id = s.id)'
            . ' OR EXISTS (SELECT 1 FROM note_class_batches x WHERE x.section_id = s.id AND x.batch_id IN (' . $mine . ')))';
    }

    // ---- teacher users (migration 083, decision F83) --------------------------------------

    /**
     * SQL true for a note a teacher user may read: on, with every folder
     * above it, approved, its time come, for everyone: never a batch's file
     * nor a class kept for batches (090); in the classes their products give
     * ([] every class). Never read from the student session, so a browser
     * signed in as both sees no batch's file.
     */
    private static function tutorSql(array $sections): string
    {
        $sql = self::FOLDERS_ON . " AND n.status = 'published' AND (n.opens_at IS NULL OR n.opens_at <= NOW()) AND n.batch_id IS NULL"
            . ' AND NOT EXISTS (SELECT 1 FROM note_class_batches x WHERE x.section_id = s.id)';
        $ids = array_values(array_filter(array_map('intval', $sections)));
        return $sql . ($ids ? ' AND s.id IN (' . implode(',', $ids) . ')' : '');
    }

    /**
     * What a teacher user can browse: classes > subjects > chapters with
     * notes for them; a subject's files without a chapter are its "loose".
     */
    public static function tutorLibrary(array $sections): array
    {
        if (!self::treeReady()) {
            return [];
        }
        return self::nest(Db::all(
            'SELECT s.id AS sid, s.name AS sname, c.id AS cid, c.name AS cname, c.colour, h.id AS hid, h.name AS hname, COUNT(n.id) AS notes' . self::JOIN_SQL . '
              WHERE ' . self::tutorSql($sections) . '
              GROUP BY s.id, c.id, h.id
              ORDER BY s.sort_order, s.name, c.sort_order, c.name, h.sort_order, h.name'
        ));
    }

    /** The notes of one chapter a teacher user may read, in their order. */
    public static function tutorChapter(int $chapterId, array $sections): array
    {
        return Db::all('SELECT ' . self::COLS_SQL . self::JOIN_SQL . ' WHERE ' . self::tutorSql($sections) . ' AND h.id = ? ORDER BY n.sort_order, n.title', [$chapterId]);
    }

    /** A subject's files without a chapter that a teacher user may read. */
    public static function tutorLoose(int $subjectId, array $sections): array
    {
        return Db::all('SELECT ' . self::COLS_SQL . self::JOIN_SQL . ' WHERE ' . self::tutorSql($sections) . ' AND c.id = ? AND n.note_chapter_id IS NULL ORDER BY n.sort_order, n.title', [$subjectId]);
    }

    /** Whether a teacher user with these sections may read this note (Notes::find() row). */
    public static function tutorMayRead(array $note, array $sections): bool
    {
        return (bool)Db::value('SELECT 1' . self::JOIN_SQL . ' WHERE n.id = ? AND ' . self::tutorSql($sections), [(int)$note['id']]);
    }

    /**
     * Grouped rows (sid, sname, cid, cname, colour, hid, hname, notes) as
     * classes > subjects > chapters; a row without a chapter adds to the
     * subject's loose count.
     */
    private static function nest(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $sid = (int)$r['sid'];
            $cid = (int)$r['cid'];
            $n = (int)$r['notes'];
            $out[$sid] ??= ['id' => $sid, 'name' => $r['sname'], 'notes' => 0, 'subjects' => []];
            $out[$sid]['subjects'][$cid] ??= ['id' => $cid, 'name' => $r['cname'], 'colour' => $r['colour'], 'notes' => 0, 'loose' => 0, 'chapters' => []];
            if ($r['hid'] === null) {
                $out[$sid]['subjects'][$cid]['loose'] += $n;
            } else {
                $out[$sid]['subjects'][$cid]['chapters'][(int)$r['hid']] = ['id' => (int)$r['hid'], 'name' => $r['hname'], 'notes' => $n, 'bank' => (int)($r['bank'] ?? 0)];
            }
            $out[$sid]['subjects'][$cid]['notes'] += $n;
            $out[$sid]['notes'] += $n;
        }
        return $out;
    }

    /**
     * What a student can browse on a page: classes > subjects > chapters
     * that hold at least one open file of its kinds, with their counts.
     */
    public static function library(string $page = 'notes'): array
    {
        if (!self::treeReady()) {
            return [];
        }
        return self::nest(Db::all(
            'SELECT s.id AS sid, s.name AS sname, c.id AS cid, c.name AS cname, c.colour, h.id AS hid, h.name AS hname, h.chapter_id AS bank,
                    COUNT(n.id) AS notes' . self::JOIN_SQL . '
              WHERE ' . self::openSql($page) . '
              GROUP BY s.id, c.id, h.id
              ORDER BY s.sort_order, s.name, c.sort_order, c.name, h.sort_order, h.name'
        ));
    }

    /** One open chapter with its subject and class, or null. */
    public static function openChapter(int $id): ?array
    {
        if (!self::treeReady()) {
            return null;
        }
        return Db::one(
            'SELECT h.id, h.name, h.chapter_id, c.id AS subject_id, c.name AS subject_name, c.colour, s.id AS class_id, s.name AS class_name
               FROM note_chapters h JOIN note_categories c ON c.id = h.category_id JOIN note_sections s ON s.id = c.section_id
              WHERE h.id = ? AND h.is_active = 1 AND c.is_active = 1 AND s.is_active = 1 AND ' . self::classOpenSql(),
            [$id]
        ) ?: null;
    }

    /** One open subject with its class, or null. */
    public static function openSubject(int $id): ?array
    {
        if (!self::treeReady()) {
            return null;
        }
        return Db::one(
            'SELECT c.id, c.name, c.colour, s.id AS class_id, s.name AS class_name
               FROM note_categories c JOIN note_sections s ON s.id = c.section_id
              WHERE c.id = ? AND c.is_active = 1 AND s.is_active = 1 AND ' . self::classOpenSql(),
            [$id]
        ) ?: null;
    }

    /**
     * The notes chapters joined to these question-bank chapters that hold
     * open notes, for the result page's "Read the notes". Only chapters
     * linked before 090: the library is apart from the bank since.
     *
     * @param int[] $bankIds
     * @return array<int, array{id:int, name:string, notes:int}> by bank chapter id
     */
    public static function forBankChapters(array $bankIds): array
    {
        $bankIds = array_values(array_unique(array_filter(array_map('intval', $bankIds))));
        if (!$bankIds || !self::enabled() || !self::treeReady()) {
            return [];
        }
        $out = [];
        foreach (Db::all(
            'SELECT h.chapter_id AS bank, h.id, h.name, COUNT(n.id) AS notes' . self::JOIN_SQL . '
              WHERE ' . self::openSql('notes') . ' AND h.chapter_id IN (' . implode(',', array_fill(0, count($bankIds), '?')) . ')
              GROUP BY h.id ORDER BY s.sort_order, c.sort_order, h.sort_order',
            $bankIds
        ) as $r) {
            // A bank chapter filed under two subjects: the first is enough.
            $out[(int)$r['bank']] ??= ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'notes' => (int)$r['notes']];
        }
        return $out;
    }

    /** The open files of one chapter on a page, in their order. */
    public static function inChapter(int $chapterId, string $page = 'notes'): array
    {
        return Db::all('SELECT ' . self::COLS_SQL . self::JOIN_SQL . ' WHERE ' . self::openSql($page) . ' AND h.id = ? ORDER BY n.sort_order, n.title', [$chapterId]);
    }

    /** Every open file of one subject on a page (the subject's own first, then by chapter). */
    public static function inSubject(int $subjectId, string $page): array
    {
        return Db::all('SELECT ' . self::COLS_SQL . self::JOIN_SQL . ' WHERE ' . self::openSql($page) . ' AND c.id = ?
                         ORDER BY h.id IS NOT NULL, h.sort_order, h.name, n.sort_order, n.title', [$subjectId]);
    }

    /** Open files on a page whose title, description or chapter has the words, at most 60. */
    public static function openSearch(string $q, string $page = 'notes'): array
    {
        if (!self::treeReady()) {
            return [];
        }
        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
        return Db::all(
            'SELECT ' . self::COLS_SQL . self::JOIN_SQL . ' WHERE ' . self::openSql($page) . '
                AND (n.title LIKE ? OR n.description LIKE ? OR h.name LIKE ? OR c.name LIKE ?)
              ORDER BY s.sort_order, c.sort_order, h.sort_order, n.sort_order, n.title LIMIT 60',
            [$like, $like, $like, $like]
        );
    }

    /**
     * Files uploaded in [$from, $until) that are open to someone, oldest
     * first, for the day's email, each with `class_batches` (the batches its
     * class is kept for, [] for everyone). Who may see each is decided per
     * student with openToBatches(): the cron job has no student session.
     */
    public static function addedBetween(string $from, string $until): array
    {
        if (!self::treeReady()) {
            return [];
        }
        $rows = Db::all('SELECT ' . self::COLS_SQL . ', (SELECT GROUP_CONCAT(x.batch_id) FROM note_class_batches x WHERE x.section_id = s.id) AS class_batch_list'
            . self::JOIN_SQL . ' WHERE ' . self::FOLDERS_ON
            . " AND n.status = 'published' AND (n.opens_at IS NULL OR n.opens_at <= NOW())
                AND n.created_at >= ? AND n.created_at < ?
              ORDER BY n.created_at, n.id", [$from, $until]);
        foreach ($rows as &$r) {
            $r['class_batches'] = array_values(array_filter(array_map('intval', explode(',', (string)$r['class_batch_list']))));
            unset($r['class_batch_list']);
        }
        unset($r);
        return $rows;
    }

    /**
     * Whether a row of addedBetween() is open to a student in these
     * batches: the same batch rules as openSql(), for a student the request
     * is not about.
     */
    public static function openToBatches(array $file, array $batchIds): bool
    {
        $mine = array_map('intval', $batchIds);
        if ($file['batch_id'] !== null && !in_array((int)$file['batch_id'], $mine, true)) {
            return false;
        }
        $class = $file['class_batches'] ?? [];
        return !$class || array_intersect($class, $mine);
    }

    /** The files of a page a student opened last, newest first, still open. */
    public static function recent(int $studentId, string $page = 'notes', int $limit = 4): array
    {
        if (!self::treeReady()) {
            return [];
        }
        return Db::all(
            'SELECT ' . self::COLS_SQL . ', v.viewed_at' . self::JOIN_SQL . ' JOIN note_views v ON v.note_id = n.id
              WHERE ' . self::openSql($page) . ' AND v.student_id = ?
              ORDER BY v.viewed_at DESC LIMIT ' . max(1, $limit),
            [$studentId]
        );
    }

    /** How many files a student may open now, for the dashboard and public pages. */
    public static function openCount(): int
    {
        return array_sum(self::pageCounts());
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
    private static function storeFile(array $file, string $fallback = 'notes'): array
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
        $base = trim(mb_substr($base, 0, 120)) ?: $fallback;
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
