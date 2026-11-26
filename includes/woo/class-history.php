<?php
/**
 * Past orders brought into the CRM (by default the last 90 days, on connect;
 * or 12 months, everything, or none). Each goes as an `order` event with
 * `imported: true`, which the CRM writes quietly: the person, tags and a line
 * on the timeline, but no workflows, no Meta and no touchpoint.
 *
 * It runs in the background, 50 orders at a time, and waits while many of its
 * orders are still waiting to be sent, so the queue stays small.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Woo;

use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Log;
use AutomateNexus\CRM\Queue;
use AutomateNexus\CRM\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Past orders.
 */
final class History {

	const OPTION = 'ancrm_history';
	const BATCH  = 50;

	/** Past orders waiting to be sent, above which the import waits. */
	const MAX_WAITING = 150;

	/**
	 * Hooks the import's job and the start on connect.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( Scheduler::HISTORY, array( __CLASS__, 'batch' ) );
		add_action( 'ancrm_connected', array( __CLASS__, 'on_connected' ) );
	}

	/**
	 * The choices.
	 *
	 * @return array<string,string>
	 */
	public static function ranges() {
		return array(
			'90d'  => __( 'Last 90 days', 'automatenexus-crm' ),
			'12m'  => __( 'Last 12 months', 'automatenexus-crm' ),
			'all'  => __( 'Everything', 'automatenexus-crm' ),
			'none' => __( 'None', 'automatenexus-crm' ),
		);
	}

	/**
	 * "the last 90 days", for a sentence.
	 *
	 * @param string $range A choice.
	 * @return string
	 */
	public static function range_phrase( $range ) {
		switch ( $range ) {
			case '12m':
				return __( 'the last 12 months', 'automatenexus-crm' );
			case 'all':
				return __( 'every past order', 'automatenexus-crm' );
			default:
				return __( 'the last 90 days', 'automatenexus-crm' );
		}
	}

