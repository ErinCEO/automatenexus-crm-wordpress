<?php
/**
 * What went wrong on the site's side, in WooCommerce's log (WooCommerce,
 * Status, Logs, source "automatenexus-crm") when it is there.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's log.
 */
final class Log {

	/**
	 * Notes an error.
	 *
	 * @param string $message What happened.
	 * @return void
	 */
	public static function error( $message ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( $message, array( 'source' => 'automatenexus-crm' ) );
		}

		/**
		 * Fires when the plugin notes an error.
		 *
		 * @param string $message What happened.
		 */
		do_action( 'ancrm_error', $message );
	}
}
