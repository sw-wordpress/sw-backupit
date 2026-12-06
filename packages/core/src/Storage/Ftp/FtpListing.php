<?php

declare(strict_types=1);

namespace SWBackupIt\Core\Storage\Ftp;

/** Parses directory listings: MLSD (RFC 3659) and the LIST formats of Unix and Windows (IIS) servers. */
final class FtpListing
{
    /**
     * @return list<array{name: string, dir: bool, size: int|null, modified: int|null}>
     */
    public static function mlsd(string $output): array
    {
        $entries = [];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $space = strpos($line, ' ');
            if ($space === false) {
                continue;
            }
            $facts = [];
            foreach (explode(';', substr($line, 0, $space)) as $fact) {
                if (str_contains($fact, '=')) {
                    [$key, $value] = explode('=', $fact, 2);
                    $facts[strtolower($key)] = $value;
                }
            }
            $name = substr($line, $space + 1);
            $type = strtolower($facts['type'] ?? '');
            if (!in_array($type, ['file', 'dir'], true) || in_array($name, ['', '.', '..'], true)) {
                continue;
            }
            $modified = null;
            if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})/', $facts['modify'] ?? '', $match) === 1) {
                $modified = gmmktime((int) $match[4], (int) $match[5], (int) $match[6], (int) $match[2], (int) $match[3], (int) $match[1]) ?: null;
            }
            $entries[] = [
                'name' => $name,
                'dir' => $type === 'dir',
                'size' => isset($facts['size']) && ctype_digit($facts['size']) ? (int) $facts['size'] : null,
                'modified' => $modified,
            ];
        }

        return $entries;
    }

    /**
     * @return list<array{name: string, dir: bool, size: int|null, modified: int|null}>
     */
    public static function list(string $output): array
    {
        $entries = [];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            if (preg_match('/^([\-dl])[rwxsStT\-]{9}\S*\s+\d+\s+\S+\s+\S+\s+(\d+)\s+\w{3}\s+\d{1,2}\s+(?:\d{1,2}:\d{2}|\d{4})\s(.+)$/', $line, $match) === 1) {
                // Symbolic links are skipped: their target is unknown and backups never create them.
                if ($match[1] !== 'l') {
                    $entries[] = ['name' => $match[3], 'dir' => $match[1] === 'd', 'size' => $match[1] === 'd' ? null : (int) $match[2], 'modified' => null];
                }
            } elseif (preg_match('/^\d{2}-\d{2}-\d{2,4}\s+\d{1,2}:\d{2}(?:[AP]M)?\s+(<DIR>|\d+)\s+(.+)$/i', $line, $match) === 1) {
                $directory = strtoupper($match[1]) === '<DIR>';
                $entries[] = ['name' => $match[2], 'dir' => $directory, 'size' => $directory ? null : (int) $match[1], 'modified' => null];
            }
        }

        return array_values(array_filter($entries, static fn (array $entry): bool => !in_array($entry['name'], ['.', '..'], true)));
    }
}
