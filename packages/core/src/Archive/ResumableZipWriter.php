<?php

declare(strict_types=1);

namespace SWBackupIt\Core\Archive;

use SWBackupIt\Core\Exception\ArchiveException;
use SWBackupIt\Core\Support\AtomicFile;
use SWBackupIt\Core\Support\ResourceBudget;

/**
 * Writes a ZIP64 file in several calls (worker ticks) and resumes after an interruption.
 *
 * The entry list is fixed on the first call. Each call adds whole entries until the budget is exhausted (at least one entry,
 * so every call makes progress). The checkpoint (state file: next entry, ZIP length, central directory length) is written
 * only after the ZIP and the central directory records are fsynced; a resumed call truncates both files to the checkpoint,
 * so bytes of an interrupted entry are discarded. Sizes and CRC are patched into the local header after the data (the ZIP
 * is a seekable file), so no data descriptors are needed. The resume granularity is one entry: a single entry that takes
 * longer than the PHP time limit cannot be resumed.
 */
final class ResumableZipWriter
{
    private const STATE_VERSION = 1;
    private const CHUNK = 1048576;
    private const CHECKPOINT_SECONDS = 2.0;
    private const VERSION = 45; // ZIP64
    private const FLAGS = 0x0800; // UTF-8 names
    private const MIN_DOS_TIME = 315532800; // 1980-01-01

    private readonly string $statePath;
    private readonly string $centralPath;

    public function __construct(private readonly string $zipPath, private readonly string $stateDirectory)
    {
        $this->statePath = $stateDirectory . '/zip-state.json';
        $this->centralPath = $stateDirectory . '/zip-central.bin';
    }

    /**
     * Continues the ZIP; plans the entries on the first call.
     *
     * @param callable(): list<array{name: string, path: string, deflate: bool}> $entries Called only when no checkpoint exists.
     * @return bool Whether the ZIP is complete.
     */
    public function write(callable $entries, ResourceBudget $budget): bool
    {
        $state = $this->state() ?? $this->plan($entries());
        if ($state['finished']) {
            return true;
        }
        $zip = $this->open($this->zipPath, $state['offset']);
        $central = $this->open($this->centralPath, $state['central']);
        try {
            $count = count($state['entries']);
            $lastCheckpoint = microtime(true);
            while ($state['next'] < $count) {
                $this->addEntry($zip, $central, $state['entries'][$state['next']], $state['offset']);
                $state['next']++;
                $state['offset'] = $this->position($zip);
                $state['central'] = $this->position($central);
                $pause = $budget->exhausted();
                if ($pause || $state['next'] === $count || microtime(true) - $lastCheckpoint >= self::CHECKPOINT_SECONDS) {
                    $this->checkpoint($zip, $central, $state);
                    $lastCheckpoint = microtime(true);
                }
                if ($pause && $state['next'] < $count) {
                    return false;
                }
            }
            $this->finish($zip, $central, $state);
        } finally {
            fclose($zip);
            fclose($central);
        }
        $state['finished'] = true;
        AtomicFile::writeJson($this->statePath, $state);

        return true;
    }

    /**
     * @return array{v: int, entries: list<array{name: string, path: string, size: int, deflate: bool}>, next: int, offset: int, central: int, finished: bool}|null
     */
    private function state(): ?array
    {
        if (!is_file($this->statePath) || !is_file($this->zipPath) || !is_file($this->centralPath)) {
            return null;
        }
        $state = AtomicFile::readJson($this->statePath);
        if (($state['v'] ?? null) !== self::STATE_VERSION || !is_array($state['entries'] ?? null)) {
            return null;
        }
        if (filesize($this->zipPath) < (int) $state['offset'] || filesize($this->centralPath) < (int) $state['central']) {
            return null; // files lost bytes the checkpoint claims: start over
        }

        /** @var array{v: int, entries: list<array{name: string, path: string, size: int, deflate: bool}>, next: int, offset: int, central: int, finished: bool} $state */
        return $state;
    }

    /**
     * @param list<array{name: string, path: string, deflate: bool}> $entries
     * @return array{v: int, entries: list<array{name: string, path: string, size: int, deflate: bool}>, next: int, offset: int, central: int, finished: bool}
     */
    private function plan(array $entries): array
    {
        AtomicFile::ensureDirectory($this->stateDirectory);
        $planned = [];
        foreach ($entries as $entry) {
            $size = @filesize($entry['path']);
            if ($size === false || strlen($entry['name']) > 0xFFFF) {
                throw new ArchiveException('A file of the recovery package cannot be read.', ['file' => $entry['name']]);
            }
            $planned[] = ['name' => $entry['name'], 'path' => $entry['path'], 'size' => $size, 'deflate' => $entry['deflate']];
        }
        foreach ([$this->zipPath, $this->centralPath] as $path) {
            if (file_put_contents($path, '') === false) {
                throw new ArchiveException('The recovery package cannot be written.');
            }
        }
        $state = ['v' => self::STATE_VERSION, 'entries' => $planned, 'next' => 0, 'offset' => 0, 'central' => 0, 'finished' => false];
        AtomicFile::writeJson($this->statePath, $state);

        return $state;
    }

    /**
     * @return resource
     */
    private function open(string $path, int $length)
    {
        $handle = fopen($path, 'c+b');
        if ($handle === false || $length < 0 || !ftruncate($handle, $length) || fseek($handle, $length) !== 0) {
            throw new ArchiveException('The recovery package cannot be written.');
        }

        return $handle;
    }

