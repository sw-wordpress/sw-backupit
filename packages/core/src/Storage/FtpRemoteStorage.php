<?php

declare(strict_types=1);

namespace SWBackupIt\Core\Storage;

use League\Flysystem\FilesystemOperator;
use SWBackupIt\Core\Retry\RetryPolicy;
use SWBackupIt\Core\Storage\Ftp\FtpException;

/**
 * FTP/FTPS storage. Uploads go to a temporary name and are renamed when complete (inherited). FTP has no server-side
 * checksums, so verification downloads the file. Failure messages name the cause (certificate, login, data connection)
 * without host, path or credentials.
 */
final class FtpRemoteStorage extends FlysystemRemoteStorage
{
    public function __construct(FilesystemOperator $filesystem, RetryPolicy $retry = new RetryPolicy())
    {
        parent::__construct($filesystem, $retry, 'FTP storage');
    }

    protected function describe(\Throwable $exception): string
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof FtpException) {
                return parent::describe($exception) . ': ' . $cause->reason();
            }
        }

        return parent::describe($exception);
    }
}
