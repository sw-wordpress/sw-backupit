<?php

declare(strict_types=1);

namespace SWBackupIt\Restore\Web;

use SWBackupIt\Core\Database\ConnectionConfig;
use SWBackupIt\Core\Database\ConnectionFactory;
use SWBackupIt\Core\Exception\SwbiException;
use SWBackupIt\Core\Support\Bytes;
use SWBackupIt\Core\Support\PhpFunctions;

/**
 * Checks the target environment before a restore starts: PHP, extensions, target directory, free space and
 * the database (connect, create, write and drop a scratch table). Nothing of the target is changed; the scratch table
 * has a random name and is dropped again.
 *
 * Each check yields `ok`, `warning` or `error`; any error blocks the restore.
 */
final class EnvironmentCheck
{
    /** @var list<array{label: string, status: string, message: string}> */
    private array $checks = [];

    /**
     * @param array<string, mixed> $plan The restore plan of the wizard.
     * @param int $backupBytes Size of the files and database parts the restore writes.
     * @return list<array{label: string, status: string, message: string}>
     */
    public function run(array $plan, bool $encrypted, int $backupBytes): array
    {
        $this->checks = [];
        // The bootstrap already refuses PHP < 8.2; the version is listed for the record.
        $this->add(Translator::t('PHP version'), 'ok', PHP_VERSION);
        $extensions = ['zip' => true, 'zlib' => true, 'pdo_mysql' => (bool) $plan['restore_database'], 'sodium' => $encrypted];
        foreach ($extensions as $extension => $required) {
            if ($required) {
                $loaded = extension_loaded($extension);
                $this->add(Translator::t('PHP extension %s', $extension), $loaded ? 'ok' : 'error', $loaded ? Translator::t('Available') : Translator::t('Missing'));
            }
        }
        $target = (string) $plan['target'];
        if ((bool) $plan['restore_files']) {
            $writable = is_dir($target) && is_writable($target);
            $this->add(Translator::t('Target directory writable'), $writable ? 'ok' : 'error', $target);
        }
        $free = PhpFunctions::available('disk_free_space') ? @disk_free_space($target) : false;
        if ($free === false) {
            $this->add(Translator::t('Free disk space'), 'warning', Translator::t('The host does not report the free disk space.'));
        } else {
            $amounts = Translator::t('%1$s free, about %2$s needed', Bytes::format((int) $free), Bytes::format($backupBytes));
            $this->add(Translator::t('Free disk space'), $free > $backupBytes * 1.1 ? 'ok' : 'error', $amounts);
        }
        if ((bool) $plan['restore_files'] && !is_file($target . '/wp-config.php') && (bool) $plan['restore_database']) {
            $this->add(Translator::t('wp-config.php'), 'warning', Translator::t('The target has no wp-config.php yet; the restored one receives the new database settings.'));
        }
        if ((bool) $plan['restore_database'] && is_array($plan['db'])) {
            $this->database($plan['db']);
        }

        return $this->checks;
    }

    /**
     * @param list<array{label: string, status: string, message: string}> $checks
     */
    public static function passed(array $checks): bool
    {
        foreach ($checks as $check) {
            if ($check['status'] === 'error') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $db
     */
    private function database(array $db): void
    {
        $label = Translator::t('Database connection');
        if (!extension_loaded('pdo_mysql')) {
            return;
        }
        try {
            $config = new ConnectionConfig((string) $db['host'], (string) $db['name'], (string) $db['user'], (string) $db['password'], (int) $db['port']);
            $pdo = ConnectionFactory::create($config);
            $statement = $pdo->query('SELECT VERSION()');
            $version = $statement === false ? '' : (string) $statement->fetchColumn();
            $this->add($label, 'ok', $version);
        } catch (SwbiException) {
            $this->add($label, 'error', Translator::t('Cannot connect with these settings. Check host, port, database name, user and password.'));

            return;
        }
        $table = 'swbi_restore_check_' . bin2hex(random_bytes(4));
        try {
            $pdo->exec('CREATE TABLE `' . $table . '` (id INT PRIMARY KEY) ENGINE=InnoDB');
            $pdo->exec('INSERT INTO `' . $table . '` VALUES (1)');
            $this->add(Translator::t('Database permissions'), 'ok', Translator::t('Creating, writing and dropping tables works.'));
        } catch (\PDOException) {
            $this->add(Translator::t('Database permissions'), 'error', Translator::t('The user may not create or write tables in this database.'));
        } finally {
            try {
                $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
            } catch (\PDOException) {
                $this->add(Translator::t('Database permissions'), 'error', Translator::t('The user may not drop tables in this database.'));
            }
        }
    }

    private function add(string $label, string $status, string $message): void
    {
        $this->checks[] = ['label' => $label, 'status' => $status, 'message' => $message];
    }
}
