<?php

/**
 * Runs a files backup in a PHP process started with `-d disable_functions=...` (JobEngineTest). Prints the result.
 */

declare(strict_types=1);

use SWBackupIt\Core\Backup\BackupRunnerFactory;
use SWBackupIt\Core\Backup\JobFactory;
use SWBackupIt\Core\Backup\SourceInfo;
use SWBackupIt\Core\Domain\BackupProfile;
use SWBackupIt\Core\Job\FileJobRepository;
use SWBackupIt\Core\Log\FileJobEventStore;
use SWBackupIt\Core\Support\AtomicFile;
use SWBackupIt\Core\Support\PhpFunctions;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$work = sys_get_temp_dir() . '/swbi-disabled-' . bin2hex(random_bytes(6));
try {
    mkdir($work . '/site/wp-content', 0775, true);
    file_put_contents($work . '/site/wp-config.php', "<?php\n");
    file_put_contents($work . '/site/wp-content/a.txt', str_repeat('x', 1000));
    symlink($work . '/site/wp-content/a.txt', $work . '/site/wp-content/link.txt');

    $source = new SourceInfo($work . '/site', $work . '/staging', 'https://example.com', 'https://example.com', '6.8', 'wp_');
    $runner = BackupRunnerFactory::createFileBased($work . '/jobs', $source);
    $profile = BackupProfile::fromArray(['id' => 1, 'name' => 'Files', 'type' => 'files', 'limits' => ['time_budget_seconds' => 5, 'memory_mb' => 256]]);
    $job = (new JobFactory())->create($profile);
    (new FileJobRepository($work . '/jobs'))->create($job);
    $status = $runner->runToCompletion($job->id, 5.0);
    $repository = new FileJobRepository($work . '/jobs');

    echo 'status=', $status->value, "\n";
    echo 'unavailable=', implode(',', PhpFunctions::unavailable(['disk_free_space', 'readlink', 'memory_get_usage', 'getenv', 'error_log'])), "\n";
    echo 'error=', json_encode($repository->find($job->id)->error), "\n";
    foreach ((new FileJobEventStore($work . '/jobs'))->read($job->id, 0, 1000)['items'] as $event) {
        echo $event['severity'], ': ', $event['message'], "\n";
    }
} finally {
    AtomicFile::removeTree($work);
}
