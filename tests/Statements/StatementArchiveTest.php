<?php
/**
 * Tests for the ZIP of year-end statements.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Statements;

use MissionDP\Database\DatabaseModule;
use MissionDP\Models\Donor;
use MissionDP\Models\Transaction;
use MissionDP\Receipts\AnnualStatement;
use MissionDP\Reporting\ReportingService;
use MissionDP\Settings\SettingsService;
use MissionDP\Statements\StatementArchive;
use WP_UnitTestCase;
use ZipArchive;

/**
 * Statement archive test class.
 */
class StatementArchiveTest extends WP_UnitTestCase {

	/**
	 * Archive under test.
	 *
	 * @var StatementArchive
	 */
	private StatementArchive $archive;

	/**
	 * Create tables once before any tests run.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		DatabaseModule::create_tables();
	}

	/**
	 * Set up the archive with fast PDFs.
	 */
	public function set_up(): void {
		parent::set_up();

		update_option( SettingsService::OPTION_NAME, [ 'test_mode' => false, 'org_name' => 'Test Org' ] );

		$settings      = new SettingsService();
		$reporting     = new ReportingService( $settings );
		$this->archive = new StatementArchive( new AnnualStatement( $reporting, $settings ), $reporting, $settings );

		add_filter( 'mission_receipt_html', [ $this, 'stub_html' ] );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		global $wpdb;

		remove_filter( 'mission_receipt_html', [ $this, 'stub_html' ] );
		remove_filter( 'pre_wp_mail', '__return_true' );
		delete_option( SettingsService::OPTION_NAME );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( [ 'transactions', 'transaction_history', 'donormeta', 'donors', 'activity_log' ] as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_{$table}" );
		}
		// phpcs:enable

		parent::tear_down();
	}

	/**
	 * Keep Dompdf fast.
	 *
	 * @return string
	 */
	public function stub_html(): string {
		return '<html><body>stub</body></html>';
	}

	/**
	 * Create donors who gave in 2025, all with the same name.
	 *
	 * @param int $count Number of donors.
	 * @return void
	 */
	private function create_givers( int $count ): void {
		foreach ( range( 1, $count ) as $i ) {
			$donor = new Donor( [ 'email' => "donor{$i}@example.com", 'first_name' => 'José', 'last_name' => 'Doe' ] );
			$donor->save();
			( new Transaction(
				[
					'status'         => 'completed',
					'donor_id'       => $donor->id,
					'amount'         => 5000,
					'total_amount'   => 5000,
					'is_test'        => false,
					'date_completed' => '2025-06-01 12:00:00',
				]
			) )->save();
		}
	}

	/**
	 * A year with more donors than fit in one step still ends up with one PDF each.
	 */
	public function test_builds_across_steps(): void {
		$this->create_givers( 101 );

		$first = $this->archive->start( 2025, 1 );
		$this->assertSame( [ 100, 101, false ], [ $first['done'], $first['total'], $first['finished'] ] );

		$second = $this->archive->resume( $first['token'], 1 );
		$this->assertSame( [ 101, 101, true ], [ $second['done'], $second['total'], $second['finished'] ] );

		$file = $this->archive->get_file( $first['token'], 1 );
		$this->assertSame( 'Test-Org-statements-2025.zip', $file['filename'] );

		$zip = new ZipArchive();
		$zip->open( $file['path'] );
		$this->assertSame( 101, $zip->numFiles );
		$this->assertMatchesRegularExpression( '/^Doe-Jose-\d+-2025\.pdf$/', $zip->getNameIndex( 0 ) );
		$this->assertStringStartsWith( '%PDF', $zip->getFromIndex( 100 ) );
		$zip->close();

		$this->archive->delete( $first['token'], 1 );
		$this->assertFileDoesNotExist( $file['path'] );
	}

	/**
	 * Only the admin who started a ZIP can download it.
	 */
	public function test_other_admins_cannot_open_a_zip(): void {
		$this->create_givers( 1 );
		$zip = $this->archive->start( 2025, 1 );

		$this->assertWPError( $this->archive->get_file( $zip['token'], 2 ) );

		$this->archive->delete( $zip['token'], 1 );
	}

	/**
	 * The daily cleanup removes ZIPs nobody downloaded.
	 */
	public function test_old_files_are_deleted(): void {
		$this->create_givers( 1 );
		$path = $this->archive->get_file( $this->archive->start( 2025, 1 )['token'], 1 )['path'];

		$this->archive->delete_old_files();
		$this->assertFileExists( $path );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch
		touch( $path, time() - DAY_IN_SECONDS );
		clearstatcache();
		$this->archive->delete_old_files();
		$this->assertFileDoesNotExist( $path );
	}
}
