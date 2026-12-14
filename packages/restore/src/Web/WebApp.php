<?php

declare(strict_types=1);

namespace SWBackupIt\Restore\Web;

use SWBackupIt\Core\Crypto\StaticKeyProvider;
use SWBackupIt\Core\Database\ConnectionConfig;
use SWBackupIt\Core\Exception\SwbiException;
use SWBackupIt\Core\Support\AtomicFile;
use SWBackupIt\Core\Support\Bytes;
use SWBackupIt\Core\Support\PathGuard;
use SWBackupIt\Core\Support\ResourceBudget;
use SWBackupIt\Core\Support\Uuid;
use SWBackupIt\Restore\Backup\BackupSet;
use SWBackupIt\Restore\Backup\Verifier;
use SWBackupIt\Restore\Config\WpConfigEditor;
use SWBackupIt\Restore\Files\Comparator;
use SWBackupIt\Restore\Files\OverwriteMode;
use SWBackupIt\Restore\RestoreEngine;
use SWBackupIt\Restore\RestoreOutcome;
use SWBackupIt\Restore\RestoreRequest;

/**
 * Web based restore wizard. Framework free, no WordPress, every route except the login page requires a valid session.
 *
 * Flow: login (token) -> choose backup (only from the configured backups directory) -> form (target path typed twice,
 * database name typed twice, optional URL migration) -> preflight (verify + compare, nothing written) -> start ->
 * ticks driven by the browser (resumable, server side state) -> finish (app locks itself and removes its files).
 * Mutating routes are POST-only and CSRF protected; all output is escaped; a strict CSP forbids inline scripts.
 *
 * Single-file mode (`archives_dir` configured, see bin/build-restore-single.php): the dashboard lists the recovery packages
 * (ZIP) next to the script; choosing one extracts its backups into `backups_dir` in browser-driven steps first.
 */
final class WebApp
{
    private readonly Auth $auth;
    private readonly string $state;

    /**
     * @param array<string, mixed> $config token_hash, expires_at, backups_dir, state_dir, app_dir
     */
    public function __construct(private readonly array $config)
    {
        $this->state = (string) ($config['state_dir'] ?? WebSetup::createStateDirectory());
        $this->auth = new Auth($config, $this->state);
    }

    public function handle(WebRequest $request): WebResponse
    {
        Translator::select((string) ($this->config['language'] ?? ''), (string) ($request->server['HTTP_ACCEPT_LANGUAGE'] ?? ''));
        View::$singleFile = $this->archivesMode();
        $action = $request->query['a'] ?? '';
        if ($action === 'asset') {
            return $this->asset($request->query['f'] ?? '');
        }
        if (!$this->auth->isEnabled()) {
            return new WebResponse(403, View::unavailable());
        }
        $sessionId = $request->cookies[Auth::COOKIE] ?? '';
        $session = $this->auth->session($sessionId);

        if ($session === null) {
            return $action === 'login' && $request->method === 'POST' ? $this->login($request) : $this->loginPage(200, '');
        }
        // Everything below needs a session; every POST also needs the CSRF token.
        if ($request->method === 'POST') {
            $csrf = $request->post('csrf', (string) ($request->server['HTTP_X_CSRF_TOKEN'] ?? ''));
            if (!Auth::validCsrf($session, $csrf)) {
                return new WebResponse(403, View::page(View::t('Forbidden'), '<p>' . View::e(View::t('Invalid or missing security token. Reload the page.')) . '</p>', null));
            }
        }
        try {
            return match (true) {
                $action === 'logout' && $request->method === 'POST' => $this->logout($sessionId),
                $action === 'archive' => $this->archivePage($request, $session),
                $action === 'extract' && $request->method === 'POST' => $this->startExtraction($request, $sessionId, $session),
                $action === 'extracting' => new WebResponse(200, View::extracting($session)),
                $action === 'extract_tick' && $request->method === 'POST' => $this->extractTick($sessionId, $session),
                $action === 'backup' => $this->backupPage($request, $session),
                $action === 'check_target' && $request->method === 'POST' => WebResponse::json($this->targetCheck($request->post('target'), $request->post('restore_files', '1') === '1')),
                $action === 'preflight' && $request->method === 'POST' => $this->preflight($request, $sessionId, $session),
                $action === 'start' && $request->method === 'POST' => $this->start($sessionId, $session),
                $action === 'run' => new WebResponse(200, View::run($session)),
                $action === 'tick' && $request->method === 'POST' => $this->tick($sessionId, $session),
                $action === 'finish' && $request->method === 'POST' => $this->finish($sessionId),
                default => new WebResponse(200, $this->archivesMode() ? View::archives($this->catalog()->list(), $this->backups(), $session) : View::dashboard($this->backups(), $session)),
            };
        } catch (SwbiException $exception) {
            return new WebResponse(400, View::error(View::t($exception->getMessage()), $session));
        }
    }

