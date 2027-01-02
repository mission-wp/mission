<?php
/**
 * Tests for the DashboardEndpoint class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Rest\Endpoints;

use MissionDP\Database\DatabaseModule;
use MissionDP\Models\ActivityLog;
use MissionDP\Models\Donor;
use MissionDP\Models\Transaction;
use MissionDP\Settings\SettingsService;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * DashboardEndpoint test class.
 */
class DashboardEndpointTest extends WP_UnitTestCase {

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

		update_option( SettingsService::OPTION_NAME, [
			'test_mode'         => false,
			'currency'          => 'USD',
			'stripe_site_token' => 'test_site_token_123',
		] );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		global $wp_rest_server, $wpdb;

		$wp_rest_server = null;
		wp_set_current_user( 0 );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_activity_log" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transaction_history" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_notes" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transactionmeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transactions" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_subscriptions" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donormeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donors" );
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
	 * @param string $route  Route path.
	 * @param array  $params Query parameters.
	 * @return \WP_REST_Response
	 */
	private function dispatch_get( string $route, array $params = [] ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $route );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return $this->server->dispatch( $request );
	}

	/**
	 * Create a completed transaction within the current period.
	 *
	 * @param int   $amount    Amount in cents.
	 * @param int   $donor_id  Donor ID.
	 * @param array $overrides Additional overrides.
	 * @return Transaction
	 */
	private function create_transaction( int $amount, int $donor_id, array $overrides = [] ): Transaction {
		$transaction = new Transaction( array_merge(
			[
				'status'         => 'completed',
				'donor_id'       => $donor_id,
				'source_post_id' => 1,
				'amount'         => $amount,
				'total_amount'   => $amount,
				'date_created'   => gmdate( 'Y-m-d H:i:s' ),
				'date_completed' => gmdate( 'Y-m-d H:i:s' ),
			],
			$overrides
		) );
		$transaction->save();

		return $transaction;
	}

	// =========================================================================
	// GET /dashboard
	// =========================================================================

	/**
	 * Test GET returns stats (total raised, donor count, transaction count).
	 */
	public function test_get_returns_stats(): void {
		$donor1 = new Donor( [ 'email' => 'a@example.com', 'first_name' => 'A' ] );
		$donor1->save();
		$donor2 = new Donor( [ 'email' => 'b@example.com', 'first_name' => 'B' ] );
		$donor2->save();

		$this->create_transaction( 5000, $donor1->id );
		$this->create_transaction( 3000, $donor2->id );

		$response = $this->dispatch_get( '/mission-donation-platform/v1/dashboard' );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'stats', $data );

		$stats = $data['stats'];
		$this->assertArrayHasKey( 'total_donations', $stats );
		$this->assertArrayHasKey( 'total_donors', $stats );
		$this->assertArrayHasKey( 'average_donation', $stats );
		$this->assertSame( 8000, $stats['total_donations'] );
		$this->assertSame( 2, $stats['total_donors'] );
		$this->assertSame( 4000, $stats['average_donation'] );
	}

	/**
	 * Test GET returns activity feed entries.
	 */
	public function test_get_returns_activity_feed(): void {
		$entry = new ActivityLog( [
			'event'       => 'donation_completed',
			'object_type' => 'transaction',
			'object_id'   => 1,
			'data'        => wp_json_encode( [ 'amount' => 5000 ] ),
			'is_test'     => false,
		] );
		$entry->save();

		$response = $this->dispatch_get( '/mission-donation-platform/v1/dashboard' );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'activity', $data );
		$this->assertCount( 1, $data['activity'] );

		$activity_item = $data['activity'][0];
		$this->assertSame( 'donation_completed', $activity_item['event'] );
		$this->assertSame( 'transaction', $activity_item['object_type'] );
		$this->assertIsArray( $activity_item['data'] );
		$this->assertSame( 5000, $activity_item['data']['amount'] );
	}

	/**
	 * Test the period parameter sets the current and the comparison date range.
	 *
	 * @dataProvider periods
	 *
	 * @param string   $period   Period parameter.
	 * @param int      $current  Expected total for the period.
	 * @param int|null $previous Expected total for the period before it, null when not checked.
	 */
	public function test_get_filters_stats_by_period( string $period, int $current, ?int $previous ): void {
		$donor = new Donor( [ 'email' => 'a@example.com', 'first_name' => 'A' ] );
		$donor->save();

		foreach ( [ 0 => 1000, 3 => 2000, 10 => 4000, 20 => 8000, 40 => 16000 ] as $days_ago => $amount ) {
			$this->create_transaction( $amount, $donor->id, [ 'date_completed' => gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS ) ] );
		}

		$response = $this->dispatch_get( '/mission-donation-platform/v1/dashboard', [ 'period' => $period ] );
		$stats    = $response->get_data()['stats'];

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $current, $stats['total_donations'] );
		if ( null !== $previous ) {
			$this->assertSame( $previous, $stats['total_donations_previous'] );
			$this->assertSame( 1, $stats['total_donors_previous'] );
			$this->assertSame( $previous, $stats['average_donation_previous'] );
		}
	}

	/**
	 * Periods with the totals expected from gifts 0, 3, 10, 20 and 40 days old.
	 *
	 * @return array<string, array{string, int, int|null}>
	 */
	public function periods(): array {
		return [
			'today' => [ 'today', 1000, null ],
			'week'  => [ 'week', 3000, 4000 ],
			'month' => [ 'month', 15000, 16000 ],
		];
	}

	/**
	 * A bulk send logs an email per donor, which must not empty the feed.
	 */
	public function test_activity_survives_a_bulk_email(): void {
		$log = static fn( string $event, string $type ) => ( new ActivityLog(
			[
				'event'       => $event,
				'object_type' => $type,
				'object_id'   => 1,
				'is_test'     => false,
			]
		) )->save();

		$log( 'donation_completed', 'transaction' );
		foreach ( range( 1, 31 ) as $i ) {
			$log( 'email_sent', 'settings' );
		}

		$request  = new WP_REST_Request( 'GET', '/mission-donation-platform/v1/dashboard' );
		$activity = $this->server->dispatch( $request )->get_data()['activity'];

		$this->assertSame( [ 'donation_completed' ], array_column( $activity, 'event' ) );
	}

	/**
	 * Test GET test mode filtering excludes live activity in test mode.
	 */
	public function test_get_test_mode_filtering(): void {
		// Create a live activity entry and a test activity entry.
		$live = new ActivityLog( [
			'event'       => 'donation_completed',
			'object_type' => 'transaction',
			'object_id'   => 1,
			'is_test'     => false,
		] );
		$live->save();

		$test = new ActivityLog( [
			'event'       => 'donation_completed',
			'object_type' => 'transaction',
			'object_id'   => 2,
			'is_test'     => true,
		] );
		$test->save();

		// In live mode, only live activity should appear.
		$response = $this->dispatch_get( '/mission-donation-platform/v1/dashboard' );
		$data     = $response->get_data();

		$this->assertCount( 1, $data['activity'] );
		$this->assertSame( 1, $data['activity'][0]['object_id'] );

		// Switch to test mode.
		update_option( SettingsService::OPTION_NAME, [
			'test_mode'         => true,
			'currency'          => 'USD',
			'stripe_site_token' => 'test_site_token_123',
		] );

		$response = $this->dispatch_get( '/mission-donation-platform/v1/dashboard' );
		$data     = $response->get_data();

		$this->assertCount( 1, $data['activity'] );
		$this->assertSame( 2, $data['activity'][0]['object_id'] );
	}

	// =========================================================================
	// Permissions
	// =========================================================================

	/**
	 * Test unauthenticated requests are rejected.
	 */
	public function test_permissions_unauthenticated_rejected(): void {
		wp_set_current_user( 0 );
		$response = $this->dispatch_get( '/mission-donation-platform/v1/dashboard' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->as_error()->get_error_code() );

		// Subscriber role.
		wp_set_current_user( $this->subscriber_id );
		$response = $this->dispatch_get( '/mission-donation-platform/v1/dashboard' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->as_error()->get_error_code() );
	}

	/**
	 * Each period follows the site's days and is compared with the whole period before it.
	 *
	 * @dataProvider period_edges
	 *
	 * @param string $period Period parameter.
	 * @param int    $days   Days in the period, counting today.
	 */
	public function test_periods_follow_site_days_and_compare_with_the_period_before( string $period, int $days ): void {
		// Far enough from UTC that the two calendars disagree for most of the day.
		update_option( 'timezone_string', 'Pacific/Kiritimati' );

		$donor = new Donor( [ 'email' => 'a@example.com', 'first_name' => 'A' ] );
		$donor->save();

		$start    = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->modify( '-' . ( $days - 1 ) . ' days' );
		$previous = $start->modify( "-{$days} days" );
		$gifts    = [
			[ 1000, $start ],
			[ 2000, $start->modify( '-1 second' ) ],
			[ 4000, $previous ],
			[ 8000, $previous->modify( '-1 second' ) ],
		];

		foreach ( $gifts as [ $amount, $when ] ) {
			$this->create_transaction( $amount, $donor->id, [ 'date_completed' => gmdate( 'Y-m-d H:i:s', $when->getTimestamp() ) ] );
		}

		$data = $this->dispatch_get( '/mission-donation-platform/v1/dashboard', [ 'period' => $period ] )->get_data();

		$this->assertSame( 1000, $data['stats']['total_donations'] );
		$this->assertSame( 6000, $data['stats']['total_donations_previous'] );
		$this->assertSame( 1000, $data['chart'][0]['amount'] );
		$this->assertSame( 'today' === $period ? '00:00' : $start->format( 'Y-m-d' ), $data['chart'][0]['date'] );
		$this->assertCount( 'today' === $period ? (int) wp_date( 'G' ) + 1 : $days, $data['chart'] );
	}

	/**
	 * Periods with their length in days.
	 *
	 * @return array<string, array{string, int}>
	 */
	public function period_edges(): array {
		return [
			'today' => [ 'today', 1 ],
			'week'  => [ 'week', 7 ],
			'month' => [ 'month', 30 ],
		];
	}
}
