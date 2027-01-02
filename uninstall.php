<?php
/**
 * Fired when the plugin is uninstalled (deleted).
 *
 * This is the nuclear option — removes all plugin data from the database.
 * Only runs when the user deletes the plugin from WP admin.
 *
 * @package MissionDP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

( static function (): void {
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Bulk teardown during uninstall; transient/post-meta cleanup has no higher-level WP API.

	// Only remove data if the admin explicitly opted in via Settings > Data.
	$settings = get_option( 'missiondp_settings', [] );

	if ( empty( $settings['delete_data_on_uninstall'] ) ) {
		return;
	}

	global $wpdb;

	// -------------------------------------------------------------------------
	// Plugin-created pages
	// -------------------------------------------------------------------------
	$dashboard_page_id = (int) get_option( 'missiondp_dashboard_page_id', 0 );
	if ( $dashboard_page_id ) {
		wp_delete_post( $dashboard_page_id, true );
	}

	// -------------------------------------------------------------------------
	// Options
	// -------------------------------------------------------------------------
	$options = [
		'missiondp_version',
		'missiondp_db_version',
		'missiondp_settings',
		'missiondp_dashboard_page_id',
		'missiondp_installed_at',
		'missiondp_migration_lock',
		'missiondp_migration_rerun_needed',
		'missiondp_db_migrating',
		'missiondp_flush_rewrite_rules',
		'missiondp_statement_run',
		'missiondp_subscriptions_not_found',
	];

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// -------------------------------------------------------------------------
	// Transients
	// -------------------------------------------------------------------------
	$wpdb->query(
		"DELETE FROM {$wpdb->options}
		WHERE option_name LIKE '_transient_missiondp_%'
		OR option_name LIKE '_transient_timeout_missiondp_%'"
	);

	// Atomic attempt-counter rows (OTP guess caps, REST rate limits).
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'missiondp_attempts_%'" );

	// -------------------------------------------------------------------------
	// Plugin CPT posts and meta (campaigns + P2P fundraiser/team shell posts)
	// -------------------------------------------------------------------------
	$post_types = [ 'missiondp_campaign', 'missiondp_fundraiser', 'missiondp_team' ];
	foreach ( $post_types as $post_type ) {
		$wpdb->query( $wpdb->prepare( "DELETE meta FROM {$wpdb->postmeta} meta INNER JOIN {$wpdb->posts} posts ON posts.ID = meta.post_id WHERE posts.post_type = %s", $post_type ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->posts} WHERE post_type = %s", $post_type ) );
	}

	// P2P upload markers and import sources live on attachment posts, not plugin CPTs.
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ( '_missiondp_p2p_upload', '_missiondp_import_source' )" );

	// -------------------------------------------------------------------------
	// Custom tables
	// -------------------------------------------------------------------------
	$autoloader = __DIR__ . '/vendor/autoload.php';
	if ( file_exists( $autoloader ) ) {
		require_once $autoloader;

		if ( class_exists( '\MissionDP\Database\Schema' ) ) {
			( new \MissionDP\Database\Schema() )->drop_all_tables();
		}
	}

	// -------------------------------------------------------------------------
	// Capabilities
	// -------------------------------------------------------------------------
	$capabilities = [
		'manage_missiondp',
		'view_missiondp_reports',
		'edit_missiondp_transactions',
	];

	foreach ( wp_roles()->roles as $role_name => $role_info ) {
		$wp_role = get_role( $role_name );
		if ( $wp_role ) {
			foreach ( $capabilities as $cap ) {
				$wp_role->remove_cap( $cap );
			}
		}
	}

	// -------------------------------------------------------------------------
	// Donor role (plugin-defined)
	// -------------------------------------------------------------------------
	// Donor user accounts are intentionally preserved; other plugins may reference them.
	remove_role( 'missiondp_donor' );

	// -------------------------------------------------------------------------
	// User meta
	// -------------------------------------------------------------------------
	$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'missiondp_%'" );

	// -------------------------------------------------------------------------
	// Scheduled events
	// -------------------------------------------------------------------------
	wp_clear_scheduled_hook( 'missiondp_daily_cleanup' );
	wp_clear_scheduled_hook( 'missiondp_check_recurring_payments' );
	wp_clear_scheduled_hook( 'missiondp_campaign_lifecycle' );

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'missiondp_import_tick' );
		as_unschedule_all_actions( 'missiondp_migration_tick' );
		as_unschedule_all_actions( 'missiondp_deliver_webhook' );
		as_unschedule_all_actions( 'missiondp_statement_tick' );
		as_unschedule_all_actions( 'missiondp_moved_subscriptions_tick' );
	}

	wp_cache_flush();
} )();