    /**
     * @param resource $zip
     * @param resource $central
     * @param array{name: string, path: string, size: int, deflate: bool} $entry
     */
    private function addEntry($zip, $central, array $entry, int $offset): void
    {
        $source = @fopen($entry['path'], 'rb');
        if ($source === false) {
            throw new ArchiveException('A file of the recovery package cannot be read.', ['file' => $entry['name']]);
        }
        try {
            [$time, $date] = self::dosDateTime((int) filemtime($entry['path']));
            $method = $entry['deflate'] ? 8 : 0;
            $name = $entry['name'];
            // Sizes are 0xFFFFFFFF here; the real values follow in the ZIP64 extra field and are patched after the data.
            $this->put($zip, pack('VvvvvvVVVvv', 0x04034b50, self::VERSION, self::FLAGS, $method, $time, $date, 0, 0xFFFFFFFF, 0xFFFFFFFF, strlen($name), 20)
                . $name . pack('vvPP', 0x0001, 16, 0, 0));
            $crc = hash_init('crc32b');
            $deflate = $entry['deflate'] ? deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]) : null;
            if ($deflate === false) {
                throw new ArchiveException('The recovery package cannot be written.');
            }
            $size = 0;
            $compressed = 0;
            while (!feof($source)) {
                $chunk = fread($source, self::CHUNK);
                if ($chunk === false) {
                    throw new ArchiveException('A file of the recovery package cannot be read.', ['file' => $name]);
                }
                $size += strlen($chunk);
                hash_update($crc, $chunk);
                $data = $deflate !== null ? (string) deflate_add($deflate, $chunk, ZLIB_NO_FLUSH) : $chunk;
                $compressed += strlen($data);
                $this->put($zip, $data);
            }
            if ($deflate !== null) {
                $data = (string) deflate_add($deflate, '', ZLIB_FINISH);
                $compressed += strlen($data);
                $this->put($zip, $data);
            }
            if ($size !== $entry['size']) {
                throw new ArchiveException('A file of the recovery package changed while it was packed.', ['file' => $name]);
            }
            $crc32 = (int) (unpack('N', hash_final($crc, true)) ?: [1 => 0])[1];
            $end = $this->position($zip);
            if (fseek($zip, $offset + 14) !== 0) {
                throw new ArchiveException('The recovery package cannot be written.');
            }
            $this->put($zip, pack('V', $crc32));
            if (fseek($zip, $offset + 30 + strlen($name) + 4) !== 0) {
                throw new ArchiveException('The recovery package cannot be written.');
            }
            $this->put($zip, pack('PP', $size, $compressed));
            if (fseek($zip, $end) !== 0) {
                throw new ArchiveException('The recovery package cannot be written.');
            }
            $header = [0x02014b50, (3 << 8) | self::VERSION, self::VERSION, self::FLAGS, $method, $time, $date, $crc32];
            $this->put($central, pack('VvvvvvvVVVvvvvvVV', ...[...$header, 0xFFFFFFFF, 0xFFFFFFFF, strlen($name), 28, 0, 0, 0, 0100644 << 16, 0xFFFFFFFF])
                . $name . pack('vvPPP', 0x0001, 24, $size, $compressed, $offset));
        } finally {
            fclose($source);
        }
    }

    /**
     * Appends the central directory and the ZIP64 end records.
     *
     * @param resource $zip
     * @param resource $central
     * @param array{entries: list<array<string, mixed>>, offset: int, central: int} $state
     */
    private function finish($zip, $central, array $state): void
    {
        if (fseek($central, 0) !== 0) {
            throw new ArchiveException('The recovery package cannot be written.');
        }
        while (!feof($central)) {
            $chunk = fread($central, self::CHUNK);
            if ($chunk === false) {
                throw new ArchiveException('The recovery package cannot be written.');
            }
            $this->put($zip, $chunk);
        }
        $count = count($state['entries']);
        $end = $state['offset'] + $state['central'];
        $this->put($zip, pack('VPvvVVPPPP', 0x06064b50, 44, (3 << 8) | self::VERSION, self::VERSION, 0, 0, $count, $count, $state['central'], $state['offset'])
            . pack('VVPV', 0x07064b50, 0, $end, 1)
            . pack('VvvvvVVv', 0x06054b50, 0, 0, 0xFFFF, 0xFFFF, 0xFFFFFFFF, 0xFFFFFFFF, 0));
        fflush($zip);
        AtomicFile::sync($zip);
    }

    /**
     * @param resource $zip
     * @param resource $central
     * @param array<string, mixed> $state
     */
    private function checkpoint($zip, $central, array $state): void
    {
        fflush($zip);
        fflush($central);
        AtomicFile::sync($zip);
        AtomicFile::sync($central);
        AtomicFile::writeJson($this->statePath, $state);
    }

    /**
     * @param resource $handle
     */
    private function put($handle, string $data): void
    {
        $length = strlen($data);
        $written = 0;
        while ($written < $length) {
            $result = fwrite($handle, substr($data, $written));
            if ($result === false || $result === 0) {
                throw new ArchiveException('The recovery package cannot be written.', [], true);
            }
            $written += $result;
        }
    }

    /**
     * @param resource $handle
     */
    private function position($handle): int
    {
        $position = ftell($handle);
        if ($position === false) {
            throw new ArchiveException('The recovery package cannot be written.');
        }

        return $position;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function dosDateTime(int $timestamp): array
    {
        $date = getdate(max(self::MIN_DOS_TIME, $timestamp));

        return [
            ($date['hours'] << 11) | ($date['minutes'] << 5) | intdiv($date['seconds'], 2),
            (($date['year'] - 1980) << 9) | ($date['mon'] << 5) | $date['mday'],
        ];
    }
}
