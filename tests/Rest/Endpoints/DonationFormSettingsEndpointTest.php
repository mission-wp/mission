<?php
/**
 * Tests for the DonationFormSettingsEndpoint class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Rest\Endpoints;

use MissionDP\Database\DatabaseModule;
use MissionDP\Settings\SettingsService;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * DonationFormSettingsEndpoint test class.
 */
class DonationFormSettingsEndpointTest extends WP_UnitTestCase {

	/**
	 * REST server instance.
	 *
	 * @var \WP_REST_Server
	 */
	private \WP_REST_Server $server;

	/**
	 * Admin user ID.
	 *
	 * @var int
	 */
	private int $admin_id;

	/**
	 * Subscriber user ID.
	 *
	 * @var int
	 */
	private int $subscriber_id;

	/**
	 * Route for the endpoint.
	 *
	 * @var string
	 */
	private string $route = '/mission-donation-platform/v1/donation-form-settings';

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

		$this->admin_id      = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->subscriber_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $this->admin_id );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		global $wp_rest_server, $wpdb;

		$wp_rest_server = null;
		wp_set_current_user( 0 );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_campaignmeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_campaigns" );
		// phpcs:enable

		delete_option( SettingsService::OPTION_NAME );

		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Dispatch a GET request.
	 *
	 * @param array $params Query parameters.
	 * @return \WP_REST_Response
	 */
	private function dispatch_get( array $params = [] ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $this->route );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return $this->server->dispatch( $request );
	}

	// =========================================================================
	// GET /donation-form-settings
	// =========================================================================

	/**
	 * Test GET returns the defaults merged with the site's currency and color.
	 */
	public function test_get_returns_resolved_settings_with_all_keys(): void {
		update_option( SettingsService::OPTION_NAME, [
			'currency'      => 'EUR',
			'primary_color' => '#ff0000',
		] );

		$response = $this->dispatch_get();
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );

		$default_keys = [
			'amountsByFrequency',
			'defaultAmounts',
			'customAmount',
			'minimumAmount',
			'recurringEnabled',
			'recurringFrequencies',
			'recurringDefault',
			'oneTimeEnabled',
			'feeRecovery',
			'feeMode',
			'tipEnabled',
			'collectAddress',
			'anonymousEnabled',
			'tributeEnabled',
			'commentsEnabled',
			'phoneRequired',
			'confirmationType',
			'confirmationRedirectUrl',
			'amountDescriptions',
			'primaryColor',
			'continueButtonText',
			'donateButtonText',
			'chooseGiftHeading',
			'summaryHeading',
			'additionalInfoHeading',
			'customFields',
		];

		foreach ( $default_keys as $key ) {
			$this->assertArrayHasKey( $key, $data, "Missing DEFAULTS key: {$key}" );
		}

		// Runtime values.
		$this->assertSame( 0, $data['campaignId'] );
		$this->assertSame( 'EUR', $data['currency'] );
		$this->assertSame( get_bloginfo( 'name' ), $data['siteName'] );
		$this->assertSame( '#ff0000', $data['globalPrimaryColor'] );

		// Verify key default values.
		$this->assertSame( [ 1000, 2500, 5000, 10000 ], $data['amountsByFrequency']['one_time'] );
		$this->assertSame( [ 1000, 2500, 5000, 10000 ], $data['amountsByFrequency']['monthly'] );
		$this->assertSame( [ 'monthly', 'quarterly', 'annually' ], $data['recurringFrequencies'] );
		$this->assertTrue( $data['recurringEnabled'] );
		$this->assertTrue( $data['customAmount'] );
		$this->assertSame( 500, $data['minimumAmount'] );
		$this->assertSame( 'one_time', $data['recurringDefault'] );
		$this->assertTrue( $data['feeRecovery'] );
		$this->assertSame( 'optional', $data['feeMode'] );
		$this->assertTrue( $data['tipEnabled'] );
		$this->assertTrue( $data['collectAddress'] );
		$this->assertFalse( $data['anonymousEnabled'] );
		$this->assertFalse( $data['tributeEnabled'] );
		$this->assertSame( 'message', $data['confirmationType'] );
	}

	/**
	 * Test permissions require edit_posts capability.
	 */
	public function test_permissions_requires_edit_posts(): void {
		// Unauthenticated — should be rejected.
		wp_set_current_user( 0 );
		$response = $this->dispatch_get();

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->as_error()->get_error_code() );

		// Subscriber — should be rejected (no edit_posts capability).
		wp_set_current_user( $this->subscriber_id );
		$response = $this->dispatch_get();

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->as_error()->get_error_code() );

		// Admin — should succeed.
		wp_set_current_user( $this->admin_id );
		$response = $this->dispatch_get();

		$this->assertSame( 200, $response->get_status() );
	}
}
