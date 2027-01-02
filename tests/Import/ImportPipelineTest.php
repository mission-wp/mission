<?php
/**
 * End-to-end tests for the import pipeline.
 *
 * These drive the real job lifecycle: validate_file() -> start_import() ->
 * manual missiondp_import_tick firing (Action Scheduler actions are queued
 * but never auto-run inside PHPUnit), asserting against the resulting
 * database state rather than internals.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Import;

use MissionDP\Database\DatabaseModule;
use MissionDP\Export\ExportArchive;
use MissionDP\Export\ExportService;
use MissionDP\Import\ColumnMapper;
use MissionDP\Import\ImportCleanup;
use MissionDP\Import\ImportService;
use MissionDP\Import\Validators\RowValidator;
use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;
use MissionDP\Models\Fundraiser;
use MissionDP\Models\ImportJob;
use MissionDP\Models\Subscription;
use MissionDP\Models\Team;
use MissionDP\Models\Transaction;
use MissionDP\Models\Tribute;
use MissionDP\P2P\FundraiserPostType;
use MissionDP\P2P\TeamPostType;
use MissionDP\Settings\SettingsService;
use WP_UnitTestCase;

/**
 * Import pipeline test class.
 */
class ImportPipelineTest extends WP_UnitTestCase {

	/**
	 * Small batch size so multi-batch paths are exercised by small files.
	 */
	private const BATCH_SIZE = 3;

	/**
	 * Service under test.
	 *
	 * @var ImportService
	 */
	private ImportService $service;

	/**
	 * Admin user running the imports.
	 *
	 * @var int
	 */
	private int $user_id;

	/**
	 * Temp files created during a test, removed in tear_down.
	 *
	 * @var string[]
	 */
	private array $temp_files = [];