	/**
	 * The import's state.
	 *
	 * @return array{range:string,state:string,page:int,orders:int,customers:int,started_at:int,done_at:int}
	 */
	public static function status() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$range = isset( $saved['range'] ) && isset( self::ranges()[ $saved['range'] ] ) ? $saved['range'] : '90d';
		return array(
			'range'      => $range,
			'state'      => isset( $saved['state'] ) ? (string) $saved['state'] : 'idle',
			'page'       => isset( $saved['page'] ) ? (int) $saved['page'] : 0,
			'orders'     => isset( $saved['orders'] ) ? (int) $saved['orders'] : 0,
			'customers'  => isset( $saved['customers'] ) ? (int) $saved['customers'] : 0,
			'started_at' => isset( $saved['started_at'] ) ? (int) $saved['started_at'] : 0,
			'done_at'    => isset( $saved['done_at'] ) ? (int) $saved['done_at'] : 0,
			'cutoff'     => isset( $saved['cutoff'] ) ? (int) $saved['cutoff'] : 0,
		);
	}

	/**
	 * The chosen range.
	 *
	 * @return string
	 */
	public static function range() {
		return self::status()['range'];
	}

	/**
	 * Chooses how far back.
	 *
	 * @param string $range 90d, 12m, all or none.
	 * @return void
	 */
	public static function set_range( $range ) {
		if ( ! isset( self::ranges()[ $range ] ) ) {
			return;
		}
		$status          = self::status();
		$status['range'] = $range;
		update_option( self::OPTION, $status, false );
	}

	/**
	 * On connect: the chosen past orders (90 days unless chosen otherwise), once per workspace.
	 *
	 * @param array $connection The CRM's Connection.
	 * @return void
	 */
	public static function on_connected( $connection ) {
		$status = self::status();
		if ( 'none' === $status['range'] || 'running' === $status['state'] ) {
			return;
		}
		$place = Connection::place( is_array( $connection ) ? $connection : array() );
		// organization:workspace, or the organization alone when the CRM names no workspace.
		$where = '' === $place['workspace_id'] ? $place['organization_id'] : $place['organization_id'] . ':' . $place['workspace_id'];
		$done  = (array) get_option( 'ancrm_history_done_for', array() );
		if ( '' !== $place['organization_id'] && in_array( $where, $done, true ) ) {
			return;
		}
		self::start( $status['range'] );
		if ( '' !== $place['organization_id'] ) {
			$done[] = $where;
			update_option( 'ancrm_history_done_for', array_values( array_unique( $done ) ), false );
		}
	}

	/**
	 * Starts bringing past orders in.
	 *
	 * @param string $range 90d, 12m or all.
	 * @return void
	 */
	public static function start( $range ) {
		if ( ! in_array( $range, array( '90d', '12m', 'all' ), true ) ) {
			return;
		}
		$cutoff = 0;
		if ( '90d' === $range ) {
			$cutoff = time() - 90 * DAY_IN_SECONDS;
		} elseif ( '12m' === $range ) {
			$cutoff = strtotime( '-12 months' );
		}
		update_option(
			self::OPTION,
			array(
				'range'      => $range,
				'state'      => 'running',
				'page'       => 0,
				'orders'     => 0,
				'customers'  => 0,
				'started_at' => time(),
				'done_at'    => 0,
				'cutoff'     => (int) $cutoff,
			),
			false
		);
		Scheduler::single_at( Scheduler::HISTORY, time(), array() );
	}

	/**
	 * Stops the import (what was queued still goes).
	 *
	 * @return void
	 */
	public static function stop() {
		$status          = self::status();
		$status['state'] = 'stopped';
		update_option( self::OPTION, $status, false );
		Scheduler::unschedule( Scheduler::HISTORY );
	}

	/**
	 * One part of the import: the next 50 orders.
	 *
	 * @return void
	 */
	public static function batch() {
		$status = self::status();
		if ( 'running' !== $status['state'] || ! Connection::is_connected() ) {
			return;
		}
		if ( Queue::waiting( true ) > self::MAX_WAITING ) {
			Scheduler::single_at( Scheduler::HISTORY, time() + MINUTE_IN_SECONDS, array() );
			return;
		}

		$query = array(
			'type'    => 'shop_order',
			'status'  => array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ),
			'limit'   => self::BATCH,
			'page'    => $status['page'] + 1,
			'orderby' => 'ID',
			'order'   => 'ASC',
			'return'  => 'objects',
		);
		if ( $status['cutoff'] ) {
			$query['date_created'] = '>=' . $status['cutoff'];
		}
		$orders = wc_get_orders( $query );

		foreach ( $orders as $order ) {
			try {
				if ( ! Orders::is_sendable( $order ) || $order->get_meta( Orders::META_SYNCED ) ) {
					continue;
				}
				Orders::ensure_event_id( $order );
				if ( Orders::queue( $order, 'order_import', true ) ) {
					++$status['orders'];
					if ( self::first_of_buyer( $order, $status['cutoff'] ) ) {
						++$status['customers'];
					}
				}
			} catch ( \Throwable $e ) {
				Log::error( sprintf( 'Past order %d was not queued: %s', $order->get_id(), $e->getMessage() ) );
			}
		}

		++$status['page'];
		if ( count( $orders ) < self::BATCH ) {
			$status['state']   = 'done';
			$status['done_at'] = time();
		}
		update_option( self::OPTION, $status, false );

		Scheduler::send_at( time() );
		if ( 'running' === $status['state'] ) {
			Scheduler::single_at( Scheduler::HISTORY, time(), array() );
		}
	}

	/**
	 * What the import did, in a sentence.
	 *
	 * @param array $status The import's state.
	 * @return string
	 */
	public static function status_sentence( array $status ) {
		$quiet = __( 'Imports start no workflows and send nothing to Meta.', 'automatenexus-crm' );
		if ( 'done' === $status['state'] && $status['done_at'] ) {
			return sprintf(
				/* translators: 1: a date such as "24 Oct", 2: "1,284 orders", 3: "912 customers", 4: the sentence about workflows and Meta. */
				__( 'Done %1$s: %2$s, %3$s. %4$s', 'automatenexus-crm' ),
				wp_date( 'j M', $status['done_at'] ),
				/* translators: %s: a number of orders. */
				sprintf( _n( '%s order', '%s orders', $status['orders'], 'automatenexus-crm' ), number_format_i18n( $status['orders'] ) ),
				/* translators: %s: a number of customers. */
				sprintf( _n( '%s customer', '%s customers', $status['customers'], 'automatenexus-crm' ), number_format_i18n( $status['customers'] ) ),
				$quiet
			);
		}
		if ( 'stopped' === $status['state'] ) {
			return sprintf(
				/* translators: 1: a number of orders, 2: the sentence about workflows and Meta. */
				__( 'Stopped after %1$s. %2$s', 'automatenexus-crm' ),
				/* translators: %s: a number of orders. */
				sprintf( _n( '%s order', '%s orders', $status['orders'], 'automatenexus-crm' ), number_format_i18n( $status['orders'] ) ),
				$quiet
			);
		}
		return $quiet;
	}

	/**
	 * Whether this is the first order in the import's range of its buyer (for "912 customers").
	 *
	 * @param \WC_Order $order  The order.
	 * @param int       $cutoff The range's start, 0 for everything.
	 * @return bool
	 */
	private static function first_of_buyer( \WC_Order $order, $cutoff ) {
		$email = (string) $order->get_billing_email();
		if ( '' === $email ) {
			return false;
		}
		$query = array(
			'type'          => 'shop_order',
			'billing_email' => $email,
			'limit'         => 1,
			'orderby'       => 'ID',
			'order'         => 'ASC',
			'return'        => 'ids',
		);
		if ( $cutoff ) {
			$query['date_created'] = '>=' . $cutoff;
		}
		$first = wc_get_orders( $query );
		return $first && (int) $first[0] === (int) $order->get_id();
	}
}
