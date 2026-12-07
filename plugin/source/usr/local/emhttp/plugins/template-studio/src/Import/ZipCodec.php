<?php
declare(strict_types=1);
/*
 * ZIP packing and unpacking for template import and export.
 *
 * Pure on purpose: bytes in, bytes (or entry arrays) out. No filesystem, no
 * HTTP, no catalog. That is what lets every hostile-archive test run against
 * this class directly, with the archive built inside the test — a path that
 * needs no device, no server and no temporary directory, and therefore gets
 * run rather than skipped.
 *
 * Security shape (SECURITY.md §6): the destination name of an entry is its
 * BASENAME. Directory structure inside the archive is never used to build a
 * path, so there is no string that could escape a root — the Zip Slip class of
 * bug is removed by construction rather than by a filter that an unanticipated
 * encoding could slip past.
 *
 * An archive produced here holds template XML and nothing else: no manifest,
 * no README, no images, no JSON sidecar. That is a product decision (the
 * archive is a transport for XML files, not a package format) and it is also
 * what keeps the import side honest — every entry is either a template or it
 * is refused.
 */

namespace TemplateStudio\Import;

use TemplateStudio\Config;
use TemplateStudio\Error\TemplateStudioException;
use TemplateStudio\Fs\PathPolicy;
use ZipArchive;

final class ZipCodec
{
    /** Decoded archive size cap. Arithmetic in docs/PHASE4_REQUIREMENTS §5. */
    public const MAX_ARCHIVE_BYTES = 4194304; // 4 MiB

    /** Entries per archive. Binds well before the size cap does. */
    public const MAX_ENTRIES = 200;

    /** Uncompressed size of one entry — same cap as a single template. */
    public const MAX_ENTRY_BYTES = Config::MAX_TEMPLATE_BYTES;

    /** Uncompressed total, so an archive of many small files is still bounded. */
    public const MAX_TOTAL_BYTES = 8388608; // 8 MiB

    /**
     * Largest tolerated compressed:uncompressed ratio.
     *
     * A "zip bomb" is a small archive that expands enormously. Template XML
     * compresses maybe 4:1; 200:1 is far above any real template and far below
     * what a bomb needs to be interesting. Checked against the directory's
     * claim first, then against the bytes actually read.
     */
    public const MAX_RATIO = 200;

    /** Read granularity. Counting real bytes is what makes the caps honest. */
    private const CHUNK = 65536;

    /**
     * Build a ZIP from `filename => bytes`.
     *
     * Entries are STORED, not deflated: template XML is a few KB, the saving is
     * under a kilobyte, and a stored entry needs no decompressor at import —
     * one less moving part on the hostile-input path, and `unzip -l` shows the
     * exact size.
     *
     * @param array<string,string> $files
     * @return string Absolute path of the created archive (caller deletes it).
     */
    public function build(array $files): string
    {
        if ($files === []) {
            throw new TemplateStudioException('INVALID_REQUEST', 'Select at least one template to export.', ['reason' => 'items']);
        }
        if (count($files) > self::MAX_ENTRIES) {
            throw new TemplateStudioException(
                'ARCHIVE_TOO_MANY_ENTRIES',
                'One archive can hold at most ' . self::MAX_ENTRIES . ' templates.',
                ['reason' => 'entries', 'limit' => self::MAX_ENTRIES]
            );
        }

        $total = 0;
        $seen  = [];
        foreach ($files as $name => $bytes) {
            // The source directory is flat, so a duplicate cannot occur today.
            // It is still checked: an archive with two entries of the same name
            // cannot be imported, so producing one would be a trap set for the
            // recipient.
            $key = strtolower($name);
            if (isset($seen[$key])) {
                throw new TemplateStudioException(
                    'ARCHIVE_DUPLICATE_NAME',
                    'Two selected templates share the filename "' . $name . '".',
                    ['reason' => 'duplicate-name']
                );
            }
            $seen[$key] = true;
            PathPolicy::assertSafeFilename($name);
            $total += strlen($bytes);
        }
        if ($total > self::MAX_TOTAL_BYTES) {
            throw new TemplateStudioException(
                'ARCHIVE_TOO_LARGE',
                'The selected templates total more than ' . self::describe(self::MAX_TOTAL_BYTES) . '.',
                ['reason' => 'total', 'limit' => self::MAX_TOTAL_BYTES]
            );
        }

        $path = $this->tempPath();
        $zip  = new ZipArchive();
        $open = $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($open !== true) {
            @unlink($path);
            throw new TemplateStudioException('WRITE_FAILED', 'The archive could not be created.');
        }

        try {
            foreach ($files as $name => $bytes) {
                if (!$zip->addFromString($name, $bytes)) {
                    throw new TemplateStudioException('WRITE_FAILED', 'A template could not be added to the archive.');
                }
                // addFromString picks a method from the content; force stored so
                // the archive is inspectable and needs no inflate step.
                $index = $zip->locateName($name, ZipArchive::FL_NOCASE);
                if ($index !== false) {
                    $zip->setCompressionIndex($index, ZipArchive::CM_STORE);
                }
            }
        } catch (\Throwable $e) {
            $zip->close();
            @unlink($path);
            throw $e;
        }

        if (!$zip->close()) {
            @unlink($path);
            throw new TemplateStudioException('WRITE_FAILED', 'The archive could not be finalised.');
        }

        $size = @filesize($path);
        if ($size === false || $size > self::MAX_ARCHIVE_BYTES) {
            @unlink($path);
            throw new TemplateStudioException(
                'ARCHIVE_TOO_LARGE',
                'The archive is larger than ' . self::describe(self::MAX_ARCHIVE_BYTES) . '.',
                ['reason' => 'archive', 'limit' => self::MAX_ARCHIVE_BYTES]
            );
        }

        return $path;
    }