	/**
	 * Create tables once for all tests in this class.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_import_jobs" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_activity_log" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_transaction_history" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_notes" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_tributes" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_transactionmeta" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_transactions" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_subscriptionmeta" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_subscriptions" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_donormeta" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_donors" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_campaignmeta" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_campaigns" );

		DatabaseModule::create_tables();
	}

	/**
	 * Set up each test.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );

		$export        = new ExportService( new SettingsService() );
		$this->service = new ImportService( $export, new ColumnMapper( $export ), new RowValidator() );

		update_option( SettingsService::OPTION_NAME, [ 'test_mode' => false ] );

		add_filter( 'mission_import_batch_size', [ $this, 'filter_batch_size' ] );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		remove_filter( 'mission_import_batch_size', [ $this, 'filter_batch_size' ] );

		foreach ( $this->temp_files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
		}
		$this->temp_files = [];

		$uploads = wp_get_upload_dir();
		$stored  = glob( trailingslashit( $uploads['basedir'] ) . 'mission-imports/mdp_job_*' );
		foreach ( $stored ?: [] as $file ) {
			unlink( $file );
		}

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_import_jobs" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_activity_log" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transaction_history" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_tributes" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transactionmeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transactions" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_subscriptionmeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_subscriptions" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donormeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donors" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_campaignmeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_campaigns" );

		delete_option( SettingsService::OPTION_NAME );

		parent::tear_down();
	}

	/**
	 * Filter callback pinning the batch size.
	 *
	 * @return int
	 */
	public function filter_batch_size(): int {
		return self::BATCH_SIZE;
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Write a CSV file and return its path.
	 *
	 * @param string[] $headers Header row.
	 * @param array    $rows    Data rows.
	 * @return string
	 */
	private function write_csv( array $headers, array $rows ): string {
		$path = wp_tempnam( 'mission-test-import' );
		// wp_tempnam creates a .tmp file; validate_file() routes on extension.
		$csv_path = $path . '.csv';
		rename( $path, $csv_path );

		$handle = fopen( $csv_path, 'w' );
		fputcsv( $handle, $headers );
		foreach ( $rows as $row ) {
			fputcsv( $handle, $row );
		}
		fclose( $handle );

		$this->temp_files[] = $csv_path;

		return $csv_path;
	}

	/**
	 * Run validate -> start for a CSV and return the started job payload.
	 *
	 * @param string $path     CSV path.
	 * @param string $type     Import type.
	 * @param string $strategy Duplicate strategy.
	 * @return array Started job payload.
	 */
	private function start_import_for( string $path, string $type, string $strategy = 'skip' ): array {
		$preview = $this->service->validate_file(
			[
				'tmp_name' => $path,
				'name'     => basename( $path ),
				'size'     => filesize( $path ),
				'type'     => 'text/csv',
				'error'    => 0,
			],
			$type
		);

		$this->assertIsArray( $preview, 'validate_file failed: ' . ( is_wp_error( $preview ) ? $preview->get_error_message() : '' ) );

		$job = $this->service->start_import( $preview['file_id'], $strategy, $this->user_id );

		$this->assertIsArray( $job, 'start_import failed: ' . ( is_wp_error( $job ) ? $job->get_error_message() : '' ) );

		return $job;
	}

	/**
	 * Fire missiondp_import_tick until the job reaches a terminal state.
	 *
	 * @param string $job_id    Public job token.
	 * @param int    $max_ticks Safety cap; fails the test if exceeded.
	 * @return ImportJob Final job state.
	 */
	private function run_job_to_completion( string $job_id, int $max_ticks = 25 ): ImportJob {
		for ( $i = 0; $i < $max_ticks; $i++ ) {
			do_action( 'missiondp_import_tick', $job_id );

			$job = ImportJob::find_by_job_id( $job_id );
			$this->assertNotNull( $job, 'Job disappeared mid-run.' );

			if ( in_array( $job->status, [ ImportJob::STATUS_COMPLETED, ImportJob::STATUS_FAILED, ImportJob::STATUS_CANCELLED ], true ) ) {
				return $job;
			}
		}

		$this->fail( "Job {$job_id} did not reach a terminal state within {$max_ticks} ticks (status: {$job->status})." );
	}

	/**
	 * Run a full import of a CSV and return the completed job.
	 *
	 * @param string $path     CSV path.
	 * @param string $type     Import type.
	 * @param string $strategy Duplicate strategy.
	 * @return ImportJob
	 */
	private function import_csv( string $path, string $type, string $strategy = 'skip' ): ImportJob {
		$started = $this->start_import_for( $path, $type, $strategy );

		return $this->run_job_to_completion( $started['job_id'] );
	}

	/**
	 * Export every record of a type to a file and return its path.
	 *
	 * @param string $type   Export type.
	 * @param string $format Export format.
	 * @return string
	 */
	private function export_to_file( string $type, string $format ): string {
		$service = new ExportService( new SettingsService() );
		$records = $service->get_records( $type, [] );
		$temp    = wp_tempnam( 'mission-test-export' );
		$path    = "{$temp}.{$format}";

		array_push( $this->temp_files, $temp, $path );
		file_put_contents( $path, $service->get_formatter( $format )->format( $records['columns'], $records['rows'], $type ) );

		return $path;
	}

	/**
	 * Build N donor rows.
	 *
	 * @param int    $count  Row count.
	 * @param string $prefix Email prefix for uniqueness.
	 * @return array{0: string[], 1: array}
	 */
	private function donor_csv_data( int $count, string $prefix = 'batch' ): array {
		$headers = [ 'Email', 'First Name', 'Last Name' ];
		$rows    = [];

		for ( $i = 1; $i <= $count; $i++ ) {
			$rows[] = [ "{$prefix}{$i}@example.com", "First{$i}", "Last{$i}" ];
		}

		return [ $headers, $rows ];
	}

	// -------------------------------------------------------------------------
	// Batching / resume mechanics
	// -------------------------------------------------------------------------

	/**
	 * Test a donor import spanning multiple batches imports every row exactly once.
	 */
	public function test_donor_import_spans_multiple_batches_without_loss_or_duplication(): void {
		[ $headers, $rows ] = $this->donor_csv_data( 10 );
		$path               = $this->write_csv( $headers, $rows );

		$job = $this->import_csv( $path, 'donors' );

		$this->assertSame( ImportJob::STATUS_COMPLETED, $job->status );
		$this->assertSame( 10, $job->imported );
		$this->assertSame( 10, $job->processed_rows );
		$this->assertSame( 0, $job->errors );
		$this->assertSame( 10, Donor::count() );

		// Every row landed exactly once — batch boundaries didn't drop or repeat rows.
		for ( $i = 1; $i <= 10; $i++ ) {
			$donor = Donor::find_by_email( "batch{$i}@example.com" );
			$this->assertNotNull( $donor, "Donor row {$i} was not imported." );
			$this->assertSame( "First{$i}", $donor->first_name );
		}

		// The uploaded file is removed once the job completes.
		$this->assertFileDoesNotExist( $job->file_path );
	}

	/**
	 * Test a file whose row count is an exact multiple of the batch size.
	 */
	public function test_import_completes_when_row_count_is_exact_batch_multiple(): void {
		[ $headers, $rows ] = $this->donor_csv_data( self::BATCH_SIZE * 2, 'exact' );
		$path               = $this->write_csv( $headers, $rows );

		$job = $this->import_csv( $path, 'donors' );

		$this->assertSame( ImportJob::STATUS_COMPLETED, $job->status );
		$this->assertSame( self::BATCH_SIZE * 2, $job->imported );
		$this->assertSame( self::BATCH_SIZE * 2, Donor::count() );
	}

	/**
	 * Test a quoted multi-line field doesn't break batch offset arithmetic.
	 *
	 * The CSV slice reader skips `processed_rows` rows on every tick. A quoted
	 * field containing newlines must count as one row, or every batch after it
	 * reads from the wrong offset.
	 */
	public function test_quoted_multiline_field_spans_batches_safely(): void {
		$headers = [ 'Email', 'First Name', 'Address 1' ];
		$rows    = [];

		for ( $i = 1; $i <= 7; $i++ ) {
			// Row 2 (inside batch 1) carries an embedded newline and comma.
			$address = ( 2 === $i ) ? "Apt 4,\nSecond Floor" : "{$i} Main St";
			$rows[]  = [ "multiline{$i}@example.com", "First{$i}", $address ];
		}

		$path = $this->write_csv( $headers, $rows );
		$job  = $this->import_csv( $path, 'donors' );

		$this->assertSame( ImportJob::STATUS_COMPLETED, $job->status );
		$this->assertSame( 7, $job->imported );
		$this->assertSame( 7, Donor::count() );

		// The multi-line value itself round-tripped.
		$donor = Donor::find_by_email( 'multiline2@example.com' );
		$this->assertSame( "Apt 4,\nSecond Floor", $donor->address_1 );

		// Rows after the multi-line one didn't shift.
		$last = Donor::find_by_email( 'multiline7@example.com' );
		$this->assertNotNull( $last );
		$this->assertSame( 'First7', $last->first_name );
	}

	// -------------------------------------------------------------------------
	// Transactions: resolution, provenance, aggregates
	// -------------------------------------------------------------------------

	/**
	 * Test transaction import resolves donors/campaigns and stamps provenance.
	 */
	public function test_transaction_import_resolves_references_and_stamps_import_job_id(): void {
		$donor = new Donor( [ 'email' => 'jane@example.com', 'first_name' => 'Jane' ] );
		$donor->save();

		$campaign = new Campaign( [ 'title' => 'General Fund', 'goal_amount' => 100000 ] );
		$campaign->save();

		$headers = [ 'Donor Email', 'Amount', 'Status', 'Charge ID', 'Campaign Title' ];
		$rows    = [
			// Mixed-case email must resolve to the same donor.
			[ 'Jane@Example.COM', '50.00', 'completed', 'ch_import_1', 'General Fund' ],
			[ 'jane@example.com', '25.00', 'completed', 'ch_import_2', 'General Fund' ],
		];

		$path = $this->write_csv( $headers, $rows );
		$job  = $this->import_csv( $path, 'transactions' );

		$this->assertSame( ImportJob::STATUS_COMPLETED, $job->status );
		$this->assertSame( 2, $job->imported );
		$this->assertSame( 0, $job->errors );

		$imported = Transaction::find_by_gateway_transaction_id( 'ch_import_1' );
		$this->assertNotNull( $imported );
		$this->assertSame( $donor->id, $imported->donor_id );
		$this->assertSame( $campaign->id, $imported->campaign_id );
		$this->assertSame( 5000, $imported->amount );

		// Provenance: imported rows carry the numeric import job ID.
		$this->assertSame( $job->id, $imported->import_job_id );
		$this->assertSame( $job->id, Transaction::find_by_gateway_transaction_id( 'ch_import_2' )->import_job_id );
	}

	/**
	 * Test donor and campaign aggregates are recomputed after an import.
	 *
	 * Imports write via create_silent() (no per-row aggregate hooks); the
	 * post-import recompute pass is the only thing keeping dashboard numbers
	 * correct on migrated sites.
	 */
	public function test_aggregates_recomputed_after_transaction_import(): void {
		$donor = new Donor( [ 'email' => 'aggregate@example.com', 'first_name' => 'Agg' ] );
		$donor->save();

		$campaign = new Campaign( [ 'title' => 'Aggregate Fund', 'goal_amount' => 100000 ] );
		$campaign->save();

		$headers = [ 'Donor Email', 'Amount', 'Status', 'Charge ID', 'Campaign Title' ];
		$rows    = [
			[ 'aggregate@example.com', '10.00', 'completed', 'ch_agg_1', 'Aggregate Fund' ],
			[ 'aggregate@example.com', '15.00', 'completed', 'ch_agg_2', 'Aggregate Fund' ],
			[ 'aggregate@example.com', '99.00', 'pending', 'ch_agg_3', 'Aggregate Fund' ],
		];

		$path = $this->write_csv( $headers, $rows );
		$job  = $this->import_csv( $path, 'transactions' );

		$this->assertSame( ImportJob::STATUS_COMPLETED, $job->status );
		$this->assertSame( 3, $job->imported );

		$campaign = Campaign::find( $campaign->id );
		$donor    = Donor::find( $donor->id );

		// Only the two completed transactions count toward aggregates.
		$this->assertSame( 2500, $campaign->total_raised );
		$this->assertSame( 2, $campaign->transaction_count );
		$this->assertSame( 1, $campaign->donor_count );
		$this->assertSame( 2500, $donor->total_donated );
		$this->assertSame( 2, $donor->transaction_count );
	}

	/**
	 * Test a row with an unresolvable donor errors without aborting the batch.
	 */
	public function test_unresolvable_donor_row_is_recorded_and_skipped_not_fatal(): void {
		$donor = new Donor( [ 'email' => 'known@example.com', 'first_name' => 'Known' ] );
		$donor->save();

		$headers = [ 'Donor Email', 'Amount', 'Status', 'Charge ID' ];
		$rows    = [
			[ 'known@example.com', '10.00', 'completed', 'ch_ok_1' ],
			[ 'ghost@example.com', '20.00', 'completed', 'ch_bad_1' ],
			[ 'known@example.com', '30.00', 'completed', 'ch_ok_2' ],
		];

		$path = $this->write_csv( $headers, $rows );
		$job  = $this->import_csv( $path, 'transactions' );

		$this->assertSame( ImportJob::STATUS_COMPLETED, $job->status );
		$this->assertSame( 2, $job->imported );
		$this->assertSame( 1, $job->errors );

		$details = json_decode( $job->error_details, true );
		$this->assertCount( 1, $details );
		$this->assertSame( 2, $details[0]['row'] );

		// The rows around the bad one still imported.
		$this->assertNotNull( Transaction::find_by_gateway_transaction_id( 'ch_ok_1' ) );
		$this->assertNull( Transaction::find_by_gateway_transaction_id( 'ch_bad_1' ) );
		$this->assertNotNull( Transaction::find_by_gateway_transaction_id( 'ch_ok_2' ) );
	}

	// -------------------------------------------------------------------------
	// Duplicate strategies
	// -------------------------------------------------------------------------

	/**
	 * Test re-importing the same file with the skip strategy is idempotent.
	 */
	public function test_skip_strategy_reimport_is_idempotent(): void {
		[ $headers, $rows ] = $this->donor_csv_data( 4, 'skip' );

		$first = $this->import_csv( $this->write_csv( $headers, $rows ), 'donors', 'skip' );
		$this->assertSame( 4, $first->imported );

		$second = $this->import_csv( $this->write_csv( $headers, $rows ), 'donors', 'skip' );

		$this->assertSame( ImportJob::STATUS_COMPLETED, $second->status );
		$this->assertSame( 0, $second->imported );
		$this->assertSame( 4, $second->skipped );
		$this->assertSame( 4, Donor::count() );
	}

	/**
	 * Test the update strategy updates matched rows without creating new ones,
	 * and never claims provenance over organic transactions.
	 */
	public function test_update_strategy_updates_in_place_and_preserves_organic_provenance(): void {
		$donor = new Donor( [ 'email' => 'update@example.com', 'first_name' => 'Up' ] );
		$donor->save();

		// An organic transaction that the import file also references.
		$organic = new Transaction(
			[
				'status'                 => 'completed',
				'donor_id'               => $donor->id,
				'amount'                 => 1000,
				'total_amount'           => 1000,
				'payment_gateway'        => 'stripe',
				'gateway_transaction_id' => 'ch_organic_1',
				'date_completed'         => current_time( 'mysql', true ),
			]
		);
		$organic->save();

		$headers = [ 'Donor Email', 'Amount', 'Status', 'Charge ID' ];
		$rows    = [
			[ 'update@example.com', '20.00', 'completed', 'ch_organic_1' ],
			[ 'update@example.com', '30.00', 'completed', 'ch_fresh_1' ],
		];

		$path = $this->write_csv( $headers, $rows );
		$job  = $this->import_csv( $path, 'transactions', 'update' );

		$this->assertSame( ImportJob::STATUS_COMPLETED, $job->status );
		$this->assertSame( 1, $job->imported );
		$this->assertSame( 1, $job->updated );
		$this->assertSame( 2, Transaction::count() );

		// The organic row was updated in place but keeps organic provenance.
		$updated = Transaction::find( $organic->id );
		$this->assertSame( 2000, $updated->amount );
		$this->assertSame( 0, $updated->import_job_id );
		// Re-imports match on the charge ID, so an update must never change it.
		$this->assertSame( 'ch_organic_1', $updated->gateway_transaction_id );

		// The new row is stamped as imported.
		$this->assertSame( $job->id, Transaction::find_by_gateway_transaction_id( 'ch_fresh_1' )->import_job_id );
	}

	// -------------------------------------------------------------------------
	// Cancellation
	// -------------------------------------------------------------------------

	/**
	 * Test cancelling mid-job stops further processing and cleans up the file.
	 */
	public function test_cancel_mid_job_stops_processing(): void {
		[ $headers, $rows ] = $this->donor_csv_data( 10, 'cancel' );
		$path               = $this->write_csv( $headers, $rows );

		$started = $this->start_import_for( $path, 'donors' );
		$job_id  = $started['job_id'];

		// Without Action Scheduler, start_import() processes the first batch
		// synchronously, so measure from wherever start left off.
		$mid = ImportJob::find_by_job_id( $job_id );
		$this->assertSame( ImportJob::STATUS_PROCESSING, $mid->status );
		$this->assertLessThan( 10, $mid->imported, 'Job unexpectedly finished before it could be cancelled.' );

		do_action( 'missiondp_import_tick', $job_id );

		$mid_after_tick = ImportJob::find_by_job_id( $job_id );
		$this->assertSame( $mid->imported + self::BATCH_SIZE, $mid_after_tick->imported );

		$cancelled = $this->service->cancel_job( $job_id, $this->user_id );
		$this->assertIsArray( $cancelled );

		// Further ticks must not import more rows.
		do_action( 'missiondp_import_tick', $job_id );
		do_action( 'missiondp_import_tick', $job_id );

		$final = ImportJob::find_by_job_id( $job_id );
		$this->assertSame( ImportJob::STATUS_CANCELLED, $final->status );
		$this->assertSame( $mid_after_tick->imported, $final->imported );
		$this->assertSame( $mid_after_tick->imported, Donor::count() );
		$this->assertFileDoesNotExist( $final->file_path );
	}

	/**
	 * Test re-importing donors with the update strategy still sets lifetime
	 * totals from the file, which a plain donor save deliberately ignores.
	 */
	public function test_donor_update_import_sets_lifetime_totals(): void {
		$donor = new Donor( [ 'email' => 'history@example.com', 'first_name' => 'Old' ] );
		$donor->save();

		$path = $this->write_csv(
			[ 'Email', 'First Name', 'Total Donated', 'Transaction Count' ],
			[ [ 'history@example.com', 'New', '900.00', '12' ] ]
		);
		$job  = $this->import_csv( $path, 'donors', 'update' );

		$this->assertSame( 1, $job->updated );

		$fresh = Donor::find( $donor->id );
		$this->assertSame( 'New', $fresh->first_name );
		$this->assertSame( 90000, $fresh->total_donated );
		$this->assertSame( 12, $fresh->transaction_count );
	}

	// -------------------------------------------------------------------------
	// Data safety
	// -------------------------------------------------------------------------

	/**
	 * Blank lines between or after rows never cause a row to be repeated or missed.
	 */
	public function test_blank_lines_do_not_repeat_or_drop_rows(): void {
		$path = $this->write_csv( [ 'Donor Email', 'Amount' ], [] );
		( new Donor( [ 'email' => 'blank@example.com' ] ) )->save();

		$lines = [ 'blank@example.com,1.00', '', 'blank@example.com,2.00', '', '', 'blank@example.com,3.00', 'blank@example.com,4.00', 'blank@example.com,5.00' ];
		file_put_contents( $path, implode( "\n", $lines ) . "\n\n\n", FILE_APPEND );

		$job     = $this->import_csv( $path, 'transactions' );
		$amounts = array_map( static fn( $t ) => $t->amount, Transaction::query( [ 'orderby' => 'id', 'order' => 'ASC' ] ) );

		$this->assertSame( ImportJob::STATUS_COMPLETED, $job->status );
		$this->assertSame( [ 100, 200, 300, 400, 500 ], $amounts );
	}

	/**
	 * A donor's email outranks an ID that belongs to someone else on this site.
	 */
	public function test_donor_email_outranks_a_mismatched_donor_id(): void {
		$wrong = new Donor( [ 'email' => 'wrong@example.com' ] );
		$wrong->save();
		$right = new Donor( [ 'email' => 'right@example.com' ] );
		$right->save();

		$path = $this->write_csv( [ 'Donor ID', 'Donor Email', 'Amount' ], [ [ $wrong->id, 'right@example.com', '10.00' ] ] );
		$this->import_csv( $path, 'transactions' );

		$this->assertSame( $right->id, Transaction::query()[0]->donor_id );
	}

	/**
	 * A campaign title outranks an ID that belongs to another campaign on this site.
	 */
	public function test_campaign_title_outranks_a_mismatched_campaign_id(): void {
		( new Donor( [ 'email' => 'c@example.com' ] ) )->save();
		$wrong = new Campaign( [ 'title' => 'Wrong Fund' ] );
		$wrong->save();
		$right = new Campaign( [ 'title' => 'Right Fund' ] );
		$right->save();

		$path = $this->write_csv(
			[ 'Donor Email', 'Campaign ID', 'Campaign Title', 'Amount' ],
			[ [ 'c@example.com', $wrong->id, 'Right Fund', '10.00' ] ]
		);
		$this->import_csv( $path, 'transactions' );

		$this->assertSame( $right->id, Transaction::query()[0]->campaign_id );
	}

	/**
	 * Cancelling part way still counts the donations that were imported.
	 */
	public function test_cancelled_import_updates_totals(): void {
		$donor = new Donor( [ 'email' => 'part@example.com' ] );
		$donor->save();

		$path    = $this->write_csv( [ 'Donor Email', 'Amount' ], array_fill( 0, 10, [ 'part@example.com', '10.00' ] ) );
		$started = $this->start_import_for( $path, 'transactions' );
		do_action( 'missiondp_import_tick', $started['job_id'] );
		$this->service->cancel_job( $started['job_id'], $this->user_id );

		$imported = Transaction::count();
		$this->assertGreaterThan( 0, $imported );
		$this->assertLessThan( 10, $imported );
		$this->assertSame( $imported * 1000, Donor::find( $donor->id )->total_donated );
	}

	/**
	 * Updating changes only the columns that are in the file.
	 */
	public function test_update_keeps_columns_missing_from_the_file(): void {
		$donor = new Donor( [ 'email' => 'keep@example.com' ] );
		$donor->save();
		$campaign = new Campaign( [ 'title' => 'Kept Fund' ] );
		$campaign->save();
		$transaction = new Transaction(
			[
				'status'                 => 'refunded',
				'donor_id'               => $donor->id,
				'campaign_id'            => $campaign->id,
				'amount'                 => 5000,
				'fee_amount'             => 175,
				'total_amount'           => 5175,
				'amount_refunded'        => 5175,
				'payment_gateway'        => 'stripe',
				'gateway_transaction_id' => 'pi_keep',
				'is_anonymous'           => true,
			]
		);
		$transaction->save_silent();
		$subscription = new Subscription(
			[
				'status'                  => 'active',
				'donor_id'                => $donor->id,
				'campaign_id'             => $campaign->id,
				'amount'                  => 2000,
				'total_amount'            => 2000,
				'frequency'               => 'annually',
				'payment_gateway'         => 'stripe',
				'gateway_subscription_id' => 'sub_keep',
				'gateway_customer_id'     => 'cus_keep',
			]
		);
		$subscription->save_silent();

		$path = $this->write_csv( [ 'Charge ID', 'Donor Email', 'Amount', 'Donor IP' ], [ [ 'pi_keep', 'keep@example.com', '50.00', '10.0.0.1' ] ] );
		$this->assertSame( 1, $this->import_csv( $path, 'transactions', 'update' )->updated );

		$after = Transaction::find( $transaction->id );
		$this->assertSame( '10.0.0.1', $after->donor_ip );
		foreach ( [ 'status', 'campaign_id', 'amount', 'fee_amount', 'total_amount', 'amount_refunded', 'payment_gateway', 'is_anonymous' ] as $field ) {
			$this->assertSame( $transaction->$field, $after->$field, "{$field} was reset." );
		}

		$path = $this->write_csv( [ 'gateway_subscription_id', 'Donor Email', 'Amount', 'Status' ], [ [ 'sub_keep', 'keep@example.com', '20.00', 'paused' ] ] );
		$this->assertSame( 1, $this->import_csv( $path, 'subscriptions', 'update' )->updated );

		$after = Subscription::find( $subscription->id );
		$this->assertSame( 'paused', $after->status );
		foreach ( [ 'campaign_id', 'amount', 'total_amount', 'frequency', 'payment_gateway', 'gateway_customer_id' ] as $field ) {
			$this->assertSame( $subscription->$field, $after->$field, "{$field} was reset." );
		}
	}

	/**
	 * Schedules from another plugin can be exported and imported again.
	 */
	public function test_custom_schedules_are_imported(): void {
		( new Donor( [ 'email' => 'plan@example.com' ] ) )->save();

		$columns = [ 'gateway_subscription_id', 'Donor Email', 'Amount', 'Frequency', 'Status' ];
		$path    = $this->write_csv(
			$columns,
			[
				[ 'sub_a', 'plan@example.com', '20.00', 'every_2_weeks', 'paused' ],
				[ 'sub_b', 'plan@example.com', '20.00', 'every_12_months', 'paused' ],
				[ 'sub_c', 'plan@example.com', '20.00', 'now and then', 'paused' ],
			]
		);
		$this->assertSame( 3, $this->import_csv( $path, 'subscriptions' )->imported );

		$this->assertSame( 'every_2_weeks', Subscription::find_by_gateway_subscription_id( 'sub_a' )->frequency );
		$this->assertSame( 'annually', Subscription::find_by_gateway_subscription_id( 'sub_b' )->frequency );
		$this->assertSame( 'monthly', Subscription::find_by_gateway_subscription_id( 'sub_c' )->frequency );
	}

	/**
	 * Text escaped for spreadsheets on export comes back as it was.
	 */
	public function test_escaped_formula_text_is_restored(): void {
		$path = $this->write_csv( [ 'Email', 'First Name', 'Last Name' ], [ [ 'esc@example.com', "'=Jo", "'t Hooft" ] ] );
		$this->import_csv( $path, 'donors' );

		$donor = Donor::find_by_email( 'esc@example.com' );
		$this->assertSame( '=Jo', $donor->first_name );
		$this->assertSame( "'t Hooft", $donor->last_name );
	}

	/**
	 * Yen has no cents, so exporting and importing must not shift the amount,
	 * even on a site that uses another currency.
	 *
	 * @dataProvider export_formats
	 *
	 * @param string $format Export format.
	 */
	public function test_yen_amounts_survive_export_and_import( string $format ): void {
		$donor = new Donor( [ 'email' => 'yen@example.com' ] );
		$donor->save();
		( new Transaction(
			[
				'status'       => 'completed',
				'donor_id'     => $donor->id,
				'currency'     => 'jpy',
				'amount'       => 5000,
				'tip_amount'   => 750,
				'total_amount' => 5750,
			]
		) )->save();

		$path = $this->export_to_file( 'transactions', $format );

		Transaction::query( [ 'per_page' => 1 ] )[0]->delete();
		$this->assertSame( 0, Transaction::count() );

		$job = $this->import_csv( $path, 'transactions' );
		$this->assertSame( 1, $job->imported );

		$imported = Transaction::query( [ 'per_page' => 1 ] )[0];
		$this->assertSame( 'jpy', $imported->currency );
		$this->assertSame( [ 5000, 750, 5750 ], [ $imported->amount, $imported->tip_amount, $imported->total_amount ] );
	}

	/**
	 * Campaigns come back as the type they were, with their peer-to-peer settings.
	 *
	 * @dataProvider export_formats
	 *
	 * @param string $format Export format.
	 */
	public function test_campaign_types_survive_export_and_import( string $format ): void {
		$p2p = new Campaign(
			[
				'title' => 'Fun Run',
				'type'  => Campaign::TYPE_P2P,
			]
		);
		$p2p->save();
		$p2p->apply_p2p_default_settings();
		$p2p->update_p2p_settings(
			[
				'registration_open'       => false,
				'approval_required'       => true,
				'default_fundraiser_goal' => 75000,
				'story_placeholder'       => 'Why do you run?',
			]
		);
		$settings = $p2p->p2p_settings();

		$standard = new Campaign( [ 'title' => 'General Fund' ] );
		$standard->save();
		$milestones = $standard->milestones( false );
		$this->assertNotEmpty( $milestones );

		$path = $this->export_to_file( 'campaigns', $format );

		$p2p->delete();
		$standard->delete();
		$this->assertSame( 0, Campaign::count() );

		$job = $this->import_csv( $path, 'campaigns' );
		$this->assertSame( 2, $job->imported );

		$imported = Campaign::find_by_title( 'Fun Run' );
		$this->assertSame( Campaign::TYPE_P2P, $imported->type );
		$this->assertSame( $settings, $imported->p2p_settings() );

		$imported = Campaign::find_by_title( 'General Fund' );
		$this->assertSame( Campaign::TYPE_STANDARD, $imported->type );
		$this->assertSame( $milestones, $imported->milestones( false ) );
	}

	/**
	 * A handwritten file only needs the type; one we don't know is flagged, not dropped.
	 */
	public function test_campaign_type_can_be_set_by_hand(): void {
		$path = $this->write_csv(
			[ 'Title', 'Type' ],
			[ [ 'Bake Sale', 'P2P' ], [ 'Winter Gala', 'gala' ] ]
		);

		$preview = $this->service->validate_file(
			[
				'tmp_name' => $path,
				'name'     => basename( $path ),
				'size'     => filesize( $path ),
				'type'     => 'text/csv',
				'error'    => 0,
			],
			'campaigns'
		);
		$this->assertSame( [ 'type' ], array_column( $preview['warnings'], 'column' ) );

		$this->assertSame( 2, $this->import_csv( $path, 'campaigns' )->imported );

		$p2p = Campaign::find_by_title( 'Bake Sale' );
		$this->assertSame( Campaign::TYPE_P2P, $p2p->type );
		$this->assertSame( Campaign::P2P_DEFAULT_SETTINGS, $p2p->p2p_settings() );
		$this->assertSame( Campaign::TYPE_STANDARD, Campaign::find_by_title( 'Winter Gala' )->type );
	}

	// -------------------------------------------------------------------------
	// Fundraisers and teams
	// -------------------------------------------------------------------------

	/**
	 * Create a peer-to-peer campaign.
	 *
	 * @param string $title Campaign title.
	 * @return Campaign
	 */
	private function p2p_campaign( string $title ): Campaign {
		( new FundraiserPostType() )->register();
		( new TeamPostType() )->register();

		$campaign = new Campaign(
			[
				'title' => $title,
				'type'  => Campaign::TYPE_P2P,
			]
		);
		$campaign->save();
		$campaign->apply_p2p_default_settings();

		return $campaign;
	}

	/**
	 * Create a donor.
	 *
	 * @param string $email      Email address.
	 * @param string $first_name First name.
	 * @return Donor
	 */
	private function donor( string $email, string $first_name = 'Test' ): Donor {
		$donor = new Donor(
			[
				'email'      => $email,
				'first_name' => $first_name,
			]
		);
		$donor->save();

		return $donor;
	}

	/**
	 * Find a person's fundraiser in a campaign, by the values a file carries.
	 *
	 * @param string $campaign_title Campaign title.
	 * @param string $email          Fundraiser's email.
	 * @return Fundraiser|null
	 */
	private function fundraiser_in( string $campaign_title, string $email ): ?Fundraiser {
		return Fundraiser::find_by_campaign_donor(
			Campaign::find_by_title( $campaign_title )->id,
			Donor::find_by_email( $email )->id
		);
	}

	/**
	 * Two campaigns share a person and a team name, so everything has to land in
	 * the right campaign even though no ID survives the move.
	 *
	 * @dataProvider export_formats
	 *
	 * @param string $format Export format.
	 */
	public function test_fundraisers_and_teams_survive_export_and_import( string $format ): void {
		$run  = $this->p2p_campaign( 'Fun Run' );
		$ride = $this->p2p_campaign( 'Bike Ride' );
		$jane = $this->donor( 'jane@example.com', 'Jane' );
		$omar = $this->donor( 'omar@example.com', 'Omar' );
		$giver = $this->donor( 'giver@example.com', 'Giver' );

		$run_team = Team::register( $run->id, 'Red Team', 500000, Team::ACCESS_PRIVATE );
		$run_team->description = 'We run, "together"';
		$run_team->save();
		$ride_team = Team::register( $ride->id, 'Red Team', 20000 );

		$run_jane = Fundraiser::register( $run->id, $jane->id, 100000, "First line\nSecond line", 'Go Jane' );
		$run_jane->join_team( $run_team, true );
		$run_jane->set_dedication( 'memory', 'Grandpa' );
		Fundraiser::register( $run->id, $omar->id, 30000, '', '', Fundraiser::STATUS_PENDING );
		$ride_jane = Fundraiser::register( $ride->id, $jane->id, 70000 );
		$ride_jane->join_team( $ride_team );

		$gift = [
			'status'   => Transaction::STATUS_COMPLETED,
			'donor_id' => $giver->id,
		];
		( new Transaction( $gift + [ 'campaign_id' => $run->id, 'fundraiser_id' => $run_jane->id, 'amount' => 60000, 'total_amount' => 60000, 'gateway_transaction_id' => 'ch_jane' ] ) )->save();
		( new Transaction( $gift + [ 'campaign_id' => $run->id, 'team_id' => $run_team->id, 'amount' => 2500, 'total_amount' => 2500, 'gateway_transaction_id' => 'ch_team' ] ) )->save();
		( new Subscription( [ 'status' => 'active', 'donor_id' => $giver->id, 'campaign_id' => $ride->id, 'fundraiser_id' => $ride_jane->id, 'amount' => 1000, 'total_amount' => 1000, 'gateway_subscription_id' => 'sub_ride' ] ) )->save();

		// Import order matters: each type names records from the ones before it.
		$types = [ 'donors', 'campaigns', 'teams', 'fundraisers', 'subscriptions', 'transactions' ];
		$files = [];
		foreach ( $types as $type ) {
			$files[ $type ] = $this->export_to_file( $type, $format );
		}

		foreach ( [ Transaction::class, Subscription::class, Fundraiser::class, Team::class, Campaign::class, Donor::class ] as $class ) {
			foreach ( $class::query() as $record ) {
				$record->delete();
			}
			$this->assertSame( 0, $class::count() );
		}

		$emails = 0;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$emails ) {
				++$emails;
				return true;
			}
		);

