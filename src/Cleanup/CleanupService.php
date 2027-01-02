<?php
/**
 * Cleanup service — handles cache clearing, test data removal, and resets.
 *
 * @package MissionDP
 */

namespace MissionDP\Cleanup;

use MissionDP\Campaigns\CampaignPostType;
use MissionDP\Database\DataStore\CampaignDataStore;
use MissionDP\Database\DataStore\FundraiserDataStore;
use MissionDP\Database\Schema;
use MissionDP\Models\Fundraiser;
use MissionDP\Models\Team;
use MissionDP\P2P\FundraiserImageUploader;
use MissionDP\Settings\SettingsService;
use MissionDP\Statements\StatementRunState;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom-table layer; direct $wpdb is required. Identifiers use %i and values use %s/%d throughout.

/**
 * Central cleanup coordinator.
 */
class CleanupService {

	/**
	 * Donor meta key marking a test-only donor whose test rows were deleted.
	 *
	 * @var string
	 */
	private const TEST_ONLY_META_KEY = '_test_only';

	/**
	 * Constructor.
	 *
	 * @param SettingsService $settings Settings service.
	 */
	public function __construct(
		private SettingsService $settings,
	) {}

	// ------------------------------------------------------------------
	// Stats
	// ------------------------------------------------------------------

	/**
	 * Get counts and sizes for the cleanup UI.
	 *
	 * @return array<string, int>
	 */
	public function get_stats(): array {
		global $wpdb;

		$prefix = $wpdb->prefix . 'missiondp_';

		$activity_log_count = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i', $prefix . 'activity_log' )
		);

		$log_dir         = $this->get_log_dir();
		$log_files_size  = 0;
		$log_files_count = 0;

		if ( $log_dir && is_dir( $log_dir ) ) {
			$files = glob( $log_dir . '*.log' );
			if ( $files ) {
				$log_files_count = count( $files );
				foreach ( $files as $file ) {
					$log_files_size += filesize( $file );
				}
			}
		}

