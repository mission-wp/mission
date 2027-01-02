<?php
/**
 * Tests for the Subscription model.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Models;

use MissionDP\Database\DatabaseModule;
use MissionDP\Models\Fundraiser;
use MissionDP\Models\Subscription;
use MissionDP\Models\Team;
use MissionDP\Settings\SettingsService;
use WP_Error;
use WP_UnitTestCase;

/**
 * Subscription model test class.
 */
class SubscriptionTest extends WP_UnitTestCase {

	/**
	 * Create tables once before any tests run.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		DatabaseModule::create_tables();
	}

	/**
	 * Clean up tables after each test.
	 */
	public function tear_down(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_subscriptions" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_fundraisers" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_teams" );
		// phpcs:enable

		parent::tear_down();
	}

	/**
	 * Test default values on empty construction.
	 */
	public function test_defaults_on_empty_construction(): void {
		$sub = new Subscription();

		$this->assertNull( $sub->id );
		$this->assertSame( 'pending', $sub->status );
		$this->assertSame( 0, $sub->donor_id );
		$this->assertSame( 'monthly', $sub->frequency );
		$this->assertSame( 'usd', $sub->currency );
		$this->assertSame( 0, $sub->renewal_count );
		$this->assertSame( 0, $sub->total_renewed );
		$this->assertFalse( $sub->is_test );
	}

	/**
	 * Test full construction from array.
	 */
	public function test_full_construction_from_array(): void {
		$sub = new Subscription(
			array(
				'id'                      => 5,
				'status'                  => 'active',
				'donor_id'                => 2,
				'source_post_id'                 => 1,
				'amount'                  => 2500,
				'total_amount'            => 2500,
				'frequency'               => 'annually',
				'payment_gateway'         => 'stripe',
				'gateway_subscription_id' => 'sub_abc',
				'gateway_customer_id'     => 'cus_xyz',
				'is_test'                 => true,
			)
		);

		$this->assertSame( 5, $sub->id );
		$this->assertSame( 'active', $sub->status );
		$this->assertSame( 'annually', $sub->frequency );
		$this->assertSame( 'sub_abc', $sub->gateway_subscription_id );
		$this->assertSame( 'cus_xyz', $sub->gateway_customer_id );
		$this->assertTrue( $sub->is_test );
	}

	/**
	 * Test nullable fields are null when omitted.
	 */
	public function test_nullable_fields_are_null_when_omitted(): void {
		$sub = new Subscription();

		$this->assertNull( $sub->id );
		$this->assertNull( $sub->campaign_id );
		$this->assertNull( $sub->initial_transaction_id );
		$this->assertNull( $sub->gateway_subscription_id );
		$this->assertNull( $sub->gateway_customer_id );
		$this->assertNull( $sub->date_next_renewal );
		$this->assertNull( $sub->date_cancelled );
	}

	/**
	 * Test pause() sets status to paused when active.
	 */
	public function test_pause_sets_status_to_paused(): void {
		$sub = new Subscription( [
			'status'                  => 'active',
			'gateway_subscription_id' => null,
		] );

		$result = $sub->pause();

		$this->assertTrue( $result );
		$this->assertSame( 'paused', Subscription::find( $sub->id )->status );
	}

	/**
	 * Test pause() is idempotent when already paused.
	 */
	public function test_pause_returns_true_when_already_paused(): void {
		$sub = new Subscription( [ 'status' => 'paused' ] );

		$result = $sub->pause();

		$this->assertTrue( $result );
		$this->assertSame( 'paused', $sub->status );
	}

