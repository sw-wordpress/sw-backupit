<?php

declare(strict_types=1);

namespace SWBackupIt\Core\Storage\Ftp;

use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;

/**
 * Flysystem adapter for FTP/FTPS on top of CurlFtpClient. Paths are relative to the configured base directory.
 * Downloads are buffered in php://temp (memory, then a temporary file), uploads are streamed.
 */
final class FtpAdapter implements FilesystemAdapter
{
    private const MEMORY_BUFFER = 4194304;

    public function __construct(private readonly CurlFtpClient $client)
    {
    }

    public function fileExists(string $path): bool
    {
        try {
            return $this->client->stat($this->client->absolute($path)) !== null;
        } catch (FtpException $exception) {
            throw UnableToCheckFileExistence::forLocation($path, $exception);
        }
    }

    public function directoryExists(string $path): bool
    {
        try {
            return $this->client->directoryExists($this->client->absolute($path));
        } catch (FtpException $exception) {
            throw UnableToCheckDirectoryExistence::forLocation($path, $exception);
        }
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $stream = $this->buffer();
        fwrite($stream, $contents);
        rewind($stream);
        try {
            $this->writeStream($path, $stream, $config);
        } finally {
            fclose($stream);
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        try {
            $this->client->upload($this->client->absolute($path), $contents);
        } catch (FtpException $exception) {
            throw UnableToWriteFile::atLocation($path, $exception->reason(), $exception);
        }
    }

    public function read(string $path): string
    {
        $stream = $this->readStream($path);
        $contents = stream_get_contents($stream);
        fclose($stream);

        return (string) $contents;
    }

    public function readStream(string $path)
    {
        $stream = $this->buffer();
        try {
            $this->client->download($this->client->absolute($path), $stream);
        } catch (FtpException $exception) {
            fclose($stream);
            throw UnableToReadFile::fromLocation($path, $exception->reason(), $exception);
        }
        rewind($stream);

        return $stream;
    }

    public function delete(string $path): void
    {
        try {
            $this->client->delete($this->client->absolute($path));
        } catch (FtpException $exception) {
            throw UnableToDeleteFile::atLocation($path, $exception->reason(), $exception);
        }
    }

    public function deleteDirectory(string $path): void
    {
        try {
            $this->removeTree($this->client->absolute($path));
        } catch (FtpException $exception) {
            throw UnableToDeleteDirectory::atLocation($path, $exception->reason(), $exception);
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        try {
            $this->client->createDirectory($this->client->absolute($path));
        } catch (FtpException $exception) {
            throw UnableToCreateDirectory::dueToFailure($path, $exception);
        }
    }

    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'FTP storage does not manage visibility.');
    }

    public function visibility(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::visibility($path, 'FTP storage does not manage visibility.');
    }

    public function mimeType(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::mimeType($path, 'FTP storage does not report MIME types.');
    }

    public function lastModified(string $path): FileAttributes
    {
        $stat = $this->stat($path, 'lastModified');
        if ($stat['modified'] === null) {
            throw UnableToRetrieveMetadata::lastModified($path, 'The server does not report modification times.');
        }

        return new FileAttributes($path, $stat['size'], null, $stat['modified']);
    }

    public function fileSize(string $path): FileAttributes
    {
        $stat = $this->stat($path, 'fileSize');
        if ($stat['size'] === null) {
            throw UnableToRetrieveMetadata::fileSize($path, 'The server does not report file sizes.');
        }

        return new FileAttributes($path, $stat['size'], null, $stat['modified']);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        try {
            $entries = $this->client->list($this->client->absolute($path)) ?? [];
        } catch (FtpException $exception) {
            throw UnableToListContents::atLocation($path, $deep, $exception);
        }
        $prefix = trim($path, '/') === '' ? '' : trim($path, '/') . '/';
        foreach ($entries as $entry) {
            $child = $prefix . $entry['name'];
            if ($entry['dir']) {
                yield new DirectoryAttributes($child, null, $entry['modified']);
                if ($deep) {
                    yield from $this->listContents($child, true);
                }
            } else {
                yield new FileAttributes($child, $entry['size'], null, $entry['modified']);
            }
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $this->client->rename($this->client->absolute($source), $this->client->absolute($destination));
        } catch (FtpException $exception) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $exception);
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $stream = $this->readStream($source);
            try {
                $this->writeStream($destination, $stream, $config);
            } finally {
                fclose($stream);
            }
        } catch (\League\Flysystem\FilesystemException $exception) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $exception);
        }
    }

    /**
     * @return array{size: int|null, modified: int|null}
     */
    private function stat(string $path, string $type): array
    {
        try {
            $stat = $this->client->stat($this->client->absolute($path));
        } catch (FtpException $exception) {
            throw UnableToRetrieveMetadata::create($path, $type, $exception->reason(), $exception);
        }
        if ($stat === null) {
            throw UnableToRetrieveMetadata::create($path, $type, 'file not found');
        }

        return $stat;
    }

    private function removeTree(string $absolute): void
    {
        $entries = $this->client->list($absolute);
        if ($entries === null) {
            return;
        }
        foreach ($entries as $entry) {
            $child = $absolute . '/' . $entry['name'];
            $entry['dir'] ? $this->removeTree($child) : $this->client->delete($child);
        }
        $this->client->removeDirectory($absolute);
    }

    /**
     * @return resource
     */
    private function buffer()
    {
        $stream = fopen('php://temp/maxmemory:' . self::MEMORY_BUFFER, 'w+b');
        if ($stream === false) {
            throw UnableToWriteFile::atLocation('php://temp', 'Cannot create a temporary buffer.');
        }

        return $stream;
    }
}
