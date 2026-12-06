<?php

declare(strict_types=1);

namespace SWBackupIt\Core\Storage\Ftp;

/**
 * A failed FTP request (cURL error number and the last FTP reply code). reason() names the failure without host, path
 * or credentials, so it may be shown to the user and written to logs.
 */
final class FtpException extends \RuntimeException
{
    public const COULDNT_RESOLVE_HOST = 6;
    public const COULDNT_CONNECT = 7;
    public const WEIRD_SERVER_REPLY = 8;
    public const REMOTE_ACCESS_DENIED = 9;
    public const FTP_WEIRD_PASV_REPLY = 13;
    public const FTP_WEIRD_227_FORMAT = 14;
    public const FTP_CANT_GET_HOST = 15;
    public const FTP_COULDNT_RETR_FILE = 19;
    public const QUOTE_ERROR = 21;
    public const UPLOAD_FAILED = 25;
    public const OPERATION_TIMEDOUT = 28;
    public const FTP_PORT_FAILED = 30;
    public const SSL_CONNECT_ERROR = 35;
    public const PEER_FAILED_VERIFICATION = 60;
    public const SEND_ERROR = 55;
    public const RECV_ERROR = 56;
    public const USE_SSL_FAILED = 64;
    public const LOGIN_DENIED = 67;
    public const SSL_CACERT_BADFILE = 77;
    public const REMOTE_FILE_NOT_FOUND = 78;
    public const SSL_ISSUER_ERROR = 83;
    public const SSL_PINNEDPUBKEYNOTMATCH = 90;

    public function __construct(string $message, public readonly int $curlError, public readonly int $replyCode = 0)
    {
        parent::__construct($message, $curlError);
    }

    /** The remote path does not exist (file, or a directory on the way to it). */
    public function notFound(): bool
    {
        return in_array($this->curlError, [self::REMOTE_FILE_NOT_FOUND, self::REMOTE_ACCESS_DENIED], true);
    }

    public function reason(): string
    {
        return match ($this->curlError) {
            self::COULDNT_RESOLVE_HOST => 'host name not found',
            self::COULDNT_CONNECT => 'connection refused or blocked',
            self::OPERATION_TIMEDOUT => 'timeout',
            self::LOGIN_DENIED => 'login failed, check user name and password',
            self::USE_SSL_FAILED => 'the server does not offer encryption (FTPS)',
            self::SSL_CONNECT_ERROR => 'TLS handshake failed',
            self::PEER_FAILED_VERIFICATION, self::SSL_CACERT_BADFILE, self::SSL_ISSUER_ERROR, self::SSL_PINNEDPUBKEYNOTMATCH
                => 'the server certificate is not trusted or does not match the host name',
            self::REMOTE_ACCESS_DENIED, self::QUOTE_ERROR, self::UPLOAD_FAILED, self::FTP_COULDNT_RETR_FILE => 'the server refused the operation (permissions or missing directory)',
            self::REMOTE_FILE_NOT_FOUND => 'file not found',
            self::WEIRD_SERVER_REPLY, self::FTP_WEIRD_PASV_REPLY, self::FTP_WEIRD_227_FORMAT, self::FTP_CANT_GET_HOST, self::FTP_PORT_FAILED
                => 'the data connection failed (passive/active mode or firewall)',
            self::SEND_ERROR, self::RECV_ERROR => 'the connection was interrupted',
            default => 'FTP error ' . $this->curlError,
        };
    }
}
