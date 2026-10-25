<?php
/**
 * Orders to the CRM: every change of an order (placed, paid, a new status,
 * refunded, edited) is noted while the request runs and, once it ends, the
 * order's whole state is queued once, so a checkout that saves an order five
 * times sends it once, as it ended up.
 *
 * At checkout the order gets its Meta event ID (_ancrm_event_id: the browser's
 * Purchase and the CRM's server send share it), the visit it came from and
 * Meta's browser cookies.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Woo;

use AutomateNexus\CRM\Log;
use AutomateNexus\CRM\Pixel;
use AutomateNexus\CRM\Queue;
use AutomateNexus\CRM\Scheduler;
use AutomateNexus\CRM\Settings;
use AutomateNexus\CRM\Visit;

defined( 'ABSPATH' ) || exit;

/**
 * Orders.
 */
final class Orders {

	/** Statuses that are not an order yet (or any more): never sent. */
	const SKIP_STATUSES = array( 'checkout-draft', 'auto-draft', 'draft', 'trash', 'new' );

	const META_CART_KEY = '_ancrm_cart_key';
	const META_SYNCED   = '_ancrm_synced_at';
	const META_SENT     = '_ancrm_synced_modified';

	/**
	 * Orders changed in this request, with why.
	 *
	 * @var array<int,array<string,bool>>
	 */
	private static $touched = array();

	/**
	 * Hooks the order changes and checkout.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'woocommerce_new_order', array( __CLASS__, 'on_new' ), 20 );
		add_action( 'woocommerce_update_order', array( __CLASS__, 'on_update' ), 20 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status' ), 20, 3 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_paid' ), 20 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_refund' ), 20 );
		add_action( 'woocommerce_refund_deleted', array( __CLASS__, 'on_refund_deleted' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'stamp' ), 20 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'stamp' ), 20 );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
	}

	/**
	 * A new order.
	 *
	 * @param int $order_id The order.
	 * @return void
	 */
	public static function on_new( $order_id ) {
		self::touch( $order_id, 'new' );
	}

	/**
	 * An order saved.
	 *
	 * @param int $order_id The order.
	 * @return void
	 */
	public static function on_update( $order_id ) {
		self::touch( $order_id, 'update' );
	}

	/**
	 * An order's status changed.
	 *
	 * @param int    $order_id The order.
	 * @param string $from     The status it had.
	 * @param string $to       Its new status.
	 * @return void
	 */
	public static function on_status( $order_id, $from, $to ) {
		$paid = function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : array( 'processing', 'completed' );
		if ( in_array( $to, $paid, true ) && ! in_array( $from, $paid, true ) ) {
			self::touch( $order_id, 'paid' );
		}
		self::touch( $order_id, 'status' );
	}

	/**
	 * An order paid.
	 *
	 * @param int $order_id The order.
	 * @return void
	 */
	public static function on_paid( $order_id ) {
		self::touch( $order_id, 'paid' );
	}

	/**
	 * A refund made.
	 *
	 * @param int $order_id The order.
	 * @return void
	 */
	public static function on_refund( $order_id ) {
		self::touch( $order_id, 'refund' );
	}

	/**
	 * A refund deleted.
	 *
	 * @param int $refund_id The refund.
	 * @param int $order_id  Its order.
	 * @return void
	 */
	public static function on_refund_deleted( $refund_id, $order_id ) {
		self::touch( $order_id, 'refund' );
	}

	/**
	 * Notes that an order changed.
	 *
	 * @param int    $order_id The order.
	 * @param string $reason   new, update, status, paid or refund.
	 * @return void
	 */
	public static function touch( $order_id, $reason ) {
		$order_id = (int) $order_id;
		if ( $order_id <= 0 ) {
			return;
		}
		self::$touched[ $order_id ][ $reason ] = true;
	}

	/**
	 * The orders changed in this request, queued (and left carts that were bought, closed).
	 *
	 * @return void
	 */
	public static function flush() {
		if ( ! self::$touched ) {
			return;
		}
		$touched       = self::$touched;
		self::$touched = array();
		$queued        = false;

		foreach ( $touched as $order_id => $reasons ) {
			try {
				$order = wc_get_order( $order_id );
				if ( ! self::is_sendable( $order ) ) {
					continue;
				}
				self::ensure_event_id( $order );
				if ( $order->is_paid() || $order->get_date_paid() ) {
					Carts::order_paid( $order );
				}
				if ( Store::sends( 'orders' ) ) {
					$queued = self::queue( $order, self::label_for( $reasons ), false ) > 0 || $queued;
				}
			} catch ( \Throwable $e ) {
				Log::error( sprintf( 'Order %d was not queued: %s', $order_id, $e->getMessage() ) );
			}
		}
		if ( $queued ) {
			Scheduler::send_at( time() );
		}
	}

