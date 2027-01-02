<?php
/**
 * Tests for the ReportingService class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Reporting;

use MissionDP\Database\DatabaseModule;
use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;
use MissionDP\Reporting\ReportingService;
use MissionDP\Settings\SettingsService;
use WP_UnitTestCase;

/**
 * ReportingService test class.
 */
class ReportingServiceTest extends WP_UnitTestCase {

	/**
	 * Default donor for tests.
	 *
	 * @var Donor
	 */
	private Donor $donor;

	/**
	 * Default campaign for tests.
	 *
	 * @var Campaign
	 */
	private Campaign $campaign;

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

		// Create a default donor.
		$this->donor = new Donor( [
			'email'      => 'jane@example.com',
			'first_name' => 'Jane',
			'last_name'  => 'Doe',
		] );
		$this->donor->save();

		// Create a default campaign.
		$this->campaign = new Campaign( [
			'title'       => 'General Fund',
			'goal_amount' => 100000,
		] );
		$this->campaign->save();

		// Configure settings — live mode.
		update_option( SettingsService::OPTION_NAME, [
			'test_mode' => false,
		] );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		global $wpdb;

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

		delete_option( SettingsService::OPTION_NAME );

		parent::tear_down();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Create a donor with sensible defaults.
	 *
	 * @param array $overrides Column values to override.
	 * @return Donor
	 */
	private function create_donor( array $overrides = [] ): Donor {
		static $counter = 0;
		++$counter;

		$defaults = [
			'email'      => "donor{$counter}@example.com",
			'first_name' => "Donor{$counter}",
			'last_name'  => 'Test',
		];

		$donor = new Donor( array_merge( $defaults, $overrides ) );
		$donor->save();

		return $donor;
	}

	/**
	 * Create a campaign with sensible defaults.
	 *
	 * @param array $overrides Column values to override.
	 * @return Campaign
	 */
	private function create_campaign( array $overrides = [] ): Campaign {
		static $counter = 0;
		++$counter;

		$defaults = [
			'title'       => "Campaign {$counter}",
			'goal_amount' => 100000,
		];

		$campaign = new Campaign( array_merge( $defaults, $overrides ) );
		$campaign->save();

		return $campaign;
	}

	/**
	 * Create a completed transaction with sensible defaults.
	 *
	 * @param array $overrides Column values to override.
	 * @return Transaction
	 */
	private function create_transaction( array $overrides = [] ): Transaction {
		$defaults = [
			'status'                 => 'completed',
			'type'                   => 'one_time',
			'donor_id'               => $this->donor->id,
			'campaign_id'            => $this->campaign->id,
			'amount'                 => 5000,
			'tip_amount'             => 0,
			'fee_amount'             => 0,
			'total_amount'           => 5000,
			'currency'               => 'usd',
			'payment_gateway'        => 'stripe',
			'gateway_transaction_id' => 'pi_test_' . wp_rand(),
			'is_test'                => false,
			'date_completed'         => current_time( 'mysql', true ),
		];

		$transaction = new Transaction( array_merge( $defaults, $overrides ) );
		$transaction->save();

		return $transaction;
	}

	/**
	 * Create a subscription via the model.
	 *
	 * @param array $overrides Column values to override.
	 */
	private function create_subscription( array $overrides = [] ): void {
		$subscription = new Subscription( array_merge( [
			'status'                  => 'active',
			'donor_id'                => $this->donor->id,
			'campaign_id'             => $this->campaign->id,
			'amount'                  => 5000,
			'fee_amount'              => 0,
			'tip_amount'              => 0,
			'total_amount'            => 5000,
			'currency'                => 'usd',
			'frequency'               => 'monthly',
			'payment_gateway'         => 'stripe',
			'gateway_subscription_id' => 'sub_test_' . wp_rand(),
			'is_test'                 => 0,
		], $overrides ) );
		$subscription->save();
	}

	/**
	 * Build a fresh ReportingService, optionally overriding settings.
	 *
	 * @param array|null $settings_override Settings to apply before creating service.
	 * @return ReportingService
	 */
	private function make_service( ?array $settings_override = null ): ReportingService {
		if ( null !== $settings_override ) {
			update_option( SettingsService::OPTION_NAME, $settings_override );
		}

		return new ReportingService( new SettingsService() );
	}

	/**
	 * Test transaction_summary only counts transactions from the current mode.
	 */
	public function test_transaction_summary_separates_test_and_live(): void {
		$this->create_transaction( [ 'amount' => 5000, 'total_amount' => 5000, 'is_test' => false ] );
		$this->create_transaction( [ 'amount' => 3000, 'total_amount' => 3000, 'is_test' => true ] );

		$live = $this->make_service( [ 'test_mode' => false ] )->transaction_summary( 'usd' );
		$this->assertSame( 5000, $live['total_revenue'] );
		$this->assertSame( 1, $live['total_donations'] );

		$test = $this->make_service( [ 'test_mode' => true ] )->transaction_summary( 'usd' );
		$this->assertSame( 3000, $test['total_revenue'] );
		$this->assertSame( 1, $test['total_donations'] );
	}

	/**
	 * Test donor_summary returns correct counts.
	 */
	public function test_donor_summary_correct_counts(): void {
		$donor_a = $this->create_donor( [
			'first_name'        => 'Alice',
			'last_name'         => 'Smith',
			'transaction_count' => 3,
			'total_donated'     => 15000,
		] );

		$donor_b = $this->create_donor( [
			'first_name'        => 'Bob',
			'last_name'         => 'Jones',
			'transaction_count' => 1,
			'total_donated'     => 5000,
		] );

		// Donor C has zero transactions — should not count.
		$this->create_donor( [
			'first_name'        => 'Charlie',
			'last_name'         => 'Brown',
			'transaction_count' => 0,
			'total_donated'     => 0,
		] );

		$service = $this->make_service();
		$result  = $service->donor_summary();

		$this->assertSame( 2, $result['total_donors'] );
		$this->assertSame( 'Alice Smith', $result['top_donor_name'] );
		$this->assertSame( 15000, $result['top_donor_total'] );
		$this->assertSame( 1, $result['repeat_donors'] ); // Only Alice has >1 transaction.
		$this->assertSame( 10000, $result['average_donated'] ); // (15000 + 5000) / 2.
	}

