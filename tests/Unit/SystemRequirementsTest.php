<?php

declare(strict_types=1);

namespace SWBackupIt\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SWBackupIt\WordPress\Support\SystemRequirements;

/** Keeps the system check's list of commonly disabled PHP functions in sync with the plugin code. */
final class SystemRequirementsTest extends TestCase
{
    /** Functions shared hosts frequently put into `disable_functions`. */
    private const COMMONLY_DISABLED = [
        'chmod', 'chown', 'curl_exec', 'curl_multi_exec', 'disk_free_space', 'disk_total_space', 'error_log', 'escapeshellarg', 'escapeshellcmd', 'exec',
        'flock', 'fsockopen', 'fsync', 'getenv', 'getmypid', 'gzopen', 'hash_file', 'highlight_file', 'ignore_user_abort',
        'ini_set', 'link', 'mail', 'memory_get_usage', 'parse_ini_file', 'passthru', 'pcntl_fork', 'pfsockopen', 'php_uname',
        'phpinfo', 'popen', 'posix_getpid', 'proc_open', 'putenv', 'readlink', 'realpath', 'register_shutdown_function',
        'set_time_limit', 'shell_exec', 'show_source', 'stream_socket_client', 'stream_socket_server', 'symlink', 'system',
        'tempnam', 'tmpfile', 'touch',
    ];

    public function testEveryCommonlyDisabledFunctionTheBackupUsesIsChecked(): void
    {
        $used = $this->usedFunctions(['packages/core/src', 'packages/wordpress/src']);
        // The standalone restore runs on the target with its own checks; only the plugin's code paths are listed.
        $relevant = array_values(array_intersect(self::COMMONLY_DISABLED, $used));
        sort($relevant);
        $listed = array_keys(SystemRequirements::FUNCTIONS);
        sort($listed);

        self::assertSame($relevant, $listed, 'Update SystemRequirements::FUNCTIONS (and its impact texts).');
        self::assertSame([], array_diff(array_values(SystemRequirements::FUNCTIONS), ['error', 'warning']));
    }

    /**
     * @param list<string> $directories
     * @return list<string>
     */
    private function usedFunctions(array $directories): array
    {
        $root = dirname(__DIR__, 2);
        $names = [];
        foreach ($directories as $directory) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $names = array_merge($names, $this->calls((string) file_get_contents($file->getPathname())));
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** @return list<string> Names of global function calls in a PHP source. */
    private function calls(string $source): array
    {
        $tokens = array_values(array_filter(token_get_all($source), static fn ($token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $names = [];
        foreach ($tokens as $index => $token) {
            if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || ($tokens[$index + 1] ?? null) !== '(') {
                continue;
            }
            $before = $tokens[$index - 1] ?? null;
            if (is_array($before) && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
                continue;
            }
            $names[] = strtolower(ltrim($token[1], '\\'));
        }

        return $names;
    }
}
