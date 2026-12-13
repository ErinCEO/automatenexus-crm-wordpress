<?php
/**
 * Abandoned carts (docs/crm-contract.md, `cart`).
 *
 * A cart is followed once the shopper has typed an email address at checkout
 * (classic checkout: assets/js/checkout.js; block checkout: WooCommerce's
 * Store API hands it over), or reaches checkout signed in. It is kept in
 * {prefix}ancrm_carts with what is in it. When nothing has happened to it for
 * the store's "counted after" minutes and it was not bought, the CRM gets it
 * as abandoned, with a link that puts the cart back. When that shopper (same
 * cart, or same email) pays, the CRM gets it as recovered. A cart is never
 * sent while it is open.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Woo;

use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Consent;
use AutomateNexus\CRM\Installer;
use AutomateNexus\CRM\Log;
use AutomateNexus\CRM\Queue;
use AutomateNexus\CRM\Scheduler;
use AutomateNexus\CRM\Settings;
use AutomateNexus\CRM\Visit;

defined( 'ABSPATH' ) || exit;

/**
 * Carts.
 */
final class Carts {

	const SESSION_KEY     = 'ancrm_cart_key';
	const SESSION_ROUND   = 'ancrm_cart_round';
	const SESSION_LAST    = 'ancrm_cart_last';
	const SESSION_CONTACT = 'ancrm_contact';
	const QUERY_ARG       = 'ancrm_cart';
	const RESTORE_FIELD   = 'ancrm_restore_cart';
	const NONCE_FIELD     = 'ancrm_restore_nonce';
	const RESTORE_ACTION  = 'ancrm_restore_cart_';
	const CHECKOUT_ACTION = 'ancrm-checkout';
	const KEY_PATTERN     = '/^[a-f0-9]{32}$/';
	const SECRET_OPTION   = 'ancrm_cart_secret';

	/** How long a cart row is kept. */
	const KEEP_DAYS = 60;

	/**
	 * Whether the cart changed in this request.
	 *
	 * @var bool
	 */
	private static $dirty = false;

	/**
	 * The saved cart a followed link offers in this request.
	 *
	 * @var object|null
	 */
	private static $offer = null;

	/**
	 * Whether that offer has been shown.
	 *
	 * @var bool
	 */
	private static $offered = false;

