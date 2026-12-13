<?php
/**
 * The visitor's cookie answer, read through the WordPress Consent API, which
 * cookie plugins such as Complianz, CookieYes and Cookiebot speak; and what it
 * means for Meta. A site with a cookie plugin that gives no answer through the
 * Consent API counts as a no: there is a plugin asking visitors, and what they
 * said cannot be read.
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
		'complianz-gdpr/complianz-gpdr.php'     => 'Complianz',
		'complianz-gdpr-premium/complianz-gpdr-premium.php' => 'Complianz',
		'cookie-law-info/cookie-law-info.php'   => 'CookieYes',
		'cookiebot/cookiebot.php'               => 'Cookiebot',
		'gdpr-cookie-compliance/moove-gdpr.php' => 'GDPR Cookie Compliance',
		'cookie-notice/cookie-notice.php'       => 'Cookie Notice',
		'iubenda-cookie-law-solution/iubenda_cookie_solution.php' => 'iubenda',
		'real-cookie-banner/index.php'          => 'Real Cookie Banner',
		'borlabs-cookie/borlabs-cookie.php'     => 'Borlabs Cookie',
	);

	/** The countries "ask visitors in Europe first" is about: the EU, the EEA, the United Kingdom and Switzerland. */
	const EUROPE = array( 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'IS', 'LI', 'NO', 'GB', 'CH', 'GI', 'GG', 'JE', 'IM', 'AX', 'GF', 'GP', 'MQ', 'RE', 'YT', 'MF' );

	/** The plugin's scripts that read the answer. */
	const SCRIPT = 'ancrm-consent';

	/**
	 * Hooks the script that reads the answer in the browser, and tells the Consent API that this
	 * plugin asks it.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'wp_consent_api_registered_' . plugin_basename( ANCRM_FILE ), '__return_true' );
		add_action( 'init', array( __CLASS__, 'register_script' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'after_consent_api' ), 999 );
	}

	/**
	 * The script the pixel, visit capture and embeds read the visitor's answer through.
	 *
	 * @return void
	 */
	public static function register_script() {
		wp_register_script( self::SCRIPT, ANCRM_URL . 'assets/js/consent.js', array(), ANCRM_VERSION, array( 'in_footer' => true ) );
	}

	/**
	 * On the page, once every plugin has had its say: whether a cookie plugin asks visitors (the
	 * script takes no word of it as a yes, there is one), and the Consent API's own script first.
	 *
	 * @return void
	 */
	public static function after_consent_api() {
		$scripts = wp_scripts();
		$said    = implode( '', array_filter( (array) $scripts->get_data( self::SCRIPT, 'before' ), 'is_string' ) );
		if ( isset( $scripts->registered[ self::SCRIPT ] ) && false === strpos( $said, 'ancrmConsentConfig' ) ) {
			wp_add_inline_script( self::SCRIPT, 'window.ancrmConsentConfig = ' . wp_json_encode( array( 'asks' => self::asks() ) ) . ';', 'before' );
		}
		if ( isset( $scripts->registered['wp-consent-api'], $scripts->registered[ self::SCRIPT ] ) && ! in_array( 'wp-consent-api', $scripts->registered[ self::SCRIPT ]->deps, true ) ) {
			$scripts->registered[ self::SCRIPT ]->deps[] = 'wp-consent-api';
		}
	}

	/**
	 * Whether there is a cookie plugin on this site that asks visitors.
	 *
	 * @return bool
	 */
	public static function asks() {
		return self::has_cookie_plugin() || '' !== self::cookie_plugin_name();
	}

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
	 * @param string $category A Consent API category, such as marketing.
	 * @return string granted, denied (also: a cookie plugin whose answer cannot be read) or unknown (no cookie plugin asks).
	 */
	public static function state( $category = 'marketing' ) {
		if ( ! self::has_cookie_plugin() ) {
			return self::asks() ? 'denied' : 'unknown';
		}
		return wp_has_consent( $category ) ? 'granted' : 'denied';
	}

	/**
	 * What the CRM is told about sending this visitor's purchase or lead to Meta: `denied` unless
	 * the owner turned that on and the visitor did not say no. With no cookie plugin to ask them
	 * and "ask visitors in Europe first" on in the CRM, `denied` too unless they are known to be
	 * somewhere else.
	 *
	 * @param bool   $turned_on Whether the owner turned it on.
	 * @param string $country   The visitor's country (two letters), '' when not known.
	 * @return string granted, denied or unknown.
	 */
	public static function for_meta( $turned_on, $country = '' ) {
		if ( ! $turned_on ) {
			return 'denied';
		}
		$state = self::state( 'marketing' );
		if ( 'unknown' !== $state || ! Connection::pixel()['ask_in_europe'] ) {
			return $state;
		}
		return '' === $country || in_array( strtoupper( $country ), self::EUROPE, true ) ? 'denied' : 'unknown';
	}
}
