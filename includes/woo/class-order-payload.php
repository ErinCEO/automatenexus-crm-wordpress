<?php
/**
 * An order as the CRM takes it: the order's whole current state
 * (docs/crm-contract.md, Events, `order`).
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Woo;

use AutomateNexus\CRM\Settings;
use AutomateNexus\CRM\Visit;

defined( 'ABSPATH' ) || exit;

/**
 * The order event's data.
 */
final class Order_Payload {

	const META_EVENT_ID = '_ancrm_event_id';
	const META_VISIT    = '_ancrm_visit';
	const META_BROWSER  = '_ancrm_browser';

	/** The rules an order's kept answer was taken under; one kept under earlier rules counts for nothing. */
	const BROWSER_RULE = 2;

	/**
	 * The order's data.
	 *
	 * @param \WC_Order $order    The order.
	 * @param bool      $imported Whether it is a past order brought in (written quietly by the CRM).
	 * @return array
	 */
	public static function build( \WC_Order $order, $imported = false ) {
		return array(
			'id'                   => (int) $order->get_id(),
			'number'               => (string) $order->get_order_number(),
			'status'               => (string) $order->get_status(),
			'currency'             => (string) $order->get_currency(),
			'created_at'           => Store::iso( $order->get_date_created() ),
			'modified_at'          => Store::iso( $order->get_date_modified() ? $order->get_date_modified() : $order->get_date_created() ),
			'paid_at'              => Store::iso( $order->get_date_paid() ),
			'total'                => Store::money( $order->get_total() ),
			'subtotal'             => Store::money( $order->get_subtotal() ),
			'tax_total'            => Store::money( $order->get_total_tax() ),
			'shipping_total'       => Store::money( $order->get_shipping_total() ),
			'discount_total'       => Store::money( $order->get_discount_total() ),
			'payment_method_title' => (string) $order->get_payment_method_title(),
			'coupons'              => array_values( array_map( 'strval', (array) $order->get_coupon_codes() ) ),
			'created_via'          => (string) $order->get_created_via(),
			'edit_url'             => (string) $order->get_edit_order_url(),
			'customer'             => self::customer( $order ),
			'shipping'             => self::shipping( $order ),
			'items'                => self::items( $order ),
			'refunds'              => self::refunds( $order ),
			'visit'                => Visit::from_kept( Settings::tool( 'capture' ) ? $order->get_meta( self::META_VISIT ) : null ),
			'meta'                 => self::meta( $order, $imported ),
			'imported'             => (bool) $imported,
		);
	}

	/**
	 * Nothing for Meta, and the CRM told to send Meta nothing.
	 *
	 * @return array
	 */
	public static function no_meta() {
		return array(
			'event_id'   => '',
			'fbp'        => '',
			'fbc'        => '',
			'consent'    => 'denied',
			'ip'         => '',
			'user_agent' => '',
			'page_url'   => '',
		);
	}

	/**
	 * What the CRM may tell Meta of this purchase: nothing unless the owner turned "Purchases to
	 * Meta" on and the buyer's answer, kept as they checked out, was not a no. What says which
	 * browser it was (Meta's cookies, the address, the browser) goes only with a yes. An order
	 * nobody answered for (made in the admin, a renewal, from before it was turned on) has none.
	 *
	 * @param \WC_Order $order    The order.
	 * @param bool      $imported Whether it is a past order brought in.
	 * @return array
	 */
	private static function meta( \WC_Order $order, $imported ) {
		$kept   = $order->get_meta( self::META_BROWSER );
		$kept   = is_array( $kept ) ? $kept : array();
		$answer = isset( $kept['consent'] ) && isset( $kept['rule'] ) && self::BROWSER_RULE <= (int) $kept['rule'] ? $kept['consent'] : '';
		if ( $imported || ! Settings::tool( 'meta_purchases' ) || ! in_array( $answer, array( 'granted', 'unknown' ), true ) ) {
			return self::no_meta();
		}
		$yes = 'granted' === $answer;
		return array(
			'event_id'   => (string) $order->get_meta( self::META_EVENT_ID ),
			'fbp'        => $yes && isset( $kept['fbp'] ) ? (string) $kept['fbp'] : '',
			'fbc'        => $yes && isset( $kept['fbc'] ) ? (string) $kept['fbc'] : '',
			'consent'    => $answer,
			'ip'         => $yes ? (string) $order->get_customer_ip_address() : '',
			'user_agent' => $yes ? (string) $order->get_customer_user_agent() : '',
			// Without the order's key, which opens the order to whoever has it.
			'page_url'   => (string) remove_query_arg( 'key', $order->get_checkout_order_received_url() ),
		);
	}

