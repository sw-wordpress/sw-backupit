#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Builds backupit-restore.php: the bootstrap of packages/restore/single followed by a ZIP of a standalone restore
 * distribution (built by bin/build-restore.sh) after __halt_compiler(). See SingleFileRestoreBuilder.
 * The distributed file has no password: it signs in with the one-time token file.
 *
 * Usage: php bin/build-restore-single.php <restore-app-dir> <output-file>
 */

use SWBackupIt\Core\Archive\SingleFileRestoreBuilder;
use SWBackupIt\Core\Exception\SwbiException;

[$script, $app, $output] = $argv + [null, null, null];
if (!is_string($app) || !is_string($output) || !is_file($app . '/vendor/autoload.php')) {
    fwrite(STDERR, "Usage: php bin/build-restore-single.php <restore-app-dir> <output-file>\n");
    exit(2);
}
$root = dirname(__DIR__);
// The restore application brings the (possibly prefixed) core classes; Composer's autoloader is not needed.
require $app . '/vendor/autoload.php';

preg_match('/^\s*\*\s*Version:\s*(\S+)/m', (string) file_get_contents($root . '/sw-backupit.php'), $version);
try {
    $count = (new SingleFileRestoreBuilder($root . '/packages/restore/single/backupit-restore.php'))->build($app, $output, $version[1] ?? 'dev');
} catch (SwbiException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
fwrite(STDOUT, 'single-file restore: ' . $output . ' (' . $count . " files)\n");
