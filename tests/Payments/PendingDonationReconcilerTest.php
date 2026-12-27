<?php
/**
 * Tests for the PendingDonationReconciler.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Payments;

use MissionDP\Database\DatabaseModule;
use MissionDP\Models\Donor;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;
use MissionDP\Payments\PaymentIntentVerifier;
use MissionDP\Payments\PendingDonationReconciler;
use MissionDP\Settings\SettingsService;
use MissionDP\Webhooks\PaymentIntentSucceededHandler;
use WP_UnitTestCase;

/**
 * Pending donation reconciler test class. The Mission API is mocked.
 */
class PendingDonationReconcilerTest extends WP_UnitTestCase {

	/**
	 * Mocked Stripe status per PaymentIntent ID.
	 *
	 * @var array<string, string>
	 */
	private array $stripe = [];

	/**
	 * PaymentIntent IDs that were looked up.
	 *
	 * @var string[]
	 */
	private array $checked = [];

	/**
	 * Authorization header and mode of each lookup, by PaymentIntent ID.
	 *
	 * @var array<string, array{string, bool}>
	 */
	private array $asked_as = [];

	/**
	 * Create tables once before any tests run.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		DatabaseModule::create_tables();
	}

	/**
	 * Connect Stripe and mock the API.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->stripe  = [];
		$this->checked = [];

		update_option(
			SettingsService::OPTION_NAME,
			[
				'test_mode'       => false,
				'stripe_accounts' => [
					[
						'account_id' => 'acct_1',
						'site_token' => 'tok_1',
						'is_default' => true,
					],
					[
						'account_id' => 'acct_2',
						'site_token' => 'tok_2',
					],
				],
			]
		);

		add_filter( 'pre_http_request', [ $this, 'mock_api' ], 10, 3 );
	}

	/**
	 * Clean up plugin tables and settings.
	 */
	public function tear_down(): void {
		global $wpdb;

		foreach ( [ 'transactionmeta', 'transactions', 'subscriptionmeta', 'subscriptions', 'donors' ] as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_{$table}" );
		}

		delete_option( SettingsService::OPTION_NAME );
		remove_filter( 'pre_http_request', [ $this, 'mock_api' ], 10 );

		parent::tear_down();
	}

	/**
	 * Answer lookups from $this->stripe; unknown IDs get a server error.
	 *
	 * @param false|array $preempt Preempt value.
	 * @param array       $args    Request arguments.
	 * @param string      $url     Request URL.
	 * @return false|array
	 */
	public function mock_api( $preempt, $args, $url ) {
		if ( ! str_contains( $url, '/confirm-payment-intent' ) ) {
			return $preempt;
		}

		$body                  = json_decode( $args['body'], true );
		$id                    = $body['payment_intent_id'];
		$this->checked[]       = $id;
		$this->asked_as[ $id ] = [ $args['headers']['Authorization'], $body['test_mode'] ];

		return [
			'response' => [ 'code' => isset( $this->stripe[ $id ] ) ? 200 : 500 ],
			'body'     => wp_json_encode( [ 'status' => $this->stripe[ $id ] ?? '' ] ),
		];
	}

	/**
	 * Create a pending checkout donation.
	 *
	 * @param string $intent PaymentIntent ID.
	 * @param int    $days   Age in days.
	 * @param array  $data   Column overrides.
	 * @return Transaction
	 */
	private function pending( string $intent, int $days, array $data = [] ): Transaction {
		$date        = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$transaction = new Transaction(
			array_merge(
				[
					'status'                 => 'pending',
					'amount'                 => 1000,
					'total_amount'           => 1000,
					'payment_gateway'        => 'stripe',
					'gateway_transaction_id' => $intent,
					'date_created'           => $date,
				],
				$data
			)
		);
		$transaction->save();
		$transaction->add_meta( 'stripe_account_id', 'acct_1' );

		return $transaction;
	}

	/**
	 * Run the daily check.
	 */
	private function reconcile(): void {
		( new PendingDonationReconciler( new PaymentIntentVerifier( new SettingsService() ), new PaymentIntentSucceededHandler() ) )->reconcile();
	}

	/**
	 * A paid donation whose confirmation never arrived is recorded on its own date.
	 */
	public function test_paid_donation_is_completed(): void {
		$donor = new Donor( [ 'email' => 'paid@example.com' ] );
		$donor->save();
		$paid               = $this->pending( 'pi_paid', 3, [ 'donor_id' => $donor->id ] );
		$this->stripe['pi_paid'] = 'succeeded';

		$this->reconcile();

		$after = Transaction::find( $paid->id );
		$this->assertSame( 'completed', $after->status );
		$this->assertSame( $paid->date_created, $after->date_completed );
		$this->assertSame( 1000, Donor::find( $donor->id )->total_donated );
	}