    private function login(WebRequest $request): WebResponse
    {
        $password = $this->auth->isPasswordMode();
        $result = $this->auth->login($request->post($password ? 'password' : 'token'));
        if (!$result['ok']) {
            $message = match (true) {
                $result['retryAfter'] > 0 => View::t('Too many failed attempts. Try again in %d minutes.', (int) ceil($result['retryAfter'] / 60)),
                $password => View::t('The password is not valid.'),
                default => View::t('The token is not valid.'),
            };

            return $this->loginPage($result['retryAfter'] > 0 ? 429 : 401, $message);
        }
        $response = WebResponse::redirect('?');
        $response->cookies[] = $this->auth->cookie($result['sessionId'], $request->isHttps());

        return $response;
    }

    private function logout(string $sessionId): WebResponse
    {
        $this->auth->destroy($sessionId);

        return $this->loginPage(200, View::t('You were signed out.'));
    }

    private function loginPage(int $status, string $message): WebResponse
    {
        return new WebResponse($status, View::login($message, $this->tokenFileName(), $this->auth->isPasswordMode()));
    }

    /**
     * @param array<string, mixed> $session
     */
    private function backupPage(WebRequest $request, array $session): WebResponse
    {
        $set = $this->openBackup($request->query['id'] ?? '', null);
        $manifest = $set->manifest();

        return new WebResponse(200, View::backup($manifest->toArray(), $session, $this->suggestTarget(), (string) ($this->config['db_name'] ?? ''), $this->defaults($request)));
    }

    /**
     * @param array<string, mixed> $session
     */
    private function preflight(WebRequest $request, string $sessionId, array $session): WebResponse
    {
        $backupId = $request->post('backup_id');
        $plan = $this->plan($request, $backupId);
        $set = $this->openBackup($backupId, $plan['key'] === '' ? null : new StaticKeyProvider($plan['key']));
        try {
            $report = (new Verifier())->verify($set);
            $comparison = null;
            if ($report->isOk() && $plan['restore_files'] && is_dir($plan['target']) && (!$set->isEncrypted() || $set->hasKeys())) {
                $comparison = (new Comparator())->compare($set, $plan['target'], Comparator::MODE_METADATA, null, $this->state)->toArray();
            }
            $checks = (new EnvironmentCheck())->run($plan, $set->isEncrypted(), self::restoreBytes($set->manifest()->toArray()));
        } finally {
            $set->close();
        }
        $ok = $report->isOk() && EnvironmentCheck::passed($checks);
        $preflight = ['ok' => $ok, 'verified' => $report->isOk(), 'errors' => $report->errors(), 'comparison' => $comparison, 'checks' => $checks];
        $session['data'] = ['plan' => $plan, 'preflight' => $preflight, 'run' => null];
        $this->auth->save($sessionId, $session);

        return new WebResponse(200, View::preflight($session['data']['preflight'], $plan, $session));
    }

