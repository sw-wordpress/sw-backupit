<?php
/**
 * Failure reports, error details in the REST API and the disabled-functions system check.
 */

use SWBackupIt\Core\Event\Events;
use SWBackupIt\Core\Job\Job;
use SWBackupIt\Core\Log\ErrorReport;
use SWBackupIt\Core\Support\Uuid;
use SWBackupIt\WordPress\Database\Schema;
use SWBackupIt\WordPress\Rest\JobPresenter;
use SWBackupIt\WordPress\Runner\FailureReporter;
use SWBackupIt\WordPress\Services;
use SWBackupIt\WordPress\Support\Capabilities;
use SWBackupIt\WordPress\Support\Settings;
use SWBackupIt\WordPress\Support\SystemRequirements;

class FailureReportingTest extends WP_UnitTestCase {

	private string $staging = '';

	public function set_up(): void {
		parent::set_up();
		Schema::migrate();
		Capabilities::grant_defaults();
		Services::reset();
		$this->staging = sys_get_temp_dir() . '/swbi-wp-fail-' . bin2hex( random_bytes( 4 ) );
		Settings::update( array( 'staging_dir' => $this->staging ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
	}

	public function tear_down(): void {
		\SWBackupIt\Core\Support\AtomicFile::removeTree( $this->staging );
		parent::tear_down();
	}

	public function test_failed_backup_writes_protected_report_and_plugin_log_entry(): void {
		$logged = array();
		add_action(
			'swbi_log',
			static function ( string $level, string $message, array $context ) use ( &$logged ): void {
				$logged[] = compact( 'level', 'message', 'context' );
			},
			10,
			3
		);
		$job_id = Uuid::v4();
		$report = ErrorReport::fromThrowable( new \Error( 'Call to undefined function disk_free_space()' ) );
		Services::instance()->dispatcher()->dispatch(
			Events::BACKUP_FAILED,
			array(
				'job_id'    => $job_id,
				'backup_id' => Uuid::v4(),
				'error'     => 'An unexpected error occurred. ' . $report->summary(),
				'code'      => 'swbi_unexpected',
				'report'    => $report->toArray(),
			)
		);

		$files = glob( FailureReporter::directory() . '/*-' . $job_id . '.log' );
		$this->assertCount( 1, $files );
		$text = (string) file_get_contents( $files[0] );
		$this->assertStringContainsString( 'Code:    swbi_unexpected', $text );
		$this->assertStringContainsString( 'Exception: Error: Call to undefined function disk_free_space()', $text );
		$this->assertStringContainsString( 'Location:  tests/wp/tests/FailureReportingTest.php:', $text );
		$this->assertStringContainsString( 'Stack trace:', $text );
		$this->assertFileExists( FailureReporter::directory() . '/.htaccess' );
		$this->assertFileExists( FailureReporter::directory() . '/index.php' );

		$entry = end( $logged );
		$this->assertSame( 'error', $entry['level'] );
		$this->assertSame( $job_id, $entry['context']['job'] );
		$this->assertSame( $files[0], $entry['context']['report'] );

		touch( $files[0], time() - 40 * DAY_IN_SECONDS );
		FailureReporter::purge_older_than( 30 );
		$this->assertFileDoesNotExist( $files[0] );
	}

	public function test_invalid_job_id_and_watchdog_payload_without_report(): void {
		$reporter = new FailureReporter();
		$reporter->on_failed( array( 'job_id' => '../../evil', 'error' => 'x' ) );
		$this->assertSame( array(), glob( FailureReporter::directory() . '/*.log' ) ?: array() );

		$job_id = Uuid::v4();
		$reporter->on_failed(
			array(
				'job_id' => $job_id,
				'code'   => 'swbi_stalled',
				'error'  => 'stalled',
			)
		);
		$files = glob( FailureReporter::directory() . '/*-' . $job_id . '.log' );
		$this->assertCount( 1, $files );
		$this->assertStringNotContainsString( 'Exception:', (string) file_get_contents( $files[0] ) );
	}

	public function test_unwritable_report_directory_still_logs(): void {
		Settings::update( array( 'staging_dir' => '/proc/swbi-not-writable' ) );
		$logged = 0;
		add_action(
			'swbi_log',
			static function () use ( &$logged ): void {
				++$logged;
			}
		);
		( new FailureReporter() )->on_failed(
			array(
				'job_id' => Uuid::v4(),
				'code'   => 'swbi_unexpected',
			)
		);
		$this->assertSame( 2, $logged, 'warning about the report file and the failure itself' );
	}

	public function test_job_error_message_appends_detail(): void {
		$this->assertSame(
			'An unexpected error occurred. Error: boom (x.php:1)',
			JobPresenter::error_message(
				array(
					'code'      => 'swbi_unexpected',
					'message'   => 'An unexpected error occurred.',
					'retryable' => false,
					'detail'    => 'Error: boom (x.php:1)',
				)
			)
		);
		$job        = Job::fromArray( array( 'error' => array( 'code' => 'swbi_unexpected', 'message' => 'An unexpected error occurred.', 'detail' => 'Error: boom (x.php:1)' ) ) + $this->job_data() );
		$job->status = \SWBackupIt\Core\Domain\JobStatus::Failed;
		$this->assertSame( 'An unexpected error occurred. Error: boom (x.php:1)', JobPresenter::to_rest( $job )['error']['message'] );
	}

	public function test_health_lists_php_function_check(): void {
		$request = new WP_REST_Request( 'GET', '/sw-backupit/v1/health' );
		$checks  = rest_get_server()->dispatch( $request )->get_data()['checks'];
		$ids     = array_column( $checks, 'id' );
		$missing = SystemRequirements::missing_functions();
		if ( array() === $missing ) {
			$this->assertContains( 'php_functions', $ids );
		} else {
			$this->assertContains( 'php_function_' . $missing[0]['function'], $ids );
		}
		foreach ( array_keys( SystemRequirements::FUNCTIONS ) as $function ) {
			$reflection = new ReflectionMethod( SystemRequirements::class, 'impact' );
			$this->assertNotSame( '', $reflection->invoke( null, $function ) );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function job_data(): array {
		$profile = \SWBackupIt\Core\Domain\BackupProfile::fromArray(
			array(
				'id'   => 1,
				'name' => 'Files',
				'type' => 'files',
			)
		);
		$data    = ( new \SWBackupIt\Core\Backup\JobFactory() )->create( $profile )->toArray();
		unset( $data['error'] );
		return $data;
	}
}
