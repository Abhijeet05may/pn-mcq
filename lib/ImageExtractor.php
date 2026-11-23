<?php

/**
 * Pulls embedded pictures out of a .docx into uploads/temp/.
 *
 * Files land in staging first and only move into their real folder
 * when the import is confirmed, so an abandoned preview leaves nothing
 * behind.
 *
 * EMF and WMF are extracted but flagged: no browser draws them.
 * Imagick converts them when the extension is present; it is not
 * installed here, so in practice they arrive flagged and a PNG is
 * dropped in from the preview screen.
 */

declare(strict_types=1);

final class ImageExtractor
{
    private const REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /** Where a promoted file is allowed to land. */
    private const SUBDIRS = ['questions', 'solutions', 'options', 'passages'];

    private array $rels = [];
    private string $stageDir;

    public function __construct(private ZipArchive $zip, string $stageToken)
    {
        $this->stageDir = UPLOAD_DIR . '/temp/' . basename($stageToken);
        if (
            !is_dir($this->stageDir)
            && !@mkdir($this->stageDir, 0755, true)
            && !is_dir($this->stageDir)
        ) {
            throw new RuntimeException('Cannot create the staging folder.');
        }
        $this->loadRelationships();
    }

    /** r:embed id -> the media file it points at. */
    private function loadRelationships(): void
    {
        $xml = $this->zip->getFromName('word/_rels/document.xml.rels');
        if ($xml === false) {
            return;
        }
        $doc = new DOMDocument();
        if (!@$doc->loadXML($xml)) {
            return;
        }
        foreach ($doc->getElementsByTagNameNS(self::REL_NS, 'Relationship') as $rel) {
            /** @var DOMElement $rel */
            $this->rels[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
        }
    }

    /**
     * Extract the picture referenced by an embed id.
     *
     * @return array{path:string,note:?string}|null
     *         path is relative to the app root; null when the image
     *         could not be used at all.
     */
    public function extract(string $embedId): ?array
    {
        $target = $this->rels[$embedId] ?? null;
        if ($target === null) {
            return null;
        }

        // Reading from a closed archive is fatal in PHP 8 rather than
        // merely empty, so check before touching it.
        if (!$this->isOpen()) {
            return null;
        }

        // Targets are relative to word/, and may contain ../
        $inZip = 'word/' . ltrim($target, '/');
        $inZip = preg_replace('#/\./#', '/', $inZip);
        while (str_contains($inZip, '/../')) {
            $inZip = preg_replace('#[^/]+/\.\./#', '', $inZip, 1);
        }

        $data = $this->zip->getFromName($inZip);
        if ($data === false || $data === '') {
            return null;
        }

        $ext  = strtolower(pathinfo($inZip, PATHINFO_EXTENSION));
        $note = null;

        if (in_array($ext, ['emf', 'wmf'], true)) {
            // Held before the conversion, because $ext is about to
            // change and the message is about what this used to be.
            $original  = strtoupper($ext);
            $converted = $this->toPng($data);
            // Where Imagick cannot read EMF (the live server, the
            // question checker), the drawing is replayed as SVG.
            $svg = $converted === null && $ext === 'emf' ? EmfToSvg::convert($data) : null;
            $svg = $svg !== null ? SvgSanitizer::clean($svg) : null;

            if ($converted !== null) {
                $data = $converted;
                $ext  = 'png';
                $note = 'Converted from ' . $original . '.';
            } elseif ($svg !== null) {
                $data = $svg;
                $ext  = 'svg';
                $note = 'Converted from ' . $original . ' as a vector drawing. Check it against the Word file.';
            } else {
                $note = 'This is a ' . $original . ' drawing, which browsers '
                    . 'cannot display. Drop a PNG in below to replace it.';
            }
        } elseif (!in_array($ext, ALLOWED_IMAGE_EXT, true)) {
            return null;
        }

        $name = bin2hex(random_bytes(8)) . '.' . $ext;
        if (@file_put_contents($this->stageDir . '/' . $name, $data) === false) {
            return null;
        }

        return [
            'path' => 'uploads/temp/' . basename($this->stageDir) . '/' . $name,
            'note' => $note,
        ];
    }

    /** False once the archive has been closed. */
    private function isOpen(): bool
    {
        try {
            return $this->zip->numFiles > 0;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Off makes this machine behave like one without Imagick, so the
     * EMF-to-SVG path can be tested here (tools/test_emf_svg.php).
     */
    public static bool $useImagick = true;

    /**
     * A file a browser can draw: a real bitmap, or an SVG that passes
     * SvgSanitizer. getimagesize() alone says no to every SVG.
     */
    public static function isDrawable(string $abs): bool
    {
        if (!is_file($abs)) {
            return false;
        }
        if (strtolower(pathinfo($abs, PATHINFO_EXTENSION)) === 'svg') {
            $svg = file_get_contents($abs);
            return $svg !== false && SvgSanitizer::clean($svg) !== null;
        }
        return @getimagesize($abs) !== false;
    }

    /**
     * An already cleaned SVG (an Excel cell's) into this import's staging,
     * named as extract() names a picture, so promote() moves it like one.
     */
    public static function stageSvg(string $stageToken, string $cleanSvg): ?string
    {
        $dir = UPLOAD_DIR . '/temp/' . basename($stageToken);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }
        $name = bin2hex(random_bytes(8)) . '.svg';
        if (@file_put_contents($dir . '/' . $name, $cleanSvg) === false) {
            return null;
        }
        return 'uploads/temp/' . basename($stageToken) . '/' . $name;
    }

    /**
     * A picture the browser drew (a PDF page, a figure cut from one) into
     * this import's staging, by our own name, its type from its content:
     * PNG or JPEG only (rule 8).
     *
     * @throws RuntimeException with a message safe to show
     */
    public static function stageBytes(string $stageToken, string $bytes, int $maxBytes = 4194304): string
    {
        if ($bytes === '' || strlen($bytes) > $maxBytes) {
            throw new RuntimeException('That picture is empty or larger than ' . (int)round($maxBytes / 1048576) . ' MB.');
        }
        $info = @getimagesizefromstring($bytes);
        $ext = match ($info[2] ?? 0) {
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_JPEG => 'jpg',
            default        => throw new RuntimeException('Only a PNG or JPEG picture is taken here.'),
        };
        $dir = UPLOAD_DIR . '/temp/' . basename($stageToken);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('The picture could not be kept.');
        }
        $name = bin2hex(random_bytes(8)) . '.' . $ext;
        if (@file_put_contents($dir . '/' . $name, $bytes) === false) {
            throw new RuntimeException('The picture could not be kept.');
        }
        return 'uploads/temp/' . basename($stageToken) . '/' . $name;
    }

    /** Best-effort vector conversion. Null when Imagick is absent. */
    private function toPng(string $data): ?string
    {
        if (!self::$useImagick || !extension_loaded('imagick')) {
            return null;
        }
        try {
            $im = new Imagick();
            $im->setResolution(150, 150);
            $im->readImageBlob($data);
            $im->setImageFormat('png');
            $out = $im->getImageBlob();
            $im->clear();
            return $out;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Move a staged file into its final home.
     * Returns the stored path, or null when the move failed.
     */
    public static function promote(string $stagedPath, string $subdir): ?string
    {
        if (!in_array($subdir, self::SUBDIRS, true)) {
            return null;
        }

        $rel = ltrim($stagedPath, '/');
        if (!str_starts_with($rel, 'uploads/temp/') || str_contains($rel, '..')) {
            return null;
        }

        $src = APP_ROOT . '/' . $rel;
        if (!is_file($src)) {
            return null;
        }

        $dir = UPLOAD_DIR . '/' . $subdir;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }

        $name = date('Ymd') . '_' . basename($src);
        if (!@rename($src, "$dir/$name")) {
            error_log(sprintf(
                'ImageExtractor::promote failed: %s -> %s (exists: %s, writable: %s)',
                $src, "$dir/$name",
                is_file($src) ? 'yes' : 'NO',
                is_writable($dir) ? 'yes' : 'no'
            ));
            return null;
        }
        return "uploads/$subdir/$name";
    }

    /**
     * Move the pictures behind [[img:...]] markers in a text out of this
     * import's staging and point the markers at their new home.
     *
     * Only a file in this import's own staging folder, with a name this
     * class made, is moved: the text arrives back from the browser, and
     * a path it names is otherwise not trusted (rule 9). A marker for a
     * picture already in the bank is left alone. One that cannot be
     * moved is taken out and $lost is set.
     *
     * @param array<string,string> $moved staged path => final path, shared
     *        across calls so the same picture used twice moves once
     */
    public static function promoteMarkers(string $text, string $stageToken, string $subdir, bool &$lost, array &$moved): string
    {
        $prefix = 'uploads/temp/' . basename($stageToken) . '/';
        return preg_replace_callback(RichText::IMG_RE, static function (array $m) use ($prefix, $subdir, &$lost, &$moved): string {
            $path = $m[1];
            $w = isset($m[2]) && $m[2] !== '' ? '|w=' . (int)$m[2] : '';
            if (!str_starts_with($path, 'uploads/temp/')) {
                return $m[0];
            }
            if (isset($moved[$path])) {
                return '[[img:' . $moved[$path] . $w . ']]';
            }
            $name = substr($path, strlen($prefix));
            if (!str_starts_with($path, $prefix) || !preg_match('/^[a-f0-9]{16}\.(?:png|jpe?g|gif|webp|svg)$/', $name)
                || !self::isDrawable(APP_ROOT . '/' . $path)) {
                $lost = true;
                return '';
            }
            $final = self::promote($path, $subdir);
            if ($final === null) {
                $lost = true;
                return '';
            }
            $moved[$path] = $final;
            return '[[img:' . $final . $w . ']]';
        }, $text) ?? $text;
    }

    /**
     * Take a file the teacher uploaded on the preview screen and put it
     * into staging in place of one that cannot be displayed.
     *
     * The extension comes from the file's own content, never from the
     * submitted name — the same rule as every other upload.
     */
    public static function replaceStaged(string $stageToken, array $file, ?string $oldStagedPath = null): ?string
    {
        if (empty($file['name']) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
            return null;
        }
        if (filesize($file['tmp_name']) > MAX_IMAGE_BYTES) {
            throw new RuntimeException('That image is larger than 3 MB.');
        }

        $info = @getimagesize($file['tmp_name']);
        if ($info === false) {
            throw new RuntimeException('That file is not a readable image.');
        }
        $ext = match ($info[2]) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_GIF  => 'gif',
            IMAGETYPE_WEBP => 'webp',
            default => throw new RuntimeException(
                'Only JPG, PNG, GIF and WEBP images are accepted.'
            ),
        };

        $stageDir = UPLOAD_DIR . '/temp/' . basename($stageToken);
        if (!is_dir($stageDir)) {
            @mkdir($stageDir, 0755, true);
        }

        $name = bin2hex(random_bytes(8)) . '.' . $ext;
        if (!@move_uploaded_file($file['tmp_name'], $stageDir . '/' . $name)) {
            return null;
        }

        // The drawing being replaced is of no further use, and leaving
        // it would be promoted by nothing and cleaned up by nothing.
        if ($oldStagedPath !== null) {
            $old = ltrim($oldStagedPath, '/');
            if (str_starts_with($old, 'uploads/temp/') && !str_contains($old, '..')) {
                @unlink(APP_ROOT . '/' . $old);
            }
        }

        return 'uploads/temp/' . basename($stageToken) . '/' . $name;
    }

    /** Throw away everything staged under one token. */
    public static function discard(string $stageToken): void
    {
        $dir = UPLOAD_DIR . '/temp/' . basename($stageToken);
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }

    /** Sweep staging folders older than a day, in case a run was abandoned. */
    public static function sweepOld(int $olderThanSeconds = 86400): void
    {
        foreach (glob(UPLOAD_DIR . '/temp/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) < time() - $olderThanSeconds) {
                self::discard(basename($dir));
            }
        }
    }
}
