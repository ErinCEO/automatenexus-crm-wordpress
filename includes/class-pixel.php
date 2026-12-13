<?php
/**
 * The workspace's Meta pixel on the site: page views, product views, add to
 * cart, checkout and purchase (the purchase with the order's event ID, the one
 * the CRM sends from its server, so Meta counts it once).
 *
 * It loads only when the CRM has a pixel for the workspace, it is turned on,
 * and no other Meta plugin or pixel is on the site; and in the browser only
 * once the visitor's cookie plugin says yes (WordPress Consent API) or, with no
 * cookie plugin and "ask visitors in Europe first" on in the CRM, not for a
 * visitor whose device is set to a European time zone.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The pixel.
 */
final class Pixel {

	/** Plugins that put Meta's pixel on a site, by their main file. */
	const OTHER_PLUGINS = array(
		'facebook-for-woocommerce/facebook-for-woocommerce.php' => 'Meta for WooCommerce',
		'official-facebook-pixel/facebook-for-wordpress.php' => 'Meta pixel for WordPress',
		'pixelyoursite/facebook-pixel-master.php' => 'PixelYourSite',
		'pixelyoursite-pro/pixelyoursite-pro.php' => 'PixelYourSite Pro',
		'pixel-caffeine/pixel-caffeine.php'       => 'Pixel Caffeine',
		'pixel-manager-for-woocommerce/pixel-manager-for-woocommerce.php' => 'Pixel Manager for WooCommerce',
		'woocommerce-google-adwords-conversion-tracking-tag/wgact.php' => 'Pixel Manager for WooCommerce',
	);

	const SESSION_KEY = 'ancrm_pixel_events';

	/** The session's token for the browser's pull (a page cache cannot hold a nonce for a visitor). */
	const SESSION_TOKEN = 'ancrm_pixel_token';
	const PULL_COOKIE   = 'ancrm_px';

	/**
	 * Hooks the pixel.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wc_ajax_ancrm_pixel_events', array( __CLASS__, 'pull_events' ) );
	}

	/**
	 * Another Meta plugin on the site, by its main file and its name ('' and '' when none).
	 *
	 * @return array{slug:string,name:string}
	 */
	public static function other_meta_plugin() {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$found = array(
			'slug' => '',
			'name' => '',
		);
		foreach ( self::OTHER_PLUGINS as $file => $name ) {
			if ( in_array( $file, $active, true ) ) {
				$found = array(
					'slug' => $file,
					'name' => $name,
				);
				break;
			}
		}
		if ( '' === $found['slug'] ) {
			if ( class_exists( 'WC_Facebookcommerce' ) ) {
				$found = array(
					'slug' => 'facebook-for-woocommerce',
					'name' => 'Meta for WooCommerce',
				);
			} elseif ( class_exists( 'PixelYourSite\PYS' ) || defined( 'PYS_FREE_VERSION' ) || defined( 'PYS_VERSION' ) ) {
				$found = array(
					'slug' => 'pixelyoursite',
					'name' => 'PixelYourSite',
				);
			} elseif ( class_exists( 'FacebookPixelPlugin\FacebookForWordpress' ) ) {
				$found = array(
					'slug' => 'official-facebook-pixel',
					'name' => 'Meta pixel for WordPress',
				);
			}
		}

		/**
		 * Another plugin that puts a Meta pixel on the site, so this plugin adds none.
		 *
		 * @param array $found {slug, name}; both '' when there is none.
		 */
		$found = apply_filters( 'ancrm_other_meta_plugin', $found );
		return array(
			'slug' => isset( $found['slug'] ) ? (string) $found['slug'] : '',
			'name' => isset( $found['name'] ) ? (string) $found['name'] : '',
		);
	}

	/**
	 * Whether this plugin puts the pixel on the site.
	 *
	 * @return bool
	 */
	public static function active() {
		if ( ! Connection::is_connected() || ! Settings::tool( 'pixel' ) ) {
			return false;
		}
		$pixel = Connection::pixel();
		return '' !== $pixel['pixel_id'] && '' === self::other_meta_plugin()['slug'];
	}

	/**
	 * "Dataset 4402…1187".
	 *
	 * @param string $pixel_id The pixel's id.
	 * @return string
	 */
	public static function dataset_label( $pixel_id ) {
		$shown = strlen( $pixel_id ) > 10 ? substr( $pixel_id, 0, 4 ) . '…' . substr( $pixel_id, -4 ) : $pixel_id;
		/* translators: %s: a Meta dataset's id, shortened, such as "4402…1187". */
		return sprintf( __( 'Dataset %s', 'automatenexus-crm' ), $shown );
	}

