<?php
/**
 * Plugin Name:       AutomateNexus CRM
 * Description:       Connect this site to AutomateNexus CRM: add your CRM forms, booking pages and site chat, and send WooCommerce customers, orders, refunds and abandoned carts to the CRM.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            AutomateNexus
 * Author URI:        https://automatenexuscrm.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       automatenexus-crm
 * Domain Path:       /languages
 * WC requires at least: 8.2
 * WC tested up to:   11.3
 *
 * @package AutomateNexus\CRM
 */

defined( 'ABSPATH' ) || exit;

define( 'ANCRM_VERSION', '1.0.0' );
define( 'ANCRM_FILE', __FILE__ );
define( 'ANCRM_DIR', plugin_dir_path( __FILE__ ) );
define( 'ANCRM_URL', plugin_dir_url( __FILE__ ) );

/*
 * The CRM's address. A site testing against a local copy of the CRM defines
 * ANCRM_APP_URL (and, when its functions are served elsewhere, ANCRM_API_URL)
 * in wp-config.php.
 */
if ( ! defined( 'ANCRM_APP_URL' ) ) {
	define( 'ANCRM_APP_URL', 'https://app.automatenexuscrm.com' );
}

require_once ANCRM_DIR . 'includes/class-autoloader.php';
AutomateNexus\CRM\Autoloader::register();

register_activation_hook( __FILE__, array( 'AutomateNexus\CRM\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'AutomateNexus\CRM\Installer', 'deactivate' ) );

AutomateNexus\CRM\Plugin::instance()->boot();
