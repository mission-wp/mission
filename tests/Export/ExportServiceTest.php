<?php
/**
 * Tests for the ExportService class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Export;

use MissionDP\Database\DatabaseModule;
use MissionDP\Export\ExportService;
use MissionDP\Models\Donor;
use MissionDP\Models\Transaction;
use MissionDP\Models\Tribute;
use MissionDP\Settings\SettingsService;
use WP_UnitTestCase;

/**
 * Export service test class.
 */
class ExportServiceTest extends WP_UnitTestCase {

	/**
	 * Create tables once before any tests run.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		DatabaseModule::create_tables();
	}

	/**
	 * Export live data.
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( SettingsService::OPTION_NAME, [ 'test_mode' => false ] );
	}

	/**
	 * Clean up plugin tables.
	 */
	public function tear_down(): void {
		global $wpdb;

		foreach ( [ 'tributes', 'transactionmeta', 'transactions', 'donors' ] as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_{$table}" );
		}

		delete_option( SettingsService::OPTION_NAME );
		parent::tear_down();
	}

	/**
	 * Create a saved transaction.
	 *
	 * @param array<string, mixed> $data Column overrides.
	 * @return Transaction
	 */
	private function transaction( array $data = [] ): Transaction {
		$transaction = new Transaction(
			array_merge(
				[
					'status'       => 'completed',
					'amount'       => 2550,
					'total_amount' => 2550,
				],
				$data
			)
		);
		$transaction->save();

		return $transaction;
	}

	/**
	 * Export and return the IDs, lowest first.
	 *
	 * @param string $type   Data type.
	 * @param array  $params Request params.
	 * @return int[]
	 */
	private function exported_ids( string $type, array $params ): array {
		$service = new ExportService( new SettingsService() );
		$ids     = array_map( 'intval', array_column( $service->get_records( $type, $params )['rows'], 'id' ) );
		sort( $ids );

		if ( ! isset( $params['id'] ) ) {
			$this->assertSame( count( $ids ), $service->get_count( $type, $params ) );
		}

		return $ids;
	}

	/**
	 * Exporting one record exports only that record.
	 */
	public function test_single_record_export(): void {
		$this->transaction();
		$wanted = $this->transaction();

		$this->assertSame( [ $wanted->id ], $this->exported_ids( 'transactions', [ 'id' => $wanted->id ] ) );
	}

	/**
	 * Both ends of the date range are whole days in the site's timezone.
	 */
	public function test_date_range_covers_whole_site_days(): void {
		update_option( 'timezone_string', 'America/New_York' );

		$this->transaction( [ 'date_created' => '2026-03-02 04:30:00' ] ); // March 1, 11:30 PM in New York.
		$first = $this->transaction( [ 'date_created' => '2026-03-02 05:30:00' ] );
		$last  = $this->transaction( [ 'date_created' => '2026-03-04 04:30:00' ] ); // March 3, 11:30 PM.
		$this->transaction( [ 'date_created' => '2026-03-04 05:30:00' ] );
		// Inside the range, but a test donation never belongs in a live export.
		$this->transaction( [ 'date_created' => '2026-03-03 12:00:00', 'is_test' => true ] );

		$ids = $this->exported_ids(
			'transactions',
			[
				'date_from' => '2026-03-02',
				'date_to'   => '2026-03-03',
			]
		);

		$this->assertSame( [ $first->id, $last->id ], $ids );
	}

	/**
	 * Every filter offered for dedications narrows the export.
	 */
	public function test_dedication_filters(): void {
		$ids = [];
		foreach (
			[
				'mail_pending' => [ 'mail', null, '2026-03-02 12:00:00' ],
				'mail_sent'    => [ 'mail', '2026-03-05 12:00:00', '2026-03-04 12:00:00' ],
				'email_sent'   => [ 'email', '2026-03-05 12:00:00', '2026-03-06 12:00:00' ],
			] as $name => [ $method, $sent, $created ]
		) {
			$tribute = new Tribute(
				[
					'transaction_id'       => $this->transaction()->id,
					'tribute_type'         => 'in_honor',
					'honoree_name'         => $name,
					'notify_method'        => $method,
					'notification_sent_at' => $sent,
					'date_created'         => $created,
				]
			);
			$tribute->save_silent();
			$ids[ $name ] = $tribute->id;
		}

		$this->assertSame( [ $ids['mail_pending'], $ids['mail_sent'] ], $this->exported_ids( 'tributes', [ 'notify_method' => 'mail' ] ) );
		$this->assertSame( [ $ids['mail_pending'] ], $this->exported_ids( 'tributes', [ 'notification_status' => 'pending' ] ) );
		$this->assertSame( [ $ids['mail_sent'], $ids['email_sent'] ], $this->exported_ids( 'tributes', [ 'notification_status' => 'sent' ] ) );
		$this->assertSame(
			[ $ids['mail_sent'] ],
			$this->exported_ids(
				'tributes',
				[
					'date_from' => '2026-03-03',
					'date_to'   => '2026-03-04',
				]
			)
		);
	}

