<?php
/**
 * Tests for the Deactivator class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Deactivator;

use MissionDP\Deactivator;
use WP_UnitTestCase;

/**
 * Deactivator test class.
 */
class DeactivatorTest extends WP_UnitTestCase {

	/**
	 * Test that deactivation clears each of the plugin's cron hooks.
	 *
	 * @dataProvider cron_hook_provider
	 *
	 * @param string $hook Cron hook name.
	 */
	public function test_clears_cron_hook( string $hook ): void {
		wp_schedule_event( time(), 'daily', $hook );
		$this->assertNotFalse( wp_next_scheduled( $hook ) );

		Deactivator::deactivate();

		$this->assertFalse( wp_next_scheduled( $hook ) );
	}

	/**
	 * Cron hooks the plugin schedules.
	 *
	 * @return array<string, array{string}>
	 */
	public function cron_hook_provider(): array {
		return [
			'daily cleanup'      => [ 'missiondp_daily_cleanup' ],
			'recurring payments' => [ 'missiondp_check_recurring_payments' ],
			'campaign lifecycle' => [ 'missiondp_campaign_lifecycle' ],
		];
	}

	/**
	 * Test that deactivation clears mission transients.
	 */
	public function test_clears_mission_transients(): void {
		set_transient( 'missiondp_activated', true );
		set_transient( 'missiondp_stats_cache', array( 'total' => 100 ) );

		Deactivator::deactivate();

		// The activated transient is explicitly deleted via delete_transient().
		$this->assertFalse( get_transient( 'missiondp_activated' ) );

		// Other mission_ transients are deleted via direct SQL query.
		// Flush the object cache so get_transient() hits the database.
		wp_cache_flush();
		$this->assertFalse( get_transient( 'missiondp_stats_cache' ) );
	}

	/**
	 * Test that deactivation does NOT remove options (non-destructive).
	 */
	public function test_does_not_remove_options(): void {
		update_option( 'missiondp_version', '1.0.0' );
		update_option( 'missiondp_settings', array( 'currency' => 'USD' ) );

		Deactivator::deactivate();

		$this->assertSame( '1.0.0', get_option( 'missiondp_version' ) );
		$this->assertNotFalse( get_option( 'missiondp_settings' ) );
	}
}
