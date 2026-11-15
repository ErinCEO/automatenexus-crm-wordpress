<?php
/**
 * WooCommerce: orders, refunds, customers, carts, past orders and product
 * tags to the CRM; the pixel's store events. Only WooCommerce's own functions
 * read and write orders, so both order storages (the order tables and posts)
 * work alike.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * The store.
 */
final class Store {

	/**
	 * Hooks every part.
	 *
	 * @return void
	 */
	public static function register() {
		Orders::register();
		Customers::register();
		Carts::register();
		History::register();
		Product_Box::register();
		Pixel_Events::register();
		Counts::register();
	}

	/**
	 * An amount as the contract sends money: a decimal string with at least two decimals.
	 *
	 * @param mixed $amount The amount.
	 * @return string
	 */
	public static function money( $amount ) {
		// Not rounded to the shop's own decimals: an order in another currency (12.99 USD in a shop
		// that sells in yen, 1.250 KWD) keeps its own. Kept to WooCommerce's rounding precision,
		// with at least two decimals.
		$precision = function_exists( 'wc_get_rounding_precision' ) ? max( 2, (int) wc_get_rounding_precision() ) : 6;
		$amount    = round( (float) $amount, $precision );
		if ( 0.0 === $amount ) {
			return '0.00';
		}
		$text = rtrim( number_format( $amount, $precision, '.', '' ), '0' );
		$dot  = strpos( $text, '.' );
		if ( false === $dot ) {
			return $text . '.00';
		}
		$decimals = strlen( $text ) - $dot - 1;
		return $decimals < 2 ? $text . str_repeat( '0', 2 - $decimals ) : $text;
	}

	/**
	 * A WooCommerce date in ISO 8601, in UTC; null when there is none.
	 *
	 * @param \WC_DateTime|null $date The date.
	 * @return string|null
	 */
	public static function iso( $date ) {
		return $date instanceof \DateTimeInterface ? gmdate( 'Y-m-d\TH:i:s\Z', $date->getTimestamp() ) : null;
	}

	/**
	 * Whether the CRM takes store data now (connected, and that kind of data is on).
	 *
	 * @param string $kind orders, customers or carts.
	 * @return bool
	 */
	public static function sends( $kind ) {
		return '' !== \AutomateNexus\CRM\Connection::key()
			&& 'disconnected' !== \AutomateNexus\CRM\Connection::state()
			&& \AutomateNexus\CRM\Settings::syncs( $kind );
	}
}
