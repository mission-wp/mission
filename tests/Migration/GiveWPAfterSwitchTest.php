<?php
/**
 * Tests for recurring donations that keep being charged after the move.
 *
 * GiveWP's older Stripe forms save the charge ID (ch_) of a renewal, and
 * Mission saves its payment ID (pi_), so the same payment has two names.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Migration;

use MissionDP\Models\Donor;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;
use MissionDP\Webhooks\ChargeRefundedHandler;
use MissionDP\Webhooks\InvoicePaymentSucceededHandler;

require_once __DIR__ . '/GiveWPTestCase.php';

/**
 * Checks that every payment ends up in Mission exactly once.
 */
class GiveWPAfterSwitchTest extends GiveWPTestCase {

	/**
	 * Remove the claims that renewals leave behind.
	 */
	public function tear_down(): void {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'missiondp_attempts_%'" );

		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Insert a GiveWP plan with the IDs Stripe gave its payments.
	 *
	 * @param array<string, int>   $payments Days ago by transaction ID, first payment first.
	 * @param array<string, mixed> $row      Subscription columns.
	 * @return array{id: int, payments: int[]} Source IDs.
	 */
	private function give_plan( array $payments, array $row = [] ): array {
		$plan = $this->give_subscription(
			$row + [ 'profile_id' => 'sub_moved' ],
			array_map( [ $this, 'local_date' ], array_values( $payments ) )
		);

		foreach ( array_keys( $payments ) as $index => $gateway_id ) {
			$this->give_meta( $plan['payments'][ $index ], '_give_payment_transaction_id', $gateway_id );
		}

		return $plan;
	}

	/**
	 * Insert a renewal that GiveWP recorded after the first migration.
	 *
	 * @param array{id: int, payments: int[]} $plan       Plan from give_plan().
	 * @param string                          $gateway_id Transaction ID.
	 * @param float                           $days_ago   When Stripe made the invoice.
	 * @param string                          $status     GiveWP post status.
	 */
	private function give_renewal( array $plan, string $gateway_id, float $days_ago, string $status = 'give_subscription' ): void {
		global $wpdb;

		$this->give_payment(
			$status,
			[
				'_give_payment_total'          => '25.00',
				'_give_payment_currency'       => 'USD',
				'_give_payment_gateway'        => 'stripe',
				'_give_payment_mode'           => 'live',
				'_give_payment_donor_id'       => $wpdb->get_var( $wpdb->prepare( "SELECT customer_id FROM {$wpdb->prefix}give_subscriptions WHERE id = %d", $plan['id'] ) ),
				'_give_payment_transaction_id' => $gateway_id,
			],
			$plan['payments'][0],
			$this->local_date( $days_ago )
		);
	}

	/**
	 * Add a donation meta row.
	 *
	 * @param int    $payment_id GiveWP donation ID.
	 * @param string $key        Meta key.
	 * @param string $value      Meta value.
	 */
	private function give_meta( int $payment_id, string $key, string $value ): void {
		global $wpdb;

		$wpdb->insert(
			"{$wpdb->prefix}give_donationmeta",
			[
				'donation_id' => $payment_id,
				'meta_key'    => $key,
				'meta_value'  => $value,
			]
		);
	}

	/**
	 * Get a date in the site's time zone.
	 *
	 * @param float $days_ago Days before now.
	 * @return string
	 */
	private function local_date( float $days_ago ): string {
		return wp_date( 'Y-m-d H:i:s', (int) ( time() - $days_ago * DAY_IN_SECONDS ) );
	}

	/**
	 * Report a renewal the way Stripe does.
	 *
	 * @param string $payment_id PaymentIntent ID.
	 * @param float  $days_ago   When it was paid.
	 * @param string $reason     Why Stripe made the invoice.
	 */
	private function stripe_reports( string $payment_id, float $days_ago = 0, string $reason = 'subscription_cycle' ): void {
		( new InvoicePaymentSucceededHandler() )->handle(
			[
				'subscription_id'   => 'sub_moved',
				'payment_intent_id' => $payment_id,
				'billing_reason'    => $reason,
				'paid_at'           => (int) ( time() - $days_ago * DAY_IN_SECONDS ),
			]
		);
	}

	/**
	 * Get the donations of the moved plan.
	 *
	 * @return array<string, string> Status by gateway ID.
	 */
	private function recorded(): array {
		$donations = array_column( Subscription::find_by_gateway_subscription_id( 'sub_moved' )->transactions(), 'status', 'gateway_transaction_id' );
		ksort( $donations );

		return $donations;
	}

	// -------------------------------------------------------------------------
	// One payment, one donation
	// -------------------------------------------------------------------------

	/**
	 * A late event about a renewal that was already moved adds nothing.
	 */
	public function test_late_event_does_not_repeat_a_moved_renewal(): void {
		$this->give_plan(
			[
				'ch_1' => 31,
				'ch_2' => 1,
			]
		);
		$this->migrate();

		$this->stripe_reports( 'pi_2' );

		$this->assertSame( [ 'ch_1', 'ch_2' ], array_keys( $this->recorded() ) );
	}

	/**
	 * While GiveWP stays on, both plugins record each renewal. Running the
	 * migration again links the two, also when the card first failed and was
	 * charged days after Stripe made the invoice.
	 */
	public function test_run_again_does_not_repeat_what_mission_recorded(): void {
		$plan = $this->give_plan( [ 'ch_1' => 62 ] );
		$this->migrate();

		$this->stripe_reports( 'pi_2', 20 );
		$this->stripe_reports( 'pi_3', 0.9 );
		$this->give_renewal( $plan, 'ch_2', 31 );
		$this->give_renewal( $plan, 'ch_3', 1 );
		$this->migrate();

		$this->assertSame( [ 'ch_1', 'pi_2', 'pi_3' ], array_keys( $this->recorded() ) );

		$subscription = Subscription::find_by_gateway_subscription_id( 'sub_moved' );
		$this->assertSame( [ 2, 5000 ], [ $subscription->renewal_count, $subscription->total_renewed ] );
		$this->assertSame( 7500, Donor::find( $subscription->donor_id )->total_donated );
	}

	/**
	 * Renewals only GiveWP or only Mission knows about are all kept.
	 */
	public function test_run_again_keeps_different_renewals(): void {
		$plan = $this->give_plan( [ 'ch_1' => 92 ] );
		$this->migrate();

		$this->give_renewal( $plan, 'ch_2', 61 );
		$this->give_renewal( $plan, 'ch_failed', 30.5, 'failed' );
		$this->stripe_reports( 'pi_3', 30 );
		$this->migrate();

		$this->assertSame(
			[
				'ch_1'      => Transaction::STATUS_COMPLETED,
				'ch_2'      => Transaction::STATUS_COMPLETED,
				'ch_failed' => Transaction::STATUS_FAILED,
				'pi_3'      => Transaction::STATUS_COMPLETED,
			],
			$this->recorded()
		);
	}

	/**
	 * A renewal refunded in GiveWP stays refunded when Stripe reports that it
	 * was paid.
	 */
	public function test_refunded_renewal_does_not_come_back(): void {
		$plan = $this->give_plan( [ 'ch_1' => 62 ] );
		$this->give_renewal( $plan, 'ch_2', 31, 'refunded' );
		$this->migrate();

		$this->stripe_reports( 'pi_2', 30.9 );

		$this->assertSame(
			[
				'ch_1' => Transaction::STATUS_COMPLETED,
				'ch_2' => Transaction::STATUS_REFUNDED,
			],
			$this->recorded()
		);
	}

	/**
	 * The next renewal is never mistaken for the last one, whatever the schedule.
	 *
	 * @dataProvider schedules
	 *
	 * @param string $period GiveWP billing period.
	 * @param float  $last   Days since the last payment GiveWP recorded.
	 */
	public function test_next_renewal_is_recorded( string $period, float $last ): void {
		$this->give_plan( [ 'ch_1' => $last ], [ 'period' => $period ] );
		$this->migrate();

		$this->stripe_reports( 'pi_2' );

		$this->assertSame( [ 'ch_1', 'pi_2' ], array_keys( $this->recorded() ) );
	}

	/**
	 * Schedules, with a next payment that is an hour or two late.
	 *
	 * @return array<string, array{string, float}>
	 */
	public function schedules(): array {
		return [
			'daily'   => [ 'day', 1.05 ],
			'weekly'  => [ 'week', 7.05 ],
			'monthly' => [ 'month', 31.05 ],
			'yearly'  => [ 'year', 366.05 ],
		];
	}

	/**
	 * A payment Stripe made outside the schedule is not one GiveWP recorded.
	 */
	public function test_extra_payment_is_recorded(): void {
		$this->give_plan( [ 'ch_1' => 10 ] );
		$this->migrate();

		$this->stripe_reports( 'pi_extra', 0, 'subscription_update' );

		$this->assertSame( [ 'ch_1', 'pi_extra' ], array_keys( $this->recorded() ) );
	}

	/**
	 * A donation that turned out to be one payment doesn't hide the next, like
	 * an older invoice that Stripe manages to charge days later.
	 */
	public function test_late_charge_after_a_known_renewal_is_recorded(): void {
		$this->give_plan(
			[
				'ch_1' => 16,
				'ch_3' => 2,
			],
			[ 'period' => 'week' ]
		);
		$this->migrate();

		$this->stripe_reports( 'pi_3', 1.9 );
		$this->stripe_reports( 'pi_2' );
		$this->stripe_reports( 'pi_3', 1.9 );

		$this->assertSame( [ 'ch_1', 'ch_3', 'pi_2' ], array_keys( $this->recorded() ) );
	}

	/**
	 * Running again recognizes a weekly renewal that was charged after the next
	 * one, but not one that only GiveWP knows about.
	 */
	public function test_run_again_recognizes_a_late_charge(): void {
		$plan = $this->give_plan( [ 'ch_1' => 23 ], [ 'period' => 'week' ] );
		$this->migrate();

		$this->stripe_reports( 'pi_4', 1.9 );
		$this->stripe_reports( 'pi_3', 1 );
		$this->give_renewal( $plan, 'ch_4', 2 );
		$this->give_renewal( $plan, 'ch_3', 9 );
		$this->give_renewal( $plan, 'ch_2', 16 );
		$this->migrate();

		$this->assertSame( [ 'ch_1', 'ch_2', 'pi_3', 'pi_4' ], array_keys( $this->recorded() ) );
	}

	/**
	 * A weekly renewal Mission missed is not mistaken for the one after it.
	 */
	public function test_run_again_keeps_a_missed_weekly_renewal(): void {
		$plan = $this->give_plan( [ 'ch_1' => 16 ], [ 'period' => 'week' ] );
		$this->migrate();

		$this->stripe_reports( 'pi_3', 1.9 );
		$this->give_renewal( $plan, 'ch_2', 9 );
		$this->migrate();

		$this->assertSame( [ 'ch_1', 'ch_2', 'pi_3' ], array_keys( $this->recorded() ) );
	}

	/**
	 * Undoing a migration keeps the payments Mission recorded itself. Migrating
	 * again puts them back where they belong.
	 */
	public function test_migrating_after_an_undo_does_not_repeat_renewals(): void {
		$plan = $this->give_plan( [ 'ch_1' => 31 ] );
		$job  = $this->migrate();
		$this->stripe_reports( 'pi_2', 0.1 );
		$this->give_renewal( $plan, 'ch_2', 0.2 );

		$undo = $this->service->start_rollback( $job, get_current_user_id() );
		$this->run_until_terminal( $undo['job_id'] );
		$this->assertNull( Subscription::find_by_gateway_subscription_id( 'sub_moved' ) );
		$this->migrate();

		$subscription = Subscription::find_by_gateway_subscription_id( 'sub_moved' );
		$this->assertSame( [ 'ch_1', 'pi_2' ], array_keys( $this->recorded() ) );
		$this->assertSame( [ 1, 2500 ], [ $subscription->renewal_count, $subscription->total_renewed ] );
		$this->assertSame( 5000, Donor::find( $subscription->donor_id )->total_donated );
	}

	// -------------------------------------------------------------------------
	// Changes made in GiveWP after the first run
	// -------------------------------------------------------------------------

	/**
	 * Running again brings over refunds and cancellations made in GiveWP since,
	 * without emailing anyone.
	 */
	public function test_run_again_brings_refunds_and_cancellations(): void {
		global $wpdb;

		$plan = $this->give_plan(
			[
				'ch_1' => 33,
				'ch_2' => 3,
			]
		);
		$this->migrate();
		$donor_id = Subscription::find_by_gateway_subscription_id( 'sub_moved' )->donor_id;
		$this->assertSame( 5000, Donor::find( $donor_id )->total_donated );

		$wpdb->update( $wpdb->posts, [ 'post_status' => 'refunded' ], [ 'ID' => $plan['payments'][1] ] );
		$wpdb->update( "{$wpdb->prefix}give_subscriptions", [ 'status' => 'cancelled' ], [ 'id' => $plan['id'] ] );
		reset_phpmailer_instance();
		$this->migrate();

		$subscription = Subscription::find_by_gateway_subscription_id( 'sub_moved' );
		$refunded     = Transaction::find_by_gateway_transaction_id( 'ch_2' );
		$this->assertSame( [ Subscription::STATUS_CANCELLED, 0 ], [ $subscription->status, $subscription->renewal_count ] );
		$this->assertNotNull( $subscription->date_cancelled );
		$this->assertSame( [ Transaction::STATUS_REFUNDED, 2500 ], [ $refunded->status, $refunded->amount_refunded ] );
		$this->assertNotNull( $refunded->date_refunded );
		$this->assertSame( 2500, Donor::find( $donor_id )->total_donated );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * A refund in GiveWP also reaches a renewal that Mission recorded itself.
	 */
	public function test_run_again_refunds_what_mission_recorded(): void {
		$plan = $this->give_plan( [ 'ch_1' => 31 ] );
		$this->migrate();

		$this->stripe_reports( 'pi_2' );
		$this->give_renewal( $plan, 'ch_2', 0.1, 'refunded' );
		$this->migrate();

		$this->assertSame(
			[
				'ch_1' => Transaction::STATUS_COMPLETED,
				'pi_2' => Transaction::STATUS_REFUNDED,
			],
			$this->recorded()
		);
	}

	/**
	 * GiveWP sometimes saves a renewal without an ID. Once Stripe reported the
	 * payment, its refund is recognized too.
	 */
	public function test_refund_reaches_a_donation_without_an_id(): void {
		$this->give_plan(
			[
				'ch_1' => 31,
				''     => 1,
			]
		);
		$this->migrate();

		$this->stripe_reports( 'pi_2', 0.9 );
		( new ChargeRefundedHandler() )->handle(
			[
				'payment_intent_id' => 'pi_2',
				'charge_id'         => 'ch_2',
				'amount_refunded'   => 2500,
			]
		);

		$this->assertSame( Transaction::STATUS_REFUNDED, $this->recorded()[''] );
	}

	/**
	 * Running again never undoes a refund or a cancellation made in Mission.
	 */
	public function test_run_again_keeps_changes_made_in_mission(): void {
		$this->give_plan( [ 'ch_1' => 3 ] );
		$this->migrate();

		$subscription         = Subscription::find_by_gateway_subscription_id( 'sub_moved' );
		$subscription->status = Subscription::STATUS_CANCELLED;
		$subscription->save();
		$donation                  = Transaction::find_by_gateway_transaction_id( 'ch_1' );
		$donation->status          = Transaction::STATUS_REFUNDED;
		$donation->amount_refunded = $donation->total_amount;
		$donation->save();
		$this->migrate();

		$this->assertSame( Subscription::STATUS_CANCELLED, $subscription->fresh()->status );
		$this->assertSame( [ 'ch_1' => Transaction::STATUS_REFUNDED ], $this->recorded() );
	}

	/**
	 * The admin has to know which Stripe account to connect, but GiveWP keeps
	 * its secret keys in the same setting, and those must not be copied.
	 */
	public function test_stripe_account_name_is_kept_without_its_keys(): void {
		global $wpdb;

		$account = [
			'live_secret_key' => 'sk_live_do_not_copy',
			'account_id'      => 'acct_give',
		];
		update_option(
			'give_settings',
			[
				'_give_stripe_default_account'  => 'account_1',
				'_give_stripe_get_all_accounts' => [
					'account_1' => [ 'account_name' => 'Main office' ] + $account,
					'account_2' => [ 'account_name' => 'Food bank' ] + $account,
				],
			]
		);
		$default = $this->give_plan( [ 'ch_1' => 3 ], [ 'profile_id' => 'sub_default' ] );
		$other   = $this->give_plan( [ 'ch_2' => 3 ], [ 'profile_id' => 'sub_other' ] );
		$this->give_meta( $other['payments'][0], '_give_stripe_account_slug', 'account_2' );
		$this->migrate();

		$names = array_map(
			static fn( string $id ): string => Subscription::find_by_gateway_subscription_id( $id )->get_meta( '_givewp_stripe_account' ),
			[ 'sub_default', 'sub_other' ]
		);
		$this->assertSame( [ 'Main office', 'Food bank' ], $names );

		foreach ( [ 'subscriptionmeta', 'transactionmeta', 'donormeta', 'migration_phases' ] as $table ) {
			$this->assertStringNotContainsString( 'sk_live', (string) wp_json_encode( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}missiondp_{$table}" ) ) );
		}
	}
}
