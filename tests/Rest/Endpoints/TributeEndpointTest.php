<?php
/**
 * Tests for the TributeEndpoint class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Rest\Endpoints;

use MissionDP\Database\DatabaseModule;
use MissionDP\Models\Transaction;
use MissionDP\Models\Tribute;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * TributeEndpoint test class.
 */
class TributeEndpointTest extends WP_UnitTestCase {

	/**
	 * REST server instance.
	 *
	 * @var \WP_REST_Server
	 */
	private \WP_REST_Server $server;

	/**
	 * Transaction the tributes belong to.
	 *
	 * @var Transaction
	 */
	private Transaction $transaction;

	/**
	 * Create tables once for all tests in this class.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		DatabaseModule::create_tables();
	}

	/**
	 * Set up each test.
	 */
	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		$this->server   = $wp_rest_server;
		do_action( 'rest_api_init' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->transaction = new Transaction( [ 'status' => 'completed', 'amount' => 5000 ] );
		$this->transaction->save_silent();
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		global $wp_rest_server, $wpdb;

		$wp_rest_server = null;

		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_tributes" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transactions" );

		parent::tear_down();
	}

	/**
	 * Dispatch a PUT to the transaction's tribute route.
	 *
	 * @param array<string, mixed> $body Request body.
	 * @return \WP_REST_Response
	 */
	private function put_tribute( array $body ): \WP_REST_Response {
		$request = new WP_REST_Request( 'PUT', "/mission-donation-platform/v1/transactions/{$this->transaction->id}/tribute" );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );

		return $this->server->dispatch( $request );
	}

	/**
	 * Save a fully filled-in mail dedication.
	 *
	 * @return Tribute
	 */
	private function create_mail_tribute(): Tribute {
		$tribute = new Tribute(
			[
				'transaction_id'   => $this->transaction->id,
				'tribute_type'     => 'in_memory',
				'honoree_name'     => 'Grandma Rose',
				'message'          => 'With love',
				'notify_name'      => 'The Rose Family',
				'notify_method'    => 'mail',
				'notify_address_1' => '1 Main St',
				'notify_city'      => 'Springfield',
				'notify_state'     => 'IL',
				'notify_zip'       => '62701',
				'notify_country'   => 'US',
			]
		);
		$tribute->save_silent();

		return $tribute;
	}

	/**
	 * Test "Mark as sent" (which sends only the timestamp) keeps the dedication.
	 */
	public function test_mark_as_sent_keeps_the_dedication(): void {
		$original = $this->create_mail_tribute();

		$response = $this->put_tribute( [ 'notification_sent_at' => '2026-12-26 10:00:00' ] );

		$this->assertSame( 200, $response->get_status() );

		$original->notification_sent_at = '2026-12-26 10:00:00';
		$this->assertEquals( $original, Tribute::find( $original->id ) );
	}

	/**
	 * Test the edit form can still clear a field by sending it empty.
	 */
	public function test_update_clears_fields_sent_empty(): void {
		$original = $this->create_mail_tribute();

		$this->put_tribute( [ 'message' => '', 'honoree_name' => 'Rose' ] );

		$fresh = Tribute::find( $original->id );
		$this->assertSame( '', $fresh->message );
		$this->assertSame( 'Rose', $fresh->honoree_name );
		$this->assertSame( '1 Main St', $fresh->notify_address_1 );
	}

	/**
	 * Test a new dedication is created with defaults for omitted fields.
	 */
	public function test_creates_a_tribute_with_defaults(): void {
		$response = $this->put_tribute( [ 'honoree_name' => 'Grandpa Joe' ] );

		$this->assertSame( 200, $response->get_status() );

		$tribute = Tribute::find_by_transaction_id( $this->transaction->id );
		$this->assertSame( 'Grandpa Joe', $tribute->honoree_name );
		$this->assertSame( 'in_honor', $tribute->tribute_type );
		$this->assertSame( '', $tribute->notify_method );
		$this->assertNull( $tribute->notification_sent_at );
	}
}