		foreach ( $types as $type ) {
			$job = $this->import_csv( $files[ $type ], $type );
			$this->assertSame( [ 0, 0 ], [ $job->errors, $job->skipped ], "{$type}: {$job->error_details}" );
		}

		$run_jane = $this->fundraiser_in( 'Fun Run', 'jane@example.com' );
		$run_team = $run_jane->team();
		$this->assertSame( [ 'Go Jane', "First line\nSecond line", 100000, 'active' ], [ $run_jane->headline, $run_jane->story, $run_jane->goal, $run_jane->status ] );
		$this->assertSame( [ 'type' => 'memory', 'name' => 'Grandpa' ], $run_jane->dedication() );
		$this->assertSame( 'publish', get_post_status( $run_jane->post_id ) );
		$this->assertTrue( $run_jane->is_captain() );
		$this->assertSame( $run_jane->campaign_id, $run_team->campaign_id );
		$this->assertSame( [ 'Red Team', 'We run, "together"', 500000, Team::ACCESS_PRIVATE ], [ $run_team->name, $run_team->description, $run_team->goal, $run_team->access ] );

		$omar = $this->fundraiser_in( 'Fun Run', 'omar@example.com' );
		$this->assertSame( [ null, 'pending' ], [ $omar->team_id, $omar->status ] );

