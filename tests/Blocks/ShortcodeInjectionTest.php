<?php
/**
 * Tests that donor-supplied text can't run shortcodes.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Blocks;

use MissionDP\Database\DatabaseModule;
use MissionDP\Models\Campaign;
use MissionDP\Models\Donor;
use MissionDP\Models\Transaction;
use MissionDP\Settings\SettingsService;
use WP_UnitTestCase;

/**
 * Shortcode injection test class.
 */
class ShortcodeInjectionTest extends WP_UnitTestCase {

	/**
	 * Create tables once before any tests run.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		DatabaseModule::create_tables();
	}

	/**
	 * Clean up plugin tables and the test shortcode.
	 */
	public function tear_down(): void {
		global $wpdb;

		remove_shortcode( 'mission_probe' );
		delete_option( SettingsService::OPTION_NAME );

		foreach ( [ 'transactions', 'donors', 'campaigns' ] as $table ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_{$table}" );
		}

		parent::tear_down();
	}

	/**
	 * A shortcode typed as a donor name is shown as text.
	 */
	public function test_shortcode_in_donor_name_is_not_run(): void {
		update_option( SettingsService::OPTION_NAME, [ 'test_mode' => false ] );

		$ran = 0;
		add_shortcode(
			'mission_probe',
			static function () use ( &$ran ) {
				++$ran;
				return 'PROBE RAN';
			}
		);

		$campaign = new Campaign( [ 'title' => 'Fund' ] );
		$campaign->save();
		$donor = new Donor(
			[
				'email'      => 'probe@example.com',
				'first_name' => '[mission_probe]',
			]
		);
		$donor->save();
		( new Transaction(
			[
				'status'       => 'completed',
				'donor_id'     => $donor->id,
				'campaign_id'  => $campaign->id,
				'amount'       => 1000,
				'total_amount' => 1000,
			]
		) )->save();

		foreach ( [ 'recent-donors', 'top-donors', 'donor-wall' ] as $block ) {
			$html = apply_filters(
				'the_content',
				sprintf( '<!-- wp:mission-donation-platform/%s {"campaignId":%d} /-->[mission_probe]', $block, $campaign->id )
			);

			// Only the shortcode the author typed outside the block runs.
			$this->assertSame( 1, substr_count( $html, 'PROBE RAN' ), "{$block} ran a donor's shortcode." );
			$this->assertStringContainsString( 'mission_probe]', html_entity_decode( $html ), "{$block} did not show the name." );
		}

		$this->assertSame( 3, $ran );
	}
}
