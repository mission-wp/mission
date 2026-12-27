<?php
/**
 * Tests for the Plugin class.
 *
 * @package MissionDP
 */

namespace MissionDP\Tests\Plugin;

use MissionDP\Plugin;
use MissionDP\Database\DatabaseModule;
use MissionDP\Admin\AdminModule;
use MissionDP\Blocks\BlocksModule;
use MissionDP\Rest\RestModule;
use MissionDP\Email\EmailModule;
use WP_UnitTestCase;

/**
 * Plugin test class.
 */
class PluginTest extends WP_UnitTestCase {

	/**
	 * Test that instance() returns the same instance (singleton).
	 */
	public function test_singleton_returns_same_instance(): void {
		$instance1 = Plugin::instance();
		$instance2 = Plugin::instance();

		$this->assertSame( $instance1, $instance2 );
	}

	/**
	 * Test that all module getters return initialized instances after init.
	 */
	public function test_module_getters_return_instances_after_init(): void {
		// Plugin is already initialized via bootstrap, so modules should exist.
		$plugin = Plugin::instance();

		$this->assertInstanceOf( DatabaseModule::class, $plugin->get_database_module() );
		$this->assertInstanceOf( AdminModule::class, $plugin->get_admin_module() );
		$this->assertInstanceOf( BlocksModule::class, $plugin->get_blocks_module() );
		$this->assertInstanceOf( RestModule::class, $plugin->get_rest_module() );
		$this->assertInstanceOf( EmailModule::class, $plugin->get_email_module() );
	}
}