	/**
	 * Test pause() returns a 400 WP_Error for subscriptions that are not active.
	 *
	 * @dataProvider provide_unchangeable_statuses
	 *
	 * @param string $status Subscription status.
	 */
	public function test_pause_fails_unless_active( string $status ): void {
		$sub = new Subscription( [ 'status' => $status ] );

		$result = $sub->pause();

		$this->assertWPError( $result );
		$this->assertSame( 'subscription_not_pausable', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( $status, $sub->status );
	}

	/**
	 * Statuses in which a subscription cannot be changed.
	 *
	 * @return array<string, array{string}>
	 */
	public function provide_unchangeable_statuses(): array {
		return [
			'cancelled' => [ 'cancelled' ],
			'pending'   => [ 'pending' ],
		];
	}

	/**
	 * Test resume() sets status to active when paused.
	 */
	public function test_resume_sets_status_to_active(): void {
		$sub = new Subscription( [
			'status'                  => 'paused',
			'frequency'               => 'monthly',
			'gateway_subscription_id' => null,
		] );

		$result = $sub->resume();

		$this->assertTrue( $result );
		$this->assertSame( 'active', Subscription::find( $sub->id )->status );
		$this->assertNotNull( $sub->date_next_renewal );
	}

	/**
	 * Test resume() is idempotent when already active.
	 */
	public function test_resume_returns_true_when_already_active(): void {
		$sub = new Subscription( [ 'status' => 'active' ] );

		$result = $sub->resume();

		$this->assertTrue( $result );
		$this->assertSame( 'active', $sub->status );
	}

	/**
	 * Test resume() returns a 400 WP_Error for non-paused subscriptions.
	 */
	public function test_resume_fails_when_cancelled(): void {
		$sub = new Subscription( [ 'status' => 'cancelled' ] );

		$result = $sub->resume();

		$this->assertWPError( $result );
		$this->assertSame( 'subscription_not_resumable', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( 'cancelled', $sub->status );
	}

	/**
	 * Test cancel() works from any state that is not already cancelled.
	 *
	 * @dataProvider provide_cancellable_statuses
	 *
	 * @param string $status Starting status.
	 */
	public function test_cancel_sets_status_to_cancelled( string $status ): void {
		$sub = new Subscription( [
			'status'                  => $status,
			'gateway_subscription_id' => null,
		] );

		$this->assertTrue( $sub->cancel() );

		$saved = Subscription::find( $sub->id );
		$this->assertSame( 'cancelled', $saved->status );
		$this->assertNotNull( $saved->date_cancelled );
	}

	/**
	 * Statuses a subscription can be cancelled from.
	 *
	 * @return array<string, array{string}>
	 */
	public function provide_cancellable_statuses(): array {
		return [
			'active'  => [ 'active' ],
			'paused'  => [ 'paused' ],
			'pending' => [ 'pending' ],
		];
	}

	/**
	 * Test cancel() is idempotent when already cancelled.
	 */
	public function test_cancel_returns_true_when_already_cancelled(): void {
		$sub = new Subscription( [
			'status'         => 'cancelled',
			'date_cancelled' => '2026-01-01 00:00:00',
		] );

		$result = $sub->cancel();

		$this->assertTrue( $result );
		$this->assertSame( '2026-01-01 00:00:00', $sub->date_cancelled );
	}

	/**
	 * Test update_amount() sets new amounts when active.
	 */
	public function test_update_amount_sets_amounts_when_active(): void {
		$sub = new Subscription( [
			'status'                  => 'active',
			'amount'                  => 2500,
			'tip_amount'              => 375,
			'total_amount'            => 2875,
			'gateway_subscription_id' => null,
		] );

		$result = $sub->update_amount( 5000, 750 );

		$this->assertTrue( $result );

		$saved = Subscription::find( $sub->id );
		$this->assertSame( 5000, $saved->amount );
		$this->assertSame( 750, $saved->tip_amount );
		$this->assertSame( 5750, $saved->total_amount );
	}

	/**
	 * Test update_amount() works when paused.
	 */
	public function test_update_amount_works_when_paused(): void {
		$sub = new Subscription( [
			'status'                  => 'paused',
			'amount'                  => 2500,
			'tip_amount'              => 0,
			'total_amount'            => 2500,
			'gateway_subscription_id' => null,
		] );

		$result = $sub->update_amount( 10000, 0 );

		$this->assertTrue( $result );
		$this->assertSame( 10000, $sub->amount );
		$this->assertSame( 0, $sub->tip_amount );
		$this->assertSame( 10000, $sub->total_amount );
	}

	/**
	 * Test update_amount() returns a 400 WP_Error when cancelled or pending.
	 *
	 * @dataProvider provide_unchangeable_statuses
	 *
	 * @param string $status Subscription status.
	 */
	public function test_update_amount_fails_unless_active_or_paused( string $status ): void {
		$sub = new Subscription( [
			'status'     => $status,
			'amount'     => 2500,
			'tip_amount' => 0,
		] );

		$result = $sub->update_amount( 5000, 0 );

		$this->assertWPError( $result );
		$this->assertSame( 'subscription_not_updatable', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( 2500, $sub->amount );
	}

	/**
	 * Test create_setup_intent() returns a 400 WP_Error without gateway_customer_id.
	 */
	public function test_create_setup_intent_fails_without_customer_id(): void {
		$sub = new Subscription( [
			'status'              => 'active',
			'gateway_customer_id' => null,
		] );

		$result = $sub->create_setup_intent();

		$this->assertWPError( $result );
		$this->assertSame( 'subscription_missing_gateway_data', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	/**
	 * Test create_setup_intent() returns a 400 WP_Error when cancelled.
	 */
	public function test_create_setup_intent_fails_when_cancelled(): void {
		$sub = new Subscription( [
			'status'              => 'cancelled',
			'gateway_customer_id' => 'cus_xyz',
		] );

		$result = $sub->create_setup_intent();

		$this->assertWPError( $result );
		$this->assertSame( 'subscription_not_updatable', $result->get_error_code() );
	}

	/**
	 * Test update_payment_method() returns a 400 WP_Error when cancelled or pending.
	 *
	 * @dataProvider provide_unchangeable_statuses
	 *
	 * @param string $status Subscription status.
	 */
	public function test_update_payment_method_fails_when_cancelled_or_pending( string $status ): void {
		$sub = new Subscription( [
			'status'                  => $status,
			'gateway_subscription_id' => 'sub_abc',
		] );

		$result = $sub->update_payment_method( 'pm_test' );

		$this->assertWPError( $result );
		$this->assertSame( 'subscription_not_updatable', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	/**
	 * Test update_payment_method() returns a 400 WP_Error without gateway_subscription_id.
	 */
	public function test_update_payment_method_fails_without_gateway_id(): void {
		$sub = new Subscription( [
			'status'                  => 'active',
			'gateway_subscription_id' => null,
		] );

		$result = $sub->update_payment_method( 'pm_test' );

		$this->assertWPError( $result );
		$this->assertSame( 'subscription_missing_gateway_data', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	/**
	 * Test cancel() returns mission_api_unreachable when the API request errors.
	 */
	public function test_cancel_returns_api_unreachable_on_network_failure(): void {
		$sub = $this->create_gateway_subscription( 'active' );
		$this->mock_api_network_failure();

		$result = $sub->cancel();

		$this->assertWPError( $result );
		$this->assertSame( 'mission_api_unreachable', $result->get_error_code() );
		$this->assertSame( 502, $result->get_error_data()['status'] );
		$this->assertSame( 'active', $sub->status );
		$this->assertSame( 'active', Subscription::find( $sub->id )->status );
	}

	/**
	 * Test cancel() returns mission_api_error with the upstream status on non-200.
	 */
	public function test_cancel_returns_api_error_on_upstream_500(): void {
		$sub = $this->create_gateway_subscription( 'active' );
		$this->mock_api_response( 500 );

		$result = $sub->cancel();

		$this->assertWPError( $result );
		$this->assertSame( 'mission_api_error', $result->get_error_code() );
		$this->assertSame( 502, $result->get_error_data()['status'] );
		$this->assertSame( 500, $result->get_error_data()['upstream_status'] );
		$this->assertSame( 'active', $sub->status );
	}

	/**
	 * Test pause() leaves the subscription active when the API is unreachable.
	 */
	public function test_pause_returns_api_unreachable_on_network_failure(): void {
		$sub = $this->create_gateway_subscription( 'active' );
		$this->mock_api_network_failure();

		$result = $sub->pause();

		$this->assertWPError( $result );
		$this->assertSame( 'mission_api_unreachable', $result->get_error_code() );
		$this->assertSame( 'active', $sub->status );
	}

	/**
	 * Test resume() leaves the subscription paused when the API is unreachable.
	 */
	public function test_resume_returns_api_unreachable_on_network_failure(): void {
		$sub = $this->create_gateway_subscription( 'paused' );
		$this->mock_api_network_failure();

		$result = $sub->resume();

		$this->assertWPError( $result );
		$this->assertSame( 'mission_api_unreachable', $result->get_error_code() );
		$this->assertSame( 'paused', $sub->status );
	}

	/**
	 * Test update_amount() leaves amounts unchanged and fires no hook on API failure.
	 */
	public function test_update_amount_returns_api_error_and_keeps_amounts(): void {
		$fired = false;
		add_action( 'mission_subscription_amount_changed', function () use ( &$fired ) {
			$fired = true;
		} );

		$sub = $this->create_gateway_subscription( 'active', [
			'amount'       => 2500,
			'tip_amount'   => 0,
			'total_amount' => 2500,
		] );
		$this->mock_api_response( 503 );

		$result = $sub->update_amount( 5000, 0 );

		$this->assertWPError( $result );
		$this->assertSame( 'mission_api_error', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['upstream_status'] );
		$this->assertSame( 2500, $sub->amount );
		$this->assertFalse( $fired, 'Hook should not fire when the API call fails.' );
	}

	/**
	 * Test a subscription another plugin created refuses every change and never
	 * calls Stripe, while an administrator can still correct our records.
	 */
	public function test_subscription_managed_elsewhere_only_changes_on_record(): void {
		$sub = $this->create_gateway_subscription( 'active', [
			'payment_gateway'     => 'stripe',
			'gateway_customer_id' => 'cus_1',
		] );
		$sub->update_meta( '_givewp_subscription_id', '7' );
		$this->fail_on_api_call();

		$refused = [
			$sub->cancel(),
			$sub->pause(),
			$sub->update_amount( 5000, 0 ),
			$sub->create_setup_intent(),
			$sub->update_payment_method( 'pm_1' ),
		];
		foreach ( $refused as $result ) {
			$this->assertWPError( $result );
			$this->assertSame( 'subscription_managed_elsewhere', $result->get_error_code() );
		}
		$this->assertSame( 'active', $sub->fresh()->status );

		$this->assertTrue( $sub->change_status( 'cancelled' ) );
		$this->assertSame( 'cancelled', $sub->fresh()->status );
		$this->assertNotNull( $sub->fresh()->date_cancelled );

		$this->assertTrue( $sub->change_status( 'active' ) );
		$this->assertNull( $sub->fresh()->date_cancelled );
	}

	/**
	 * Test a subscription staff entered by hand can be changed without calling Stripe.
	 */
	public function test_hand_entered_subscription_never_calls_the_api(): void {
		$sub = $this->create_gateway_subscription( 'active', [ 'payment_gateway' => 'manual' ] );
		$sub->update_meta( '_givewp_subscription_id', '7' );
		$this->fail_on_api_call();

		$this->assertFalse( $sub->is_managed_elsewhere() );
		$this->assertTrue( $sub->pause() );
		$this->assertTrue( $sub->resume() );
		$this->assertTrue( $sub->cancel() );
	}

	/**
	 * Test the last agreed payment is announced once, whatever is charged after it.
	 */
	public function test_payment_limit_is_announced_once(): void {
		$sub = $this->create_gateway_subscription( 'active', [
			'date_created'      => '2026-08-30 09:00:00',
			'date_next_renewal' => '2026-10-30 09:00:00',
		] );
		$this->assertNull( $sub->payments_left() );

		$sub->update_meta( '_givewp_bill_times', '3' );
		$this->assertSame( 3, $sub->payments_left() );
		$this->assertSame( '2026-12-30 09:00:00', $sub->last_payment_date() );

		$sub->record_renewal();
		$this->assertSame( 0, did_action( 'mission_subscription_payment_limit_reached' ) );

		// A refund doesn't give the donor another payment to make.
		$refunded         = $sub->record_renewal();
		$refunded->status = 'refunded';
		$refunded->save_silent();
		$this->assertSame( 1, $sub->payments_left() );

		$sub->record_renewal();
		$this->assertSame( 1, did_action( 'mission_subscription_payment_limit_reached' ) );
		$this->assertNull( $sub->last_payment_date() );

		$sub->record_renewal();
		$this->assertSame( -1, $sub->payments_left() );
		$this->assertSame( 1, did_action( 'mission_subscription_payment_limit_reached' ) );
	}

	/**
	 * Fail the test when anything calls the Mission API.
	 */
	private function fail_on_api_call(): void {
		add_filter( 'pre_http_request', function ( $response, $args, $url ) {
			$this->fail( "Unexpected request to {$url}" );
		}, 10, 3 );
	}

	/**
	 * Test update_payment_method() returns mission_api_invalid_response when card data is missing.
	 */
	public function test_update_payment_method_rejects_response_without_card(): void {
		$sub = $this->create_gateway_subscription( 'active' );
		$this->mock_api_response( 200, [ 'success' => true ] );

		$result = $sub->update_payment_method( 'pm_test' );

		$this->assertWPError( $result );
		$this->assertSame( 'mission_api_invalid_response', $result->get_error_code() );
		$this->assertSame( 502, $result->get_error_data()['status'] );
	}

	/**
	 * Create a saved subscription with a gateway ID and a configured site token,
	 * so lifecycle methods reach the Mission API call.
	 *
	 * @param string               $status Subscription status.
	 * @param array<string, mixed> $extra  Additional subscription fields.
	 * @return Subscription
	 */
	private function create_gateway_subscription( string $status, array $extra = [] ): Subscription {
		update_option( SettingsService::OPTION_NAME, [ 'stripe_site_token' => 'test_site_token_123' ] );

		$sub = new Subscription( array_merge( [
			'status'                  => $status,
			'gateway_subscription_id' => 'sub_abc',
			'gateway_customer_id'     => 'cus_xyz',
		], $extra ) );
		$sub->save();

		return $sub;
	}

	/**
	 * Mock all Mission API requests to fail at the transport level.
	 */
	private function mock_api_network_failure(): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) {
				if ( str_contains( $url, 'api.missionwp.com' ) ) {
					return new WP_Error( 'http_request_failed', 'Connection timed out' );
				}
				return $preempt;
			},
			10,
			3
		);
	}

	/**
	 * Mock all Mission API requests to return the given HTTP response.
	 *
	 * @param int                  $code HTTP status code.
	 * @param array<string, mixed> $body Response body to JSON-encode.
	 */
	private function mock_api_response( int $code, array $body = [] ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $code, $body ) {
				if ( str_contains( $url, 'api.missionwp.com' ) ) {
					return [
						'response' => [ 'code' => $code ],
						'body'     => wp_json_encode( $body ),
					];
				}
				return $preempt;
			},
			10,
			3
		);
	}

	/**
	 * Test update_amount() fires mission_subscription_amount_changed when amount changes.
	 */
	public function test_update_amount_fires_amount_changed_action(): void {
		$fired_args = null;

		add_action( 'mission_subscription_amount_changed', function () use ( &$fired_args ) {
			$fired_args = func_get_args();
		}, 10, 3 );

		$sub = new Subscription( [
			'status'                  => 'active',
			'amount'                  => 2500,
			'tip_amount'              => 0,
			'total_amount'            => 2500,
			'gateway_subscription_id' => null,
		] );

		$sub->update_amount( 5000, 0 );

		$this->assertNotNull( $fired_args, 'Hook should fire when donation amount changes.' );
		$this->assertInstanceOf( Subscription::class, $fired_args[0] );
		$this->assertSame( 2500, $fired_args[1] );
		$this->assertSame( 5000, $fired_args[2] );
	}

	/**
	 * Test update_amount() does not fire hook when only tip changes.
	 */
	public function test_update_amount_does_not_fire_when_only_tip_changes(): void {
		$fired = false;

		add_action( 'mission_subscription_amount_changed', function () use ( &$fired ) {
			$fired = true;
		} );

		$sub = new Subscription( [
			'status'                  => 'active',
			'amount'                  => 2500,
			'tip_amount'              => 375,
			'total_amount'            => 2875,
			'gateway_subscription_id' => null,
		] );

		$sub->update_amount( 2500, 750 );

		$this->assertFalse( $fired, 'Hook should not fire when donation amount is unchanged.' );
	}

	// -------------------------------------------------------------------------
	// set_campaign() tests.
	// -------------------------------------------------------------------------

	/**
	 * Test set_campaign() clears fundraiser attribution from another campaign.
	 */
	public function test_set_campaign_clears_fundraiser_from_other_campaign(): void {
		$fundraiser = new Fundraiser( [ 'campaign_id' => 1, 'donor_id' => 1 ] );
		$fundraiser->save();

		$sub = new Subscription( [
			'campaign_id'   => 1,
			'fundraiser_id' => $fundraiser->id,
		] );

		$sub->set_campaign( 2 );

		$this->assertSame( 2, $sub->campaign_id );
		$this->assertNull( $sub->fundraiser_id );
	}

	/**
	 * Test set_campaign() clears team attribution from another campaign.
	 */
	public function test_set_campaign_clears_team_from_other_campaign(): void {
		$team = new Team( [ 'campaign_id' => 1, 'name' => 'Team Test' ] );
		$team->save();

		$sub = new Subscription( [
			'campaign_id' => 1,
			'team_id'     => $team->id,
		] );

		$sub->set_campaign( 2 );

		$this->assertSame( 2, $sub->campaign_id );
		$this->assertNull( $sub->team_id );
	}

	/**
	 * Test set_campaign() keeps attribution when the campaign is unchanged.
	 */
	public function test_set_campaign_keeps_attribution_when_unchanged(): void {
		$fundraiser = new Fundraiser( [ 'campaign_id' => 1, 'donor_id' => 1 ] );
		$fundraiser->save();

		$sub = new Subscription( [
			'campaign_id'   => 1,
			'fundraiser_id' => $fundraiser->id,
		] );

		$sub->set_campaign( 1 );

		$this->assertSame( 1, $sub->campaign_id );
		$this->assertSame( $fundraiser->id, $sub->fundraiser_id );
	}

	/**
	 * Test set_campaign() keeps attribution that belongs to the new campaign.
	 */
	public function test_set_campaign_keeps_attribution_matching_new_campaign(): void {
		$fundraiser = new Fundraiser( [ 'campaign_id' => 2, 'donor_id' => 1 ] );
		$fundraiser->save();

		$sub = new Subscription( [
			'campaign_id'   => 1,
			'fundraiser_id' => $fundraiser->id,
		] );

		$sub->set_campaign( 2 );

		$this->assertSame( 2, $sub->campaign_id );
		$this->assertSame( $fundraiser->id, $sub->fundraiser_id );
	}

	/**
	 * Test set_campaign( null ) unassigns the campaign and clears attribution.
	 */
	public function test_set_campaign_null_clears_attribution(): void {
		$fundraiser = new Fundraiser( [ 'campaign_id' => 1, 'donor_id' => 1 ] );
		$fundraiser->save();

		$sub = new Subscription( [
			'campaign_id'   => 1,
			'fundraiser_id' => $fundraiser->id,
		] );

		$sub->set_campaign( null );

		$this->assertNull( $sub->campaign_id );
		$this->assertNull( $sub->fundraiser_id );
	}

	/**
	 * Renewals stay on the day the gift started, or the month's last day when it is shorter.
	 *
	 * @dataProvider month_end_renewals
	 *
	 * @param string $frequency Frequency.
	 * @param string $started   Date the gift started.
	 * @param string $current   Current renewal date.
	 * @param string $expected  Next renewal date.
	 */
	public function test_next_renewal_at_the_end_of_a_month( string $frequency, string $started, string $current, string $expected ): void {
		$subscription = new Subscription( [
			'frequency'         => $frequency,
			'date_created'      => "{$started} 10:00:00",
			'date_next_renewal' => "{$current} 10:00:00",
		] );

		$this->assertSame( "{$expected} 10:00:00", $subscription->calculate_next_renewal_date() );
	}

	/**
	 * Renewal dates around short months.
	 *
	 * @return array<string, array{string, string, string, string}>
	 */
	public function month_end_renewals(): array {
		return [
			'monthly into February'     => [ 'monthly', '2027-01-31', '2027-01-31', '2027-02-28' ],
			'monthly out of February'   => [ 'monthly', '2027-01-31', '2027-02-28', '2027-03-31' ],
			'monthly into a 30-day one' => [ 'monthly', '2027-01-31', '2027-03-31', '2027-04-30' ],
			'started on the 28th'       => [ 'monthly', '2027-01-28', '2027-02-28', '2027-03-28' ],
			'quarterly'                 => [ 'quarterly', '2026-11-30', '2026-11-30', '2027-02-28' ],
			'annual from a leap day'    => [ 'annually', '2028-02-29', '2028-02-29', '2029-02-28' ],
			'weekly is unaffected'      => [ 'weekly', '2027-01-31', '2027-02-28', '2027-03-07' ],
			'every 2 weeks'             => [ 'every_2_weeks', '2027-01-31', '2027-02-28', '2027-03-14' ],
			'every 6 months'            => [ 'every_6_months', '2026-08-31', '2027-02-28', '2027-08-31' ],
			'every 2 years'             => [ 'every_2_years', '2027-01-15', '2027-01-15', '2029-01-15' ],
			'daily'                     => [ 'daily', '2027-02-28', '2027-02-28', '2027-03-01' ],
		];
	}
}
