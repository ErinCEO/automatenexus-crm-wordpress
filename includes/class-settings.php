<?php
/**
 * The plugin's settings.
 *
 * The store's settings are the contract's Settings: changed here, and a copy
 * sent to the CRM (the `settings` action), whose server-side rules read it.
 * The site tools (chat, pixel, visit capture, which forms of other plugins are
 * sent) stay on this site. What may go to Meta through the CRM (purchases,
 * leads) is off until the owner turns it on here: the CRM's copy of the
 * settings never turns it on.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * Settings.
 */
final class Settings {

	const STORE_OPTION = 'ancrm_settings';
	const TOOLS_OPTION = 'ancrm_tools';
	const DIRTY_OPTION = 'ancrm_settings_unsent';
	const META_AUTO    = 'ancrm_meta_auto';

	const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

	/**
	 * The store's settings as the contract names them, with their defaults.
	 *
	 * @return array
	 */
	public static function store_defaults() {
		return array(
			'sync'         => array(
				'customers' => true,
				'orders'    => true,
				'carts'     => true,
			),
			'cart_minutes' => 60,
			'buyer_tags'   => array(),
			'cart_tags'    => array(),
			'form_plugins' => true,
		);
	}

	/**
	 * The site tools, with their defaults.
	 *
	 * @return array
	 */
	public static function tools_defaults() {
		return array(
			'chat'           => false,
			'chat_where'     => 'all',
			'chat_pages'     => array(),
			'pixel'          => false,
			'capture'        => false,
			'meta_purchases' => false,
			'meta_leads'     => false,
			'forms_off'      => array(),
		);
	}

	/**
	 * The store's settings.
	 *
	 * @return array
	 */
	public static function store() {
		return self::clean_store( get_option( self::STORE_OPTION, array() ) );
	}

	/**
	 * One store setting.
	 *
	 * @param string $name A top-level key of the store's settings.
	 * @return mixed
	 */
	public static function get( $name ) {
		$store = self::store();
		return isset( $store[ $name ] ) ? $store[ $name ] : null;
	}

	/**
	 * Whether one kind of store data is sent (customers, orders, carts).
	 *
	 * @param string $kind customers, orders or carts.
	 * @return bool
	 */
	public static function syncs( $kind ) {
		$sync = self::get( 'sync' );
		return ! empty( $sync[ $kind ] );
	}

	/**
	 * The site tools.
	 *
	 * @return array
	 */
	public static function tools() {
		return self::clean_tools( get_option( self::TOOLS_OPTION, array() ) );
	}

	/**
	 * One site tool's setting.
	 *
	 * @param string $name A key of the tools.
	 * @return mixed
	 */
	public static function tool( $name ) {
		$tools = self::tools();
		return isset( $tools[ $name ] ) ? $tools[ $name ] : null;
	}

	/**
	 * Saves the store's settings and sends them to the CRM.
	 *
	 * @param array $settings The new settings (cleaned here).
	 * @return bool Whether the CRM has them.
	 */
	public static function save_store( array $settings ) {
		update_option( self::STORE_OPTION, self::clean_store( $settings ) );
		return self::push();
	}

	/**
	 * Saves the site tools.
	 *
	 * @param array $tools The new tools (cleaned here).
	 * @return void
	 */
	public static function save_tools( array $tools ) {
		update_option( self::TOOLS_OPTION, self::clean_tools( $tools ) );
	}

	/**
	 * Sends the store's settings to the CRM; when it cannot be reached they are sent later.
	 *
	 * @return bool Whether the CRM has them.
	 */
	public static function push() {
		if ( ! Connection::is_connected() ) {
			update_option( self::DIRTY_OPTION, 1, false );
			return false;
		}
		$response = Api::call( 'settings', array( 'settings' => self::for_crm() ) );
		if ( $response->ok() ) {
			delete_option( self::DIRTY_OPTION );
			return true;
		}
		update_option( self::DIRTY_OPTION, 1, false );
		return false;
	}

