<?php

declare(strict_types=1);

namespace SWBackupIt\Core\Storage\Ftp;

/**
 * Minimal FTP/FTPS client on top of ext-curl. PHP's ftp extension cannot verify TLS certificates (ftp_ssl_connect accepts
 * any certificate), cURL verifies them and reuses the TLS session on data connections, as many servers require.
 *
 * All paths given to this class are absolute remote paths (see absolute()). One cURL handle is kept so that requests
 * reuse the control connection. Protocols are limited to ftp/ftps, the server's PASV address is ignored (the data
 * connection goes to the host of the control connection) and redirects are impossible.
 */
final class CurlFtpClient
{
    private ?\CurlHandle $handle = null;
    private ?string $root = null;
    private bool $mlsd = true;

    public function __construct(private readonly FtpOptions $options)
    {
    }

    /** Absolute remote path of a path relative to the configured base directory ("" is the base directory itself). */
    public function absolute(string $relative): string
    {
        $root = $this->root ??= $this->resolveRoot();
        $relative = trim($relative, '/');
        if ($relative === '') {
            return $root;
        }

        return ($root === '/' ? '' : $root) . '/' . $relative;
    }

    /**
     * Size and modification time of a file, null when it does not exist.
     *
     * @return array{size: int|null, modified: int|null}|null
     */
    public function stat(string $path): ?array
    {
        try {
            $this->run($this->url($path), [CURLOPT_NOBODY => true, CURLOPT_FILETIME => true, CURLOPT_RETURNTRANSFER => true]);
        } catch (FtpException $exception) {
            if ($exception->notFound()) {
                return null;
            }
            throw $exception;
        }
        $handle = $this->handle();
        $size = (int) curl_getinfo($handle, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T);
        $modified = (int) curl_getinfo($handle, CURLINFO_FILETIME_T);
        if ($size < 0) {
            // Servers without SIZE: the listing of the parent directory has the size, and decides whether the file exists
            // (curl 8 reports success for a missing file when the server cannot answer SIZE).
            $found = false;
            foreach ($this->list(dirname($path)) ?? [] as $entry) {
                if ($entry['name'] === basename($path) && !$entry['dir']) {
                    $found = true;
                    $size = $entry['size'] ?? -1;
                }
            }
            if (!$found) {
                return null;
            }
        }

        return ['size' => $size < 0 ? null : $size, 'modified' => $modified < 0 ? null : $modified];
    }

    public function directoryExists(string $path): bool
    {
        try {
            $this->run($this->url($path, true), [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true]);
        } catch (FtpException $exception) {
            if ($exception->notFound()) {
                return false;
            }
            throw $exception;
        }

        return true;
    }

    /**
     * @param resource $target Receives the file contents.
     */
    public function download(string $path, $target): void
    {
        $this->run($this->url($path), [CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use ($target): int {
            return fwrite($target, $data) === strlen($data) ? strlen($data) : 0;
        }]);
    }

    /**
     * Stores a stream under $path; missing parent directories are created.
     *
     * @param resource $source
     */
    public function upload(string $path, $source): void
    {
        $read = 0;
        $options = [
            CURLOPT_UPLOAD => true,
            CURLOPT_READFUNCTION => static function ($handle, $file, int $length) use ($source, &$read): string {
                $data = $length < 1 || feof($source) ? '' : fread($source, $length);
                $read += is_string($data) ? strlen($data) : 0;

                return is_string($data) ? $data : '';
            },
        ];
        try {
            $this->run($this->url($path), $options);
        } catch (FtpException $exception) {
            // The directory change failed before any byte was read: create the directories and send the file again.
            if ($exception->curlError !== FtpException::REMOTE_ACCESS_DENIED || $read > 0) {
                throw $exception;
            }
            $this->createDirectory(dirname($path));
            $this->run($this->url($path), $options);
        }
    }

    /** Creates a directory with its parents; existing directories are fine. */
    public function createDirectory(string $path): void
    {
        $commands = [];
        $current = '';
        foreach (explode('/', trim($path, '/')) as $segment) {
            if ($segment !== '') {
                $current .= '/' . $segment;
                // "*" lets cURL go on when a directory already exists.
                $commands[] = '*MKD ' . $current;
            }
        }
        if ($commands !== []) {
            $this->commands($commands);
        }
        if (!$this->directoryExists($path)) {
            throw new FtpException('The directory cannot be created.', FtpException::QUOTE_ERROR);
        }
    }

    public function delete(string $path): void
    {
        $this->commands(['DELE ' . $path]);
    }

    public function removeDirectory(string $path): void
    {
        $this->commands(['RMD ' . $path]);
    }

    public function rename(string $from, string $to): void
    {
        $this->commands(['RNFR ' . $from, 'RNTO ' . $to]);
    }

