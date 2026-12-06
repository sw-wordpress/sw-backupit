<?php

declare(strict_types=1);

namespace SWBackupIt\Core\Storage\Ftp;

/** Validated connection settings of an FTP/FTPS storage target. The password never leaves this object except to cURL. */
final class FtpOptions
{
    /** TLS after AUTH TLS on the normal port (21). */
    public const EXPLICIT = 'explicit';
    /** TLS from the first byte (port 990). */
    public const IMPLICIT = 'implicit';
    /** Plain FTP: password and data travel unencrypted. */
    public const NONE = 'none';
    public const ENCRYPTIONS = [self::EXPLICIT, self::IMPLICIT, self::NONE];

    /**
     * @param string $root Base directory: absolute ("/backups"), relative to the login directory ("backups") or "" for the login directory.
     */
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly string $username,
        #[\SensitiveParameter]
        public readonly string $password,
        public readonly string $root = '',
        public readonly string $encryption = self::EXPLICIT,
        public readonly bool $verifyCertificate = true,
        public readonly bool $passive = true,
        public readonly int $timeout = 30,
    ) {
    }

    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'encryption' => $this->encryption];
    }
}