	/**
	 * The buyer.
	 *
	 * @param \WC_Order $order The order.
	 * @return array
	 */
	private static function customer( \WC_Order $order ) {
		return array(
			'id'         => (int) $order->get_customer_id(),
			'email'      => (string) $order->get_billing_email(),
			'first_name' => (string) $order->get_billing_first_name(),
			'last_name'  => (string) $order->get_billing_last_name(),
			'phone'      => (string) $order->get_billing_phone(),
			'company'    => (string) $order->get_billing_company(),
			'billing'    => array(
				'address_1' => (string) $order->get_billing_address_1(),
				'address_2' => (string) $order->get_billing_address_2(),
				'city'      => (string) $order->get_billing_city(),
				'state'     => (string) $order->get_billing_state(),
				'postcode'  => (string) $order->get_billing_postcode(),
				'country'   => (string) $order->get_billing_country(),
			),
		);
	}

	/**
	 * Where it ships (the CRM keeps it as the order's shipping address; the billing address when it ships nowhere).
	 *
	 * @param \WC_Order $order The order.
	 * @return array|null
	 */
	private static function shipping( \WC_Order $order ) {
		if ( ! $order->has_shipping_address() ) {
			return null;
		}
		return array(
			'first_name' => (string) $order->get_shipping_first_name(),
			'last_name'  => (string) $order->get_shipping_last_name(),
			'company'    => (string) $order->get_shipping_company(),
			'address_1'  => (string) $order->get_shipping_address_1(),
			'address_2'  => (string) $order->get_shipping_address_2(),
			'city'       => (string) $order->get_shipping_city(),
			'state'      => (string) $order->get_shipping_state(),
			'postcode'   => (string) $order->get_shipping_postcode(),
			'country'    => (string) $order->get_shipping_country(),
		);
	}

	/**
	 * The order's product lines, each with its product's "Buyers of this product also get" tags.
	 *
	 * @param \WC_Order $order The order.
	 * @return array
	 */
	private static function items( \WC_Order $order ) {
		$items = array();
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product  = $item->get_product();
			$quantity = $item->get_quantity();
			$items[]  = array(
				'id'           => (int) $item_id,
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'name'         => (string) $item->get_name(),
				'sku'          => $product ? (string) $product->get_sku() : '',
				'quantity'     => fmod( (float) $quantity, 1.0 ) ? (float) $quantity : (int) $quantity,
				'subtotal'     => Store::money( $item->get_subtotal() ),
				'total'        => Store::money( $item->get_total() ),
				'tax'          => Store::money( $item->get_total_tax() ),
				'tag_ids'      => Product_Box::tags_for( (int) $item->get_product_id() ),
			);
		}
		return $items;
	}

	/**
	 * The order's refunds, each with the lines it gave money back on (none for an amount-only refund).
	 *
	 * @param \WC_Order $order The order.
	 * @return array
	 */
	private static function refunds( \WC_Order $order ) {
		$refunds = array();
		foreach ( self::refunds_oldest_first( $order ) as $refund ) {
			$lines = array();
			foreach ( $refund->get_items( 'line_item' ) as $refund_item ) {
				$original = (int) $refund_item->get_meta( '_refunded_item_id' );
				$amount   = abs( (float) $refund_item->get_total() ) + abs( (float) $refund_item->get_total_tax() );
				if ( $original && $amount > 0 ) {
					$lines[] = array(
						'item_id' => $original,
						'amount'  => Store::money( $amount ),
					);
				}
			}
			$refunds[] = array(
				'id'         => (int) $refund->get_id(),
				'amount'     => Store::money( $refund->get_amount() ),
				'reason'     => (string) $refund->get_reason(),
				'created_at' => Store::iso( $refund->get_date_created() ),
				'items'      => $lines,
			);
		}
		return $refunds;
	}

	/**
	 * The order's refunds, oldest first (by id: refunds made in the same second share their time).
	 *
	 * @param \WC_Order $order The order.
	 * @return \WC_Order_Refund[]
	 */
	public static function refunds_oldest_first( \WC_Order $order ) {
		$refunds = $order->get_refunds();
		usort(
			$refunds,
			static function ( $a, $b ) {
				return $a->get_id() - $b->get_id();
			}
		);
		return $refunds;
	}
}
