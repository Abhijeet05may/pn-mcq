<?php

/**
 * Pulls embedded pictures out of a .docx into uploads/temp/.
 *
 * Files land in staging first and only move into uploads/questions/
 * when the import is confirmed, so an abandoned preview leaves nothing
 * behind in the real folders.
 *
 * EMF and WMF are extracted but flagged: browsers cannot display them.
 * Imagick converts them when the extension is present; otherwise the
 * preview says so and you drop a PNG in by hand.
 */

declare(strict_types=1);

final class ImageExtractor
{
    private const REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private array $rels = [];
    private string $stageDir;

    public function __construct(private ZipArchive $zip, string $stageToken)
    {
        $this->stageDir = UPLOAD_DIR . '/temp/' . $stageToken;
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
     * Returns [path, note] where path is relative to the app root, or
     * null when the image could not be used.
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
            $converted = $this->toPng($data);
            if ($converted !== null) {
                $data = $converted;
                $ext  = 'png';
                $note = 'converted from ' . strtoupper($ext);
            } else {
                $note = 'This is a ' . strtoupper($ext) . ' drawing, which '
                    . 'browsers cannot display. Replace it with a PNG '
                    . 'after importing.';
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

    /** Best-effort vector conversion. Null when Imagick is absent. */
    private function toPng(string $data): ?string
    {
        if (!extension_loaded('imagick')) {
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

    /** Move a staged file into its final home. */
    public static function promote(string $stagedPath, string $subdir): ?string
    {
        if (!in_array($subdir, ['questions', 'solutions', 'options'], true)) {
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
            return null;
        }
        return "uploads/$subdir/$name";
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
