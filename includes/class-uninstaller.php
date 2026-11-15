<?php
/**
 * What uninstall.php does, on every site of a network.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The uninstaller (it needs nothing else of the plugin, which is not loaded when it runs).
 */
final class Uninstaller {

	const HOOKS = array( 'ancrm_send', 'ancrm_history_batch', 'ancrm_cart_check', 'ancrm_cart_sweep', 'ancrm_daily' );

	/**
	 * Removes the plugin from the site, or from every site of the network.
	 *
	 * @return void
	 */
	public static function run() {
		if ( is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::run_site();
				restore_current_blog();
			}
			return;
		}
		self::run_site();
	}

	/**
	 * Removes the plugin from one site.
	 *
	 * @return void
	 */
	public static function run_site() {
		global $wpdb;

		self::tell_crm();

		foreach ( self::HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) && class_exists( 'ActionScheduler' ) && \ActionScheduler::is_initialized() ) {
			as_unschedule_all_actions( '', array(), 'automatenexus-crm' );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing the plugin's own tables, options and meta on uninstall.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'ancrm_events' ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'ancrm_carts' ) );

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'ancrm_' ) . '%', $wpdb->esc_like( '_transient_ancrm_' ) . '%', $wpdb->esc_like( '_transient_timeout_ancrm_' ) . '%' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_ancrm_' ) . '%' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'ancrm_' ) . '%' ) );

		$orders_meta = $wpdb->prefix . 'wc_orders_meta';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orders_meta ) ) ) === $orders_meta ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $orders_meta, $wpdb->esc_like( '_ancrm_' ) . '%' ) );
		}
		// phpcs:enable

		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Tells the CRM the site is gone, so its key stops working (a short wait; nothing depends on the answer).
	 *
	 * @return void
	 */
	private static function tell_crm() {
		$key = get_option( 'ancrm_key', '' );
		if ( ! is_string( $key ) || ! preg_match( '/^ans_[0-9a-f]{48}$/', $key ) ) {
			return;
		}
		if ( self::is_copy() ) {
			// A copy of the connected site (a staging site) being cleaned up must not switch off the live site's key.
			return;
		}
		wp_remote_post(
			Endpoints::site_function(),
			array(
				'timeout'     => 5,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'   => 'application/json',
					'Authorization'  => 'Bearer ' . $key,
					'X-ANCRM-Plugin' => self::version(),
				),
				'body'        => wp_json_encode( array( 'action' => 'disconnect' ) ),
				'data_format' => 'body',
			)
		);
	}

	/**
	 * Whether this site is at another address than the one it was connected at, and nobody said it
	 * moved (Connection::is_copy(), which is not loaded here).
	 *
	 * @return bool
	 */
	private static function is_copy() {
		$remote = get_option( 'ancrm_remote', array() );
		$then   = is_array( $remote ) && isset( $remote['connection']['site_url'] ) ? (string) $remote['connection']['site_url'] : '';
		$bare   = static function ( $url ) {
			$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
			return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		};
		if ( '' === $bare( $then ) ) {
			return false;
		}
		$now   = $bare( (string) get_option( 'home' ) );
		$moved = (string) get_option( 'ancrm_moved_to', '' );
		return $bare( $then ) !== $now && $moved !== $now;
	}

	/**
	 * The plugin's version, from its header (the plugin itself is not loaded here).
	 *
	 * @return string
	 */
	private static function version() {
		$data = get_file_data( dirname( __DIR__ ) . '/automatenexus-crm.php', array( 'version' => 'Version' ) );
		return isset( $data['version'] ) ? (string) $data['version'] : '';
	}
}
