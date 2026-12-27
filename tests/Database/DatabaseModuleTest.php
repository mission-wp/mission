<?php
/**
 * Tests for the DatabaseModule class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Database;

use MissionDP\Database\DatabaseModule;
use MissionDP\Database\DataStore\FundraiserDataStore;
use MissionDP\Database\Schema;
use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;
use MissionDP\Models\Fundraiser;
use MissionDP\Models\Transaction;
use WP_UnitTestCase;

/**
 * DatabaseModule test class.
 */
class DatabaseModuleTest extends WP_UnitTestCase {

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		global $wpdb;

		delete_option( DatabaseModule::DB_VERSION_OPTION );
		delete_option( DatabaseModule::MIGRATION_LOCK_OPTION );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_fundraisers" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_campaigns" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_transactions" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_donors" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		parent::tear_down();
	}

	/**
	 * Let DROP and CREATE TABLE statements reach the real tables. The WordPress
	 * test case otherwise rewrites them to act on temporary tables only.
	 */
	private function use_real_tables(): void {
		remove_filter( 'query', [ $this, '_create_temporary_tables' ] );
		remove_filter( 'query', [ $this, '_drop_temporary_tables' ] );
	}

	/**
	 * Put the real tables and options back. CREATE and DROP TABLE commit the
	 * test's transaction, so the usual rollback cannot undo these tests.
	 *
	 * @param mixed $db_version Schema version option as it was before the test.
	 */
	private function restore_real_tables( mixed $db_version ): void {
		DatabaseModule::create_tables();

		if ( false === $db_version ) {
			delete_option( DatabaseModule::DB_VERSION_OPTION );
		} else {
			update_option( DatabaseModule::DB_VERSION_OPTION, $db_version );
		}
		delete_option( DatabaseModule::MIGRATION_LOCK_OPTION );
		delete_option( 'missiondp_flush_rewrite_rules' );

		self::commit_transaction();
	}

	/**
	 * Names of the plugin's tables that exist in the database.
	 *
	 * @return string[]
	 */
	private function existing_tables(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'missiondp_' ) . '%' ) );
	}

	/**
	 * Test uninstall drops every plugin table and a fresh install creates them all.
	 */
	public function test_drop_all_tables_then_create_tables(): void {
		$db_version = get_option( DatabaseModule::DB_VERSION_OPTION );
		$this->use_real_tables();

		try {
			( new Schema() )->drop_all_tables();
			$this->assertSame( [], $this->existing_tables() );

			DatabaseModule::create_tables();
			$this->assertEqualsCanonicalizing( array_keys( ( new Schema() )->get_table_schemas() ), $this->existing_tables() );
		} finally {
			$this->restore_real_tables( $db_version );
		}
	}

	/**
	 * Test a true pre-1.4 upgrade (no P2P tables yet) migrates cleanly: no DB
	 * errors from the shell-post backfill, tables created, flush scheduled.
	 */
	public function test_migration_from_pre_p2p_install_is_clean(): void {
		global $wpdb, $EZSQL_ERROR;

		$db_version = get_option( DatabaseModule::DB_VERSION_OPTION );
		$this->use_real_tables();

		try {
			// Simulate a 1.3.x install: version predates P2P and its tables are absent.
			update_option( DatabaseModule::DB_VERSION_OPTION, '1.3.0' );
			delete_option( 'missiondp_flush_rewrite_rules' );

			$p2p_tables = [];
			foreach ( [ 'fundraisermeta', 'fundraisers', 'teammeta', 'team_invitations', 'teams' ] as $name ) {
				$p2p_tables[] = $wpdb->prefix . 'missiondp_' . $name;
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'missiondp_' . $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			$this->assertSame( [], array_intersect( $p2p_tables, $this->existing_tables() ) );

			$module = new DatabaseModule();
			$module->init();

			// $wpdb->last_error only covers the latest query, so read the full list.
			$EZSQL_ERROR = [];
			$module->maybe_run_migrations();

			// dbDelta's DESCRIBE always fails for a table it is about to create.
			$failed = array_filter( array_column( $EZSQL_ERROR, 'query' ), static fn( $query ) => ! str_starts_with( $query, 'DESCRIBE' ) );
			$this->assertSame( [], $failed );
			$this->assertSame( DatabaseModule::DB_VERSION, get_option( DatabaseModule::DB_VERSION_OPTION ) );
			$this->assertSame( 1, (int) get_option( 'missiondp_flush_rewrite_rules' ) );

			// The P2P tables now exist.
			$this->assertSame( [], array_diff( $p2p_tables, $this->existing_tables() ) );
		} finally {
			$this->restore_real_tables( $db_version );
		}
	}

	/**
	 * Test that migrations are hooked on init for every request type, so a
	 * frontend/REST request after a cron plugin update migrates the schema
	 * before any donation write (is_admin() is false by default in tests).
	 */
	public function test_migration_runs_on_frontend_requests(): void {
		update_option( DatabaseModule::DB_VERSION_OPTION, '0.0.0' );

		$module = new DatabaseModule();
		$module->init();

		$this->assertSame( 20, has_action( 'init', [ $module, 'maybe_run_migrations' ] ) );

		$module->maybe_run_migrations();

		$this->assertSame(
			DatabaseModule::DB_VERSION,
			get_option( DatabaseModule::DB_VERSION_OPTION )
		);
	}

	/**
	 * Test that a concurrent request holding the migration lock is respected.
	 */
	public function test_migration_respects_active_lock(): void {
		update_option( DatabaseModule::DB_VERSION_OPTION, '0.0.0' );
		add_option( DatabaseModule::MIGRATION_LOCK_OPTION, (string) time(), '', false );

		$module = new DatabaseModule();
		$module->init();
		$module->maybe_run_migrations();

		// Version should remain outdated since another request holds the lock.
		$this->assertSame(
			'0.0.0',
			get_option( DatabaseModule::DB_VERSION_OPTION )
		);
	}

	/**
	 * The 1.4.2 backfill creates a shell post for legacy rows (post_id 0) and
	 * leaves rows that already have one untouched.
	 */
	public function test_142_backfill_targets_only_legacy_rows(): void {
		global $wpdb;

		$campaign = new Campaign( [ 'title' => 'Backfill Drive', 'type' => 'p2p' ] );
		$campaign->save();

		$legacy = new Fundraiser( [ 'campaign_id' => $campaign->id, 'donor_id' => 1, 'status' => 'active' ] );
		$legacy->save();
		$linked = new Fundraiser( [ 'campaign_id' => $campaign->id, 'donor_id' => 2, 'status' => 'active' ] );
		$linked->save();
		$linked_post_id = $linked->post_id;

		// Simulate a pre-1.4.2 beta row: detach first so the shell-post guard
		// can't touch the row when its post is deleted.
		$legacy_post_id = $legacy->post_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->prefix . 'missiondp_fundraisers', [ 'post_id' => 0 ], [ 'id' => $legacy->id ] );
		wp_delete_post( $legacy_post_id, true );
		wp_cache_flush_group( FundraiserDataStore::CACHE_GROUP );

		update_option( DatabaseModule::DB_VERSION_OPTION, '1.4.0' );

		$module = new DatabaseModule();
		$module->init();
		$module->maybe_run_migrations();

		$backfilled = Fundraiser::find( $legacy->id );
		$this->assertGreaterThan( 0, $backfilled->post_id );
		$this->assertSame( 'publish', get_post_status( $backfilled->post_id ) );

		// The already-linked row kept its original shell post.
		$this->assertSame( $linked_post_id, Fundraiser::find( $linked->id )->post_id );
	}

	/**
	 * Test that a stale lock (crashed migration) is stolen and released.
	 */
	public function test_migration_steals_stale_lock(): void {
		update_option( DatabaseModule::DB_VERSION_OPTION, '0.0.0' );
		add_option( DatabaseModule::MIGRATION_LOCK_OPTION, (string) ( time() - 10 * MINUTE_IN_SECONDS ), '', false );

		$module = new DatabaseModule();
		$module->init();
		$module->maybe_run_migrations();

		$this->assertSame(
			DatabaseModule::DB_VERSION,
			get_option( DatabaseModule::DB_VERSION_OPTION )
		);
		$this->assertFalse( get_option( DatabaseModule::MIGRATION_LOCK_OPTION ) );
	}

	/**
	 * Test updating from 1.6.3 (schema 1.4.4) restores donor totals that adding
	 * a donation in the admin had reset to zero.
	 */
	public function test_upgrade_repairs_zeroed_donor_totals(): void {
		global $wpdb;

		DatabaseModule::create_tables();
		update_option( DatabaseModule::DB_VERSION_OPTION, '1.4.4' );

		$donor = new Donor( [ 'email' => 'zeroed@example.com' ] );
		$donor->save();
		( new Transaction( [ 'status' => 'completed', 'donor_id' => $donor->id, 'amount' => 5000 ] ) )->save();

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'missiondp_donors',
			[ 'total_donated' => 0, 'transaction_count' => 0 ],
			[ 'id' => $donor->id ]
		);

		( new DatabaseModule() )->maybe_run_migrations();

		$fresh = Donor::find( $donor->id );
		$this->assertSame( 5000, $fresh->total_donated );
		$this->assertSame( 1, $fresh->transaction_count );
	}
}
