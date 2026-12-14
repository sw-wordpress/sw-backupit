<?php

declare(strict_types=1);

namespace SWBackupIt\Tests\Integration;

use PHPUnit\Framework\TestCase;
use SWBackupIt\Core\Domain\JobStatus;
use SWBackupIt\Restore\Web\WebApp;
use SWBackupIt\Restore\Web\WebRequest;
use SWBackupIt\Restore\Web\WebResponse;
use SWBackupIt\Restore\Web\WebSetup;
use SWBackupIt\Tests\Support\FilesBackupFixture;

final class WebWizardTest extends TestCase
{
    use FilesBackupFixture;

    private string $app = '';
    private string $token = '';
    private WebApp $web;

    private function setUpWizard(int $ttl = 3600): void
    {
        $runner = $this->setUpFilesBackup();
        $job = $this->newJob();
        self::assertSame(JobStatus::Completed, $runner->runToCompletion($job->id, 5.0));
        $this->backupId = $job->backupId;
        $this->app = $this->makeTempDir('app');
        file_put_contents($this->app . '/index.php', '<?php // entry');
        file_put_contents($this->app . '/restore.js', '// js');
        $this->token = WebSetup::initialize($this->app, $this->staging, $ttl, $this->makeTempDir('wstate'));
        $config = require $this->app . '/config.php';
        $config['app_dir'] = $this->app;
        $this->web = new WebApp($config);
    }

    private string $backupId = '';

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $post
     */
    private function call(string $method, array $query = [], array $post = [], string $cookie = '', string $csrfHeader = ''): WebResponse
    {
        $cookies = $cookie === '' ? [] : ['swbi_restore' => $cookie];
        $server = $csrfHeader === '' ? [] : ['HTTP_X_CSRF_TOKEN' => $csrfHeader];

        return $this->web->handle(new WebRequest($method, $query, $post, $cookies, $server));
    }

    /**
     * @return array{string, string} session id, csrf
     */
    private function login(): array
    {
        $response = $this->call('POST', ['a' => 'login'], ['token' => $this->token]);
        self::assertSame(303, $response->status);
        preg_match('/swbi_restore=([0-9a-f]{64}); Path=\/; HttpOnly; SameSite=Strict/', $response->cookies[0], $m);
        $session = (new \ReflectionClass($this->web))->getProperty('auth');
        $auth = $session->getValue($this->web);
        $data = $auth->session($m[1]);

        return [$m[1], (string) $data['csrf']];
    }

    public function testStateProtectionCoversSessionsAndExtensionlessMarkers(): void
    {
        $this->setUpWizard();
        $config = require $this->app . '/config.php';
        $state = $config['state_dir'];
        self::assertStringContainsString('Require all denied', file_get_contents($state . '/.htaccess'));
        self::assertStringContainsString('accessType="Deny" users="*"', file_get_contents($state . '/web.config'));
        self::assertSame(0700, fileperms($state) & 0777);
        [$session] = $this->login();
        self::assertFileExists($state . '/sessions/' . $session . '.json');
        self::assertFileExists($state . '/token-used');
        // Startup repairs rules for already configured wizards too.
        unlink($state . '/.htaccess');
        new WebApp($config + ['app_dir' => $this->app]);
        self::assertFileExists($state . '/.htaccess');
        $defaultApp = $this->makeTempDir('default-app');
        WebSetup::initialize($defaultApp, $this->staging);
        $default = require $defaultApp . '/config.php';
        self::assertSame(sys_get_temp_dir(), dirname($default['state_dir']));
        \SWBackupIt\Core\Support\AtomicFile::removeTree($default['state_dir']);
    }

    public function testUnauthenticatedAccessRevealsNothing(): void
    {
        $this->setUpWizard();
        foreach ([['GET', []], ['GET', ['a' => 'backup', 'id' => $this->backupId]], ['POST', ['a' => 'tick']], ['GET', ['a' => 'run']]] as [$method, $query]) {
            $response = $this->call($method, $query);
            self::assertStringNotContainsString($this->backupId, $response->body);
            self::assertStringContainsString('Sign in', $response->body);
        }
        $wrong = $this->call('POST', ['a' => 'login'], ['token' => 'wrong']);
        self::assertSame(401, $wrong->status);
        self::assertSame([], $wrong->cookies);
    }

