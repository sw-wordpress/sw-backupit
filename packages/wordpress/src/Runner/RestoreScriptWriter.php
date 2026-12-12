<?php
/**
 * Writes the single-file restore (backupit-restore.php) to a storage target, protected by a password.
 *
 * Only the SHA-256 hash of the password reaches this class; it is embedded in the written file. The password itself is
 * never stored, logged or returned. The file is assembled in a private scratch directory below the staging directory
 * and removed from there after the upload.
 *
 * @package sw-backupit
 */

declare(strict_types=1);

namespace SWBackupIt\WordPress\Runner;

use SWBackupIt\Core\Archive\SingleFileRestoreBuilder;
use SWBackupIt\Core\Exception\SwbiException;
use SWBackupIt\Core\Storage\RemoteStorageInterface;
use SWBackupIt\Core\Support\AtomicFile;
use SWBackupIt\Core\Support\PathGuard;
use SWBackupIt\WordPress\Support\Settings;

final class RestoreScriptWriter {

	/** Name of the script in the root (and prefix) of the storage target. */
	public const REMOTE_NAME = 'backupit-restore.php';

	/**
	 * @param RestorePreparer $preparer Installs the standalone restore application.
	 */
	public function __construct( private readonly RestorePreparer $preparer = new RestorePreparer() ) {
	}

	/**
	 * @param RemoteStorageInterface $storage       Storage target to write to.
	 * @param string                 $password_hash SHA-256 of the sign-in password (SingleFileRestoreBuilder::hashPassword()).
	 * @return array{path: string, size_bytes: int, sha256: string}
	 * @throws SwbiException When the hash is invalid, the script cannot be built or the upload fails.
	 */
	public function write( RemoteStorageInterface $storage, string $password_hash ): array {
		$root = Settings::staging_dir_for_writes();
		AtomicFile::ensureDirectory( $root );
		$work = PathGuard::resolveBelow( $root, 'tmp/restore-script-' . bin2hex( random_bytes( 8 ) ) );
		AtomicFile::ensureDirectory( $work );
		try {
			$this->preparer->install_app( $work . '/app' );
			$file = $work . '/' . self::REMOTE_NAME;
			( new SingleFileRestoreBuilder( SWBACKUPIT_DIR . 'packages/restore/single/backupit-restore.php' ) )->build( $work . '/app', $file, SWBACKUPIT_VERSION, $password_hash );
			$size   = (int) filesize( $file );
			$sha256 = (string) hash_file( 'sha256', $file );
			if ( ! hash_equals( $sha256, $storage->upload( $file, self::REMOTE_NAME ) ) || ! $storage->verify( self::REMOTE_NAME, $size, $sha256 ) ) {
				throw new SwbiException( __( 'The restore script failed verification on the storage target.', 'sw-backupit' ) );
			}
		} finally {
			AtomicFile::removeTree( $work );
		}
		return array(
			'path'       => self::REMOTE_NAME,
			'size_bytes' => $size,
			'sha256'     => $sha256,
		);
	}
}
