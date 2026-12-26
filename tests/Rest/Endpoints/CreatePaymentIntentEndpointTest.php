<?php
/**
 * Tests for the CreatePaymentIntentEndpoint class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Rest\Endpoints;

use MissionDP\Database\DatabaseModule;
use MissionDP\Models\ActivityLog;
use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;
use MissionDP\Models\Transaction;
use MissionDP\Models\Tribute;
use MissionDP\Settings\SettingsService;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * CreatePaymentIntentEndpoint test class.
 */
class CreatePaymentIntentEndpointTest extends WP_UnitTestCase {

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

		// Configure settings needed for every test. The default connected
		// account is what most tests use; specific tests can add more.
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

		// Create a campaign for tests.
		$campaign = new Campaign(
			[
				'title'       => 'General Fund',
				'goal_amount' => 100000,
			]
		);
		$campaign->save();
		$this->campaign_id = $campaign->id;

		// Install the default HTTP mock.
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
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_subscriptions" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donormeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donors" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_campaignmeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_campaigns" );

		delete_option( SettingsService::OPTION_NAME );

		remove_filter( 'pre_http_request', [ $this, 'mock_api_success' ], 10 );
		remove_filter( 'pre_http_request', [ $this, 'mock_api_network_failure' ], 10 );
		remove_filter( 'pre_http_request', [ $this, 'mock_api_non_200' ], 10 );

		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// HTTP Mocks
	// -------------------------------------------------------------------------

	/**
	 * Default mock: Mission API returns a successful PaymentIntent response.
	 *
	 * @param false|array $preempt Whether to preempt the request.
	 * @param array       $args    Request arguments.
	 * @param string      $url     Request URL.
	 * @return array|false
	 */
	public function mock_api_success( $preempt, $args, $url ) {
		if ( ! str_contains( $url, 'api.missionwp.com/create-payment-intent' ) ) {
			return $preempt;
		}

		// Store the request body + auth header for assertions.
		$this->last_api_body = json_decode( $args['body'], true );
		$this->last_api_auth = (string) ( $args['headers']['Authorization'] ?? '' );

		return [
			'response' => [ 'code' => 200 ],
			'body'     => wp_json_encode(
				[
					'client_secret'        => 'pi_test123_secret_abc456',
					'connected_account_id' => $this->mock_connected_account_id,
				]
			),
		];
	}

	/**
	 * Mock: Mission API returns a WP_Error (network failure).
	 *
	 * @param false|array $preempt Whether to preempt the request.
	 * @param array       $args    Request arguments.
	 * @param string      $url     Request URL.
	 * @return \WP_Error|false
	 */
	public function mock_api_network_failure( $preempt, $args, $url ) {
		if ( ! str_contains( $url, 'api.missionwp.com/create-payment-intent' ) ) {
			return $preempt;
		}

		return new \WP_Error( 'http_request_failed', 'Connection timed out' );
	}

