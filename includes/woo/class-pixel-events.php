<?php
/**
 * The store's events for the workspace's Meta pixel: ViewContent on a
 * product, AddToCart, InitiateCheckout at checkout, and Purchase on the
 * thank-you page when "Purchases to Meta" is on, once per order, with the
 * order's event ID (the CRM sends the same purchase with the same ID, and Meta
 * keeps one).
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Woo;

use AutomateNexus\CRM\Pixel;
use AutomateNexus\CRM\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Pixel events of the store.
 */
final class Pixel_Events {

	const META_SENT = '_ancrm_purchase_tracked';

	/**
	 * Hooks add to cart.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'added_to_cart' ), 20, 4 );
	}

	/**
	 * A product was added to the cart: AddToCart for this visitor's browser.
	 *
	 * @param string $cart_item_key The cart line.
	 * @param int    $product_id    The product.
	 * @param int    $quantity      How many.
	 * @param int    $variation_id  The variation.
	 * @return void
	 */
	public static function added_to_cart( $cart_item_key, $product_id, $quantity, $variation_id ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		if ( ! Pixel::active() ) {
			return;
		}
		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! $product ) {
			return;
		}
		$id    = (string) ( $variation_id ? $variation_id : $product_id );
		$price = (float) wc_get_price_to_display( $product );
		Pixel::queue_event(
			array(
				'name' => 'AddToCart',
				'id'   => Pixel::event_id(),
				'data' => array(
					'content_ids'  => array( $id ),
					'content_type' => 'product',
					'content_name' => $product->get_name(),
					'contents'     => array(
						array(
							'id'       => $id,
							'quantity' => (int) $quantity,
						),
					),
					'value'        => round( $price * (int) $quantity, 2 ),
					'currency'     => get_woocommerce_currency(),
				),
			)
		);
	}

	/**
	 * This page's events.
	 *
	 * @return array[]
	 */
	public static function for_page() {
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			$purchase = self::purchase();
			return $purchase ? array( $purchase ) : array();
		}
		if ( function_exists( 'is_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			if ( ! $product ) {
				return array();
			}
			return array(
				array(
					'name' => 'ViewContent',
					'data' => array(
						'content_ids'  => array( (string) $product->get_id() ),
						'content_type' => $product->is_type( 'variable' ) ? 'product_group' : 'product',
						'content_name' => $product->get_name(),
						'value'        => round( (float) wc_get_price_to_display( $product ), 2 ),
						'currency'     => get_woocommerce_currency(),
					),
				),
			);
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() && WC()->cart && ! WC()->cart->is_empty() ) {
			$ids = array();
			$num = 0;
			foreach ( WC()->cart->get_cart() as $line ) {
				$ids[] = (string) ( ! empty( $line['variation_id'] ) ? $line['variation_id'] : $line['product_id'] );
				$num  += (int) $line['quantity'];
			}
			return array(
				array(
					'name' => 'InitiateCheckout',
					'data' => array(
						'content_ids'  => $ids,
						'content_type' => 'product',
						'num_items'    => $num,
						'value'        => round( (float) WC()->cart->get_total( 'edit' ), 2 ),
						'currency'     => get_woocommerce_currency(),
					),
				),
			);
		}
		return array();
	}

	/**
	 * The thank-you page's Purchase, once per paid order, when the owner turned "Purchases to Meta" on.
	 *
	 * @return array|null
	 */
	private static function purchase() {
		if ( ! Settings::tool( 'meta_purchases' ) ) {
			return null;
		}
		global $wp;
		$order_id = isset( $wp->query_vars['order-received'] ) ? absint( $wp->query_vars['order-received'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce's own order key on its thank-you page, compared with the order's.
		$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order || ! hash_equals( (string) $order->get_order_key(), (string) $key ) ) {
			return null;
		}
		// Only a paid order is a purchase: a bank transfer or cash on delivery waiting to be paid is
		// counted by the CRM's own send, with the same event ID, once it is paid.
		if ( $order->get_meta( self::META_SENT ) || ! ( $order->is_paid() || $order->get_date_paid() ) ) {
			return null;
		}
		Orders::ensure_event_id( $order );
		Orders::save_own_meta( $order, array( self::META_SENT => time() ) );

		$ids      = array();
		$contents = array();
		$num      = 0;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$id         = (string) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() );
			$ids[]      = $id;
			$contents[] = array(
				'id'       => $id,
				'quantity' => (int) $item->get_quantity(),
			);
			$num       += (int) $item->get_quantity();
		}
		return array(
			'name' => 'Purchase',
			'id'   => (string) $order->get_meta( Order_Payload::META_EVENT_ID ),
			'data' => array(
				'value'        => round( (float) $order->get_total(), 2 ),
				'currency'     => $order->get_currency(),
				'content_ids'  => $ids,
				'content_type' => 'product',
				'contents'     => $contents,
				'num_items'    => $num,
			),
		);
	}
}
