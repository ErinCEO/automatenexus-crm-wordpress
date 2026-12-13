<?php
/**
 * Ad and visit capture: the first page of a visit, where the visitor came
 * from, and the ad click and campaign tags they arrived with, kept 90 days in
 * this site's own cookie (assets/js/visit.js writes it; with a cookie plugin,
 * only once the visitor says yes, and it is removed when they say no) and sent
 * with orders, carts and form entries.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The visit.
 */
final class Visit {

	const COOKIE = 'ancrm_visit';
	const DAYS   = 90;

	/** The ad networks' click ids and the ad's id, as the CRM's embed passes them. */
	const CLICK_IDS = array( 'fbclid', 'gclid', 'gbraid', 'wbraid', 'ttclid', 'li_fat_id', 'msclkid', 'epik', 'ScCid', 'twclid', 'ad_id', 'hsa_ad' );

	const UTM = array( 'source', 'medium', 'campaign', 'content', 'term' );

	/**
	 * Hooks the capture script.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * The capture script, on every page while the site is connected and capture is on.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( ! Connection::is_connected() || ! Settings::tool( 'capture' ) ) {
			return;
		}
		wp_enqueue_script( 'ancrm-visit', ANCRM_URL . 'assets/js/visit.js', array( Consent::SCRIPT ), ANCRM_VERSION, array( 'in_footer' => true ) );
		wp_add_inline_script(
			'ancrm-visit',
			'window.ancrmVisit = ' . wp_json_encode(
				array(
					'cookie' => self::COOKIE,
					'days'   => self::DAYS,
					'secure' => is_ssl(),
					'path'   => COOKIEPATH ? COOKIEPATH : '/',
				)
			) . ';',
			'before'
		);
	}

	/**
	 * The visit as the contract sends it, from the cookie: empty while visit capture is off, and
	 * for a visitor who does not allow marketing cookies (any more).
	 *
	 * @return array{landing_page:string,referrer:string,first_seen_at:?string,utm:object,click_ids:object}
	 */
	public static function current() {
		if ( ! Settings::tool( 'capture' ) || 'denied' === Consent::state( 'marketing' ) ) {
			return self::clean( array() );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, decoded here; clean() keeps only known fields, each sanitized.
		$raw = isset( $_COOKIE[ self::COOKIE ] ) ? (string) wp_unslash( $_COOKIE[ self::COOKIE ] ) : '';
		if ( '' === $raw || strlen( $raw ) > 4096 ) {
			return self::clean( array() );
		}
		$data = json_decode( $raw, true );
		return self::clean( is_array( $data ) ? $data : array() );
	}

	/**
	 * A visit, cleaned: addresses that are web addresses, known tags only, short values.
	 *
	 * @param array $data A visit as kept or sent.
	 * @return array
	 */
	public static function clean( array $data ) {
		$utm = array();
		if ( isset( $data['utm'] ) && is_array( $data['utm'] ) ) {
			foreach ( self::UTM as $key ) {
				if ( isset( $data['utm'][ $key ] ) && is_scalar( $data['utm'][ $key ] ) && '' !== (string) $data['utm'][ $key ] ) {
					$utm[ $key ] = mb_substr( sanitize_text_field( (string) $data['utm'][ $key ] ), 0, 200 );
				}
			}
		}
		$clicks = array();
		if ( isset( $data['click_ids'] ) && is_array( $data['click_ids'] ) ) {
			foreach ( self::CLICK_IDS as $key ) {
				if ( isset( $data['click_ids'][ $key ] ) && is_scalar( $data['click_ids'][ $key ] ) && '' !== (string) $data['click_ids'][ $key ] ) {
					$clicks[ $key ] = mb_substr( sanitize_text_field( (string) $data['click_ids'][ $key ] ), 0, 500 );
				}
			}
		}
		$seen = isset( $data['first_seen_at'] ) && is_string( $data['first_seen_at'] ) ? strtotime( $data['first_seen_at'] ) : false;

		return array(
			'landing_page'  => self::web_address( isset( $data['landing_page'] ) ? $data['landing_page'] : '' ),
			'referrer'      => self::web_address( isset( $data['referrer'] ) ? $data['referrer'] : '' ),
			'first_seen_at' => $seen ? gmdate( 'Y-m-d\TH:i:s\Z', $seen ) : null,
			'utm'           => (object) $utm,
			'click_ids'     => (object) $clicks,
		);
	}

	/**
	 * Whether a visit says nothing.
	 *
	 * @param array $visit A cleaned visit.
	 * @return bool
	 */
	public static function is_empty( array $visit ) {
		return '' === $visit['landing_page'] && '' === $visit['referrer'] && ! get_object_vars( $visit['utm'] ) && ! get_object_vars( $visit['click_ids'] );
	}

	/**
	 * A visit kept on an order (an array), as the contract sends it (objects).
	 *
	 * @param mixed $kept What was kept.
	 * @return array
	 */
	public static function from_kept( $kept ) {
		if ( ! is_array( $kept ) ) {
			return self::clean( array() );
		}
		$kept['utm']       = isset( $kept['utm'] ) ? (array) $kept['utm'] : array();
		$kept['click_ids'] = isset( $kept['click_ids'] ) ? (array) $kept['click_ids'] : array();
		return self::clean( $kept );
	}

	/**
	 * A visit as it is kept on an order or cart (arrays, which WordPress stores as they are).
	 *
	 * @param array $visit A cleaned visit.
	 * @return array
	 */
	public static function to_kept( array $visit ) {
		$visit['utm']       = get_object_vars( $visit['utm'] );
		$visit['click_ids'] = get_object_vars( $visit['click_ids'] );
		return $visit;
	}

	/**
	 * What says to Meta which browser this is (Meta's cookies, the visitor's address and browser),
	 * with the answer for Meta. Nothing of it is read unless the visitor said yes.
	 *
	 * @param array  $visit  The visit (its fbclid makes fbc when Meta's own cookie is not there).
	 * @param string $answer What Consent::for_meta() said.
	 * @return array{fbp:string,fbc:string,consent:string,ip:string,user_agent:string}
	 */
	public static function browser( array $visit, $answer ) {
		if ( 'granted' !== $answer ) {
			return array(
				'fbp'        => '',
				'fbc'        => '',
				'consent'    => 'unknown' === $answer ? 'unknown' : 'denied',
				'ip'         => '',
				'user_agent' => '',
			);
		}
		$fbp = isset( $_COOKIE['_fbp'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_fbp'] ) ) : '';
		$fbc = isset( $_COOKIE['_fbc'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['_fbc'] ) ) : '';
		if ( ! preg_match( '/^fb\.\d\.\d+\.\d+$/', $fbp ) ) {
			$fbp = '';
		}
		if ( ! preg_match( '/^fb\.\d\.\d+\.[A-Za-z0-9_.-]+$/', $fbc ) ) {
			$fbc = '';
		}
		$clicks = get_object_vars( $visit['click_ids'] );
		if ( '' === $fbc && ! empty( $clicks['fbclid'] ) ) {
			$seen = $visit['first_seen_at'] ? strtotime( $visit['first_seen_at'] ) : time();
			$fbc  = 'fb.1.' . ( (int) $seen * 1000 ) . '.' . preg_replace( '/[^A-Za-z0-9_.-]/', '', $clicks['fbclid'] );
		}
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		return array(
			'fbp'        => $fbp,
			'fbc'        => $fbc,
			'consent'    => 'granted',
			'ip'         => self::ip(),
			'user_agent' => mb_substr( $agent, 0, 512 ),
		);
	}

	/**
	 * A page's address without a WooCommerce order's key, which opens the order to whoever has it.
	 *
	 * @param string $url The address.
	 * @return string
	 */
	public static function without_order_key( $url ) {
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' === $query ) {
			return $url;
		}
		parse_str( $query, $args );
		return isset( $args['key'] ) && is_string( $args['key'] ) && 0 === strpos( $args['key'], 'wc_order_' ) ? remove_query_arg( 'key', $url ) : $url;
	}

	/**
	 * A page's address without the ad click and campaign tags the visitor arrived with.
	 *
	 * @param string $url The address.
	 * @return string
	 */
	public static function without_tags( $url ) {
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' === $query ) {
			return $url;
		}
		parse_str( $query, $args );
		$tags = array();
		foreach ( array_keys( $args ) as $key ) {
			$key = (string) $key;
			if ( in_array( $key, self::CLICK_IDS, true ) || 0 === strpos( $key, 'utm_' ) ) {
				$tags[] = $key;
			}
		}
		return $tags ? remove_query_arg( $tags, $url ) : $url;
	}

	/**
	 * The visitor's address, as WooCommerce reads it when it is active.
	 *
	 * @return string
	 */
	public static function ip() {
		if ( class_exists( 'WC_Geolocation' ) ) {
			$ip = \WC_Geolocation::get_ip_address();
			return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
		}
		foreach ( array( 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ) as $header ) {
			if ( empty( $_SERVER[ $header ] ) ) {
				continue;
			}
			$value = sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
			$first = trim( current( explode( ',', $value ) ) );
			if ( filter_var( $first, FILTER_VALIDATE_IP ) ) {
				return $first;
			}
		}
		return '';
	}

	/**
	 * A web address of sensible length, or ''.
	 *
	 * @param mixed $value The address.
	 * @return string
	 */
	private static function web_address( $value ) {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 2000 ) {
			return '';
		}
		$url = esc_url_raw( $value, array( 'http', 'https' ) );
		return is_string( $url ) ? $url : '';
	}
}