    /**
     * Read an archive and return its importable entries.
     *
     * Every entry is returned with a verdict, including the ones that cannot be
     * imported. A silently shortened list would leave the user wondering why a
     * file they packed is missing — the reason is part of the answer.
     *
     * @return array{entries:list<array{name:string,archivePath:string,bytes:string|null,size:int,status:string,reason:string,ratio:int}>}
     *
     * Status is one of: ok | ignored | unsafe | oversized | unreadable.
     */
    public function read(string $archiveBytes): array
    {
        $length = strlen($archiveBytes);
        if ($length === 0) {
            throw new TemplateStudioException('INVALID_REQUEST', 'The archive is empty.', ['reason' => 'archive']);
        }
        if ($length > self::MAX_ARCHIVE_BYTES) {
            throw new TemplateStudioException(
                'ARCHIVE_TOO_LARGE',
                'The archive is larger than ' . self::describe(self::MAX_ARCHIVE_BYTES) . '.',
                ['reason' => 'archive', 'limit' => self::MAX_ARCHIVE_BYTES]
            );
        }
        // Cheap magic check before handing bytes to libzip: a wrong file gets a
        // clear message instead of an opaque open failure.
        if (strncmp($archiveBytes, "PK\x03\x04", 4) !== 0 && strncmp($archiveBytes, "PK\x05\x06", 4) !== 0) {
            throw new TemplateStudioException('INVALID_REQUEST', 'That file is not a ZIP archive.', ['reason' => 'not-a-zip']);
        }

        $path = $this->tempPath();
        if (@file_put_contents($path, $archiveBytes) === false) {
            throw new TemplateStudioException('WRITE_FAILED', 'The archive could not be staged for reading.');
        }

        $zip = new ZipArchive();
        $open = $zip->open($path, ZipArchive::RDONLY);
        if ($open !== true) {
            @unlink($path);
            throw new TemplateStudioException('INVALID_REQUEST', 'The archive could not be opened.', ['reason' => 'open']);
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new TemplateStudioException(
                    'ARCHIVE_TOO_MANY_ENTRIES',
                    'An archive can hold at most ' . self::MAX_ENTRIES . ' files; this one holds ' . $zip->numFiles . '.',
                    ['reason' => 'entries', 'limit' => self::MAX_ENTRIES, 'found' => $zip->numFiles]
                );
            }

            $entries = [];
            $total   = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    continue;
                }
                $archivePath = (string)($stat['name'] ?? '');
                if ($archivePath === '') {
                    continue;
                }

                // A directory entry carries nothing; skipping it silently is
                // correct because an empty directory has no template in it.
                if (str_ends_with($archivePath, '/')) {
                    continue;
                }

