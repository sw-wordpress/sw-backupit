<?php

declare(strict_types=1);

namespace SWBackupIt\Core\Archive;

use SWBackupIt\Core\Exception\ConfigurationException;
use SWBackupIt\Core\Exception\SwbiException;
use SWBackupIt\Core\Support\AtomicFile;

/**
 * Builds the single-file restore (backupit-restore.php): the bootstrap of packages/restore/single followed by a ZIP of a
 * standalone restore distribution after __halt_compiler(). The bootstrap verifies the payload by SHA-256.
 *
 * An optional password is embedded only as SHA-256 hash; it then replaces the one-time token file as the sign-in.
 */
final class SingleFileRestoreBuilder
{
    public const PASSWORD_MIN_LENGTH = 12;
    public const PASSWORD_MAX_LENGTH = 256;

    /** Files of a configured copy (token hash, entry point) that must never end up in a distributable file. */
    private const EXCLUDED = ['config.php', 'index.php'];

    public function __construct(private readonly string $bootstrapFile)
    {
    }

    /**
     * SHA-256 (hex) of a restore password, after checking its length. The password itself is never stored.
     *
     * @throws ConfigurationException When the password is too short or too long.
     */
    public static function hashPassword(string $password): string
    {
        // Characters, not bytes; invalid UTF-8 counts as too short (no mbstring dependency).
        if ((int) preg_match_all('/./su', $password) < self::PASSWORD_MIN_LENGTH) {
            throw new ConfigurationException('The restore password must have at least 12 characters.');
        }
        if (strlen($password) > self::PASSWORD_MAX_LENGTH) {
            throw new ConfigurationException('The restore password must not be longer than 256 bytes.');
        }

        return hash('sha256', $password);
    }

    /**
     * Writes the single-file restore atomically to $outputFile. Large payloads are streamed, never loaded as a whole.
     *
     * @param string|null $passwordHash SHA-256 (hex) of the sign-in password, null for the one-time token file.
     * @return int Number of files in the embedded application.
     * @throws SwbiException When the application or the bootstrap is missing or the file cannot be written.
     */
    public function build(string $appDirectory, string $outputFile, string $version, ?string $passwordHash = null): int
    {
        if ($passwordHash !== null && preg_match('/^[0-9a-f]{64}$/', $passwordHash) !== 1) {
            throw new ConfigurationException('The restore password hash is not a SHA-256 value.');
        }
        $app = realpath($appDirectory);
        if ($app === false || !is_file($app . '/vendor/autoload.php')) {
            throw new ConfigurationException('The restore application directory does not exist.');
        }
        $bootstrap = is_file($this->bootstrapFile) ? (string) file_get_contents($this->bootstrapFile) : '';
        $end = strrpos($bootstrap, '__halt_compiler();');
        if ($end === false) {
            throw new ConfigurationException('The single-file restore bootstrap is missing or has no __halt_compiler().');
        }
        AtomicFile::ensureDirectory(dirname($outputFile));
        $archive = $outputFile . '.payload-' . bin2hex(random_bytes(6));
        $partial = $outputFile . '.part-' . bin2hex(random_bytes(6));
        try {
            $count = $this->writePayload($app, $archive);
            $bootstrap = strtr(substr($bootstrap, 0, $end + strlen('__halt_compiler();')), [
                '%%VERSION%%' => preg_replace('/[^0-9A-Za-z.+-]/', '', $version) ?: 'dev',
                '%%PAYLOAD_SHA256%%' => (string) hash_file('sha256', $archive),
                '%%PASSWORD_SHA256%%' => $passwordHash ?? '',
            ]);
            $this->concatenate($bootstrap, $archive, $partial);
            if (!@rename($partial, $outputFile)) {
                throw new SwbiException('The single-file restore cannot be written.');
            }
        } finally {
            @unlink($archive);
            @unlink($partial);
        }

        return $count;
    }

    private function writePayload(string $app, string $archive): int
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($app, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
            /** @var \SplFileInfo $item */
            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($app) + 1));
            if ($item->isFile() && !$item->isLink() && !in_array($relative, self::EXCLUDED, true)) {
                $files[$relative] = $item->getPathname();
            }
        }
        ksort($files, SORT_STRING);
        $zip = new \ZipArchive();
        if ($zip->open($archive, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new SwbiException('The single-file restore cannot be written.');
        }
        foreach ($files as $relative => $path) {
            $zip->addFile($path, $relative);
            // A fixed time keeps the payload (and its hash) reproducible.
            $zip->setMtimeName($relative, 0);
        }
        if (!$zip->close()) {
            throw new SwbiException('The single-file restore cannot be written.');
        }

        return count($files);
    }

    private function concatenate(string $bootstrap, string $archive, string $target): void
    {
        $out = @fopen($target, 'xb');
        $in = @fopen($archive, 'rb');
        try {
            if ($out === false || $in === false || fwrite($out, $bootstrap) !== strlen($bootstrap) || stream_copy_to_stream($in, $out) === false || !fflush($out)) {
                throw new SwbiException('The single-file restore cannot be written.');
            }
            if (function_exists('fsync')) {
                fsync($out);
            }
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
        }
    }
}
