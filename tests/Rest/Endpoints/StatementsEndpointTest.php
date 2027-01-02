<?php
/**
 * Tests for the year-end statement REST endpoints.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Rest\Endpoints;

use MissionDP\Database\DatabaseModule;
use MissionDP\Models\Donor;
use MissionDP\Models\Transaction;
use MissionDP\Settings\SettingsService;
use MissionDP\Statements\StatementRunState;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Covers StatementsEndpoint and DonorStatementsEndpoint.
 */
class StatementsEndpointTest extends WP_UnitTestCase {

	/**
	 * REST server instance.
	 *
	 * @var \WP_REST_Server
	 */
	private \WP_REST_Server $server;

	/**
	 * Create tables once before any tests run.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		DatabaseModule::create_tables();
	}

	/**
	 * Set up a live site with email intercepted.
	 */
	public function set_up(): void {
		parent::set_up();

		update_option( SettingsService::OPTION_NAME, [ 'test_mode' => false ] );

		global $wp_rest_server;
		$this->server = $wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		global $wpdb, $wp_rest_server;

		$wp_rest_server = null;
		remove_filter( 'pre_wp_mail', '__return_true' );
		delete_option( StatementRunState::OPTION );
		delete_option( SettingsService::OPTION_NAME );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( [ 'statements', 'transactions', 'transaction_history', 'donormeta', 'donors', 'activity_log' ] as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_{$table}" );
		}
		// phpcs:enable

		parent::tear_down();
	}

	/**
	 * Create a donor who gave once in each year.
	 *
	 * @param int ...$years Calendar years.
	 * @return Donor
	 */
	private function create_giver( int ...$years ): Donor {
		$donor = new Donor( [ 'email' => 'donor' . wp_rand() . '@example.com' ] );
		$donor->save();

		foreach ( $years as $year ) {
			( new Transaction(
				[
					'status'         => 'completed',
					'donor_id'       => $donor->id,
					'amount'         => 5000,
					'total_amount'   => 5000,
					'currency'       => 'usd',
					'is_test'        => false,
					'date_completed' => "{$year}-06-01 12:00:00",
				]
			) )->save();
		}

		return $donor;
	}

	/**
	 * Call an endpoint.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path after the namespace.
	 * @param array<string, mixed> $params Parameters.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $path, array $params = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/mission-donation-platform/v1' . $path );
		array_map( [ $request, 'set_param' ], array_keys( $params ), $params );

		return $this->server->dispatch( $request );
	}

	/**
	 * Every route holds or sends donor data, so each one is for admins only.
	 */
	public function test_routes_require_an_admin(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$token = str_repeat( 'a', 32 );

		$routes = [
			[ 'GET', '/statements' ],
			[ 'POST', '/statements/send', [ 'year' => 2024 ] ],
			[ 'POST', '/statements/resume' ],
			[ 'POST', '/statements/cancel' ],
			[ 'POST', '/statements/zip', [ 'year' => 2024 ] ],
			[ 'GET', '/statements/zip', [ 'token' => $token ] ],
			[ 'GET', '/donors/1/statements' ],
			[ 'GET', '/donors/1/statements/2024/pdf' ],
			[ 'POST', '/donors/1/statements/2024/send' ],
		];

		foreach ( $routes as $route ) {
			$this->assertSame( 403, $this->call( ...$route )->get_status(), "{$route[0]} {$route[1]}" );
		}
	}

	/**
	 * The screen opens on the last finished year, and still shows other years during a send.
	 */
	public function test_overview_picks_a_year(): void {
		$current = (int) current_time( 'Y' );
		$this->create_giver( $current - 2, $current - 1, $current );

		$overview = $this->call( 'GET', '/statements' )->get_data();
		$this->assertSame( $current - 1, $overview['year'] );
		$this->assertSame( [ $current, $current - 1, $current - 2 ], $overview['years'] );
		$this->assertSame( '', $overview['blocked_reason'] );
		$this->assertSame( 1, $overview['minutes'] );

		$this->assertNotSame( '', $this->call( 'GET', '/statements', [ 'year' => $current ] )->get_data()['blocked_reason'] );

		$sending = $this->call( 'POST', '/statements/send', [ 'year' => $current - 1 ] )->get_data();
		$this->assertSame( $current - 1, $sending['run']['year'] );

		$other = $this->call( 'GET', '/statements', [ 'year' => $current - 2 ] )->get_data();
		$this->assertSame( $current - 2, $other['year'] );
		$this->assertSame( $current - 1, $other['run']['year'] );
	}

	/**
	 * The donor page lists each year and records when its statement was emailed.
	 */
	public function test_donor_statements(): void {
		$donor = $this->create_giver( 2023, 2024 );
		$path  = "/donors/{$donor->id}/statements";

		$rows = $this->call( 'GET', $path )->get_data();
		$this->assertSame( [ 2024, 2023 ], array_column( $rows, 'year' ) );
		$this->assertSame( [ 'USD' => 5000 ], $rows[0]['totals'] );
		$this->assertNull( $rows[0]['date_sent'] );

		$rows = $this->call( 'POST', "{$path}/2024/send" )->get_data();
		$this->assertNotNull( $rows[0]['date_sent'] );
		$this->assertNull( $rows[1]['date_sent'] );

		$this->assertSame( 500, $this->call( 'POST', "{$path}/2020/send" )->get_status() );
	}
}
