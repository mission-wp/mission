<?php
/**
 * Tests that donor and campaign totals follow a donation through every change.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Reporting;

use MissionDP\Database\DatabaseModule;
use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;
use MissionDP\Models\Transaction;
use MissionDP\Reporting\ReportingService;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Donation totals test class.
 */
class DonationTotalsTest extends WP_UnitTestCase {

	/**
	 * Donor under test.
	 *
	 * @var Donor
	 */
	private Donor $donor;

	/**
	 * Campaign under test.
	 *
	 * @var Campaign
	 */
	private Campaign $campaign;

	/**
	 * Create tables once before any tests run.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		DatabaseModule::create_tables();
	}

	/**
	 * Create a donor and a campaign.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->donor = new Donor( [ 'email' => 'totals@example.com' ] );
		$this->donor->save();
		$this->campaign = $this->create_campaign( 'First' );
	}

	/**
	 * Clean up tables after each test.
	 */
	public function tear_down(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( [ 'transactionmeta', 'transactions', 'transaction_history', 'donormeta', 'donors', 'campaignmeta', 'campaigns' ] as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_{$table}" );
		}
		// phpcs:enable

		delete_option( 'timezone_string' );

		parent::tear_down();
	}

	/**
	 * Create a saved campaign.
	 *
	 * @param string $title Campaign title.
	 * @return Campaign
	 */
	private function create_campaign( string $title ): Campaign {
		$campaign = new Campaign( [ 'title' => $title ] );
		$campaign->save();

		return $campaign;
	}

	/**
	 * Create a completed live donation of $50.00, a $2.00 covered fee and a $7.50 tip.
	 *
	 * @param array<string, mixed> $overrides Property overrides.
	 * @return Transaction
	 */
	private function give( array $overrides = [] ): Transaction {
		$transaction = new Transaction(
			array_merge(
				[
					'status'         => 'completed',
					'donor_id'       => $this->donor->id,
					'campaign_id'    => $this->campaign->id,
					'amount'         => 5000,
					'fee_amount'     => 200,
					'tip_amount'     => 750,
					'total_amount'   => 5950,
					'is_test'        => false,
					'date_completed' => '2026-06-01 12:00:00',
				],
				$overrides
			)
		);
		$transaction->save();

		return $transaction;
	}

	/**
	 * Assert the donor's stored totals, and that a rebuild agrees with them.
	 *
	 * @param int $donated Expected donation total.
	 * @param int $tip     Expected tip total.
	 * @param int $count   Expected donation count.
	 */
	private function assert_donor( int $donated, int $tip, int $count ): void {
		foreach ( [ 'stored', 'rebuilt' ] as $source ) {
			$donor = Donor::find( $this->donor->id );
			$this->assertSame( [ $donated, $tip, $count ], [ $donor->total_donated, $donor->total_tip, $donor->transaction_count ], "Donor totals ({$source})" );
			Donor::recompute_aggregates( $this->donor->id );
		}
	}

	/**
	 * Assert a campaign's stored totals, and that a rebuild agrees with them.
	 *
	 * @param Campaign $campaign Campaign to check.
	 * @param int      $raised   Expected amount raised.
	 * @param int      $count    Expected donation count.
	 * @param int      $donors   Expected donor count.
	 */
	private function assert_campaign( Campaign $campaign, int $raised, int $count, int $donors ): void {
		foreach ( [ 'stored', 'rebuilt' ] as $source ) {
			$fresh = Campaign::find( $campaign->id );
			$this->assertSame( [ $raised, $count, $donors ], [ $fresh->total_raised, $fresh->transaction_count, $fresh->donor_count ], "Campaign totals ({$source})" );
			Campaign::recompute_aggregates( $campaign->id );
		}
	}

	/**
	 * Refunding the donation and its covered fee leaves the tip total alone.
	 */
	public function test_refund_of_covered_fee_does_not_reduce_tip(): void {
		$transaction                  = $this->give();
		$transaction->amount_refunded = 5200;
		$transaction->save();

		$this->assert_donor( 0, 750, 1 );
		$this->assert_campaign( $this->campaign, 0, 1, 1 );
	}

	/**
	 * A full refund clears every total.
	 */
	public function test_full_refund_clears_totals(): void {
		$transaction                  = $this->give();
		$transaction->amount_refunded = 5950;
		$transaction->status          = 'refunded';
		$transaction->save();

		$this->assert_donor( 0, 0, 0 );
		$this->assert_campaign( $this->campaign, 0, 0, 0 );
	}

	/**
	 * Rebuilding a campaign's totals keeps partial refunds deducted.
	 */
	public function test_campaign_rebuild_keeps_refund(): void {
		$transaction                  = $this->give();
		$transaction->amount_refunded = 2000;
		$transaction->save();

		$this->assert_campaign( $this->campaign, 3000, 1, 1 );
	}

	/**
	 * Moving a donation moves its money.
	 */
	public function test_campaign_change_moves_total(): void {
		$second      = $this->create_campaign( 'Second' );
		$transaction = $this->give();
		$transaction->set_campaign( $second->id );
		$transaction->save();

		$this->assert_campaign( $this->campaign, 0, 0, 0 );
		$this->assert_campaign( $second, 5000, 1, 1 );
		$this->assert_donor( 5000, 750, 1 );
	}

	/**
	 * Giving twice to a campaign counts two donations but one donor.
	 */
	public function test_second_gift_does_not_count_the_donor_twice(): void {
		$this->give();
		$this->give();

		$this->assert_donor( 10000, 1500, 2 );
		$this->assert_campaign( $this->campaign, 10000, 2, 1 );
	}