	/**
	 * Hooks checkout, the cart's changes, the checks and the way back.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'wc_ajax_ancrm_checkout_contact', array( __CLASS__, 'ajax_contact' ) );
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( __CLASS__, 'store_api_contact' ), 20 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( __CLASS__, 'store_api_contact' ), 20 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'template_redirect', array( __CLASS__, 'on_checkout_page' ), 20 );
		foreach ( array( 'woocommerce_add_to_cart', 'woocommerce_cart_item_removed', 'woocommerce_after_cart_item_quantity_update', 'woocommerce_cart_item_restored' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'mark_dirty' ) );
		}
		add_action( 'woocommerce_cart_emptied', array( __CLASS__, 'on_emptied' ) );
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'order_created' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'order_created' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_restore' ), 30 );
		add_filter( 'nonce_user_logged_out', array( __CLASS__, 'guest_nonce_owner' ), 20, 2 );
		add_action( Scheduler::CART_CHECK, array( __CLASS__, 'check' ) );
		add_action( Scheduler::CART_SWEEP, array( __CLASS__, 'sweep' ) );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 4 );
	}

	/**
	 * The classic checkout's script, on the checkout page.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || ! Store::sends( 'carts' ) ) {
			return;
		}
		wp_enqueue_script( 'ancrm-checkout', ANCRM_URL . 'assets/js/checkout.js', array(), ANCRM_VERSION, array( 'in_footer' => true ) );
		wp_add_inline_script(
			'ancrm-checkout',
			'window.ancrmCheckout = ' . wp_json_encode(
				array(
					'url'   => \WC_AJAX::get_endpoint( 'ancrm_checkout_contact' ),
					'nonce' => wp_create_nonce( self::CHECKOUT_ACTION ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * ?wc-ajax=ancrm_checkout_contact: the email (and name, phone) typed at the classic checkout.
	 *
	 * @return void
	 */
	public static function ajax_contact() {
		check_ajax_referer( self::CHECKOUT_ACTION, 'nonce' );
		$field = static function ( $name, $max ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
			return isset( $_POST[ $name ] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST[ $name ] ) ), 0, $max ) : '';
		};
		$email = sanitize_email( $field( 'email', 254 ) );
		if ( ! is_email( $email ) ) {
			wp_send_json_error( null, 400 );
		}
		self::capture( $email, $field( 'first_name', 100 ), $field( 'last_name', 100 ), $field( 'phone', 40 ) );
		wp_send_json_success();
	}

	/**
	 * The block checkout updated the customer (it does once an email is typed).
	 *
	 * @param \WC_Customer $customer The shopper.
	 * @return void
	 */
	public static function store_api_contact( $customer ) {
		if ( ! $customer instanceof \WC_Customer ) {
			return;
		}
		$email = sanitize_email( (string) $customer->get_billing_email() );
		if ( is_email( $email ) ) {
			self::capture( $email, (string) $customer->get_billing_first_name(), (string) $customer->get_billing_last_name(), (string) $customer->get_billing_phone() );
		}
	}

	/**
	 * A signed-in shopper (or one who typed an email before) reaches checkout.
	 *
	 * @return void
	 */
	public static function on_checkout_page() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() || ! WC()->session || ! WC()->customer ) {
			return;
		}
		$known = WC()->session->get( self::SESSION_CONTACT );
		if ( is_array( $known ) && ! empty( $known['email'] ) ) {
			self::capture( $known['email'], $known['first_name'], $known['last_name'], $known['phone'] );
			return;
		}
		if ( ! is_user_logged_in() ) {
			return;
		}
		$email = (string) WC()->customer->get_billing_email();
		if ( '' === $email ) {
			$email = (string) wp_get_current_user()->user_email;
		}
		if ( is_email( $email ) ) {
			self::capture( $email, (string) WC()->customer->get_billing_first_name(), (string) WC()->customer->get_billing_last_name(), (string) WC()->customer->get_billing_phone() );
		}
	}

	/**
	 * Starts or updates the shopper's followed cart.
	 *
	 * @param string $email      The email address.
	 * @param string $first_name The first name.
	 * @param string $last_name  The last name.
	 * @param string $phone      The phone number.
	 * @return int The cart's row, 0 when it is not followed.
	 */
	public static function capture( $email, $first_name, $last_name, $phone ) {
		if ( ! Store::sends( 'carts' ) || ! WC()->session || ! WC()->cart || WC()->cart->is_empty() ) {
			return 0;
		}
		$contact = array(
			'email'      => strtolower( $email ),
			'first_name' => (string) $first_name,
			'last_name'  => (string) $last_name,
			'phone'      => (string) $phone,
		);
		WC()->session->set( self::SESSION_CONTACT, $contact );
		return self::save_snapshot( $contact );
	}

	/**
	 * Something in the cart changed.
	 *
	 * @return void
	 */
	public static function mark_dirty() {
		self::$dirty = true;
	}

	/**
	 * The cart was emptied: unless it became an order, it is no longer followed.
	 *
	 * @return void
	 */
	public static function on_emptied() {
		$row = self::find_by_key( self::session_cart_key() );
		if ( $row && 'open' === $row->status && ! (int) $row->order_id ) {
			self::update( (int) $row->id, array( 'status' => 'empty' ) );
		}
		self::$dirty = false;
	}

	/**
	 * At the end of a request in which the followed cart changed: its new contents.
	 *
	 * @return void
	 */
	public static function flush() {
		if ( ! self::$dirty || ! function_exists( 'WC' ) || ! WC()->session || ! WC()->cart ) {
			return;
		}
		self::$dirty = false;
		try {
			$contact = WC()->session->get( self::SESSION_CONTACT );
			$row     = self::find_by_key( self::session_cart_key() );
			if ( ! $row || ! is_array( $contact ) || ! in_array( $row->status, array( 'open', 'abandoned', 'empty' ), true ) ) {
				return;
			}
			if ( WC()->cart->is_empty() ) {
				self::update( (int) $row->id, array( 'status' => 'empty' ) );
				return;
			}
			self::save_snapshot( $contact );
		} catch ( \Throwable $e ) {
			Log::error( 'A cart was not saved: ' . $e->getMessage() );
		}
	}

	/**
	 * Saves what is in the shopper's cart now and when it is due to be looked at.
	 *
	 * @param array $contact email, first_name, last_name, phone.
	 * @return int The cart's row.
	 */
	private static function save_snapshot( array $contact ) {
		global $wpdb;
		$key = self::session_cart_key();
		$row = self::find_by_key( $key );
		if ( $row && in_array( $row->status, array( 'recovered', 'bought', 'ordered' ), true ) ) {
			self::next_cart();
			$key = self::session_cart_key();
			$row = self::find_by_key( $key );
		}
		if ( '' === $key ) {
			return 0;
		}
		$contents = self::contents();
		if ( ! $row && self::just_ordered( $contents['items'] ) ) {
			// A last update of the checkout that just became an order: not a new cart.
			return 0;
		}
		$visit     = Settings::tool( 'capture' ) ? Visit::to_kept( Visit::current() ) : array();
		$data      = array(
			'session_key' => (string) WC()->session->get_customer_id(),
			'user_id'     => get_current_user_id(),
			'email'       => mb_substr( $contact['email'], 0, 254 ),
			'first_name'  => mb_substr( $contact['first_name'], 0, 100 ),
			'last_name'   => mb_substr( $contact['last_name'], 0, 100 ),
			'phone'       => mb_substr( $contact['phone'], 0, 40 ),
			'currency'    => get_woocommerce_currency(),
			'total'       => $contents['total'],
			'contents'    => wp_json_encode(
				array(
					'items'   => $contents['items'],
					'restore' => $contents['restore'],
				)
			),
			'status'      => 'open',
			'updated_at'  => Queue::now(),
		);
		$has_visit = $visit && ! Visit::is_empty( Visit::from_kept( $visit ) );

		if ( ! $row ) {
			// The key is the session's, so two requests of one shopper at the same moment make one row.
			$row_data = array_merge(
				$data,
				array(
					'cart_key'   => $key,
					'created_at' => Queue::now(),
					'visit'      => wp_json_encode( $visit ),
				)
			);
			$columns  = array_keys( $row_data );
			$marks    = implode( ', ', array_fill( 0, count( $columns ), '%s' ) );
			$names    = implode( ', ', array_fill( 0, count( $columns ), '%i' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; $names and $marks are lists of %i and %s placeholders.
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i ($names) VALUES ($marks)", array_merge( array( Installer::carts_table() ), $columns, array_map( 'strval', array_values( $row_data ) ) ) ) );
			$row = self::find_by_key( $key );
			if ( ! $row ) {
				return 0;
			}
			$has_visit = false;
		}

		// A visit kept from earlier goes on, unless the shopper has said no since.
		if ( $has_visit || empty( $row->visit ) || 'denied' === Consent::state( 'marketing' ) ) {
			$data['visit'] = wp_json_encode( $visit );
		}
		// A name or phone already known is not blanked by an update that came without it.
		foreach ( array( 'first_name', 'last_name', 'phone' ) as $field ) {
			if ( '' === $data[ $field ] && '' !== (string) $row->$field ) {
				unset( $data[ $field ] );
			}
		}
		self::update( (int) $row->id, $data );
		$id = (int) $row->id;
		Scheduler::single_at( Scheduler::CART_CHECK, time() + self::minutes() * MINUTE_IN_SECONDS, array( $id ) );
		return $id;
	}

	/**
	 * Whether this session's previous cart, with the same lines, became an order a moment ago.
	 *
	 * @param array $items The cart's lines now.
	 * @return bool
	 */
	private static function just_ordered( array $items ) {
		$previous = self::find_by_key( (string) WC()->session->get( self::SESSION_LAST, '' ) );
		if ( ! $previous || ! in_array( $previous->status, array( 'ordered', 'bought', 'recovered' ), true ) ) {
			return false;
		}
		$kept = json_decode( (string) $previous->contents, true );
		$was  = isset( $kept['items'] ) && is_array( $kept['items'] ) ? $kept['items'] : array();
		return wp_json_encode( $was ) === wp_json_encode( $items ) && strtotime( $previous->updated_at . ' UTC' ) > time() - 2 * HOUR_IN_SECONDS;
	}

	/**
	 * The shopper's next cart gets a key of its own (the last one became an order).
	 *
	 * @return void
	 */
	private static function next_cart() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		WC()->session->set( self::SESSION_LAST, self::session_cart_key() );
		WC()->session->set( self::SESSION_KEY, '' );
		WC()->session->set( self::SESSION_ROUND, (int) WC()->session->get( self::SESSION_ROUND, 0 ) + 1 );
	}

	/**
	 * What is in the cart: the lines the CRM takes, what puts them back, and the total.
	 *
	 * @return array{items:array,restore:array,total:string}
	 */
	private static function contents() {
		$items   = array();
		$restore = array();
		$sum     = 0.0;
		foreach ( WC()->cart->get_cart() as $line ) {
			$product   = isset( $line['data'] ) && $line['data'] instanceof \WC_Product ? $line['data'] : null;
			$quantity  = isset( $line['quantity'] ) ? (int) $line['quantity'] : 1;
			$line_cost = isset( $line['line_total'] ) ? (float) $line['line_total'] + (float) ( isset( $line['line_tax'] ) ? $line['line_tax'] : 0 ) : ( $product ? (float) $product->get_price() * $quantity : 0.0 );
			$sum      += $line_cost;
			$items[]   = array(
				'product_id'   => isset( $line['product_id'] ) ? (int) $line['product_id'] : 0,
				'variation_id' => isset( $line['variation_id'] ) ? (int) $line['variation_id'] : 0,
				'name'         => $product ? $product->get_name() : '',
				'quantity'     => $quantity,
				'total'        => Store::money( $line_cost ),
			);
			$restore[] = array(
				'product_id'   => isset( $line['product_id'] ) ? (int) $line['product_id'] : 0,
				'variation_id' => isset( $line['variation_id'] ) ? (int) $line['variation_id'] : 0,
				'quantity'     => $quantity,
				'variation'    => isset( $line['variation'] ) && is_array( $line['variation'] ) ? $line['variation'] : array(),
			);
		}
		$total = (float) WC()->cart->get_total( 'edit' );
		return array(
			'items'   => $items,
			'restore' => $restore,
			'total'   => Store::money( $total > 0 ? $total : $sum ),
		);
	}

	/**
	 * At checkout: the cart became an order (paid or not yet).
	 *
	 * @param \WC_Order $order The order.
	 * @return void
	 */
	public static function order_created( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$key = self::session_cart_key();
		if ( '' === $key ) {
			$key = (string) $order->get_meta( Orders::META_CART_KEY );
		}
		$row = self::find_by_key( $key );
		if ( ! $row || in_array( $row->status, array( 'recovered', 'bought' ), true ) ) {
			return;
		}
		self::update(
			(int) $row->id,
			array(
				'status'     => 'ordered',
				'order_id'   => (int) $order->get_id(),
				'updated_at' => Queue::now(),
			)
		);
		if ( ! $order->get_meta( Orders::META_CART_KEY ) ) {
			Orders::save_own_meta( $order, array( Orders::META_CART_KEY => $row->cart_key ) );
		}
		self::next_cart();
		Scheduler::single_at( Scheduler::CART_CHECK, time() + self::minutes() * MINUTE_IN_SECONDS, array( (int) $row->id ) );
	}

	/**
	 * An order was paid: its cart, and that shopper's left carts, are bought.
	 * A cart the CRM was told was left is sent as recovered.
	 *
	 * @param \WC_Order $order The order.
	 * @return void
	 */
	public static function order_paid( \WC_Order $order ) {
		global $wpdb;
		$table = Installer::carts_table();
		$rows  = array();
		$key   = (string) $order->get_meta( Orders::META_CART_KEY );
		if ( preg_match( self::KEY_PATTERN, $key ) ) {
			$row = self::find_by_key( $key );
			if ( $row ) {
				$rows[ (int) $row->id ] = $row;
			}
		}
		$email = strtolower( (string) $order->get_billing_email() );
		$made  = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time();
		if ( '' !== $email ) {
			// That shopper's carts started before this order was placed: a cart started later is another one.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$same = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE email = %s AND status IN ('open', 'ordered', 'abandoned') AND created_at >= %s AND created_at <= %s", $table, $email, gmdate( 'Y-m-d H:i:s', $made - 30 * DAY_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', $made + MINUTE_IN_SECONDS ) ) );
			foreach ( (array) $same as $row ) {
				$rows[ (int) $row->id ] = $row;
			}
		}
		foreach ( $rows as $row ) {
			if ( in_array( $row->status, array( 'recovered', 'bought' ), true ) ) {
				continue;
			}
			Scheduler::unschedule( Scheduler::CART_CHECK, array( (int) $row->id ) );
			if ( $row->abandoned_at ) {
				self::update(
					(int) $row->id,
					array(
						'status'       => 'recovered',
						'recovered_at' => Queue::now(),
						'order_id'     => (int) $order->get_id(),
					)
				);
				self::queue( self::find( (int) $row->id ), 'recovered' );
			} else {
				self::update(
					(int) $row->id,
					array(
						'status'   => 'bought',
						'order_id' => (int) $order->get_id(),
					)
				);
			}
		}
	}

	/**
	 * Looks at a cart once it may have been left.
	 *
	 * @param int $cart_id The cart's row.
	 * @return void
	 */
	public static function check( $cart_id ) {
		$row = self::find( (int) $cart_id );
		if ( ! $row || ! in_array( $row->status, array( 'open', 'ordered' ), true ) ) {
			return;
		}
		$due = (int) strtotime( $row->updated_at . ' UTC' ) + self::minutes() * MINUTE_IN_SECONDS;
		if ( time() < $due - 5 ) {
			Scheduler::single_at( Scheduler::CART_CHECK, $due, array( (int) $row->id ) );
			return;
		}
		if ( ! Store::sends( 'carts' ) || '' === $row->email ) {
			return;
		}

		$order = (int) $row->order_id ? wc_get_order( (int) $row->order_id ) : self::order_after( $row );
		if ( $order instanceof \WC_Order ) {
			if ( $order->is_paid() || $order->get_date_paid() ) {
				self::update(
					(int) $row->id,
					array(
						'status'   => 'bought',
						'order_id' => (int) $order->get_id(),
					)
				);
				return;
			}
			if ( ! in_array( $order->get_status(), array( 'pending', 'failed', 'cancelled', 'checkout-draft' ), true ) ) {
				// On hold (a bank transfer waits) or anything else a person handles: not a left cart.
				self::update(
					(int) $row->id,
					array(
						'status'   => 'ordered',
						'order_id' => (int) $order->get_id(),
					)
				);
				return;
			}
		}

		$contents = json_decode( (string) $row->contents, true );
		if ( empty( $contents['items'] ) ) {
			return;
		}
		// When it was left (its last change and the store's minutes), not when this check ran: a check
		// that runs late (a missed job) does not make a cart left days ago look fresh to the CRM.
		$left = min( time(), (int) strtotime( $row->updated_at . ' UTC' ) + self::minutes() * MINUTE_IN_SECONDS );
		self::update(
			(int) $row->id,
			array(
				'status'       => 'abandoned',
				'abandoned_at' => gmdate( 'Y-m-d H:i:s', $left ),
				'order_id'     => $order instanceof \WC_Order ? (int) $order->get_id() : (int) $row->order_id,
			)
		);
		self::queue( self::find( (int) $row->id ), 'abandoned' );
	}

	/**
	 * Carts whose check did not run (a missed job): looked at hourly.
	 *
	 * @return void
	 */
	public static function sweep() {
		global $wpdb;
		if ( ! Store::sends( 'carts' ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status IN ('open', 'ordered') AND email <> '' AND updated_at <= %s AND created_at >= %s ORDER BY id ASC LIMIT 50", Installer::carts_table(), Queue::now( -self::minutes() * MINUTE_IN_SECONDS ), Queue::now( -7 * DAY_IN_SECONDS ) ) );
		foreach ( (array) $ids as $id ) {
			self::check( (int) $id );
		}
	}

	/**
	 * Old carts go.
	 *
	 * @return void
	 */
	public static function tidy() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE updated_at < %s', Installer::carts_table(), Queue::now( -self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Queues a cart as abandoned or recovered.
	 *
	 * @param object|null $row    The cart's row.
	 * @param string      $status abandoned or recovered.
	 * @return int The queue row.
	 */
	public static function queue( $row, $status ) {
		if ( ! $row || '' === Connection::key() ) {
			return 0;
		}
		$data = self::build( $row, $status );
		$when = 'recovered' === $status ? (string) $row->recovered_at : (string) $row->abandoned_at;
		$iso  = gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( ( '' !== $when ? $when : Queue::now() ) . ' UTC' ) );
		$id   = Queue::add(
			array(
				'id'          => 'cart:' . $row->cart_key . ':' . $status . ':' . ( 'recovered' === $status ? (int) $row->order_id : $iso ),
				'type'        => 'cart',
				'occurred_at' => $iso,
				'data'        => $data,
			),
			array(
				'object_key' => 'cart:' . $row->cart_key,
				'label'      => 'recovered' === $status ? 'cart_recovered' : 'cart_left',
				'summary'    => array(
					'email' => $row->email,
					'items' => count( $data['items'] ),
				),
				'coalesce'   => false,
			)
		);
		if ( $id ) {
			Scheduler::send_at( time() );
		}
		return $id;
	}

	/**
	 * A cart as the CRM takes it.
	 *
	 * @param object $row    The cart's row.
	 * @param string $status abandoned or recovered.
	 * @return array
	 */
	public static function build( $row, $status ) {
		$contents = json_decode( (string) $row->contents, true );
		$items    = is_array( $contents ) && isset( $contents['items'] ) && is_array( $contents['items'] ) ? $contents['items'] : array();
		return array(
			'key'          => (string) $row->cart_key,
			'status'       => $status,
			'email'        => (string) $row->email,
			'first_name'   => (string) $row->first_name,
			'last_name'    => (string) $row->last_name,
			'phone'        => (string) $row->phone,
			'currency'     => (string) $row->currency,
			'total'        => Store::money( $row->total ),
			'items'        => array_values( $items ),
			'recovery_url' => self::recovery_url( (string) $row->cart_key ),
			'updated_at'   => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row->updated_at . ' UTC' ) ),
			'order_id'     => (int) $row->order_id ? (int) $row->order_id : null,
			'visit'        => Visit::from_kept( json_decode( (string) $row->visit, true ) ),
		);
	}

	/**
	 * The link that puts a cart back.
	 *
	 * @param string $key The cart's key.
	 * @return string
	 */
	public static function recovery_url( $key ) {
		// The cart page, which WooCommerce keeps out of page caches (a cached page would never offer the cart).
		$base = function_exists( 'wc_get_cart_url' ) && wc_get_page_id( 'cart' ) > 0 ? wc_get_cart_url() : '';
		if ( '' === $base && function_exists( 'wc_get_checkout_url' ) ) {
			$base = wc_get_checkout_url();
		}
		return add_query_arg( self::QUERY_ARG, $key, '' !== $base ? $base : home_url( '/' ) );
	}

	/**
	 * A cart's link, or the press of its "Put my cart back" button.
	 *
	 * Opening the link changes nothing: the page offers the saved cart. Only the shopper's own press
	 * of the button, whose form carries a nonce tied to their own session, puts it back.
	 *
	 * @return void
	 */
	public static function maybe_restore() {
		if ( is_admin() || wp_doing_ajax() || ! function_exists( 'WC' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only whether the button was pressed: restore() verifies the nonce before anything changes.
		if ( isset( $_POST[ self::RESTORE_FIELD ] ) ) {
			self::restore();
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the link only says which saved cart to offer; nothing changes until the shopper presses the button, whose form carries a nonce.
		$key = isset( $_GET[ self::QUERY_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::QUERY_ARG ] ) ) : '';
		if ( preg_match( self::KEY_PATTERN, $key ) ) {
			self::offer( $key );
		}
	}

	/**
	 * Someone followed a cart's link: the page they land on offers it.
	 *
	 * @param string $key The cart's key.
	 * @return void
	 */
	private static function offer( $key ) {
		self::load_cart();
		$row = self::restorable( $key );
		if ( ! $row ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}
		// The same browser, still holding this very cart: straight on to checkout.
		if ( ! WC()->cart->is_empty() && self::session_cart_key() === $key ) {
			wp_safe_redirect( self::checkout_url() );
			exit;
		}
		// The button's nonce is tied to this shopper's session, so the session starts before it is made.
		WC()->session->set_customer_session_cookie( true );
		self::$offer   = $row;
		self::$offered = false;
		// Wherever the cart page draws its cart: the cart block, the classic cart (empty or not), and,
		// for a page drawn some other way, above the page's content.
		add_filter( 'render_block_woocommerce/cart', array( __CLASS__, 'offer_before_block' ) );
		add_action( 'woocommerce_before_cart', array( __CLASS__, 'print_offer' ), 5 );
		add_action( 'woocommerce_cart_is_empty', array( __CLASS__, 'print_offer' ), 5 );
		add_filter( 'the_content', array( __CLASS__, 'offer_box' ), 20 );
	}

	/**
	 * Puts the saved cart above the cart block.
	 *
	 * @param string $html The block's HTML.
	 * @return string
	 */
	public static function offer_before_block( $html ) {
		if ( ! self::$offer || self::$offered ) {
			return $html;
		}
		self::$offered = true;
		return self::offer_html( self::$offer, 'block' ) . $html;
	}

	/**
	 * Puts the saved cart above the classic cart, or above "Your cart is currently empty".
	 *
	 * @return void
	 */
	public static function print_offer() {
		if ( ! self::$offer || self::$offered ) {
			return;
		}
		self::$offered = true;
		echo wp_kses( self::offer_html( self::$offer, 'classic' ), self::offer_tags() );
	}

	/**
	 * The HTML the saved cart's notice is made of.
	 *
	 * @return array
	 */
	private static function offer_tags() {
		return array(
			'div'    => array(
				'class' => true,
				'role'  => true,
			),
			'svg'    => array(
				'xmlns'       => true,
				'viewbox'     => true,
				'width'       => true,
				'height'      => true,
				'aria-hidden' => true,
				'focusable'   => true,
			),
			'path'   => array( 'd' => true ),
			'form'   => array(
				'method' => true,
				'action' => true,
				'class'  => true,
				'style'  => true,
			),
			'input'  => array(
				'type'  => true,
				'id'    => true,
				'name'  => true,
				'value' => true,
			),
			'button' => array(
				'type'  => true,
				'class' => true,
			),
			'span'   => array( 'class' => true ),
			'bdi'    => array(),
		);
	}

	/**
	 * Puts the saved cart above the page the link landed on, when the cart was drawn neither way above.
	 *
	 * @param string $content The page's content.
	 * @return string
	 */
	public static function offer_box( $content ) {
		if ( ! self::$offer || self::$offered || doing_action( 'wp_head' ) || ! ( is_cart() || is_checkout() ) || (int) get_the_ID() !== (int) get_queried_object_id() ) {
			return $content;
		}
		self::$offered = true;
		$style         = function_exists( 'has_block' ) && ( has_block( 'woocommerce/cart' ) || has_block( 'woocommerce/checkout' ) ) ? 'block' : 'classic';
		return self::offer_html( self::$offer, $style ) . $content;
	}

	/**
	 * "Welcome back. Your saved cart: Peony box, $64.00." and its button, as WooCommerce shows a notice.
	 *
	 * @param object $row   The cart's row.
	 * @param string $style block (the cart block's notice) or classic.
	 * @return string
	 */
	public static function offer_html( $row, $style = 'classic' ) {
		$contents = json_decode( (string) $row->contents, true );
		$items    = is_array( $contents ) && isset( $contents['items'] ) && is_array( $contents['items'] ) ? array_values( $contents['items'] ) : array();
		$first    = isset( $items[0]['name'] ) && is_scalar( $items[0]['name'] ) ? (string) $items[0]['name'] : '';
		$others   = count( $items ) - 1;
		$what     = $others > 0
			/* translators: 1: a product's name, 2: how many other products are in the cart. */
			? sprintf( _n( '%1$s and %2$d more item', '%1$s and %2$d more items', $others, 'automatenexus-crm' ), $first, $others )
			: $first;
		if ( '' === $first ) {
			$text = esc_html__( 'Welcome back. Your saved cart is ready.', 'automatenexus-crm' );
		} else {
			$text = sprintf(
				/* translators: 1: what is in the cart, such as "Peony box and 2 more items", 2: its total. */
				esc_html__( 'Welcome back. Your saved cart: %1$s, %2$s.', 'automatenexus-crm' ),
				esc_html( $what ),
				wp_kses_post( wc_price( (float) $row->total, array( 'currency' => (string) $row->currency ) ) )
			);
		}
		if ( WC()->cart && ! WC()->cart->is_empty() ) {
			$text .= ' ' . esc_html__( 'It takes the place of what is in your cart now.', 'automatenexus-crm' );
		}

		$form  = '<form method="post" action="' . esc_url( self::landing_url() ) . '" class="ancrm-saved-cart__form" style="display:inline">';
		$form .= wp_nonce_field( self::RESTORE_ACTION . $row->cart_key, self::NONCE_FIELD, false, false );
		$form .= '<input type="hidden" name="' . esc_attr( self::RESTORE_FIELD ) . '" value="' . esc_attr( $row->cart_key ) . '" />';
		$form .= '<button type="submit" class="button wc-forward wp-element-button">' . esc_html__( 'Put my cart back', 'automatenexus-crm' ) . '</button>';
		$form .= '</form>';

		if ( 'block' === $style ) {
			return '<div class="wc-block-components-notice-banner is-info ancrm-saved-cart" role="status">'
				. '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M12 3.2c-4.8 0-8.8 3.9-8.8 8.8 0 4.8 3.9 8.8 8.8 8.8 4.8 0 8.8-3.9 8.8-8.8 0-4.8-4-8.8-8.8-8.8zm0 16c-4 0-7.2-3.3-7.2-7.2C4.8 8 8 4.8 12 4.8s7.2 3.3 7.2 7.2c0 4-3.2 7.2-7.2 7.2zM11 17h2v-6h-2v6zm0-8h2V7h-2v2z"></path></svg>'
				. '<div class="wc-block-components-notice-banner__content">' . $form . $text . '</div></div>';
		}
		// WooCommerce's own notices put their button first, floated to the end of the line.
		return '<div class="woocommerce-info ancrm-saved-cart" role="status">' . $form . $text . '</div>';
	}

	/**
	 * "Put my cart back" was pressed: with this shopper's own nonce, the cart is put back and they go to checkout.
	 *
	 * @return void
	 */
	private static function restore() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is verified below, before anything changes.
		$key   = isset( $_POST[ self::RESTORE_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::RESTORE_FIELD ] ) ) : '';
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! preg_match( self::KEY_PATTERN, $key ) ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}
		self::load_cart();
		if ( ! wp_verify_nonce( $nonce, self::RESTORE_ACTION . $key ) ) {
			// Another visitor's button, or a page left open too long: the cart is offered again, nothing changes.
			wp_safe_redirect( add_query_arg( self::QUERY_ARG, $key, self::landing_url() ) );
			exit;
		}
		$row = self::restorable( $key );
		if ( ! $row ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}

		$contents = json_decode( (string) $row->contents, true );
		WC()->cart->empty_cart();
		foreach ( isset( $contents['restore'] ) && is_array( $contents['restore'] ) ? $contents['restore'] : array() as $line ) {
			if ( empty( $line['product_id'] ) ) {
				continue;
			}
			try {
				WC()->cart->add_to_cart( (int) $line['product_id'], max( 1, (int) $line['quantity'] ), (int) $line['variation_id'], isset( $line['variation'] ) && is_array( $line['variation'] ) ? $line['variation'] : array() );
			} catch ( \Throwable $e ) {
				Log::error( 'A left cart\'s line could not be put back: ' . $e->getMessage() );
			}
		}
		WC()->session->set( self::SESSION_KEY, $key );
		WC()->session->set(
			self::SESSION_CONTACT,
			array(
				'email'      => $row->email,
				'first_name' => $row->first_name,
				'last_name'  => $row->last_name,
				'phone'      => $row->phone,
			)
		);
		// Someone signed in (the shop's owner trying the link) keeps their own account as it is.
		$own = ! is_user_logged_in() || 0 === strcasecmp( (string) wp_get_current_user()->user_email, (string) $row->email );
		if ( WC()->customer && $own ) {
			if ( ! WC()->customer->get_billing_email() ) {
				WC()->customer->set_billing_email( $row->email );
			}
			if ( ! WC()->customer->get_billing_first_name() && '' !== $row->first_name ) {
				WC()->customer->set_billing_first_name( $row->first_name );
			}
			if ( ! WC()->customer->get_billing_last_name() && '' !== $row->last_name ) {
				WC()->customer->set_billing_last_name( $row->last_name );
			}
			if ( ! WC()->customer->get_billing_phone() && '' !== $row->phone ) {
				WC()->customer->set_billing_phone( $row->phone );
			}
			WC()->customer->save();
		}
		self::update(
			(int) $row->id,
			array(
				'status'     => 'open',
				'order_id'   => 0,
				'updated_at' => Queue::now(),
			)
		);
		Scheduler::single_at( Scheduler::CART_CHECK, time() + self::minutes() * MINUTE_IN_SECONDS, array( (int) $row->id ) );
		self::$dirty = false;

		wp_safe_redirect( self::checkout_url() );
		exit;
	}

	/**
	 * The cart and session WooCommerce keeps for this visitor, loaded early enough for the link.
	 *
	 * @return void
	 */
	private static function load_cart() {
		if ( function_exists( 'wc_load_cart' ) && ( ! WC()->cart || ! WC()->session ) ) {
			wc_load_cart();
		}
	}

	/**
	 * A cart that can still be put back: known, not bought, and this visitor has a cart to put it in.
	 *
	 * @param string $key The cart's key.
	 * @return object|null
	 */
	private static function restorable( $key ) {
		$row = self::find_by_key( $key );
		if ( ! $row || ! WC()->cart || ! WC()->session || in_array( $row->status, array( 'recovered', 'bought' ), true ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * What else the link carried (the CRM's utm tags), lists left out.
	 *
	 * @return array
	 */
	private static function carried() {
		return array_map(
			'strval',
			array_filter(
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only carried on to the next page.
				array_diff_key( map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ), array( self::QUERY_ARG => true ) ),
				'is_scalar'
			)
		);
	}

	/**
	 * Where the button posts: the page the link landed on, with what else it carried.
	 *
	 * @return string
	 */
	private static function landing_url() {
		$base = wc_get_page_id( 'cart' ) > 0 ? wc_get_cart_url() : wc_get_checkout_url();
		return add_query_arg( array_map( 'rawurlencode', self::carried() ), $base );
	}

	/**
	 * Checkout, with what else the link carried.
	 *
	 * @return string
	 */
	private static function checkout_url() {
		return add_query_arg( array_map( 'rawurlencode', self::carried() ), wc_get_checkout_url() );
	}

	/**
	 * A shopper who is not signed in gets this plugin's checkout nonces tied to their own WooCommerce
	 * session, as WooCommerce does for its own; WordPress alone would give every such visitor the same one.
	 *
	 * @param int|string $uid    The user the nonce is for (0 when not signed in).
	 * @param string|int $action The nonce's action.
	 * @return int|string
	 */
	public static function guest_nonce_owner( $uid, $action ) {
		$action = (string) $action;
		if ( self::CHECKOUT_ACTION !== $action && 0 !== strpos( $action, self::RESTORE_ACTION ) ) {
			return $uid;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! method_exists( WC()->session, 'has_session' ) || ! method_exists( WC()->session, 'get_customer_unique_id' ) || ! WC()->session->has_session() ) {
			return $uid;
		}
		$owner = (string) WC()->session->get_customer_unique_id();
		return '' !== $owner ? $owner : $uid;
	}

	/**
	 * The followed cart's key in this shopper's session, '' when none.
	 *
	 * @return string
	 */
	public static function session_cart_key() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return '';
		}
		// A cart put back by its link keeps its own key.
		$key = (string) WC()->session->get( self::SESSION_KEY, '' );
		if ( preg_match( self::KEY_PATTERN, $key ) ) {
			return $key;
		}
		$customer = (string) WC()->session->get_customer_id();
		if ( '' === $customer ) {
			return '';
		}
		$round = (int) WC()->session->get( self::SESSION_ROUND, 0 );
		return substr( hash_hmac( 'sha256', $customer . '|' . $round, self::key_secret() ), 0, 32 );
	}

	/**
	 * The random secret cart keys are made with. It is this plugin's own and never leaves the site.
	 *
	 * @return string
	 */
	private static function key_secret() {
		$secret = get_option( self::SECRET_OPTION, '' );
		if ( ! is_string( $secret ) || ! preg_match( '/^[a-f0-9]{64}$/', $secret ) ) {
			// add_option() keeps the first of two requests that arrive together; both then read that one.
			add_option( self::SECRET_OPTION, bin2hex( random_bytes( 32 ) ), '', false );
			$secret = (string) get_option( self::SECRET_OPTION, '' );
		}
		return $secret;
	}

	/**
	 * The store's "counted after" minutes.
	 *
	 * @return int
	 */
	private static function minutes() {
		return (int) Settings::get( 'cart_minutes' );
	}

	/**
	 * An order this cart's shopper placed after the cart was started (when its link to the order was missed).
	 *
	 * @param object $row The cart's row.
	 * @return \WC_Order|null
	 */
	private static function order_after( $row ) {
		$orders = wc_get_orders(
			array(
				'billing_email' => $row->email,
				'date_created'  => '>=' . (int) strtotime( $row->created_at . ' UTC' ),
				'type'          => 'shop_order',
				'limit'         => 1,
				'orderby'       => 'date',
				'order'         => 'DESC',
			)
		);
		return $orders && $orders[0] instanceof \WC_Order ? $orders[0] : null;
	}

	/**
	 * One cart's row.
	 *
	 * @param int $id The row.
	 * @return object|null
	 */
	public static function find( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Installer::carts_table(), (int) $id ) );
	}

	/**
	 * A cart's row by its key.
	 *
	 * @param string $key The key.
	 * @return object|null
	 */
	public static function find_by_key( $key ) {
		global $wpdb;
		if ( ! preg_match( self::KEY_PATTERN, (string) $key ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE cart_key = %s', Installer::carts_table(), $key ) );
	}

	/**
	 * Changes a cart's row.
	 *
	 * @param int   $id   The row.
	 * @param array $data The columns.
	 * @return void
	 */
	private static function update( $id, array $data ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->update( Installer::carts_table(), $data, array( 'id' => (int) $id ) );
	}
}
