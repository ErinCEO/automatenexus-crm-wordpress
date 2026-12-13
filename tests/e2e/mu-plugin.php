<?php
/**
 * Plugin Name: AutomateNexus CRM browser tests
 * Description: Helpers for the browser tests only (mapped into the wp-env site by .wp-env.json; never shipped).
 *
 * @package AutomateNexus\CRM\Tests
 */

defined( 'ABSPATH' ) || exit;

// A cookie plugin that asks visitors, answering through the WP Consent API as they do: the visitor's
// answer is the cookie e2e_marketing (yes), and window.e2eAnswer( true ) gives another on the page.
if ( get_option( 'ancrm_e2e_cookie_plugin' ) && ! function_exists( 'wp_has_consent' ) ) {
	/**
	 * How it asks.
	 *
	 * @return string
	 */
	function wp_get_consent_type() {
		return 'optin';
	}

	/**
	 * What the visitor answered.
	 *
	 * @param string $category The category.
	 * @return bool
	 */
	function wp_has_consent( $category ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return 'functional' === $category || ( isset( $_COOKIE['e2e_marketing'] ) && 'yes' === $_COOKIE['e2e_marketing'] );
	}

	add_action(
		'wp_enqueue_scripts',
		static function () {
			wp_register_script( 'wp-consent-api', '', array(), '1', true );
			wp_enqueue_script( 'wp-consent-api' );
			wp_add_inline_script(
				'wp-consent-api',
				"window.wp_consent_type = 'optin';
				window.wp_has_consent = function ( category ) { return category === 'functional' || /(^|; )e2e_marketing=yes/.test( document.cookie ); };
				window.e2eAnswer = function ( yes ) {
					document.cookie = 'e2e_marketing=' + ( yes ? 'yes' : 'no' ) + ';path=/';
					document.dispatchEvent( new CustomEvent( 'wp_listen_for_consent_change', { detail: { marketing: yes ? 'allow' : 'deny' } } ) );
				};"
			);
		}
	);
}

add_action(
	'rest_api_init',
	static function () {
		$route = static function ( $path, $callback ) {
			register_rest_route(
				'ancrm-e2e/v1',
				$path,
				array(
					'methods'             => 'POST',
					'callback'            => $callback,
					'permission_callback' => '__return_true',
				)
			);
		};

		// Sends what is waiting now, instead of waiting for the background job.
		$route(
			'/send',
			static function () {
				delete_option( 'ancrm_send_lock' );
				\AutomateNexus\CRM\Sender::run();
				return rest_ensure_response( array( 'waiting' => \AutomateNexus\CRM\Queue::waiting() ) );
			}
		);

		// Makes the followed carts $minutes old, looks at them, and sends.
		$route(
			'/carts/age',
			static function ( WP_REST_Request $request ) {
				global $wpdb;
				$minutes = (int) $request->get_param( 'minutes' );
				$table   = \AutomateNexus\CRM\Installer::carts_table();
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET updated_at = %s WHERE status IN (\'open\', \'ordered\')', $table, gmdate( 'Y-m-d H:i:s', time() - $minutes * MINUTE_IN_SECONDS ) ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i', $table ) ) as $id ) {
					\AutomateNexus\CRM\Woo\Carts::check( (int) $id );
				}
				delete_option( 'ancrm_send_lock' );
				\AutomateNexus\CRM\Sender::run();
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return rest_ensure_response( $wpdb->get_results( $wpdb->prepare( 'SELECT cart_key, status, email FROM %i', $table ) ) );
			}
		);

		// The site's owner turns on these of what is off until they do, and turns the rest of it off.
		$route(
			'/tools',
			static function ( $request ) {
				$tools = \AutomateNexus\CRM\Settings::tools();
				foreach ( array( 'pixel', 'capture', 'meta_purchases', 'meta_leads' ) as $name ) {
					$tools[ $name ] = true === $request->get_param( $name );
				}
				\AutomateNexus\CRM\Settings::save_tools( $tools );
				\AutomateNexus\CRM\Settings::push();
				return rest_ensure_response( array( 'ok' => true ) );
			}
		);

		// A cookie plugin asks visitors on this site, or does not any more.
		$route(
			'/cookie-plugin',
			static function ( $request ) {
				update_option( 'ancrm_e2e_cookie_plugin', true === $request->get_param( 'on' ) );
				return rest_ensure_response( array( 'ok' => true ) );
			}
		);

		// A page with this on it.
		$route(
			'/page',
			static function ( $request ) {
				$id = wp_insert_post(
					array(
						'post_type'    => 'page',
						'post_status'  => 'publish',
						'post_title'   => 'A page for a test',
						'post_content' => wp_kses_post( (string) $request->get_param( 'content' ) ),
					)
				);
				return rest_ensure_response( array( 'link' => get_permalink( $id ) ) );
			}
		);

		// Back to a site that was never connected.
		$route(
			'/reset',
			static function () {
				global $wpdb;
				foreach ( array( 'ancrm_key', 'ancrm_remote', 'ancrm_status', 'ancrm_settings', 'ancrm_tools', 'ancrm_settings_unsent', 'ancrm_history', 'ancrm_history_done_for', 'ancrm_counts', 'ancrm_meta_auto', 'ancrm_send_lock', 'ancrm_last_connection' ) as $option ) {
					delete_option( $option );
				}
				delete_option( 'ancrm_e2e_cookie_plugin' );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', \AutomateNexus\CRM\Installer::events_table() ) );
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', \AutomateNexus\CRM\Installer::carts_table() ) );
				// phpcs:enable
				\AutomateNexus\CRM\Cache::flush();
				update_option( \AutomateNexus\CRM\Installer::NOTICE_OPTION, 1, false );
				return rest_ensure_response( array( 'ok' => true ) );
			}
		);
	}
);
