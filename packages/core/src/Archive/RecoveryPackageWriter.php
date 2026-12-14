<?php

declare(strict_types=1);

namespace SWBackupIt\Core\Archive;

use DateTimeImmutable;
use SWBackupIt\Core\Exception\ArchiveException;
use SWBackupIt\Core\Support\AtomicFile;
use SWBackupIt\Core\Support\PathGuard;
use SWBackupIt\Core\Support\ResourceBudget;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/**
 * Streams a complete recovery package (PLAN.md §9.2 "single ZIP export", §22 "Disaster Recovery") into one ZIP64 archive:
 * the backup directory, the base backups of its chain and the standalone restore application, plus a README.
 *
 * write() streams the package straight to the given stream (HTTP download, CLI), never assembled in memory or in a temp copy.
 * writeFile() builds it as a file over several worker ticks and resumes after an interruption (see ResumableZipWriter).
 * Already compressed or encrypted artifacts are stored, text files are deflated. Only regular files are added; symlinks and
 * special files are skipped, so a package can never contain links pointing outside the packaged directories.
 */
final class RecoveryPackageWriter
{
    private const DEFLATE_EXTENSIONS = ['php', 'json', 'ndjson', 'js', 'css', 'txt', 'md', 'html'];

    /**
     * @param resource $output
     * @param array<string, string> $directories Archive prefix (e.g. "backups/<id>") => absolute directory, added recursively.
     * @return int Number of files in the package.
     */
    public function write($output, array $directories, string $readme): int
    {
        $zip = new ZipStream(sendHttpHeaders: false, outputStream: $output, enableZip64: true, defaultEnableZeroHeader: true);
        $count = 0;
        try {
            $zip->addFile(fileName: 'README.txt', data: $readme, compressionMethod: CompressionMethod::DEFLATE);
            foreach (array_slice(self::entries($directories, ''), 1) as $entry) {
                $this->addEntry($zip, $entry);
                $count++;
            }
            $zip->finish();
        } catch (ArchiveException $exception) {
            throw $exception;
        } catch (\Throwable $throwable) {
            throw new ArchiveException('Writing the recovery package failed.', [], false, $throwable);
        }

        return $count + 1;
    }

    /**
     * Builds the package as a file within the budget; call again with the same arguments until it returns true.
     *
     * @param array<string, string> $directories Archive prefix (e.g. "backups/<id>") => absolute directory, added recursively.
     * @param string $stateDirectory Private directory for the resume state (kept until the package is complete).
     * @return bool Whether the package is complete.
     */
    public function writeFile(string $zipPath, string $stateDirectory, array $directories, string $readme, ResourceBudget $budget): bool
    {
        $entries = static function () use ($stateDirectory, $directories, $readme): array {
            $readmePath = $stateDirectory . '/README.txt';
            AtomicFile::write($readmePath, $readme);

            return self::entries($directories, $readmePath);
        };

        return (new ResumableZipWriter($zipPath, $stateDirectory))->write($entries, $budget);
    }

    /**
     * Entries of the package in archive order: README first, then the files of every directory sorted by path.
     *
     * @param array<string, string> $directories Archive prefix => absolute directory.
     * @return list<array{name: string, path: string, deflate: bool}>
     */
    public static function entries(array $directories, string $readmePath): array
    {
        $entries = [['name' => 'README.txt', 'path' => $readmePath, 'deflate' => true]];
        foreach ($directories as $prefix => $directory) {
            $prefix = PathGuard::assertSafeRelative(trim($prefix, '/'));
            $root = realpath($directory);
            if ($root === false || !is_dir($root)) {
                throw new ArchiveException('A directory of the recovery package does not exist.', ['prefix' => $prefix]);
            }
            foreach (self::files($root) as $path) {
                $relative = substr($path, strlen($root) + 1);
                $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                $entries[] = [
                    'name' => EntryName::for($prefix . '/' . $relative),
                    'path' => $path,
                    'deflate' => in_array($extension, self::DEFLATE_EXTENSIONS, true),
                ];
            }
        }

        return $entries;
    }

    /**
     * Regular files below the root, sorted; symlinks, special files and unfinished artifacts (.part, .tmp) are skipped.
     *
     * @return list<string>
     */
    private static function files(string $root): array
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            $path = $item->getPathname();
            if ($item->isLink() || !$item->isFile() || str_ends_with($path, '.part') || str_ends_with($path, '.tmp')) {
                continue; // links could point outside; .part/.tmp are unfinished artifacts of a running job
            }
            $files[] = $path;
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * @param array{name: string, path: string, deflate: bool} $entry
     */
    private function addEntry(ZipStream $zip, array $entry): void
    {
        $stream = @fopen($entry['path'], 'rb');
        if ($stream === false) {
            throw new ArchiveException('A file of the recovery package cannot be read.', ['file' => $entry['name']]);
        }
        try {
            $zip->addFileFromStream(
                fileName: $entry['name'],
                stream: $stream,
                compressionMethod: $entry['deflate'] ? CompressionMethod::DEFLATE : CompressionMethod::STORE,
                lastModificationDateTime: (new DateTimeImmutable())->setTimestamp(max(0, (int) filemtime($entry['path']))),
            );
        } finally {
            fclose($stream);
        }
    }
}
