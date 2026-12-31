<?php
/**
 * Tests for the amounts of donations moved from GiveWP.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Migration;

use MissionDP\Models\Donor;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;

require_once __DIR__ . '/GiveWPTestCase.php';

/**
 * GiveWP's totals include the fee the donor covered; Mission keeps the two apart.
 */
class GiveWPAmountsTest extends GiveWPTestCase {

	/**
	 * Insert a completed donation.
	 *
	 * @param int         $donor GiveWP donor ID.
	 * @param string      $total Amount paid.
	 * @param string|null $fee   Covered fee, or null when GiveWP saved none.
	 * @param int         $first First donation, for renewals.
	 * @return int Payment post ID.
	 */
	private function gift( int $donor, string $total, ?string $fee, int $first = 0 ): int {
		return $this->give_payment(
			$first ? 'give_subscription' : 'publish',
			array_filter(
				[
					'_give_payment_total'         => $total,
					'_give_payment_currency'      => 'USD',
					'_give_payment_gateway'       => 'stripe',
					'_give_payment_mode'          => 'live',
					'_give_payment_donor_id'      => (string) $donor,
					'_give_is_donation_recurring' => $first ? '1' : null,
					'_give_fee_amount'            => $fee,
				],
				'is_string'
			),
			$first
		);
	}

	/**
	 * Get the donation, fee and total of a migrated record.
	 *
	 * @param Transaction|Subscription $record Mission record.
	 * @return int[]
	 */
	private function split_of( Transaction|Subscription $record ): array {
		return [ $record->amount, $record->fee_amount, $record->total_amount ];
	}

	/**
	 * A covered fee is not part of the gift, and neither counts toward totals.
	 */
	public function test_covered_fee_is_kept_apart(): void {
		$donor   = $this->give_donor( 'fay@example.com', 'Fay Lee' );
		$covered = $this->gift( $donor, '51.800000', '1.800000' );
		$none    = $this->gift( $donor, '20.00', null );
		$broken  = $this->gift( $donor, '5.00', '5.00' );
		$this->migrate();

		$split = fn( int $id ): array => $this->split_of( $this->migrated( Transaction::class, '_givewp_payment_id', $id ) );
		$this->assertSame( [ 5000, 180, 5180 ], $split( $covered ) );
		$this->assertSame( [ 2000, 0, 2000 ], $split( $none ) );
		$this->assertSame( [ 500, 0, 500 ], $split( $broken ), 'A fee as large as the donation is bad data.' );
		$this->assertSame( 7500, Donor::find_by_email( 'fay@example.com' )->total_donated );
	}

	/**
	 * Renewals follow the fee of the amount they were charged, and Mission's
	 * own renewals repeat the subscription's split.
	 */
	public function test_covered_fee_on_recurring_donations(): void {
		global $wpdb;

		$donor = $this->give_donor( 'gil@example.com', 'Gil Roy' );
		$first = $this->gift( $donor, '25.90', '0.90' );

		// The donor later changed the amount, and GiveWP went on copying the first fee.
		$unsaved = $this->gift( $donor, '25.90', null, $first );
		$changed = $this->gift( $donor, '51.80', '0.90', $first );
		$wpdb->insert(
			"{$wpdb->prefix}give_subscriptions",
			[
				'customer_id'          => $donor,
				'recurring_amount'     => '51.80',
				'recurring_fee_amount' => '1.80',
				'parent_payment_id'    => $first,
				'profile_id'           => 'sub_fee',
			]
		);
		$with_fee = (int) $wpdb->insert_id;

		// Older versions of GiveWP's add-on have no fee on the subscription itself.
		$old_first = $this->gift( $donor, '25.90', '0.90' );
		$wpdb->insert(
			"{$wpdb->prefix}give_subscriptions",
			[
				'customer_id'       => $donor,
				'recurring_amount'  => '25.90',
				'parent_payment_id' => $old_first,
				'profile_id'        => 'sub_old',
			]
		);
		$without_fee = (int) $wpdb->insert_id;
		$this->migrate();

		$split = fn( int $id ): array => $this->split_of( $this->migrated( Transaction::class, '_givewp_payment_id', $id ) );
		$this->assertSame( [ 2500, 90, 2590 ], $split( $first ) );
		$this->assertSame( [ 2500, 90, 2590 ], $split( $unsaved ) );
		$this->assertSame( [ 5000, 180, 5180 ], $split( $changed ) );

		$subscription = $this->migrated( Subscription::class, '_givewp_subscription_id', $with_fee );
		$this->assertSame( [ 5000, 180, 5180 ], $this->split_of( $subscription ) );
		$this->assertSame( [ 5000, 180, 5180 ], $this->split_of( $subscription->record_renewal() ) );
		$this->assertSame(
			[ 2500, 90, 2590 ],
			$this->split_of( $this->migrated( Subscription::class, '_givewp_subscription_id', $without_fee ) )
		);
	}
}