	/**
	 * Test a donor's giving is kept apart by currency, with the site's own first.
	 */
	public function test_donor_giving_keeps_currencies_apart(): void {
		$this->create_transaction( [ 'amount' => 3000, 'currency' => 'eur' ] );
		$this->create_transaction( [ 'amount' => 6000 ] );
		$this->create_transaction( [ 'amount' => 2000, 'amount_refunded' => 1000 ] );
		$this->create_transaction( [ 'amount' => 9900, 'currency' => 'gbp', 'is_test' => true ] );

		$giving = $this->make_service()->donor_giving( Donor::find( $this->donor->id ) );

		$this->assertSame( [ 'USD' => 7000, 'EUR' => 3000 ], $giving['totals'] );
		$this->assertSame( [ 'USD' => 3500, 'EUR' => 3000 ], $giving['averages'] );
	}

	/**
	 * Test an imported total with no donations behind it counts as the site's currency.
	 */
	public function test_donor_giving_keeps_imported_totals(): void {
		$donor = $this->create_donor( [ 'total_donated' => 20000, 'transaction_count' => 4 ] );
		$this->create_transaction( [ 'donor_id' => $donor->id, 'amount' => 3000, 'currency' => 'eur' ] );

		$giving = $this->make_service()->donor_giving( Donor::find( $donor->id ) );

		$this->assertSame( [ 'USD' => 20000, 'EUR' => 3000 ], $giving['totals'] );
		$this->assertSame( [ 'USD' => 5000, 'EUR' => 3000 ], $giving['averages'] );
	}

	/**
	 * Test donor stats rank and average donors by the site's currency only.
	 */
	public function test_donor_stats_ignore_other_currencies(): void {
		$dollars = $this->create_donor( [ 'first_name' => 'Dollar' ] );
		$euros   = $this->create_donor( [ 'first_name' => 'Euro' ] );
		$both    = $this->create_donor( [ 'first_name' => 'Both' ] );

		$this->create_transaction( [ 'donor_id' => $dollars->id, 'amount' => 4000 ] );
		$this->create_transaction( [ 'donor_id' => $euros->id, 'amount' => 90000, 'currency' => 'eur' ] );
		$this->create_transaction( [ 'donor_id' => $both->id, 'amount' => 2000 ] );
		$this->create_transaction( [ 'donor_id' => $both->id, 'amount' => 8000, 'currency' => 'eur' ] );

		$service = $this->make_service();
		$summary = $service->donor_summary();

		$this->assertSame( 'Dollar Test', $summary['top_donor_name'] );
		$this->assertSame( 4000, $summary['top_donor_total'] );
		$this->assertSame( 3000, $summary['average_donated'] );

		$this->assertTrue( $service->donor_detail_stats( Donor::find( $dollars->id ) )['is_top_donor'] );
		$this->assertFalse( $service->donor_detail_stats( Donor::find( $euros->id ) )['is_top_donor'] );
		$this->assertFalse( $service->donor_detail_stats( Donor::find( $both->id ) )['is_top_donor'] );
	}

	/**
	 * Test campaign_summary returns correct breakdown.
	 */
	public function test_campaign_summary_correct_breakdown(): void {
		$today = wp_date( 'Y-m-d' );

		// Active campaign — no dates (always active).
		$active = $this->create_campaign( [
			'title'        => 'Active Campaign',
			'total_raised' => 5000,
		] );

		// Ended campaign.
		$ended = $this->create_campaign( [
			'title'        => 'Ended Campaign',
			'total_raised' => 10000,
			'status'       => 'ended',
		] );

		// Scheduled campaign.
		$scheduled = $this->create_campaign( [
			'title'        => 'Scheduled Campaign',
			'total_raised' => 3000,
			'status'       => 'scheduled',
		] );

		$service = $this->make_service();
		$result  = $service->campaign_summary();

		// +1 because setUp creates a default campaign.
		$this->assertSame( 4, $result['total_campaigns'] );
		// Active = default campaign (no dates) + active campaign (no dates) = 2.
		$this->assertSame( 2, $result['active'] );
		$this->assertSame( 1, $result['ended'] );
		$this->assertSame( 1, $result['scheduled'] );
		$this->assertSame( 18000, $result['total_raised'] ); // 0 + 5000 + 10000 + 3000.
		$this->assertSame( 'Ended Campaign', $result['top_campaign_name'] );
		$this->assertSame( 10000, $result['top_campaign_raised'] );
	}

	/**
	 * Test period_stats returns correct aggregates for a date range.
	 */
	public function test_period_stats_returns_correct_aggregates(): void {
		$start = '2025-03-01 00:00:00';
		$end   = '2025-03-31 23:59:59';

		// Two transactions within range.
		$this->create_transaction( [
			'amount'         => 4000,
			'total_amount'   => 4000,
			'date_completed' => '2025-03-10 12:00:00',
		] );

		$donor_b = $this->create_donor();
		$this->create_transaction( [
			'donor_id'       => $donor_b->id,
			'amount'         => 6000,
			'total_amount'   => 6000,
			'date_completed' => '2025-03-20 14:00:00',
		] );

		// One outside range — should be excluded.
		$this->create_transaction( [
			'amount'         => 9000,
			'total_amount'   => 9000,
			'date_completed' => '2025-04-05 10:00:00',
		] );

		// A test gift inside the range is excluded too.
		$this->create_transaction( [
			'amount'         => 7000,
			'total_amount'   => 7000,
			'is_test'        => true,
			'date_completed' => '2025-03-15 12:00:00',
		] );

		$service = $this->make_service();
		$result  = $service->period_stats( $start, $end );

		$this->assertEquals( 10000, (int) $result['total_amount'] );
		$this->assertEquals( 2, (int) $result['donor_count'] );
		$this->assertEquals( 5000, (int) (float) $result['avg_amount'] );
	}