	/**
	 * Mock: Mission API returns a non-200 response.
	 *
	 * @param false|array $preempt Whether to preempt the request.
	 * @param array       $args    Request arguments.
	 * @param string      $url     Request URL.
	 * @return array|false
	 */
	public function mock_api_non_200( $preempt, $args, $url ) {
		if ( ! str_contains( $url, 'api.missionwp.com/create-payment-intent' ) ) {
			return $preempt;
		}

		return [
			'response' => [ 'code' => 422 ],
			'body'     => wp_json_encode( [ 'error' => 'Invalid card' ] ),
		];
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * The last API request body captured by the mock.
	 *
	 * @var array|null
	 */
	private ?array $last_api_body = null;

	/**
	 * The last Authorization header captured by the mock.
	 *
	 * @var string
	 */
	private string $last_api_auth = '';

	/**
	 * connected_account_id the mock will echo back in the response.
	 *
	 * @var string
	 */
	private string $mock_connected_account_id = 'acct_test_connected';

	/**
	 * Build and dispatch a create-payment-intent request with sensible defaults.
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
			'frequency'        => 'one_time',
			'campaign_id'      => $this->campaign_id,
		];

		$params = array_merge( $defaults, $overrides );

		$request = new WP_REST_Request( 'POST', '/mission-donation-platform/v1/donations/create-payment-intent' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );

		return $this->server->dispatch( $request );
	}

	/**
	 * Swap the default API mock for a different one.
	 *
	 * @param string $method_name The mock method name on this class.
	 */
	private function swap_mock( string $method_name ): void {
		remove_filter( 'pre_http_request', [ $this, 'mock_api_success' ], 10 );
		add_filter( 'pre_http_request', [ $this, $method_name ], 10, 3 );
	}

	// =========================================================================
	// Validation
	// =========================================================================

	/**
	 * Test rejects invalid email.
	 */
	public function test_rejects_invalid_email(): void {
		$response = $this->make_request( [ 'donor_email' => 'not-an-email' ] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'invalid_email', $response->as_error()->get_error_code() );
	}

	/**
	 * Test rejects zero amount.
	 */
	public function test_rejects_zero_amount(): void {
		$response = $this->make_request( [ 'donation_amount' => 0 ] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'donation_below_minimum', $response->as_error()->get_error_code() );
	}

	/**
	 * Test rejects amount below $1 hard floor.
	 */
	public function test_rejects_below_hard_floor(): void {
		$response = $this->make_request( [ 'donation_amount' => 99 ] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'donation_below_minimum', $response->as_error()->get_error_code() );
	}

	/**
	 * Test minimum amount ($1.00) succeeds.
	 */
	public function test_minimum_amount_succeeds(): void {
		$response = $this->make_request( [ 'donation_amount' => 100 ] );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Test server enforces block-level minimum amount.
	 *
	 * Simulates bypassing the frontend minimum by sending a $5 donation
	 * to a form that requires $10, with the correct source_post_id and form_id.
	 */
	public function test_enforces_block_minimum_amount(): void {
		$form_id = 'f_testmin1';

		// Create a post containing a donation form block with a $10 minimum.
		$post_id = self::factory()->post->create( [
			'post_content' => '<!-- wp:mission-donation-platform/donation-form {"formId":"' . $form_id . '","minimumAmount":1000,"campaignId":' . $this->campaign_id . '} /-->',
			'post_status'  => 'publish',
		] );

		// $5 donation — above the $1 hard floor but below the $10 block minimum.
		$response = $this->make_request( [
			'donation_amount' => 500,
			'source_post_id'  => $post_id,
			'form_id'         => $form_id,
		] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'donation_below_minimum', $response->as_error()->get_error_code() );

		// $10 donation — meets the block minimum.
		$response = $this->make_request( [
			'donation_amount' => 1000,
			'source_post_id'  => $post_id,
			'form_id'         => $form_id,
		] );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Test the minimum is validated against the donor's chosen amount,
	 * before fee recovery is added.
	 */
	public function test_minimum_validated_against_pre_fee_amount(): void {
		$form_id = 'f_prefee1';

		$post_id = self::factory()->post->create( [
			'post_content' => '<!-- wp:mission-donation-platform/donation-form {"formId":"' . $form_id . '","minimumAmount":1000} /-->',
			'post_status'  => 'publish',
		] );

		// The donor chose $9.50; fee recovery pushes the request amount to
		// $10.50, above the $10 minimum. The chosen amount must be validated.
		$response = $this->make_request( [
			'donation_amount' => 1050,
			'fee_amount'      => 100,
			'source_post_id'  => $post_id,
			'form_id'         => $form_id,
		] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'donation_below_minimum', $response->as_error()->get_error_code() );
	}

	/**
	 * Test the hard floor scales with the site currency.
	 */
	public function test_hard_floor_scales_with_currency(): void {
		$settings             = get_option( SettingsService::OPTION_NAME );
		$settings['currency'] = 'JPY';
		update_option( SettingsService::OPTION_NAME, $settings );

		// ¥99 is above JPY's one-major-unit floor; the old flat 100-minor-unit
		// floor would have rejected it.
		$response = $this->make_request( [ 'donation_amount' => 99 ] );

		$this->assertSame( 200, $response->get_status() );

		$response2 = $this->make_request( [
			'donation_amount' => 0,
			'donor_email'     => 'zero@example.com',
		] );

		$this->assertSame( 400, $response2->get_status() );
	}

	/**
	 * Test rejects when Stripe is not connected (empty token).
	 */
	public function test_rejects_when_stripe_not_connected(): void {
		update_option(
			SettingsService::OPTION_NAME,
			[
				'stripe_accounts'    => [],
				'stripe_site_token'  => '',
				'stripe_account_id'  => '',
				'stripe_fee_percent' => 2.9,
				'stripe_fee_fixed'   => 30,
			]
		);

		$response = $this->make_request();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'stripe_not_connected', $response->as_error()->get_error_code() );
	}

	/**
	 * Test required fields rejected when missing.
	 */
	public function test_required_fields_rejected_when_missing(): void {
		// Missing donation_amount.
		$request = new WP_REST_Request( 'POST', '/mission-donation-platform/v1/donations/create-payment-intent' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( [
			'donor_email'      => 'jane@example.com',
			'donor_first_name' => 'Jane',
			'donor_last_name'  => 'Doe',
		] ) );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );

		// Missing email.
		$request2 = new WP_REST_Request( 'POST', '/mission-donation-platform/v1/donations/create-payment-intent' );
		$request2->set_header( 'Content-Type', 'application/json' );
		$request2->set_body( wp_json_encode( [
			'donation_amount'  => 5000,
			'donor_first_name' => 'Jane',
			'donor_last_name'  => 'Doe',
		] ) );

		$response2 = $this->server->dispatch( $request2 );

		$this->assertSame( 400, $response2->get_status() );
	}

	// =========================================================================
	// API Communication
	// =========================================================================

	/**
	 * Test returns 502 on network failure.
	 */
	public function test_returns_502_on_network_failure(): void {
		$this->swap_mock( 'mock_api_network_failure' );

		$response = $this->make_request();

		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'missiondp_api_error', $response->as_error()->get_error_code() );
	}

