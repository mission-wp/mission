<?php
/**
 * Tests for the CreateSubscriptionEndpoint class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Rest\Endpoints;

use MissionDP\Database\DatabaseModule;
use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;
use MissionDP\Settings\SettingsService;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * CreateSubscriptionEndpoint test class.
 */
class CreateSubscriptionEndpointTest extends WP_UnitTestCase {

	/**
	 * REST server instance.
	 *
	 * @var \WP_REST_Server
	 */
	private \WP_REST_Server $server;

	/**
	 * Campaign ID for tests.
	 *
	 * @var int
	 */
	private int $campaign_id;

	/**
	 * Body of the last Mission API request.
	 *
	 * @var array|null
	 */
	private ?array $last_api_body = null;

	/**
	 * Authorization header of the last Mission API request.
	 *
	 * @var string
	 */
	private string $last_api_auth = '';

	/**
	 * Create tables once for all tests in this class.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_activity_log" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_transaction_history" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_notes" );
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

		global $wp_rest_server;
		$this->server = $wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init' );

		update_option(
			SettingsService::OPTION_NAME,
			[
				'stripe_accounts'    => [
					[
						'site_id'           => 'site_default',
						'site_token'        => 'tok_test_abc123',
						'account_id'        => 'acct_test_connected',
						'display_name'      => 'Default Account',
						'connection_status' => 'connected',
						'charges_enabled'   => true,
						'webhook_secret'    => 'whsec_default',
						'is_default'        => true,
						'connected_at'      => gmdate( 'c' ),
					],
				],
				'stripe_site_token'  => 'tok_test_abc123',
				'stripe_account_id'  => 'acct_test_connected',
				'stripe_fee_percent' => 2.9,
				'stripe_fee_fixed'   => 30,
				'test_mode'          => false,
			]
		);

		$campaign = new Campaign(
			[
				'title'       => 'General Fund',
				'goal_amount' => 100000,
			]
		);
		$campaign->save();
		$this->campaign_id = $campaign->id;

		$this->last_api_body = null;
		add_filter( 'pre_http_request', [ $this, 'mock_api_success' ], 10, 3 );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		global $wp_rest_server, $wpdb;

		$wp_rest_server = null;

		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transactionmeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transactions" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_subscriptionmeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_subscriptions" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donormeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donors" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_campaignmeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_campaigns" );

		delete_option( SettingsService::OPTION_NAME );

		remove_filter( 'pre_http_request', [ $this, 'mock_api_success' ], 10 );

		parent::tear_down();
	}

	/**
	 * Mock: Mission API returns a successful subscription.
	 *
	 * @param false|array $preempt Whether to preempt the request.
	 * @param array       $args    Request arguments.
	 * @param string      $url     Request URL.
	 * @return array|false
	 */
	public function mock_api_success( $preempt, $args, $url ) {
		if ( ! str_contains( $url, 'api.missionwp.com/create-subscription' ) ) {
			return $preempt;
		}

		$this->last_api_body = json_decode( $args['body'], true );
		$this->last_api_auth = (string) ( $args['headers']['Authorization'] ?? '' );

		return [
			'response' => [ 'code' => 200 ],
			'body'     => wp_json_encode(
				[
					'client_secret'        => 'pi_test123_secret_abc456',
					'connected_account_id' => 'acct_test_connected',
					'subscription_id'      => 'sub_test123',
					'customer_id'          => 'cus_test123',
				]
			),
		];
	}

	/**
	 * Build and dispatch a create-subscription request with sensible defaults.
	 *
	 * @param array $overrides Parameters to override the defaults.
	 * @return \WP_REST_Response
	 */
	private function make_request( array $overrides = [] ): \WP_REST_Response {
		$defaults = [
			'donation_amount'  => 5000,
			'tip_amount'       => 0,
			'fee_amount'       => 0,
			'donor_email'      => 'jane@example.com',
			'donor_first_name' => 'Jane',
			'donor_last_name'  => 'Doe',
			'frequency'        => 'monthly',
			'campaign_id'      => $this->campaign_id,
		];

		$request = new WP_REST_Request( 'POST', '/mission-donation-platform/v1/donations/create-subscription' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( array_merge( $defaults, $overrides ) ) );

		return $this->server->dispatch( $request );
	}

