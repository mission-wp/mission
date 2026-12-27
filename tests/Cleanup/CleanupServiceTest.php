<?php
/**
 * Tests for the CleanupService test-data deletes.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Cleanup;

use MissionDP\Cleanup\CleanupService;
use MissionDP\Database\DatabaseModule;
use MissionDP\Models\ActivityLog;
use MissionDP\Models\Donor;
use MissionDP\Models\Fundraiser;
use MissionDP\Models\Note;
use MissionDP\Models\Subscription;
use MissionDP\Models\Transaction;
use MissionDP\Models\TransactionHistory;
use MissionDP\Models\Tribute;
use MissionDP\Models\WebhookDelivery;
use MissionDP\Settings\SettingsService;
use WP_UnitTestCase;

/**
 * CleanupService test class.
 *
 * Covers the cascade deletes behind Tools > Cleanup: test rows (and their
 * meta/tributes) must be removed while live rows survive untouched.
 */
class CleanupServiceTest extends WP_UnitTestCase {

	/**
	 * Service under test.
	 */
	private CleanupService $cleanup;

	/**
	 * Create tables once before any tests run.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		DatabaseModule::create_tables();
		self::empty_tables();
	}

	/**
	 * Set up the service.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->cleanup = new CleanupService( new SettingsService() );
	}

	/**
	 * Clean up plugin tables after each test.
	 */
	public function tear_down(): void {
		self::empty_tables();

		parent::tear_down();
	}

	/**
	 * Empty the plugin tables. Also run before the class, because meta left by
	 * the browser specs (same database) can match newly created IDs.
	 */
	private static function empty_tables(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( [ 'transactionmeta', 'transactions', 'tributes', 'transaction_history', 'subscriptionmeta', 'subscriptions', 'donormeta', 'donors', 'fundraisers', 'notes', 'webhook_deliveries', 'activity_log' ] as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_{$table}" );
		}
		// phpcs:enable
	}

	/**
	 * Create a donor with a saved meta row.
	 *
	 * @param string $tag Unique tag for the email.
	 * @return Donor
	 */
	private function create_donor( string $tag ): Donor {
		$donor = new Donor(
			[
				'email'      => "cleanup.{$tag}@example.com",
				'first_name' => 'Cleanup',
				'last_name'  => $tag,
			]
		);
		$donor->save();
		$donor->update_meta( 'probe_key', $tag );

		return $donor;
	}

	/**
	 * Create a completed transaction with meta and a tribute.
	 *
	 * @param Donor $donor   Donor.
	 * @param bool  $is_test Test mode flag.
	 * @return Transaction
	 */
	private function create_transaction( Donor $donor, bool $is_test ): Transaction {
		$transaction = new Transaction(
			[
				'status'         => 'completed',
				'donor_id'       => $donor->id,
				'amount'         => 1000,
				'total_amount'   => 1000,
				'is_test'        => $is_test,
				'date_completed' => current_time( 'mysql', true ),
			]
		);
		$transaction->save();
		$transaction->update_meta( 'donor_comment', 'A comment' );

		$tribute = new Tribute(
			[
				'transaction_id' => $transaction->id,
				'tribute_type'   => 'in_honor',
				'honoree_name'   => 'Honoree',
			]
		);
		$tribute->save();

		return $transaction;
	}

	/**
	 * Create an active subscription.
	 *
	 * @param Donor $donor   Donor.
	 * @param bool  $is_test Test mode flag.
	 * @return Subscription
	 */
	private function create_subscription( Donor $donor, bool $is_test ): Subscription {
		$subscription = new Subscription(
			[
				'status'       => 'active',
				'donor_id'     => $donor->id,
				'amount'       => 500,
				'total_amount' => 500,
				'frequency'    => 'monthly',
				'is_test'      => $is_test,
			]
		);
		$subscription->save();

		return $subscription;
	}