    /**
     * @return array<string, mixed>
     */
    private function plan(WebRequest $request, string $backupId): array
    {
        // The target is entered once; the live check and the preflight page (which names it before the start) confirm it.
        $restoreFiles = $request->post('restore_files', '1') === '1';
        $check = $this->targetCheck($request->post('target'), $restoreFiles);
        if (!$check['ok']) {
            throw new \SWBackupIt\Core\Exception\ConfigurationException($check['messages'][0]['text']);
        }
        $real = $check['path'];
        $replacements = [];
        $old = trim($request->post('old_url'));
        $new = trim($request->post('new_url'));
        if ($old !== '' || $new !== '') {
            foreach ([$old, $new] as $url) {
                if (preg_match('#^https?://[^\s]+$#i', $url) !== 1) {
                    throw new \SWBackupIt\Core\Exception\ConfigurationException('URL migration needs a valid old and new URL (http:// or https://).');
                }
            }
            $replacements[rtrim($old, '/')] = rtrim($new, '/');
        }
        $oldPath = trim($request->post('old_path'));
        $newPath = trim($request->post('new_path'));
        if ($oldPath !== '' && $newPath !== '') {
            $replacements[rtrim($oldPath, '/')] = rtrim($newPath, '/');
        }
        $overwrite = OverwriteMode::tryFrom($request->post('overwrite', 'if_different')) ?? OverwriteMode::IfDifferent;
        $restoreDb = $request->post('restore_database') === '1';
        $db = null;
        if ($restoreDb) {
            $db = [
                'host' => $request->post('db_host', 'localhost'), 'name' => $request->post('db_name'), 'user' => $request->post('db_user'),
                'password' => $request->post('db_password'), 'port' => (int) $request->post('db_port', '3306'),
            ];
            if (trim($db['name']) === '') {
                throw new \SWBackupIt\Core\Exception\ConfigurationException('Enter the name of the target database.');
            }
            new ConnectionConfig($db['host'], $db['name'], $db['user'], $db['password'], $db['port']);
        }
        $prefix = trim($request->post('new_prefix'));

        return [
            'backup_id' => $backupId, 'target' => $real, 'restore_files' => $restoreFiles, 'restore_database' => $restoreDb, 'db' => $db,
            'overwrite' => $overwrite->value, 'replacements' => $replacements, 'new_prefix' => $prefix, 'key' => $request->post('key'),
            'path' => array_values(array_filter(array_map('trim', explode("\n", $request->post('paths'))), static fn (string $p): bool => $p !== '')),
        ];
    }

    /**
     * Checks a target directory: absolute, existing, inside the permitted locations, separate from the backups and writable.
     * Used live while typing (check_target) and again before the preflight. Messages are translated.
     *
     * @return array{ok: bool, path: string, messages: list<array{level: string, text: string}>}
     */
    /**
     * Checks the target directory (live while typing and again for the plan).
     *
     * @param bool $restoreFiles Write access is only needed when files are restored (a database-only restore works on
     *                           read-only application files, like EnvironmentCheck and RestoreEngine expect).
     * @return array{ok: bool, path: string, messages: list<array{level: string, text: string}>}
     */
    private function targetCheck(string $input, bool $restoreFiles = true): array
    {
        $input = trim($input);
        $fail = static fn (string $text, string $path = ''): array => ['ok' => false, 'path' => $path, 'messages' => [['level' => 'error', 'text' => $text]]];
        if ($input === '' || $input[0] !== '/' || str_contains($input, "\0")) {
            return $fail(View::t('Enter the absolute path of the target directory (starting with /).'));
        }
        $real = realpath(rtrim($input, '/') === '' ? '/' : rtrim($input, '/'));
        if ($real === false || !is_dir($real)) {
            return $fail(View::t('The target directory does not exist.'));
        }
        if ($real === '/' || $real === dirname($real)) {
            return $fail(View::t('Refusing to restore into the filesystem root.'), $real);
        }
        $roots = $this->config['allowed_target_roots'] ?? [];
        if (is_array($roots) && $roots !== []) {
            $allowed = false;
            foreach ($roots as $root) {
                $rootReal = is_string($root) ? realpath($root) : false;
                $allowed = $allowed || ($rootReal !== false && ($real === $rootReal || str_starts_with($real, $rootReal . '/')));
            }
            if (!$allowed) {
                return $fail(View::t('The target is outside the permitted restore locations.'), $real);
            }
        }
        $backups = realpath((string) ($this->config['backups_dir'] ?? ''));
        if ($backups !== false && ($real === $backups || str_starts_with($backups . '/', $real . '/') || str_starts_with($real . '/', $backups . '/'))) {
            return $fail(View::t('The restore target and the backup directory must not contain each other.'), $real);
        }
        if (!is_writable($real)) {
            if ($restoreFiles) {
                return $fail(View::t('PHP cannot write to the target directory.'), $real);
            }
            $messages = [['level' => 'ok', 'text' => View::t('The directory exists. Write access is not needed because files are not restored.')]];
        } else {
            $messages = [['level' => 'ok', 'text' => View::t('The directory exists and is writable.')]];
        }
        if (is_file($real . '/wp-config.php')) {
            $messages[] = ['level' => 'info', 'text' => View::t('The directory contains a WordPress installation; existing files are handled as selected below.')];
        }

        return ['ok' => true, 'path' => $real, 'messages' => $messages];
    }