	/**
	 * Moving one of a donor's two donations leaves them counted in both campaigns.
	 */
	public function test_campaign_change_keeps_remaining_donor(): void {
		$second = $this->create_campaign( 'Second' );
		$this->give();
		$transaction = $this->give();
		$transaction->set_campaign( $second->id );
		$transaction->save();

		$this->assert_campaign( $this->campaign, 5000, 1, 1 );
		$this->assert_campaign( $second, 5000, 1, 1 );
	}

	/**
	 * Deleting a partly refunded donation removes only what was left of it.
	 */
	public function test_delete_after_partial_refund(): void {
		$this->give();
		$transaction                  = $this->give();
		$transaction->amount_refunded = 2000;
		$transaction->save();
		$transaction->delete();

		$this->assert_donor( 5000, 750, 1 );
		$this->assert_campaign( $this->campaign, 5000, 1, 1 );
	}

	/**
	 * Leaving completed after a partial refund removes only what was left.
	 *
	 * @dataProvider uncounted_statuses
	 *
	 * @param string $status Status that is not counted.
	 */
	public function test_status_change_after_partial_refund( string $status ): void {
		$this->give();
		$transaction                  = $this->give();
		$transaction->amount_refunded = 2000;
		$transaction->save();
		$transaction->status = $status;
		$transaction->save();

		$this->assert_donor( 5000, 750, 1 );
		$this->assert_campaign( $this->campaign, 5000, 1, 1 );
	}

	/**
	 * Every status that is not counted.
	 *
	 * @return array<string, array{string}>
	 */
	public function uncounted_statuses(): array {
		return [
			'refunded'  => [ 'refunded' ],
			'cancelled' => [ 'cancelled' ],
			'failed'    => [ 'failed' ],
			'pending'   => [ 'pending' ],
		];
	}

	/**
	 * Completing, undoing and completing again counts a donation once.
	 */
	public function test_round_trip_through_pending_counts_once(): void {
		$transaction         = $this->give();
		$transaction->status = 'pending';
		$transaction->save();
		$transaction->status = 'completed';
		$transaction->save();

		$this->assert_donor( 5000, 750, 1 );
		$this->assert_campaign( $this->campaign, 5000, 1, 1 );
	}

	/**
	 * Recording an older gift does not make it the donor's latest.
	 */
	public function test_older_gift_updates_first_not_last(): void {
		$this->give();
		$this->give( [ 'date_completed' => '2025-02-01 12:00:00' ] );

		$donor = Donor::find( $this->donor->id );

		$this->assertSame( '2025-02-01 12:00:00', $donor->first_transaction );
		$this->assertSame( '2026-06-01 12:00:00', $donor->last_transaction );
	}

	/**
	 * Annual receipts leave refunded money out.
	 */
	public function test_annual_receipt_excludes_refunds(): void {
		$partial                  = $this->give();
		$partial->amount_refunded = 2000;
		$partial->save();
		$whole                  = $this->give();
		$whole->amount_refunded = 5200;
		$whole->save();

		$reporting = new ReportingService();
		$receipt   = $reporting->donor_annual_receipt_data( $this->donor->id, 2026 );

		$this->assertSame( [ 'USD' => 3000 ], $receipt['totals'] );
		$this->assertSame( [ 3000 ], array_column( $receipt['transactions'], 'amount' ) );
		$this->assertSame(
			[
				[
					'year'   => 2026,
					'totals' => [ 'USD' => 3000 ],
					'count'  => 1,
				],
			],
			$reporting->donor_annual_summary( $this->donor->id )
		);
	}

	/**
	 * Gifts in different currencies are never added together.
	 */
	public function test_annual_receipt_keeps_currencies_apart(): void {
		$this->give();
		$this->give( [ 'amount' => 1000 ] );
		$this->give(
			[
				'currency' => 'eur',
				'amount'   => 2500,
			]
		);

		$reporting = new ReportingService();
		$expected  = [
			'EUR' => 2500,
			'USD' => 6000,
		];

		$this->assertSame( $expected, $reporting->donor_annual_receipt_data( $this->donor->id, 2026 )['totals'] );
		$this->assertSame( $expected, $reporting->donor_annual_summary( $this->donor->id )[0]['totals'] );
	}

	/**
	 * Tax years follow the site's timezone.
	 */
	public function test_annual_receipt_uses_site_timezone(): void {
		update_option( 'timezone_string', 'America/New_York' );

		// 9pm on December 31, 2025 in New York.
		$this->give( [ 'date_completed' => '2026-01-01 02:00:00' ] );

		$reporting = new ReportingService();

		$this->assertSame( [ 'USD' => 5000 ], $reporting->donor_annual_receipt_data( $this->donor->id, 2025 )['totals'] );
		$this->assertSame( [], $reporting->donor_annual_receipt_data( $this->donor->id, 2026 )['totals'] );
		$this->assertSame( [ 2025 ], array_column( $reporting->donor_annual_summary( $this->donor->id ), 'year' ) );
	}

	/**
	 * A backdated manual gift counts on the date the admin picked.
	 */
	public function test_backdated_manual_gift_completes_on_its_date(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin );

		$request = new WP_REST_Request( 'POST', '/mission-donation-platform/v1/transactions' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				[
					'donor_email'      => 'totals@example.com',
					'donor_first_name' => 'Jane',
					'donation_amount'  => 5000,
					'date_created'     => '2024-12-31',
				]
			)
		);
		$response = rest_do_request( $request );

		$this->assertSame( 201, $response->get_status() );
		$this->assertStringStartsWith( '2024-12-31', (string) Transaction::find( $response->get_data()['transaction_id'] )->date_completed );
	}
}