	// =========================================================================
	// Tests
	// =========================================================================

	/**
	 * Test an ended campaign refuses new recurring donations before anyone is charged.
	 */
	public function test_ended_campaign_refuses_donations(): void {
		$campaign         = Campaign::find( $this->campaign_id );
		$campaign->status = Campaign::STATUS_ENDED;
		$campaign->save();

		$response = $this->make_request();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'campaign_closed', $response->get_data()['code'] );
		$this->assertNull( $this->last_api_body );
		$this->assertSame( 0, Subscription::count() );
	}

	/**
	 * Test a subscription and its first transaction are created as pending.
	 */
	public function test_creates_pending_subscription_and_transaction(): void {
		$response = $this->make_request( [
			'tip_amount' => 750,
			'fee_amount' => 175,
		] );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'pi_test123_secret_abc456', $data['client_secret'] );

		$subscription = Subscription::find( $data['subscription_id'] );
		$transaction  = Transaction::find( $data['transaction_id'] );

		$this->assertSame( 'pending', $subscription->status );
		$this->assertSame( 'monthly', $subscription->frequency );
		$this->assertSame( 'sub_test123', $subscription->gateway_subscription_id );
		$this->assertSame( 'cus_test123', $subscription->gateway_customer_id );
		$this->assertSame( 'pending', $transaction->status );
		$this->assertSame( 'pi_test123', $transaction->gateway_transaction_id );

		foreach ( [ $subscription, $transaction ] as $record ) {
			$this->assertSame( 4825, $record->amount );
			$this->assertSame( 175, $record->fee_amount );
			$this->assertSame( 750, $record->tip_amount );
			$this->assertSame( 5750, $record->total_amount );
			$this->assertFalse( $record->is_test );
			$this->assertSame( 'acct_test_connected', $record->get_meta( 'stripe_account_id' ) );
		}

		// The tip pays its own processing fee: round( 196.75 ) - round( 175 ) = 22.
		$this->assertSame( 5022, $this->last_api_body['donation_amount'] );
		$this->assertSame( 728, $this->last_api_body['tip_amount'] );
		$this->assertFalse( $this->last_api_body['test_mode'] );
		$this->assertSame( $subscription->id, $transaction->subscription_id );
		$this->assertSame( 'tip', $this->last_api_body['fee_mode'] );
		$this->assertFalse( $this->last_api_body['tip_hidden'] );
		$this->assertSame( '', $this->last_api_body['page_url'] );
	}

	/**
	 * Test a recurring donation is charged through the account chosen on the form.
	 */
	public function test_honors_form_selected_account_id(): void {
		( new SettingsService() )->add_stripe_account(
			[
				'site_id'           => 'site_second',
				'site_token'        => 'tok_second',
				'account_id'        => 'acct_second',
				'connection_status' => 'connected',
				'charges_enabled'   => true,
			]
		);

		$this->make_request( [ 'stripe_account_id' => 'acct_second' ] );
		$this->assertSame( 'Bearer tok_second', $this->last_api_auth );

		// Forms without a choice keep using the default account.
		$this->make_request();
		$this->assertSame( 'Bearer tok_test_abc123', $this->last_api_auth );
	}

	/**
	 * Test a hidden tip forces flat fee mode and a zero tip in the API body.
	 */
	public function test_tip_hidden_forces_flat_fee_mode_in_api_body(): void {
		$this->make_request( [
			'tip_amount' => 750,
			'fee_mode'   => 'tip',
			'tip_hidden' => true,
			'page_url'   => 'https://example.org/donate/',
		] );

		$this->assertSame( 'flat', $this->last_api_body['fee_mode'] );
		$this->assertSame( 0, $this->last_api_body['tip_amount'] );
		$this->assertSame( 5000, $this->last_api_body['donation_amount'] );
		$this->assertTrue( $this->last_api_body['tip_hidden'] );
		$this->assertSame( 'https://example.org/donate/', $this->last_api_body['page_url'] );
	}

	/**
	 * Test a hidden tip stores meta on both the transaction and subscription.
	 */
	public function test_tip_hidden_stores_meta_on_transaction_and_subscription(): void {
		$response     = $this->make_request( [
			'tip_amount' => 750,
			'tip_hidden' => true,
			'page_url'   => 'https://example.org/donate/',
		] );
		$data         = $response->get_data();
		$subscription = Subscription::find( $data['subscription_id'] );
		$transaction  = Transaction::find( $data['transaction_id'] );

		$this->assertSame( 0, $subscription->tip_amount );
		$this->assertSame( 0, $transaction->tip_amount );
		$this->assertSame( 'flat', $subscription->get_meta( 'fee_mode' ) );
		$this->assertSame( 'flat', $transaction->get_meta( 'fee_mode' ) );
		$this->assertSame( '1', $subscription->get_meta( 'tip_hidden' ) );
		$this->assertSame( '1', $transaction->get_meta( 'tip_hidden' ) );
	}

	/**
	 * Test starting a recurring donation emails nobody, and that the tribute's
	 * notification fields are sanitized.
	 */
	public function test_tribute_is_sanitized_and_not_emailed_before_payment(): void {
		reset_phpmailer_instance();

		$response = $this->make_request( [
			'tribute_type'     => 'in_honor',
			'honoree_name'     => 'Grandma Rose',
			'notify_method'    => 'email',
			'notify_email'     => 'victim@example.com',
			'notify_address_1' => '<b>1 Main St</b>',
			'notify_city'      => '<i>Austin</i>',
			'message'          => "<script>alert(1)</script>With love\nAlways",
		] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 0, tests_retrieve_phpmailer_instance()->mock_sent );

		$tribute = Transaction::find( $response->get_data()['transaction_id'] )->tribute();
		$this->assertSame( 'email', $tribute->notify_method );
		$this->assertSame( '1 Main St', $tribute->notify_address_1 );
		$this->assertSame( 'Austin', $tribute->notify_city );
		$this->assertSame( "With love\nAlways", $tribute->message );
		$this->assertNull( $tribute->notification_sent_at );
	}

	/**
	 * Knowing someone's email is not enough to change their contact details.
	 */
	public function test_existing_donor_details_change_only_after_payment(): void {
		$donor = new Donor(
			[
				'email'     => 'known@example.com',
				'phone'     => '555-0100',
				'address_1' => '1 Old Road',
				'address_2' => 'Flat 2',
				'city'      => 'Oldtown',
			]
		);
		$donor->save();

		$response = $this->make_request(
			[
				'donor_email' => 'known@example.com',
				'phone'       => '555-0199',
				'address_1'   => '9 New Street',
				'city'        => 'Newtown',
				'country'     => 'US',
			]
		);

		$unpaid = Donor::find( $donor->id );
		$this->assertSame( '555-0100', $unpaid->phone );
		$this->assertSame( '1 Old Road', $unpaid->address_1 );

		$transaction         = Transaction::find( $response->get_data()['transaction_id'] );
		$transaction->status = Transaction::STATUS_COMPLETED;
		$transaction->save();

		$paid = Donor::find( $donor->id );
		$this->assertSame( '555-0199', $paid->phone );
		$this->assertSame( '9 New Street', $paid->address_1 );
		$this->assertSame( '', $paid->address_2 );
		$this->assertSame( 'Newtown', $paid->city );
	}
}
