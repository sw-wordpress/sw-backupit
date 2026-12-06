<?php

declare(strict_types=1);

namespace SWBackupIt\Restore\Web;

use SWBackupIt\Core\Exception\ConfigurationException;
use SWBackupIt\Core\Support\Bytes;

/**
 * Lists the ZIP archives in one directory (not recursive) and recognises sw-backupit recovery packages
 * (`backups/<uuid>/manifest.json` plus the base backups of the chain). Only the manifests are read, nothing is extracted.
 *
 * Archive names come from the directory listing, never from the request: a request names an archive by its file name and
 * {@see path()} accepts only names that the listing itself produces.
 */
final class ArchiveCatalog
{
    private const MANIFEST_LIMIT = 4_194_304;
    private const ENTRY = '#^backups/([0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})/manifest\.json$#';

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * @return list<array{file: string, size: string, valid: bool, backup: array<string, mixed>|null, chain: int}>
     */
    public function list(): array
    {
        $result = [];
        foreach ($this->names() as $name) {
            $path = $this->directory . '/' . $name;
            $backups = $this->backups($path);
            $main = $backups === [] ? null : self::main($backups);
            $result[] = ['file' => $name, 'size' => Bytes::format((int) filesize($path)), 'valid' => $main !== null, 'backup' => $main, 'chain' => max(0, count($backups) - 1)];
        }

        return $result;
    }

    /**
     * Absolute path of an archive that the listing contains.
     */
    public function path(string $name): string
    {
        if (!in_array($name, $this->names(), true)) {
            throw new ConfigurationException('The archive was not found next to the restore script.');
        }

        return $this->directory . '/' . $name;
    }

    /**
     * The manifests of all backups in a recovery package, keyed by backup id.
     *
     * @return array<string, array<string, mixed>>
     */
    public function backups(string $path): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new ConfigurationException('The PHP extension zip is required.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return [];
        }
        $backups = [];
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false || preg_match(self::ENTRY, (string) $stat['name'], $match) !== 1 || $stat['size'] > self::MANIFEST_LIMIT) {
                    continue;
                }
                $manifest = json_decode((string) $zip->getFromIndex($index), true);
                if (is_array($manifest) && in_array($manifest['format'] ?? '', ['sw-backupit', 'swbackupit'], true) && ($manifest['backup_id'] ?? '') === $match[1]) {
                    $backups[$match[1]] = $manifest;
                }
            }
        } finally {
            $zip->close();
        }

        return $backups;
    }

    /**
     * The backup to restore is the one no other backup of the package depends on.
     *
     * @param non-empty-array<string, array<string, mixed>> $backups
     * @return array<string, mixed>
     */
    public static function main(array $backups): array
    {
        $required = [];
        foreach ($backups as $manifest) {
            foreach ((array) ($manifest['chain']['requires'] ?? []) as $id) {
                $required[(string) $id] = true;
            }
        }
        $candidates = array_filter($backups, static fn (array $manifest): bool => !isset($required[(string) $manifest['backup_id']]));
        uasort($candidates, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
        $main = $candidates === [] ? $backups[array_key_first($backups)] : $candidates[array_key_first($candidates)];
        $source = is_array($main['source'] ?? null) ? $main['source'] : [];

        return [
            'id' => (string) $main['backup_id'], 'created_at' => (string) ($main['created_at'] ?? ''), 'type' => (string) ($main['type'] ?? ''),
            'encrypted' => ($main['encryption'] ?? null) !== null, 'site' => (string) ($source['site_url'] ?? ''),
        ];
    }

    /**
     * @return list<string>
     */
    private function names(): array
    {
        $names = [];
        foreach (scandir($this->directory) ?: [] as $name) {
            $path = $this->directory . '/' . $name;
            if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'zip' && $name[0] !== '.' && is_file($path) && !is_link($path)) {
                $names[] = $name;
            }
        }
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }
}