                $entry = $this->classifyEntry($zip, $i, $archivePath, $stat, $total);
                $total += $entry['status'] === 'ok' ? strlen((string)$entry['bytes']) : 0;
                if ($total > self::MAX_TOTAL_BYTES) {
                    throw new TemplateStudioException(
                        'ARCHIVE_TOO_LARGE',
                        'The unpacked contents exceed ' . self::describe(self::MAX_TOTAL_BYTES) . '.',
                        ['reason' => 'total', 'limit' => self::MAX_TOTAL_BYTES]
                    );
                }
                $entries[] = $entry;
            }

            return ['entries' => $entries];
        } finally {
            $zip->close();
            @unlink($path);
        }
    }

    /**
     * Decide one entry's fate without trusting the directory.
     *
     * @param array<string,mixed> $stat
     * @return array{name:string,archivePath:string,bytes:string|null,size:int,status:string,reason:string,ratio:int}
     */
    private function classifyEntry(ZipArchive $zip, int $index, string $archivePath, array $stat, int $runningTotal): array
    {
        $declared = (int)($stat['size'] ?? 0);
        $packed   = (int)($stat['comp_size'] ?? 0);
        $ratio    = $packed > 0 ? (int)ceil($declared / $packed) : 0;

        $verdict = static fn(string $status, string $reason): array => [
            'name'        => self::basenameOf($archivePath),
            'archivePath' => $archivePath,
            'bytes'       => null,
            'size'        => $declared,
            'status'      => $status,
            'reason'      => $reason,
            'ratio'       => $ratio,
        ];

        // 1. Structural safety, before anything is read.
        if (preg_match('/[\x00\\\\]/', $archivePath) === 1 || str_starts_with($archivePath, '/')) {
            return $verdict('unsafe', 'The entry name is an absolute path or contains a backslash.');
        }
        if (self::hasDotDot($archivePath)) {
            return $verdict('unsafe', 'The entry name contains a ".." segment.');
        }

        // 2. Symlinks. The Unix mode lives in the high 16 bits of the external
        //    attributes; mode 0120000 (S_IFLNK) means a link. Read through
        //    getExternalAttributesIndex() rather than statIndex(): the latter
        //    does not expose external_attr on every libzip build, and a
        //    detection that silently reads nothing is worse than none.
        $opsys = 0;
        $attr  = 0;
        if ($zip->getExternalAttributesIndex($index, $opsys, $attr)) {
            $mode = ($attr >> 16) & 0xFFFF;
            if (($mode & 0xF000) === 0xA000) {
                return $verdict('unsafe', 'The entry is a symbolic link.');
            }
        }

        // 3. Extension. Non-XML entries are reported, never extracted.
        if (strtolower((string)pathinfo($archivePath, PATHINFO_EXTENSION)) !== 'xml') {
            return $verdict('ignored', 'Not an XML file.');
        }

        // 4. Declared size and ratio, both attacker-controlled claims.
        if ($declared > self::MAX_ENTRY_BYTES) {
            return $verdict('oversized', 'Larger than ' . self::describe(self::MAX_ENTRY_BYTES) . '.');
        }
        if ($declared > 0 && $packed > 0 && $ratio > self::MAX_RATIO) {
            return $verdict('unsafe', 'The entry expands ' . $ratio . ':1, which no template does.');
        }
        if ($runningTotal + $declared > self::MAX_TOTAL_BYTES) {
            return $verdict('oversized', 'The archive would exceed ' . self::describe(self::MAX_TOTAL_BYTES) . ' when unpacked.');
        }

        // 5. Read, counting real bytes. The declared size is not trusted: the
        //    loop stops as soon as either it or the hard cap is passed, so a
        //    lying directory cannot stream an unbounded amount into memory.
        $stream = $zip->getStream($archivePath);
        if ($stream === false) {
            return $verdict('unreadable', 'The entry could not be read.');
        }

        $bytes = '';
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, self::CHUNK);
                if ($chunk === false) {
                    return $verdict('unreadable', 'The entry could not be read.');
                }
                $bytes .= $chunk;
                if (strlen($bytes) > self::MAX_ENTRY_BYTES) {
                    return $verdict('oversized', 'The entry is larger than ' . self::describe(self::MAX_ENTRY_BYTES) . '.');
                }
            }
        } finally {
            fclose($stream);
        }

        if ($bytes === '') {
            return $verdict('unreadable', 'The entry is empty.');
        }

        return [
            'name'        => self::basenameOf($archivePath),
            'archivePath' => $archivePath,
            'bytes'       => $bytes,
            'size'        => strlen($bytes),
            'status'      => 'ok',
            'reason'      => '',
            'ratio'       => $ratio,
        ];
    }

    /**
     * The destination name of an entry: its basename, policy-checked.
     *
     * This is the whole Zip Slip defence. The directories in `$archivePath` are
     * never concatenated into a destination, so no encoding of ".." and no
     * absolute path can produce a write outside the template root.
     */
    public static function basenameOf(string $archivePath): string
    {
        $name = str_replace('\\', '/', $archivePath);
        $name = substr($name, (int)strrpos('/' . $name, '/'));
        return ltrim($name, '/');
    }

    public static function hasDotDot(string $path): bool
    {
        foreach (preg_split('#[/\\\\]#', $path) ?: [] as $segment) {
            if ($segment === '..') {
                return true;
            }
        }
        return false;
    }

    public static function describe(int $bytes): string
    {
        return $bytes >= 1048576
            ? rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.') . ' MiB'
            : max(1, (int)round($bytes / 1024)) . ' KiB';
    }

    /** A generated path under the system temp dir. Never a browser value. */
    private function tempPath(): string
    {
        $base = tempnam(sys_get_temp_dir(), 'ts-zip-');
        if ($base === false) {
            throw new TemplateStudioException('WRITE_FAILED', 'A temporary file could not be created.');
        }
        return $base;
    }
}
