<?php
/**
 * Tests that subscription changes stay in step with what Stripe bills.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Subscriptions;

use MissionDP\Database\DatabaseModule;
use MissionDP\Database\DataStore\SubscriptionDataStore;
use MissionDP\DonorDashboard\DashboardContextBuilder;
use MissionDP\Models\Donor;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;
use MissionDP\Settings\SettingsService;
use MissionDP\Webhooks\InvoicePaymentSucceededHandler;
use MissionDP\Webhooks\SubscriptionUpdatedHandler;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Subscription billing test class.
 */
class SubscriptionBillingTest extends WP_UnitTestCase {

	/**
	 * Requests sent to the Mission API, as [ endpoint, body, authorization ].
	 *
	 * @var array<int, array{string, array<string, mixed>, string}>
	 */
	private array $api_calls = [];

	/**
	 * Donor that owns the subscriptions under test.
	 *
	 * @var Donor
	 */
	private Donor $donor;

	/**
	 * Create tables once before any tests run.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		DatabaseModule::create_tables();
	}

	/**
	 * Create a donor and capture Mission API calls.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->api_calls = [];

		$this->donor = new Donor(
			[
				'email'      => 'billing@example.com',
				'first_name' => 'Jane',
			]
		);
		$this->donor->save();

		add_filter( 'pre_http_request', [ $this, 'capture_api_call' ], 10, 3 );
	}

	/**
	 * Clean up tables and settings after each test.
	 */
	public function tear_down(): void {
		global $wpdb;

		remove_filter( 'pre_http_request', [ $this, 'capture_api_call' ], 10 );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( [ 'subscriptionmeta', 'subscriptions', 'transactionmeta', 'transactions', 'donormeta', 'donors' ] as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_{$table}" );
		}
		// phpcs:enable

		delete_option( SettingsService::OPTION_NAME );

		parent::tear_down();
	}

	/**
	 * Record a Mission API call and answer with success.
	 *
	 * @param mixed                $preempt Short-circuit value.
	 * @param array<string, mixed> $args    Request arguments.
	 * @param string               $url     Request URL.
	 * @return mixed
	 */
	public function capture_api_call( $preempt, $args, $url ) {
		if ( ! str_contains( $url, 'api.missionwp.com' ) ) {
			return $preempt;
		}

		$this->api_calls[] = [
			basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ),
			(array) json_decode( (string) ( $args['body'] ?? '' ), true ),
			(string) ( $args['headers']['Authorization'] ?? '' ),
		];

