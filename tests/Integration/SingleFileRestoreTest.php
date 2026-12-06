<?php

declare(strict_types=1);

namespace SWBackupIt\Tests\Integration;

use PHPUnit\Framework\TestCase;
use SWBackupIt\Core\Archive\RecoveryPackageWriter;
use SWBackupIt\Core\Domain\JobStatus;
use SWBackupIt\Core\Exception\SwbiException;
use SWBackupIt\Core\Support\ResourceBudget;
use SWBackupIt\Restore\Config\WpConfigEditor;
use SWBackupIt\Restore\Web\ArchiveCatalog;
use SWBackupIt\Restore\Web\ArchiveExtractor;
use SWBackupIt\Restore\Web\EnvironmentCheck;
use SWBackupIt\Restore\Web\WebApp;
use SWBackupIt\Restore\Web\WebRequest;
use SWBackupIt\Restore\Web\WebResponse;
use SWBackupIt\Restore\Web\WebSetup;
use SWBackupIt\Tests\Support\FilesBackupFixture;

/**
 * The single-file restore (backupit-restore.php): recovery packages next to the script, extraction in steps,
 * prefilled migration, environment check before the start and self removal afterwards.
 */
final class SingleFileRestoreTest extends TestCase
{
    use FilesBackupFixture;

    private string $root = '';
    private string $data = '';
    private string $package = '';
    private string $token = '';
    private string $backupId = '';
    private WebApp $web;

