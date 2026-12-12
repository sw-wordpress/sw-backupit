<?php

declare(strict_types=1);

namespace SWBackupIt\Restore\Web;

/**
 * HTML rendering for the restore wizard. Every dynamic value goes through e(); no inline scripts or styles (strict CSP).
 * All user-facing text goes through t() (see Translator).
 */
final class View
{
    /** Single-file mode shows the step indicator on every page of the wizard. */
    public static bool $singleFile = false;

    /**
     * @param list<array{label: string, status: string, message: string}> $checks
     */
    public static function checks(array $checks): string
    {
        if ($checks === []) {
            return '';
        }
        $words = ['ok' => self::t('OK'), 'warning' => self::t('Warning'), 'error' => self::t('Problem')];
        $rows = '';
        foreach ($checks as $check) {
            $rows .= '<tr class="check-' . self::e($check['status']) . '"><th>' . self::e($check['label']) . '</th><td><span class="badge">' . self::e($words[$check['status']] ?? $check['status']) . '</span></td><td>' . self::e($check['message']) . '</td></tr>';
        }

        return '<h2>' . self::e(self::t('Environment check')) . '</h2><table class="checks"><tbody>' . $rows . '</tbody></table>';
    }
    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function t(string $message, string|int ...$arguments): string
    {
        return Translator::t($message, ...$arguments);
    }

    /**
     * @param array<string, mixed>|null $session
     */
    public static function page(string $title, string $body, ?array $session, string $bodyAttributes = ''): string
    {
        $csrf = $session === null ? '' : ' data-csrf="' . self::e($session['csrf'] ?? '') . '"';
        $logout = $session === null ? '' : '<form method="post" action="?a=logout" class="logout"><input type="hidden" name="csrf" value="' . self::e($session['csrf'] ?? '') . '"><button class="link">' . self::e(self::t('Sign out')) . '</button></form>';

        return '<!doctype html><html lang="' . self::e(Translator::language()) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">'
            . '<title>' . self::e($title) . ' – sw-backupit Restore</title><link rel="stylesheet" href="?a=asset&amp;f=css"></head>'
            . '<body' . $csrf . $bodyAttributes . '><header><div class="brand"><span class="logo" aria-hidden="true"></span><strong>sw-backupit</strong> Restore</div>' . $logout . '</header>'
            . '<main><h1>' . self::e($title) . '</h1>' . $body . '</main><script src="?a=asset&amp;f=js" defer></script></body></html>';
    }

    /**
     * Progress of the wizard: 1 archive, 2 extract, 3 settings, 4 check, 5 restore. Only shown in single-file mode,
     * where all five steps exist.
     */
    public static function steps(int $current): string
    {
        $labels = [self::t('Choose archive'), self::t('Extract'), self::t('Settings'), self::t('Check'), self::t('Restore')];
        $items = '';
        foreach ($labels as $index => $label) {
            $step = $index + 1;
            $state = $step < $current ? ' class="done"' : ($step === $current ? ' class="current" aria-current="step"' : '');
            $items .= '<li' . $state . '><span>' . $step . '</span>' . self::e($label) . '</li>';
        }

        return '<ol class="steps">' . $items . '</ol>';
    }

