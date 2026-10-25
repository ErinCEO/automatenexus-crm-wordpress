<?php
/**
 * The plugin loads with WooCommerce in the storage this run tests.
 *
 * @package AutomateNexus\CRM\Tests
 */

namespace AutomateNexus\CRM\Tests;

use Automattic\WooCommerce\Utilities\OrderUtil;
use AutomateNexus\CRM\Installer;

/**
 * Loading.
 */
final class PluginTest extends Test_Case {

	public function test_loads_with_woocommerce_and_its_tables() {
		global $wpdb;
		$this->assertTrue( class_exists( 'WooCommerce' ) );
		$this->assertSame( '1.0.0', ANCRM_VERSION );
		$this->assertSame( Installer::events_table(), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Installer::events_table() ) ) );
		$this->assertSame( Installer::carts_table(), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Installer::carts_table() ) ) );
	}

	public function test_runs_in_the_order_storage_asked_for() {
		$this->assertSame( ANCRM_TESTS_HPOS, OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	public function test_declares_order_tables_and_block_checkout_before_woocommerce_starts() {
		// WooCommerce reads the declarations of plugins in the plugins folder; the browser tests check the real one.
		$this->assertSame( 10, has_action( 'before_woocommerce_init', array( 'AutomateNexus\CRM\Plugin', 'declare_woocommerce_features' ) ) );
	}
}
