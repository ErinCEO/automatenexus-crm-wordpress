<?php
/**
 * Loads the plugin's classes from includes/.
 *
 * AutomateNexus\CRM\Order_Payload      → includes/class-order-payload.php
 * AutomateNexus\CRM\Woo\Order_Payload  → includes/woo/class-order-payload.php
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The class loader.
 */
final class Autoloader {

	const PREFIX = 'AutomateNexus\\CRM\\';

	/**
	 * Registers the loader.
	 *
	 * @return void
	 */
	public static function register() {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Loads one class of this plugin.
	 *
	 * @param string $class_name The fully qualified class name.
	 * @return void
	 */
	public static function load( $class_name ) {
		if ( 0 !== strpos( $class_name, self::PREFIX ) ) {
			return;
		}
		$parts = explode( '\\', substr( $class_name, strlen( self::PREFIX ) ) );
		$name  = array_pop( $parts );
		$dir   = $parts ? strtolower( implode( '/', $parts ) ) . '/' : '';
		$file  = dirname( __DIR__ ) . '/includes/' . $dir . 'class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