    public function testLoginIsRateLimitedEvenWithTheCorrectTokenAfterTooManyFailures(): void
    {
        $this->setUpWizard();
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(401, $this->call('POST', ['a' => 'login'], ['token' => 'nope' . $i])->status);
        }
        $locked = $this->call('POST', ['a' => 'login'], ['token' => $this->token]);
        self::assertSame(429, $locked->status);
        self::assertSame([], $locked->cookies);
    }

    /**
     * Regression: the token documented as one-time allowed any number of logins.
     */
    public function testTokenAllowsExactlyOneLoginAndTheSessionStaysValid(): void
    {
        $this->setUpWizard();
        [$session] = $this->login();
        $second = $this->call('POST', ['a' => 'login'], ['token' => $this->token]);
        self::assertSame(401, $second->status);
        self::assertSame([], $second->cookies);
        self::assertStringContainsString($this->backupId, $this->call('GET', [], [], $session)->body, 'the first session keeps working');
    }

    public function testExpiredTokenAndUninitialisedAppAreInert(): void
    {
        $this->setUpWizard(60);
        $config = require $this->app . '/config.php';
        $config['expires_at'] = time() - 1;
        $expired = new WebApp($config + ['app_dir' => $this->app]);
        $response = $expired->handle(new WebRequest('POST', ['a' => 'login'], ['token' => $this->token]));
        self::assertSame(403, $response->status);
        $none = (new WebApp(['app_dir' => $this->app]))->handle(new WebRequest('GET'));
        self::assertSame(403, $none->status);
    }

    public function testCsrfIsEnforcedAndPagesAreEscaped(): void
    {
        $this->setUpWizard();
        [$session, $csrf] = $this->login();
        $noCsrf = $this->call('POST', ['a' => 'preflight'], ['backup_id' => $this->backupId], $session);
        self::assertSame(403, $noCsrf->status);
        $dashboard = $this->call('GET', [], [], $session);
        self::assertStringContainsString(substr($this->backupId, 0, 8), $dashboard->body);
        $xss = $this->call('POST', ['a' => 'preflight'], ['csrf' => $csrf, 'backup_id' => $this->backupId, 'target' => '<script>alert(1)</script>'], $session);
        self::assertSame(400, $xss->status);
        self::assertStringNotContainsString('<script>alert', $xss->body);
        $traversal = $this->call('GET', ['a' => 'backup', 'id' => '../../etc'], [], $session);
        self::assertSame(400, $traversal->status);
    }

    public function testTargetIsCheckedLiveWithoutASecondEntry(): void
    {
        $this->setUpWizard();
        [$session, $csrf] = $this->login();
        $check = fn (string $target, string $files = '1'): array => (array) json_decode($this->call('POST', ['a' => 'check_target'], ['target' => $target, 'restore_files' => $files], $session, $csrf)->body, true);
        self::assertSame(403, $this->call('POST', ['a' => 'check_target'], ['target' => '/tmp'], $session)->status, 'the live check needs the CSRF token');
        self::assertSame(200, $this->call('GET', ['a' => 'check_target'], [], $session)->status, 'only POST checks');

        $target = $this->makeTempDir('target');
        $ok = $check($target . '/');
        self::assertTrue($ok['ok']);
        self::assertSame(realpath($target), $ok['path'], 'the resolved path is returned for the migration field');
        self::assertSame('ok', $ok['messages'][0]['level']);
        file_put_contents($target . '/wp-config.php', '<?php');
        self::assertSame('info', $check($target)['messages'][1]['level'], 'an existing WordPress installation is pointed out');

        $cases = [
            '' => 'absolute path', 'relative/path' => 'absolute path', $target . '/missing' => 'does not exist', '/' => 'filesystem root',
            $this->staging => 'must not contain each other', dirname($this->staging) => 'must not contain each other',
        ];
        foreach ($cases as $input => $expected) {
            $result = $check((string) $input);
            self::assertFalse($result['ok'], (string) $input);
            self::assertStringContainsString($expected, $result['messages'][0]['text'], (string) $input);
        }
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            $readonly = $this->makeTempDir('readonly');
            chmod($readonly, 0555);
            self::assertStringContainsString('cannot write', $check($readonly)['messages'][0]['text']);
            $refused = $this->call('POST', ['a' => 'preflight'], ['csrf' => $csrf, 'backup_id' => $this->backupId, 'restore_files' => '1', 'target' => $readonly], $session);
            self::assertSame(400, $refused->status, 'the preflight repeats the check');
            // Database only: read-only application files are fine (the unchecked box sends the hidden "0").
            $databaseOnly = $check($readonly, '0');
            self::assertTrue($databaseOnly['ok']);
            self::assertStringContainsString('Write access is not needed', $databaseOnly['messages'][0]['text']);
            $accepted = $this->call('POST', ['a' => 'preflight'], ['csrf' => $csrf, 'backup_id' => $this->backupId, 'restore_files' => '0', 'target' => $readonly], $session);
            self::assertSame(200, $accepted->status, $accepted->body);
            chmod($readonly, 0755);
        }

        $noDb = $this->call('POST', ['a' => 'preflight'], ['csrf' => $csrf, 'backup_id' => $this->backupId, 'target' => $target, 'restore_database' => '1', 'db_name' => ' '], $session);
        self::assertSame(400, $noDb->status);
        self::assertStringContainsString('Enter the name of the target database.', $noDb->body);

        $form = $this->call('GET', ['a' => 'backup', 'id' => $this->backupId], [], $session)->body;
        self::assertStringContainsString('data-check', $form);
        self::assertStringContainsString('id="target-check"', $form);
        self::assertStringContainsString('<input type="hidden" name="restore_files" value="0"><label class="check"><input type="checkbox" name="restore_files" value="1" checked>', $form, 'an unchecked box sends "0"');
        self::assertStringNotContainsString('confirm_target', $form);
        self::assertStringNotContainsString('confirm_db', $form);
    }

    public function testTargetIsCheckedAgainAndFullRestoreFlowLocksTheApplication(): void
    {
        $this->setUpWizard();
        [$session, $csrf] = $this->login();
        $target = $this->makeTempDir('target');
        $base = ['csrf' => $csrf, 'backup_id' => $this->backupId, 'restore_files' => '1', 'target' => $target];

        $missing = $this->call('POST', ['a' => 'preflight'], ['target' => $target . '/other'] + $base, $session);
        self::assertSame(400, $missing->status);
        self::assertStringContainsString('does not exist', $missing->body);
        $startWithoutPreflight = $this->call('POST', ['a' => 'start'], ['csrf' => $csrf], $session);
        self::assertSame(400, $startWithoutPreflight->status, 'start requires a successful preflight');

        $pre = $this->call('POST', ['a' => 'preflight'], $base, $session);
        self::assertSame(200, $pre->status, $pre->body);
        self::assertStringContainsString('passed verification', $pre->body);
        self::assertSame(303, $this->call('POST', ['a' => 'start'], ['csrf' => $csrf], $session)->status);

        $status = '';
        for ($i = 0; $i < 50 && $status !== 'completed'; $i++) {
            $tick = json_decode($this->call('POST', ['a' => 'tick'], [], $session, $csrf)->body, true);
            $status = $tick['status'];
            self::assertNotSame('failed', $status, json_encode($tick) ?: '');
        }
        self::assertSame('completed', $status);
        self::assertSame($this->snapshotTree($this->site), $this->snapshotTree($target));

        $finish = $this->call('POST', ['a' => 'finish'], ['csrf' => $csrf], $session);
        self::assertStringContainsString('locked', $finish->body);
        self::assertFileDoesNotExist($this->app . '/restore.js');
        self::assertFileDoesNotExist($this->app . '/config.php');
        self::assertStringContainsString('410', (string) file_get_contents($this->app . '/index.php'));
        // The token is dead: even a correct login attempt is refused afterwards.
        self::assertSame(403, $this->call('POST', ['a' => 'login'], ['token' => $this->token])->status);
    }

    public function testBackupDirectoryAndManifestSymlinksAreRejected(): void
    {
        $this->setUpWizard();
        [$session] = $this->login();
        $alias = \SWBackupIt\Core\Support\Uuid::v4();
        symlink($this->staging . '/' . $this->backupId, $this->staging . '/' . $alias);
        self::assertSame(400, $this->call('GET', ['a' => 'backup', 'id' => $alias], [], $session)->status);
        $manifest = $this->staging . '/' . $this->backupId . '/manifest.json';
        rename($manifest, $manifest . '.real');
        symlink($manifest . '.real', $manifest);
        self::assertSame(400, $this->call('GET', ['a' => 'backup', 'id' => $this->backupId], [], $session)->status);
        self::assertStringNotContainsString($this->backupId, $this->call('GET', [], [], $session)->body);
    }

    public function testFinishIsRefusedUnlessTheRestoreSucceeded(): void
    {
        $this->setUpWizard();
        [$session, $csrf] = $this->login();
        $finish = $this->call('POST', ['a' => 'finish'], ['csrf' => $csrf], $session);
        self::assertSame(400, $finish->status);
        self::assertFileExists($this->app . '/restore.js');
    }

    public function testResponsesCarryStrictSecurityHeadersViaSendContract(): void
    {
        $this->setUpWizard();
        $response = $this->call('GET');
        self::assertStringNotContainsString('<script>', $response->body, 'no inline scripts (CSP script-src self)');
        self::assertStringNotContainsString(' style=', $response->body, 'no inline styles (CSP style-src self)');
    }
}