		return [
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'body'     => wp_json_encode(
				[
					'success'              => true,
					'client_secret'        => 'seti_1_secret_1',
					'connected_account_id' => 'acct_1',
					'card'                 => [
						'brand' => 'visa',
						'last4' => '4242',
					],
				]
			),
			'headers'  => [],
			'cookies'  => [],
		];
	}

	/**
	 * Store settings, with a connected Stripe account by default.
	 *
	 * @param bool $connected Whether Stripe is connected.
	 */
	private function store_settings( bool $connected = true ): void {
		update_option(
			SettingsService::OPTION_NAME,
			[
				'test_mode'          => false,
				'currency'           => 'USD',
				'stripe_fee_percent' => 2.9,
				'stripe_fee_fixed'   => 30,
				'stripe_accounts'    => $connected
					? [
						[
							'account_id'      => 'acct_1',
							'site_token'      => 'tok_1',
							'charges_enabled' => true,
							'is_default'      => true,
						],
						[
							'account_id' => 'acct_2',
							'site_token' => 'tok_2',
						],
					]
					: [],
			]
		);
	}

	/**
	 * Create a saved Stripe subscription.
	 *
	 * @param array<string, mixed> $overrides Property overrides.
	 * @return Subscription
	 */
	private function create_subscription( array $overrides = [] ): Subscription {
		$subscription = new Subscription(
			array_merge(
				[
					'status'                  => Subscription::STATUS_ACTIVE,
					'donor_id'                => $this->donor->id,
					'amount'                  => 5000,
					'total_amount'            => 5000,
					'payment_gateway'         => 'stripe',
					'gateway_subscription_id' => 'sub_1',
					'gateway_customer_id'     => 'cus_1',
					'is_test'                 => false,
				],
				$overrides
			)
		);
		$subscription->save();

		return $subscription;
	}

	/**
	 * Dispatch a REST request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path under the plugin namespace.
	 * @param array<string, mixed> $body   JSON body.
	 * @return WP_REST_Response
	 */
	private function dispatch( string $method, string $path, array $body ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/mission-donation-platform/v1' . $path );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );

		return rest_do_request( $request );
	}

	/**
	 * Act as an administrator.
	 */
	private function act_as_admin(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_userdata( $admin )->add_cap( 'manage_options' );
		wp_set_current_user( $admin );
	}

	/**
	 * Act as the donor who owns the subscription.
	 */
	private function act_as_donor(): void {
		$user = self::factory()->user->create( [ 'user_email' => 'billing@example.com' ] );

		$this->donor->user_id = $user;
		$this->donor->save();

		wp_set_current_user( $user );
	}

	/**
	 * The admin status menu reaches Stripe for changes that affect billing.
	 *
	 * @dataProvider billing_status_changes
	 *
	 * @param string $from     Starting status.
	 * @param string $to       Status picked in the menu.
	 * @param string $endpoint Expected Mission API endpoint.
	 */
	public function test_admin_status_change_reaches_stripe( string $from, string $to, string $endpoint ): void {
		$this->store_settings();
		$this->act_as_admin();
		$subscription = $this->create_subscription(
			[
				'status'  => $from,
				'is_test' => true,
			]
		);
		$subscription->add_meta( 'stripe_account_id', 'acct_2' );

		$response = $this->dispatch( 'PATCH', "/subscriptions/{$subscription->id}", [ 'status' => $to ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ $endpoint ], array_column( $this->api_calls, 0 ) );

		// The subscription's own account and mode count, not the site's current ones.
		$this->assertSame( 'Bearer tok_2', $this->api_calls[0][2] );
		$this->assertSame(
			[
				'subscription_id' => 'sub_1',
				'test_mode'       => true,
			],
			$this->api_calls[0][1]
		);
		$this->assertSame( $to, Subscription::find( $subscription->id )->status );
	}

	/**
	 * Status changes that must reach Stripe.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public function billing_status_changes(): array {
		return [
			'cancel' => [ 'active', 'cancelled', 'cancel-subscription' ],
			'pause'  => [ 'active', 'paused', 'pause-subscription' ],
			'resume' => [ 'paused', 'active', 'resume-subscription' ],
		];
	}

	/**
	 * Cancelling from the status menu records when it happened.
	 */
	public function test_admin_status_cancel_records_date(): void {
		$this->store_settings();
		$this->act_as_admin();
		$subscription = $this->create_subscription();

		$this->dispatch( 'PATCH', "/subscriptions/{$subscription->id}", [ 'status' => 'cancelled' ] );

		$this->assertNotNull( Subscription::find( $subscription->id )->date_cancelled );
	}

	/**
	 * A subscription cancelled at Stripe cannot be switched back on.
	 */
	public function test_admin_cannot_reactivate_cancelled_stripe_subscription(): void {
		$this->store_settings();
		$this->act_as_admin();
		$subscription = $this->create_subscription( [ 'status' => 'cancelled' ] );

		$response = $this->dispatch( 'PATCH', "/subscriptions/{$subscription->id}", [ 'status' => 'active' ] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'cancelled', Subscription::find( $subscription->id )->status );
	}

	/**
	 * Billing changes fail when Stripe cannot be told about them.
	 *
	 * @dataProvider billing_methods
	 *
	 * @param string            $method Model method.
	 * @param array<int, mixed> $args   Method arguments.
	 */
	public function test_billing_change_fails_without_connected_account( string $method, array $args ): void {
		$this->store_settings( false );
		$subscription = $this->create_subscription();

		$result = $subscription->$method( ...$args );

		$this->assertWPError( $result );
		$this->assertSame( 'active', Subscription::find( $subscription->id )->status );
		$this->assertSame( 5000, Subscription::find( $subscription->id )->amount );
	}

	/**
	 * Methods that change what Stripe bills.
	 *
	 * @return array<string, array{string, array<int, mixed>}>
	 */
	public function billing_methods(): array {
		return [
			'cancel' => [ 'cancel', [] ],
			'pause'  => [ 'pause', [] ],
			'amount' => [ 'update_amount', [ 6000, 0 ] ],
		];
	}

	/**
	 * Subscriptions with no Stripe side can still be cancelled locally.
	 */
	public function test_local_subscription_cancels_without_account(): void {
		$this->store_settings( false );
		$subscription = $this->create_subscription( [ 'gateway_subscription_id' => null ] );

		$this->assertTrue( $subscription->cancel() );
		$this->assertSame( 'cancelled', Subscription::find( $subscription->id )->status );
	}

	/**
	 * A covered fee is stored beside the donation, not inside it.
	 */
	public function test_amount_change_keeps_fee_out_of_donation(): void {
		$this->store_settings();
		$this->act_as_donor();
		$subscription = $this->create_subscription();

		$response = $this->dispatch(
			'PUT',
			"/donor-dashboard/subscriptions/{$subscription->id}/amount",
			[
				'donation_amount' => 6212,
				'tip_amount'      => 0,
				'fee_amount'      => 212,
			]
		);

		$fresh = Subscription::find( $subscription->id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 6000, $fresh->amount );
		$this->assertSame( 212, $fresh->fee_amount );
		$this->assertSame( 6212, $fresh->total_amount );
		$this->assertSame( 6212, $this->api_calls[0][1]['donation_amount'] );
	}

	/**
	 * A fee larger than the donation is rejected.
	 */
	public function test_amount_change_rejects_fee_above_donation(): void {
		$this->store_settings();
		$this->act_as_donor();
		$subscription = $this->create_subscription();

		$response = $this->dispatch(
			'PUT',
			"/donor-dashboard/subscriptions/{$subscription->id}/amount",
			[
				'donation_amount' => 5000,
				'tip_amount'      => 0,
				'fee_amount'      => 5000,
			]
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 5000, Subscription::find( $subscription->id )->amount );
	}

	/**
	 * The processing fee on the tip comes out of the tip, as it does at checkout.
	 */
	public function test_amount_change_absorbs_tip_processing_fee(): void {
		$this->store_settings();
		$subscription = $this->create_subscription();

		$subscription->update_amount( 10000, 1500 );

		// 2.9% of the $15.00 tip is 44 cents.
		$this->assertSame( 10044, $this->api_calls[0][1]['donation_amount'] );
		$this->assertSame( 1456, $this->api_calls[0][1]['tip_amount'] );

		$fresh = Subscription::find( $subscription->id );
		$this->assertSame( 10000, $fresh->amount );
		$this->assertSame( 1500, $fresh->tip_amount );
		$this->assertSame( 11500, $fresh->total_amount );
	}

	/**
	 * Donors can fix the card on a subscription whose payment failed.
	 */
	public function test_past_due_subscription_accepts_new_card(): void {
		$this->store_settings();
		$subscription = $this->create_subscription( [ 'status' => 'past_due' ] );

		$this->assertIsArray( $subscription->create_setup_intent() );
		$this->assertIsArray( $subscription->update_payment_method( 'pm_1' ) );
	}

	/**
	 * Past-due subscriptions stay visible to their donor.
	 */
	public function test_past_due_subscription_shows_on_dashboard(): void {
		$this->store_settings();
		$subscription = $this->create_subscription( [ 'status' => 'past_due' ] );

		$built = ( new DashboardContextBuilder( $this->donor, ( new SettingsService() )->get_all() ) )->build( [], [] );
		$rows  = $built['context']['recurring']['activeSubscriptions'];

		$this->assertSame( [ $subscription->id ], array_column( $rows, 'id' ) );
		$this->assertSame( 'past_due', $rows[0]['status'] );
	}

	/**
	 * A successful payment brings a past-due subscription back to active.
	 */
	public function test_successful_renewal_clears_past_due(): void {
		$subscription = $this->create_subscription( [ 'status' => 'past_due' ] );

		( new InvoicePaymentSucceededHandler() )->handle(
			[
				'subscription_id'   => 'sub_1',
				'payment_intent_id' => 'pi_renewal',
			]
		);

		$this->assertSame( 'active', Subscription::find( $subscription->id )->status );
	}

	/**
	 * A late update event cannot revive a cancelled subscription.
	 */
	public function test_late_update_event_does_not_revive_cancelled_subscription(): void {
		$subscription = $this->create_subscription( [ 'status' => 'cancelled' ] );

		( new SubscriptionUpdatedHandler() )->handle(
			[
				'subscription_id' => 'sub_1',
				'status'          => 'active',
			]
		);

		$this->assertSame( 'cancelled', Subscription::find( $subscription->id )->status );
	}

	/**
	 * Two events for one invoice, processed at the same moment, record one renewal.
	 */
	public function test_simultaneous_invoice_events_record_one_renewal(): void {
		$subscription = $this->create_subscription();
		$event        = [
			'subscription_id'   => 'sub_1',
			'payment_intent_id' => 'pi_renewal',
		];

		// Run the second delivery after the first has checked for duplicates but before it inserts.
		$second = static function ( $query ) use ( &$second, $event ) {
			if ( str_starts_with( ltrim( $query ), 'INSERT INTO' ) && str_contains( $query, 'missiondp_transactions' ) ) {
				remove_filter( 'query', $second );
				( new InvoicePaymentSucceededHandler() )->handle( $event );
			}
			return $query;
		};
		add_filter( 'query', $second );

		( new InvoicePaymentSucceededHandler() )->handle( $event );
		remove_filter( 'query', $second );

		$this->assertSame( 1, Transaction::count( [ 'subscription_id' => $subscription->id ] ) );
		$this->assertSame( 1, Subscription::find( $subscription->id )->renewal_count );
	}

	/**
	 * A webhook and the browser's confirm call completing one donation count it once.
	 */
	public function test_simultaneous_completion_counts_donation_once(): void {
		$transaction = new Transaction(
			[
				'status'                 => 'pending',
				'donor_id'               => $this->donor->id,
				'amount'                 => 5000,
				'total_amount'           => 5000,
				'gateway_transaction_id' => 'pi_race',
			]
		);
		$transaction->save();

		$completions = 0;
		$count       = static function () use ( &$completions ) {
			++$completions;
		};
		add_action( 'mission_transaction_status_pending_to_completed', $count );

		$other         = Transaction::find( $transaction->id );
		$other->status = 'completed';

		// Let the other request finish between this one's read and its write.
		$interleave = static function ( $query ) use ( &$interleave, $other ) {
			if ( str_starts_with( ltrim( $query ), 'UPDATE' ) && str_contains( $query, 'missiondp_transactions' ) ) {
				remove_filter( 'query', $interleave );
				$other->save();
			}
			return $query;
		};
		add_filter( 'query', $interleave );

		$transaction->status = 'completed';
		$transaction->save();

		remove_filter( 'query', $interleave );
		remove_action( 'mission_transaction_status_pending_to_completed', $count );

		$this->assertSame( 1, $completions );
		$this->assertSame( 5000, Donor::find( $this->donor->id )->total_donated );
		$this->assertSame( 1, Donor::find( $this->donor->id )->transaction_count );
	}

	/**
	 * The upgrade repairs only subscriptions with the fee stored twice.
	 */
	public function test_upgrade_takes_fee_out_of_affected_amounts(): void {
		$broken  = $this->create_subscription(
			[
				'amount'       => 6212,
				'fee_amount'   => 212,
				'tip_amount'   => 900,
				'total_amount' => 7112,
			]
		);
		$healthy = $this->create_subscription(
			[
				'amount'       => 6000,
				'fee_amount'   => 212,
				'tip_amount'   => 900,
				'total_amount' => 7112,
			]
		);
		$store   = new SubscriptionDataStore();

		$this->assertSame( 1, $store->repair_fee_inclusive_amounts() );
		$this->assertSame( 0, $store->repair_fee_inclusive_amounts() );
		$this->assertSame( 6000, Subscription::find( $broken->id )->amount );
		$this->assertSame( 7112, Subscription::find( $broken->id )->total_amount );
		$this->assertSame( 6000, Subscription::find( $healthy->id )->amount );
	}
}
