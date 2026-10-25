<?php
/**
 * The tests' WordPress: WordPress's own test suite, WooCommerce (with its
 * order tables or its posts storage, from ANCRM_ORDER_STORAGE) and the plugin,
 * talking to a stand-in for the CRM (tests/phpunit/includes/class-stub-crm.php).
 *
 * @package AutomateNexus\CRM\Tests
 */

$ancrm_tools = getenv( 'ANCRM_TOOLS' );
require $ancrm_tools . '/vendor/autoload.php';

$ancrm_tests_dir = getenv( 'WP_PHPUNIT__DIR' );
require_once $ancrm_tests_dir . '/includes/functions.php';

define( 'ANCRM_APP_URL', 'https://crm.test' );
define( 'ANCRM_TESTS_HPOS', 'hpos' === getenv( 'ANCRM_ORDER_STORAGE' ) );

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require getenv( 'ANCRM_WC_DIR' ) . '/woocommerce.php';
		require dirname( __DIR__, 2 ) . '/automatenexus-crm.php';
	}
);

// The order storage this run tests.
$ancrm_storage = static function () {
	return ANCRM_TESTS_HPOS ? 'yes' : 'no';
};
tests_add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $ancrm_storage );
tests_add_filter( 'pre_option_woocommerce_feature_custom_order_tables_enabled', $ancrm_storage );
tests_add_filter(
	'pre_option_woocommerce_custom_orders_table_data_sync_enabled',
	static function () {
		return 'no';
	}
);

tests_add_filter(
	'setup_theme',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		}
		WC_Install::install();
		$GLOBALS['wp_roles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reload roles WooCommerce added.
		wp_roles();
		\AutomateNexus\CRM\Installer::create_tables();
	}
);

require $ancrm_tests_dir . '/includes/bootstrap.php';
require __DIR__ . '/includes/class-stub-crm.php';
require __DIR__ . '/includes/class-test-case.php';
