<?php
/**
 * Tests for the CampaignsEndpoint class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Rest\Endpoints;

use MissionDP\Models\Campaign;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * CampaignsEndpoint test class.
 */
class CampaignsEndpointTest extends WP_UnitTestCase {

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
	 * Hooks added during tests that need cleanup.
	 *
	 * @var array<array{string, callable, int}>
	 */
	private array $hooks_to_remove = [];

	/**
	 * Set up each test.
	 */
	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;
		$this->server = $wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init' );

		$this->admin_id      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;

		foreach ( $this->hooks_to_remove as [ $hook, $callback, $priority ] ) {
			remove_action( $hook, $callback, $priority );
		}
		$this->hooks_to_remove = [];

		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Add an action hook and track it for cleanup.
	 *
	 * @param string   $hook     Hook name.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 */
	private function add_tracked_action( string $hook, callable $callback, int $priority = 10 ): void {
		add_action( $hook, $callback, $priority );
		$this->hooks_to_remove[] = [ $hook, $callback, $priority ];
	}

	/**
	 * Create a campaign via the model and return it.
	 *
	 * @param array $overrides Data overrides.
	 * @return Campaign
	 */
	private function create_campaign( array $overrides = [] ): Campaign {
		$campaign = new Campaign( array_merge(
			[
				'title'       => 'Test Campaign',
				'description' => '',
				'goal_amount' => 0,
			],
			$overrides
		) );
		$campaign->save();

		return $campaign;
	}

	/**
	 * Test every route rejects a subscriber with 403 and changes nothing.
	 */
	public function test_all_routes_require_manage_options(): void {
		$campaign = $this->create_campaign( [ 'goal_amount' => 5000 ] );

		wp_set_current_user( $this->subscriber_id );

		$base   = '/mission-donation-platform/v1/campaigns';
		$routes = [
			[ 'GET', $base, [] ],
			[ 'GET', "$base/summary", [] ],
			[ 'GET', "$base/{$campaign->id}", [] ],
			[ 'POST', $base, [ 'title' => 'Forbidden Campaign' ] ],
			[ 'PUT', "$base/{$campaign->id}", [ 'goal_amount' => 100000 ] ],
			[ 'DELETE', "$base/{$campaign->id}", [] ],
			[ 'POST', "$base/batch-delete", [ 'ids' => [ $campaign->id ] ] ],
		];

		foreach ( $routes as [ $method, $route, $body ] ) {
			$request = new WP_REST_Request( $method, $route );
			$request->set_body_params( $body );

			$response = $this->server->dispatch( $request );
			$this->assertSame( 403, $response->get_status(), "$method $route should be forbidden for a subscriber." );
		}

		$this->assertSame( 1, Campaign::count() );
		$this->assertSame( 5000, Campaign::find( $campaign->id )->goal_amount );
	}

	/**
	 * Test GET returns campaigns with expected fields.
	 */
	public function test_get_returns_campaigns_with_expected_fields(): void {
		wp_set_current_user( $this->admin_id );

		$this->create_campaign( [ 'title' => 'Test Campaign' ] );

		$request  = new WP_REST_Request( 'GET', '/mission-donation-platform/v1/campaigns' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $data );

		$campaign = $data[0];
		$this->assertArrayHasKey( 'id', $campaign );
		$this->assertArrayHasKey( 'title', $campaign );
		$this->assertArrayHasKey( 'status', $campaign );
		$this->assertArrayHasKey( 'goal_amount', $campaign );
		$this->assertArrayHasKey( 'total_raised', $campaign );
		$this->assertArrayHasKey( 'transaction_count', $campaign );
		$this->assertArrayHasKey( 'edit_url', $campaign );
		$this->assertArrayHasKey( 'date_start', $campaign );
		$this->assertArrayHasKey( 'date_end', $campaign );

		$this->assertSame( 'Test Campaign', $campaign['title'] );
		$this->assertSame( 'active', $campaign['status'] );
	}

