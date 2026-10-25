<?php
/**
 * The one notice after activation, "Connect your CRM": dismissible, and gone
 * once the site is connected.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * Admin notices.
 */
final class Notices {

	const DISMISSED = 'ancrm_connect_notice_dismissed';

	/**
	 * Hooks the notice and its dismissal.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_notices', array( __CLASS__, 'connect_notice' ) );
		add_action( 'wp_ajax_ancrm_dismiss_notice', array( __CLASS__, 'dismiss' ) );
	}

	/**
	 * "Connect your CRM", for people who can connect the site, away from the plugin's own screens.
	 *
	 * @return void
	 */
	public static function connect_notice() {
		if ( ! get_option( Installer::NOTICE_OPTION ) || '' !== Connection::key() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), self::DISMISSED, true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && false !== strpos( (string) $screen->id, Admin::SLUG ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info is-dismissible ancrm-connect-notice" data-nonce="%1$s"><p><strong>%2$s</strong> %3$s</p><p><a class="button button-primary" href="%4$s">%5$s</a></p></div>',
			esc_attr( wp_create_nonce( 'ancrm_dismiss_notice' ) ),
			esc_html__( 'AutomateNexus CRM is installed.', 'automatenexus-crm' ),
			esc_html__( 'Connect your CRM to add your forms, booking pages and site chat to this site, and to send your WooCommerce customers and orders to the CRM.', 'automatenexus-crm' ),
			esc_url( Admin::url() ),
			esc_html__( 'Connect your CRM', 'automatenexus-crm' )
		);
		wp_enqueue_script( 'ancrm-notice', ANCRM_URL . 'assets/js/notice.js', array(), ANCRM_VERSION, true );
	}

	/**
	 * The notice was closed: it stays closed for this person.
	 *
	 * @return void
	 */
	public static function dismiss() {
		check_ajax_referer( 'ancrm_dismiss_notice', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		update_user_meta( get_current_user_id(), self::DISMISSED, 1 );
		wp_send_json_success();
	}
}