    /**
     * @param array<string, mixed> $session
     */
    private function start(string $sessionId, array $session): WebResponse
    {
        $data = $session['data'] ?? [];
        if (!is_array($data) || !isset($data['plan']) || ($data['preflight']['ok'] ?? false) !== true) {
            throw new \SWBackupIt\Core\Exception\ConfigurationException('Run the preflight check first; the backup must verify successfully.');
        }
        $data['run'] = ['status' => 'running', 'started' => time()];
        $session['data'] = $data;
        $this->auth->save($sessionId, $session);

        return WebResponse::redirect('?a=run');
    }

    /**
     * @param array<string, mixed> $session
     */
    private function tick(string $sessionId, array $session): WebResponse
    {
        $data = $session['data'] ?? [];
        $plan = is_array($data) ? ($data['plan'] ?? null) : null;
        if (!is_array($plan) || ($data['run']['status'] ?? '') !== 'running') {
            return WebResponse::json(['status' => 'failed', 'messages' => [Translator::t('No restore is running.')]], 409);
        }
        $db = $plan['db'];
        $config = $db === null ? null : new ConnectionConfig((string) $db['host'], (string) $db['name'], (string) $db['user'], (string) $db['password'], (int) $db['port']);
        $request = new RestoreRequest(
            $this->backupDir((string) $plan['backup_id']),
            (string) $plan['target'],
            (string) $plan['target'],
            $this->state . '/restore/' . $plan['backup_id'],
            (bool) $plan['restore_files'],
            (bool) $plan['restore_database'],
            $config,
            $db === null ? '' : (string) $db['name'],
            true,
            OverwriteMode::from((string) $plan['overwrite']),
            new \SWBackupIt\Restore\Files\Selection($plan['path']),
            false,
            false,
            keys: $plan['key'] === '' ? null : new StaticKeyProvider((string) $plan['key']),
            replacements: $plan['replacements'],
            newTablePrefix: $plan['new_prefix'] === '' ? null : (string) $plan['new_prefix'],
        );
        $outcome = (new RestoreEngine())->run($request, new ResourceBudget(8.0));
        $files = $outcome->summary['files'] ?? [];
        $payload = [
            'status' => $outcome->status, 'phase' => $outcome->phase, 'messages' => array_map(static fn (string $m): string => Translator::t($m), $outcome->messages),
            'files' => (int) ($files['files'] ?? 0), 'bytes' => Bytes::format((int) ($files['bytes'] ?? 0)), 'skipped' => (int) ($files['skipped'] ?? 0),
        ];
        if ($outcome->status !== RestoreOutcome::CONTINUE) {
            // Credentials and keys are removed from the session as soon as the run ended (success or failure).
            $data['plan']['db']['password'] = '';
            $data['plan']['key'] = '';
            $data['run'] = ['status' => $outcome->status, 'finished' => time()];
            $session['data'] = $data;
            $this->auth->save($sessionId, $session);
        }

        return WebResponse::json($payload);
    }

    private function finish(string $sessionId): WebResponse
    {
        $session = $this->auth->session($sessionId);
        if ($session === null || ($session['data']['run']['status'] ?? '') !== RestoreOutcome::COMPLETED) {
            throw new \SWBackupIt\Core\Exception\ConfigurationException('The restore has not completed successfully; the application stays available.');
        }
        // Both pages are rendered before the files are removed: the removal deletes the classes of this application too.
        $warning = $this->archivesMode()
            ? '<p class="error">' . View::e(View::t('Delete the recovery packages (ZIP) from the web directory now: they contain the complete website including the database.')) . '</p>'
            : '';
        $page = static fn (string $text): WebResponse => new WebResponse(200, View::page(View::t('Restore finished'), '<p class="ok">' . View::e($text) . '</p>' . $warning, null));
        $removedPage = $page(View::t('The restore completed. The restore application is now locked and its files were removed.'));
        $manualPage = $page(View::t('The restore completed. The restore application is now locked. Please delete the restore directory from your server manually.'));
        $this->auth->destroyAll();
        $this->auth->lock();

        return ($this->archivesMode() ? $this->removeSingleFile() : $this->removeApplication()) ? $removedPage : $manualPage;
    }