	/**
	 * Test top_campaigns returns campaigns ordered by total raised descending.
	 */
	public function test_top_campaigns_ordered_by_total_raised(): void {
		$this->create_campaign( [ 'title' => 'Low',  'total_raised' => 5000, 'test_total_raised' => 90000 ] );
		$this->create_campaign( [ 'title' => 'High', 'total_raised' => 15000 ] );
		$this->create_campaign( [ 'title' => 'Mid',  'total_raised' => 10000 ] );

		$service = $this->make_service();
		$result  = $service->top_campaigns();

		$this->assertSame( 'High', $result[0]['title'] );
		$this->assertSame( 15000, $result[0]['total_raised'] );
		$this->assertSame( 'Mid', $result[1]['title'] );
		$this->assertSame( 10000, $result[1]['total_raised'] );
		$this->assertSame( 'Low', $result[2]['title'] );
		$this->assertSame( 5000, $result[2]['total_raised'] );

		$test_result = $this->make_service( [ 'test_mode' => true ] )->top_campaigns();
		$this->assertSame( 'Low', $test_result[0]['title'] );
		$this->assertSame( 90000, $test_result[0]['total_raised'] );
	}

	/**
	 * Test top_campaigns respects the limit parameter.
	 */
	public function test_top_campaigns_respects_limit(): void {
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->create_campaign( [ 'title' => "Campaign {$i}", 'total_raised' => $i * 1000 ] );
		}

		$service = $this->make_service();
		$result  = $service->top_campaigns( 2 );

