<?php
/**
 * PHP functions the plugin calls that hosts commonly disable (`disable_functions`), with the effect of a missing one.
 *
 * `error`: backups or restores fail. `warning`: the plugin falls back, a feature is reduced. The unit test
 * SystemRequirementsTest keeps this list in sync with the production code.
 *
 * @package sw-backupit
 */

declare(strict_types=1);

namespace SWBackupIt\WordPress\Support;

use SWBackupIt\Core\Support\PhpFunctions;

final class SystemRequirements {

	/** Function => severity when it is unavailable. */
	public const FUNCTIONS = array(
		'flock'                      => 'error',
		'hash_file'                  => 'error',
		'realpath'                   => 'error',
		'gzopen'                     => 'error',
		'disk_free_space'            => 'warning',
		'readlink'                   => 'warning',
		'memory_get_usage'           => 'warning',
		'set_time_limit'             => 'warning',
		'getenv'                     => 'warning',
		'error_log'                  => 'warning',
		'fsync'                      => 'warning',
		'chmod'                      => 'warning',
		'register_shutdown_function' => 'warning',
		'curl_exec'                  => 'warning',
	);

	/**
	 * Unavailable functions with their effect.
	 *
	 * @return list<array{function: string, status: string, message: string}>
	 */
	public static function missing_functions(): array {
		$missing = array();
		foreach ( PhpFunctions::unavailable( array_keys( self::FUNCTIONS ) ) as $function ) {
			$missing[] = array(
				'function' => $function,
				'status'   => self::FUNCTIONS[ $function ],
				'message'  => self::impact( $function ),
			);
		}
		return $missing;
	}

	private static function impact( string $function ): string {
		switch ( $function ) {
			case 'disk_free_space':
				return __( 'The free disk space is not checked before a backup.', 'sw-backupit' );
			case 'readlink':
				return __( 'Symbolic link targets are not recorded in backups.', 'sw-backupit' );
			case 'memory_get_usage':
				return __( 'The memory limit of a backup run is not enforced.', 'sw-backupit' );
			case 'set_time_limit':
				return __( 'Downloads of large backups and restore tests may be cut off by the PHP time limit.', 'sw-backupit' );
			case 'getenv':
				return __( 'Encryption keys are read from $_ENV/$_SERVER only.', 'sw-backupit' );
			case 'error_log':
				return __( 'Failures are not written to the PHP error log.', 'sw-backupit' );
			case 'fsync':
				return __( 'Checkpoints are not flushed to disk; a power loss may require a backup to restart.', 'sw-backupit' );
			case 'chmod':
				return __( 'Plugin updates cannot be installed through the built-in updater.', 'sw-backupit' );
			case 'curl_exec':
				return __( 'FTP storage targets cannot be used.', 'sw-backupit' );
			case 'register_shutdown_function':
				return __( 'Temporary update packages are not removed after an interrupted update.', 'sw-backupit' );
			default:
				return __( 'Backups and restores will fail.', 'sw-backupit' );
		}
	}
}
