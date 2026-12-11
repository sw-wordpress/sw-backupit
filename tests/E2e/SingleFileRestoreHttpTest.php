<?php

declare(strict_types=1);

namespace SWBackupIt\Tests\E2e;

use PHPUnit\Framework\TestCase;
use SWBackupIt\Core\Archive\RecoveryPackageWriter;
use SWBackupIt\Core\Backup\BackupRunnerFactory;
use SWBackupIt\Core\Backup\JobFactory;
use SWBackupIt\Core\Backup\SourceInfo;
use SWBackupIt\Core\Database\ConnectionFactory;
use SWBackupIt\Core\Domain\BackupProfile;
use SWBackupIt\Core\Domain\JobStatus;
use SWBackupIt\Core\Job\FileJobRepository;
use SWBackupIt\Tests\Support\SiteFixture;
use SWBackupIt\Tests\Support\TempDir;
use SWBackupIt\Tests\Support\TestDatabase;

/**
 * The built backupit-restore.php behind PHP's web server: a full backup (files + database) is restored onto a
 * "new server" with a new domain and new database credentials, driven over HTTP like a browser.
 */
final class SingleFileRestoreHttpTest extends TestCase
{
    use SiteFixture;
    use TempDir;
    use TestDatabase;

    /** @var resource|null */
    private $server = null;
    private string $url = '';
    /** @var array<string, string> */
    private array $cookies = [];

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
    }

    private static function build(string $output): void
    {
        $root = dirname(__DIR__, 2);
        $app = sys_get_temp_dir() . '/swbi-single-app-' . bin2hex(random_bytes(4));
        exec('bash ' . escapeshellarg($root . '/bin/build-restore.sh') . ' ' . escapeshellarg($app) . ' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        exec(PHP_BINARY . ' ' . escapeshellarg($root . '/bin/build-restore-single.php') . ' ' . escapeshellarg($app) . ' ' . escapeshellarg($output) . ' 2>&1', $out, $code);
        \SWBackupIt\Core\Support\AtomicFile::removeTree($app);
        self::assertSame(0, $code, implode("\n", $out));
    }

    private function serve(string $docroot): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $this->server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $docroot], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $docroot);
        $this->url = 'http://127.0.0.1:' . $port . '/backupit-restore.php';
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100000);
        }
    }

    /**
     * @param array<string, string> $post
     * @param array<string, string> $headers
     * @return array{status: int, body: string, location: string}
     */
    private function http(string $query, array $post = [], array $headers = []): array
    {
        $lines = ['Cookie: ' . http_build_query($this->cookies, '', '; ')];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $options = ['method' => $post === [] && $headers === [] ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60];
        if ($options['method'] === 'POST') {
            $lines[] = 'Content-Type: application/x-www-form-urlencoded';
            $options['content'] = http_build_query($post);
        }
        $options['header'] = implode("\r\n", $lines);
        $body = (string) file_get_contents($this->url . $query, false, stream_context_create(['http' => $options]));
        $status = 0;
        $location = '';
        foreach ($http_response_header as $header) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $header, $match) === 1) {
                $status = (int) $match[1];
            } elseif (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $header, $match) === 1) {
                $this->cookies[$match[1]] = $match[2];
            } elseif (preg_match('/^Location: (.+)$/i', $header, $match) === 1) {
                $location = trim($match[1]);
            }
        }

        return ['status' => $status, 'body' => $body, 'location' => $location];
    }

    private static function csrf(string $body): string
    {
        self::assertSame(1, preg_match('/data-csrf="([0-9a-f]+)"/', $body, $match), $body);

        return $match[1];
    }

    public function testScriptWrittenWithAPasswordSignsInWithThePasswordOnly(): void
    {
        $docroot = $this->makeTempDir('above') . '/public_html';
        mkdir($docroot);
        $root = dirname(__DIR__, 2);
        $app = $this->makeTempDir('app') . '/app';
        exec('bash ' . escapeshellarg($root . '/bin/build-restore.sh') . ' ' . escapeshellarg($app) . ' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        $builder = new \SWBackupIt\Core\Archive\SingleFileRestoreBuilder($root . '/packages/restore/single/backupit-restore.php');
        $builder->build($app, $docroot . '/backupit-restore.php', '1.0', \SWBackupIt\Core\Archive\SingleFileRestoreBuilder::hashPassword('correct horse battery'));
        $this->serve($docroot);

        $login = $this->http('');
        self::assertSame(200, $login['status'], $login['body']);
        self::assertStringContainsString('name="password"', $login['body']);
        self::assertFileDoesNotExist($docroot . '/backupit-restore-token.php');
        self::assertSame(401, $this->http('?a=login', ['password' => 'wrong password!'])['status']);
        self::assertSame(303, $this->http('?a=login', ['password' => 'correct horse battery'])['status']);
        self::assertStringContainsString('data-csrf="', $this->http('')['body']);

        // Written again with a new password: the old one no longer signs in, open sessions end.
        $builder->build($app, $docroot . '/backupit-restore.php', '1.0', \SWBackupIt\Core\Archive\SingleFileRestoreBuilder::hashPassword('a brand new password'));
        self::assertStringContainsString('name="password"', $this->http('')['body']);
        self::assertSame(401, $this->http('?a=login', ['password' => 'correct horse battery'])['status']);
        self::assertSame(303, $this->http('?a=login', ['password' => 'a brand new password'])['status']);
        foreach (glob(dirname($docroot) . '/.backupit-restore-*', GLOB_ONLYDIR) ?: [] as $data) {
            \SWBackupIt\Core\Support\AtomicFile::removeTree($data);
        }
    }

    public function testDamagedUploadIsReportedInsteadOfAFatalError(): void
    {
        $docroot = $this->makeTempDir('broken');
        self::build($docroot . '/backupit-restore.php');
        $file = (string) file_get_contents($docroot . '/backupit-restore.php');
        file_put_contents($docroot . '/backupit-restore.php', substr($file, 0, -100));
        $this->serve($docroot);
        $page = $this->http('');
        self::assertSame(500, $page['status']);
        self::assertStringContainsString('Upload it again in binary mode', $page['body']);
    }

    public function testFullRestoreOntoANewServerWithNewDomainAndDatabase(): void
    {
        // The old website: files and database, backed up into a recovery package.
        $site = $this->makeTempDir('oldsite');
        $files = $this->buildSiteFiles($site);
        $oldDb = $this->createDatabase();
        $this->seedSiteDatabase(ConnectionFactory::create($oldDb));
        $work = $this->makeTempDir('work');
        $profile = BackupProfile::fromArray(['id' => 1, 'name' => 'full', 'type' => 'full', 'volume_size_bytes' => 400000, 'limits' => ['time_budget_seconds' => 5]]);
        $runner = BackupRunnerFactory::createFileBased($work . '/jobs', new SourceInfo($site, $work . '/staging', 'https://old.example.com', 'https://old.example.com', '6.8', 'wp_', $oldDb));
        $job = (new JobFactory())->create($profile);
        (new FileJobRepository($work . '/jobs'))->create($job);
        self::assertSame(JobStatus::Completed, $runner->runToCompletion($job->id, 5.0));

        // The new server: an empty web directory with the script and the package, a new empty database.
        $docroot = $this->makeTempDir('above') . '/public_html';
        mkdir($docroot);
        self::build($docroot . '/backupit-restore.php');
        $package = 'sw-backupit-recovery-' . $job->backupId . '.zip';
        $output = fopen($docroot . '/' . $package, 'wb');
        self::assertIsResource($output);
        (new RecoveryPackageWriter())->write($output, ['backups/' . $job->backupId => $work . '/staging/' . $job->backupId], "README\n");
        fclose($output);
        $newDb = $this->createDatabase();
        $this->serve($docroot);

        $login = $this->http('');
        self::assertStringContainsString('backupit-restore-token.php', $login['body']);
        self::assertSame(1, preg_match('/^([0-9a-f]{48})$/m', (string) file_get_contents($docroot . '/backupit-restore-token.php'), $token));
        [$tokenStatus, $tokenBody] = $this->httpFile('/backupit-restore-token.php');
        self::assertSame(404, $tokenStatus);
        self::assertStringNotContainsString($token[1], $tokenBody, 'the token file reveals nothing over HTTP');
        self::assertSame(303, $this->http('?a=login', ['token' => $token[1]])['status']);
        self::assertSame([], glob($docroot . '/.backupit-restore-*'), 'the working directory lies above the web directory');

        $list = $this->http('');
        self::assertStringContainsString($package, $list['body']);
        $csrf = self::csrf($list['body']);
        self::assertSame(303, $this->http('?a=extract', ['csrf' => $csrf, 'archive' => $package])['status']);
        $tick = [];
        for ($i = 0; $i < 20 && ($tick['status'] ?? '') !== 'completed'; $i++) {
            $tick = json_decode($this->http('?a=extract_tick', [], ['X-CSRF-Token' => $csrf])['body'], true);
            self::assertIsArray($tick);
            self::assertNotSame('failed', $tick['status'], (string) json_encode($tick));
        }
        $form = $this->http((string) $tick['next'])['body'];
        self::assertStringContainsString('value="http://127.0.0.1:', $form, 'the new URL is suggested from this server');

        $newUrl = 'https://new.example.org/blog';
        $preflight = $this->http('?a=preflight', [
            'csrf' => $csrf, 'backup_id' => $job->backupId, 'restore_files' => '1', 'target' => (string) realpath($docroot), 'confirm_target' => (string) realpath($docroot),
            'overwrite' => 'if_different', 'restore_database' => '1', 'db_host' => $newDb->host, 'db_port' => (string) $newDb->port, 'db_name' => $newDb->name,
            'confirm_db' => $newDb->name, 'db_user' => $newDb->user, 'db_password' => $newDb->password, 'old_url' => 'https://old.example.com', 'new_url' => $newUrl,
            'old_path' => $site, 'new_path' => (string) realpath($docroot),
        ]);
        self::assertSame(200, $preflight['status'], $preflight['body']);
        self::assertStringContainsString('Creating, writing and dropping tables works.', $preflight['body']);
        self::assertSame(303, $this->http('?a=start', ['csrf' => $csrf])['status']);
        $status = '';
        for ($i = 0; $i < 100 && $status !== 'completed'; $i++) {
            $run = json_decode($this->http('?a=tick', [], ['X-CSRF-Token' => $csrf])['body'], true);
            self::assertIsArray($run);
            $status = (string) $run['status'];
            self::assertNotSame('failed', $status, (string) json_encode($run));
        }

        foreach ($files as $path => $contents) {
            if ($path !== 'wp-config.php') {
                self::assertSame($contents, file_get_contents($docroot . '/' . $path), $path);
            }
        }
        $config = (string) file_get_contents($docroot . '/wp-config.php');
        self::assertStringContainsString("'" . $newDb->name . "'", $config);
        $pdo = ConnectionFactory::create($newDb);
        self::assertSame($newUrl, $pdo->query("SELECT option_value FROM wp_options WHERE option_name = 'siteurl'")?->fetchColumn());

        $finish = $this->http('?a=finish', ['csrf' => $csrf]);
        self::assertStringContainsString('Delete the recovery packages', $finish['body']);
        self::assertSame([], glob(dirname($docroot) . '/.backupit-restore-*'));
        self::assertFileDoesNotExist($docroot . '/backupit-restore-token.php');
        self::assertSame(410, $this->http('')['status']);
    }

    /**
     * @return array{int, string}
     */
    private function httpFile(string $path): array
    {
        $body = (string) @file_get_contents(dirname($this->url) . $path, false, stream_context_create(['http' => ['ignore_errors' => true]]));

        return [(int) substr((string) ($http_response_header[0] ?? ''), 9, 3), $body];
    }
}