	/**
	 * JSON amounts use the same units as CSV, which is what the importer reads.
	 */
	public function test_json_amounts_are_in_major_units(): void {
		$this->transaction();
		$this->transaction(
			[
				'currency' => 'jpy',
				'amount'   => 500,
			]
		);

		$service = new ExportService( new SettingsService() );
		$records = $service->get_records( 'transactions', [] );
		$rows    = json_decode( $service->get_formatter( 'json' )->format( $records['columns'], $records['rows'], 'transactions' ), true );

		$this->assertEqualsCanonicalizing( [ 25.5, 500 ], array_column( $rows, 'amount' ) );
	}

	/**
	 * Transactions name their donor by email, since IDs differ between sites.
	 */
	public function test_transactions_include_donor_email(): void {
		$donor = new Donor( [ 'email' => 'who@example.com' ] );
		$donor->save();
		$this->transaction( [ 'donor_id' => $donor->id ] );

		$rows = ( new ExportService( new SettingsService() ) )->get_records( 'transactions', [] )['rows'];

		$this->assertSame( 'who@example.com', $rows[0]['donor_email'] );
	}

	/**
	 * Donors who only gave in the other mode are left out, and nobody else is.
	 */
	public function test_donor_export_leaves_out_the_other_mode(): void {
		$gifts = [
			'live'     => [ [ 'is_test' => false ] ],
			'test'     => [ [ 'is_test' => true ] ],
			'both'     => [ [ 'is_test' => false ], [ 'is_test' => true ] ],
			'refunded' => [ [ 'status' => 'refunded', 'amount_refunded' => 2550 ] ],
			'imported' => [],
		];
		$ids   = [];
		foreach ( $gifts as $name => $transactions ) {
			$donor = new Donor( [ 'email' => "{$name}@example.com" ] );
			$donor->save();
			$ids[ $name ] = $donor->id;
			foreach ( $transactions as $transaction ) {
				$this->transaction( $transaction + [ 'donor_id' => $donor->id ] );
			}
		}

		$this->assertSame( [ $ids['live'], $ids['both'], $ids['refunded'], $ids['imported'] ], $this->exported_ids( 'donors', [] ) );
		$this->assertSame( [ $ids['test'] ], $this->exported_ids( 'donors', [ 'id' => $ids['test'] ] ) );

		update_option( SettingsService::OPTION_NAME, [ 'test_mode' => true ] );
		$this->assertSame( [ $ids['test'], $ids['both'], $ids['imported'] ], $this->exported_ids( 'donors', [] ) );
	}

	/**
	 * Dedications follow the mode of the donation they belong to.
	 */
	public function test_dedication_export_leaves_out_the_other_mode(): void {
		$ids = [];
		foreach ( [ 'live' => false, 'test' => true ] as $name => $is_test ) {
			$tribute = new Tribute(
				[
					'transaction_id' => $this->transaction( [ 'is_test' => $is_test ] )->id,
					'tribute_type'   => 'in_honor',
					'honoree_name'   => $name,
				]
			);
			$tribute->save_silent();
			$ids[ $name ] = $tribute->id;
		}

		$this->assertSame( [ $ids['live'] ], $this->exported_ids( 'tributes', [] ) );
		$this->assertSame( [ $ids['test'] ], $this->exported_ids( 'tributes', [ 'id' => $ids['test'] ] ) );

		update_option( SettingsService::OPTION_NAME, [ 'test_mode' => true ] );
		$this->assertSame( [ $ids['test'] ], $this->exported_ids( 'tributes', [] ) );
	}
}