    private function setUpPackage(): void
    {
        $runner = $this->setUpFilesBackup();
        $job = $this->newJob();
        self::assertSame(JobStatus::Completed, $runner->runToCompletion($job->id, 5.0));
        $this->backupId = $job->backupId;
        $this->root = $this->makeTempDir('docroot');
        $this->package = 'sw-backupit-recovery-' . $this->backupId . '.zip';
        $output = fopen($this->root . '/' . $this->package, 'wb');
        self::assertIsResource($output);
        (new RecoveryPackageWriter())->write($output, ['backups/' . $this->backupId => $this->staging . '/' . $this->backupId], "README\n");
        fclose($output);
        file_put_contents($this->root . '/backupit-restore.php', '<?php // script');
        file_put_contents($this->root . '/backupit-restore-token.php', '<?php exit; ?> token');
        $zip = new \ZipArchive();
        $zip->open($this->root . '/photos.zip', \ZipArchive::CREATE);
        $zip->addFromString('a.jpg', 'x');
        $zip->close();

        // Like the bootstrap: the working directory lies outside the restore target (here: next to the document root).
        $this->data = $this->makeTempDir('above') . '/.backupit-restore-' . bin2hex(random_bytes(4));
        mkdir($this->data . '/app', 0700, true);
        mkdir($this->data . '/backups', 0700);
        file_put_contents($this->data . '/app/restore.js', '// js');
        $this->token = WebSetup::initialize($this->data . '/app', $this->data . '/backups', 3600, $this->data . '/state', [$this->root], $this->root);
        $config = require $this->data . '/app/config.php';
        $this->web = new WebApp($config + [
            'app_dir' => $this->data . '/app', 'archives_dir' => $this->root, 'data_dir' => $this->data,
            'token_file' => $this->root . '/backupit-restore-token.php', 'script' => $this->root . '/backupit-restore.php',
        ]);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $post
     * @param array<string, mixed> $server
     */
    private function call(string $method, array $query = [], array $post = [], string $cookie = '', array $server = []): WebResponse
    {
        return $this->web->handle(new WebRequest($method, $query, $post, $cookie === '' ? [] : ['swbi_restore' => $cookie], $server));
    }

    /**
     * @return array{string, string} session id, csrf
     */
    private function login(): array
    {
        $response = $this->call('POST', ['a' => 'login'], ['token' => $this->token]);
        self::assertSame(303, $response->status);
        preg_match('/swbi_restore=([0-9a-f]{64});/', $response->cookies[0], $match);
        $auth = (new \ReflectionClass($this->web))->getProperty('auth')->getValue($this->web);

        return [$match[1], (string) $auth->session($match[1])['csrf']];
    }

    public function testLoginNamesTheTokenFileAndTheListIsPrivate(): void
    {
        $this->setUpPackage();
        $page = $this->call('GET');
        self::assertStringContainsString('backupit-restore-token.php', $page->body);
        self::assertStringNotContainsString($this->package, $page->body);

        [$session] = $this->login();
        $list = $this->call('GET', [], [], $session)->body;
        self::assertStringContainsString($this->package, $list);
        self::assertStringContainsString('https://old.example.com', $list);
        self::assertStringContainsString('photos.zip', $list);
        self::assertStringContainsString('Not an sw-backupit recovery package', $list);
        self::assertStringContainsString('class="steps"', $list);
    }

    public function testOnlyListedRecoveryPackagesCanBeOpened(): void
    {
        $this->setUpPackage();
        [$session, $csrf] = $this->login();
        foreach (['../' . basename($this->root) . '/' . $this->package, '/etc/passwd', 'photos.zip', 'missing.zip'] as $name) {
            self::assertSame(400, $this->call('GET', ['a' => 'archive', 'f' => $name], [], $session)->status, $name);
            self::assertSame(400, $this->call('POST', ['a' => 'extract'], ['csrf' => $csrf, 'archive' => $name], $session)->status, $name);
        }
        self::assertSame(409, $this->call('POST', ['a' => 'extract_tick'], ['csrf' => $csrf], $session)->status);
    }

    public function testFullFlowExtractsChecksRestoresAndRemovesItself(): void
    {
        $this->setUpPackage();
        [$session, $csrf] = $this->login();
        $details = $this->call('GET', ['a' => 'archive', 'f' => $this->package], [], $session);
        self::assertSame(200, $details->status, $details->body);
        self::assertStringContainsString($this->backupId, $details->body);

        self::assertSame(303, $this->call('POST', ['a' => 'extract'], ['csrf' => $csrf, 'archive' => $this->package], $session)->status);
        self::assertStringContainsString('data-extract="1"', $this->call('GET', ['a' => 'extracting'], [], $session)->body);
        $tick = [];
        for ($i = 0; $i < 20 && ($tick['status'] ?? '') !== 'completed'; $i++) {
            $tick = json_decode($this->call('POST', ['a' => 'extract_tick'], ['csrf' => $csrf], $session)->body, true);
            self::assertNotSame('failed', $tick['status'], (string) json_encode($tick));
        }
        self::assertSame('?a=backup&id=' . $this->backupId, $tick['next']);
        self::assertFileExists($this->data . '/backups/' . $this->backupId . '/manifest.json');

        $server = ['HTTP_HOST' => 'new.example.org', 'HTTPS' => 'on', 'SCRIPT_NAME' => '/blog/backupit-restore.php'];
        $form = $this->call('GET', ['a' => 'backup', 'id' => $this->backupId], [], $session, $server)->body;
        self::assertStringContainsString('value="' . $this->root . '"', $form);

        $plan = [
            'csrf' => $csrf, 'backup_id' => $this->backupId, 'restore_files' => '1', 'target' => $this->root, 'confirm_target' => (string) realpath($this->root),
            'old_url' => 'https://old.example.com', 'new_url' => 'https://new.example.org/blog',
        ];
        $preflight = $this->call('POST', ['a' => 'preflight'], $plan, $session);
        self::assertSame(200, $preflight->status, $preflight->body);
        self::assertStringContainsString('Environment check', $preflight->body);
        self::assertStringContainsString('https://old.example.com → https://new.example.org/blog', $preflight->body);
        self::assertSame(303, $this->call('POST', ['a' => 'start'], ['csrf' => $csrf], $session)->status);

        $status = '';
        for ($i = 0; $i < 50 && $status !== 'completed'; $i++) {
            $run = json_decode($this->web->handle(new WebRequest('POST', ['a' => 'tick'], [], ['swbi_restore' => $session], ['HTTP_X_CSRF_TOKEN' => $csrf]))->body, true);
            $status = $run['status'];
            self::assertNotSame('failed', $status, (string) json_encode($run));
        }
        $restored = $this->snapshotTree($this->root);
        foreach ($this->snapshotTree($this->site) as $path => $hash) {
            self::assertSame($hash, $restored[$path] ?? null, $path);
        }

        $finish = $this->call('POST', ['a' => 'finish'], ['csrf' => $csrf], $session);
        self::assertStringContainsString('Delete the recovery packages', $finish->body);
        self::assertDirectoryDoesNotExist($this->data);
        self::assertFileDoesNotExist($this->root . '/backupit-restore-token.php');
        self::assertStringContainsString('410', (string) file_get_contents($this->root . '/backupit-restore.php'));
        self::assertFileExists($this->root . '/' . $this->package, 'the operator\'s packages stay');
    }

    public function testMigrationAndDatabaseAreSuggestedFromThisServer(): void
    {
        $this->setUpPackage();
        file_put_contents($this->root . '/wp-config.php', "<?php\ndefine('DB_NAME', 'newsite');\ndefine('DB_USER', 'newuser');\ndefine('DB_PASSWORD', 'secret');\ndefine('DB_HOST', 'db.internal');\n");
        $defaults = (new \ReflectionMethod($this->web, 'defaults'))->invoke($this->web, new WebRequest('GET', [], [], [], ['HTTP_HOST' => 'new.example.org', 'HTTPS' => 'on', 'SCRIPT_NAME' => '/blog/backupit-restore.php']));
        self::assertSame(['new_url' => 'https://new.example.org/blog', 'new_path' => $this->root, 'db_host' => 'db.internal', 'db_name' => 'newsite', 'db_user' => 'newuser'], $defaults);
        $hostile = (new \ReflectionMethod($this->web, 'defaults'))->invoke($this->web, new WebRequest('GET', [], [], [], ['HTTP_HOST' => 'evil.example"><script>', 'SCRIPT_NAME' => '/x.php']));
        self::assertSame('', $hostile['new_url'], 'an invalid Host header is not used');

        [, $csrf] = $this->login();
        $manifest = ['backup_id' => $this->backupId, 'created_at' => 'now', 'type' => 'full', 'source' => ['site_url' => 'https://old.example.com', 'root_path' => '/old', 'table_prefix' => 'wp_'], 'files' => ['count' => 1], 'database' => ['parts' => []]];
        $form = \SWBackupIt\Restore\Web\View::backup($manifest, ['csrf' => $csrf], $this->root, '', $defaults);
        foreach (['value="https://new.example.org/blog"', 'value="db.internal"', 'value="newsite"', 'value="newuser"', 'value="https://old.example.com"', 'value="/old"'] as $value) {
            self::assertStringContainsString($value, $form);
        }
        self::assertStringNotContainsString('secret', $form, 'the password of wp-config.php is never shown');
    }

    public function testFailedEnvironmentCheckBlocksTheStart(): void
    {
        $this->setUpPackage();
        [$session, $csrf] = $this->login();
        $this->call('POST', ['a' => 'extract'], ['csrf' => $csrf, 'archive' => $this->package], $session);
        $this->call('POST', ['a' => 'extract_tick'], ['csrf' => $csrf], $session);
        $plan = [
            'csrf' => $csrf, 'backup_id' => $this->backupId, 'restore_files' => '1', 'target' => $this->root, 'confirm_target' => (string) realpath($this->root),
            'restore_database' => '1', 'db_host' => '127.0.0.1', 'db_port' => '1', 'db_name' => 'site', 'confirm_db' => 'site', 'db_user' => 'u', 'db_password' => 'p',
        ];
        $preflight = $this->call('POST', ['a' => 'preflight'], $plan, $session);
        self::assertStringContainsString('Environment check failed', $preflight->body);
        self::assertStringContainsString('Cannot connect with these settings', $preflight->body);
        self::assertStringNotContainsString('name="csrf" value="' . $csrf . '"><button class="danger"', $preflight->body);
        self::assertSame(400, $this->call('POST', ['a' => 'start'], ['csrf' => $csrf], $session)->status);
    }

    public function testExtractorRejectsSymlinksAndUnsafeNames(): void
    {
        $root = $this->makeTempDir('unsafe');
        $id = '0b1c6f0e-8f4c-4a8e-9d2e-3c1b2a4d5e6f';
        $zip = new \ZipArchive();
        $zip->open($root . '/link.zip', \ZipArchive::CREATE);
        $zip->addFromString('backups/' . $id . '/manifest.json', '/etc/passwd');
        $zip->setExternalAttributesName('backups/' . $id . '/manifest.json', \ZipArchive::OPSYS_UNIX, (0120777 << 16));
        $zip->close();
        $zip->open($root . '/names.zip', \ZipArchive::CREATE);
        $zip->addFromString('backups/' . $id . '/a/../../../escape.txt', 'x');
        $zip->addFromString('README.txt', 'ignored');
        $zip->close();

        foreach (['link.zip' => 'symbolic link', 'names.zip' => 'Unsafe path'] as $name => $message) {
            try {
                (new ArchiveExtractor($root . '/' . $name, $root . '/out-' . $name))->extract(0, new ResourceBudget(5.0));
                self::fail($name . ' was extracted');
            } catch (SwbiException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
        self::assertFileDoesNotExist($root . '/escape.txt');
        self::assertFileDoesNotExist(dirname($root) . '/escape.txt');
    }

    public function testExtractionContinuesWhereTheBudgetEnded(): void
    {
        $this->setUpPackage();
        $extractor = new ArchiveExtractor($this->root . '/' . $this->package, $this->data . '/backups');
        $first = $extractor->extract(0, new ResourceBudget(0.0));
        self::assertFalse($first['done']);
        self::assertSame(0, $first['next']);
        $rest = $extractor->extract($first['next'], new ResourceBudget(10.0));
        self::assertTrue($rest['done']);
        self::assertSame($rest['total'], $rest['next']);
    }

    public function testCatalogPicksTheBackupNoOtherDependsOn(): void
    {
        $base = ['backup_id' => 'a', 'created_at' => '2026-12-01T00:00:00Z', 'type' => 'full', 'source' => ['site_url' => 'https://x']];
        $child = ['backup_id' => 'b', 'created_at' => '2026-11-01T00:00:00Z', 'type' => 'incremental', 'chain' => ['requires' => ['a']], 'encryption' => ['x' => 1]];
        $main = ArchiveCatalog::main(['a' => $base, 'b' => $child]);
        self::assertSame('b', $main['id']);
        self::assertTrue($main['encrypted']);
        self::assertSame([], (new ArchiveCatalog($this->makeTempDir('empty')))->list());
    }

    public function testEnvironmentCheckReportsMissingSpaceAndWritePermission(): void
    {
        $target = $this->makeTempDir('readonly');
        chmod($target, 0500);
        try {
            $checks = (new EnvironmentCheck())->run(['target' => $target, 'restore_files' => true, 'restore_database' => false, 'db' => null], false, PHP_INT_MAX >> 2);
        } finally {
            chmod($target, 0700);
        }
        $status = array_column($checks, 'status', 'label');
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            self::assertSame('error', $status['Target directory writable']);
        }
        self::assertContains($status['Free disk space'], ['error', 'warning']);
        self::assertFalse(EnvironmentCheck::passed($checks));
        self::assertTrue(EnvironmentCheck::passed([['label' => 'x', 'status' => 'warning', 'message' => '']]));
    }

    public function testWpConfigConstantsAreReadWithoutExecutingTheFile(): void
    {
        $dir = $this->makeTempDir('config');
        file_put_contents($dir . '/wp-config.php', "<?php\ndefine( 'DB_NAME', 'site\\'s' );\ndefine(\"DB_USER\", \"admin\");\ndefine('DB_HOST', \"\$host\");\nexit('never run');\n");
        $config = new WpConfigEditor($dir . '/wp-config.php');
        self::assertSame("site's", $config->constant('DB_NAME'));
        self::assertSame('admin', $config->constant('DB_USER'));
        self::assertNull($config->constant('DB_HOST'), 'interpolated values are not guessed');
        self::assertNull($config->constant('AUTH_KEY'), 'only whitelisted constants');
        self::assertNull((new WpConfigEditor($dir . '/missing.php'))->constant('DB_NAME'));
    }
}
