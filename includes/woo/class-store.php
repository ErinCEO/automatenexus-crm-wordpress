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
	 * An amount as the contract sends money: a decimal string to the store's decimals.
	 *
	 * @param mixed $amount The amount.
	 * @return string
	 */
	public static function money( $amount ) {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
		return number_format( (float) $amount, max( 0, (int) $decimals ), '.', '' );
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
