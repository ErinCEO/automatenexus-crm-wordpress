<?php
/**
 * "Recent activity": what a row of the log says in words.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * Log rows in words.
 */
final class Activity {

	/**
	 * When, what, the order or cart, and the result of one row.
	 *
	 * @param object $row A row of the log.
	 * @return array{when:string,what:string,subject:string,state:string,pill:string,note:string,retry:bool}
	 */
	public static function describe( $row ) {
		$summary = json_decode( (string) $row->summary, true );
		$summary = is_array( $summary ) ? $summary : array();
		$created = (int) strtotime( $row->created_at . ' UTC' );

		return array_merge(
			array(
				/* translators: %s: a time span such as "2 mins". */
				'when'    => sprintf( __( '%s ago', 'automatenexus-crm' ), human_time_diff( $created, time() ) ),
				'what'    => self::what( (string) $row->label, $summary ),
				'subject' => self::subject( (string) $row->type, $summary ),
			),
			self::result( $row )
		);
	}

	/**
	 * What happened, in a few words.
	 *
	 * @param string $label   The row's label.
	 * @param array  $summary The row's summary.
	 * @return string
	 */
	public static function what( $label, array $summary ) {
		switch ( $label ) {
			case 'order_new':
				return __( 'New order', 'automatenexus-crm' );
			case 'order_paid':
				return __( 'Order paid', 'automatenexus-crm' );
			case 'order_refund':
				return __( 'Refund', 'automatenexus-crm' );
			case 'order_status':
				$status = isset( $summary['status'] ) ? (string) $summary['status'] : '';
				$names  = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();
				if ( isset( $names[ 'wc-' . $status ] ) ) {
					/* translators: %s: an order status such as "Completed". */
					return sprintf( __( 'Order %s', 'automatenexus-crm' ), strtolower( $names[ 'wc-' . $status ] ) );
				}
				return __( 'Order updated', 'automatenexus-crm' );
			case 'order_update':
				return __( 'Order updated', 'automatenexus-crm' );
			case 'order_import':
				return __( 'Past order', 'automatenexus-crm' );
			case 'customer':
				return __( 'Customer', 'automatenexus-crm' );
			case 'cart_left':
				return __( 'Cart left', 'automatenexus-crm' );
			case 'cart_recovered':
				return __( 'Left cart bought', 'automatenexus-crm' );
			case 'form_entry':
				return __( 'Form entry', 'automatenexus-crm' );
		}
		return __( 'Change', 'automatenexus-crm' );
	}

	/**
	 * The order, cart, customer or form.
	 *
	 * @param string $type    The event's type.
	 * @param array  $summary The row's summary.
	 * @return string Plain text.
	 */
	public static function subject( $type, array $summary ) {
		$parts = array();
		switch ( $type ) {
			case 'order':
				if ( ! empty( $summary['number'] ) ) {
					$parts[] = '#' . $summary['number'];
				}
				if ( ! empty( $summary['name'] ) ) {
					$parts[] = $summary['name'];
				}
				if ( isset( $summary['refunded'] ) && '' !== (string) $summary['refunded'] && ! empty( $summary['refund_label'] ) ) {
					/* translators: 1: an amount refunded, 2: the order's total, such as "$24.00 of $64.00". */
					$parts[] = sprintf( __( '%1$s of %2$s', 'automatenexus-crm' ), self::money( $summary['refunded'], $summary ), self::money( $summary['total'], $summary ) );
				} elseif ( isset( $summary['total'] ) ) {
					$parts[] = self::money( $summary['total'], $summary );
				}
				break;
			case 'cart':
				if ( ! empty( $summary['email'] ) ) {
					$parts[] = $summary['email'];
				}
				if ( isset( $summary['items'] ) ) {
					/* translators: %s: a number of items. */
					$parts[] = sprintf( _n( '%s item', '%s items', (int) $summary['items'], 'automatenexus-crm' ), number_format_i18n( (int) $summary['items'] ) );
				}
				break;
			case 'customer':
				foreach ( array( 'name', 'email' ) as $field ) {
					if ( ! empty( $summary[ $field ] ) ) {
						$parts[] = $summary[ $field ];
					}
				}
				break;
			case 'form_entry':
				foreach ( array( 'form', 'email' ) as $field ) {
					if ( ! empty( $summary[ $field ] ) ) {
						$parts[] = $summary[ $field ];
					}
				}
				break;
		}
		return implode( ' · ', array_map( 'strval', $parts ) );
	}

	/**
	 * The result: a pill's words and look, a note, and whether "Retry now" applies.
	 *
	 * @param object $row A row of the log.
	 * @return array{state:string,pill:string,note:string,retry:bool}
	 */
	public static function result( $row ) {
		$message = (string) $row->message;
		switch ( $row->status ) {
			case 'done':
			case 'skipped':
				return array(
					'state' => 'on',
					'pill'  => __( 'In the CRM', 'automatenexus-crm' ),
					'note'  => 'skipped' === $row->status ? $message : '',
					'retry' => false,
				);
			case 'sending':
				return array(
					'state' => 'wait',
					'pill'  => __( 'Sending', 'automatenexus-crm' ),
					'note'  => '',
					'retry' => false,
				);
			case 'queued':
				if ( Connection::is_paused() ) {
					return array(
						'state' => 'wait',
						'pill'  => __( 'Paused', 'automatenexus-crm' ),
						'note'  => '',
						'retry' => false,
					);
				}
				if ( (int) $row->attempts > 0 ) {
					$next = (int) strtotime( $row->next_attempt_at . ' UTC' );
					return array(
						'state' => 'wait',
						'pill'  => $next > time()
							/* translators: %s: a time span such as "4 mins". */
							? sprintf( __( 'Trying again in %s', 'automatenexus-crm' ), human_time_diff( time(), $next ) )
							: __( 'Trying again', 'automatenexus-crm' ),
						'note'  => $message,
						'retry' => true,
					);
				}
				return array(
					'state' => 'wait',
					'pill'  => __( 'Waiting to send', 'automatenexus-crm' ),
					'note'  => '',
					'retry' => false,
				);
			case 'refused':
				return array(
					'state' => 'off',
					'pill'  => __( 'Not sent', 'automatenexus-crm' ),
					'note'  => $message,
					'retry' => false,
				);
			case 'failed':
				return array(
					'state' => 'off',
					'pill'  => __( 'Not sent after a day of trying', 'automatenexus-crm' ),
					'note'  => $message,
					'retry' => true,
				);
			case 'cancelled':
				return array(
					'state' => 'off',
					'pill'  => __( 'Not sent', 'automatenexus-crm' ),
					'note'  => $message,
					'retry' => false,
				);
		}
		return array(
			'state' => 'off',
			'pill'  => (string) $row->status,
			'note'  => $message,
			'retry' => false,
		);
	}

	/**
	 * An amount in its currency, as plain text.
	 *
	 * @param mixed $amount  The amount.
	 * @param array $summary The row's summary (its currency).
	 * @return string
	 */
	private static function money( $amount, array $summary ) {
		$currency = isset( $summary['currency'] ) ? (string) $summary['currency'] : '';
		if ( function_exists( 'wc_price' ) ) {
			return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
		}
		return trim( $currency . ' ' . number_format_i18n( (float) $amount, 2 ) );
	}
}
