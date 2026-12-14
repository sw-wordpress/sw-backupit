<?php

declare(strict_types=1);

namespace SWBackupIt\Tests\Integration;

use PHPUnit\Framework\TestCase;
use SWBackupIt\Core\Archive\SingleFileRestoreBuilder;
use SWBackupIt\Core\Exception\ConfigurationException;
use SWBackupIt\Core\Exception\SwbiException;
use SWBackupIt\Restore\Web\WebApp;
use SWBackupIt\Restore\Web\WebRequest;
use SWBackupIt\Restore\Web\WebResponse;
use SWBackupIt\Restore\Web\WebSetup;
use SWBackupIt\Tests\Support\TempDir;

/**
 * The password protected single-file restore written to a storage target: the builder embeds only the SHA-256 of the
 * password, and the wizard then signs in with the password instead of the one-time token file.
 */
final class SingleFileRestorePasswordTest extends TestCase
{
    use TempDir;

    private const PASSWORD = 'correct horse battery';
    private const BOOTSTRAP = __DIR__ . '/../../packages/restore/single/backupit-restore.php';

    public function testPasswordIsHashedWithSha256AndItsLengthIsChecked(): void
    {
        self::assertSame(hash('sha256', self::PASSWORD), SingleFileRestoreBuilder::hashPassword(self::PASSWORD));
        // Twelve characters, not bytes; leading/trailing spaces are part of the password.
        self::assertSame(hash('sha256', 'ääääääääääää'), SingleFileRestoreBuilder::hashPassword('ääääääääääää'));
        self::assertSame(hash('sha256', ' 12345678901'), SingleFileRestoreBuilder::hashPassword(' 12345678901'));
        foreach (['', 'elevenchars', "\xff\xfe\xfd\xfc\xfb\xfa\xf9\xf8\xf7\xf6\xf5\xf4", str_repeat('x', 257)] as $invalid) {
            try {
                SingleFileRestoreBuilder::hashPassword($invalid);
                self::fail('accepted an invalid password');
            } catch (ConfigurationException $exception) {
                self::assertStringContainsString('restore password', $exception->getMessage());
            }
        }
        self::assertSame(64, strlen(SingleFileRestoreBuilder::hashPassword(str_repeat('x', 256))));
    }