	/**
	 * Count the rows belonging to an object in one of the plugin tables.
	 *
	 * @param string $table  Table suffix (e.g. 'transactionmeta').
	 * @param string $column Object ID column name.
	 * @param int    $id     Object ID.
	 * @return int
	 */
	private function count_rows( string $table, string $column, int $id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i = %d', $wpdb->prefix . 'missiondp_' . $table, $column, $id )
		);
	}

	/**
	 * Test delete_test_transactions removes test rows and everything attached to them, keeps live ones.
	 */
	public function test_delete_test_transactions_cascades_and_keeps_live_rows(): void {
		$donor    = $this->create_donor( 'txn' );
		$live_txn = $this->create_transaction( $donor, false );
		$test_txn = $this->create_transaction( $donor, true );

		foreach ( [ $live_txn, $test_txn ] as $transaction ) {
			( new Note( [ 'object_type' => 'transaction', 'object_id' => $transaction->id, 'content' => 'A note' ] ) )->save();
			( new TransactionHistory( [ 'transaction_id' => $transaction->id, 'event_type' => 'probe' ] ) )->save();
		}
		// A donor note whose donor ID happens to equal the test transaction's ID.
		( new Note( [ 'object_type' => 'donor', 'object_id' => $test_txn->id, 'content' => 'Unrelated' ] ) )->save();

		$this->cleanup->delete_test_transactions();

		$this->assertCount( 1, Note::query( [ 'object_type' => 'transaction', 'object_id' => $live_txn->id ] ) );
		$this->assertCount( 0, Note::query( [ 'object_type' => 'transaction', 'object_id' => $test_txn->id ] ) );
		$this->assertCount( 1, Note::query( [ 'object_type' => 'donor', 'object_id' => $test_txn->id ] ) );
		$this->assertGreaterThan( 0, $this->count_rows( 'transaction_history', 'transaction_id', $live_txn->id ) );
		$this->assertSame( 0, $this->count_rows( 'transaction_history', 'transaction_id', $test_txn->id ) );

		$this->assertNotNull( Transaction::find( $live_txn->id ) );
		$this->assertNull( Transaction::find( $test_txn->id ) );

		$this->assertSame( 1, $this->count_rows( 'transactionmeta', 'missiondp_transaction_id', $live_txn->id ) );
		$this->assertSame( 0, $this->count_rows( 'transactionmeta', 'missiondp_transaction_id', $test_txn->id ) );

		$this->assertNotNull( Tribute::find_by_transaction_id( $live_txn->id ) );
		$this->assertNull( Tribute::find_by_transaction_id( $test_txn->id ) );
	}

	/**
	 * Test delete_test_transactions resets donor and fundraiser test totals but keeps live ones.
	 */
	public function test_delete_test_transactions_resets_only_test_totals(): void {
		$donor      = $this->create_donor( 'p2p' );
		$fundraiser = new Fundraiser(
			[
				'campaign_id' => 1,
				'donor_id'    => $donor->id,
			]
		);
		$fundraiser->save();

		// One live and one test donation, completed through the lifecycle so
		// the fundraiser aggregates recompute.
		foreach ( [ false, true ] as $is_test ) {
			$transaction = new Transaction(
				[
					'status'        => 'pending',
					'donor_id'      => $donor->id,
					'fundraiser_id' => $fundraiser->id,
					'amount'        => $is_test ? 2000 : 3000,
					'is_test'       => $is_test,
				]
			);
			$transaction->save();
			$transaction->status = 'completed';
			$transaction->save();
		}

		$this->assertSame( 2000, Fundraiser::find( $fundraiser->id )->test_total_raised );
		$this->assertSame( 2000, $donor->fresh()->test_total_donated );

		$this->cleanup->delete_test_transactions();

		$fresh = Fundraiser::find( $fundraiser->id );

		$this->assertSame( 0, $fresh->test_total_raised );
		$this->assertSame( 0, $fresh->test_transaction_count );
		$this->assertSame( 0, $fresh->test_donor_count );
		$this->assertSame( 3000, $fresh->total_raised );

		$fresh_donor = $donor->fresh();
		$this->assertSame( 0, $fresh_donor->test_total_donated );
		$this->assertSame( 0, $fresh_donor->test_transaction_count );
		$this->assertSame( 3000, $fresh_donor->total_donated );
	}

	/**
	 * Test delete_test_donors removes test-only donors and their meta, keeps donors with live history.
	 */
	public function test_delete_test_donors_cascades_and_keeps_live_donors(): void {
		$live_donor = $this->create_donor( 'live' );
		$test_donor = $this->create_donor( 'test-only' );
		$this->create_transaction( $live_donor, false );
		$this->create_transaction( $live_donor, true );
		$this->create_transaction( $test_donor, true );

		$this->cleanup->delete_test_donors();

		$this->assertNotNull( Donor::find( $live_donor->id ) );
		$this->assertNull( Donor::find( $test_donor->id ) );

		$this->assertSame( 1, $this->count_rows( 'donormeta', 'missiondp_donor_id', $live_donor->id ) );
		$this->assertSame( 0, $this->count_rows( 'donormeta', 'missiondp_donor_id', $test_donor->id ) );
	}

	/**
	 * Test delete_test_donors never touches real donors who have no completed
	 * live donation: imported contacts, refunded and pending donors, and
	 * recurring donors awaiting their first charge.
	 */
	public function test_delete_test_donors_keeps_real_donors_without_completed_donations(): void {
		$imported = $this->create_donor( 'imported' );

		$refunded            = $this->create_donor( 'refunded' );
		$transaction         = $this->create_transaction( $refunded, false );
		$transaction->status = 'refunded';
		$transaction->save();

		// A live attempt that never completed still marks a real person, even
		// when the same email was also used for a test donation.
		$pending = $this->create_donor( 'pending' );
		$this->create_transaction( $pending, true );
		( new Transaction(
			[
				'status'   => 'pending',
				'donor_id' => $pending->id,
				'amount'   => 1000,
				'is_test'  => false,
			]
		) )->save();

		$subscriber = $this->create_donor( 'subscriber' );
		$this->create_transaction( $subscriber, true );
		$this->create_subscription( $subscriber, false );

		$this->assertSame( 0, $this->cleanup->get_stats()['test_donor_count'] );
		$this->assertSame( 0, $this->cleanup->delete_test_donors()['deleted'] );

		foreach ( [ $imported, $refunded, $pending, $subscriber ] as $donor ) {
			$this->assertNotNull( Donor::find( $donor->id ), "{$donor->email} should survive." );
		}
	}

	/**
	 * Test the donor count shown in the panel is the number that gets deleted.
	 */
	public function test_delete_test_donors_matches_the_count_shown(): void {
		$this->create_transaction( $this->create_donor( 'counted' ), true );
		$this->create_subscription( $this->create_donor( 'counted-sub' ), true );
		$this->create_donor( 'imported' );

		$this->assertSame( 2, $this->cleanup->get_stats()['test_donor_count'] );
		$this->assertSame( 2, $this->cleanup->delete_test_donors()['deleted'] );
	}

	/**
	 * Test test-only donors can still be deleted once their test transactions
	 * and subscriptions are gone (the panel lists those actions first).
	 */
	public function test_test_only_donors_stay_deletable_after_their_test_rows_are_deleted(): void {
		$imported   = $this->create_donor( 'imported' );
		$donated    = $this->create_donor( 'donated' );
		$subscribed = $this->create_donor( 'subscribed' );
		$this->create_transaction( $donated, true );
		$this->create_subscription( $subscribed, true );

		$this->cleanup->delete_test_transactions();
		$this->cleanup->delete_test_subscriptions();

		$this->assertSame( 2, $this->cleanup->get_stats()['test_donor_count'] );
		$this->assertSame( 2, $this->cleanup->delete_test_donors()['deleted'] );
		$this->assertNotNull( Donor::find( $imported->id ) );
	}

	/**
	 * Test "delete all test data" removes test-only donors and keeps real ones.
	 */
	public function test_delete_all_test_data_keeps_real_donors(): void {
		$imported   = $this->create_donor( 'imported' );
		$donated    = $this->create_donor( 'donated' );
		$subscribed = $this->create_donor( 'subscribed' );
		$this->create_transaction( $donated, true );
		$this->create_subscription( $subscribed, true );

		$result = $this->cleanup->delete_all_test_data();

		$this->assertSame(
			[
				'transactions'  => 1,
				'donors'        => 2,
				'subscriptions' => 1,
			],
			$result
		);
		$this->assertNotNull( Donor::find( $imported->id ) );
		$this->assertNull( Donor::find( $donated->id ) );
		$this->assertNull( Donor::find( $subscribed->id ) );
	}

	/**
	 * Test delete_test_donors keeps fundraiser owners and account holders even
	 * when all of their donations are test ones (a P2P registrant awaiting
	 * their first live donation must survive the cleanup).
	 */
	public function test_delete_test_donors_keeps_fundraiser_owners_and_account_holders(): void {
		$fundraiser_donor = $this->create_donor( 'fundraiser-owner' );
		$account_donor    = $this->create_donor( 'account-holder' );
		$test_donor       = $this->create_donor( 'deletable' );

		foreach ( [ $fundraiser_donor, $account_donor, $test_donor ] as $donor ) {
			$this->create_transaction( $donor, true );
		}

		$fundraiser = new Fundraiser(
			[
				'campaign_id' => 1,
				'donor_id'    => $fundraiser_donor->id,
			]
		);
		$fundraiser->save();

		$account_donor->user_id = self::factory()->user->create();
		$account_donor->save();

		$this->cleanup->delete_test_donors();

		$this->assertNotNull( Donor::find( $fundraiser_donor->id ) );
		$this->assertNotNull( Fundraiser::find( $fundraiser->id ) );
		$this->assertNotNull( Donor::find( $account_donor->id ) );
		$this->assertNull( Donor::find( $test_donor->id ) );
	}

	/**
	 * Test delete_test_subscriptions removes test subscriptions and their meta, keeps live ones.
	 */
	public function test_delete_test_subscriptions_cascades_and_keeps_live_rows(): void {
		$donor = $this->create_donor( 'sub' );

		$make_subscription = function ( bool $is_test ) use ( $donor ): Subscription {
			$subscription = new Subscription(
				[
					'status'       => 'active',
					'donor_id'     => $donor->id,
					'amount'       => 500,
					'total_amount' => 500,
					'frequency'    => 'monthly',
					'is_test'      => $is_test,
				]
			);
			$subscription->save();
			$subscription->update_meta( 'probe_key', $is_test ? 'test' : 'live' );

			return $subscription;
		};

		$live_sub = $make_subscription( false );
		$test_sub = $make_subscription( true );

		$this->cleanup->delete_test_subscriptions();

		$this->assertNotNull( Subscription::find( $live_sub->id ) );
		$this->assertNull( Subscription::find( $test_sub->id ) );

		$this->assertSame( 1, $this->count_rows( 'subscriptionmeta', 'missiondp_subscription_id', $live_sub->id ) );
		$this->assertSame( 0, $this->count_rows( 'subscriptionmeta', 'missiondp_subscription_id', $test_sub->id ) );
	}

	/**
	 * Test delete_all_data removes campaign, fundraiser, and team shell posts
	 * (with their meta) and the P2P upload markers, matching uninstall.php.
	 */
	public function test_delete_all_data_removes_shell_posts_and_upload_markers(): void {
		$post_ids = [];

		foreach ( [ 'missiondp_campaign', 'missiondp_fundraiser', 'missiondp_team' ] as $post_type ) {
			$post_ids[ $post_type ] = self::factory()->post->create(
				[
					'post_type'   => $post_type,
					'post_status' => 'publish',
				]
			);
			update_post_meta( $post_ids[ $post_type ], 'probe_key', 'probe' );
		}

		$attachment_id = self::factory()->attachment->create();
		update_post_meta( $attachment_id, '_missiondp_p2p_upload', 1 );

		$this->cleanup->delete_all_data();

		foreach ( $post_ids as $post_type => $post_id ) {
			$this->assertNull( get_post( $post_id ), "{$post_type} shell post should be deleted." );
			$this->assertSame( '', get_post_meta( $post_id, 'probe_key', true ) );
		}

		$this->assertSame( '', get_post_meta( $attachment_id, '_missiondp_p2p_upload', true ) );

		// The TRUNCATEs in delete_all_data() commit the test transaction, so
		// the attachment post won't roll back; remove it explicitly.
		wp_delete_post( $attachment_id, true );
	}

	/**
	 * Create a webhook delivery row.
	 *
	 * @param string $event_id Unique event ID.
	 * @return WebhookDelivery
	 */
	private function create_webhook_delivery( string $event_id ): WebhookDelivery {
		$delivery = new WebhookDelivery(
			[
				'webhook_id' => 1,
				'event'      => 'donation.completed',
				'event_id'   => $event_id,
				'url'        => 'https://example.com/hook',
			]
		);
		$delivery->save();

		return $delivery;
	}

	/**
	 * Test get_stats reports the webhook delivery count.
	 */
	public function test_get_stats_includes_webhook_delivery_count(): void {
		$this->create_webhook_delivery( 'evt_stats1' );
		$this->create_webhook_delivery( 'evt_stats2' );

		$stats = $this->cleanup->get_stats();

		$this->assertSame( 2, $stats['webhook_delivery_count'] );
	}

	/**
	 * Test clear_webhook_deliveries truncates the table and reports the count.
	 */
	public function test_clear_webhook_deliveries_truncates_and_reports_count(): void {
		$this->create_webhook_delivery( 'evt_clear1' );
		$this->create_webhook_delivery( 'evt_clear2' );
		$this->create_webhook_delivery( 'evt_clear3' );

		$result = $this->cleanup->clear_webhook_deliveries();

		$this->assertSame( [ 'deleted' => 3 ], $result );
		$this->assertSame( 0, WebhookDelivery::count() );
	}

	/**
	 * Test clear_activity_log truncates the table and the audit entry recording
	 * the wipe survives it (it is logged after the truncate).
	 */
	public function test_clear_activity_log_audit_entry_survives(): void {
		global $wpdb;

		// Earlier tests can leak committed rows into this table: TRUNCATE is DDL,
		// so it commits any audit row inserted in the same test before the
		// framework's rollback. Start from a known-empty state.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_activity_log" );

		$existing = new ActivityLog( [
			'event'       => 'donation_completed',
			'object_type' => 'transaction',
			'object_id'   => 1,
		] );
		$existing->save();

		$result = $this->cleanup->clear_activity_log();

		$this->assertSame( [ 'deleted' => 1 ], $result );
		$this->assertCount( 0, ActivityLog::query( [ 'event' => 'donation_completed' ] ) );

		$audit = ActivityLog::query( [ 'event' => 'activity_log_cleared' ] );
		$this->assertCount( 1, $audit );
		$this->assertSame( 1, json_decode( $audit[0]->data, true )['entries_deleted'] );
	}
}