    /**
     * @param list<array<string, mixed>> $archives
     * @param list<array<string, mixed>> $extracted Backups that were already extracted.
     * @param array<string, mixed> $session
     */
    public static function archives(array $archives, array $extracted, array $session): string
    {
        $html = self::steps(1) . '<p>' . self::e(self::t('These ZIP archives are in the directory of the restore script. Choose the recovery package to restore.')) . '</p>';
        if ($archives === []) {
            $html .= '<p class="error">' . self::e(self::t('No ZIP archive was found. Upload the recovery package (sw-backupit-recovery-….zip) next to this script and reload the page.')) . '</p>';
        } else {
            $rows = '';
            foreach ($archives as $archive) {
                $backup = $archive['backup'];
                $name = self::e($archive['file']);
                $rows .= '<tr><td>' . ($archive['valid'] ? '<a href="?a=archive&amp;f=' . self::e(rawurlencode((string) $archive['file'])) . '">' . $name . '</a>' : $name) . '</td><td>' . self::e($archive['size']) . '</td><td>'
                    . (is_array($backup) ? self::e($backup['created_at']) . '</td><td>' . self::e($backup['site']) . ($backup['encrypted'] ? ' 🔒' : '') : '</td><td class="muted">' . self::e(self::t('Not an sw-backupit recovery package'))) . '</td></tr>';
            }
            $html .= '<table><thead><tr><th>' . self::e(self::t('Archive')) . '</th><th>' . self::e(self::t('Size')) . '</th><th>' . self::e(self::t('Created (UTC)')) . '</th><th>' . self::e(self::t('Source site')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
        }
        if ($extracted !== []) {
            $links = '';
            foreach ($extracted as $backup) {
                $links .= '<li><a href="?a=backup&amp;id=' . self::e($backup['id']) . '">' . self::e($backup['created_at']) . ' – ' . self::e($backup['site']) . '</a></li>';
            }
            $html .= '<h2>' . self::e(self::t('Already extracted')) . '</h2><ul>' . $links . '</ul>';
        }

        return self::page(self::t('Choose a recovery package'), $html, $session);
    }

    /**
     * @param array<string, mixed> $backup
     * @param list<string> $ids
     * @param array<string, mixed> $session
     */
    public static function archive(string $name, array $backup, array $ids, array $session): string
    {
        $html = self::steps(1) . '<dl><dt>' . self::e(self::t('Archive')) . '</dt><dd>' . self::e($name) . '</dd><dt>' . self::e(self::t('Backup')) . '</dt><dd>' . self::e($backup['id']) . '</dd><dt>' . self::e(self::t('Created')) . '</dt><dd>'
            . self::e($backup['created_at']) . '</dd><dt>' . self::e(self::t('Type')) . '</dt><dd>' . self::e($backup['type']) . '</dd><dt>' . self::e(self::t('Source site')) . '</dt><dd>' . self::e($backup['site']) . '</dd><dt>'
            . self::e(self::t('Backups in the package')) . '</dt><dd>' . count($ids) . '</dd></dl>'
            . '<p>' . self::e(self::t('The backups are extracted into a protected working directory. Nothing of the website is changed yet.')) . '</p>'
            . '<form method="post" action="?a=extract"><input type="hidden" name="csrf" value="' . self::e($session['csrf'] ?? '') . '"><input type="hidden" name="archive" value="' . self::e($name) . '">'
            . '<button class="primary">' . self::e(self::t('Extract and continue')) . '</button></form><p><a href="?">' . self::e(self::t('Back')) . '</a></p>';

        return self::page(self::t('Recovery package'), $html, $session);
    }

    /**
     * @param array<string, mixed> $session
     */
    public static function extracting(array $session): string
    {
        $body = self::steps(2) . '<p id="status" role="status" aria-live="polite">' . self::e(self::t('Extracting…')) . '</p><progress id="bar" max="100" value="0"></progress>';

        return self::page(self::t('Extracting the recovery package'), $body, $session, ' data-extract="1" data-t-entries="' . self::e(self::t('entries')) . '" data-t-lost="'
            . self::e(self::t('Connection lost. Reload this page to continue extracting.')) . '"');
    }

    public static function unavailable(): string
    {
        return self::page(self::t('Restore unavailable'), '<p>' . self::e(self::t('The restore application is not initialised, has expired or was locked after use.')) . '</p>', null);
    }

    /**
     * @param array<string, mixed>|null $session
     */
    public static function error(string $message, ?array $session): string
    {
        return self::page(self::t('Error'), '<p class="error">' . self::e($message) . '</p><p><a href="?">' . self::e(self::t('Back')) . '</a></p>', $session);
    }

    public static function login(string $message = '', string $tokenFile = '', bool $password = false): string
    {
        $note = $message === '' ? '' : '<p class="error" role="alert">' . self::e($message) . '</p>';
        if ($password) {
            return self::page(self::t('Sign in'), $note
                . '<p>' . self::e(self::t('Enter the password that was set when this restore script was written to the storage target.'))
                . '</p>'
                . '<form method="post" action="?a=login"><label>' . self::e(self::t('Password'))
                . '<input type="password" name="password" required autofocus autocomplete="current-password"></label>'
                . '<button class="primary">' . self::e(self::t('Sign in')) . '</button></form>', null);
        }
        $hint = $tokenFile === ''
            ? '<p>' . self::e(self::t('Enter the one-time restore token that was displayed when the restore was prepared.')) . '</p>'
            : '<p>' . self::e(self::t('The restore token was written to the file %s next to this script. Open it via FTP or the file manager of your host and enter the code. Delete the file to receive a new code.', $tokenFile)) . '</p>';

        return self::page(self::t('Sign in'), $note . $hint
            . '<form method="post" action="?a=login" autocomplete="off"><label>' . self::e(self::t('Restore token')) . '<input type="password" name="token" required autofocus autocomplete="off"></label>'
            . '<button class="primary">' . self::e(self::t('Sign in')) . '</button></form>', null);
    }

    /**
     * @param list<array<string, mixed>> $backups
     * @param array<string, mixed> $session
     */
    public static function dashboard(array $backups, array $session): string
    {
        if ($backups === []) {
            return self::page(self::t('Choose a backup'), '<p>' . self::e(self::t('No backups were found in the configured backups directory.')) . '</p>', $session);
        }
        $rows = '';
        foreach ($backups as $backup) {
            $rows .= '<tr><td><a href="?a=backup&amp;id=' . self::e($backup['id']) . '">' . self::e(substr((string) $backup['id'], 0, 8)) . '</a></td><td>' . self::e($backup['created_at'])
                . '</td><td>' . self::e($backup['type']) . ($backup['encrypted'] ? ' 🔒' : '') . '</td><td>' . self::e($backup['files']) . '</td><td>' . self::e($backup['size']) . '</td><td>' . self::e($backup['site']) . '</td></tr>';
        }
        $head = '<tr><th>' . self::e(self::t('Backup')) . '</th><th>' . self::e(self::t('Created (UTC)')) . '</th><th>' . self::e(self::t('Type')) . '</th><th>' . self::e(self::t('Files')) . '</th><th>' . self::e(self::t('Size')) . '</th><th>' . self::e(self::t('Source site')) . '</th></tr>';

        return self::page(self::t('Choose a backup'), '<table><thead>' . $head . '</thead><tbody>' . $rows . '</tbody></table>', $session);
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array<string, mixed> $session
     * @param array<string, string> $defaults Suggestions (new_url, new_path, db_host, db_name, db_user).
     */
    public static function backup(array $manifest, array $session, string $suggestedTarget, string $suggestedDb, array $defaults = []): string
    {
        $default = static fn (string $key, string $fallback = ''): string => self::e(($defaults[$key] ?? '') !== '' ? $defaults[$key] : $fallback);
        $suggestedDb = ($defaults['db_name'] ?? '') !== '' ? (string) $defaults['db_name'] : $suggestedDb;
        $source = is_array($manifest['source'] ?? null) ? $manifest['source'] : [];
        $hasDb = ($manifest['database'] ?? null) !== null;
        $hasFiles = ($manifest['files'] ?? null) !== null;
        $csrf = self::e($session['csrf'] ?? '');
        $encrypted = ($manifest['encryption'] ?? null) !== null;
        $field = static fn (string $label, string $input): string => '<label>' . self::e($label) . $input . '</label>';
        $html = (self::$singleFile ? self::steps(3) : '') . '<dl><dt>' . self::e(self::t('Backup')) . '</dt><dd>' . self::e($manifest['backup_id']) . '</dd><dt>' . self::e(self::t('Created')) . '</dt><dd>' . self::e($manifest['created_at']) . '</dd><dt>' . self::e(self::t('Type'))
            . '</dt><dd>' . self::e($manifest['type']) . '</dd><dt>' . self::e(self::t('Source site')) . '</dt><dd>' . self::e($source['site_url'] ?? '') . '</dd><dt>' . self::e(self::t('Source path')) . '</dt><dd>' . self::e($source['root_path'] ?? '') . '</dd></dl>'
            . '<form method="post" action="?a=preflight"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="backup_id" value="' . self::e($manifest['backup_id']) . '">';
        if ($encrypted) {
            $html .= '<fieldset><legend>' . self::e(self::t('Encryption')) . '</legend>' . $field(self::t('Passphrase or key (base64:…)'), '<input type="password" name="key" autocomplete="off" required>') . '</fieldset>';
        }
        if ($hasFiles) {
            $html .= '<fieldset><legend>' . self::e(self::t('Files')) . '</legend><input type="hidden" name="restore_files" value="0">'
                . '<label class="check"><input type="checkbox" name="restore_files" value="1" checked> ' . self::e(self::t('Restore files')) . '</label>'
                . $field(self::t('Target directory (absolute path of the WordPress installation)'), '<input name="target" value="' . self::e($suggestedTarget) . '" required data-check'
                    . ' aria-describedby="target-check" data-t-checking="' . self::e(self::t('Checking …')) . '">')
                . '<p id="target-check" class="target-check muted" aria-live="polite"></p>'
                . $field(self::t('Existing files'), '<select name="overwrite"><option value="if_different">' . self::e(self::t('Overwrite only if different')) . '</option><option value="always">' . self::e(self::t('Always overwrite')) . '</option><option value="never">' . self::e(self::t('Never overwrite')) . '</option></select>')
                . $field(self::t('Only these paths (optional, one per line)'), '<textarea name="paths" rows="3" placeholder="wp-content/uploads"></textarea>') . '</fieldset>';
        } else {
            $html .= '<input type="hidden" name="target" value="' . self::e($suggestedTarget) . '">';
        }
        if ($hasDb) {
            $html .= '<fieldset><legend>' . self::e(self::t('Database')) . '</legend><label class="check"><input type="checkbox" name="restore_database" value="1" checked> ' . self::e(self::t('Restore the database (existing tables with the same names are dropped)')) . '</label>'
                . '<p class="muted">' . self::e(self::t('Enter the database of the new installation. The restored wp-config.php receives these settings.')) . '</p>'
                . $field(self::t('Host'), '<input name="db_host" value="' . $default('db_host', 'localhost') . '">') . $field(self::t('Port'), '<input name="db_port" value="3306">')
                . $field(self::t('Database name'), '<input name="db_name" value="' . self::e($suggestedDb) . '">')
                . $field(self::t('User'), '<input name="db_user" value="' . $default('db_user') . '">') . $field(self::t('Password'), '<input type="password" name="db_password" autocomplete="off">') . '</fieldset>'
                . '<fieldset><legend>' . self::e(self::t('Migration (optional)')) . '</legend><p class="muted">' . self::e(self::t('For a new domain or directory, every occurrence of the old URL and path is replaced, also inside serialized data. Leave the new values empty to keep them.')) . '</p>' . $field(self::t('Old URL'), '<input name="old_url" value="' . self::e($source['site_url'] ?? '') . '">') . $field(self::t('New URL'), '<input name="new_url" value="' . $default('new_url') . '" placeholder="https://new-domain.example/wordpress">')
                . $field(self::t('Old path'), '<input name="old_path" value="' . self::e($source['root_path'] ?? '') . '">') . $field(self::t('New path'), '<input name="new_path" value="' . $default('new_path') . '" data-follows="target">')
                . $field(self::t('New table prefix'), '<input name="new_prefix" placeholder="' . self::e($source['table_prefix'] ?? 'wp_') . '">') . '</fieldset>';
        }

        return self::page(self::t('Restore settings'), $html . '<button class="primary">' . self::e(self::t('Check backup & compare')) . '</button></form>', $session);
    }

    /**
     * @param array<string, mixed> $preflight
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $session
     */
    public static function preflight(array $preflight, array $plan, array $session): string
    {
        $csrf = self::e($session['csrf'] ?? '');
        $steps = isset($preflight['checks']) && self::$singleFile ? self::steps(4) : '';
        /** @var list<array{label: string, status: string, message: string}> $checkList */
        $checkList = is_array($preflight['checks'] ?? null) ? array_values($preflight['checks']) : [];
        $checks = self::checks($checkList);
        if (($preflight['verified'] ?? $preflight['ok']) && !$preflight['ok']) {
            return self::page(self::t('Environment check failed'), $steps . '<p class="error">' . self::e(self::t('The target is not ready for the restore. Nothing was changed. Fix the marked points and check again.')) . '</p>' . $checks . '<p><a href="?a=backup&amp;id=' . self::e($plan['backup_id']) . '">' . self::e(self::t('Back to the settings')) . '</a></p>', $session);
        }
        if (!$preflight['ok']) {
            $errors = '';
            foreach ((array) $preflight['errors'] as $error) {
                $errors .= '<li>' . self::e($error) . '</li>';
            }

            return self::page(self::t('Backup check failed'), '<p class="error">' . self::e(self::t('The backup did not pass verification. Nothing was changed.')) . '</p><ul>' . $errors . '</ul><p><a href="?">' . self::e(self::t('Back')) . '</a></p>', $session);
        }
        $html = $steps . '<p class="ok">' . self::e(self::t('The backup passed verification.')) . '</p>' . $checks . '<dl><dt>' . self::e(self::t('Target')) . '</dt><dd>' . self::e($plan['target']) . '</dd><dt>' . self::e(self::t('Database')) . '</dt><dd>'
            . ($plan['restore_database'] ? self::e($plan['db']['name']) : self::e(self::t('not restored'))) . '</dd></dl>';
        if (is_array($preflight['comparison'])) {
            $c = $preflight['comparison'];
            $row = static fn (string $label, string $key): string => '<tr><th>' . self::e($label) . '</th><td>' . (int) $c[$key] . '</td></tr>';
            $html .= '<h2>' . self::e(self::t('Comparison with the target directory')) . '</h2><table><tbody>' . $row(self::t('Only in backup'), 'only_in_backup') . $row(self::t('Modified locally'), 'modified')
                . $row(self::t('Only local'), 'only_local') . $row(self::t('Identical'), 'identical') . $row(self::t('Not comparable'), 'incomparable') . '</tbody></table>';
        }
        if ($plan['replacements'] !== []) {
            $pairs = '';
            foreach ($plan['replacements'] as $old => $new) {
                $pairs .= '<li>' . self::e($old) . ' → ' . self::e($new) . '</li>';
            }
            $html .= '<h2>' . self::e(self::t('Migration')) . '</h2><ul>' . $pairs . '</ul>';
        }
        $html .= '<form method="post" action="?a=start"><input type="hidden" name="csrf" value="' . $csrf . '"><button class="danger">' . self::e(self::t('Start restore')) . '</button></form><p><a href="?">' . self::e(self::t('Cancel')) . '</a></p>';

        return self::page(self::t('Ready to restore'), $html, $session);
    }

    /**
     * @param array<string, mixed> $session
     */
    public static function run(array $session): string
    {
        $body = (self::$singleFile ? self::steps(5) : '') . '<p id="status" role="status" aria-live="polite">' . self::e(self::t('Starting…')) . '</p><progress id="bar" max="100"></progress><pre id="log" aria-live="off"></pre>'
            . '<form id="finish" method="post" action="?a=finish" hidden><input type="hidden" name="csrf" value="' . self::e($session['csrf'] ?? '') . '"><button class="primary">' . self::e(self::t('Lock and remove the restore application')) . '</button></form>';

        return self::page(self::t('Restoring…'), $body, $session, ' data-run="1" data-t-phase="' . self::e(self::t('Phase')) . '" data-t-files="' . self::e(self::t('files restored')) . '" data-t-done="'
            . self::e(self::t('The restore completed successfully.')) . '" data-t-failed="' . self::e(self::t('The restore FAILED. It can be resumed: reload this page to continue.')) . '" data-t-lost="'
            . self::e(self::t('Connection lost. Reload this page to resume the restore.')) . '"');
    }
}