	/**
	 * Test GET returns empty array when no campaigns exist.
	 */
	public function test_get_returns_empty_when_no_campaigns(): void {
		wp_set_current_user( $this->admin_id );

		$request  = new WP_REST_Request( 'GET', '/mission-donation-platform/v1/campaigns' );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data() );
	}

	/**
	 * Test pagination limits the page and reports the totals.
	 */
	public function test_pagination_reports_totals(): void {
		wp_set_current_user( $this->admin_id );

		for ( $i = 0; $i < 3; $i++ ) {
			$this->create_campaign( [ 'title' => "Campaign $i" ] );
		}

		$request = new WP_REST_Request( 'GET', '/mission-donation-platform/v1/campaigns' );
		$request->set_param( 'per_page', 2 );
		$response = $this->server->dispatch( $request );
		$headers  = $response->get_headers();

		$this->assertCount( 2, $response->get_data() );
		$this->assertSame( '3', $headers['X-WP-Total'] );
		$this->assertSame( '2', $headers['X-WP-TotalPages'] );
	}

	/**
	 * Test search filters by title.
	 */
	public function test_search_filters_by_title(): void {
		wp_set_current_user( $this->admin_id );

		$this->create_campaign( [ 'title' => 'Annual Fundraiser' ] );
		$this->create_campaign( [ 'title' => 'Emergency Relief' ] );

		$request = new WP_REST_Request( 'GET', '/mission-donation-platform/v1/campaigns' );
		$request->set_param( 'search', 'Annual' );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertCount( 1, $data );
		$this->assertSame( 'Annual Fundraiser', $data[0]['title'] );
	}

	/**
	 * Test status filter returns only active campaigns.
	 */
	public function test_status_filter_active(): void {
		wp_set_current_user( $this->admin_id );

		$active_campaign = $this->create_campaign( [ 'title' => 'Active Campaign' ] );
		$active_campaign->date_start = wp_date( 'Y-m-d', strtotime( '-7 days' ) );
		$active_campaign->date_end   = null;
		$active_campaign->save();

		$ended_campaign = $this->create_campaign( [ 'title' => 'Ended Campaign' ] );
		$ended_campaign->status     = 'ended';
		$ended_campaign->date_start = wp_date( 'Y-m-d', strtotime( '-30 days' ) );
		$ended_campaign->date_end   = wp_date( 'Y-m-d', strtotime( '-1 day' ) );
		$ended_campaign->save();

		$request = new WP_REST_Request( 'GET', '/mission-donation-platform/v1/campaigns' );
		$request->set_param( 'status', 'active' );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertCount( 1, $data );
		$this->assertSame( 'Active Campaign', $data[0]['title'] );
		$this->assertSame( 'active', $data[0]['status'] );
	}

	/**
	 * Test creating a campaign with a future start date schedules it.
	 */
	public function test_create_with_future_start_is_scheduled(): void {
		wp_set_current_user( $this->admin_id );

		$request = new WP_REST_Request( 'POST', '/mission-donation-platform/v1/campaigns' );
		$request->set_body_params( [
			'title'      => 'Future Campaign',
			'date_start' => wp_date( 'Y-m-d', strtotime( '+7 days' ) ),
		] );
		$data = $this->server->dispatch( $request )->get_data();

		$this->assertSame( 'scheduled', $data['status'] );
		$this->assertSame( 'scheduled', Campaign::find( $data['id'] )->status );
	}

	/**
	 * Test moving the end date into the past ends the campaign.
	 */
	public function test_update_with_past_end_date_ends_campaign(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign( [ 'title' => 'Past Campaign' ] );

		$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$request->set_body_params( [ 'date_end' => wp_date( 'Y-m-d', strtotime( '-2 days' ) ) ] );
		$data = $this->server->dispatch( $request )->get_data();

		$this->assertSame( 'ended', $data['status'] );
		$this->assertSame( 'ended', Campaign::find( $campaign->id )->status );
	}

	/**
	 * Test DELETE trashes the campaign.
	 */
	public function test_delete_trashes_campaign(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign( [ 'title' => 'To Be Deleted' ] );

		$request  = new WP_REST_Request( 'DELETE', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['deleted'] );
		$this->assertSame( $campaign->id, $data['id'] );
		$this->assertSame( 'trash', get_post_status( $campaign->post_id ) );
	}

	/**
	 * Test DELETE returns 404 for non-existent campaign.
	 */
	public function test_delete_returns_404_for_missing_campaign(): void {
		wp_set_current_user( $this->admin_id );

		$request  = new WP_REST_Request( 'DELETE', '/mission-donation-platform/v1/campaigns/999999' );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 404, $response->get_status() );
	}

	/**
	 * Test batch delete trashes multiple campaigns.
	 */
	public function test_batch_delete_trashes_multiple_campaigns(): void {
		wp_set_current_user( $this->admin_id );

		$campaigns = [];
		for ( $i = 0; $i < 3; $i++ ) {
			$campaigns[] = $this->create_campaign( [ 'title' => "Campaign $i" ] );
		}

		$campaign_ids = array_map( fn( $c ) => $c->id, $campaigns );

		$request = new WP_REST_Request( 'POST', '/mission-donation-platform/v1/campaigns/batch-delete' );
		$request->set_body_params( array( 'ids' => $campaign_ids ) );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 3, $data['deleted'] );
		$this->assertEmpty( $data['errors'] );

		foreach ( $campaigns as $campaign ) {
			$this->assertSame( 'trash', get_post_status( $campaign->post_id ) );
		}
	}

	/**
	 * Test POST creates a campaign with expected fields.
	 */
	public function test_create_campaign_with_expected_fields(): void {
		wp_set_current_user( $this->admin_id );

		$request = new WP_REST_Request( 'POST', '/mission-donation-platform/v1/campaigns' );
		$request->set_body_params( array(
			'title'       => 'New Campaign',
			'excerpt'     => 'A test campaign.',
			'goal_amount' => 500000,
		) );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'New Campaign', $data['title'] );
		$this->assertSame( 'A test campaign.', $data['excerpt'] );
		$this->assertSame( 'active', $data['status'] );
		$this->assertSame( 500000, $data['goal_amount'] );
		$this->assertStringStartsWith( wp_date( 'Y-m-d' ), $data['date_start'] );
		$this->assertNull( $data['date_end'] );
		$this->assertArrayHasKey( 'meta', $data );

		$stored = Campaign::find( $data['id'] );
		$this->assertSame( 'New Campaign', $stored->title );
		$this->assertSame( 500000, $stored->goal_amount );
	}

	/**
	 * Test POST requires title.
	 */
	public function test_create_campaign_requires_title(): void {
		wp_set_current_user( $this->admin_id );

		$request = new WP_REST_Request( 'POST', '/mission-donation-platform/v1/campaigns' );
		$request->set_body_params( array(
			'excerpt' => 'Missing title.',
		) );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_missing_callback_param', $response->get_data()['code'] );
	}

	/**
	 * Test GET single returns full campaign data.
	 */
	public function test_get_single_returns_full_campaign_data(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign( [ 'title' => 'Detail Campaign' ] );

		$request  = new WP_REST_Request( 'GET', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Detail Campaign', $data['title'] );
		$this->assertSame( 'active', $data['status'] );
		$this->assertArrayHasKey( 'excerpt', $data );
		$this->assertArrayHasKey( 'post_id', $data );
		$this->assertArrayHasKey( 'edit_url', $data );
		$this->assertArrayHasKey( 'url', $data );
		$this->assertArrayHasKey( 'goal_amount', $data );
		$this->assertArrayHasKey( 'total_raised', $data );
		$this->assertArrayHasKey( 'transaction_count', $data );
		$this->assertArrayHasKey( 'currency', $data );
		$this->assertArrayHasKey( 'date_start', $data );
		$this->assertArrayHasKey( 'date_end', $data );
		$this->assertArrayHasKey( 'show_in_listings', $data );
		$this->assertTrue( $data['show_in_listings'] );
		$this->assertArrayHasKey( 'meta', $data );
		$this->assertArrayHasKey( 'close_on_goal', $data['meta'] );
		$this->assertArrayHasKey( 'stop_donations_on_end', $data['meta'] );
		$this->assertNull( $data['meta']['close_on_goal'] );
		$this->assertNull( $data['meta']['stop_donations_on_end'] );
		$this->assertArrayHasKey( 'recurring_end_behavior', $data['meta'] );
		$this->assertArrayHasKey( 'recurring_redirect_campaign', $data['meta'] );
		$this->assertSame( $campaign->id, $data['id'] );
		$this->assertSame( $campaign->post_id, $data['post_id'] );
	}

	/**
	 * Test GET single returns 404 for missing campaign.
	 */
	public function test_get_single_returns_404_for_missing(): void {
		wp_set_current_user( $this->admin_id );

		$request  = new WP_REST_Request( 'GET', '/mission-donation-platform/v1/campaigns/999999' );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 404, $response->get_status() );
	}

	/**
	 * Test batch delete reports errors for non-existent campaigns.
	 */
	public function test_batch_delete_reports_errors_for_missing(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign();

		$request = new WP_REST_Request( 'POST', '/mission-donation-platform/v1/campaigns/batch-delete' );
		$request->set_body_params( array( 'ids' => array( $campaign->id, 999999 ) ) );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( $campaign->id, $data['deleted'] );
		$this->assertContains( 999999, $data['errors'] );
		$this->assertSame( 'trash', get_post_status( $campaign->post_id ) );
	}

	/**
	 * Test PUT updates campaign fields.
	 */
	public function test_update_campaign_fields(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign( [
			'title'       => 'Original Title',
			'goal_amount' => 100000,
		] );

		$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$request->set_body_params( [
			'goal_amount' => 250000,
			'excerpt'     => 'Updated description.',
			'date_end'    => '2099-12-31',
		] );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 250000, $data['goal_amount'] );
		$this->assertSame( 'Updated description.', $data['excerpt'] );
		$this->assertStringStartsWith( '2099-12-31', $data['date_end'] );

		$stored = Campaign::find( $campaign->id );
		$this->assertSame( 250000, $stored->goal_amount );
		$this->assertSame( 'Updated description.', $stored->description );
		$this->assertStringStartsWith( '2099-12-31', $stored->date_end );
	}

	/**
	 * Test PUT saves meta fields.
	 */
	public function test_update_campaign_meta(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign();

		$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$request->set_body_params( [
			'close_on_goal'               => true,
			'stop_donations_on_end'       => false,
			'show_ended_message'          => true,
			'remove_from_listings_on_end' => true,
			'recurring_end_behavior'      => 'cancel',
			'recurring_redirect_campaign' => '5',
		] );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['meta']['close_on_goal'] );
		$this->assertFalse( $data['meta']['stop_donations_on_end'] );
		$this->assertTrue( $data['meta']['show_ended_message'] );
		$this->assertTrue( $data['meta']['remove_from_listings_on_end'] );
		$this->assertSame( 'cancel', $data['meta']['recurring_end_behavior'] );
		$this->assertSame( '5', $data['meta']['recurring_redirect_campaign'] );

		// A fresh read must also return booleans, not the stored '1'/'0' strings.
		$get      = new WP_REST_Request( 'GET', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$get_data = $this->server->dispatch( $get )->get_data();

		$this->assertTrue( $get_data['meta']['close_on_goal'] );
		$this->assertFalse( $get_data['meta']['stop_donations_on_end'] );
	}

	/**
	 * Test turning the "campaign ended" message off doesn't bring back the donation form.
	 */
	public function test_turning_off_ended_message_respects_stopped_donations(): void {
		wp_set_current_user( $this->admin_id );

		foreach ( [ 'draft' => true, 'publish' => false ] as $expected => $stop_donations ) {
			$campaign = $this->create_campaign(
				[
					'status'   => Campaign::STATUS_ENDED,
					'date_end' => '2020-01-01',
				]
			);
			$campaign->update_meta( 'show_ended_message', true );

			$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
			$request->set_body_params(
				[
					'has_campaign_page'     => true,
					'stop_donations_on_end' => $stop_donations,
					'show_ended_message'    => false,
				]
			);

			$data = $this->server->dispatch( $request )->get_data();

			$this->assertSame( ! $stop_donations, $data['has_campaign_page'] );
			$this->assertSame( $expected, get_post_status( $campaign->post_id ) );
		}
	}

	/**
	 * Test PUT returns 400 for negative goal amount.
	 */
	public function test_update_rejects_negative_goal(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign( [ 'goal_amount' => 100000 ] );

		$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$request->set_body_params( [ 'goal_amount' => -50000 ] );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );

		// Verify original goal was not changed.
		$refreshed = Campaign::find( $campaign->id );
		$this->assertSame( 100000, $refreshed->goal_amount );
	}

	/**
	 * Test PUT returns 404 for non-existent campaign.
	 */
	public function test_update_returns_404_for_missing(): void {
		wp_set_current_user( $this->admin_id );

		$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/999999' );
		$request->set_body_params( [ 'goal_amount' => 100000 ] );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 404, $response->get_status() );
	}

	/**
	 * Test PUT fires campaign_updated action.
	 */
	public function test_update_fires_campaign_updated_action(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign();
		$updated  = [];

		$this->add_tracked_action( 'mission_campaign_updated', function ( $campaign_id ) use ( &$updated ) {
			$updated[] = $campaign_id;
		} );

		$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$request->set_body_params( [ 'fee_recovery' => false ] );

		$this->server->dispatch( $request );

		$this->assertSame( [ $campaign->id ], $updated );
	}

	/**
	 * Test PUT fires goal_updated action when goal changes.
	 */
	public function test_update_fires_goal_updated_when_goal_changes(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign( [ 'goal_amount' => 100000 ] );
		$updated  = [];

		$this->add_tracked_action( 'mission_campaign_goal_updated', function ( $campaign_id ) use ( &$updated ) {
			$updated[] = $campaign_id;
		} );

		$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$request->set_body_params( [ 'goal_amount' => 200000 ] );

		$this->server->dispatch( $request );

		$this->assertSame( [ $campaign->id ], $updated );
	}

	/**
	 * Test PUT does not fire goal_updated when goal is unchanged.
	 */
	public function test_update_does_not_fire_goal_updated_when_unchanged(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign( [ 'goal_amount' => 100000 ] );
		$fired    = false;

		$this->add_tracked_action( 'mission_campaign_goal_updated', function () use ( &$fired ) {
			$fired = true;
		} );

		$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$request->set_body_params( [ 'goal_amount' => 100000 ] );

		$this->server->dispatch( $request );

		$this->assertFalse( $fired );
	}

	/**
	 * Test PUT updates show_in_listings.
	 */
	public function test_update_show_in_listings(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign();

		$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$request->set_body_params( [ 'show_in_listings' => false ] );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $data['show_in_listings'] );

		// Verify it persisted by re-fetching.
		$get_request  = new WP_REST_Request( 'GET', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$get_response = $this->server->dispatch( $get_request );

		$this->assertFalse( $get_response->get_data()['show_in_listings'] );
	}

	/**
	 * Test POST defaults the campaign type to standard.
	 */
	public function test_create_defaults_to_standard_type(): void {
		wp_set_current_user( $this->admin_id );

		$request = new WP_REST_Request( 'POST', '/mission-donation-platform/v1/campaigns' );
		$request->set_body_params( [ 'title' => 'Standard Campaign' ] );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'standard', $data['type'] );
		$this->assertNull( $data['p2p_settings'] );
	}

	/**
	 * Test POST creates a P2P campaign and seeds default settings.
	 */
	public function test_create_p2p_campaign_seeds_settings(): void {
		wp_set_current_user( $this->admin_id );

		$request = new WP_REST_Request( 'POST', '/mission-donation-platform/v1/campaigns' );
		$request->set_body_params( [
			'title' => 'P2P Campaign',
			'type'  => 'p2p',
		] );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'p2p', $data['type'] );
		$this->assertIsArray( $data['p2p_settings'] );
		$this->assertTrue( $data['p2p_settings']['registration_open'] );
		$this->assertFalse( $data['p2p_settings']['approval_required'] );
		$this->assertSame( 50000, $data['p2p_settings']['default_fundraiser_goal'] );
		$this->assertSame( 200000, $data['p2p_settings']['default_team_goal'] );

		// p2p_settings falls back to defaults, so check the stored meta itself.
		$this->assertSame( '200000', Campaign::find( $data['id'] )->get_meta( 'default_team_goal' ) );
	}

	/**
	 * Test POST rejects a non-creatable campaign type (event is reserved).
	 */
	public function test_create_rejects_event_type(): void {
		wp_set_current_user( $this->admin_id );

		$request = new WP_REST_Request( 'POST', '/mission-donation-platform/v1/campaigns' );
		$request->set_body_params( [
			'title' => 'Event Campaign',
			'type'  => 'event',
		] );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'type', $response->get_data()['data']['params'] );
	}

	/**
	 * Test campaign type is immutable: a type sent on update is ignored.
	 */
	public function test_type_is_immutable_on_update(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign( [ 'title' => 'P2P', 'type' => 'p2p' ] );

		$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$request->set_body_params( [ 'type' => 'standard' ] );
		$this->server->dispatch( $request );

		$get_request  = new WP_REST_Request( 'GET', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$get_response = $this->server->dispatch( $get_request );

		$this->assertSame( 'p2p', $get_response->get_data()['type'] );
	}

	/**
	 * Test P2P settings round-trip through update and read back typed.
	 */
	public function test_p2p_settings_round_trip(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign( [ 'title' => 'P2P', 'type' => 'p2p' ] );
		$campaign->apply_p2p_default_settings();

		$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$request->set_body_params( [
			'registration_open'       => false,
			'approval_required'       => true,
			'teams_enabled'           => true,
			'default_fundraiser_goal' => 75000,
			'story_placeholder'       => 'Tell your story',
		] );

		$response = $this->server->dispatch( $request );
		$settings = $response->get_data()['p2p_settings'];

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $settings['registration_open'] );
		$this->assertTrue( $settings['approval_required'] );
		$this->assertTrue( $settings['teams_enabled'] );
		$this->assertSame( 75000, $settings['default_fundraiser_goal'] );
		$this->assertSame( 'Tell your story', $settings['story_placeholder'] );
	}

	/**
	 * Test P2P settings are not written for standard campaigns.
	 */
	public function test_p2p_settings_ignored_for_standard_campaign(): void {
		wp_set_current_user( $this->admin_id );

		$campaign = $this->create_campaign( [ 'title' => 'Standard' ] );

		$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
		$request->set_body_params( [ 'registration_open' => true ] );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( $response->get_data()['p2p_settings'] );
		$this->assertSame( '', $campaign->get_meta( 'registration_open' ) );
	}

	/**
	 * Test PUT can clear the end date, and leaves it alone when omitted.
	 */
	public function test_put_clears_end_date(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$campaign = new Campaign( [ 'title' => 'Dated', 'date_end' => '2099-12-31' ] );
		$campaign->save();

		foreach ( [ [ [ 'title' => 'Renamed' ], false ], [ [ 'date_end' => null ], true ] ] as [ $body, $cleared ] ) {
			$request = new WP_REST_Request( 'PUT', '/mission-donation-platform/v1/campaigns/' . $campaign->id );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $body ) );

			$this->assertSame( 200, rest_do_request( $request )->get_status() );
			$this->assertSame( $cleared, null === Campaign::find( $campaign->id )->date_end );
		}
	}
}