	/**
	 * Sends the settings again when an earlier send did not reach the CRM.
	 *
	 * @return void
	 */
	public static function push_if_unsent() {
		if ( get_option( self::DIRTY_OPTION ) ) {
			self::push();
		}
	}

	/**
	 * What the CRM's copy should hold, as JSON objects.
	 *
	 * @return array
	 */
	public static function for_crm() {
		$store = self::store();
		return array(
			'sync'           => array(
				'customers' => (bool) $store['sync']['customers'],
				'orders'    => (bool) $store['sync']['orders'],
				'carts'     => (bool) $store['sync']['carts'],
			),
			'cart_minutes'   => (int) $store['cart_minutes'],
			'buyer_tags'     => array_values( $store['buyer_tags'] ),
			'cart_tags'      => array_values( $store['cart_tags'] ),
			// The contract's word for "the CRM sends none" is "other".
			'meta_purchases' => self::tool( 'meta_purchases' ) ? 'crm' : 'other',
			'form_plugins'   => (bool) $store['form_plugins'],
		);
	}

	/**
	 * What to do with the CRM's copy that hello returned: a site that has never
	 * saved settings takes it (a site connected again keeps what it had); a
	 * site whose settings differ sends its own, as this site is where they are
	 * changed. Whether purchases go to Meta is never taken from the CRM: only
	 * the owner turns that on, on this site.
	 *
	 * @param array $crm The CRM's copy.
	 * @return void
	 */
	public static function reconcile( array $crm ) {
		if ( false === get_option( self::STORE_OPTION, false ) ) {
			update_option( self::STORE_OPTION, self::clean_store( $crm ) );
			delete_option( self::DIRTY_OPTION );
		}
		$sends = isset( $crm['meta_purchases'] ) && 'other' === $crm['meta_purchases'] ? 'other' : 'crm';
		if ( self::clean_store( $crm ) !== self::store() || self::for_crm()['meta_purchases'] !== $sends ) {
			self::push();
		}
	}

	/**
	 * Turns off what the owner turned on for one workspace's Meta (the pixel, purchases and leads
	 * to Meta): the site is now connected to another, which they have not said yes to.
	 *
	 * @return void
	 */
	public static function forget_meta() {
		self::save_tools(
			array_merge(
				self::tools(),
				array(
					'pixel'          => false,
					'meta_purchases' => false,
					'meta_leads'     => false,
				)
			)
		);
	}

	/**
	 * Turns "Purchases to Meta" off the first time another Meta plugin is found
	 * on the site (the owner may turn it on again).
	 *
	 * @return void
	 */
	public static function follow_other_meta_plugin() {
		$other = Pixel::other_meta_plugin();
		if ( '' === $other['slug'] ) {
			return;
		}
		if ( get_option( self::META_AUTO ) === $other['slug'] ) {
			return;
		}
		update_option( self::META_AUTO, $other['slug'], false );
		if ( self::tool( 'meta_purchases' ) ) {
			self::save_tools( array_merge( self::tools(), array( 'meta_purchases' => false ) ) );
			self::push();
		}
	}