		$ride_jane = $this->fundraiser_in( 'Bike Ride', 'jane@example.com' );
		$this->assertSame( [ 70000, $ride_jane->campaign_id ], [ $ride_jane->goal, $ride_jane->team()->campaign_id ] );
		$this->assertFalse( $ride_jane->is_captain() );

		// Totals come from the imported donations, which kept their credit.
		$this->assertSame( [ 60000, 0 ], [ $run_jane->total_raised, $ride_jane->total_raised ] );
		$this->assertSame( 62500, $run_team->amount_raised() );
		$this->assertSame( $ride_jane->id, Subscription::find_by_gateway_subscription_id( 'sub_ride' )->fundraiser_id );

		$this->assertSame( 0, $emails, 'Importing must not email anyone.' );
	}

	/**
	 * A handwritten file only needs a campaign and a person. Rows that can't be
	 * tied to a peer-to-peer campaign say why instead of landing somewhere wrong.
	 */
	public function test_handwritten_fundraisers_and_teams(): void {
		$this->p2p_campaign( 'Fun Run' );
		( new Campaign( [ 'title' => 'General Fund' ] ) )->save();
		$this->donor( 'jane@example.com' );
		$this->donor( 'omar@example.com' );

		$teams = $this->import_csv( $this->write_csv( [ 'Campaign Title', 'Name' ], [ [ 'Fun Run', 'Red Team' ], [ 'General Fund', 'Blue Team' ] ] ), 'teams' );
		$this->assertSame( [ 1, 1 ], [ $teams->imported, $teams->errors ] );
		$this->assertStringContainsString( 'General Fund', $teams->decode_error_details()[0]['message'] );

		$path = $this->write_csv(
			[ 'Campaign Title', 'Donor Email', 'Team Name', 'Status' ],
			[
				[ 'fun run', 'Jane@Example.com', 'red team', '' ],
				[ 'Fun Run', 'omar@example.com', '', 'approved' ],
				[ 'No Such Run', 'jane@example.com', '', '' ],
				[ 'General Fund', 'jane@example.com', '', '' ],
				[ '', 'jane@example.com', '', '' ],
				[ 'Fun Run', 'nobody@example.com', '', '' ],
				[ 'Fun Run', 'omar@example.com', 'Green Team', '' ],
			]
		);
		$job  = $this->import_csv( $path, 'fundraisers' );
		$this->assertSame( [ 2, 5 ], [ $job->imported, $job->errors ] );
		$this->assertSame( [ 3, 4, 5, 6, 7 ], array_column( $job->decode_error_details(), 'row' ) );

		$jane = $this->fundraiser_in( 'Fun Run', 'jane@example.com' );
		$this->assertSame( [ 'Red Team', 'active' ], [ $jane->team()->name, $jane->status ] );
		$this->assertSame( Campaign::P2P_DEFAULT_SETTINGS['default_fundraiser_goal'], $jane->goal );

		// A status we don't know must not publish a page.
		$this->assertSame( 'pending', $this->fundraiser_in( 'Fun Run', 'omar@example.com' )->status );
	}

	/**
	 * Updating changes only what the file gives, and moves captains cleanly.
	 */
	public function test_updating_fundraisers_and_donation_credit(): void {
		$campaign = $this->p2p_campaign( 'Fun Run' );
		$red      = Team::register( $campaign->id, 'Red Team', 1000 );
		$blue     = Team::register( $campaign->id, 'Blue Team', 1000 );
		$jane     = Fundraiser::register( $campaign->id, $this->donor( 'jane@example.com' )->id, 100000, 'My story' );
		$omar     = Fundraiser::register( $campaign->id, $this->donor( 'omar@example.com' )->id, 100000 );
		$jane->join_team( $red, true );
		( new Transaction( [ 'status' => 'completed', 'donor_id' => $jane->donor_id, 'campaign_id' => $campaign->id, 'fundraiser_id' => $jane->id, 'amount' => 5000, 'total_amount' => 5000, 'gateway_transaction_id' => 'ch_1' ] ) )->save();

		$path = $this->write_csv(
			[ 'Campaign Title', 'Donor Email', 'Team Name', 'Team Captain', 'Goal', 'Story' ],
			[ [ 'Fun Run', 'jane@example.com', 'Blue Team', '1', '250.00', '' ] ]
		);

		$this->assertSame( 1, $this->import_csv( $path, 'fundraisers' )->skipped );
		$this->assertSame( $red->id, $jane->fresh()->team_id );

		$this->assertSame( 1, $this->import_csv( $path, 'fundraisers', 'update' )->updated );
		$jane = $jane->fresh();
		$this->assertSame( [ $blue->id, 25000, 'My story' ], [ $jane->team_id, $jane->goal, $jane->story ] );
		$this->assertTrue( $jane->is_captain() );
		$this->assertNull( $red->fresh()->captain_id );

		// Moving a donation's credit rebuilds both fundraisers' totals.
		$path = $this->write_csv(
			[ 'Charge ID', 'Amount', 'Donor Email', 'Campaign Title', 'Fundraiser Email' ],
			[ [ 'ch_1', '50.00', 'jane@example.com', 'Fun Run', 'omar@example.com' ] ]
		);
		$this->assertSame( 1, $this->import_csv( $path, 'transactions', 'update' )->updated );
		$this->assertSame( [ 0, 5000 ], [ $jane->fresh()->total_raised, $omar->fresh()->total_raised ] );

		// A donation moved to another campaign can't keep crediting a fundraiser in the old one.
		$this->p2p_campaign( 'Bike Ride' );
		$path = $this->write_csv(
			[ 'Charge ID', 'Amount', 'Donor Email', 'Campaign Title' ],
			[ [ 'ch_1', '50.00', 'jane@example.com', 'Bike Ride' ] ]
		);
		$this->assertSame( 1, $this->import_csv( $path, 'transactions', 'update' )->updated );
		$this->assertNull( Transaction::find_by_gateway_transaction_id( 'ch_1' )->fundraiser_id );
		$this->assertSame( 0, $omar->fresh()->total_raised );
	}

	/**
	 * Milestones passed by imported donations are old news. They must not be
	 * announced by the import or by the next real gift.
	 */
	public function test_imported_donations_do_not_announce_milestones(): void {
		$campaign = $this->p2p_campaign( 'Fun Run' );
		$jane     = Fundraiser::register( $campaign->id, $this->donor( 'jane@example.com' )->id, 10000 );
		$reached  = [];
		add_action(
			'mission_fundraiser_milestone_reached',
			static function ( $fundraiser, $milestone_id ) use ( &$reached ) {
				$reached[] = $milestone_id;
			},
			10,
			2
		);
		$announced = did_action( 'mission_campaign_milestone_reached' );

		$path = $this->write_csv(
			[ 'Charge ID', 'Amount', 'Donor Email', 'Campaign Title', 'Fundraiser Email' ],
			[ [ 'ch_1', '60.00', 'jane@example.com', 'Fun Run', 'jane@example.com' ] ]
		);
		$this->assertSame( 1, $this->import_csv( $path, 'transactions' )->imported );
		$this->assertSame( 6000, $jane->fresh()->total_raised );
		$this->assertSame( [], $reached );
		$this->assertSame( $announced, did_action( 'mission_campaign_milestone_reached' ) );

		( new Transaction( [ 'status' => 'completed', 'donor_id' => $jane->donor_id, 'campaign_id' => $campaign->id, 'fundraiser_id' => $jane->id, 'amount' => 2000, 'total_amount' => 2000 ] ) )->save();
		$this->assertSame( [ '75-pct' ], $reached );
	}

	/**
	 * Answer image downloads with a test photo.
	 *
	 * Addresses containing "missing" are not found, and nothing at offline.example answers.
	 *
	 * @return \ArrayObject<int, string> The addresses requested so far.
	 */
	private function serve_images(): \ArrayObject {
		$requests = new \ArrayObject();

		add_filter(
			'pre_http_request',
			static function ( $response, array $args, string $url ) use ( $requests ) {
				$requests[] = $url;

				if ( str_contains( $url, 'offline.example' ) ) {
					return new \WP_Error( 'http_request_failed', 'Timed out.' );
				}

				$found = ! str_contains( $url, 'missing' );
				if ( $found ) {
					copy( DIR_TESTDATA . '/images/canola.jpg', $args['filename'] );
				}

				return [
					'headers'  => [],
					'body'     => '',
					'response' => [ 'code' => $found ? 200 : 404, 'message' => '' ],
					'cookies'  => [],
					'filename' => $args['filename'],
				];
			},
			10,
			3
		);

		return $requests;
	}

	/**
	 * An image ID means a different picture on another site, so files carry the
	 * address. Images from this site's own library go back to being IDs.
	 */
	public function test_images_travel_as_addresses(): void {
		$requests   = $this->serve_images();
		$campaign   = $this->p2p_campaign( 'Fun Run' );
		$attachment = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$team       = Team::register( $campaign->id, 'Red Team', 1000 );
		$team->cover_image = (string) $attachment;
		$team->save();
		$campaign->set_image( $attachment );

		$teams     = $this->export_to_file( 'teams', 'csv' );
		$campaigns = $this->export_to_file( 'campaigns', 'csv' );
		$this->assertStringContainsString( wp_get_attachment_url( $attachment ), file_get_contents( $teams ) );
		$this->assertStringContainsString( wp_get_attachment_url( $attachment ), file_get_contents( $campaigns ) );
		$this->assertStringNotContainsString( 'image_id', file_get_contents( $campaigns ) );

		$campaign->delete();
		$this->import_csv( $campaigns, 'campaigns' );
		$this->import_csv( $teams, 'teams' );

		$campaign = Campaign::find_by_title( 'Fun Run' );
		$this->assertSame( $attachment, $campaign->get_image_id() );
		$this->assertSame( (string) $attachment, Team::find_by_name( $campaign->id, 'Red Team' )->cover_image );
		$this->assertCount( 0, $requests );

		wp_delete_attachment( $attachment, true );
	}

	/**
	 * Images on another site are copied here once, and one that can't be is left out with a note.
	 */
	public function test_images_are_copied_from_the_old_site(): void {
		$requests = $this->serve_images();
		$photo    = 'https://old-site.example/wp-content/uploads/photo.jpg';
		$file     = $this->write_csv(
			[ 'Title', 'Type', 'Image' ],
			[
				[ 'Fun Run', 'p2p', $photo ],
				[ 'Gala', 'standard', 'https://old-site.example/uploads/missing.jpg' ],
				[ 'Walk', 'standard', $photo ],
			]
		);

		$job     = $this->import_csv( $file, 'campaigns' );
		$run     = Campaign::find_by_title( 'Fun Run' );
		$copy    = $run->get_image_id();
		$details = $job->decode_error_details();

		$this->assertSame( [ 3, 0 ], [ $job->imported, $job->errors ] );
		$this->assertTrue( wp_attachment_is_image( $copy ) );
		$this->assertStringContainsString( wp_get_upload_dir()['baseurl'], $run->get_image_url( 'full' ) );
		$this->assertSame( $this->user_id, (int) get_post( $copy )->post_author );
		$this->assertSame( $copy, Campaign::find_by_title( 'Walk' )->get_image_id() );
		$this->assertNull( Campaign::find_by_title( 'Gala' )->get_image_id() );
		$this->assertCount( 1, $details );
		$this->assertStringContainsString( 'missing.jpg', $details[0]['message'] );
		$this->assertCount( 2, $requests );

		// Skipped rows don't download anything, and updates reuse the copy.
		$this->import_csv( $file, 'campaigns' );
		$this->assertCount( 2, $requests );
		$this->import_csv( $file, 'campaigns', 'update' );
		$this->assertCount( 3, $requests );
		$this->assertSame( $copy, Campaign::find_by_title( 'Fun Run' )->get_image_id() );

		// Files from before 1.7.0 only have the ID from the old site.
		$old = $this->write_csv( [ 'Title', 'meta:image_id' ], [ [ 'Old File', (string) $copy ] ] );
		$job = $this->import_csv( $old, 'campaigns' );
		$this->assertNull( Campaign::find_by_title( 'Old File' )->get_image_id() );
		$this->assertCount( 1, $job->decode_error_details() );

		// Fundraisers and teams.
		$this->donor( 'jane@example.com' );
		$job  = $this->import_csv( $this->write_csv( [ 'Campaign Title', 'Name', 'Cover Image' ], [ [ 'Fun Run', 'Blue Team', $photo ], [ 'Fun Run', 'Lost Team', '999999' ] ] ), 'teams' );
		$this->import_csv( $this->write_csv( [ 'Campaign Title', 'Donor Email', 'Profile Image' ], [ [ 'Fun Run', 'jane@example.com', $photo ] ] ), 'fundraisers' );
		$this->assertSame( (string) $copy, Team::find_by_name( $run->id, 'Blue Team' )->cover_image );
		$this->assertSame( '', Team::find_by_name( $run->id, 'Lost Team' )->cover_image );
		$this->assertCount( 1, $job->decode_error_details() );
		$this->assertSame( (string) $copy, $this->fundraiser_in( 'Fun Run', 'jane@example.com' )->profile_image );

		wp_delete_attachment( $copy, true );
	}

	/**
	 * A site that is down only holds up the import briefly, and is only mentioned once.
	 */
	public function test_images_on_an_offline_site_are_given_up_on(): void {
		$requests = $this->serve_images();
		$rows     = [];
		for ( $i = 1; $i <= 5; $i++ ) {
			$rows[] = [ "Campaign {$i}", "https://offline.example/{$i}.jpg" ];
		}

		$job = $this->import_csv( $this->write_csv( [ 'Title', 'Image' ], $rows ), 'campaigns' );

		$this->assertSame( [ 5, 0 ], [ $job->imported, $job->errors ] );
		$this->assertCount( 2, $requests );
		$this->assertCount( 2, $job->decode_error_details() );
	}

	/**
	 * When copying images uses up a batch's time, the next batch starts at the first row left.
	 */
	public function test_slow_images_are_spread_over_batches(): void {
		$this->serve_images();
		add_filter( 'mission_import_image_seconds', '__return_zero' );

		$this->p2p_campaign( 'Fun Run' );
		$photos = static fn( int $i ): string => "https://old-site.example/{$i}.jpg";
		$files  = [
			'campaigns' => $this->write_csv( [ 'Title', 'Image' ], [ [ 'One', $photos( 1 ) ], [ 'Two', $photos( 2 ) ], [ 'Three', $photos( 3 ) ] ] ),
			'teams'     => $this->write_csv( [ 'Campaign Title', 'Name', 'Cover Image' ], [ [ 'Fun Run', 'One', $photos( 4 ) ], [ 'Fun Run', 'Two', $photos( 5 ) ], [ 'Fun Run', 'Three', $photos( 6 ) ] ] ),
		];

		foreach ( $files as $type => $file ) {
			$job_id = $this->start_import_for( $file, $type )['job_id'];
			$this->assertSame( 1, ImportJob::find_by_job_id( $job_id )->processed_rows );

			$job = $this->run_job_to_completion( $job_id );
			$this->assertSame( [ 3, 3, 0, 0 ], [ $job->processed_rows, $job->imported, $job->skipped, $job->errors ] );
		}

		$copies = get_posts( [ 'post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => -1, 'fields' => 'ids' ] );
		$this->assertCount( 6, $copies );
		array_map( static fn( int $id ) => wp_delete_attachment( $id, true ), $copies );
	}

	/**
	 * Exports hold every team, not just the first page of 100.
	 */
	public function test_team_export_is_not_cut_short(): void {
		$campaign = $this->p2p_campaign( 'Fun Run' );
		for ( $i = 1; $i <= 101; $i++ ) {
			Team::register( $campaign->id, "Team {$i}", 1000 );
		}

		$records = ( new ExportService( new SettingsService() ) )->get_records( 'teams', [] );
		$this->assertCount( 101, $records['rows'] );
	}

	// -------------------------------------------------------------------------
	// Export All ZIP
	// -------------------------------------------------------------------------

	/**
	 * Export everything to a ZIP file and return its path.
	 *
	 * @param string $format Export format.
	 * @return string
	 */
	private function export_zip( string $format = 'csv' ): string {
		$service = new ExportService( new SettingsService() );
		$path    = ( new ExportArchive( $service ) )->build( $service->get_formatter( $format ) )['path'];

		$this->temp_files[] = $path;

		return $path;
	}

	/**
	 * Create a ZIP from file names and contents and return its path.
	 *
	 * @param array<string, string> $files Contents keyed by name.
	 * @return string
	 */
	private function make_zip( array $files ): string {
		$path               = wp_tempnam( 'mission-test-zip' );
		$this->temp_files[] = $path;

		$zip = new \ZipArchive();
		$zip->open( $path, \ZipArchive::OVERWRITE );
		foreach ( $files as $name => $content ) {
			$zip->addFromString( $name, $content );
		}
		$zip->close();

		return $path;
	}

	/**
	 * Validate a ZIP.
	 *
	 * @param string $path ZIP path.
	 * @return array|\WP_Error
	 */
	private function validate_zip( string $path ): array|\WP_Error {
		return $this->service->validate_file(
			[
				'tmp_name' => $path,
				'name'     => 'mission-export.zip',
				'size'     => filesize( $path ),
				'type'     => 'application/zip',
				'error'    => 0,
			],
			ImportService::ALL_TYPES
		);
	}

	/**
	 * Tick each of a ZIP import's jobs in turn until the import ends.
	 *
	 * @param string $bundle_id ZIP import token.
	 * @return array Final status payload.
	 */
	private function run_zip_to_completion( string $bundle_id ): array {
		for ( $i = 0; $i < 50; $i++ ) {
			$status = $this->service->get_job_status( $bundle_id, $this->user_id );

			if ( in_array( $status['status'], ImportJob::TERMINAL_STATUSES, true ) ) {
				return $status;
			}

			foreach ( $status['parts'] as $part ) {
				if ( ! in_array( $part['status'], ImportJob::TERMINAL_STATUSES, true ) ) {
					do_action( 'missiondp_import_tick', $part['job_id'] );
					break;
				}
			}
		}

		$this->fail( 'The ZIP import did not finish.' );
	}

	/**
	 * Everything in the ZIP arrives on another site, linked to the right records.
	 *
	 * @dataProvider export_formats
	 *
	 * @param string $format Export format.
	 */
	public function test_export_zip_moves_everything_to_another_site( string $format ): void {
		$campaign              = $this->p2p_campaign( 'Fun Run' );
		$campaign->goal_amount = 10000;
		$campaign->save();
		$deleted = new Campaign( [ 'title' => 'Old Gala' ] );
		$deleted->save();

		$jane = $this->donor( 'jane@example.com' );
		$omar = $this->donor( 'omar@example.com' );
		$team = Team::register( $campaign->id, 'Red Team', 30000 );
		$page = Fundraiser::register( $campaign->id, $jane->id, 20000 );
		$page->join_team( $team, true );

		$gift = [
			'status'       => 'completed',
			'donor_id'     => $omar->id,
			'amount'       => 6000,
			'total_amount' => 6000,
		];
		$card = new Transaction( $gift + [ 'campaign_id' => $campaign->id, 'fundraiser_id' => $page->id, 'gateway_transaction_id' => 'ch_zip_1' ] );
		$card->save();
		// Neither of these can be recognized on another site: one has no Charge ID
		// for its dedication to name, the other's campaign is gone.
		$check = new Transaction( $gift + [ 'campaign_id' => $campaign->id ] );
		$check->save();
		$orphan = new Transaction( $gift + [ 'campaign_id' => $deleted->id, 'gateway_transaction_id' => 'ch_zip_2' ] );
		$orphan->save();
		( new Tribute( [ 'transaction_id' => $check->id, 'honoree_name' => 'Grandma Rose' ] ) )->save_silent();
		( new Tribute( [ 'transaction_id' => $card->id, 'honoree_name' => 'Uncle Bob' ] ) )->save_silent();
		$deleted_id = $deleted->id;
		$deleted->delete();

		$path = $this->export_zip( $format );

		// The other site already uses the same IDs for unrelated records.
		foreach ( Tribute::query() as $tribute ) {
			$tribute->delete();
		}
		foreach ( Transaction::query() as $transaction ) {
			$transaction->delete();
		}
		$campaign->delete();
		$jane->delete();
		$omar->delete();

		global $wpdb;
		$stranger = $this->donor( 'stranger@example.com' );
		$decoy    = new Campaign( [ 'title' => 'Unrelated' ] );
		$decoy->save();
		$wpdb->update( "{$wpdb->prefix}missiondp_campaigns", [ 'id' => $deleted_id ], [ 'id' => $decoy->id ] );
		$other = new Transaction( [ 'donor_id' => $stranger->id ] + $gift );
		$other->save_silent();
		$wpdb->update( "{$wpdb->prefix}missiondp_transactions", [ 'id' => $check->id ], [ 'id' => $other->id ] );

		$emails = [];
		add_filter(
			'pre_wp_mail',
			static function ( $sent, array $mail ) use ( &$emails ) {
				$emails[] = $mail['subject'];
				return true;
			},
			10,
			2
		);

		$preview = $this->validate_zip( $path );
		$this->assertSame( [ 'donors', 'campaigns', 'teams', 'fundraisers', 'transactions', 'tributes' ], array_column( $preview['parts'], 'type' ) );
		$this->assertSame( 10, $preview['rows_importable'] );
		$this->assertSame( 0, $preview['duplicates'] );

		$started = $this->service->start_import( $preview['file_id'], 'skip', $this->user_id );
		$result  = $this->run_zip_to_completion( $started['job_id'] );

		$this->assertSame( 'completed', $result['status'], wp_json_encode( $result ) );
		$this->assertSame( [ 10, 0, 100 ], [ $result['imported'], $result['errors'], $result['percentage'] ], wp_json_encode( $result ) );

		$fundraiser = $this->fundraiser_in( 'Fun Run', 'jane@example.com' );
		$this->assertSame( 6000, $fundraiser->total_raised );
		$this->assertSame( 'Red Team', $fundraiser->team()->name );
		$this->assertSame( 12000, Campaign::find_by_title( 'Fun Run' )->total_raised );

		$this->assertNull( Transaction::find_by_gateway_transaction_id( 'ch_zip_2' )->campaign_id );
		$this->assertNull( Tribute::find_by_transaction_id( $check->id ), 'The dedication landed on an unrelated donation.' );

		$dedicated = array_map(
			static fn( Tribute $tribute ): array => [ $tribute->honoree_name, Transaction::find( $tribute->transaction_id )->donor()->email ],
			Tribute::query( [ 'orderby' => 'id', 'order' => 'ASC' ] )
		);
		$this->assertEqualsCanonicalizing( [ [ 'Grandma Rose', 'omar@example.com' ], [ 'Uncle Bob', 'omar@example.com' ] ], $dedicated );

		$this->assertSame( [], $emails );
		$this->assertSame( [], glob( wp_get_upload_dir()['basedir'] . '/mission-imports/mdp_job_*' ) );

		// Importing the same ZIP again only repeats the donation nothing can identify.
		$preview = $this->validate_zip( $path );
		$this->assertSame( 8, $preview['duplicates'] );
	}

	/**
	 * Export files are found in a folder that was compressed again.
	 */
	public function test_zip_files_are_found_by_name(): void {
		$preview = $this->validate_zip(
			$this->make_zip(
				[
					'__MACOSX/mission-export/._mission-donors.csv' => 'junk',
					'mission-export/'                          => '',
					'mission-export/.DS_Store'                 => 'junk',
					'mission-export/notes.txt'                 => 'junk',
					'mission-export/mission-campaigns.csv'     => "Title\n",
					'mission-export/mission-teams.json'        => '[]',
					'mission-export/mission-donors-export-2026-12-30.csv' => "Email\nzip@example.com\n",
				]
			)
		);

		$this->assertSame( [ 'donors' ], array_column( $preview['parts'], 'type' ) );
		$this->assertSame( [ 'notes.txt' ], $preview['ignored_files'] );
	}

	/**
	 * A ZIP that can't be imported says why.
	 */
	public function test_unusable_zips_are_refused(): void {
		$too_big = "Email\n" . str_repeat( 'a', ImportService::MAX_BYTES );
		$cases   = [
			'could not be opened'                 => $this->write_csv( [ 'Email' ], [] ),
			'No Mission export files'             => $this->make_zip( [ 'photo.jpg' => 'junk' ] ),
			'no records to import'                => $this->make_zip( [ 'mission-donors.csv' => "Email\n" ] ),
			'mission-donors.json: The JSON file'  => $this->make_zip( [ 'mission-donors.json' => '{oops' ] ),
			'mission-donors.csv is larger'        => $this->make_zip( [ 'mission-donors.csv' => $too_big ] ),
		];

		foreach ( $cases as $message => $path ) {
			$error = $this->validate_zip( $path );
			$this->assertWPError( $error );
			$this->assertStringContainsString( $message, $error->get_error_message() );
		}
	}

	/**
	 * Cancelling a ZIP import, or one type failing, stops the types after it.
	 */
	public function test_zip_import_stops_when_cancelled_or_failed(): void {
		add_filter( 'mission_import_batch_size', static fn(): int => 1, 20 );

		$path = $this->make_zip(
			[
				'mission-donors.csv'       => "Email\nzip1@example.com\nzip2@example.com\n",
				'mission-campaigns.csv'    => "Title\nZip One\nZip Two\n",
				'mission-transactions.csv' => "Amount,Donor Email\n10,zip1@example.com\n",
			]
		);

		foreach ( [ 'cancelled', 'failed' ] as $outcome ) {
			$started = $this->service->start_import( $this->validate_zip( $path )['file_id'], 'skip', $this->user_id );
			// Finishes the donors, which starts the campaigns.
			do_action( 'missiondp_import_tick', $started['parts'][0]['job_id'] );
			$campaigns = Campaign::count();

			if ( 'cancelled' === $outcome ) {
				$result = $this->service->cancel_job( $started['job_id'], $this->user_id );
			} else {
				unlink( ImportJob::find_by_job_id( $started['parts'][1]['job_id'] )->file_path );
				do_action( 'missiondp_import_tick', $started['parts'][1]['job_id'] );
				$result = $this->service->get_job_status( $started['job_id'], $this->user_id );
			}

			$this->assertSame( $outcome, $result['status'] );
			$this->assertSame( [ 'completed', $outcome, 'cancelled' ], array_column( $result['parts'], 'status' ) );

			// A tick already scheduled for the cancelled job deletes its file.
			do_action( 'missiondp_import_tick', $started['parts'][1]['job_id'] );
			$this->assertSame( [ $campaigns, 0 ], [ Campaign::count(), Transaction::count() ] );
			$this->assertSame( [], glob( wp_get_upload_dir()['basedir'] . '/mission-imports/mdp_job_*' ) );
		}
	}

	/**
	 * Formats that can be exported and imported again.
	 *
	 * @return array<string, array{string}>
	 */
	public function export_formats(): array {
		return [
			'CSV'  => [ 'csv' ],
			'JSON' => [ 'json' ],
		];
	}

	/**
	 * A file that was previewed but never imported is deleted by the daily cleanup.
	 */
	public function test_cleanup_deletes_uploads_that_were_never_imported(): void {
		$path    = $this->write_csv( [ 'Email', 'First Name' ], [ [ 'left@example.com', 'Left' ] ] );
		$preview = $this->service->validate_file(
			[
				'tmp_name' => $path,
				'name'     => basename( $path ),
				'size'     => filesize( $path ),
				'type'     => 'text/csv',
				'error'    => 0,
			],
			'donors'
		);
		$waiting = get_transient( $preview['file_id'] )['path'];
		$cleanup = new ImportCleanup( $this->service );

		$cleanup->run();
		$this->assertFileExists( $waiting );

		touch( $waiting, time() - DAY_IN_SECONDS );
		clearstatcache();
		$cleanup->run();
		$this->assertFileDoesNotExist( $waiting );
	}
}