	/**
	 * Test returns error on API non-200 response.
	 */
	public function test_returns_error_on_api_non_200(): void {
		$this->swap_mock( 'mock_api_non_200' );

		$response = $this->make_request();

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'payment_intent_failed', $response->as_error()->get_error_code() );
	}

	/**
	 * Test tip fee absorption adjusts API payload.
	 *
	 * With donation=5000, tip=500, fee_rate=2.9%, fixed=30:
	 *   total = 5500
	 *   stripe_fee_with_tip    = round(5500 * 0.029 + 30) = round(189.5) = 190 (PHP_ROUND_HALF_UP gives 190)
	 *   stripe_fee_without_tip = round(5000 * 0.029 + 30) = round(175)   = 175
	 *   tip_stripe_fee         = 190 - 175 = 15
	 *   API donation = 5000 + 15 = 5015
	 *   API tip      = 500 - 15  = 485
	 */
	public function test_tip_fee_absorption_adjusts_api_payload(): void {
		$this->make_request( [
			'donation_amount' => 5000,
			'tip_amount'      => 500,
		] );

		$this->assertNotNull( $this->last_api_body );
		$this->assertSame( 5015, $this->last_api_body['donation_amount'] );
		$this->assertSame( 485, $this->last_api_body['tip_amount'] );
	}

	// =========================================================================
	// Response
	// =========================================================================

	/**
	 * Test returns client secret and transaction ID.
	 */
	public function test_returns_client_secret_and_transaction_id(): void {
		$response = $this->make_request();
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'pi_test123_secret_abc456', $data['client_secret'] );
		$this->assertSame( 'acct_test_connected', $data['connected_account_id'] );
		$this->assertArrayHasKey( 'transaction_id', $data );
		$this->assertGreaterThan( 0, $data['transaction_id'] );
	}

	// =========================================================================
	// Donor Upsert
	// =========================================================================

	/**
	 * Test creates new donor.
	 */
	public function test_creates_new_donor(): void {
		$this->make_request( [
			'donor_email'      => 'newdonor@example.com',
			'donor_first_name' => 'Alice',
			'donor_last_name'  => 'Smith',
		] );

		$donor = Donor::find_by_email( 'newdonor@example.com' );

		$this->assertNotNull( $donor );
		$this->assertSame( 'Alice', $donor->first_name );
		$this->assertSame( 'Smith', $donor->last_name );
	}

	/**
	 * Test finds existing donor (no duplicate created).
	 */
	public function test_finds_existing_donor(): void {
		$existing = new Donor( [
			'email'      => 'existing@example.com',
			'first_name' => 'Bob',
			'last_name'  => 'Jones',
		] );
		$existing->save();

		$response = $this->make_request( [
			'donor_email'      => 'existing@example.com',
			'donor_first_name' => 'Bob',
			'donor_last_name'  => 'Jones',
		] );
		$data = $response->get_data();

		// Should still be only one donor with this email.
		$donors = Donor::query( [ 'search' => 'existing@example.com' ] );
		$this->assertCount( 1, $donors );

		// Transaction should reference the existing donor.
		$txn = Transaction::find( $data['transaction_id'] );
		$this->assertSame( $existing->id, $txn->donor_id );
	}

	/**
	 * Test updates donor address when provided.
	 */
	public function test_updates_donor_address(): void {
		$this->make_request( [
			'donor_email' => 'addr@example.com',
			'address_1'   => '123 Main St',
			'address_2'   => 'Suite 4',
			'city'        => 'Springfield',
			'state'       => 'IL',
			'zip'         => '62701',
			'country'     => 'US',
		] );

		$donor = Donor::find_by_email( 'addr@example.com' );

		$this->assertSame( '123 Main St', $donor->address_1 );
		$this->assertSame( 'Suite 4', $donor->address_2 );
		$this->assertSame( 'Springfield', $donor->city );
		$this->assertSame( 'IL', $donor->state );
		$this->assertSame( '62701', $donor->zip );
		$this->assertSame( 'US', $donor->country );
	}

	/**
	 * Test does not overwrite address when not provided.
	 */
	public function test_does_not_overwrite_address_when_not_provided(): void {
		$donor = new Donor( [
			'email'      => 'keepaddr@example.com',
			'first_name' => 'Keep',
			'last_name'  => 'Address',
			'address_1'  => '456 Oak Ave',
			'city'       => 'Portland',
			'state'      => 'OR',
			'zip'        => '97201',
			'country'    => 'US',
		] );
		$donor->save();

		// Request without address fields.
		$this->make_request( [
			'donor_email'      => 'keepaddr@example.com',
			'donor_first_name' => 'Keep',
			'donor_last_name'  => 'Address',
		] );

		$updated = Donor::find_by_email( 'keepaddr@example.com' );

		$this->assertSame( '456 Oak Ave', $updated->address_1 );
		$this->assertSame( 'Portland', $updated->city );
		$this->assertSame( 'OR', $updated->state );
	}

	// =========================================================================
	// Transaction Record
	// =========================================================================

	/**
	 * Test pending transaction created with correct fields.
	 */
	public function test_pending_transaction_created_with_correct_fields(): void {
		$response = $this->make_request( [
			'donation_amount' => 5000,
			'tip_amount'      => 500,
			'fee_amount'      => 175,
		] );
		$data = $response->get_data();
		$txn  = Transaction::find( $data['transaction_id'] );

		$this->assertSame( 'pending', $txn->status );
		$this->assertSame( 'one_time', $txn->type );
		$this->assertSame( 4825, $txn->amount ); // 5000 - 175
		$this->assertSame( 500, $txn->tip_amount ); // Original tip, not post-absorption.
		$this->assertSame( 175, $txn->fee_amount );
		$this->assertSame( 5500, $txn->total_amount ); // 5000 + 500
		$this->assertSame( 'stripe', $txn->payment_gateway );
		$this->assertSame( 'pi_test123', $txn->gateway_transaction_id );
	}

	/**
	 * Test total amount equals donation plus tip.
	 */
	public function test_total_amount_equals_donation_plus_tip(): void {
		$combos = [
			[ 'donation_amount' => 5000, 'tip_amount' => 0, 'expected_total' => 5000 ],
			[ 'donation_amount' => 5000, 'tip_amount' => 250, 'expected_total' => 5250 ],
			[ 'donation_amount' => 10000, 'tip_amount' => 1500, 'expected_total' => 11500 ],
		];

		foreach ( $combos as $combo ) {
			$response = $this->make_request( [
				'donation_amount' => $combo['donation_amount'],
				'tip_amount'      => $combo['tip_amount'],
			] );
			$data = $response->get_data();
			$txn  = Transaction::find( $data['transaction_id'] );

			$this->assertSame(
				$combo['expected_total'],
				$txn->total_amount,
				"donation={$combo['donation_amount']} + tip={$combo['tip_amount']} should equal {$combo['expected_total']}"
			);
		}
	}

	/**
	 * Test fee recovery stored correctly.
	 */
	public function test_fee_recovery_stored_correctly(): void {
		$response = $this->make_request( [
			'donation_amount' => 5175,
			'fee_amount'      => 175,
		] );
		$data = $response->get_data();
		$txn  = Transaction::find( $data['transaction_id'] );

		$this->assertSame( 5000, $txn->amount ); // 5175 - 175
		$this->assertSame( 175, $txn->fee_amount );
	}

	/**
	 * Test tip amounts at various percentages on a $50 (5000 cents) donation.
	 *
	 * The transaction should store the ORIGINAL tip from the request, not the
	 * post-absorption value.
	 */
	public function test_tip_amounts_at_various_percentages(): void {
		$percentages = [
			0  => 0,
			5  => 250,
			10 => 500,
			15 => 750,
			20 => 1000,
		];

		foreach ( $percentages as $pct => $tip ) {
			$response = $this->make_request( [
				'donation_amount' => 5000,
				'tip_amount'      => $tip,
			] );
			$data = $response->get_data();
			$txn  = Transaction::find( $data['transaction_id'] );

			$this->assertSame(
				$tip,
				$txn->tip_amount,
				"Tip at {$pct}% should store original amount {$tip}"
			);
		}
	}

	/**
	 * Test test mode flag.
	 */
	public function test_test_mode_flag(): void {
		// Test mode on.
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
					],
				],
				'stripe_site_token'  => 'tok_test_abc123',
				'stripe_account_id'  => 'acct_test_connected',
				'stripe_fee_percent' => 2.9,
				'stripe_fee_fixed'   => 30,
				'test_mode'          => true,
			]
		);

		$response = $this->make_request( [ 'donor_email' => 'test1@example.com' ] );
		$txn      = Transaction::find( $response->get_data()['transaction_id'] );
		$this->assertTrue( $txn->is_test );

		// Test mode off.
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
					],
				],
				'stripe_site_token'  => 'tok_test_abc123',
				'stripe_account_id'  => 'acct_test_connected',
				'stripe_fee_percent' => 2.9,
				'stripe_fee_fixed'   => 30,
				'test_mode'          => false,
			]
		);

		$response2 = $this->make_request( [ 'donor_email' => 'test2@example.com' ] );
		$txn2      = Transaction::find( $response2->get_data()['transaction_id'] );
		$this->assertFalse( $txn2->is_test );
	}

	/**
	 * Test the charge currency comes from settings, never from the client.
	 */
	public function test_currency_comes_from_settings_not_request(): void {
		$settings             = get_option( SettingsService::OPTION_NAME );
		$settings['currency'] = 'EUR';
		update_option( SettingsService::OPTION_NAME, $settings );

		// A tampered request supplying a different currency is ignored.
		$response = $this->make_request( [ 'currency' => 'jpy' ] );
		$txn      = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertSame( 'eur', $this->last_api_body['currency'] );
		$this->assertSame( 'eur', $txn->currency );
	}

	/**
	 * Test recurring frequency stored.
	 */
	public function test_recurring_frequency_stored(): void {
		$response = $this->make_request( [ 'frequency' => 'monthly' ] );
		$txn      = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertSame( 'monthly', $txn->type );
	}

	/**
	 * Test anonymous flag stored.
	 */
	public function test_anonymous_flag_stored(): void {
		$response_anon = $this->make_request( [
			'is_anonymous' => true,
			'donor_email'  => 'anon@example.com',
		] );
		$txn_anon = Transaction::find( $response_anon->get_data()['transaction_id'] );
		$this->assertTrue( $txn_anon->is_anonymous );

		$response_named = $this->make_request( [
			'is_anonymous' => false,
			'donor_email'  => 'named@example.com',
		] );
		$txn_named = Transaction::find( $response_named->get_data()['transaction_id'] );
		$this->assertFalse( $txn_named->is_anonymous );
	}

	/**
	 * Test campaign resolution with a valid ID.
	 */
	public function test_campaign_resolution_valid_id(): void {
		$response = $this->make_request( [ 'campaign_id' => $this->campaign_id ] );
		$txn      = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertSame( $this->campaign_id, $txn->campaign_id );
	}

	// =========================================================================
	// Campaign Resolution
	// =========================================================================

	/**
	 * Test campaign is null when campaign_id is 0.
	 */
	public function test_campaign_null_when_zero(): void {
		$response = $this->make_request( [ 'campaign_id' => 0 ] );
		$txn      = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertNull( $txn->campaign_id );
	}

	/**
	 * Test campaign null when invalid (non-zero) ID.
	 */
	public function test_campaign_null_when_invalid_id(): void {
		$response = $this->make_request( [ 'campaign_id' => 999999 ] );
		$txn      = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertNull( $txn->campaign_id );
	}

	// =========================================================================
	// Transaction Meta
	// =========================================================================

	/**
	 * Test tribute fields stored in tributes table.
	 */
	public function test_tribute_fields_stored(): void {
		$response = $this->make_request( [
			'tribute_type' => 'in_honor',
			'honoree_name' => 'Grandma Rose',
			'notify_name'  => 'Uncle Bob',
			'notify_email' => 'bob@example.com',
		] );
		$txn     = Transaction::find( $response->get_data()['transaction_id'] );
		$tribute = $txn->tribute();

		$this->assertNotNull( $tribute );
		$this->assertSame( 'in_honor', $tribute->tribute_type );
		$this->assertSame( 'Grandma Rose', $tribute->honoree_name );
		$this->assertSame( 'Uncle Bob', $tribute->notify_name );
		$this->assertSame( 'bob@example.com', $tribute->notify_email );
	}

	/**
	 * Test custom fields stored as meta.
	 */
	public function test_custom_fields_stored(): void {
		$response = $this->make_request( [
			'custom_fields'        => [
				'company_name' => 'Acme Corp',
				'opt_in'       => true,
				'interests'    => [ 'education', 'healthcare' ],
			],
			'custom_fields_config' => [
				[ 'id' => 'company_name', 'type' => 'text', 'label' => 'Company Name' ],
				[ 'id' => 'opt_in', 'type' => 'checkbox', 'label' => 'Opt In' ],
				[ 'id' => 'interests', 'type' => 'multiselect', 'label' => 'Interests' ],
			],
		] );
		$txn = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertSame( 'Acme Corp', $txn->get_meta( 'custom_field_company_name' ) );
		$this->assertSame( '1', $txn->get_meta( 'custom_field_opt_in' ) );
		$this->assertSame(
			wp_json_encode( [ 'education', 'healthcare' ] ),
			$txn->get_meta( 'custom_field_interests' )
		);

		// Config stored as JSON.
		$config = json_decode( $txn->get_meta( 'custom_fields_config' ), true );
		$this->assertCount( 3, $config );
		$this->assertSame( 'company_name', $config[0]['id'] );
	}

	/**
	 * Test address stored as transaction meta (point-in-time snapshot).
	 */
	public function test_address_stored_as_meta(): void {
		$response = $this->make_request( [
			'address_1' => '789 Elm St',
			'city'      => 'Denver',
			'state'     => 'CO',
			'zip'       => '80202',
			'country'   => 'US',
		] );
		$txn = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertSame( '789 Elm St', $txn->get_meta( 'address_1' ) );
		$this->assertSame( 'Denver', $txn->get_meta( 'city' ) );
		$this->assertSame( 'CO', $txn->get_meta( 'state' ) );
		$this->assertSame( '80202', $txn->get_meta( 'zip' ) );
		$this->assertSame( 'US', $txn->get_meta( 'country' ) );
	}

	/**
	 * Test Stripe fee rates stored as meta.
	 */
	public function test_stripe_fee_rates_stored(): void {
		$response = $this->make_request();
		$txn      = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertSame( '2.9', $txn->get_meta( 'stripe_fee_percent' ) );
		$this->assertSame( '30', $txn->get_meta( 'stripe_fee_fixed' ) );
	}

	// =========================================================================
	// Settings Side Effect
	// =========================================================================

	// =========================================================================
	// Platform Fee Mode
	// =========================================================================

	/**
	 * Test fee_mode defaults to 'tip' and is sent to the API.
	 */
	public function test_fee_mode_defaults_to_tip(): void {
		$this->make_request();

		$this->assertNotNull( $this->last_api_body );
		$this->assertSame( 'tip', $this->last_api_body['fee_mode'] );
	}

	/**
	 * Test fee_mode 'flat' is forwarded to the API.
	 */
	public function test_fee_mode_flat_forwarded_to_api(): void {
		$this->make_request( [ 'fee_mode' => 'flat' ] );

		$this->assertNotNull( $this->last_api_body );
		$this->assertSame( 'flat', $this->last_api_body['fee_mode'] );
	}

	/**
	 * Test fee_mode is stored as transaction meta.
	 */
	public function test_fee_mode_stored_as_meta(): void {
		$response = $this->make_request( [ 'fee_mode' => 'flat' ] );
		$txn      = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertSame( 'flat', $txn->get_meta( 'fee_mode' ) );
	}

	/**
	 * Test fee_mode 'tip' is stored as transaction meta.
	 */
	public function test_fee_mode_tip_stored_as_meta(): void {
		$response = $this->make_request( [ 'fee_mode' => 'tip' ] );
		$txn      = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertSame( 'tip', $txn->get_meta( 'fee_mode' ) );
	}

	/**
	 * Test flat fee mode does not trigger tip fee absorption.
	 *
	 * When fee_mode=flat and tip_amount=0, the donation amount sent to the
	 * API should be unchanged (no fee absorption adjustment).
	 */
	public function test_flat_fee_mode_no_absorption(): void {
		$this->make_request( [
			'donation_amount' => 5000,
			'tip_amount'      => 0,
			'fee_mode'        => 'flat',
		] );

		$this->assertNotNull( $this->last_api_body );
		$this->assertSame( 5000, $this->last_api_body['donation_amount'] );
		$this->assertSame( 0, $this->last_api_body['tip_amount'] );
	}

	// =========================================================================
	// Hidden tip fallback
	// =========================================================================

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

		$this->assertNotNull( $this->last_api_body );
		$this->assertSame( 'flat', $this->last_api_body['fee_mode'] );
		$this->assertSame( 0, $this->last_api_body['tip_amount'] );
		$this->assertSame( 5000, $this->last_api_body['donation_amount'] );
		$this->assertTrue( $this->last_api_body['tip_hidden'] );
		$this->assertSame( 'https://example.org/donate/', $this->last_api_body['page_url'] );
	}

	/**
	 * Test a hidden tip zeroes the transaction tip and stores meta.
	 */
	public function test_tip_hidden_zeroes_tip_on_transaction_and_stores_meta(): void {
		$response = $this->make_request( [
			'tip_amount' => 750,
			'tip_hidden' => true,
			'page_url'   => 'https://example.org/donate/',
		] );
		$txn      = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertSame( 0, $txn->tip_amount );
		$this->assertSame( 5000, $txn->total_amount );
		$this->assertSame( 'flat', $txn->get_meta( 'fee_mode' ) );
		$this->assertSame( '1', $txn->get_meta( 'tip_hidden' ) );
	}

	/**
	 * Test a hidden tip is not logged to the activity feed.
	 */
	public function test_tip_hidden_is_not_logged(): void {
		$before = ActivityLog::count( [] );

		$this->make_request( [ 'tip_hidden' => true ] );

		$this->assertSame( $before, ActivityLog::count( [] ) );
	}

	/**
	 * Test tip_hidden defaults to false and changes nothing.
	 */
	public function test_tip_hidden_defaults_to_false(): void {
		$response = $this->make_request( [ 'tip_amount' => 750 ] );
		$txn      = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertSame( 'tip', $this->last_api_body['fee_mode'] );
		$this->assertFalse( $this->last_api_body['tip_hidden'] );
		$this->assertSame( '', $this->last_api_body['page_url'] );
		$this->assertSame( 750, $txn->tip_amount );
		$this->assertEmpty( $txn->get_meta( 'tip_hidden' ) );
	}

	/**
	 * Test the page URL falls back to the source post permalink.
	 */
	public function test_page_url_falls_back_to_source_post_permalink(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Donate' ] );

		$this->make_request( [ 'source_post_id' => $post_id ] );

		$this->assertSame( get_permalink( $post_id ), $this->last_api_body['page_url'] );
	}

	/**
	 * Test the page URL is always forwarded, stripped of query and fragment.
	 */
	public function test_page_url_forwarded_without_query_or_fragment(): void {
		$this->make_request( [ 'page_url' => 'https://example.org/donate/?utm_source=x&token=abc#step-2' ] );

		$this->assertSame( 'https://example.org/donate/', $this->last_api_body['page_url'] );
		$this->assertFalse( $this->last_api_body['tip_hidden'] );
	}

	/**
	 * Test a page URL without a host is dropped.
	 */
	public function test_page_url_without_host_is_dropped(): void {
		$this->make_request( [ 'page_url' => '/donate/' ] );

		$this->assertSame( '', $this->last_api_body['page_url'] );
	}

	// =========================================================================
	// Settings Side Effect
	// =========================================================================

	/**
	 * Test saves stripe account ID on first call and does not overwrite.
	 */
	public function test_transaction_records_charged_stripe_account_id(): void {
		$response = $this->make_request();
		$txn      = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertSame( 'acct_test_connected', $txn->get_meta( 'stripe_account_id' ) );
	}

	// =========================================================================
	// Multi-account Stripe selection
	// =========================================================================

	/**
	 * Helper: install a second connected account in addition to the default.
	 *
	 * @return void
	 */
	private function install_second_account(): void {
		$settings = new SettingsService();
		$settings->add_stripe_account( [
			'site_id'           => 'site_b',
			'site_token'        => 'tok_secondary_xyz',
			'account_id'        => 'acct_secondary',
			'display_name'      => 'Secondary Account',
			'connection_status' => 'connected',
			'charges_enabled'   => true,
			'webhook_secret'    => 'whsec_secondary',
			'connected_at'      => gmdate( 'c' ),
		] );
	}

	/**
	 * A form-selected stripe_account_id routes the API call through that
	 * account's site_token.
	 */
	public function test_honors_form_selected_account_id(): void {
		$this->install_second_account();
		$this->mock_connected_account_id = 'acct_secondary';

		$this->make_request( [ 'stripe_account_id' => 'acct_secondary' ] );

		$this->assertSame( 'Bearer tok_secondary_xyz', $this->last_api_auth );
	}

	/**
	 * Transactions persist the account_id that actually processed the charge,
	 * so refunds / verification later route to the right account.
	 */
	public function test_transaction_meta_records_form_selected_account(): void {
		$this->install_second_account();
		$this->mock_connected_account_id = 'acct_secondary';

		$response = $this->make_request( [ 'stripe_account_id' => 'acct_secondary' ] );
		$txn      = Transaction::find( $response->get_data()['transaction_id'] );

		$this->assertSame( 'acct_secondary', $txn->get_meta( 'stripe_account_id' ) );
	}

	/**
	 * Security-critical: a donor-supplied stripe_account_id that is NOT a
	 * connected account must fall back to the default account, NOT attempt
	 * to use the donor-supplied identifier.
	 */
	public function test_unknown_account_id_falls_back_to_default(): void {
		$this->install_second_account();

		$this->make_request( [ 'stripe_account_id' => 'acct_attacker_supplied_xxx' ] );

		// The default account's token was used, not the attacker-supplied ID.
		$this->assertSame( 'Bearer tok_test_abc123', $this->last_api_auth );
	}

	/**
	 * An unknown account_id fires the fallback action so admins can spot the
	 * misconfiguration via the activity log.
	 */
	public function test_unknown_account_id_fires_fallback_action(): void {
		$this->install_second_account();

		$fired_with = null;
		$callback   = static function ( $requested, $used ) use ( &$fired_with ) {
			$fired_with = [ $requested, $used ];
		};
		add_action( 'mission_stripe_account_fallback', $callback, 10, 2 );

		$this->make_request( [ 'stripe_account_id' => 'acct_does_not_exist' ] );

		remove_action( 'mission_stripe_account_fallback', $callback, 10 );

		$this->assertNotNull( $fired_with );
		$this->assertSame( 'acct_does_not_exist', $fired_with[0] );
		$this->assertSame( 'acct_test_connected', $fired_with[1] );
	}

	/**
	 * An empty stripe_account_id uses the default account silently — no
	 * fallback action (it's not a misconfiguration, it's the intended path).
	 */
	public function test_empty_account_id_does_not_fire_fallback_action(): void {
		$this->install_second_account();

		$fired    = false;
		$callback = static function () use ( &$fired ) {
			$fired = true;
		};
		add_action( 'mission_stripe_account_fallback', $callback, 10, 2 );

		$this->make_request( [ 'stripe_account_id' => '' ] );

		remove_action( 'mission_stripe_account_fallback', $callback, 10 );

		$this->assertFalse( $fired );
		$this->assertSame( 'Bearer tok_test_abc123', $this->last_api_auth );
	}

	/**
	 * Test starting a one-time donation emails nobody, and that the tribute's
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
