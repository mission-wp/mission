<?php
/**
 * Tests for the ActivityFeedModule class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\ActivityFeed;

use MissionDP\Database\DatabaseModule;
use MissionDP\Models\ActivityLog;
use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;
use MissionDP\Models\Fundraiser;
use MissionDP\Models\ImportJob;
use MissionDP\Models\OutgoingWebhook;
use MissionDP\Models\Subscription;
use MissionDP\Models\Team;
use MissionDP\Models\Transaction;
use MissionDP\Plugin;
use MissionDP\Settings\SettingsService;
use WP_UnitTestCase;

/**
 * ActivityFeedModule test class.
 */
class ActivityFeedModuleTest extends WP_UnitTestCase {

	/**
	 * Admin user ID.
	 *
	 * @var int
	 */
	private int $admin_id;

	/**
	 * Hooks to remove in tear_down.
	 *
	 * @var array<array{string, callable, int}>
	 */
	private array $hooks_to_remove = [];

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

		$this->admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin_id );
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		global $wpdb;

		wp_set_current_user( 0 );

		foreach ( $this->hooks_to_remove as [ $hook, $callback, $priority ] ) {
			remove_filter( $hook, $callback, $priority );
		}
		$this->hooks_to_remove = [];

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
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_outgoing_webhooks" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_webhook_deliveries" );
		// phpcs:enable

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
		$defaults = [
			'email'      => 'test@example.com',
			'first_name' => 'Test',
			'last_name'  => 'Donor',
		];

		$donor = new Donor( array_merge( $defaults, $overrides ) );
		$donor->save();

		return $donor;
	}

	/**
	 * Create a pending transaction with sensible defaults.
	 *
	 * @param array $overrides Column values to override.
	 * @return Transaction
	 */
	private function create_pending_transaction( array $overrides = [] ): Transaction {
		$defaults = [
			'status'          => 'pending',
			'donor_id'        => 1,
			'amount'          => 5000,
			'total_amount'    => 5000,
			'currency'        => 'usd',
			'payment_gateway' => 'stripe',
		];

		$transaction = new Transaction( array_merge( $defaults, $overrides ) );
		$transaction->save();

		return $transaction;
	}

	// =========================================================================
	// Tests
	// =========================================================================

	/**
	 * Test that a donation_completed event is logged when a pending transaction
	 * transitions to completed.
	 */
	public function test_logs_event_on_donation_completed(): void {
		$donor       = $this->create_donor();
		$campaign    = new Campaign( [ 'title' => 'Test Campaign', 'description' => 'Desc' ] );
		$campaign->save();
		$transaction = $this->create_pending_transaction( [
			'donor_id'    => $donor->id,
			'campaign_id' => $campaign->id,
			'amount'      => 5000,
			'currency'    => 'eur',
		] );

		// Transition to completed.
		$transaction->status = 'completed';
		$transaction->save();

		$entries = ActivityLog::query( [ 'event' => 'donation_completed' ] );
		$this->assertCount( 1, $entries );

		$entry = $entries[0];
		$this->assertSame( 'transaction', $entry->object_type );
		$this->assertSame( $transaction->id, $entry->object_id );
		$this->assertSame( $this->admin_id, $entry->actor_id );

		$data = json_decode( $entry->data, true );
		$this->assertSame( 5000, $data['amount'] );
		$this->assertSame( 'eur', $data['currency'] );
		$this->assertSame( $donor->id, $data['donor_id'] );
		$this->assertSame( $campaign->id, $data['campaign_id'] );
	}

	/**
	 * Test that a donation_refunded event is logged when a completed transaction
	 * transitions to refunded.
	 */
	public function test_logs_event_on_donation_refunded(): void {
		$donor       = $this->create_donor();
		$transaction = $this->create_pending_transaction( [
			'donor_id' => $donor->id,
			'amount'   => 7500,
			'is_test'  => true,
		] );

		$transaction->status = 'completed';
		$transaction->save();

		$transaction->status = 'refunded';
		$transaction->save();

		$entries = ActivityLog::query( [ 'event' => 'donation_refunded' ] );
		$this->assertCount( 1, $entries );

		$entry = $entries[0];
		$this->assertSame( 'transaction', $entry->object_type );
		$this->assertSame( $transaction->id, $entry->object_id );
		$this->assertTrue( $entry->is_test );

		$data = json_decode( $entry->data, true );
		$this->assertSame( 7500, $data['amount'] );
		$this->assertSame( $donor->id, $data['donor_id'] );
	}

	/**
	 * Test that subscription_created and subscription_cancelled events are logged.
	 */
	public function test_logs_event_on_subscription_created_and_cancelled(): void {
		$donor = $this->create_donor();

		$subscription = new Subscription( [
			'status'          => 'active',
			'donor_id'        => $donor->id,
			'amount'          => 2500,
			'total_amount'    => 2500,
			'frequency'       => 'monthly',
			'payment_gateway' => 'stripe',
		] );
		$subscription->save();

		// Verify subscription_created was logged.
		$created_entries = ActivityLog::query( [ 'event' => 'subscription_created' ] );
		$this->assertCount( 1, $created_entries );
		$this->assertSame( 'subscription', $created_entries[0]->object_type );
		$this->assertSame( $subscription->id, $created_entries[0]->object_id );

		$data = json_decode( $created_entries[0]->data, true );
		$this->assertSame( 2500, $data['amount'] );
		$this->assertSame( 'monthly', $data['frequency'] );

		// Cancel the subscription.
		$subscription->status = 'cancelled';
		$subscription->save();

		$cancelled_entries = ActivityLog::query( [ 'event' => 'subscription_cancelled' ] );
		$this->assertCount( 1, $cancelled_entries );
		$this->assertSame( $subscription->id, $cancelled_entries[0]->object_id );
	}

	/**
	 * Test that subscription_failed event is logged.
	 */
	public function test_logs_event_on_subscription_failed(): void {
		$donor = $this->create_donor();

		$subscription = new Subscription( [
			'status'                  => 'active',
			'donor_id'                => $donor->id,
			'amount'                  => 2000,
			'total_amount'            => 2000,
			'frequency'               => 'monthly',
			'payment_gateway'         => 'stripe',
			'gateway_subscription_id' => 'sub_failed',
			'is_test'                 => true,
		] );
		$subscription->save();

		( new \MissionDP\Webhooks\InvoicePaymentFailedHandler() )->handle( [ 'subscription_id' => 'sub_failed' ] );

		$entries = ActivityLog::query( [ 'event' => 'subscription_failed' ] );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'subscription', $entries[0]->object_type );
		$this->assertSame( $subscription->id, $entries[0]->object_id );
		$this->assertTrue( $entries[0]->is_test );
	}

	/**
	 * Test that campaign_created event is logged.
	 */
	public function test_logs_event_on_campaign_created(): void {
		$campaign = new Campaign( [ 'title' => 'Fundraiser', 'description' => 'A fundraiser' ] );
		$campaign->save();

		$created_entries = ActivityLog::query( [ 'event' => 'campaign_created' ] );
		$this->assertCount( 1, $created_entries );
		$this->assertSame( 'campaign', $created_entries[0]->object_type );
		$this->assertSame( $campaign->id, $created_entries[0]->object_id );

		$data = json_decode( $created_entries[0]->data, true );
		$this->assertSame( $campaign->post_id, $data['post_id'] );
		$this->assertSame( 'Fundraiser', $data['title'] );
	}

	/**
	 * Test that team_joined is logged when a fundraiser joins a team.
	 */
	public function test_logs_event_on_team_joined(): void {
		$campaign = new Campaign( [ 'title' => 'P2P', 'type' => 'p2p' ] );
		$campaign->save();
		$donor = $this->create_donor();

		$team       = Team::register( $campaign->id, 'Joiners', 50000 );
		$fundraiser = Fundraiser::register( $campaign->id, $donor->id, 25000 );
		$fundraiser->join_team( $team );

		$entries = ActivityLog::query( [ 'event' => 'team_joined' ] );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'team', $entries[0]->object_type );
		$this->assertSame( $team->id, $entries[0]->object_id );

		$data = json_decode( $entries[0]->data, true );
		$this->assertSame( 'Joiners', $data['team_name'] );
		$this->assertSame( $fundraiser->id, $data['fundraiser_id'] );
		$this->assertSame( $donor->id, $data['donor_id'] );
	}

	/**
	 * Test that recurring_donation_processed is logged for subscription transactions.
	 */
	public function test_logs_recurring_donation_processed_for_subscription_transaction(): void {
		$donor = $this->create_donor();

		$subscription = new Subscription( [
			'status'          => 'active',
			'donor_id'        => $donor->id,
			'amount'          => 5000,
			'total_amount'    => 5000,
			'frequency'       => 'monthly',
			'payment_gateway' => 'stripe',
		] );
		$subscription->save();

		$transaction = $this->create_pending_transaction( [
			'donor_id'        => $donor->id,
			'amount'          => 5000,
			'subscription_id' => $subscription->id,
		] );
		$transaction->status = 'completed';
		$transaction->save();

		// Should log as recurring_donation_processed, NOT donation_completed.
		$recurring_entries = ActivityLog::query( [ 'event' => 'recurring_donation_processed' ] );
		$this->assertCount( 1, $recurring_entries );

		$data = json_decode( $recurring_entries[0]->data, true );
		$this->assertSame( 5000, $data['amount'] );
		$this->assertSame( 'monthly', $data['frequency'] );
		$this->assertSame( $donor->id, $data['donor_id'] );

		$donation_entries = ActivityLog::query( [ 'event' => 'donation_completed' ] );
		$this->assertCount( 0, $donation_entries );
	}

	/**
	 * Test that an amount change is logged under the matching direction.
	 *
	 * @dataProvider amount_change_provider
	 *
	 * @param int    $old_amount Old amount in minor units.
	 * @param int    $new_amount New amount in minor units.
	 * @param string $event      Expected event name.
	 */
	public function test_logs_subscription_amount_change( int $old_amount, int $new_amount, string $event ): void {
		$donor = $this->create_donor();

		$subscription = new Subscription( [
			'status'          => 'active',
			'donor_id'        => $donor->id,
			'amount'          => $old_amount,
			'total_amount'    => $old_amount,
			'currency'        => 'eur',
			'frequency'       => 'weekly',
			'payment_gateway' => 'stripe',
		] );
		$subscription->save();

		// Fire the hook directly (update_amount calls an external API).
		do_action( 'mission_subscription_amount_changed', $subscription, $old_amount, $new_amount );

		$entries = ActivityLog::query( [ 'event' => $event ] );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'subscription', $entries[0]->object_type );
		$this->assertSame( $subscription->id, $entries[0]->object_id );

		$data = json_decode( $entries[0]->data, true );
		$this->assertSame( $old_amount, $data['old_amount'] );
		$this->assertSame( $new_amount, $data['new_amount'] );
		$this->assertSame( 'eur', $data['currency'] );
		$this->assertSame( 'weekly', $data['frequency'] );
	}

	/**
	 * Amount changes in each direction.
	 *
	 * @return array<string, array{int, int, string}>
	 */
	public function amount_change_provider(): array {
		return [
			'increase' => [ 2500, 5000, 'subscription_amount_increased' ],
			'decrease' => [ 5000, 2500, 'subscription_amount_decreased' ],
		];
	}

	/**
	 * Test that creating a donor is not logged.
	 */
	public function test_donor_creation_is_not_logged(): void {
		$this->create_donor();

		$entries = ActivityLog::query( [ 'object_type' => 'donor' ] );
		$this->assertCount( 0, $entries );
	}

	/**
	 * Test that settings updates are logged with changed keys.
	 */
	public function test_settings_updated_is_logged(): void {
		$settings = new SettingsService();
		$settings->update( [ 'currency' => 'EUR' ] );

		$entries = ActivityLog::query( [ 'event' => 'settings_updated' ] );
		$this->assertCount( 1, $entries );

		$data = json_decode( $entries[0]->data, true );
		$this->assertContains( 'currency', $data['changed_keys'] );
		$this->assertSame( 'system', $entries[0]->category );
	}

	/**
	 * Test that auto-prune removes entries older than 90 days.
	 */
	public function test_auto_prune_removes_entries_older_than_90_days(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'missiondp_activity_log';

		// Create entries with explicit dates.
		$entry_100 = new ActivityLog( [ 'event' => 'test', 'object_type' => 'test', 'object_id' => 100 ] );
		$entry_100->save();

		$entry_95 = new ActivityLog( [ 'event' => 'test', 'object_type' => 'test', 'object_id' => 95 ] );
		$entry_95->save();

		$entry_80 = new ActivityLog( [ 'event' => 'test', 'object_type' => 'test', 'object_id' => 80 ] );
		$entry_80->save();

		$entry_today = new ActivityLog( [ 'event' => 'test', 'object_type' => 'test', 'object_id' => 1 ] );
		$entry_today->save();

		// Backdate entries using raw SQL.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET date_created = DATE_SUB(%s, INTERVAL 100 DAY) WHERE id = %d", current_time( 'mysql', true ), $entry_100->id ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET date_created = DATE_SUB(%s, INTERVAL 95 DAY) WHERE id = %d", current_time( 'mysql', true ), $entry_95->id ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET date_created = DATE_SUB(%s, INTERVAL 80 DAY) WHERE id = %d", current_time( 'mysql', true ), $entry_80->id ) );
		// phpcs:enable

		Plugin::instance()->get_activity_feed_module()->run_prune();

		$remaining = ActivityLog::query( [ 'event' => 'test' ] );
		$this->assertCount( 2, $remaining );

		$remaining_ids = array_map( fn( $e ) => $e->object_id, $remaining );
		$this->assertContains( 80, $remaining_ids );
		$this->assertContains( 1, $remaining_ids );
	}

	/**
	 * Test that the prune retention period is filterable.
	 */
	public function test_prune_retention_is_filterable(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'missiondp_activity_log';

		$entry_50 = new ActivityLog( [ 'event' => 'test', 'object_type' => 'test', 'object_id' => 50 ] );
		$entry_50->save();

		$entry_30 = new ActivityLog( [ 'event' => 'test', 'object_type' => 'test', 'object_id' => 30 ] );
		$entry_30->save();

		$entry_today = new ActivityLog( [ 'event' => 'test', 'object_type' => 'test', 'object_id' => 1 ] );
		$entry_today->save();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET date_created = DATE_SUB(%s, INTERVAL 50 DAY) WHERE id = %d", current_time( 'mysql', true ), $entry_50->id ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET date_created = DATE_SUB(%s, INTERVAL 30 DAY) WHERE id = %d", current_time( 'mysql', true ), $entry_30->id ) );
		// phpcs:enable

		$filter = fn() => 40;
		add_filter( 'mission_activity_log_retention_days', $filter );
		$this->hooks_to_remove[] = [ 'mission_activity_log_retention_days', $filter, 10 ];

		Plugin::instance()->get_activity_feed_module()->run_prune();

		$remaining = ActivityLog::query( [ 'event' => 'test' ] );
		$this->assertCount( 2, $remaining );

		$remaining_ids = array_map( fn( $e ) => $e->object_id, $remaining );
		$this->assertContains( 30, $remaining_ids );
		$this->assertContains( 1, $remaining_ids );
		$this->assertNotContains( 50, $remaining_ids );
	}

	/**
	 * Test that campaign milestone activity entries inherit is_test from the
	 * transaction that triggered them.
	 */
	public function test_campaign_milestone_inherits_is_test_from_transaction(): void {
		$donor    = $this->create_donor();
		$campaign = new Campaign( [
			'title'       => 'Milestone Test',
			'description' => 'Desc',
			'goal_amount' => 10000,
		] );
		$campaign->save();

		// Initialize milestones for the campaign.
		$tracker = new \MissionDP\Campaigns\MilestoneTracker();
		$tracker->on_campaign_created( $campaign );

		// Create a test-mode transaction that crosses 25%.
		$txn = $this->create_pending_transaction( [
			'donor_id'    => $donor->id,
			'campaign_id' => $campaign->id,
			'amount'      => 3000,
			'is_test'     => true,
		] );
		$txn->status = 'completed';
		$txn->save();

		// The milestone activity entry should be marked as a test entry.
		$entries = ActivityLog::query( [ 'event' => 'campaign_milestone_reached' ] );
		$this->assertCount( 1, $entries, 'A campaign_milestone_reached entry should be logged.' );
		$this->assertTrue( $entries[0]->is_test, 'Milestone activity entry should inherit is_test from the triggering transaction.' );
	}

	/**
	 * Test that is_test flag is set correctly on logged events.
	 */
	public function test_test_mode_flag_set_correctly_on_logged_events(): void {
		$donor = $this->create_donor();

		// Test transaction with is_test = true.
		$test_txn = $this->create_pending_transaction( [
			'donor_id' => $donor->id,
			'is_test'  => true,
		] );
		$test_txn->status = 'completed';
		$test_txn->save();

		$test_entries = ActivityLog::query( [ 'event' => 'donation_completed', 'is_test' => true ] );
		$this->assertCount( 1, $test_entries );
		$this->assertTrue( $test_entries[0]->is_test );

		// Live transaction with is_test = false.
		$live_txn = $this->create_pending_transaction( [
			'donor_id' => $donor->id,
			'is_test'  => false,
		] );
		$live_txn->status = 'completed';
		$live_txn->save();

		$live_entries = ActivityLog::query( [ 'event' => 'donation_completed', 'is_test' => false ] );
		$this->assertCount( 1, $live_entries );
		$this->assertFalse( $live_entries[0]->is_test );

		// Subscription with is_test = true.
		$test_sub = new Subscription( [
			'status'          => 'active',
			'donor_id'        => $donor->id,
			'amount'          => 1000,
			'total_amount'    => 1000,
			'frequency'       => 'monthly',
			'payment_gateway' => 'stripe',
			'is_test'         => true,
		] );
		$test_sub->save();

		$sub_entries = ActivityLog::query( [ 'event' => 'subscription_created', 'is_test' => true ] );
		$this->assertCount( 1, $sub_entries );
		$this->assertTrue( $sub_entries[0]->is_test );
	}

	/**
	 * Test that plugin_updated logs the version from the freshly-updated file on
	 * disk, not the MISSIONDP_VERSION constant that was loaded into memory at the
	 * start of the request (which still reflects the previous version during the
	 * upgrader_process_complete hook).
	 */
	public function test_plugin_updated_reads_version_from_disk_not_constant(): void {
		$plugin_file = WP_PLUGIN_DIR . '/' . MISSIONDP_BASENAME;
		$original    = file_get_contents( $plugin_file );

		// Simulate the post-upgrade state by rewriting the Version header on disk
		// to a value that differs from MISSIONDP_VERSION (which is loaded in memory).
		$on_disk_version = '99.99.99';
		$modified        = preg_replace(
			'/^(\s*\*\s*Version:\s*).+$/m',
			'${1}' . $on_disk_version,
			$original,
			1
		);
		file_put_contents( $plugin_file, $modified );

		// Bust the get_plugin_data cache so it re-reads the file.
		wp_clean_plugins_cache( false );

		try {
			$module = Plugin::instance()->get_activity_feed_module();
			$module->on_upgrader_complete(
				new \stdClass(),
				[
					'type'    => 'plugin',
					'action'  => 'update',
					'plugins' => [ MISSIONDP_BASENAME ],
				]
			);
		} finally {
			file_put_contents( $plugin_file, $original );
			wp_clean_plugins_cache( false );
		}

		$entries = ActivityLog::query( [ 'event' => 'plugin_updated' ] );
		$this->assertCount( 1, $entries );

		$data = json_decode( $entries[0]->data, true );
		$this->assertSame( $on_disk_version, $data['new_version'] );
		$this->assertNotSame( MISSIONDP_VERSION, $data['new_version'] );
	}

	/**
	 * Test that plugin_updated does not log when the upgrade was for a different plugin.
	 */
	public function test_plugin_updated_ignores_other_plugins(): void {
		$module = Plugin::instance()->get_activity_feed_module();
		$module->on_upgrader_complete(
			new \stdClass(),
			[
				'type'    => 'plugin',
				'action'  => 'update',
				'plugins' => [ 'some-other-plugin/some-other-plugin.php' ],
			]
		);

		$entries = ActivityLog::query( [ 'event' => 'plugin_updated' ] );
		$this->assertCount( 0, $entries );
	}

	/**
	 * Test outgoing webhook creation is logged with the webhook category.
	 */
	public function test_logs_event_on_outgoing_webhook_created(): void {
		$webhook = new OutgoingWebhook(
			[
				'name'   => 'Feed test hook',
				'url'    => 'https://example.com/feed-hook',
				'events' => [ '*' ],
			]
		);
		$webhook->save();

		$entries = ActivityLog::query( [ 'event' => 'outgoing_webhook_created' ] );
		$this->assertCount( 1, $entries );

		$entry = $entries[0];
		$this->assertSame( 'webhook', $entry->object_type );
		$this->assertSame( $webhook->id, $entry->object_id );
		$this->assertSame( 'webhook', $entry->category );

		$data = json_decode( $entry->data, true );
		$this->assertSame( 'Feed test hook', $data['name'] );
		$this->assertSame( 'https://example.com/feed-hook', $data['url'] );
		$this->assertSame( wp_get_current_user()->display_name, $data['actor_name'] );
	}

	/**
	 * Test outgoing webhook deletion is logged.
	 */
	public function test_logs_event_on_outgoing_webhook_deleted(): void {
		$webhook = new OutgoingWebhook(
			[
				'name'   => 'Doomed hook',
				'url'    => 'https://example.com/doomed',
				'events' => [ '*' ],
			]
		);
		$webhook->save();
		$id = $webhook->id;

		$webhook->delete();

		$entries = ActivityLog::query( [ 'event' => 'outgoing_webhook_deleted' ] );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'webhook', $entries[0]->object_type );
		$this->assertSame( $id, $entries[0]->object_id );

		$data = json_decode( $entries[0]->data, true );
		$this->assertSame( 'Doomed hook', $data['name'] );
		$this->assertSame( wp_get_current_user()->display_name, $data['actor_name'] );
	}

	/**
	 * Test webhook auto-pause is logged as a warning.
	 */
	public function test_logs_warning_on_outgoing_webhook_auto_paused(): void {
		$webhook = new OutgoingWebhook(
			[
				'name'          => 'Failing hook',
				'url'           => 'https://example.com/failing',
				'events'        => [ '*' ],
				'failure_count' => 20,
				'failing_since' => gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ),
			]
		);
		$webhook->save();

		do_action( 'mission_outgoing_webhook_auto_paused', $webhook );

		$entries = ActivityLog::query( [ 'event' => 'outgoing_webhook_auto_paused' ] );
		$this->assertCount( 1, $entries );

		$entry = $entries[0];
		$this->assertSame( 'webhook', $entry->object_type );
		$this->assertSame( $webhook->id, $entry->object_id );
		$this->assertSame( 'warning', $entry->level );
		$this->assertSame( 'webhook', $entry->category );

		$data = json_decode( $entry->data, true );
		$this->assertSame( 20, $data['failure_count'] );
	}

	/**
	 * Test that a subscription Mission API failure is logged via the action.
	 */
	public function test_logs_subscription_api_call_failed(): void {
		$donor = $this->create_donor();

		$subscription = new Subscription( [
			'status'          => 'active',
			'donor_id'        => $donor->id,
			'amount'          => 2500,
			'total_amount'    => 2500,
			'frequency'       => 'monthly',
			'payment_gateway' => 'stripe',
			'is_test'         => true,
		] );
		$subscription->save();

		do_action(
			'mission_subscription_api_call_failed',
			$subscription,
			'/subscription/cancel',
			'http_error',
			[
				'status' => 500,
				'body'   => 'Server error',
			]
		);

		$entries = ActivityLog::query( [ 'event' => 'subscription_api_call_failed' ] );
		$this->assertCount( 1, $entries );

		$entry = $entries[0];
		$this->assertSame( 'subscription', $entry->object_type );
		$this->assertSame( $subscription->id, $entry->object_id );
		$this->assertSame( 'error', $entry->level );
		$this->assertSame( 'subscription', $entry->category );
		$this->assertTrue( $entry->is_test );

		$data = json_decode( $entry->data, true );
		$this->assertSame( '/subscription/cancel', $data['endpoint'] );
		$this->assertSame( 'http_error', $data['reason'] );
		$this->assertSame( 500, $data['status'] );
	}

	/**
	 * Test that a refund Mission API failure is logged via the action.
	 */
	public function test_logs_refund_api_call_failed(): void {
		$transaction = $this->create_pending_transaction( [ 'is_test' => true ] );

		do_action(
			'mission_refund_api_call_failed',
			$transaction,
			'wp_error',
			[ 'error' => 'Could not connect' ]
		);

		$entries = ActivityLog::query( [ 'event' => 'refund_api_call_failed' ] );
		$this->assertCount( 1, $entries );

		$entry = $entries[0];
		$this->assertSame( 'transaction', $entry->object_type );
		$this->assertSame( $transaction->id, $entry->object_id );
		$this->assertSame( 'error', $entry->level );
		$this->assertSame( 'payment', $entry->category );
		$this->assertTrue( $entry->is_test );

		$data = json_decode( $entry->data, true );
		$this->assertSame( 'wp_error', $data['reason'] );
		$this->assertSame( 'Could not connect', $data['error'] );
	}

	/**
	 * Test that campaign_ended is logged when a campaign transitions to ended,
	 * and not for other transitions.
	 */
	public function test_logs_campaign_ended_on_status_change(): void {
		$campaign = new Campaign( [ 'title' => 'Ending Campaign', 'description' => 'Desc' ] );
		$campaign->save();

		do_action( 'mission_campaign_status_changed', $campaign, 'scheduled', 'active', 'start_date_reached' );
		$this->assertCount( 0, ActivityLog::query( [ 'event' => 'campaign_ended' ] ) );

		do_action( 'mission_campaign_status_changed', $campaign, 'active', 'ended', 'end_date_reached' );

		$entries = ActivityLog::query( [ 'event' => 'campaign_ended' ] );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'campaign', $entries[0]->object_type );
		$this->assertSame( $campaign->id, $entries[0]->object_id );

		$data = json_decode( $entries[0]->data, true );
		$this->assertSame( 'Ending Campaign', $data['title'] );
		$this->assertSame( $campaign->id, $data['campaign_id'] );
	}

	/**
	 * Test that a completed import is logged with the importer's name resolved
	 * from the job's user ID.
	 */
	public function test_logs_import_completed(): void {
		$job = new ImportJob( [
			'job_id'             => 'test-job-123',
			'user_id'            => $this->admin_id,
			'type'               => 'donors',
			'duplicate_strategy' => 'skip',
			'imported'           => 10,
			'skipped'            => 2,
			'updated'            => 0,
			'errors'             => 1,
		] );

		do_action( 'mission_import_completed', $job );

		$entries = ActivityLog::query( [ 'event' => 'data_imported' ] );
		$this->assertCount( 1, $entries );

		$entry = $entries[0];
		$this->assertSame( 'donors', $entry->object_type );
		$this->assertSame( 'warning', $entry->level );

		$data = json_decode( $entry->data, true );
		$this->assertSame( 10, $data['imported'] );
		$this->assertSame( 2, $data['skipped'] );
		$this->assertSame( 1, $data['errors'] );
		$this->assertSame( 'test-job-123', $data['job_id'] );

		$user = get_userdata( $this->admin_id );
		$this->assertSame( $user->display_name ?: $user->user_login, $data['actor_name'] );
	}

	/**
	 * Test that an import that wrote nothing is not logged.
	 */
	public function test_skips_import_completed_with_no_writes(): void {
		$job = new ImportJob( [
			'job_id'             => 'test-job-456',
			'user_id'            => $this->admin_id,
			'type'               => 'donors',
			'duplicate_strategy' => 'update',
			'imported'           => 0,
			'skipped'            => 5,
			'updated'            => 0,
			'errors'             => 0,
		] );

		do_action( 'mission_import_completed', $job );

		$this->assertCount( 0, ActivityLog::query( [ 'event' => 'data_imported' ] ) );
	}

	/**
	 * Test that a data export is logged via the action.
	 */
	public function test_logs_data_exported(): void {
		do_action( 'mission_data_exported', 'donors', 'csv', 42 );

		$entries = ActivityLog::query( [ 'event' => 'data_exported' ] );
		$this->assertCount( 1, $entries );

		$entry = $entries[0];
		$this->assertSame( 'settings', $entry->object_type );

		$data = json_decode( $entry->data, true );
		$this->assertSame( 'donors', $data['type'] );
		$this->assertSame( 'csv', $data['format'] );
		$this->assertSame( 42, $data['count'] );
	}

	/**
	 * A bulk send of statements is logged once, with its size.
	 */
	public function test_logs_statements_sent(): void {
		do_action( 'mission_statements_sent', 2025, 243 );

		$entries = ActivityLog::query( [ 'event' => 'statements_sent' ] );
		$this->assertCount( 1, $entries );
		$this->assertSame( [ 'year' => 2025, 'count' => 243 ], json_decode( $entries[0]->data, true ) );
	}

	/**
	 * Test that a cleanup operation is logged under its operation name.
	 */
	public function test_logs_cleanup_performed(): void {
		do_action( 'mission_cleanup_performed', 'test_transactions_deleted', [ 'count' => 7 ] );

		$entries = ActivityLog::query( [ 'event' => 'test_transactions_deleted' ] );
		$this->assertCount( 1, $entries );

		$entry = $entries[0];
		$this->assertSame( 'settings', $entry->object_type );
		$this->assertSame( 0, $entry->object_id );

		$data = json_decode( $entry->data, true );
		$this->assertSame( 7, $data['count'] );
	}

	/**
	 * Test that suppressed donor auth email failures are logged without the
	 * attempted email address.
	 */
	public function test_logs_suppressed_donor_auth_emails_without_address(): void {
		do_action( 'mission_donor_activation_email_suppressed', 'probe@example.com', 'No donor found' );
		do_action( 'mission_donor_password_reset_email_suppressed', 'probe@example.com', 'No account found' );

		foreach ( [
			'donor_send_activation_suppressed'  => 'No donor found',
			'donor_forgot_password_suppressed'  => 'No account found',
		] as $event => $error ) {
			$entries = ActivityLog::query( [ 'event' => $event ] );
			$this->assertCount( 1, $entries, $event );

			$entry = $entries[0];
			$this->assertSame( 'donor', $entry->object_type );
			$this->assertSame( 'warning', $entry->level );
			$this->assertSame( 'email', $entry->category );

			$data = json_decode( $entry->data, true );
			$this->assertSame( [ 'error' => $error ], $data );
			$this->assertStringNotContainsString( 'probe@example.com', $entry->data );
		}
	}
}
