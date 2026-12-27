<?php
/**
 * Tests for the CampaignPostType class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Campaigns;

use MissionDP\Campaigns\CampaignPostType;
use MissionDP\Database\DatabaseModule;
use MissionDP\Models\Campaign;
use WP_UnitTestCase;

/**
 * CampaignPostType test class.
 */
class CampaignPostTypeTest extends WP_UnitTestCase {

	/**
	 * Create tables once for all tests in this class.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		global $wpdb;
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_campaignmeta" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}missiondp_campaigns" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		DatabaseModule::create_tables();
	}

	/**
	 * Set up each test.
	 */
	public function set_up(): void {
		parent::set_up();

		$cpt = new CampaignPostType();
		$cpt->register();
	}

	/**
	 * Clean up after each test.
	 */
	public function tear_down(): void {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_campaignmeta" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}missiondp_campaigns" );

		parent::tear_down();
	}

	/**
	 * Test that the post type supports expected features.
	 */
	public function test_post_type_supports_expected_features(): void {
		$this->assertTrue( post_type_supports( CampaignPostType::POST_TYPE, 'title' ) );
		$this->assertTrue( post_type_supports( CampaignPostType::POST_TYPE, 'editor' ) );
		$this->assertTrue( post_type_supports( CampaignPostType::POST_TYPE, 'thumbnail' ) );
		$this->assertTrue( post_type_supports( CampaignPostType::POST_TYPE, 'excerpt' ) );
		$this->assertTrue( post_type_supports( CampaignPostType::POST_TYPE, 'revisions' ) );
	}

	/**
	 * Test that the post type is public.
	 */
	public function test_post_type_is_public(): void {
		$post_type = get_post_type_object( CampaignPostType::POST_TYPE );

		$this->assertTrue( $post_type->public );
		$this->assertTrue( $post_type->has_archive );
	}

	/**
	 * Test that the post type shows in REST.
	 */
	public function test_post_type_shows_in_rest(): void {
		$post_type = get_post_type_object( CampaignPostType::POST_TYPE );

		$this->assertTrue( $post_type->show_in_rest );
	}

	/**
	 * Test that the post type shows in the admin bar.
	 *
	 * Required so the "Edit Campaign" link appears in the frontend admin bar
	 * on a single campaign page. show_in_admin_bar defaults to show_in_menu,
	 * which is false, so it has to be set explicitly.
	 */
	public function test_post_type_shows_in_admin_bar(): void {
		$post_type = get_post_type_object( CampaignPostType::POST_TYPE );

		$this->assertTrue( $post_type->show_in_admin_bar );
	}

	/**
	 * Test that the rewrite slug defaults to campaigns.
	 */
	public function test_rewrite_slug_defaults_to_campaigns(): void {
		$post_type = get_post_type_object( CampaignPostType::POST_TYPE );

		$this->assertSame( 'campaigns', $post_type->rewrite['slug'] );
	}

	/**
	 * Test that the rewrite slug reads the campaign_url_slug setting.
	 */
	public function test_rewrite_slug_reads_setting(): void {
		update_option( 'missiondp_settings', [ 'campaign_url_slug' => 'giving' ] );

		( new CampaignPostType() )->register();

		$post_type = get_post_type_object( CampaignPostType::POST_TYPE );

		$this->assertSame( 'giving', $post_type->rewrite['slug'] );
	}

	/**
	 * Test that an unusable stored slug falls back to the default.
	 */
	public function test_rewrite_slug_falls_back_when_setting_unusable(): void {
		update_option( 'missiondp_settings', [ 'campaign_url_slug' => '!!!' ] );

		( new CampaignPostType() )->register();

		$post_type = get_post_type_object( CampaignPostType::POST_TYPE );

		$this->assertSame( 'campaigns', $post_type->rewrite['slug'] );
	}

	/**
	 * Test that changing the slug setting schedules a rewrite flush.
	 */
	public function test_slug_change_schedules_flush(): void {
		$cpt = new CampaignPostType();

		$cpt->schedule_flush_on_slug_change(
			[ 'campaign_url_slug' => 'giving' ],
			[ 'campaign_url_slug' => 'giving' ],
			[ 'campaign_url_slug' => 'campaigns' ]
		);

		$this->assertNotEmpty( get_option( CampaignPostType::FLUSH_FLAG_OPTION ) );

		delete_option( CampaignPostType::FLUSH_FLAG_OPTION );
	}

	/**
	 * Test that saving an unchanged slug does not schedule a flush.
	 */
	public function test_unchanged_slug_does_not_schedule_flush(): void {
		$cpt = new CampaignPostType();

		$cpt->schedule_flush_on_slug_change(
			[ 'campaign_url_slug' => 'campaigns', 'currency' => 'EUR' ],
			[ 'campaign_url_slug' => 'campaigns', 'currency' => 'EUR' ],
			[ 'campaign_url_slug' => 'campaigns', 'currency' => 'USD' ]
		);

		$this->assertFalse( get_option( CampaignPostType::FLUSH_FLAG_OPTION ) );
	}

	/**
	 * Test that a scheduled flush rebuilds the rewrite rules and consumes the flag.
	 */
	public function test_maybe_flush_rebuilds_rules_and_consumes_flag(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'rewrite_rules', [ 'stale-slug/?$' => 'index.php' ] );
		update_option( CampaignPostType::FLUSH_FLAG_OPTION, 1 );

		( new CampaignPostType() )->maybe_flush_rewrite_rules();

		$this->assertFalse( get_option( CampaignPostType::FLUSH_FLAG_OPTION ) );
		$this->assertArrayNotHasKey( 'stale-slug/?$', (array) get_option( 'rewrite_rules' ) );
	}

	/**
	 * Test that a disabled campaign page returns 404 on the frontend.
	 */
	public function test_disabled_campaign_page_returns_404(): void {
		$campaign = $this->create_campaign();

		// Disable the campaign page (sets meta to false and drafts the post).
		$campaign->set_campaign_page_enabled( false );

		// Re-publish so go_to() can resolve the URL to the campaign post.
		wp_update_post( [
			'ID'          => $campaign->post_id,
			'post_status' => 'publish',
		] );

		$this->go_to( get_permalink( $campaign->post_id ) );
		$this->assertTrue( is_singular( CampaignPostType::POST_TYPE ), 'The page must resolve before it is blocked.' );

		$cpt = new CampaignPostType();
		$cpt->block_disabled_campaign_pages();

		global $wp_query;
		$this->assertTrue( $wp_query->is_404() );
	}

	/**
	 * Test that an enabled campaign page does not return 404.
	 */
	public function test_enabled_campaign_page_does_not_return_404(): void {
		$campaign = $this->create_campaign();

		// has_campaign_page defaults to true — no need to explicitly enable.
		$this->go_to( get_permalink( $campaign->post_id ) );

		$cpt = new CampaignPostType();
		$cpt->block_disabled_campaign_pages();

		global $wp_query;
		$this->assertFalse( $wp_query->is_404() );
		$this->assertTrue( is_singular( CampaignPostType::POST_TYPE ) );
	}

	/**
	 * Test that slug is locked on an existing campaign post.
	 */
	public function test_slug_is_locked_on_existing_post(): void {
		$campaign      = $this->create_campaign();
		$original_post = get_post( $campaign->post_id );

		$prepared              = new \stdClass();
		$prepared->ID          = $campaign->post_id;
		$prepared->post_name   = 'hacked-slug';
		$prepared->post_status = 'draft';

		$cpt    = new CampaignPostType();
		$result = $cpt->lock_slug_and_status( $prepared );

		$this->assertSame( $original_post->post_name, $result->post_name );
		$this->assertSame( $original_post->post_status, $result->post_status );
	}

	/**
	 * Test that slug and status are not locked for new posts (no ID).
	 */
	public function test_slug_not_locked_for_new_posts(): void {
		$prepared              = new \stdClass();
		$prepared->post_name   = 'brand-new-slug';
		$prepared->post_status = 'publish';

		$cpt    = new CampaignPostType();
		$result = $cpt->lock_slug_and_status( $prepared );

		$this->assertSame( 'brand-new-slug', $result->post_name );
		$this->assertSame( 'publish', $result->post_status );
	}

	/**
	 * Test that campaign posts cannot be deleted through the editor.
	 */
	public function test_editor_cannot_delete_campaign_post(): void {
		$campaign = $this->create_campaign();
		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );

		$this->assertFalse( user_can( $admin_id, 'delete_post', $campaign->post_id ) );
	}

	/**
	 * Test that non-campaign posts are not affected by the editor delete restriction.
	 */
	public function test_editor_can_delete_non_campaign_post(): void {
		$post_id  = self::factory()->post->create();
		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );

		$this->assertTrue( user_can( $admin_id, 'delete_post', $post_id ) );
	}

	/**
	 * Test that campaign posts stay editable.
	 */
	public function test_editor_can_edit_campaign_post(): void {
		$campaign = $this->create_campaign();
		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );

		$this->assertTrue( user_can( $admin_id, 'edit_post', $campaign->post_id ) );
	}

	/**
	 * Create a campaign for testing.
	 *
	 * @param array $overrides Optional field overrides.
	 *
	 * @return Campaign
	 */
	private function create_campaign( array $overrides = [] ): Campaign {
		$campaign = new Campaign( array_merge(
			[ 'title' => 'Test Campaign' ],
			$overrides
		) );
		$campaign->save();

		return $campaign;
	}
}
