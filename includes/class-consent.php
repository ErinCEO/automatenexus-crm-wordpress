<?php
/**
 * The visitor's cookie answer, read through the WordPress Consent API, which
 * cookie plugins such as Complianz, CookieYes and Cookiebot speak.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * Consent.
 */
final class Consent {

	/** Cookie plugins that answer through the Consent API, by their main file. */
	const KNOWN = array(
		'complianz-gdpr/complianz-gpdr.php'                     => 'Complianz',
		'complianz-gdpr-premium/complianz-gpdr-premium.php'     => 'Complianz',
		'cookie-law-info/cookie-law-info.php'                   => 'CookieYes',
		'cookiebot/cookiebot.php'                               => 'Cookiebot',
		'gdpr-cookie-compliance/moove-gdpr.php'                 => 'GDPR Cookie Compliance',
		'cookie-notice/cookie-notice.php'                       => 'Cookie Notice',
		'iubenda-cookie-law-solution/iubenda_cookie_solution.php' => 'iubenda',
		'real-cookie-banner/index.php'                          => 'Real Cookie Banner',
		'borlabs-cookie/borlabs-cookie.php'                     => 'Borlabs Cookie',
	);

	/**
	 * Whether a cookie plugin decides through the Consent API (it has set a consent type).
	 *
	 * @return bool
	 */
	public static function has_cookie_plugin() {
		if ( ! function_exists( 'wp_has_consent' ) ) {
			return false;
		}
		if ( function_exists( 'wp_get_consent_type' ) ) {
			return (bool) wp_get_consent_type();
		}
		return true;
	}

	/**
	 * The cookie plugin's name, '' when it is not one this plugin knows.
	 *
	 * @return string
	 */
	public static function cookie_plugin_name() {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( self::KNOWN as $file => $name ) {
			if ( in_array( $file, $active, true ) ) {
				return $name;
			}
		}
		return '';
	}

	/**
	 * The visitor's answer for a category, as the CRM takes it.
	 *
	 * @param string $category marketing, statistics …
	 * @return string granted, denied or unknown (no cookie plugin asks).
	 */
	public static function state( $category = 'marketing' ) {
		if ( ! self::has_cookie_plugin() ) {
			return 'unknown';
		}
		return wp_has_consent( $category ) ? 'granted' : 'denied';
	}
}