	/**
	 * What decides whether the pixel loads, in words.
	 *
	 * @param bool $short For the Overview's card.
	 * @return string
	 */
	public static function consent_sentence( $short ) {
		$name = Consent::cookie_plugin_name();
		if ( Consent::asks() && ! Consent::has_cookie_plugin() ) {
			return $short
				/* translators: %s: a cookie plugin's name, such as "Complianz". */
				? sprintf( __( 'waits: %s gives no answer it can read', 'automatenexus-crm' ), $name )
				/* translators: %s: a cookie plugin's name, such as "Complianz". */
				: sprintf( __( '%s is on this site, but its answer cannot be read, so the pixel does not load. Add the "WP Consent API" plugin, which cookie plugins answer through.', 'automatenexus-crm' ), $name );
		}
		if ( Consent::has_cookie_plugin() ) {
			if ( '' !== $name ) {
				/* translators: %s: a cookie plugin's name, such as "Complianz". */
				return $short ? sprintf( __( 'asks %s before it loads', 'automatenexus-crm' ), $name ) : sprintf( __( 'Your cookie plugin (%s) decides. No answer, no pixel.', 'automatenexus-crm' ), $name );
			}
			return $short ? __( 'asks your cookie plugin before it loads', 'automatenexus-crm' ) : __( 'Your cookie plugin decides. No answer, no pixel.', 'automatenexus-crm' );
		}
		if ( Connection::pixel()['ask_in_europe'] ) {
			return $short
				? __( 'not for visitors in Europe until a cookie plugin asks them', 'automatenexus-crm' )
				: __( 'There is no cookie plugin on this site to ask visitors, and the CRM asks visitors in Europe first, so it does not load for visitors in Europe. Add a cookie plugin that speaks the WordPress Consent API (Complianz, CookieYes, Cookiebot) to ask them.', 'automatenexus-crm' );
		}
		return $short ? __( 'loads for every visitor', 'automatenexus-crm' ) : __( 'There is no cookie plugin on this site, so it loads for every visitor.', 'automatenexus-crm' );
	}

	/**
	 * The pixel's script and this page's events.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( ! self::active() ) {
			return;
		}
		$pixel = Connection::pixel();
		$woo   = class_exists( 'WooCommerce' );
		wp_enqueue_script( 'ancrm-pixel', ANCRM_URL . 'assets/js/pixel.js', array( Consent::SCRIPT ), ANCRM_VERSION, array( 'in_footer' => true ) );
		wp_add_inline_script(
			'ancrm-pixel',
			'window.ancrmPixel = ' . wp_json_encode(
				array(
					'id'          => $pixel['pixel_id'],
					'askInEurope' => $pixel['ask_in_europe'],
					'events'      => $woo ? Woo\Pixel_Events::for_page() : array(),
					'pull'        => $woo ? \WC_AJAX::get_endpoint( 'ancrm_pixel_events' ) : '',
					'pullCookie'  => self::PULL_COOKIE,
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Events made on the server (add to cart) for this visitor's browser to send.
	 *
	 * @param array $event name, data, id.
	 * @return void
	 */
	public static function queue_event( array $event ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session || 'denied' === Consent::state( 'marketing' ) ) {
			return;
		}
		$events   = (array) WC()->session->get( self::SESSION_KEY, array() );
		$events[] = $event;
		WC()->session->set( self::SESSION_KEY, array_slice( $events, -10 ) );
		$token = (string) WC()->session->get( self::SESSION_TOKEN, '' );
		if ( '' === $token ) {
			$token = bin2hex( random_bytes( 16 ) );
			WC()->session->set( self::SESSION_TOKEN, $token );
		}
		if ( ! headers_sent() ) {
			setcookie( self::PULL_COOKIE, $token, 0, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), false );
		}
	}

	/**
	 * The browser's pull (?wc-ajax=ancrm_pixel_events): this visitor's waiting events, once.
	 *
	 * @return void
	 */
	public static function pull_events() {
		nocache_headers();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- this token is the request's check: it is compared with the visitor's session below.
		$token = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		$kept  = function_exists( 'WC' ) && WC()->session ? (string) WC()->session->get( self::SESSION_TOKEN, '' ) : '';
		if ( ! self::active() || '' === $kept || ! hash_equals( $kept, $token ) ) {
			wp_send_json( array( 'events' => array() ), 403 );
		}
		$events = array();
		if ( function_exists( 'WC' ) && WC()->session ) {
			$events = (array) WC()->session->get( self::SESSION_KEY, array() );
			WC()->session->set( self::SESSION_KEY, array() );
		}
		if ( ! headers_sent() ) {
			setcookie( self::PULL_COOKIE, '', time() - YEAR_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), false );
		}
		wp_send_json( array( 'events' => array_values( $events ) ) );
	}

	/**
	 * A new browser event id.
	 *
	 * @return string
	 */
	public static function event_id() {
		return 'ancrm_' . bin2hex( random_bytes( 16 ) );
	}
}