		$test_transaction_count = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE is_test = 1', $prefix . 'transactions' )
		);

		$test_subscription_count = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE is_test = 1', $prefix . 'subscriptions' )
		);

		$test_donor_count = count( $this->get_test_only_donor_ids() );

		$webhook_delivery_count = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i', $prefix . 'webhook_deliveries' )
		);

		return [
			'activity_log_count'      => $activity_log_count,
			'webhook_delivery_count'  => $webhook_delivery_count,
			'log_files_size'          => $log_files_size,
			'log_files_count'         => $log_files_count,
			'test_transaction_count'  => $test_transaction_count,
			'test_donor_count'        => $test_donor_count,
			'test_subscription_count' => $test_subscription_count,
		];
	}

	// ------------------------------------------------------------------
	// Cache clearing (safe)
	// ------------------------------------------------------------------

	/**
	 * Clear dashboard-related transients.
	 *
	 * @return array{cleared: true}
	 */
	public function clear_dashboard_cache(): array {
		$this->delete_transients_like( 'missiondp_dashboard_%' );
		$this->delete_transients_like( 'missiondp_report_%' );
		$this->delete_transients_like( 'missiondp_stats_%' );

		wp_cache_flush();

		return [ 'cleared' => true ];
	}

	/**
	 * Clear email template transients.
	 *
	 * @return array{cleared: true}
	 */
	public function clear_email_template_cache(): array {
		$this->delete_transients_like( 'missiondp_email_%' );

		return [ 'cleared' => true ];
	}

	/**
	 * Clear Stripe sync transients.
	 *
	 * @return array{cleared: true}
	 */
	public function clear_stripe_sync_cache(): array {
		$this->delete_transients_like( 'missiondp_stripe_%' );

		return [ 'cleared' => true ];
	}

	// ------------------------------------------------------------------
	// Logs & History
	// ------------------------------------------------------------------

	/**
	 * Clear all activity log entries.
	 *
	 * @return array{deleted: int}
	 */
	public function clear_activity_log(): array {
		global $wpdb;

		$table = $wpdb->prefix . 'missiondp_activity_log';

		$count = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table )
		);

		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );

		// Announce after the truncate so the audit entry survives the wipe.
		$this->announce_cleanup( 'activity_log_cleared', [ 'entries_deleted' => $count ] );

		return [ 'deleted' => $count ];
	}

	/**
	 * Clear all webhook delivery records.
	 *
	 * @return array{deleted: int}
	 */
	public function clear_webhook_deliveries(): array {
		global $wpdb;

		$table = $wpdb->prefix . 'missiondp_webhook_deliveries';

		$count = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table )
		);

		$this->announce_cleanup( 'webhook_deliveries_cleared', [ 'entries_deleted' => $count ] );

		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );

		return [ 'deleted' => $count ];
	}

	/**
	 * Delete all log files from the logs directory.
	 *
	 * @return array{deleted_files: int, freed_bytes: int}
	 */
	public function delete_log_files(): array {
		$log_dir     = $this->get_log_dir();
		$deleted     = 0;
		$freed_bytes = 0;

		if ( $log_dir && is_dir( $log_dir ) ) {
			$files = glob( $log_dir . '*.log' );
			if ( $files ) {
				foreach ( $files as $file ) {
					$size = filesize( $file );
					if ( wp_delete_file( $file ) || ! file_exists( $file ) ) {
						++$deleted;
						$freed_bytes += $size;
					}
				}
			}
		}

		$this->announce_cleanup(
			'log_files_deleted',
			[
				'files_deleted' => $deleted,
				'bytes_freed'   => $freed_bytes,
			]
		);

		return [
			'deleted_files' => $deleted,
			'freed_bytes'   => $freed_bytes,
		];
	}

	// ------------------------------------------------------------------
	// Test data
	// ------------------------------------------------------------------

	/**
	 * Delete all test transactions and cascade to related data.
	 *
	 * @return array{deleted: int}
	 */
	public function delete_test_transactions(): array {
		global $wpdb;

		$prefix = $wpdb->prefix . 'missiondp_';

		$ids = $wpdb->get_col(
			$wpdb->prepare( 'SELECT id FROM %i WHERE is_test = 1', $prefix . 'transactions' )
		);

		$count = count( $ids );

		if ( $count > 0 ) {
			$this->mark_test_only_donors();

			$ids          = array_map( 'intval', $ids );
			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$meta_sql     = "DELETE FROM %i WHERE missiondp_transaction_id IN ( {$placeholders} )";
			$by_txn_sql   = "DELETE FROM %i WHERE transaction_id IN ( {$placeholders} )";
			$notes_sql    = "DELETE FROM %i WHERE object_type = %s AND object_id IN ( {$placeholders} )";

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table via %i, ids via %d placeholders built from a counted array.
			$wpdb->query( $wpdb->prepare( $meta_sql, array_merge( [ $prefix . 'transactionmeta' ], $ids ) ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table via %i, ids via %d placeholders built from a counted array.
			$wpdb->query( $wpdb->prepare( $by_txn_sql, array_merge( [ $prefix . 'transaction_history' ], $ids ) ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table via %i, ids via %d placeholders built from a counted array.
			$wpdb->query( $wpdb->prepare( $notes_sql, array_merge( [ $prefix . 'notes', 'transaction' ], $ids ) ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table via %i, ids via %d placeholders built from a counted array.
			$wpdb->query( $wpdb->prepare( $by_txn_sql, array_merge( [ $prefix . 'tributes' ], $ids ) ) );

			$wpdb->query(
				$wpdb->prepare( 'DELETE FROM %i WHERE is_test = 1', $prefix . 'transactions' )
			);

			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET
						test_total_donated = 0,
						test_total_tip = 0,
						test_transaction_count = 0,
						test_first_transaction = NULL,
						test_last_transaction = NULL',
					$prefix . 'donors'
				)
			);

			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET
						test_total_raised = 0,
						test_donor_count = 0,
						test_transaction_count = 0',
					$prefix . 'campaigns'
				)
			);

			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET
						test_total_raised = 0,
						test_donor_count = 0,
						test_transaction_count = 0',
					$prefix . 'fundraisers'
				)
			);

			// The bulk UPDATEs bypass the DataStores, so drop their row memos.
			wp_cache_flush_group( CampaignDataStore::CACHE_GROUP );
			wp_cache_flush_group( FundraiserDataStore::CACHE_GROUP );
		}

		$this->announce_cleanup( 'test_transactions_deleted', [ 'count' => $count ] );

		return [ 'deleted' => $count ];
	}

	/**
	 * Get the IDs of donors known only from test mode.
	 *
	 * Having no donations is not enough: imported, refunded and pending donors
	 * have none either. A donor needs test activity (or the marker left when it
	 * was deleted) and no live transaction or subscription in any status. Donors
	 * who own a fundraiser page or have a linked WordPress account are live
	 * registrations, so they are excluded too.
	 *
	 * @return int[]
	 */
	private function get_test_only_donor_ids(): array {
		global $wpdb;

		$prefix = $wpdb->prefix . 'missiondp_';

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT d.id FROM %i d
				 WHERE ( d.user_id IS NULL OR d.user_id = 0 )
				 AND (
					EXISTS ( SELECT 1 FROM %i t WHERE t.donor_id = d.id AND t.is_test = 1 )
					OR EXISTS ( SELECT 1 FROM %i s WHERE s.donor_id = d.id AND s.is_test = 1 )
					OR EXISTS ( SELECT 1 FROM %i m WHERE m.missiondp_donor_id = d.id AND m.meta_key = %s )
				 )
				 AND NOT EXISTS ( SELECT 1 FROM %i lt WHERE lt.donor_id = d.id AND lt.is_test = 0 )
				 AND NOT EXISTS ( SELECT 1 FROM %i ls WHERE ls.donor_id = d.id AND ls.is_test = 0 )
				 AND NOT EXISTS ( SELECT 1 FROM %i f WHERE f.donor_id = d.id )',
				$prefix . 'donors',
				$prefix . 'transactions',
				$prefix . 'subscriptions',
				$prefix . 'donormeta',
				self::TEST_ONLY_META_KEY,
				$prefix . 'transactions',
				$prefix . 'subscriptions',
				$prefix . 'fundraisers'
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Remember which donors are test-only before their test rows are deleted,
	 * so delete_test_donors() can still tell them from real donors.
	 *
	 * @return void
	 */
	private function mark_test_only_donors(): void {
		foreach ( $this->get_test_only_donor_ids() as $id ) {
			add_metadata( 'missiondp_donor', $id, self::TEST_ONLY_META_KEY, '1', true );
		}
	}

	/**
	 * Delete donors that only have test mode activity (no live history).
	 *
	 * @return array{deleted: int}
	 */
	public function delete_test_donors(): array {
		global $wpdb;

		$prefix = $wpdb->prefix . 'missiondp_';

		$ids = $this->get_test_only_donor_ids();

		$count = count( $ids );

		if ( $count > 0 ) {
			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$meta_sql     = "DELETE FROM %i WHERE missiondp_donor_id IN ( {$placeholders} )";
			$notes_sql    = "DELETE FROM %i WHERE object_type = %s AND object_id IN ( {$placeholders} )";
			$donors_sql   = "DELETE FROM %i WHERE id IN ( {$placeholders} )";

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table via %i, ids via %d placeholders built from a counted array.
			$wpdb->query( $wpdb->prepare( $meta_sql, array_merge( [ $prefix . 'donormeta' ], $ids ) ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table via %i, ids via %d placeholders built from a counted array.
			$wpdb->query( $wpdb->prepare( $notes_sql, array_merge( [ $prefix . 'notes', 'donor' ], $ids ) ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table via %i, ids via %d placeholders built from a counted array.
			$wpdb->query( $wpdb->prepare( $donors_sql, array_merge( [ $prefix . 'donors' ], $ids ) ) );
		}

		$this->announce_cleanup( 'test_donors_deleted', [ 'count' => $count ] );

		return [ 'deleted' => $count ];
	}

	/**
	 * Delete all test subscriptions.
	 *
	 * @return array{deleted: int}
	 */
	public function delete_test_subscriptions(): array {
		global $wpdb;

		$prefix = $wpdb->prefix . 'missiondp_';

		$ids = $wpdb->get_col(
			$wpdb->prepare( 'SELECT id FROM %i WHERE is_test = 1', $prefix . 'subscriptions' )
		);

		$count = count( $ids );

		if ( $count > 0 ) {
			$this->mark_test_only_donors();

			$ids          = array_map( 'intval', $ids );
			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$meta_sql     = "DELETE FROM %i WHERE missiondp_subscription_id IN ( {$placeholders} )";

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table via %i, ids via %d placeholders built from a counted array.
			$wpdb->query( $wpdb->prepare( $meta_sql, array_merge( [ $prefix . 'subscriptionmeta' ], $ids ) ) );
			$wpdb->query(
				$wpdb->prepare( 'DELETE FROM %i WHERE is_test = 1', $prefix . 'subscriptions' )
			);
		}

		$this->announce_cleanup( 'test_subscriptions_deleted', [ 'count' => $count ] );

		return [ 'deleted' => $count ];
	}

	/**
	 * Delete all test data (transactions, donors, subscriptions).
	 *
	 * @return array{transactions: int, donors: int, subscriptions: int}
	 */
	public function delete_all_test_data(): array {
		$transactions  = $this->delete_test_transactions();
		$subscriptions = $this->delete_test_subscriptions();
		$donors        = $this->delete_test_donors();

		return [
			'transactions'  => $transactions['deleted'],
			'donors'        => $donors['deleted'],
			'subscriptions' => $subscriptions['deleted'],
		];
	}

	// ------------------------------------------------------------------
	// Danger zone
	// ------------------------------------------------------------------

	/**
	 * Reset onboarding so the wizard shows again.
	 *
	 * @return array{reset: true}
	 */
	public function reset_onboarding(): array {
		$this->settings->update( [ 'onboarding_completed' => false ] );

		$this->announce_cleanup( 'onboarding_reset' );

		return [ 'reset' => true ];
	}

	/**
	 * Reset all settings to defaults.
	 *
	 * @return array{reset: true}
	 */
	public function reset_all_settings(): array {
		$this->announce_cleanup( 'settings_reset' );

		update_option( 'missiondp_settings', $this->settings->get_defaults() );
		delete_option( 'missiondp_default_campaign' );

		return [ 'reset' => true ];
	}

	/**
	 * Delete all Mission data (nuclear reset).
	 *
	 * Truncates all custom tables, removes campaign posts, clears options
	 * and transients. The plugin remains active and functional.
	 *
	 * @return array{deleted: true}
	 */
	public function delete_all_data(): array {
		global $wpdb;

		$schema = new Schema();
		foreach ( $schema->get_table_names() as $table ) {
			$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
		}

		// Campaign posts plus the P2P fundraiser/team shell posts; mirrors the
		// post-type list in uninstall.php (kept literal there — it must work
		// without the autoloader).
		$post_types = [ CampaignPostType::POST_TYPE, Fundraiser::POST_TYPE, Team::POST_TYPE ];

		foreach ( $post_types as $post_type ) {
			$wpdb->query(
				$wpdb->prepare(
					'DELETE meta FROM %i meta
					 INNER JOIN %i posts ON posts.ID = meta.post_id
					 WHERE posts.post_type = %s',
					$wpdb->postmeta,
					$wpdb->posts,
					$post_type
				)
			);
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE post_type = %s',
					$wpdb->posts,
					$post_type
				)
			);
		}

		// P2P upload markers live on attachment posts, not plugin CPTs.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE meta_key = %s',
				$wpdb->postmeta,
				FundraiserImageUploader::UPLOAD_MARKER_META
			)
		);

		update_option( 'missiondp_settings', $this->settings->get_defaults() );
		delete_option( 'missiondp_default_campaign' );
		delete_option( StatementRunState::OPTION );

		self::clear_plugin_transients();

		wp_cache_flush();

		return [ 'deleted' => true ];
	}

	/**
	 * Delete every Mission plugin transient (and its timeout sibling).
	 *
	 * Used during deactivation and the "delete all data" reset. Static so it
	 * can be called from the Deactivator without instantiating the full
	 * service (which depends on SettingsService).
	 */
	public static function clear_plugin_transients(): void {
		self::delete_transients_like_static( 'missiondp_%' );
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/**
	 * Delete transients matching a LIKE pattern.
	 *
	 * @param string $pattern SQL LIKE pattern (e.g. 'missiondp_dashboard_%').
	 */
	private function delete_transients_like( string $pattern ): void {
		self::delete_transients_like_static( $pattern );
	}

	/**
	 * Static implementation of the transient delete.
	 *
	 * @param string $pattern SQL LIKE pattern (e.g. 'missiondp_dashboard_%').
	 */
	private static function delete_transients_like_static( string $pattern ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				'_transient_' . $pattern,
				'_transient_timeout_' . $pattern
			)
		);
	}

	/**
	 * Get the log directory path.
	 *
	 * @return string|null
	 */
	private function get_log_dir(): ?string {
		$upload_dir = wp_upload_dir();

		if ( ! empty( $upload_dir['basedir'] ) ) {
			return trailingslashit( $upload_dir['basedir'] ) . 'mission-logs/';
		}

		return null;
	}

	/**
	 * Announce a completed cleanup operation so listeners (activity feed) can record it.
	 *
	 * @param string              $operation Cleanup event name (e.g. 'test_transactions_deleted').
	 * @param array<string,mixed> $stats     Operation stats (counts, bytes freed, etc.).
	 */
	private function announce_cleanup( string $operation, array $stats = [] ): void {
		/**
		 * Fires when a cleanup operation completes.
		 *
		 * @param string              $operation Cleanup event name.
		 * @param array<string,mixed> $stats     Operation stats.
		 */
		do_action( 'mission_cleanup_performed', $operation, $stats );
	}
}
