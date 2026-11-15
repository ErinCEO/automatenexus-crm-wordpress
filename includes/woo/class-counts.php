<?php
/**
 * "1,284 orders and 912 customers in the CRM": counted as the CRM takes them.
 * An order is counted the first time the CRM has it; a customer the first
 * time the CRM has an order or account of theirs.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * The counts.
 */
final class Counts {

	const OPTION      = 'ancrm_counts';
	const USER_SYNCED = 'ancrm_synced_at';

	/**
	 * Hooks the CRM's answers.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'ancrm_event_finished', array( __CLASS__, 'on_finished' ), 10, 3 );
		add_action( 'ancrm_disconnected', array( __CLASS__, 'reset' ) );
	}

	/**
	 * The counts.
	 *
	 * @return array{orders:int,customers:int}
	 */
	public static function get() {
		$counts = get_option( self::OPTION, array() );
		return array(
			'orders'    => is_array( $counts ) && isset( $counts['orders'] ) ? (int) $counts['orders'] : 0,
			'customers' => is_array( $counts ) && isset( $counts['customers'] ) ? (int) $counts['customers'] : 0,
		);
	}

	/**
	 * Starts again (a new connection may be another account).
	 *
	 * @return void
	 */
	public static function reset() {
		delete_option( self::OPTION );
	}

	/**
	 * The CRM answered for one change.
	 *
	 * @param object $row    The change.
	 * @param string $status done, skipped or refused.
	 * @return void
	 */
	public static function on_finished( $row, $status ) {
		if ( ! in_array( $status, array( 'done', 'skipped' ), true ) ) {
			return;
		}
		$event = json_decode( (string) $row->payload, true );
		if ( ! is_array( $event ) || empty( $event['data'] ) ) {
			return;
		}
		if ( 'order' === $row->type ) {
			$summary = json_decode( (string) $row->summary, true );
			self::order_in_crm( $event['data'], is_array( $summary ) && isset( $summary['hash'] ) ? (string) $summary['hash'] : '' );
		} elseif ( 'customer' === $row->type ) {
			self::customer_in_crm( $event['data'] );
		}
	}

	/**
	 * An order the CRM has.
	 *
	 * @param array  $data The order's data as sent.
	 * @param string $hash What the CRM keeps of it, as one value (Orders::state_hash()).
	 * @return void
	 */
	private static function order_in_crm( array $data, $hash = '' ) {
		$order = wc_get_order( isset( $data['id'] ) ? (int) $data['id'] : 0 );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$first = ! $order->get_meta( Orders::META_SYNCED );
		$notes = array(
			Orders::META_SYNCED => time(),
			Orders::META_SENT   => isset( $data['modified_at'] ) ? (string) $data['modified_at'] : '',
		);
		if ( '' !== $hash ) {
			$notes[ Orders::META_HASH ] = $hash;
		}
		Orders::save_own_meta( $order, $notes );
		if ( ! $first ) {
			return;
		}
		$counts = self::get();
		++$counts['orders'];
		if ( self::new_buyer( (string) $order->get_billing_email(), (int) $order->get_id() ) ) {
			++$counts['customers'];
		}
		update_option( self::OPTION, $counts, false );
	}

	/**
	 * A registered customer the CRM has.
	 *
	 * @param array $data The customer's data as sent.
	 * @return void
	 */
	private static function customer_in_crm( array $data ) {
		$user_id = isset( $data['id'] ) ? (int) $data['id'] : 0;
		if ( $user_id <= 0 || get_user_meta( $user_id, self::USER_SYNCED, true ) ) {
			return;
		}
		update_user_meta( $user_id, self::USER_SYNCED, time() );
		$email = isset( $data['email'] ) ? (string) $data['email'] : '';
		$sent  = '' !== $email ? wc_get_orders(
			array(
				'billing_email' => $email,
				'meta_key'      => Orders::META_SYNCED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one order is asked for, by email.
				'limit'         => 1,
				'return'        => 'ids',
			)
		) : array();
		if ( ! $sent ) {
			$counts = self::get();
			++$counts['customers'];
			update_option( self::OPTION, $counts, false );
		}
	}

	/**
	 * Whether no other order of this email, nor their account, was in the CRM before.
	 *
	 * @param string $email    The buyer's email.
	 * @param int    $order_id The order just counted.
	 * @return bool
	 */
	private static function new_buyer( $email, $order_id ) {
		if ( '' === $email ) {
			return false;
		}
		$user = get_user_by( 'email', $email );
		if ( $user && get_user_meta( $user->ID, self::USER_SYNCED, true ) ) {
			return false;
		}
		// This order is among them already: the CRM had another when there are two.
		$sent   = wc_get_orders(
			array(
				'billing_email' => $email,
				'meta_key'      => Orders::META_SYNCED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- two orders at most, by email.
				'limit'         => 2,
				'return'        => 'ids',
			)
		);
		$others = array_diff( array_map( 'intval', (array) $sent ), array( (int) $order_id ) );
		return ! $others;
	}
}
