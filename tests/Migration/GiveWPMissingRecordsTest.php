<?php
/**
 * Tests for GiveWP donations and subscriptions that are easy to lose.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Migration;

use MissionDP\Models\Donor;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;

require_once __DIR__ . '/GiveWPTestCase.php';

/**
 * Every GiveWP donation arrives, whatever its payment ID or donor.
 */
class GiveWPMissingRecordsTest extends GiveWPTestCase {

	/**
	 * GiveWP reuses payment IDs, so two donations with the same one are still
	 * two donations. A donation Mission already had stands in for one of them.
	 */
	public function test_donations_sharing_a_payment_id_all_arrive(): void {
		$donor  = $this->give_donor( 'ann@example.com', 'Ann Bell' );
		$shared = [
			'_give_payment_donor_id'       => (string) $donor,
			'_give_payment_transaction_id' => 'test-gateway-transaction-id',
		];
		$gifts  = [ $this->give_gift( $shared ), $this->give_gift( $shared ), $this->give_gift( $shared + [ '_give_payment_total' => '40.00' ] ) ];
		$job_id = $this->migrate();

		$this->assertSame( 3, Transaction::count() );
		$this->assertSame( 9000, Donor::find_by_email( 'ann@example.com' )->total_donated );
		foreach ( $gifts as $payment_id ) {
			$this->assertIsObject( $this->migrated( Transaction::class, '_givewp_payment_id', $payment_id ) );
		}

		$transactions = array_column( $this->service->get_status( $job_id )['phases'], null, 'entity' )['transactions'];
		$this->assertSame( [ 3, 0 ], [ $transactions['imported'], $transactions['skipped'] ] );

		$this->migrate();
		$this->assertSame( 3, Transaction::count(), 'Running it again adds nothing.' );
	}

	/**
	 * Two GiveWP subscriptions with the same gateway ID both arrive.
	 */
	public function test_subscriptions_sharing_a_gateway_id_all_arrive(): void {
		$this->give_subscription( [ 'profile_id' => 'sub_same' ], [ '2026-09-04 09:00:00' ] );
		$this->give_subscription( [ 'profile_id' => 'sub_same' ], [ '2026-09-05 09:00:00' ] );
		$this->migrate();

		$this->assertSame( 2, Subscription::count() );
	}

	/**
	 * Donations keep their donor after GiveWP deleted the donor record. Undoing
	 * the migration removes the donor again.
	 */
	public function test_donations_of_deleted_donors_arrive(): void {
		$details  = [
			'_give_payment_donor_id'         => '0',
			'_give_payment_donor_email'      => 'Gone@Example.com ',
			'_give_donor_billing_first_name' => 'Gail',
			'_give_donor_billing_last_name'  => 'Orr',
		];
		$gift     = $this->give_gift( $details );
		$nameless = $this->give_gift( [ '_give_payment_donor_id' => '0' ] );

		// GiveWP leaves the deleted donor's ID on the subscription.
		$give = $this->give_subscription( [ 'customer_id' => 99999 ], [] );
		$this->set_parent( $give['id'], $gift );

		$warnings = implode( ' ', $this->service->scan( 'givewp' )['warnings'] );
		$this->assertStringContainsString( '1 donor was deleted in GiveWP', $warnings );

		$job_id = $this->migrate();
		$gail   = Donor::find_by_email( 'gone@example.com' );

		$this->assertSame( [ 'Gail', 'Orr' ], [ $gail->first_name, $gail->last_name ] );
		$this->assertSame( 2500, $gail->total_donated );
		$this->assertSame( $gail->id, $this->migrated( Transaction::class, '_givewp_payment_id', $gift )->donor_id );
		$this->assertSame( $gail->id, $this->migrated( Subscription::class, '_givewp_subscription_id', $give['id'] )->donor_id );

		$transactions = array_column( $this->service->get_status( $job_id )['phases'], null, 'entity' )['transactions'];
		$this->assertSame( [ $nameless ], $transactions['error_details'][0]['source_ids'] );

		$this->run_until_terminal( $this->service->start_rollback( $job_id, $this->user_id )['job_id'] );
		$this->assertNull( Donor::find_by_email( 'gone@example.com' ) );
	}

	/**
	 * A subscription without a mode of its own has the mode of its first donation.
	 */
	public function test_empty_payment_mode_follows_the_first_donation(): void {
		$donor = $this->give_donor( 'tess@example.com', 'Tess Hall' );
		$mode  = fn( string $mode ): int => $this->give_gift(
			[
				'_give_payment_mode'     => $mode,
				'_give_payment_donor_id' => (string) $donor,
			]
		);
		$row   = [
			'payment_mode' => '',
			'bill_times'   => 9,
		];
		$test  = $this->give_subscription( $row, [] );
		$live  = $this->give_subscription( $row, [] );
		$this->set_parent( $test['id'], $mode( 'test' ) );
		$this->set_parent( $live['id'], $mode( 'live' ) );

		$scan = $this->service->scan( 'givewp' );
		$this->assertSame( [ 1, 1 ], [ $scan['counts']['subscriptions'], $scan['counts']['test_subscriptions'] ] );
		$this->assertStringContainsString( '1 recurring donation ends after', implode( ' ', $scan['warnings'] ) );

		$this->migrate( true );
		$this->assertTrue( $this->migrated( Subscription::class, '_givewp_subscription_id', $test['id'] )->is_test );
		$this->assertFalse( $this->migrated( Subscription::class, '_givewp_subscription_id', $live['id'] )->is_test );
	}

	/**
	 * Point a GiveWP subscription at its first donation.
	 *
	 * @param int $subscription_id GiveWP subscription ID.
	 * @param int $payment_id      Payment post ID.
	 */
	private function set_parent( int $subscription_id, int $payment_id ): void {
		global $wpdb;

		$wpdb->update( "{$wpdb->prefix}give_subscriptions", [ 'parent_payment_id' => $payment_id ], [ 'id' => $subscription_id ] );
	}
}
