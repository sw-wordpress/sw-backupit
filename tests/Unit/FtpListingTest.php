<?php

declare(strict_types=1);

namespace SWBackupIt\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SWBackupIt\Core\Storage\Ftp\FtpException;
use SWBackupIt\Core\Storage\Ftp\FtpListing;

final class FtpListingTest extends TestCase
{
    public function testMlsdKeepsFilesAndDirectoriesWithTheirFacts(): void
    {
        $output = "type=cdir;modify=20260101000000; .\r\n"
            . "type=pdir;modify=20260101000000; ..\r\n"
            . "type=dir;modify=20261206120000;perm=el; 0193-backup\r\n"
            . "Type=file;Size=1234;Modify=20261206121314.123; part 1.zip\r\n"
            . "type=OS.unix=symlink;size=10; link\r\n";

        self::assertSame([
            ['name' => '0193-backup', 'dir' => true, 'size' => null, 'modified' => gmmktime(12, 0, 0, 12, 6, 2026)],
            ['name' => 'part 1.zip', 'dir' => false, 'size' => 1234, 'modified' => gmmktime(12, 13, 14, 12, 6, 2026)],
        ], FtpListing::mlsd($output));
    }

    public function testUnixAndWindowsListFormats(): void
    {
        $unix = "total 8\n"
            . "drwxr-xr-x   2 user group     4096 Dec  6 12:00 backups\n"
            . "-rw-r--r--   1 user group  1048576 Jan 31  2025 volume 1.zip\n"
            . "lrwxrwxrwx   1 user group        7 Dec  6 12:00 latest -> backups\n"
            . "drwxr-xr-x   2 user group     4096 Dec  6 12:00 .\n";
        self::assertSame([
            ['name' => 'backups', 'dir' => true, 'size' => null, 'modified' => null],
            ['name' => 'volume 1.zip', 'dir' => false, 'size' => 1048576, 'modified' => null],
        ], FtpListing::list($unix));

        $windows = "12-06-26  12:00PM       <DIR>          backups\r\n12-06-26  01:15PM              2048 manifest.json\r\n";
        self::assertSame([
            ['name' => 'backups', 'dir' => true, 'size' => null, 'modified' => null],
            ['name' => 'manifest.json', 'dir' => false, 'size' => 2048, 'modified' => null],
        ], FtpListing::list($windows));
    }

    public function testFailureReasonsNameTheCause(): void
    {
        self::assertStringContainsString('certificate', (new FtpException('SSL certificate problem: self-signed certificate', 60))->reason());
        self::assertStringContainsString('login failed', (new FtpException('Access denied: 530', 67, 530))->reason());
        self::assertStringContainsString('FTPS', (new FtpException('', 64))->reason());
        self::assertSame('FTP error 99', (new FtpException('', 99))->reason());
        self::assertTrue((new FtpException('', 78, 550))->notFound());
        self::assertTrue((new FtpException('', 9, 550))->notFound());
        self::assertFalse((new FtpException('', 67, 530))->notFound());
    }
}
