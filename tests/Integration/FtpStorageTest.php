<?php

declare(strict_types=1);

namespace SWBackupIt\Tests\Integration;

use PHPUnit\Framework\TestCase;
use SWBackupIt\Core\Exception\TransientException;
use SWBackupIt\Core\Retry\RetryPolicy;
use SWBackupIt\Core\Storage\RemoteStorageInterface;
use SWBackupIt\Core\Storage\StorageFactory;
use SWBackupIt\Core\Storage\StorageTarget;
use SWBackupIt\Tests\Support\FtpTestServer;
use SWBackupIt\Tests\Support\TempDir;

/** FTP/FTPS storage against real (throw-away) FTP servers: plain, explicit TLS with a self-signed certificate, LIST only. */
final class FtpStorageTest extends TestCase
{
    use FtpTestServer;
    use TempDir;

    /**
     * @param array<string, mixed> $config
     */
    private function storage(int $port, array $config = [], string $password = 'swbi-secret'): RemoteStorageInterface
    {
        $config += ['host' => '127.0.0.1', 'port' => $port, 'username' => 'swbi', 'allow_private_network' => true, 'timeout' => 5, 'encryption' => 'none'];

        return (new StorageFactory(new RetryPolicy(1)))->create(new StorageTarget(1, 'ftp', 'ftp', $config, ['password' => $password]));
    }

    private function server(string $mode): array
    {
        $root = $this->makeTempDir('ftp') . '/root';
        mkdir($root);

        return [$root, $this->startFtpServer($mode, $root)];
    }

    private function roundTrip(RemoteStorageInterface $storage): void
    {
        $test = $storage->test();
        self::assertTrue($test->ok, $test->message);
        $local = $this->makeTempDir('ftp-local') . '/volume.zip';
        file_put_contents($local, random_bytes(300000));
        $sha256 = $storage->upload($local, 'backups/b1/part 1.zip');
        self::assertSame(hash_file('sha256', $local), $sha256);
        self::assertTrue($storage->exists('backups/b1/part 1.zip'));
        self::assertFalse($storage->exists('backups/b1/part 1.zip.swbi-part'), 'the temporary upload name is renamed');
        self::assertFalse($storage->exists('backups/b1/missing.zip'));
        self::assertFalse($storage->exists('backups/nothing/missing.zip'));
        self::assertSame(300000, $storage->size('backups/b1/part 1.zip'));
        self::assertTrue($storage->verify('backups/b1/part 1.zip', 300000, $sha256));
        self::assertFalse($storage->verify('backups/b1/part 1.zip', 300000, str_repeat('0', 64)));
        self::assertSame(['b1'], $storage->listDirectories('backups'));
        self::assertSame(['part 1.zip'], $storage->listFiles('backups/b1'));
        self::assertSame([], $storage->listFiles('backups/none'));
        $storage->download('backups/b1/part 1.zip', $local . '.copy');
        self::assertFileEquals($local, $local . '.copy');
        $storage->upload($local, 'backups/b1/part 1.zip');
        self::assertSame(['part 1.zip'], $storage->listFiles('backups/b1'), 'an existing file is replaced');
        $storage->delete('backups/b1/part 1.zip');
        $storage->delete('backups/b1/part 1.zip');
        self::assertSame([], $storage->listFiles('backups/b1'));
        $storage->upload($local, 'backups/b2/sub/x.zip');
        $storage->deleteDirectory('backups/b2');
        self::assertSame(['b1'], $storage->listDirectories('backups'));
        self::assertNull($storage->usage());
    }

    public function testPlainFtpRoundTripInAnAbsoluteBaseDirectory(): void
    {
        [$root, $port] = $this->server('plain');
        $this->roundTrip($this->storage($port, ['root' => '/site/one']));
        self::assertDirectoryExists($root . '/site/one/backups/b1');
    }

    public function testRelativeBaseDirectoryStartsAtTheLoginDirectory(): void
    {
        [$root, $port] = $this->server('plain');
        $storage = $this->storage($port, ['root' => 'nested/dir']);
        $local = $this->makeTempDir('ftp-local') . '/a.zip';
        file_put_contents($local, 'abc');
        $storage->upload($local, 'a.zip');
        self::assertFileExists($root . '/nested/dir/a.zip');
        self::assertTrue($this->storage($port)->exists('nested/dir/a.zip'), 'an empty base directory is the login directory');
    }

    public function testServerWithoutMlsdAndSizeIsListedThroughList(): void
    {
        [, $port] = $this->server('nomlsd');
        $this->roundTrip($this->storage($port));
    }

    public function testExplicitTlsChecksTheCertificateUnlessTurnedOff(): void
    {
        [, $port] = $this->server('tls');
        $checked = $this->storage($port, ['encryption' => 'explicit']);
        $result = $checked->test();
        self::assertFalse($result->ok);
        self::assertStringContainsString('certificate is not trusted', $result->message);
        self::assertStringNotContainsString('127.0.0.1', $result->message);

        $this->roundTrip($this->storage($port, ['encryption' => 'explicit', 'verify_certificate' => false]));
    }

    public function testPlainFtpIsRefusedByAServerThatRequiresTls(): void
    {
        [, $port] = $this->server('tls');
        $result = $this->storage($port)->test();
        self::assertFalse($result->ok);
    }

    public function testFailuresNameTheCauseWithoutSecrets(): void
    {
        [, $port] = $this->server('plain');
        $result = $this->storage($port, [], 'wrong-password')->test();
        self::assertFalse($result->ok);
        self::assertStringContainsString('login failed', $result->message);
        self::assertStringNotContainsString('wrong-password', $result->message);

        try {
            $this->storage($port, [], 'wrong-password')->listFiles('backups');
            self::fail('expected a failure');
        } catch (TransientException $exception) {
            self::assertStringContainsString('FTP storage', $exception->getMessage());
            self::assertStringNotContainsString('wrong-password', $exception->getMessage());
        }
    }
}
