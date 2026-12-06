<?php
/**
 * Writes a report file for every failed backup job and a line to the PHP error log.
 *
 * Reports live in `<staging>/logs/` (never written while staging is inside the web root, denied by .htaccess, excluded from backups) and
 * contain the redacted error report of the core (class, message, location, stack frames without arguments). They are
 * removed after the log retention period.
 *
 * @package sw-backupit
 */

declare(strict_types=1);

namespace SWBackupIt\WordPress\Runner;

use SWBackupIt\Core\Event\EventDispatcherInterface;
use SWBackupIt\Core\Event\Events;
use SWBackupIt\Core\Support\AtomicFile;
use SWBackupIt\Core\Support\Uuid;
use SWBackupIt\WordPress\Support\PluginLogger;
use SWBackupIt\WordPress\Support\Settings;

final class FailureReporter {

	public const DIRECTORY = 'logs';

	public function register( EventDispatcherInterface $dispatcher ): void {
		$dispatcher->listen( Events::BACKUP_FAILED, array( $this, 'on_failed' ) );
	}

	public static function directory(): string {
		return Settings::staging_dir() . '/' . self::DIRECTORY;
	}

	/**
	 * @param array<string, mixed> $payload Event payload of backup_failed.
	 */
	public function on_failed( array $payload ): void {
		$job_id = (string) ( $payload['job_id'] ?? '' );
		$file   = Uuid::isValid( $job_id ) ? $this->write( $job_id, $payload ) : null;
		( new PluginLogger() )->error(
			'Backup job failed.',
			array(
				'job'    => $job_id,
				'code'   => (string) ( $payload['code'] ?? '' ),
				'error'  => (string) ( $payload['error'] ?? '' ),
				'report' => $file ?? '',
			)
		);
	}

	/**
	 * @param string               $job_id  Job id (validated UUID).
	 * @param array<string, mixed> $payload Event payload.
	 * @return string|null Path of the report, null when it could not be written.
	 */
	private function write( string $job_id, array $payload ): ?string {
		$report = is_array( $payload['report'] ?? null ) ? $payload['report'] : array();
		$lines  = array(
			'sw-backupit backup failure report',
			'Time:    ' . gmdate( 'Y-m-d\TH:i:s\Z' ),
			'Job:     ' . $job_id,
			'Backup:  ' . (string) ( $payload['backup_id'] ?? '' ),
			'Code:    ' . (string) ( $payload['code'] ?? '' ),
			'Error:   ' . (string) ( $payload['error'] ?? '' ),
			'PHP:     ' . PHP_VERSION . ' (' . PHP_SAPI . ')',
			'Plugin:  ' . ( defined( 'SWBACKUPIT_VERSION' ) ? (string) SWBACKUPIT_VERSION : '' ),
		);
		if ( isset( $report['class'] ) ) {
			$lines[] = '';
			$lines[] = 'Exception: ' . (string) $report['class'] . ': ' . (string) ( $report['message'] ?? '' );
			$lines[] = 'Location:  ' . (string) ( $report['file'] ?? '' ) . ':' . (int) ( $report['line'] ?? 0 );
			foreach ( (array) ( $report['causes'] ?? array() ) as $cause ) {
				$lines[] = 'Caused by: ' . (string) $cause;
			}
			if ( array() !== (array) ( $report['trace'] ?? array() ) ) {
				$lines[] = 'Stack trace:';
				foreach ( (array) $report['trace'] as $frame ) {
					$lines[] = '  ' . (string) $frame;
				}
			}
		}
		try {
			// Refuses a staging directory inside the web root: reports are never written where they could be downloaded.
			$directory = Settings::staging_dir_for_writes() . '/' . self::DIRECTORY;
			$file      = $directory . '/' . gmdate( 'Ymd-His' ) . '-' . $job_id . '.log';
			AtomicFile::ensureDirectory( $directory );
			if ( ! is_file( $directory . '/.htaccess' ) ) {
				AtomicFile::write( $directory . '/.htaccess', "Require all denied\nDeny from all\n" );
			}
			if ( ! is_file( $directory . '/index.php' ) ) {
				AtomicFile::write( $directory . '/index.php', "<?php\n// Silence is golden.\n" );
			}
			AtomicFile::write( $file, implode( "\n", $lines ) . "\n" );
		} catch ( \Throwable $throwable ) {
			( new PluginLogger() )->warning( 'Cannot write the failure report.', array( 'exception' => $throwable::class ) );
			return null;
		}
		return $file;
	}

	/** Deletes reports older than the log retention. */
	public static function purge_older_than( int $days ): void {
		$limit = time() - max( 1, $days ) * DAY_IN_SECONDS;
		foreach ( glob( self::directory() . '/*.log' ) ?: array() as $file ) {
			$modified = filemtime( $file );
			if ( false !== $modified && $modified < $limit ) {
				wp_delete_file( $file );
			}
		}
	}
}
