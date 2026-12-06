<?php

declare(strict_types=1);

namespace SWBackupIt\Restore\Web;

use SWBackupIt\Core\Exception\ArchiveException;
use SWBackupIt\Core\Support\AtomicFile;
use SWBackupIt\Core\Support\PathGuard;
use SWBackupIt\Core\Support\ResourceBudget;

/**
 * Extracts the `backups/` part of a recovery package into the backups directory of the wizard, in steps that fit a
 * request time budget. The caller keeps the returned position and continues with it in the next request.
 *
 * Only entries below `backups/<uuid>/` are written; names are validated with PathGuard, directories and symlink entries
 * are never created from the archive, and an existing file is only replaced by an entry of the same name. Whether the
 * extracted data is complete and intact is checked afterwards by the backup verification (SHA-256 against the manifest).
 */
final class ArchiveExtractor
{
    private const ENTRY = '#^backups/[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}/.+[^/]$#';
    private const CHUNK = 1_048_576;
    private const SYMLINK = 0120000;

    public function __construct(private readonly string $archive, private readonly string $backupsDirectory)
    {
    }

    /**
     * @return array{next: int, total: int, done: bool}
     */
    public function extract(int $next, ResourceBudget $budget): array
    {
        AtomicFile::ensureDirectory($this->backupsDirectory);
        $zip = new \ZipArchive();
        if ($zip->open($this->archive, \ZipArchive::RDONLY) !== true) {
            throw new ArchiveException('The archive cannot be opened.');
        }
        try {
            $total = $zip->numFiles;
            for (; $next < $total; $next++) {
                if ($budget->exhausted()) {
                    return ['next' => $next, 'total' => $total, 'done' => false];
                }
                $this->entry($zip, $next);
            }
        } finally {
            $zip->close();
        }

        return ['next' => $total, 'total' => $total, 'done' => true];
    }

    private function entry(\ZipArchive $zip, int $index): void
    {
        $name = (string) $zip->getNameIndex($index);
        if (preg_match(self::ENTRY, $name) !== 1) {
            return; // README, the bundled restore application and directory entries are not needed
        }
        $attributes = 0;
        $system = 0;
        if ($zip->getExternalAttributesIndex($index, $system, $attributes) && $system === \ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) === self::SYMLINK) {
            throw new ArchiveException('The archive contains a symbolic link.', ['entry' => $name]);
        }
        $relative = PathGuard::assertSafeRelative(substr($name, strlen('backups/')));
        $directory = dirname($relative);
        $current = $this->backupsDirectory;
        foreach (explode('/', $directory) as $segment) {
            $current = PathGuard::resolveBelow($current, $segment);
            if (!is_dir($current) && !mkdir($current, 0700) && !is_dir($current)) {
                throw new ArchiveException('A directory cannot be created.', ['entry' => $name]);
            }
        }
        $target = PathGuard::resolveBelow($this->backupsDirectory, $relative);
        $input = $zip->getStream($name);
        if ($input === false) {
            throw new ArchiveException('An archive entry cannot be read.', ['entry' => $name]);
        }
        $temporary = $target . '.part';
        $output = fopen($temporary, 'wb');
        if ($output === false) {
            fclose($input);
            throw new ArchiveException('An extracted file cannot be written.', ['entry' => $name]);
        }
        try {
            while (!feof($input)) {
                $data = fread($input, self::CHUNK);
                if ($data === false || ($data !== '' && fwrite($output, $data) !== strlen($data))) {
                    throw new ArchiveException('An extracted file cannot be written.', ['entry' => $name]);
                }
            }
            fflush($output);
        } finally {
            fclose($input);
            fclose($output);
        }
        if (!rename($temporary, $target)) {
            @unlink($temporary);
            throw new ArchiveException('An extracted file cannot be written.', ['entry' => $name]);
        }
    }
}