    public function testBuildEmbedsOnlyThePasswordHashAndAVerifiablePayload(): void
    {
        $app = $this->fakeApp();
        $output = $this->makeTempDir('out') . '/nested/backupit-restore.php';
        $hash = SingleFileRestoreBuilder::hashPassword(self::PASSWORD);

        self::assertSame(3, (new SingleFileRestoreBuilder(self::BOOTSTRAP))->build($app, $output, '1.2.3 <x>', $hash));

        $file = (string) file_get_contents($output);
        self::assertStringContainsString("define('SWBI_SINGLE_PASSWORD_SHA256', '" . $hash . "');", $file);
        self::assertStringContainsString("define('SWBI_SINGLE_VERSION', '1.2.3x');", $file);
        self::assertStringNotContainsString(self::PASSWORD, $file);
        self::assertStringNotContainsString('%%', substr($file, 0, (int) strpos($file, '__halt_compiler();')));
        $offset = (int) strpos($file, '__halt_compiler();') + strlen('__halt_compiler();');
        $payload = substr($file, $offset);
        self::assertSame(1, preg_match("/SWBI_SINGLE_PAYLOAD_SHA256', '([0-9a-f]{64})'/", $file, $match));
        self::assertSame($match[1], hash('sha256', $payload));
        $zipFile = $this->makeTempDir('zip') . '/payload.zip';
        file_put_contents($zipFile, $payload);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipFile));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        // A configured copy (config.php with a token hash, index.php) never ends up in the file.
        self::assertSame(['restore.css', 'src/Restore/X.php', 'vendor/autoload.php'], $names);
        self::assertSame([], glob(dirname($output) . '/*.p*-*') ?: [], 'no temporary files are left');

        // Without a password the distributable file keeps the token sign-in; the payload is reproducible.
        $plain = dirname($output) . '/plain.php';
        (new SingleFileRestoreBuilder(self::BOOTSTRAP))->build($app, $plain, '');
        self::assertStringContainsString("define('SWBI_SINGLE_PASSWORD_SHA256', '');", (string) file_get_contents($plain));
        self::assertStringContainsString("define('SWBI_SINGLE_VERSION', 'dev');", (string) file_get_contents($plain));
        self::assertSame($payload, substr((string) file_get_contents($plain), (int) strpos((string) file_get_contents($plain), '__halt_compiler();') + 18));
    }

    public function testBuildRejectsInvalidInput(): void
    {
        $app = $this->fakeApp();
        $output = $this->makeTempDir('out') . '/backupit-restore.php';
        $cases = [
            [self::BOOTSTRAP, $app, 'not-a-hash'],
            [self::BOOTSTRAP, $this->makeTempDir('empty'), null],
            [$this->makeTempDir('nobootstrap') . '/missing.php', $app, null],
        ];
        foreach ($cases as [$bootstrap, $directory, $hash]) {
            try {
                (new SingleFileRestoreBuilder($bootstrap))->build($directory, $output, '1.0', $hash);
                self::fail('built from invalid input');
            } catch (ConfigurationException) {
                self::assertFileDoesNotExist($output);
            }
        }
        $blocked = $this->makeTempDir('blocked');
        mkdir($blocked . '/backupit-restore.php');
        try {
            (new SingleFileRestoreBuilder(self::BOOTSTRAP))->build($app, $blocked . '/backupit-restore.php', '1.0');
            self::fail('replaced a directory');
        } catch (SwbiException $exception) {
            self::assertSame('The single-file restore cannot be written.', $exception->getMessage());
        }
        self::assertSame(['backupit-restore.php'], array_values(array_diff((array) scandir($blocked), ['.', '..'])));
    }

    public function testPasswordSignInAllowsRepeatedLoginsAndIsRateLimited(): void
    {
        $web = $this->passwordWizard();

        $page = $this->call($web, 'GET');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('name="password"', $page->body);
        self::assertStringContainsString('written to the storage target', $page->body);
        self::assertStringNotContainsString('backupit-restore-token.php', $page->body);

        // The token field and a trimmed password do not sign in.
        self::assertSame(401, $this->call($web, 'POST', ['a' => 'login'], ['token' => self::PASSWORD])->status);
        $wrong = $this->call($web, 'POST', ['a' => 'login'], ['password' => self::PASSWORD . ' ']);
        self::assertSame(401, $wrong->status);
        self::assertStringContainsString('The password is not valid.', $wrong->body);

        foreach ([1, 2] as $attempt) {
            $ok = $this->call($web, 'POST', ['a' => 'login'], ['password' => self::PASSWORD]);
            self::assertSame(303, $ok->status, 'login ' . $attempt);
            self::assertSame(1, preg_match('/swbi_restore=([0-9a-f]{64});/', $ok->cookies[0], $match));
            self::assertSame(200, $this->call($web, 'GET', [], [], $match[1])->status);
        }
        $logout = $this->call($web, 'GET', [], [], str_repeat('0', 64));
        self::assertStringContainsString('name="password"', $logout->body);

        for ($i = 0; $i < 3; $i++) {
            $this->call($web, 'POST', ['a' => 'login'], ['password' => 'wrong password!']);
        }
        $limited = $this->call($web, 'POST', ['a' => 'login'], ['password' => self::PASSWORD]);
        self::assertSame(429, $limited->status, 'the correct password is refused while logins are locked');
    }

    public function testPasswordWizardIsDisabledWhenLockedOrMisconfigured(): void
    {
        $web = $this->passwordWizard($state);
        file_put_contents($state . '/locked', 'x');
        self::assertSame(403, $this->call($web, 'GET')->status);
        self::assertSame(403, (new WebApp(['auth' => 'password', 'password_hash' => 'nope', 'state_dir' => $this->makeTempDir('st')]))->handle(new WebRequest('GET'))->status);

        $this->expectException(ConfigurationException::class);
        WebSetup::initializePassword($this->makeTempDir('app'), $this->makeTempDir('backups'), 'not-a-hash');
    }

    public function testNewCredentialsRevokeSessionsAndTheLock(): void
    {
        $web = $this->passwordWizard($state, $app, $backups);
        self::assertSame(303, $this->call($web, 'POST', ['a' => 'login'], ['password' => self::PASSWORD])->status);
        file_put_contents($state . '/locked', 'x');
        self::assertNotSame([], glob($state . '/sessions/*.json'));

        WebSetup::initializePassword($app, $backups, hash('sha256', 'another password'), $state);
        self::assertFileDoesNotExist($state . '/locked');
        self::assertSame([], glob($state . '/sessions/*.json'));
        $config = require $app . '/config.php';
        self::assertSame('password', $config['auth']);
        self::assertArrayNotHasKey('token_hash', $config);
        self::assertSame(0600, fileperms($app . '/config.php') & 0777);
    }

    private function fakeApp(): string
    {
        $app = $this->makeTempDir('app');
        mkdir($app . '/vendor');
        mkdir($app . '/src/Restore', 0775, true);
        file_put_contents($app . '/vendor/autoload.php', '<?php');
        file_put_contents($app . '/src/Restore/X.php', '<?php');
        file_put_contents($app . '/restore.css', 'body{}');
        file_put_contents($app . '/config.php', '<?php return [];');
        file_put_contents($app . '/index.php', '<?php');

        return $app;
    }

    private function passwordWizard(?string &$state = null, ?string &$app = null, ?string &$backups = null): WebApp
    {
        $app = $this->makeTempDir('app');
        $backups = $this->makeTempDir('backups');
        $state = $this->makeTempDir('above') . '/state';
        WebSetup::initializePassword($app, $backups, SingleFileRestoreBuilder::hashPassword(self::PASSWORD), $state, [$backups], $backups, 'en');
        $config = require $app . '/config.php';

        return new WebApp($config + ['app_dir' => $app]);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $post
     */
    private function call(WebApp $web, string $method, array $query = [], array $post = [], string $cookie = ''): WebResponse
    {
        return $web->handle(new WebRequest($method, $query, $post, $cookie === '' ? [] : ['swbi_restore' => $cookie]));
    }
}