    /**
     * Entries of a directory, null when it does not exist. Uses MLSD and falls back to LIST for servers without it.
     *
     * @return list<array{name: string, dir: bool, size: int|null, modified: int|null}>|null
     */
    public function list(string $path): ?array
    {
        $output = '';
        $collect = static function ($handle, string $data) use (&$output): int {
            $output .= $data;

            return strlen($data);
        };
        try {
            if ($this->mlsd) {
                try {
                    $this->run($this->url($path, true), [CURLOPT_CUSTOMREQUEST => 'MLSD', CURLOPT_WRITEFUNCTION => $collect]);

                    return FtpListing::mlsd($output);
                } catch (FtpException $exception) {
                    if (!in_array($exception->replyCode, [500, 501, 502, 504], true)) {
                        throw $exception;
                    }
                    $this->mlsd = false;
                    $output = '';
                }
            }
            $this->run($this->url($path, true), [CURLOPT_WRITEFUNCTION => $collect]);

            return FtpListing::list($output);
        } catch (FtpException $exception) {
            if ($exception->notFound()) {
                return null;
            }
            throw $exception;
        }
    }

    /**
     * @param list<string> $commands
     */
    private function commands(array $commands): void
    {
        foreach ($commands as $command) {
            // Paths become part of a command line: a line break would start a second command.
            if (preg_match('/[\x00-\x1f\x7f]/', $command) === 1) {
                throw new FtpException('The path contains control characters.', FtpException::QUOTE_ERROR);
            }
        }
        $this->run($this->base() . '/', [CURLOPT_NOBODY => true, CURLOPT_QUOTE => $commands, CURLOPT_RETURNTRANSFER => true]);
    }

    private function resolveRoot(): string
    {
        $root = trim($this->options->root);
        if (str_starts_with($root, '/')) {
            return '/' . trim($root, '/');
        }
        // A relative base directory starts at the login directory, which the server reports after the login.
        $this->run($this->base() . '/', [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true]);
        $entry = curl_getinfo($this->handle(), CURLINFO_FTP_ENTRY_PATH);
        $entry = is_string($entry) && str_starts_with($entry, '/') ? rtrim($entry, '/') : '';
        $root = trim($root, '/');

        return $root === '' ? ($entry === '' ? '/' : $entry) : $entry . '/' . $root;
    }

    private function base(): string
    {
        $host = str_contains($this->options->host, ':') ? '[' . trim($this->options->host, '[]') . ']' : $this->options->host;

        return ($this->options->encryption === FtpOptions::IMPLICIT ? 'ftps' : 'ftp') . '://' . $host . ':' . $this->options->port;
    }

    /** URL of an absolute path; "%2F" keeps the path absolute instead of relative to the login directory. */
    private function url(string $path, bool $directory = false): string
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            throw new FtpException('The path contains control characters.', FtpException::QUOTE_ERROR);
        }
        $segments = array_map('rawurlencode', array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== '')));
        $url = $this->base() . '/%2F' . implode('/', $segments);

        return $directory && $segments !== [] ? $url . '/' : $url;
    }

    private function handle(): \CurlHandle
    {
        if ($this->handle === null) {
            $handle = curl_init();
            if ($handle === false) {
                throw new FtpException('cURL cannot be initialised.', 2);
            }
            $this->handle = $handle;
        }

        return $this->handle;
    }

    /**
     * @param array<int, mixed> $options
     */
    private function run(string $url, array $options): void
    {
        $handle = $this->handle();
        // Keeps the connection cache of the handle, clears the options of the previous request.
        curl_reset($handle);
        $encrypted = $this->options->encryption !== FtpOptions::NONE;
        $timeout = max(1, $this->options->timeout);
        $common = [
            CURLOPT_URL => $url,
            CURLOPT_USERNAME => $this->options->username,
            CURLOPT_PASSWORD => $this->options->password,
            CURLOPT_PROTOCOLS => CURLPROTO_FTP | CURLPROTO_FTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_FTP_RESPONSE_TIMEOUT => $timeout,
            // A stalled transfer (less than 1 byte/s) ends; a slow but moving upload of a large volume does not.
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => max(60, $timeout),
            CURLOPT_FTP_FILEMETHOD => CURLFTPMETHOD_SINGLECWD,
            CURLOPT_FTP_SKIP_PASV_IP => true,
            CURLOPT_TRANSFERTEXT => false,
            CURLOPT_USE_SSL => $encrypted ? CURLUSESSL_ALL : CURLUSESSL_NONE,
            CURLOPT_FTPSSLAUTH => CURLFTPAUTH_TLS,
            CURLOPT_SSL_VERIFYPEER => $this->options->verifyCertificate,
            CURLOPT_SSL_VERIFYHOST => $this->options->verifyCertificate ? 2 : 0,
        ];
        if (!$this->options->passive) {
            $common[CURLOPT_FTPPORT] = '-';
        }
        curl_setopt_array($handle, $options + $common);
        $result = curl_exec($handle);
        if ($result === false) {
            throw new FtpException(curl_error($handle), curl_errno($handle), (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE));
        }
    }
}
