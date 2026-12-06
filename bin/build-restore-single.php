#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Builds backupit-restore.php: the bootstrap of packages/restore/single followed by a ZIP of a standalone restore
 * distribution (built by bin/build-restore.sh) after __halt_compiler(). The bootstrap verifies the payload by SHA-256.
 *
 * Usage: php bin/build-restore-single.php <restore-app-dir> <output-file>
 */

[$script, $app, $output] = $argv + [null, null, null];
if (!is_string($app) || !is_string($output) || !is_file($app . '/vendor/autoload.php')) {
    fwrite(STDERR, "Usage: php bin/build-restore-single.php <restore-app-dir> <output-file>\n");
    exit(2);
}
$root = dirname(__DIR__);
$app = (string) realpath($app);

$archive = tempnam(sys_get_temp_dir(), 'swbi-single');
$zip = new ZipArchive();
if ($archive === false || $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Cannot create the payload archive.\n");
    exit(1);
}
$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS)) as $item) {
    /** @var SplFileInfo $item */
    $relative = substr($item->getPathname(), strlen($app) + 1);
    // A configured copy must never leak its token hash or state into a distributable file.
    if ($item->isFile() && !$item->isLink() && !in_array($relative, ['config.php', 'index.php'], true)) {
        $files[$relative] = $item->getPathname();
    }
}
ksort($files, SORT_STRING);
foreach ($files as $relative => $path) {
    $zip->addFile($path, $relative);
    $zip->setMtimeName($relative, 0);
}
$zip->close();
$payload = (string) file_get_contents($archive);
unlink($archive);

$bootstrap = (string) file_get_contents($root . '/packages/restore/single/backupit-restore.php');
$end = strrpos($bootstrap, '__halt_compiler();');
if ($end === false) {
    fwrite(STDERR, "The bootstrap has no __halt_compiler().\n");
    exit(1);
}
preg_match('/^\s*\*\s*Version:\s*(\S+)/m', (string) file_get_contents($root . '/sw-backupit.php'), $version);
$bootstrap = strtr(substr($bootstrap, 0, $end + strlen('__halt_compiler();')), [
    '%%VERSION%%' => $version[1] ?? 'dev',
    '%%PAYLOAD_SHA256%%' => hash('sha256', $payload),
]);

if (!is_dir(dirname($output)) && !mkdir(dirname($output), 0775, true)) {
    fwrite(STDERR, "Cannot create the output directory.\n");
    exit(1);
}
file_put_contents($output, $bootstrap . $payload);
fwrite(STDOUT, 'single-file restore: ' . $output . ' (' . count($files) . " files)\n");
