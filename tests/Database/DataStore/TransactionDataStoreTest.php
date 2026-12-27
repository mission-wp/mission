<?php
/**
 * Tests for the TransactionDataStore class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Database\DataStore;

use MissionDP\Database\DatabaseModule;
use MissionDP\Database\DataStore\CampaignDataStore;
use MissionDP\Database\DataStore\TransactionDataStore;
use MissionDP\Database\DataStore\DonorDataStore;
use MissionDP\Models\Campaign;
use MissionDP\Models\Transaction;
use MissionDP\Models\Donor;
use WP_UnitTestCase;

/**
 * TransactionDataStore test class.
 */
class TransactionDataStoreTest extends WP_UnitTestCase {

	private TransactionDataStore $store;
	private DonorDataStore $donor_store;
	private CampaignDataStore $campaign_store;

	/**
	 * Create tables once for all tests in this class.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// Drop and recreate to pick up schema changes (dbDelta can't drop columns/keys).
		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_activity_log" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_transaction_history" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_notes" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_transactionmeta" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_transactions" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_subscriptions" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_donormeta" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_donors" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_campaignmeta" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_campaigns" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		DatabaseModule::create_tables();
	}

	/**
	 * Set up each test.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->store          = new TransactionDataStore();
		$this->donor_store    = new DonorDataStore();
		$this->campaign_store = new CampaignDataStore();
	}

	/**
	 * Clean up tables after each test.
	 */
	public function tear_down(): void {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transactions" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transactionmeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donors" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donormeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_campaigns" );

		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Create a test donor and return its ID.
	 */
	private function create_donor( array $overrides = array() ): int {
		$donor = new Donor(
			array_merge(
				array(
					'email'      => 'donor@example.com',
					'first_name' => 'Test',
					'last_name'  => 'Donor',
				),
				$overrides
			)
		);
		return $this->donor_store->create( $donor );
	}

	/**
	 * Create a test campaign and return its ID.
	 */
	private function create_campaign( array $overrides = array() ): int {
		$campaign = new Campaign(
			array_merge(
				array(
					'post_id'     => 1,
					'goal_amount' => 100000,
				),
				$overrides
			)
		);
		return $this->campaign_store->create( $campaign );
	}

	/**
	 * Build a Transaction model with sensible defaults.
	 */
	private function make_transaction( array $overrides = array() ): Transaction {
		return new Transaction(
			array_merge(
				array(
					'donor_id'        => 1,
					'source_post_id'         => 1,
					'amount'          => 5000,
					'total_amount'    => 5000,
					'payment_gateway' => 'stripe',
				),
				$overrides
			)
		);
	}

	// -------------------------------------------------------------------------
	// CRUD
	// -------------------------------------------------------------------------

	/**
	 * Test is_test flag persists through create and read.
	 */
	public function test_is_test_flag_persists(): void {
		$test_txn = $this->make_transaction( array( 'is_test' => true ) );
		$test_id  = $this->store->create( $test_txn );

		$live_txn = $this->make_transaction( array( 'is_test' => false ) );
		$live_id  = $this->store->create( $live_txn );

		$this->assertTrue( $this->store->read( $test_id )->is_test );
		$this->assertFalse( $this->store->read( $live_id )->is_test );
	}

	/**
	 * Test import_job_id persists through create and read, and defaults to 0.
	 */
	public function test_import_job_id_persists(): void {
		$imported_id = $this->store->create( $this->make_transaction( array( 'import_job_id' => 42 ) ) );
		$organic_id  = $this->store->create( $this->make_transaction() );

		$this->assertSame( 42, $this->store->read( $imported_id )->import_job_id );
		$this->assertSame( 0, $this->store->read( $organic_id )->import_job_id );
	}

	// -------------------------------------------------------------------------
	// Query
	// -------------------------------------------------------------------------

	/**
	 * Test query by type filter.
	 */
	public function test_query_by_type(): void {
		$this->store->create( $this->make_transaction( array( 'type' => 'one_time' ) ) );
		$this->store->create( $this->make_transaction( array( 'type' => 'monthly' ) ) );
		$this->store->create( $this->make_transaction( array( 'type' => 'monthly' ) ) );

		$results = $this->store->query( array( 'type' => 'monthly' ) );

		$this->assertCount( 2, $results );
		$this->assertSame( 'monthly', $results[0]->type );
	}

	/**
	 * Test query by type__not excludes the given type.
	 */
	public function test_query_by_type_not(): void {
		$this->store->create( $this->make_transaction( array( 'type' => 'one_time' ) ) );
		$this->store->create( $this->make_transaction( array( 'type' => 'monthly' ) ) );
		$this->store->create( $this->make_transaction( array( 'type' => 'quarterly' ) ) );

		$results = $this->store->query( array( 'type__not' => 'one_time' ) );

		$this->assertCount( 2, $results );
		foreach ( $results as $txn ) {
			$this->assertNotSame( 'one_time', $txn->type );
		}
	}

	// -------------------------------------------------------------------------
	// Aggregates
	// -------------------------------------------------------------------------

	/**
	 * Test creating a pending transaction does not increment aggregates.
	 */
	public function test_create_as_pending_does_not_increment_aggregates(): void {
		$donor_id    = $this->create_donor();
		$campaign_id = $this->create_campaign();
		$transaction = $this->make_transaction(
			array(
				'donor_id'    => $donor_id,
				'campaign_id' => $campaign_id,
				'status'      => 'pending',
				'amount'      => 5000,
				'tip_amount'  => 300,
			)
		);
		$this->store->create( $transaction );

		$donor    = $this->donor_store->read( $donor_id );
		$campaign = $this->campaign_store->read( $campaign_id );
		$this->assertSame( 0, $donor->total_donated );
		$this->assertSame( 0, $donor->total_tip );
		$this->assertSame( 0, $donor->transaction_count );
		$this->assertSame( 0, $campaign->total_raised );
		$this->assertSame( 0, $campaign->transaction_count );
	}

	/**
	 * Test that test and live transactions are tracked in separate aggregate fields.
	 */
	public function test_test_and_live_transactions_tracked_separately(): void {
		$donor_id    = $this->create_donor();
		$campaign_id = $this->create_campaign();

		// 2 live transactions.
		$live_data = [ [ 3000, 100 ], [ 2000, 200 ] ];
		foreach ( $live_data as [ $amount, $tip ] ) {
			$this->store->create(
				$this->make_transaction(
					[
						'donor_id'    => $donor_id,
						'campaign_id' => $campaign_id,
						'status'      => 'completed',
						'amount'      => $amount,
						'tip_amount'  => $tip,
						'is_test'     => false,
					]
				)
			);
		}

		// 3 test transactions, so every live figure differs from its test one.
		$test_data = [ [ 1000, 50 ], [ 4000, 150 ], [ 700, 25 ] ];
		foreach ( $test_data as [ $amount, $tip ] ) {
			$this->store->create(
				$this->make_transaction(
					[
						'donor_id'    => $donor_id,
						'campaign_id' => $campaign_id,
						'status'      => 'completed',
						'amount'      => $amount,
						'tip_amount'  => $tip,
						'is_test'     => true,
					]
				)
			);
		}

		$donor = $this->donor_store->read( $donor_id );
		$this->assertSame( 5000, $donor->total_donated );
		$this->assertSame( 300, $donor->total_tip );
		$this->assertSame( 2, $donor->transaction_count );
		$this->assertSame( 5700, $donor->test_total_donated );
		$this->assertSame( 225, $donor->test_total_tip );
		$this->assertSame( 3, $donor->test_transaction_count );

		$campaign = $this->campaign_store->read( $campaign_id );
		$this->assertSame( 5000, $campaign->total_raised );
		$this->assertSame( 2, $campaign->transaction_count );
		$this->assertSame( 5700, $campaign->test_total_raised );
		$this->assertSame( 3, $campaign->test_transaction_count );
	}

	/**
	 * Test that a later gift moves the donor's last donation date, not the first.
	 */
	public function test_later_gift_updates_last_not_first(): void {
		$donor_id = $this->create_donor();

		foreach ( [ '2025-01-01 00:00:00', '2025-01-01 00:00:01' ] as $date ) {
			$this->store->create(
				$this->make_transaction(
					[
						'donor_id'       => $donor_id,
						'status'         => 'completed',
						'date_completed' => $date,
					]
				)
			);
		}

		$donor = $this->donor_store->read( $donor_id );
		$this->assertSame( '2025-01-01 00:00:00', $donor->first_transaction );
		$this->assertSame( '2025-01-01 00:00:01', $donor->last_transaction );
	}

	/**
	 * Test that refund never produces negative totals.
	 */
	public function test_refund_never_produces_negative_totals(): void {
		global $wpdb;

		$donor_id    = $this->create_donor();
		$campaign_id = $this->create_campaign();

		$transaction = $this->make_transaction(
			[
				'donor_id'    => $donor_id,
				'campaign_id' => $campaign_id,
				'status'      => 'completed',
				'amount'      => 1000,
				'tip_amount'  => 100,
			]
		);
		$this->store->create( $transaction );

		// Simulate a data inconsistency: totals are lower than the transaction amount.
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"{$wpdb->prefix}missiondp_donors",
			[ 'total_donated' => 500, 'total_tip' => 50 ],
			[ 'id' => $donor_id ]
		);
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"{$wpdb->prefix}missiondp_campaigns",
			[ 'total_raised' => 500 ],
			[ 'id' => $campaign_id ]
		);

