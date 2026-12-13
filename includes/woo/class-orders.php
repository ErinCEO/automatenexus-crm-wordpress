<?php
/**
 * Orders to the CRM: every change of an order (placed, paid, a new status,
 * refunded, edited) is noted while the request runs and, once it ends, the
 * order's whole state is queued once, so a checkout that saves an order five
 * times sends it once, as it ended up.
 *
 * At checkout the order gets the visit it came from (with visit capture on) and,
 * when the owner turned "Purchases to Meta" on, its Meta event ID
 * (_ancrm_event_id: the browser's Purchase and the CRM's server send share it)
 * and the buyer's answer about marketing cookies.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Woo;

use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Consent;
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
	const META_HASH     = '_ancrm_synced_hash';

	/**
	 * Orders changed in this request, with why.
	 *
	 * @var array<int,array<string,bool>>
	 */
	private static $touched = array();

	/**
	 * How many of the plugin's own notes are being written onto orders right now
	 * (not a change of the order: nothing is queued for them).
	 *
	 * @var int
	 */
	private static $own_writes = 0;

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
		// WooCommerce Subscriptions copies an order's meta into its subscription and each renewal:
		// not the plugin's own notes (a renewal is a purchase of its own, with its own event ID and
		// no ad visit of its own).
		foreach ( array( 'subscription', 'renewal_order', 'resubscribe_order' ) as $type ) {
			add_filter( 'wc_subscriptions_' . $type . '_data', array( __CLASS__, 'drop_own_meta' ) );
			add_filter( 'wcs_' . $type . '_meta', array( __CLASS__, 'drop_own_meta' ) );
		}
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
	 * Meta copied from one order to another, without the plugin's own notes (_ancrm_…).
	 *
	 * @param mixed $data Meta by key, or rows with a meta_key (older Subscriptions).
	 * @return mixed
	 */
	public static function drop_own_meta( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		foreach ( $data as $index => $value ) {
			$key = $index;
			if ( is_array( $value ) && isset( $value['meta_key'] ) ) {
				$key = $value['meta_key'];
			} elseif ( is_object( $value ) && isset( $value->meta_key ) ) {
				$key = $value->meta_key;
			}
			if ( is_string( $key ) && 0 === strpos( $key, '_ancrm_' ) ) {
				unset( $data[ $index ] );
			}
		}
		return $data;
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
		if ( $order_id <= 0 || self::$own_writes > 0 ) {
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
	 * Whether an order is one the CRM takes (a shop order, past the checkout's draft, not anonymized).
	 *
	 * @param mixed $order What wc_get_order() returned.
	 * @return bool
	 */
	public static function is_sendable( $order ) {
		return $order instanceof \WC_Order
			&& 'shop_order' === $order->get_type()
			&& ! in_array( $order->get_status(), self::SKIP_STATUSES, true )
			// Its personal data erased (WooCommerce's privacy tools): it would reach the CRM as "deleted@site.invalid".
			&& 'yes' !== $order->get_meta( '_anonymized' );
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
		$data = Order_Payload::build( $order, $imported || self::before_connection( $order ) );
		$hash = self::state_hash( $data );
		// Saved again by something else with nothing the CRM keeps changed (another plugin re-saving
		// every order, a note added): the CRM has it as it is.
		if ( ! $imported && $hash === (string) $order->get_meta( self::META_HASH ) && ! Queue::has_open( 'order:' . $order->get_id() ) ) {
			return 0;
		}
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
			'hash'     => $hash,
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
	 * At checkout: the visit and the cart it came from; and, when the owner turned "Purchases to
	 * Meta" on, the order's Meta event ID and the buyer's answer for Meta (with Meta's browser
	 * cookies only when they said yes).
	 *
	 * @param \WC_Order $order The order being made.
	 * @return void
	 */
	public static function stamp( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$visit = Visit::current();
		if ( ! Visit::is_empty( $visit ) ) {
			$order->update_meta_data( Order_Payload::META_VISIT, Visit::to_kept( $visit ) );
		} else {
			// The block checkout stamps its draft when the page opens: a no given since then wins.
			$order->delete_meta_data( Order_Payload::META_VISIT );
		}
		if ( Settings::tool( 'meta_purchases' ) ) {
			if ( ! $order->get_meta( Order_Payload::META_EVENT_ID ) ) {
				$order->update_meta_data( Order_Payload::META_EVENT_ID, Pixel::event_id() );
			}
			$browser = Visit::browser( $visit, Consent::for_meta( true, (string) $order->get_billing_country() ) );
			$order->update_meta_data(
				Order_Payload::META_BROWSER,
				array(
					'fbp'     => $browser['fbp'],
					'fbc'     => $browser['fbc'],
					'consent' => $browser['consent'],
					'rule'    => Order_Payload::BROWSER_RULE,
				)
			);
		} else {
			$order->delete_meta_data( Order_Payload::META_BROWSER );
		}
		$cart_key = Carts::session_cart_key();
		if ( '' !== $cart_key ) {
			$order->update_meta_data( self::META_CART_KEY, $cart_key );
		}
		if ( $order->get_id() ) {
			self::save_own_meta( $order, array() );
		}
	}

	/**
	 * Gives an order its Meta event ID if it has none, when the owner turned "Purchases to Meta" on.
	 *
	 * @param \WC_Order $order The order.
	 * @return void
	 */
	public static function ensure_event_id( \WC_Order $order ) {
		if ( ! Settings::tool( 'meta_purchases' ) || $order->get_meta( Order_Payload::META_EVENT_ID ) ) {
			return;
		}
		self::save_own_meta( $order, array( Order_Payload::META_EVENT_ID => Pixel::event_id() ) );
	}

	/**
	 * Writes the plugin's own notes onto an order (its event ID, its cart, what the CRM has of it)
	 * without that counting as a change of the order. With WooCommerce's order tables a note
	 * otherwise saves the whole order again: a new modified time, every plugin told the order
	 * changed, and this plugin sending it once more, over and over.
	 *
	 * @param \WC_Order           $order The order.
	 * @param array<string,mixed> $meta  The notes, by key.
	 * @return void
	 */
	public static function save_own_meta( \WC_Order $order, array $meta ) {
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		if ( ! $order->get_id() ) {
			return;
		}
		++self::$own_writes;
		add_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', array( __CLASS__, 'no_full_save' ), 999 );
		try {
			$order->save_meta_data();
		} finally {
			remove_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', array( __CLASS__, 'no_full_save' ), 999 );
			--self::$own_writes;
		}
	}

	/**
	 * Keeps WooCommerce (8.8 and later) from saving the whole order after one of the plugin's own notes.
	 *
	 * @return bool
	 */
	public static function no_full_save() {
		return false;
	}

	/**
	 * What the CRM keeps of an order, as one value: the same when only the modified time moved.
	 *
	 * @param array $data The order's data as sent.
	 * @return string
	 */
	public static function state_hash( array $data ) {
		unset( $data['modified_at'] );
		return md5( (string) wp_json_encode( $data ) );
	}

	/**
	 * Whether an order is from before the site was connected (and not paid since): the CRM
	 * keeps it quietly, like a past order brought in, so a change to an old order (a note, a
	 * refund, another plugin saving it) starts no "Purchase paid" workflow and sends Meta nothing.
	 *
	 * @param \WC_Order $order The order.
	 * @return bool
	 */
	public static function before_connection( \WC_Order $order ) {
		$since = Connection::connected_since();
		if ( ! $since ) {
			return false;
		}
		$paid = $order->get_date_paid();
		if ( $paid ) {
			return $paid->getTimestamp() < $since;
		}
		$created = $order->get_date_created();
		return $created && $created->getTimestamp() < $since;
	}
}