	/**
	 * The store's settings, cleaned as the CRM cleans them (cleanSettings).
	 *
	 * @param mixed $raw Settings from a form, an option or the CRM.
	 * @return array
	 */
	public static function clean_store( $raw ) {
		$defaults = self::store_defaults();
		$raw      = is_array( $raw ) ? $raw : array();
		$sync     = isset( $raw['sync'] ) && is_array( $raw['sync'] ) ? $raw['sync'] : array();
		$flag     = static function ( $value, $fallback ) {
			return is_bool( $value ) ? $value : ( null === $value ? $fallback : (bool) $value );
		};
		$minutes  = isset( $raw['cart_minutes'] ) && is_numeric( $raw['cart_minutes'] ) ? (int) round( (float) $raw['cart_minutes'] ) : 60;

		return array(
			'sync'         => array(
				'customers' => $flag( isset( $sync['customers'] ) ? $sync['customers'] : null, $defaults['sync']['customers'] ),
				'orders'    => $flag( isset( $sync['orders'] ) ? $sync['orders'] : null, $defaults['sync']['orders'] ),
				'carts'     => $flag( isset( $sync['carts'] ) ? $sync['carts'] : null, $defaults['sync']['carts'] ),
			),
			'cart_minutes' => min( 1440, max( 15, $minutes ) ),
			'buyer_tags'   => self::clean_tag_refs( isset( $raw['buyer_tags'] ) ? $raw['buyer_tags'] : array() ),
			'cart_tags'    => self::clean_tag_refs( isset( $raw['cart_tags'] ) ? $raw['cart_tags'] : array() ),
			'form_plugins' => $flag( isset( $raw['form_plugins'] ) ? $raw['form_plugins'] : null, $defaults['form_plugins'] ),
		);
	}

	/**
	 * The site tools, cleaned.
	 *
	 * @param mixed $raw Tools from a form or the option.
	 * @return array
	 */
	public static function clean_tools( $raw ) {
		$defaults = self::tools_defaults();
		$raw      = is_array( $raw ) ? $raw : array();
		$pages    = isset( $raw['chat_pages'] ) && is_array( $raw['chat_pages'] ) ? $raw['chat_pages'] : array();
		$forms    = isset( $raw['forms_off'] ) && is_array( $raw['forms_off'] ) ? $raw['forms_off'] : array();
		$forms    = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'clean_form_key' ), $forms ) ) ) );

		return array(
			'chat'           => isset( $raw['chat'] ) ? (bool) $raw['chat'] : $defaults['chat'],
			'chat_where'     => isset( $raw['chat_where'] ) && 'pages' === $raw['chat_where'] ? 'pages' : 'all',
			'chat_pages'     => array_values( array_unique( array_filter( array_map( 'absint', $pages ) ) ) ),
			'pixel'          => isset( $raw['pixel'] ) ? (bool) $raw['pixel'] : $defaults['pixel'],
			'capture'        => isset( $raw['capture'] ) ? (bool) $raw['capture'] : $defaults['capture'],
			// Only a yes kept as one counts (an older build kept the word "crm" without asking).
			'meta_purchases' => isset( $raw['meta_purchases'] ) && true === $raw['meta_purchases'],
			'meta_leads'     => isset( $raw['meta_leads'] ) && true === $raw['meta_leads'],
			'forms_off'      => array_slice( $forms, 0, 500 ),
		);
	}

	/**
	 * Tag references (a tag's id, or a new tag's name), as the CRM keeps them:
	 * at most 20, each at most 60 characters, no repeats.
	 *
	 * @param mixed $refs The references.
	 * @return string[]
	 */
	public static function clean_tag_refs( $refs ) {
		if ( ! is_array( $refs ) ) {
			return array();
		}
		$out = array();
		foreach ( $refs as $ref ) {
			if ( ! is_scalar( $ref ) ) {
				continue;
			}
			$ref = trim( sanitize_text_field( (string) $ref ) );
			if ( '' === $ref || mb_strlen( $ref ) > 60 ) {
				continue;
			}
			if ( preg_match( self::UUID_PATTERN, $ref ) ) {
				$ref = strtolower( $ref );
			}
			if ( ! in_array( $ref, $out, true ) ) {
				$out[] = $ref;
			}
		}
		return array_slice( $out, 0, 20 );
	}

	/**
	 * A form's key ("cf7:12"), or '' when it is not one.
	 *
	 * @param mixed $key The key.
	 * @return string
	 */
	public static function clean_form_key( $key ) {
		$key = is_scalar( $key ) ? (string) $key : '';
		return preg_match( '/^(cf7|wpforms|gravityforms|elementor|fluentforms):[A-Za-z0-9_-]{1,64}$/', $key ) ? $key : '';
	}
}