		// Refund — tries to subtract 1000 from 500.
		$transaction->status = 'refunded';
		$this->store->update( $transaction );

		$donor = $this->donor_store->read( $donor_id );
		$this->assertSame( 0, $donor->total_donated );
		$this->assertSame( 0, $donor->total_tip );
		$this->assertSame( 0, $donor->transaction_count );

		$campaign = $this->campaign_store->read( $campaign_id );
		$this->assertSame( 0, $campaign->total_raised );
	}

	/**
	 * Test that a transaction with null campaign_id doesn't error on aggregate update.
	 */
	public function test_null_campaign_id_does_not_error_on_aggregate_update(): void {
		global $wpdb;

		$donor_id = $this->create_donor();

		$transaction = $this->make_transaction(
			[
				'donor_id'    => $donor_id,
				'campaign_id' => null,
				'status'      => 'completed',
				'amount'      => 2500,
				'tip_amount'  => 150,
			]
		);
		$this->store->create( $transaction );

		$this->assertEmpty( $wpdb->last_error, 'Expected no DB error for null campaign_id on create.' );

		$donor = $this->donor_store->read( $donor_id );
		$this->assertSame( 2500, $donor->total_donated );
		$this->assertSame( 150, $donor->total_tip );
		$this->assertSame( 1, $donor->transaction_count );

		// Refund — should also not error.
		$transaction->status = 'refunded';
		$this->store->update( $transaction );

		$this->assertEmpty( $wpdb->last_error, 'Expected no DB error for null campaign_id on refund.' );

		$donor = $this->donor_store->read( $donor_id );
		$this->assertSame( 0, $donor->total_donated );
		$this->assertSame( 0, $donor->total_tip );
		$this->assertSame( 0, $donor->transaction_count );
	}
}
