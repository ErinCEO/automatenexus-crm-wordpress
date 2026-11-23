<?php
/**
 * Plugin Name: AutomateNexus CRM browser tests
 * Description: Helpers for the browser tests only (mapped into the wp-env site by .wp-env.json; never shipped).
 *
 * @package AutomateNexus\CRM\Tests
 */

defined( 'ABSPATH' ) || exit;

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

		// The site's owner turns on the pixel and visit capture.
		$route(
			'/tools-on',
			static function () {
				\AutomateNexus\CRM\Settings::save_tools( array_merge( \AutomateNexus\CRM\Settings::tools(), array( 'pixel' => true, 'capture' => true ) ) );
				return rest_ensure_response( array( 'ok' => true ) );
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
