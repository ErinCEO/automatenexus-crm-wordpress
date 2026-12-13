<?php
/**
 * The CRM's addresses: the app (pages a visitor or the site owner opens) and
 * its functions (what this site's server calls).
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * Addresses of the CRM.
 */
final class Endpoints {

	const DEFAULT_APP = 'https://app.automatenexuscrm.com';

	/**
	 * The app's address, without a trailing slash.
	 *
	 * @return string
	 */
	public static function app() {
		$app = defined( 'ANCRM_APP_URL' ) ? (string) ANCRM_APP_URL : self::DEFAULT_APP;
		return untrailingslashit( $app );
	}

	/**
	 * The app's origin (scheme, host and port), which embedded pages post their height from.
	 *
	 * @return string
	 */
	public static function app_origin() {
		$parts = wp_parse_url( self::app() );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return self::DEFAULT_APP;
		}
		$origin = $parts['scheme'] . '://' . $parts['host'];
		if ( ! empty( $parts['port'] ) ) {
			$origin .= ':' . $parts['port'];
		}
		return $origin;
	}

	/**
	 * The app's host, for wp_safe_redirect().
	 *
	 * @return string
	 */
	public static function app_host() {
		$host = wp_parse_url( self::app(), PHP_URL_HOST );
		return is_string( $host ) ? $host : '';
	}

	/**
	 * Where the site's server calls the CRM.
	 *
	 * @return string
	 */
	public static function site_function() {
		$base = defined( 'ANCRM_API_URL' ) ? (string) ANCRM_API_URL : self::app() . '/functions/v1';
		return untrailingslashit( $base ) . '/wordpress-site';
	}

	/**
	 * A page of the app.
	 *
	 * @param string $path The path, starting with a slash.
	 * @return string
	 */
	public static function page( $path ) {
		return self::app() . $path;
	}

	/**
	 * A CRM form's public page.
	 *
	 * @param string $form_id The form's id.
	 * @return string
	 */
	public static function form( $form_id ) {
		return self::app() . '/form/' . rawurlencode( $form_id );
	}

	/**
	 * A booking page, as it is shown inside another site.
	 *
	 * @param string $slug The booking page's address name.
	 * @return string
	 */
	public static function booking( $slug ) {
		return self::app() . '/book/' . rawurlencode( $slug ) . '?embed=true';
	}

	/**
	 * A form or booking page that tells Meta nothing: its own pixel does not load, and the CRM
	 * sends Meta nothing of what comes in through it (the page reads ax_consent).
	 *
	 * @param string $url The page's address.
	 * @return string
	 */
	public static function without_meta( $url ) {
		return add_query_arg( 'ax_consent', 'denied', $url );
	}

	/**
	 * Where a form is changed in the CRM.
	 *
	 * @param string $form_id The form's id.
	 * @return string
	 */
	public static function form_builder( $form_id ) {
		return self::app() . '/content/forms/builder/' . rawurlencode( $form_id );
	}

	/**
	 * The site chat script.
	 *
	 * @return string
	 */
	public static function messenger_script() {
		return self::app() . '/messenger.js';
	}

	/**
	 * Where the free trial starts.
	 *
	 * @return string
	 */
	public static function trial() {
		return self::app() . '/subscribe/starter';
	}

	/**
	 * The service's privacy policy.
	 *
	 * @return string
	 */
	public static function privacy() {
		return 'https://automatenexuscrm.com/privacy';
	}

	/**
	 * The service's terms.
	 *
	 * @return string
	 */
	public static function terms() {
		return 'https://automatenexuscrm.com/terms';
	}
}
