<?php
/**
 * Tests for the DonorDataStore class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Database\DataStore;

use MissionDP\Database\DatabaseModule;
use MissionDP\Database\DataStore\DonorDataStore;
use MissionDP\Models\Donor;
use MissionDP\Models\Transaction;
use WP_UnitTestCase;

/**
 * DonorDataStore test class.
 */
class DonorDataStoreTest extends WP_UnitTestCase {

	private DonorDataStore $store;

	/**
	 * Create tables once for all tests in this class.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		DatabaseModule::create_tables();
	}

	/**
	 * Set up each test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->store = new DonorDataStore();
	}

	/**
	 * Clean up tables after each test.
	 */
	public function tear_down(): void {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donors" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donormeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transactions" );

		parent::tear_down();
	}

	/**
	 * Build a Donor model with sensible defaults.
	 */
	private function make_donor( array $overrides = array() ): Donor {
		static $counter = 0;
		$counter++;

		return new Donor(
			array_merge(
				array(
					'email'      => "donor{$counter}@example.com",
					'first_name' => 'Test',
					'last_name'  => 'Donor',
				),
				$overrides
			)
		);
	}

	// -------------------------------------------------------------------------
	// CRUD
	// -------------------------------------------------------------------------

	/**
	 * Test create and read.
	 */
	public function test_create_and_read(): void {
		$donor = $this->make_donor( array( 'email' => 'crud@example.com' ) );
		$id    = $this->store->create( $donor );

		$this->assertGreaterThan( 0, $id );

		$read = $this->store->read( $id );
		$this->assertInstanceOf( Donor::class, $read );
		$this->assertSame( 'crud@example.com', $read->email );
	}

	/**
	 * Test update.
	 */
	public function test_update(): void {
		$donor = $this->make_donor();
		$this->store->create( $donor );

		$donor->first_name = 'Updated';
		$this->store->update( $donor );

		$read = $this->store->read( $donor->id );
		$this->assertSame( 'Updated', $read->first_name );
	}

	/**
	 * Test delete.
	 */
	public function test_delete(): void {
		$donor = $this->make_donor();
		$id    = $this->store->create( $donor );

		$this->assertTrue( $this->store->delete( $id ) );
		$this->assertNull( $this->store->read( $id ) );
	}

	// -------------------------------------------------------------------------
	// find_by_email
	// -------------------------------------------------------------------------

	/**
	 * Test find by email.
	 */
	public function test_find_by_email(): void {
		$donor = $this->make_donor( array( 'email' => 'find@example.com' ) );
		$this->store->create( $donor );

		$found = $this->store->find_by_email( 'find@example.com' );
		$this->assertInstanceOf( Donor::class, $found );
		$this->assertSame( 'find@example.com', $found->email );
	}

	/**
	 * Test find by email not found returns null.
	 */
	public function test_find_by_email_not_found_returns_null(): void {
		$this->assertNull( $this->store->find_by_email( 'nope@example.com' ) );
	}

	// -------------------------------------------------------------------------
	// Query
	// -------------------------------------------------------------------------

	/**
	 * Test query with search.
	 */
	public function test_query_with_search(): void {
		$this->store->create( $this->make_donor( array( 'email' => 'alice@example.com', 'first_name' => 'Alice' ) ) );
		$this->store->create( $this->make_donor( array( 'email' => 'bob@example.com', 'first_name' => 'Bob' ) ) );

		$results = $this->store->query( array( 'search' => 'alice' ) );

		$this->assertCount( 1, $results );
		$this->assertSame( 'Alice', $results[0]->first_name );
	}

	/**
	 * Test query with multi-word search matches tokens across first and last name.
	 */
	public function test_query_with_multi_word_search_matches_across_name_columns(): void {
		$this->store->create( $this->make_donor( array( 'email' => 'a@example.com', 'first_name' => 'Antwon', 'last_name' => 'Klein' ) ) );
		$this->store->create( $this->make_donor( array( 'email' => 'b@example.com', 'first_name' => 'Antwon', 'last_name' => 'Smith' ) ) );
		$this->store->create( $this->make_donor( array( 'email' => 'c@example.com', 'first_name' => 'Bob', 'last_name' => 'Klein' ) ) );

		// "antwon klein" should match only the Antwon Klein donor.
		$results = $this->store->query( array( 'search' => 'antwon klein' ) );
		$this->assertCount( 1, $results );
		$this->assertSame( 'Antwon', $results[0]->first_name );
		$this->assertSame( 'Klein', $results[0]->last_name );

		// Reverse word order works the same.
		$results = $this->store->query( array( 'search' => 'klein antwon' ) );
		$this->assertCount( 1, $results );
		$this->assertSame( 'a@example.com', $results[0]->email );

		// Partial tokens still match.
		$results = $this->store->query( array( 'search' => 'ant kle' ) );
		$this->assertCount( 1, $results );
		$this->assertSame( 'a@example.com', $results[0]->email );

		// Single-token search still works.
		$this->assertCount( 2, $this->store->query( array( 'search' => 'antwon' ) ) );
		$this->assertCount( 2, $this->store->query( array( 'search' => 'klein' ) ) );
	}

	/**
	 * Test that count() matches query() row count for multi-word search.
	 */
	public function test_count_matches_query_with_multi_word_search(): void {
		$this->store->create( $this->make_donor( array( 'first_name' => 'Antwon', 'last_name' => 'Klein' ) ) );
		$this->store->create( $this->make_donor( array( 'first_name' => 'Antwon', 'last_name' => 'Smith' ) ) );
		$this->store->create( $this->make_donor( array( 'first_name' => 'Bob', 'last_name' => 'Klein' ) ) );

		$args    = array( 'search' => 'antwon klein' );
		$results = $this->store->query( $args );
		$count   = $this->store->count( $args );

		$this->assertCount( 1, $results );
		$this->assertSame( 1, $count );
	}

	// -------------------------------------------------------------------------
	// Meta
	// -------------------------------------------------------------------------

	/**
	 * Test meta CRUD.
	 */
	public function test_meta_crud(): void {
		$donor = $this->make_donor();
		$id    = $this->store->create( $donor );

		// Add.
		$meta_id = $this->store->add_meta( $id, 'source', 'website' );
		$this->assertIsInt( $meta_id );

		// Get.
		$this->assertSame( 'website', $this->store->get_meta( $id, 'source' ) );

		// Update.
		$this->store->update_meta( $id, 'source', 'referral' );
		$this->assertSame( 'referral', $this->store->get_meta( $id, 'source' ) );

		// Delete.
		$this->assertTrue( $this->store->delete_meta( $id, 'source' ) );
		$this->assertSame( '', $this->store->get_meta( $id, 'source' ) );
	}

	// -------------------------------------------------------------------------
	// Aggregates
	// -------------------------------------------------------------------------

	/**
	 * Create a completed transaction through the normal lifecycle.
	 */
	private function complete_transaction( int $donor_id, array $overrides = [] ): Transaction {
		$transaction = new Transaction(
			array_merge(
				[
					'status'         => 'completed',
					'donor_id'       => $donor_id,
					'amount'         => 5000,
					'tip_amount'     => 500,
					'total_amount'   => 5500,
					'date_completed' => '2026-06-12 10:00:00',
				],
				$overrides
			)
		);
		$transaction->save();

		return $transaction;
	}

	/**
	 * Zero a donor's live totals, as a stale save did before 1.6.4.
	 */
	private function zero_totals( int $donor_id ): void {
		global $wpdb;

		$wpdb->update(
			"{$wpdb->prefix}missiondp_donors",
			[ 'total_donated' => 0, 'total_tip' => 0, 'transaction_count' => 0, 'first_transaction' => null, 'last_transaction' => null ],
			[ 'id' => $donor_id ]
		);
	}

	/**
	 * Test saving a donor loaded before a donation landed keeps the new totals.
	 */
	public function test_stale_save_does_not_overwrite_totals(): void {
		$stale = $this->make_donor();
		$stale->save();

		$this->complete_transaction( $stale->id );
		$this->complete_transaction( $stale->id, [ 'amount' => 700, 'is_test' => true ] );

		$stale->city = 'Austin';
		$this->assertTrue( $stale->save() );

		$donor = $this->store->read( $stale->id );
		$this->assertSame( 'Austin', $donor->city );
		$this->assertSame( 5000, $donor->total_donated );
		$this->assertSame( 500, $donor->total_tip );
		$this->assertSame( 1, $donor->transaction_count );
		$this->assertSame( '2026-06-12 10:00:00', $donor->first_transaction );
		$this->assertSame( '2026-06-12 10:00:00', $donor->last_transaction );
		$this->assertSame( 700, $donor->test_total_donated );
		$this->assertSame( 1, $donor->test_transaction_count );
	}

	/**
	 * Test a recompute lands on the same totals the refund flow left behind.
	 */
	public function test_recompute_nets_out_partial_refunds(): void {
		$donor = $this->make_donor();
		$donor->save();

		// One refund inside the donation, one that eats into the tip.
		$small                  = $this->complete_transaction( $donor->id );
		$small->amount_refunded = 2000;
		$small->save();
		$large                  = $this->complete_transaction( $donor->id );
		$large->amount_refunded = 5200;
		$large->save();

		$expected = $this->store->read( $donor->id );
		$this->assertSame( 3000, $expected->total_donated );
		$this->assertSame( 800, $expected->total_tip );

		$this->store->recompute_aggregates( $donor->id );

		$this->assertEquals( $expected, $this->store->read( $donor->id ) );
	}

	/**
	 * Test the repair restores zeroed donors, net of refunds.
	 */
	public function test_repair_restores_zeroed_totals(): void {
		$donor = $this->make_donor();
		$donor->save();
		$this->complete_transaction( $donor->id );
		$refunded                  = $this->complete_transaction( $donor->id );
		$refunded->amount_refunded = 1000;
		$refunded->save();
		$this->zero_totals( $donor->id );

		$this->assertSame( 1, $this->store->repair_undercounted_aggregates() );

		$fresh = $this->store->read( $donor->id );
		$this->assertSame( 9000, $fresh->total_donated );
		$this->assertSame( 1000, $fresh->total_tip );
		$this->assertSame( 2, $fresh->transaction_count );
		$this->assertSame( '2026-06-12 10:00:00', $fresh->last_transaction );

		$this->assertSame( 0, $this->store->repair_undercounted_aggregates() );
	}

	/**
	 * Test the repair never lowers totals that were imported from another
	 * system and so have no matching transactions.
	 */
	public function test_repair_leaves_imported_totals_alone(): void {
		$history_only = $this->make_donor( [ 'total_donated' => 90000, 'transaction_count' => 12 ] );
		$history_only->save();

		$no_count = $this->make_donor( [ 'total_donated' => 90000 ] );
		$no_count->save();
		( new Transaction( [ 'status' => 'completed', 'donor_id' => $no_count->id, 'amount' => 5000 ] ) )->save_silent();

		$this->assertSame( 0, $this->store->repair_undercounted_aggregates() );
		$this->assertSame( 90000, $this->store->read( $history_only->id )->total_donated );
		$this->assertSame( 90000, $this->store->read( $no_count->id )->total_donated );
	}
}
