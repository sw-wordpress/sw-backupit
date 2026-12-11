<?php

declare(strict_types=1);

namespace SWBackupIt\Tests\Integration;

use PHPUnit\Framework\TestCase;
use SWBackupIt\Core\Archive\RecoveryPackageWriter;
use SWBackupIt\Core\Archive\ResumableZipWriter;
use SWBackupIt\Core\Exception\ArchiveException;
use SWBackupIt\Core\Support\ResourceBudget;
use SWBackupIt\Tests\Support\TempDir;
use ZipArchive;

/**
 * The recovery package is built as a file over several worker ticks: one entry per exhausted budget, resumed from the
 * fsynced checkpoint after an interruption, readable by ZipArchive and unzip.
 */
final class ResumableZipWriterTest extends TestCase
{
    use TempDir;

    public function testPackageIsBuiltOverSeveralTicksAndSurvivesInterruptions(): void
    {
        $root = $this->makeTempDir();
        $files = [
            'manifest.json' => json_encode(['id' => 'x', 'padding' => str_repeat('abc', 2000)], JSON_THROW_ON_ERROR),
            'volumes/data-0001.bin' => random_bytes(2_500_000), // larger than one read chunk, stored
            'volumes/empty.bin' => '',
            'nested/deep/notes.txt' => str_repeat("line\n", 50_000), // deflated
            'odd:name?.md' => 'escaped entry name',
            'ignored.part' => 'unfinished',
        ];
        $this->createTree($root . '/backup', $files);
        symlink('/etc/passwd', $root . '/backup/link.txt');
        $zipPath = $root . '/package.zip';
        $state = $root . '/state';
        $writer = new RecoveryPackageWriter();
        $directories = ['backups/b1' => $root . '/backup'];

        $calls = 0;
        do {
            $calls++;
            $done = $writer->writeFile($zipPath, $state, $directories, "README\n", new ResourceBudget(0.0));
            if (!$done && $calls === 2) {
                // Crash after the checkpoint: bytes of an unfinished entry are discarded on resume.
                file_put_contents($zipPath, random_bytes(1000), FILE_APPEND);
                file_put_contents($state . '/zip-central.bin', 'garbage', FILE_APPEND);
            }
        } while (!$done && $calls < 20);

        self::assertTrue($done);
        self::assertSame(6, $calls, 'one entry per exhausted budget: README + five files');
        self::assertTrue($writer->writeFile($zipPath, $state, $directories, "README\n", new ResourceBudget(0.0)), 'a finished package stays finished');

        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::CHECKCONS));
        self::assertSame(6, $zip->numFiles);
        self::assertSame("README\n", $zip->getFromName('README.txt'));
        foreach ($files as $path => $contents) {
            if ($path === 'ignored.part') {
                self::assertFalse($zip->locateName('backups/b1/' . $path));
                continue;
            }
            $name = 'backups/b1/' . str_replace([':', '?'], ['%3A', '%3F'], $path);
            self::assertSame($contents, $zip->getFromName($name), $name);
        }
        self::assertFalse($zip->locateName('backups/b1/link.txt'), 'symlinks are never packed');
        self::assertSame(ZipArchive::CM_DEFLATE, $zip->statName('backups/b1/nested/deep/notes.txt')['comp_method'] ?? null);
        self::assertSame(ZipArchive::CM_STORE, $zip->statName('backups/b1/volumes/data-0001.bin')['comp_method'] ?? null);
        $zip->close();

        if (is_executable('/usr/bin/unzip')) {
            exec('/usr/bin/unzip -tq ' . escapeshellarg($zipPath) . ' 2>&1', $output, $status);
            self::assertSame(0, $status, implode("\n", $output));
        }
    }

    public function testOneLargeBudgetWritesEverythingAndLostStateStartsOver(): void
    {
        $root = $this->makeTempDir();
        $this->createTree($root . '/app', ['index.php' => '<?php echo 1;', 'src/A.php' => '<?php class A {}']);
        $zipPath = $root . '/package.zip';
        $writer = new RecoveryPackageWriter();
        $directories = ['sw-backupit-restore' => $root . '/app'];

        self::assertFalse($writer->writeFile($zipPath, $root . '/state', $directories, 'r', new ResourceBudget(0.0)));
        // The ZIP lost bytes the checkpoint claims (e.g. restored from an older copy): the package is planned again.
        file_put_contents($zipPath, '');
        self::assertTrue($writer->writeFile($zipPath, $root . '/state', $directories, 'r', ResourceBudget::unlimited()));
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::CHECKCONS));
        self::assertSame(['README.txt', 'sw-backupit-restore/index.php', 'sw-backupit-restore/src/A.php'], array_map(
            static fn (int $index): string => (string) $zip->getNameIndex($index),
            range(0, $zip->numFiles - 1),
        ));
        $zip->close();
    }

    public function testFileChangedBetweenTicksAndMissingFilesAreRejected(): void
    {
        $root = $this->makeTempDir();
        $this->createTree($root . '/data', ['a.bin' => 'first', 'b.bin' => 'second']);
        $entries = static fn (): array => [
            ['name' => 'a.bin', 'path' => $root . '/data/a.bin', 'deflate' => false],
            ['name' => 'b.bin', 'path' => $root . '/data/b.bin', 'deflate' => false],
        ];
        $writer = new ResumableZipWriter($root . '/out.zip', $root . '/state');
        self::assertFalse($writer->write($entries, new ResourceBudget(0.0)));
        file_put_contents($root . '/data/b.bin', 'changed meanwhile');
        try {
            $writer->write($entries, new ResourceBudget(0.0));
            self::fail('a changed file was packed');
        } catch (ArchiveException $exception) {
            self::assertStringContainsString('changed while it was packed', $exception->getMessage());
        }

        $missing = new ResumableZipWriter($root . '/other.zip', $root . '/state2');
        $this->expectException(ArchiveException::class);
        $missing->write(static fn (): array => [['name' => 'x', 'path' => $root . '/nope', 'deflate' => false]], ResourceBudget::unlimited());
    }

    public function testMissingDirectoryIsRejected(): void
    {
        $this->expectException(ArchiveException::class);
        RecoveryPackageWriter::entries(['backups/x' => '/nonexistent-' . bin2hex(random_bytes(4))], '/tmp/readme');
    }
}