	/**
	 * A paid first payment also starts its recurring donation.
	 */
	public function test_paid_recurring_donation_is_activated(): void {
		$subscription = new Subscription(
			[
				'status'                  => 'pending',
				'amount'                  => 1000,
				'gateway_subscription_id' => 'sub_1',
			]
		);
		$subscription->save();
		$this->pending( 'pi_sub', 3, [ 'subscription_id' => $subscription->id, 'type' => 'monthly', 'is_test' => true ] )
			->update_meta( 'stripe_account_id', 'acct_2' );
		$this->stripe['pi_sub'] = 'succeeded';

		$this->reconcile();

		$this->assertSame( 'active', Subscription::find( $subscription->id )->status );
		// Asked with the account and mode the donation was made with.
		$this->assertSame( [ 'Bearer tok_2', true ], $this->asked_as['pi_sub'] );
	}

	/**
	 * Checkouts that Stripe closed, or that were abandoned for a week, are closed quietly.
	 */
	public function test_dead_checkouts_are_cancelled(): void {
		$subscription = new Subscription( [ 'status' => 'pending' ] );
		$subscription->save();
		$closed    = $this->pending( 'pi_closed', 2, [ 'subscription_id' => $subscription->id ] );
		$abandoned = $this->pending( 'pi_old', 8 );
		$recent    = $this->pending( 'pi_recent', 3 );
		$bank      = $this->pending( 'pi_bank', 8 );

		$this->stripe = [
			'pi_closed' => 'canceled',
			'pi_old'    => 'requires_payment_method',
			'pi_recent' => 'requires_payment_method',
			'pi_bank'   => 'processing',
		];

		$announced = did_action( 'mission_subscription_status_pending_to_cancelled' );
		$this->reconcile();

		$this->assertSame( 'cancelled', Transaction::find( $closed->id )->status );
		$this->assertSame( 'cancelled', Subscription::find( $subscription->id )->status );
		$this->assertSame( $announced, did_action( 'mission_subscription_status_pending_to_cancelled' ) );
		$this->assertSame( 'cancelled', Transaction::find( $abandoned->id )->status );
		$this->assertSame( 'pending', Transaction::find( $recent->id )->status );
		$this->assertSame( 'pending', Transaction::find( $bank->id )->status );
	}

	/**
	 * Fresh, imported and unanswered donations are left as they are.
	 */
	public function test_uncertain_donations_are_left_alone(): void {
		$this->pending( 'pi_fresh', 0 );
		$this->pending( 'pi_import', 9, [ 'import_job_id' => 4 ] );
		$unknown = $this->pending( 'pi_unknown', 30 );

		$this->reconcile();

		$this->assertSame( [ 'pi_unknown' ], $this->checked );
		$this->assertSame( 'pending', Transaction::find( $unknown->id )->status );
	}

	/**
	 * Donations that stay pending take turns instead of blocking the ones behind them.
	 */
	public function test_unresolved_donations_do_not_block_the_queue(): void {
		add_filter( 'mission_pending_donation_batch_size', static fn() => 1 );
		$this->pending( 'pi_stuck', 30 );
		$this->pending( 'pi_next', 20 );

		global $wpdb;
		$wpdb->query( "UPDATE {$wpdb->prefix}missiondp_transactions SET date_modified = date_created" );

		$this->reconcile();
		$this->reconcile();

		$this->assertSame( [ 'pi_stuck', 'pi_next' ], $this->checked );
	}

	/**
	 * A donation completed by a webhook while others are being checked stays completed.
	 */
	public function test_donation_completed_during_the_check_is_kept(): void {
		$this->pending( 'pi_a', 5 );
		$other = $this->pending( 'pi_b', 4 );

		$webhook = static function ( $preempt, $args ) use ( $other ) {
			if ( str_contains( (string) $args['body'], 'pi_a' ) ) {
				( new PaymentIntentSucceededHandler() )->handle( [ 'payment_intent_id' => 'pi_b' ] );
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $webhook, 5, 2 );
		$this->reconcile();
		remove_filter( 'pre_http_request', $webhook, 5 );

		$this->assertSame( 'completed', Transaction::find( $other->id )->status );
	}

	/**
	 * A payment that goes through after all still counts.
	 */
	public function test_late_payment_revives_a_closed_donation(): void {
		$late         = $this->pending( 'pi_late', 9 );
		$late->status = 'cancelled';
		$late->save();

		( new PaymentIntentSucceededHandler() )->handle( [ 'payment_intent_id' => 'pi_late' ] );

		$this->assertSame( 'completed', Transaction::find( $late->id )->status );
	}

	/**
	 * The check runs with the daily recurring payments check.
	 */
	public function test_check_is_hooked_to_the_daily_event(): void {
		$this->assertNotFalse( has_action( 'missiondp_check_recurring_payments' ) );
		$this->pending( 'pi_hooked', 3 );
		$this->stripe['pi_hooked'] = 'succeeded';

		do_action( 'missiondp_check_recurring_payments' );

		$this->assertContains( 'pi_hooked', $this->checked );
	}
}
