<?php
/**
 * Tests for the AdminModule class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Admin;

use MissionDP\Admin\AdminModule;
use MissionDP\Admin\Pages\CampaignsPage;
use MissionDP\Admin\Pages\DashboardPage;
use MissionDP\Admin\Pages\TransactionsPage;
use MissionDP\Admin\Pages\DonorsPage;
use MissionDP\Admin\Pages\SettingsPage;
use MissionDP\Admin\Pages\ToolsPage;
use WP_UnitTestCase;

/**
 * AdminModule test class.
 */
class AdminModuleTest extends WP_UnitTestCase {

	/**
	 * The AdminModule instance.
	 *
	 * @var AdminModule
	 */
	private AdminModule $admin;

	/**
	 * Set up each test.
	 */
	public function set_up(): void {
		parent::set_up();

		global $menu, $submenu;
		$menu    = array();
		$submenu = array();

		$this->admin = new AdminModule();
		$this->admin->init();

		// Grant current user the manage_options capability.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Test that the main admin menu is registered.
	 */
	public function test_admin_menu_is_registered(): void {
		global $menu;

		$this->admin->register_admin_menu();

		$menu_slugs = array_column( $menu, 2 );
		$this->assertContains( AdminModule::MENU_SLUG, $menu_slugs );
	}

	/**
	 * Test that all submenu pages are registered.
	 */
	public function test_submenu_pages_are_registered(): void {
		global $submenu;

		$this->admin->register_admin_menu();

		$this->assertArrayHasKey( AdminModule::MENU_SLUG, $submenu );

		$submenu_slugs = array_column( $submenu[ AdminModule::MENU_SLUG ], 2 );

		$this->assertContains( AdminModule::MENU_SLUG, $submenu_slugs, 'Dashboard submenu missing.' );
		$this->assertContains( AdminModule::CAMPAIGNS_SLUG, $submenu_slugs, 'Campaigns submenu missing.' );
		$this->assertContains( AdminModule::TRANSACTIONS_SLUG, $submenu_slugs, 'Transactions submenu missing.' );
		$this->assertContains( AdminModule::DONORS_SLUG, $submenu_slugs, 'Donors submenu missing.' );
		$this->assertContains( AdminModule::SUBSCRIPTIONS_SLUG, $submenu_slugs, 'Subscriptions submenu missing.' );
		$this->assertContains( AdminModule::SETTINGS_SLUG, $submenu_slugs, 'Settings submenu missing.' );
		$this->assertContains( AdminModule::TOOLS_SLUG, $submenu_slugs, 'Tools submenu missing.' );
		$this->assertCount( 7, $submenu[ AdminModule::MENU_SLUG ] );
	}

	/**
	 * Test that each page renders the mount point its React app reads.
	 *
	 * @dataProvider page_provider
	 *
	 * @param string $page_class Page class name.
	 * @param string $slug       Expected data-page value.
	 */
	public function test_page_renders_mount_point( string $page_class, string $slug ): void {
		ob_start();
		( new $page_class() )->render();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'id="mission-admin"', $output );
		$this->assertStringContainsString( 'data-page="' . $slug . '"', $output );
	}

	/**
	 * Admin pages and their data-page values.
	 *
	 * @return array<string, array{class-string, string}>
	 */
	public function page_provider(): array {
		return [
			'dashboard'    => [ DashboardPage::class, 'dashboard' ],
			'campaigns'    => [ CampaignsPage::class, 'campaigns' ],
			'transactions' => [ TransactionsPage::class, 'transactions' ],
			'donors'       => [ DonorsPage::class, 'donors' ],
			'settings'     => [ SettingsPage::class, 'settings' ],
			'tools'        => [ ToolsPage::class, 'tools' ],
		];
	}
}