    /** Best effort self removal; the lock file already makes the app inert if this fails. */
    private function removeApplication(): bool
    {
        $dir = (string) ($this->config['app_dir'] ?? '');
        if ($dir === '' || !is_dir($dir) || !is_file($dir . '/index.php')) {
            return false;
        }
        $ok = true;
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..' || $item === 'index.php') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                AtomicFile::removeTree($path);
                clearstatcache(true, $path);
                $ok = (is_dir($path) ? false : true) && $ok;
            } else {
                $ok = @unlink($path) && $ok;
            }
        }
        file_put_contents($dir . '/index.php', "<?php\nhttp_response_code(410);\nexit('This restore application has been removed.');\n");

        return $ok;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function backups(): array
    {
        $result = [];
        $root = (string) ($this->config['backups_dir'] ?? '');
        foreach (glob(rtrim($root, '/') . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (!Uuid::isValid(basename($dir))) {
                continue;
            }
            try {
                $manifest = BackupSet::open($this->backupDir(basename($dir)))->manifest();
                $files = $manifest->section('files');
                $size = array_sum(array_map(static fn ($v): int => $v->size, $manifest->volumes()));
                $result[] = ['id' => $manifest->backupId(), 'created_at' => $manifest->createdAt(), 'type' => $manifest->type()->value, 'encrypted' => $manifest->isEncrypted(), 'files' => $files['count'] ?? 0, 'size' => Bytes::format((int) $size), 'site' => (string) ($manifest->section('source')['site_url'] ?? '')];
            } catch (SwbiException) {
                continue;
            }
        }
        usort($result, static fn (array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));

        return $result;
    }

    private function backupDir(string $id): string
    {
        if (!Uuid::isValid($id)) {
            throw new \SWBackupIt\Core\Exception\ConfigurationException('Invalid backup id.');
        }
        $root = (string) ($this->config['backups_dir'] ?? '');
        $dir = PathGuard::resolveBelow($root, $id);
        PathGuard::resolveBelow($root, $id . '/manifest.json');
        if (!is_dir($dir)) {
            throw new \SWBackupIt\Core\Exception\ConfigurationException('The backup was not found in the configured backups directory.');
        }

        return $dir;
    }

    private function openBackup(string $id, ?StaticKeyProvider $keys): BackupSet
    {
        return BackupSet::open($this->backupDir($id), $keys, $this->state . '/decrypted-' . bin2hex(random_bytes(4)));
    }

    /**
     * @param array<string, mixed> $session
     */
    private function archivePage(WebRequest $request, array $session): WebResponse
    {
        $name = $request->query['f'] ?? '';
        $backups = $this->catalog()->backups($this->catalog()->path($name));
        if ($backups === []) {
            throw new \SWBackupIt\Core\Exception\ConfigurationException('The archive is not an sw-backupit recovery package.');
        }

        return new WebResponse(200, View::archive($name, ArchiveCatalog::main($backups), array_keys($backups), $session));
    }

    /**
     * @param array<string, mixed> $session
     */
    private function startExtraction(WebRequest $request, string $sessionId, array $session): WebResponse
    {
        $name = $request->post('archive');
        $backups = $this->catalog()->backups($this->catalog()->path($name));
        if ($backups === []) {
            throw new \SWBackupIt\Core\Exception\ConfigurationException('The archive is not an sw-backupit recovery package.');
        }
        $session['data'] = ['extract' => ['archive' => $name, 'next' => 0, 'main' => ArchiveCatalog::main($backups)['id']]];
        $this->auth->save($sessionId, $session);

        return WebResponse::redirect('?a=extracting');
    }

    /**
     * @param array<string, mixed> $session
     */
    private function extractTick(string $sessionId, array $session): WebResponse
    {
        $extract = $session['data']['extract'] ?? null;
        if (!is_array($extract)) {
            return WebResponse::json(['status' => 'failed', 'message' => Translator::t('No archive is being extracted.')], 409);
        }
        $extractor = new ArchiveExtractor($this->catalog()->path((string) $extract['archive']), (string) $this->config['backups_dir']);
        try {
            $progress = $extractor->extract((int) $extract['next'], new ResourceBudget(8.0));
        } catch (SwbiException $exception) {
            return WebResponse::json(['status' => 'failed', 'message' => Translator::t($exception->getMessage())]);
        }
        $session['data']['extract']['next'] = $progress['next'];
        $this->auth->save($sessionId, $session);

        return WebResponse::json([
            'status' => $progress['done'] ? 'completed' : 'continue', 'done' => $progress['next'], 'total' => $progress['total'],
            'next' => '?a=backup&id=' . rawurlencode((string) $extract['main']),
        ]);
    }

    /**
     * Suggestions for the settings form: the URL and directory of this script for a migration, the database settings
     * of a wp-config.php already in the target (never its password).
     *
     * @return array<string, string>
     */
    private function defaults(WebRequest $request): array
    {
        $defaults = ['new_url' => '', 'new_path' => '', 'db_host' => 'localhost', 'db_name' => '', 'db_user' => ''];
        if (!$this->archivesMode()) {
            return $defaults;
        }
        $host = (string) ($request->server['HTTP_HOST'] ?? '');
        if (preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$|^\[[0-9A-Fa-f:.]+\](:\d+)?$/', $host) === 1) {
            $path = rtrim(str_replace('\\', '/', dirname((string) ($request->server['SCRIPT_NAME'] ?? '/'))), '/');
            $defaults['new_url'] = ($request->isHttps() ? 'https://' : 'http://') . $host . $path;
        }
        $target = $this->suggestTarget();
        $defaults['new_path'] = $target;
        $config = new WpConfigEditor($target . '/wp-config.php');
        foreach (['db_host' => 'DB_HOST', 'db_name' => 'DB_NAME', 'db_user' => 'DB_USER'] as $field => $constant) {
            $value = $target === '' ? null : $config->constant($constant);
            if ($value !== null) {
                $defaults[$field] = $value;
            }
        }

        return $defaults;
    }

    /**
     * Bytes the restore writes: the files of the backup and the uncompressed database.
     *
     * @param array<string, mixed> $manifest
     */
    private static function restoreBytes(array $manifest): int
    {
        $bytes = (int) ($manifest['files']['bytes'] ?? 0);
        foreach ((array) ($manifest['database']['parts'] ?? []) as $part) {
            $bytes += is_array($part) ? (int) ($part['raw_bytes'] ?? 0) : 0;
        }

        return $bytes;
    }

    private function tokenFileName(): string
    {
        $file = (string) ($this->config['token_file'] ?? '');

        return $file === '' ? '' : basename($file);
    }

    private function archivesMode(): bool
    {
        return is_string($this->config['archives_dir'] ?? null) && $this->config['archives_dir'] !== '';
    }

    private function catalog(): ArchiveCatalog
    {
        return new ArchiveCatalog((string) $this->config['archives_dir']);
    }

    /**
     * Single-file mode: removes the extracted application and backups, the token file and replaces the script with a stub.
     * The recovery packages (ZIP) stay; they belong to the operator.
     */
    private function removeSingleFile(): bool
    {
        $ok = true;
        $data = (string) ($this->config['data_dir'] ?? '');
        if ($data !== '' && is_dir($data) && !is_link($data)) {
            // Application, extracted backups (with the database dump) and the session state.
            AtomicFile::removeTree($data);
            clearstatcache(true, $data);
            $ok = !is_dir($data);
        }
        $token = (string) ($this->config['token_file'] ?? '');
        if ($token !== '' && is_file($token)) {
            $ok = @unlink($token) && $ok;
        }
        $script = (string) ($this->config['script'] ?? '');
        if ($script !== '' && is_file($script)) {
            $ok = file_put_contents($script, "<?php\nhttp_response_code(410);\nexit('This restore script has been used and removed.');\n") !== false && $ok;
        }

        return $ok;
    }

    private function suggestTarget(): string
    {
        return (string) ($this->config['suggested_target'] ?? '');
    }

    private function asset(string $name): WebResponse
    {
        $dir = dirname(__DIR__, 2) . '/public';
        $map = ['css' => ['restore.css', 'text/css; charset=utf-8'], 'js' => ['restore.js', 'application/javascript; charset=utf-8']];
        if (!isset($map[$name])) {
            return new WebResponse(404, 'Not found');
        }
        $file = $dir . '/' . $map[$name][0];
        if (!is_file($file)) {
            $file = ($this->config['app_dir'] ?? $dir) . '/' . $map[$name][0];
        }

        return new WebResponse(is_file($file) ? 200 : 404, is_file($file) ? (string) file_get_contents($file) : '', ['Content-Type' => $map[$name][1], 'Cache-Control' => 'public, max-age=300']);
    }
}