	/**
	 * Whether an order is one the CRM takes (a shop order, past the checkout's draft).
	 *
	 * @param mixed $order What wc_get_order() returned.
	 * @return bool
	 */
	public static function is_sendable( $order ) {
		return $order instanceof \WC_Order
			&& 'shop_order' === $order->get_type()
			&& ! in_array( $order->get_status(), self::SKIP_STATUSES, true );
	}

	/**
	 * Queues an order's whole state.
	 *
	 * @param \WC_Order $order    The order.
	 * @param string    $label    What happened (order_paid …).
	 * @param bool      $imported Whether it is a past order brought in.
	 * @return int The queue row, 0 when nothing was queued.
	 */
	public static function queue( \WC_Order $order, $label, $imported ) {
		$data     = Order_Payload::build( $order, $imported );
		$modified = $data['modified_at'] ? $data['modified_at'] : gmdate( 'Y-m-d\TH:i:s\Z' );
		$event    = array(
			// Type : WooCommerce id : modified time, and what the order holds, so two changes in the same second are two changes.
			'id'          => 'order:' . $order->get_id() . ':' . $modified . ':' . substr( md5( (string) wp_json_encode( $data ) ), 0, 8 ),
			'type'        => 'order',
			'occurred_at' => $modified,
			'data'        => $data,
		);
		$refunds  = Order_Payload::refunds_oldest_first( $order );
		$latest   = $refunds ? end( $refunds ) : null;
		$summary  = array(
			'number'   => $data['number'],
			'name'     => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'total'    => $data['total'],
			'currency' => $data['currency'],
			'status'   => $data['status'],
		);
		if ( 'order_refund' === $label && $latest ) {
			$summary['refunded']     = Store::money( $latest->get_amount() );
			$summary['refund_label'] = true;
		}
		return Queue::add(
			$event,
			array(
				'object_key' => 'order:' . $order->get_id(),
				'label'      => $imported ? 'order_import' : $label,
				'summary'    => $summary,
				'imported'   => $imported,
				'coalesce'   => ! $imported,
			)
		);
	}

	/**
	 * What the changes of one request amount to.
	 *
	 * @param array<string,bool> $reasons Why the order was touched.
	 * @return string
	 */
	public static function label_for( array $reasons ) {
		foreach ( array(
			'refund' => 'order_refund',
			'paid'   => 'order_paid',
			'new'    => 'order_new',
			'status' => 'order_status',
		) as $reason => $label ) {
			if ( ! empty( $reasons[ $reason ] ) ) {
				return $label;
			}
		}
		return 'order_update';
	}

	/**
	 * At checkout: the order's Meta event ID, the visit and Meta's browser cookies, and the cart it came from.
	 *
	 * @param \WC_Order $order The order being made.
	 * @return void
	 */
	public static function stamp( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( ! $order->get_meta( Order_Payload::META_EVENT_ID ) ) {
			$order->update_meta_data( Order_Payload::META_EVENT_ID, Pixel::event_id() );
		}
		$visit = Visit::current();
		if ( Settings::tool( 'capture' ) && ! Visit::is_empty( $visit ) ) {
			$order->update_meta_data( Order_Payload::META_VISIT, Visit::to_kept( $visit ) );
		}
		$browser = Visit::browser( $visit );
		$order->update_meta_data(
			Order_Payload::META_BROWSER,
			array(
				'fbp'     => $browser['fbp'],
				'fbc'     => $browser['fbc'],
				'consent' => $browser['consent'],
			)
		);
		$cart_key = Carts::session_cart_key();
		if ( '' !== $cart_key ) {
			$order->update_meta_data( self::META_CART_KEY, $cart_key );
		}
		if ( $order->get_id() ) {
			$order->save_meta_data();
		}
	}

	/**
	 * Gives an order its Meta event ID if it has none (an order made in the admin).
	 *
	 * @param \WC_Order $order The order.
	 * @return void
	 */
	public static function ensure_event_id( \WC_Order $order ) {
		if ( $order->get_meta( Order_Payload::META_EVENT_ID ) ) {
			return;
		}
		$order->update_meta_data( Order_Payload::META_EVENT_ID, Pixel::event_id() );
		$order->save_meta_data();
	}
}