		$this->assertCount( 2, $result );
	}

	/**
	 * Test donor_detail_stats returns correct is_recurring and is_top_donor flags.
	 */
	public function test_donor_detail_stats_correct_aggregate(): void {
		// Create the top donor with a subscription.
		$top_donor = $this->create_donor( [
			'first_name'        => 'Top',
			'last_name'         => 'Donor',
			'transaction_count' => 5,
			'total_donated'     => 50000,
		] );

		$this->create_subscription( [
			'donor_id' => $top_donor->id,
			'status'   => 'active',
			'is_test'  => 0,
		] );

		// Create several other donors with lower totals so top_donor is in top 10%.
		for ( $i = 0; $i < 10; $i++ ) {
			$this->create_donor( [
				'transaction_count' => 1,
				'total_donated'     => 1000,
			] );
		}

		$service = $this->make_service();
		$result  = $service->donor_detail_stats( $top_donor );

		$this->assertTrue( $result['is_recurring'] );
		$this->assertTrue( $result['is_top_donor'] );

		// A low donor should not be top.
		$low_donor = $this->create_donor( [
			'transaction_count' => 1,
			'total_donated'     => 100,
		] );

		$low_result = $service->donor_detail_stats( $low_donor );
		$this->assertFalse( $low_result['is_recurring'] );
		$this->assertFalse( $low_result['is_top_donor'] );
	}

	/**
	 * Test chart_data fills gaps for days with zero donations.
	 */
	public function test_chart_data_fills_gaps(): void {
		$start = '2025-03-01 00:00:00';
		$end   = '2025-03-05 23:59:59';

		// Day 1 and day 3 have transactions; days 2, 4, 5 should be 0.
		$this->create_transaction( [
			'amount'         => 2000,
			'total_amount'   => 2000,
			'date_completed' => '2025-03-01 10:00:00',
		] );

		$this->create_transaction( [
			'amount'         => 3000,
			'total_amount'   => 3000,
			'date_completed' => '2025-03-03 14:00:00',
		] );

		// Day 2 stays at zero despite a test gift.
		$this->create_transaction( [
			'amount'         => 7000,
			'total_amount'   => 7000,
			'is_test'        => true,
			'date_completed' => '2025-03-02 10:00:00',
		] );

		$service = $this->make_service();
		$result  = $service->chart_data( $start, $end, 'week' );

		$this->assertCount( 5, $result );

		$this->assertSame( '2025-03-01', $result[0]['date'] );
		$this->assertSame( 2000, $result[0]['amount'] );

		$this->assertSame( '2025-03-02', $result[1]['date'] );
		$this->assertSame( 0, $result[1]['amount'] );

		$this->assertSame( '2025-03-03', $result[2]['date'] );
		$this->assertSame( 3000, $result[2]['amount'] );

		$this->assertSame( '2025-03-04', $result[3]['date'] );
		$this->assertSame( 0, $result[3]['amount'] );

		$this->assertSame( '2025-03-05', $result[4]['date'] );
		$this->assertSame( 0, $result[4]['amount'] );
	}

	/**
	 * Test chart_data sums gifts made on the same day, or in the same hour for
	 * today's chart.
	 */
	public function test_chart_data_grouping_by_day_and_hourly(): void {
		// Hour 0 is always charted. Later hours depend on the time of the run.
		foreach ( [ 1000 => '00:10:00', 500 => '00:50:00', 2000 => '15:00:00' ] as $amount => $time ) {
			$this->create_transaction( [
				'amount'         => $amount,
				'total_amount'   => $amount,
				'date_completed' => "2025-03-10 {$time}",
			] );
		}
		$this->create_transaction( [
			'amount'         => 7000,
			'total_amount'   => 7000,
			'is_test'        => true,
			'date_completed' => '2025-03-10 00:30:00',
		] );

		$service = $this->make_service();

		$this->assertSame(
			[ [ 'date' => '2025-03-10', 'amount' => 3500 ] ],
			$service->chart_data( '2025-03-10 00:00:00', '2025-03-10 23:59:59', 'week' )
		);

		$hourly = $service->chart_data( '2025-03-10 00:00:00', '2025-03-10 23:59:59', 'today' );
		$this->assertSame( [ 'date' => '00:00', 'amount' => 1500 ], $hourly[0] );
	}

	/**
	 * Test transactions_with_donors returns joined donor and campaign fields.
	 */
	public function test_transactions_with_donors_returns_joined_fields(): void {
		$this->create_transaction( [
			'amount'       => 5000,
			'total_amount' => 5000,
		] );

		$this->create_transaction( [
			'amount'       => 3000,
			'total_amount' => 3000,
		] );

		$service = $this->make_service();
		$result  = $service->transactions_with_donors();

		$this->assertSame( 2, $result['total'] );
		$this->assertCount( 2, $result['items'] );

		$item = $result['items'][0];
		$this->assertArrayHasKey( 'donor_name', $item );
		$this->assertArrayHasKey( 'donor_email', $item );
		$this->assertArrayHasKey( 'campaign_title', $item );
		$this->assertArrayHasKey( 'amount', $item );
		$this->assertArrayHasKey( 'currency', $item );
		$this->assertArrayHasKey( 'status', $item );

		$this->assertSame( 'Jane Doe', $item['donor_name'] );
		$this->assertSame( 'jane@example.com', $item['donor_email'] );
		$this->assertSame( 'General Fund', $item['campaign_title'] );

		// Test pagination — per_page=1.
		$paginated = $service->transactions_with_donors( [ 'per_page' => 1 ] );
		$this->assertSame( 2, $paginated['total'] );
		$this->assertCount( 1, $paginated['items'] );
	}

	/**
	 * Test transactions_with_donors multi-word search matches across donor name columns.
	 */
	public function test_transactions_with_donors_multi_word_search(): void {
		$antwon = $this->create_donor( [ 'email' => 'antwon@example.com', 'first_name' => 'Antwon', 'last_name' => 'Klein' ] );
		$bob    = $this->create_donor( [ 'email' => 'bob@example.com', 'first_name' => 'Bob', 'last_name' => 'Klein' ] );

		$this->create_transaction( [ 'donor_id' => $antwon->id ] );
		$this->create_transaction( [ 'donor_id' => $bob->id ] );
		$this->create_transaction( [ 'donor_id' => $this->donor->id ] );

		$service = $this->make_service();

		$result = $service->transactions_with_donors( [ 'search' => 'antwon klein' ] );
		$this->assertSame( 1, $result['total'] );
		$this->assertCount( 1, $result['items'] );
		$this->assertSame( 'antwon@example.com', $result['items'][0]['donor_email'] );

		// Single-token search still hits all matching rows.
		$result = $service->transactions_with_donors( [ 'search' => 'klein' ] );
		$this->assertSame( 2, $result['total'] );

		// Numeric search still matches a transaction by ID.
		$txn          = $this->create_transaction( [ 'donor_id' => $this->donor->id ] );
		$by_id_result = $service->transactions_with_donors( [ 'search' => (string) $txn->id ] );
		$this->assertGreaterThanOrEqual( 1, $by_id_result['total'] );
		$ids_returned = array_column( $by_id_result['items'], 'id' );
		$this->assertContains( $txn->id, $ids_returned );
	}

	/**
	 * Test subscriptions_with_donors multi-word search matches across donor name columns.
	 */
	public function test_subscriptions_with_donors_multi_word_search(): void {
		$antwon = $this->create_donor( [ 'email' => 'antwon@example.com', 'first_name' => 'Antwon', 'last_name' => 'Klein' ] );
		$bob    = $this->create_donor( [ 'email' => 'bob@example.com', 'first_name' => 'Bob', 'last_name' => 'Klein' ] );

		$this->create_subscription( [ 'donor_id' => $antwon->id, 'gateway_subscription_id' => 'sub_antwon_1' ] );
		$this->create_subscription( [ 'donor_id' => $bob->id, 'gateway_subscription_id' => 'sub_bob_1' ] );
		$this->create_subscription( [ 'donor_id' => $this->donor->id, 'gateway_subscription_id' => 'sub_jane_1' ] );

		$service = $this->make_service();

		$result = $service->subscriptions_with_donors( [ 'search' => 'antwon klein' ] );
		$this->assertSame( 1, $result['total'] );
		$this->assertCount( 1, $result['items'] );
		$this->assertSame( 'antwon@example.com', $result['items'][0]['donor_email'] );

		// Single token still finds both Kleins.
		$result = $service->subscriptions_with_donors( [ 'search' => 'klein' ] );
		$this->assertSame( 2, $result['total'] );

		// Partial gateway_subscription_id match still works.
		$result = $service->subscriptions_with_donors( [ 'search' => 'sub_bob' ] );
		$this->assertSame( 1, $result['total'] );
		$this->assertSame( 'bob@example.com', $result['items'][0]['donor_email'] );
	}

	/**
	 * Test all public methods handle empty results gracefully.
	 */
	public function test_all_methods_handle_empty_results(): void {
		global $wpdb;

		// Truncate everything so there's truly no data.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transactions" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donors" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_campaigns" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_subscriptions" );

		$service = $this->make_service();

		// transaction_summary.
		$txn_summary = $service->transaction_summary( 'usd' );
		$this->assertSame( 0, $txn_summary['total_revenue'] );
		$this->assertSame( 0, $txn_summary['total_donations'] );
		$this->assertSame( 0, $txn_summary['average_donation'] );
		$this->assertSame( 0, $txn_summary['total_refunded'] );
		$this->assertSame( 0, $txn_summary['total_refunded_amount'] );

		// donor_summary.
		$donor_summary = $service->donor_summary();
		$this->assertSame( 0, $donor_summary['total_donors'] );
		$this->assertSame( '', $donor_summary['top_donor_name'] );
		$this->assertSame( 0, $donor_summary['top_donor_total'] );
		$this->assertSame( 0, $donor_summary['repeat_donors'] );

		// campaign_summary.
		$camp_summary = $service->campaign_summary();
		$this->assertSame( 0, $camp_summary['total_campaigns'] );
		$this->assertSame( 0, $camp_summary['total_raised'] );
		$this->assertSame( '', $camp_summary['top_campaign_name'] );

		// period_stats.
		$period = $service->period_stats( '2025-01-01 00:00:00', '2025-12-31 23:59:59' );
		$this->assertEquals( 0, (int) $period['total_amount'] );
		$this->assertEquals( 0, (int) $period['donor_count'] );
		$this->assertEquals( 0, (int) (float) $period['avg_amount'] );

		// top_campaigns.
		$top = $service->top_campaigns();
		$this->assertSame( [], $top );

		// chart_data.
		$chart = $service->chart_data( '2025-03-01 00:00:00', '2025-03-03 23:59:59', 'week' );
		$this->assertCount( 3, $chart );
		$this->assertSame( 0, $chart[0]['amount'] );

		// transactions_with_donors.
		$txn_donors = $service->transactions_with_donors();
		$this->assertSame( 0, $txn_donors['total'] );
		$this->assertSame( [], $txn_donors['items'] );

		// Per-donor history.
		$this->assertSame( [], $service->donor_annual_summary( $this->donor->id ) );
		$this->assertSame( [], $service->donor_transaction_years( $this->donor->id ) );
		$this->assertSame( [], $service->donor_transaction_campaigns( $this->donor->id ) );
	}

	/**
	 * Test MRR correctly normalizes weekly, monthly, quarterly, and annually.
	 */
	public function test_subscription_summary_mrr_normalizes_mixed_frequencies(): void {
		// weekly  12000 → 12000 * 52 / 12 = 52000
		// monthly 10000 → 10000
		// quarterly 30000 → 30000 / 3 = 10000
		// annually 120000 → 120000 / 12 = 10000
		// every 2 weeks 6000 → 6000 * 26 / 12 = 13000
		// every 6 months 60000 → 60000 / 6 = 10000
		$this->create_subscription( [ 'frequency' => 'weekly',    'amount' => 12000, 'total_amount' => 12000 ] );
		$this->create_subscription( [ 'frequency' => 'monthly',   'amount' => 10000, 'total_amount' => 10000 ] );
		$this->create_subscription( [ 'frequency' => 'quarterly', 'amount' => 30000, 'total_amount' => 30000 ] );
		$this->create_subscription( [ 'frequency' => 'annually',  'amount' => 120000, 'total_amount' => 120000 ] );
		$this->create_subscription( [ 'frequency' => 'every_2_weeks',  'amount' => 6000, 'total_amount' => 6000 ] );
		$this->create_subscription( [ 'frequency' => 'every_6_months', 'amount' => 60000, 'total_amount' => 60000 ] );

		$service = $this->make_service();
		$result  = $service->subscription_summary();

		$this->assertSame( 105000, $result['mrr'] );
	}

	/**
	 * Test previous_mrr includes only subscriptions that existed before month start.
	 */
	public function test_subscription_summary_previous_mrr_only_subs_active_at_month_start(): void {
		$now         = new \DateTimeImmutable( 'now', wp_timezone() );
		$before      = $now->modify( 'first day of this month' )->modify( '-10 days' )->format( 'Y-m-d H:i:s' );
		$this_month  = $now->format( 'Y-m-d H:i:s' );

		// Sub A: active, created before month start → in previous_mrr and mrr.
		$this->create_subscription( [
			'total_amount' => 5000,
			'date_created' => $before,
			'date_modified' => $before,
		] );

		// Sub B: active, created this month → in mrr only.
		$this->create_subscription( [
			'amount'        => 8000,
			'total_amount'  => 8000,
			'date_created'  => $this_month,
			'date_modified' => $this_month,
		] );

		$service = $this->make_service();
		$result  = $service->subscription_summary();

		$this->assertSame( 5000, $result['previous_mrr'] );
		$this->assertSame( 13000, $result['mrr'] );
	}

	/**
	 * Test previous_mrr includes subs cancelled this month but active at month start.
	 */
	public function test_subscription_summary_previous_mrr_includes_recently_churned(): void {
		$now         = new \DateTimeImmutable( 'now', wp_timezone() );
		$month_start = $now->modify( 'first day of this month' )->format( 'Y-m-d 00:00:00' );
		$before      = $now->modify( 'first day of this month' )->modify( '-10 days' )->format( 'Y-m-d H:i:s' );
		$way_before  = $now->modify( 'first day of this month' )->modify( '-40 days' )->format( 'Y-m-d H:i:s' );
		$this_month  = $now->format( 'Y-m-d H:i:s' );

		// Sub A: cancelled this month, created before month start → in previous_mrr.
		$this->create_subscription( [
			'amount'         => 6000,
			'total_amount'   => 6000,
			'status'         => 'cancelled',
			'date_created'   => $before,
			'date_modified'  => $this_month,
			'date_cancelled' => $this_month,
		] );

		// Sub B: active, created before month start → in previous_mrr.
		$this->create_subscription( [
			'amount'        => 4000,
			'total_amount'  => 4000,
			'date_created'  => $before,
			'date_modified' => $before,
		] );

		// Sub C: cancelled BEFORE month start → NOT in previous_mrr.
		$this->create_subscription( [
			'amount'         => 3000,
			'total_amount'   => 3000,
			'status'         => 'cancelled',
			'date_created'   => $way_before,
			'date_modified'  => $before,
			'date_cancelled' => $before,
		] );

		$service = $this->make_service();
		$result  = $service->subscription_summary();

		$this->assertSame( 10000, $result['previous_mrr'] );
	}

	/**
	 * Test active count excludes cancelled, pending, and paused subscriptions.
	 */
	public function test_subscription_summary_active_excludes_non_active_statuses(): void {
		$this->create_subscription( [ 'status' => 'active' ] );
		$this->create_subscription( [ 'status' => 'active' ] );
		$this->create_subscription( [ 'status' => 'cancelled' ] );
		$this->create_subscription( [ 'status' => 'pending' ] );
		$this->create_subscription( [ 'status' => 'paused' ] );

		$service = $this->make_service();
		$result  = $service->subscription_summary();

		$this->assertSame( 2, $result['active'] );
	}

	/**
	 * Test new_this_month counts only active subs created since first of month.
	 */
	public function test_subscription_summary_new_this_month(): void {
		$now        = new \DateTimeImmutable( 'now', wp_timezone() );
		$before     = $now->modify( 'first day of this month' )->modify( '-10 days' )->format( 'Y-m-d H:i:s' );
		$this_month = $now->format( 'Y-m-d H:i:s' );

		// Sub A: active, created now → counts.
		$this->create_subscription( [
			'status'       => 'active',
			'date_created' => $this_month,
			'date_modified' => $this_month,
		] );

		// Sub B: active, created last month → doesn't count.
		$this->create_subscription( [
			'status'        => 'active',
			'date_created'  => $before,
			'date_modified' => $before,
		] );

		// Sub C: cancelled, created now → doesn't count.
		$this->create_subscription( [
			'status'        => 'cancelled',
			'date_created'  => $this_month,
			'date_modified' => $this_month,
		] );

		$service = $this->make_service();
		$result  = $service->subscription_summary();

		$this->assertSame( 1, $result['new_this_month'] );
	}

	/**
	 * Test churned count only includes subs cancelled this month.
	 */
	public function test_subscription_summary_churned_only_this_month(): void {
		$now        = new \DateTimeImmutable( 'now', wp_timezone() );
		$before     = $now->modify( 'first day of this month' )->modify( '-10 days' )->format( 'Y-m-d H:i:s' );
		$this_month = $now->format( 'Y-m-d H:i:s' );

		// Sub A: cancelled this month → counts.
		$this->create_subscription( [
			'status'         => 'cancelled',
			'date_created'   => $before,
			'date_modified'  => $this_month,
			'date_cancelled' => $this_month,
		] );

		// Sub B: cancelled last month → doesn't count.
		$this->create_subscription( [
			'status'         => 'cancelled',
			'date_created'   => $before,
			'date_modified'  => $before,
			'date_cancelled' => $before,
		] );

		// Sub C: active → doesn't count.
		$this->create_subscription( [ 'status' => 'active' ] );

		$service = $this->make_service();
		$result  = $service->subscription_summary();

		$this->assertSame( 1, $result['churned'] );
	}

	/**
	 * Test churned_mrr is the normalized monthly amount from this month's cancellations.
	 */
	public function test_subscription_summary_churned_mrr_normalized(): void {
		$now        = new \DateTimeImmutable( 'now', wp_timezone() );
		$before     = $now->modify( 'first day of this month' )->modify( '-10 days' )->format( 'Y-m-d H:i:s' );
		$this_month = $now->format( 'Y-m-d H:i:s' );

		// Sub A: cancelled this month, weekly/12000 → 52000.
		$this->create_subscription( [
			'status'         => 'cancelled',
			'frequency'      => 'weekly',
			'amount'         => 12000,
			'total_amount'   => 12000,
			'date_created'   => $before,
			'date_modified'  => $this_month,
			'date_cancelled' => $this_month,
		] );

		// Sub B: cancelled this month, quarterly/30000 → 10000.
		$this->create_subscription( [
			'status'         => 'cancelled',
			'frequency'      => 'quarterly',
			'amount'         => 30000,
			'total_amount'   => 30000,
			'date_created'   => $before,
			'date_modified'  => $this_month,
			'date_cancelled' => $this_month,
		] );

		$service = $this->make_service();
		$result  = $service->subscription_summary();

		$this->assertSame( 62000, $result['churned_mrr'] );
	}

	/**
	 * Test average_monthly equals MRR divided by active count.
	 */
	public function test_subscription_summary_average_monthly(): void {
		$this->create_subscription( [ 'amount' => 3000, 'total_amount' => 3000 ] );
		$this->create_subscription( [ 'amount' => 7000, 'total_amount' => 7000 ] );
		$this->create_subscription( [ 'amount' => 5000, 'total_amount' => 5000 ] );

		$service = $this->make_service();
		$result  = $service->subscription_summary();

		$this->assertSame( 5000, $result['average_monthly'] );
	}

	/**
	 * Test subscription_summary returns all zeros when no subscriptions exist.
	 */
	public function test_subscription_summary_all_zeros_when_empty(): void {
		$service = $this->make_service();
		$result  = $service->subscription_summary();

		$this->assertSame( 0, $result['mrr'] );
		$this->assertSame( 0, $result['previous_mrr'] );
		$this->assertSame( 0, $result['active'] );
		$this->assertSame( 0, $result['new_this_month'] );
		$this->assertSame( 0, $result['average_monthly'] );
		$this->assertSame( 0, $result['churned'] );
		$this->assertSame( 0, $result['churned_mrr'] );
	}

	/**
	 * Test subscription_summary filters by test mode.
	 */
	public function test_subscription_summary_excludes_test_subs_in_live_mode(): void {
		// Live subscription.
		$this->create_subscription( [ 'amount' => 5000, 'total_amount' => 5000, 'is_test' => 0 ] );

		// Test subscription.
		$this->create_subscription( [ 'amount' => 8000, 'total_amount' => 8000, 'is_test' => 1 ] );

		// Live mode.
		$service = $this->make_service( [ 'test_mode' => false ] );
		$result  = $service->subscription_summary();

		$this->assertSame( 5000, $result['mrr'] );
		$this->assertSame( 1, $result['active'] );

		// Test mode.
		$service = $this->make_service( [ 'test_mode' => true ] );
		$result  = $service->subscription_summary();

		$this->assertSame( 8000, $result['mrr'] );
		$this->assertSame( 1, $result['active'] );
	}

	// =========================================================================
	// donor_annual_summary()
	// =========================================================================

	/**
	 * Test donor_annual_summary groups by year with correct totals.
	 */
	public function test_donor_annual_summary_groups_by_year(): void {
		// 2025 transactions.
		$this->create_transaction( [
			'amount'         => 3000,
			'total_amount'   => 3000,
			'date_completed' => '2025-06-15 12:00:00',
		] );
		$this->create_transaction( [
			'amount'         => 7000,
			'total_amount'   => 7000,
			'date_completed' => '2025-11-01 12:00:00',
		] );

		// 2026 transaction.
		$this->create_transaction( [
			'amount'         => 5000,
			'total_amount'   => 5000,
			'date_completed' => '2026-02-10 12:00:00',
		] );

		$service = $this->make_service();
		$result  = $service->donor_annual_summary( $this->donor->id );

		$this->assertCount( 2, $result );
		// Ordered DESC — 2026 first.
		$this->assertSame( 2026, $result[0]['year'] );
		$this->assertSame( [ 'USD' => 5000 ], $result[0]['totals'] );
		$this->assertSame( 1, $result[0]['count'] );
		$this->assertSame( 2025, $result[1]['year'] );
		$this->assertSame( [ 'USD' => 10000 ], $result[1]['totals'] );
		$this->assertSame( 2, $result[1]['count'] );
	}

	/**
	 * Test donor_annual_summary excludes test transactions.
	 */
	public function test_donor_annual_summary_excludes_test_transactions(): void {
		$this->create_transaction( [
			'amount'         => 5000,
			'total_amount'   => 5000,
			'is_test'        => false,
			'date_completed' => '2025-06-15 12:00:00',
		] );
		$this->create_transaction( [
			'amount'         => 8000,
			'total_amount'   => 8000,
			'is_test'        => true,
			'date_completed' => '2025-06-15 12:00:00',
		] );

		$service = $this->make_service();
		$result  = $service->donor_annual_summary( $this->donor->id );

		$this->assertCount( 1, $result );
		$this->assertSame( [ 'USD' => 5000 ], $result[0]['totals'] );
		$this->assertSame( 1, $result[0]['count'] );
	}

	// =========================================================================
	// donor_transaction_years()
	// =========================================================================

	/**
	 * Test donor_transaction_years returns distinct years DESC.
	 */
	public function test_donor_transaction_years_returns_distinct_years_desc(): void {
		$this->create_transaction( [ 'date_created' => '2024-03-01 12:00:00' ] );
		$this->create_transaction( [ 'date_created' => '2024-09-15 12:00:00' ] );
		$this->create_transaction( [ 'date_created' => '2025-06-10 12:00:00' ] );
		$this->create_transaction( [ 'date_created' => '2026-01-05 12:00:00' ] );

		$service = $this->make_service();
		$result  = $service->donor_transaction_years( $this->donor->id );

		$this->assertSame( [ 2026, 2025, 2024 ], $result );
	}

	/**
	 * Test donor_transaction_years excludes test transactions.
	 */
	public function test_donor_transaction_years_excludes_test(): void {
		$this->create_transaction( [ 'date_created' => '2025-06-10 12:00:00', 'is_test' => false ] );
		$this->create_transaction( [ 'date_created' => '2026-01-05 12:00:00', 'is_test' => true ] );

		$service = $this->make_service();
		$result  = $service->donor_transaction_years( $this->donor->id );

		$this->assertSame( [ 2025 ], $result );
	}

	// =========================================================================
	// donor_transaction_campaigns()
	// =========================================================================

	/**
	 * Test donor_transaction_campaigns returns distinct campaigns.
	 */
	public function test_donor_transaction_campaigns_returns_distinct(): void {
		$campaign_b = $this->create_campaign( [ 'title' => 'Annual Gala' ] );

		$this->create_transaction( [ 'campaign_id' => $this->campaign->id ] );
		$this->create_transaction( [ 'campaign_id' => $this->campaign->id ] );
		$this->create_transaction( [ 'campaign_id' => $campaign_b->id ] );

		$service = $this->make_service();
		$result  = $service->donor_transaction_campaigns( $this->donor->id );

		$this->assertCount( 2, $result );

		// Ordered by name ASC — "Annual Gala" before "General Fund".
		$this->assertSame( $campaign_b->id, $result[0]['id'] );
		$this->assertSame( 'Annual Gala', $result[0]['name'] );
		$this->assertSame( $this->campaign->id, $result[1]['id'] );
		$this->assertSame( 'General Fund', $result[1]['name'] );
	}

	/**
	 * Test donor_transaction_campaigns excludes test transactions.
	 */
	public function test_donor_transaction_campaigns_excludes_test(): void {
		$campaign_b = $this->create_campaign( [ 'title' => 'Test Campaign' ] );

		$this->create_transaction( [ 'campaign_id' => $this->campaign->id, 'is_test' => false ] );
		$this->create_transaction( [ 'campaign_id' => $campaign_b->id, 'is_test' => true ] );

		$service = $this->make_service();
		$result  = $service->donor_transaction_campaigns( $this->donor->id );

		$this->assertCount( 1, $result );
		$this->assertSame( $this->campaign->id, $result[0]['id'] );
	}

	// =========================================================================
	// review_banner_stats(): organic live donations only
	// =========================================================================

	/**
	 * Test review_banner_stats sums and counts completed live transactions.
	 */
	public function test_review_banner_stats_counts_completed_live_donations(): void {
		$this->create_transaction( [ 'amount' => 3000, 'total_amount' => 3000 ] );
		$this->create_transaction( [ 'amount' => 7000, 'total_amount' => 7000 ] );

		$stats = $this->make_service()->review_banner_stats();

		$this->assertSame( 10000, $stats['total_raised'] );
		$this->assertSame( 2, $stats['donation_count'] );
	}

	/**
	 * Test review_banner_stats excludes imported transactions.
	 */
	public function test_review_banner_stats_excludes_imported(): void {
		$this->create_transaction( [ 'amount' => 3000, 'total_amount' => 3000 ] );
		$this->create_transaction( [ 'amount' => 50000, 'total_amount' => 50000, 'import_job_id' => 7 ] );

		$stats = $this->make_service()->review_banner_stats();

		$this->assertSame( 3000, $stats['total_raised'] );
		$this->assertSame( 1, $stats['donation_count'] );
	}

	/**
	 * Test review_banner_stats excludes test and incomplete transactions.
	 */
	public function test_review_banner_stats_excludes_test_and_incomplete(): void {
		$this->create_transaction( [ 'amount' => 3000, 'total_amount' => 3000 ] );
		$this->create_transaction( [ 'amount' => 4000, 'total_amount' => 4000, 'is_test' => true ] );
		$this->create_transaction( [ 'amount' => 5000, 'total_amount' => 5000, 'status' => 'pending', 'date_completed' => null ] );
		$this->create_transaction( [ 'amount' => 6000, 'total_amount' => 6000, 'status' => 'refunded' ] );

		$stats = $this->make_service()->review_banner_stats();

		$this->assertSame( 3000, $stats['total_raised'] );
		$this->assertSame( 1, $stats['donation_count'] );
	}

	// =========================================================================
	// fundraiser_donations_query(): totals match returned rows
	// =========================================================================

	/**
	 * Test fundraiser_donations_query keeps donations whose donor row was deleted.
	 */
	public function test_fundraiser_donations_query_includes_orphaned_donor_rows(): void {
		$deleted_donor = $this->create_donor();

		$this->create_transaction( [ 'fundraiser_id' => 42, 'date_completed' => '2026-07-01 00:00:00' ] );
		$this->create_transaction( [ 'fundraiser_id' => 42, 'donor_id' => $deleted_donor->id, 'date_completed' => '2026-07-02 00:00:00' ] );

		$deleted_donor->delete();

		$result = $this->make_service()->fundraiser_donations_query( 42 );

		$this->assertSame( 2, $result['total'] );
		$this->assertCount( 2, $result['items'] );
		$this->assertNull( $result['items'][0]['first_name'] );
		$this->assertNull( $result['items'][0]['last_name'] );
		$this->assertSame( 'Jane', $result['items'][1]['first_name'] );
	}

	/**
	 * Partial refunds come out of every dashboard total.
	 */
	public function test_dashboard_totals_subtract_partial_refunds(): void {
		$this->create_transaction( [ 'amount' => 5000, 'amount_refunded' => 2000, 'date_completed' => '2025-03-10 00:10:00' ] );
		$this->create_transaction( [ 'amount' => 1000, 'date_completed' => '2025-03-10 00:20:00' ] );

		$service = $this->make_service();
		$start   = '2025-03-10 00:00:00';
		$end     = '2025-03-10 23:59:59';

		$stats = $service->period_stats( $start, $end );
		$this->assertSame( 4000, (int) $stats['total_amount'] );
		$this->assertSame( 2000, (int) $stats['avg_amount'] );

		$this->assertSame( 4000, $service->chart_data( $start, $end, 'week' )[0]['amount'] );
		$this->assertSame( 4000, $service->chart_data( $start, $end, 'today' )[0]['amount'] );
		$this->assertSame( 4000, $service->review_banner_stats()['total_raised'] );
		$this->assertSame( 4000, $service->top_donors_for_campaign( $this->campaign->id )[0]['total'] );
	}

	/**
	 * Months in the summaries start at midnight in the site's timezone.
	 */
	public function test_summary_months_follow_the_site_timezone(): void {
		update_option( 'timezone_string', 'America/New_York' );

		$this_month = new \DateTimeImmutable( 'first day of this month midnight', wp_timezone() );
		$last_month = new \DateTimeImmutable( 'first day of last month midnight', wp_timezone() );
		$to_utc     = static fn( \DateTimeImmutable $when ): string => gmdate( 'Y-m-d H:i:s', $when->getTimestamp() );

		$gifts = [
			[ 1000, $this_month ],
			[ 2000, $this_month->modify( '-1 second' ) ],
			[ 4000, $last_month ],
			[ 8000, $last_month->modify( '-1 second' ) ],
		];
		foreach ( $gifts as [ $amount, $when ] ) {
			$this->create_transaction( [
				'amount'       => $amount,
				'total_amount' => $amount,
				'date_created' => $to_utc( $when ),
			] );
		}

		$this->create_subscription( [ 'date_created' => $to_utc( $this_month->modify( '-1 second' ) ) ] );
		$this->create_subscription( [ 'date_created' => $to_utc( $this_month ) ] );

		$service = $this->make_service();

		$this->assertSame( 6000, $service->transaction_summary( 'usd' )['previous_revenue'] );
		$this->assertSame( 1, $service->subscription_summary()['new_this_month'] );
	}
}
