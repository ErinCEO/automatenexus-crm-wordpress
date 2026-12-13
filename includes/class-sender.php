<?php
/**
 * Sends waiting changes to the CRM in batches of up to 50 (the `events`
 * action) and does what each answer asks (docs/crm-contract.md):
 *
 *   200   each change done, skipped (already there) or refused (never retried); retry: sent again
 *         later with the CRM's message (code time_limit: the CRM ran out of time before it started
 *         this change, so it goes again in the next batch and does not count as a try)
 *   400   the batch as a whole: its changes are sent one at a time; a single one refused
 *   401   key_invalid: the site was disconnected in the CRM, everything stops (any other 401 is tried again like a 5xx)
 *   402   the account has no active plan: the queue waits and tries hourly
 *   429   tried again after Retry-After
 *   5xx   or no answer: each change tried again after 1 min, 5 min, 30 min, 2 h, 12 h, for a day
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The sender.
 */
final class Sender {

	const BATCH = 50;

	/** An order takes the CRM longest to save: a batch carries at most this many (a past-orders import is all orders). */
	const ORDERS_PER_BATCH = 10;

	/** The CRM takes up to 2,000,000 characters a call; a batch stays well under it. */
	const MAX_BYTES = 1500000;

	/** Batches sent in one run before the next run takes over. */
	const BATCHES_PER_RUN = 5;

	const LOCK = 'ancrm_send_lock';

	/**
	 * Hooks the job.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( Scheduler::SEND, array( __CLASS__, 'run' ) );
	}

	/**
	 * Sends what is due, then makes sure the next run is scheduled.
	 *
	 * @return void
	 */
	public static function run() {
		if ( ! Connection::is_connected() || Connection::is_copy() ) {
			return;
		}
		if ( ! self::lock() ) {
			Scheduler::send_at( time() + MINUTE_IN_SECONDS );
			return;
		}
		try {
			Queue::release_stale();
			$status = Connection::status();
			if ( 'paused' === $status['state'] && $status['retry_at'] > time() ) {
				Scheduler::send_at( $status['retry_at'] );
				return;
			}
			$started = time();
			for ( $i = 0; $i < self::BATCHES_PER_RUN; $i++ ) {
				$outcome = self::send_batch();
				if ( 'continue' !== $outcome || time() - $started > 20 ) {
					break;
				}
			}
			self::schedule_next();
		} finally {
			self::unlock();
		}
	}

	/**
	 * Sends one batch.
	 *
	 * @return string continue (more may be due), idle (nothing due) or stop (wait for the next run).
	 */
	public static function send_batch() {
		$rows = self::pick( Queue::due( self::BATCH ) );
		if ( ! $rows ) {
			return 'idle';
		}
		Queue::claim( wp_list_pluck( $rows, 'id' ) );

		$events = array();
		foreach ( $rows as $row ) {
			// Decoded as objects, so an empty object ({}) goes back to the CRM as one, not as [].
			$event = json_decode( (string) $row->payload );
			if ( ! is_object( $event ) || ! isset( $event->id ) ) {
				Queue::finish( $row, 'refused', __( 'This change could not be read back to be sent.', 'automatenexus-crm' ) );
				continue;
			}
			$events[] = array(
				'row'   => $row,
				'event' => self::as_allowed_now( $event ),
			);
		}
		if ( ! $events ) {
			return 'continue';
		}

		$response = Api::call( 'events', array( 'events' => wp_list_pluck( $events, 'event' ) ) );
		$sent     = wp_list_pluck( $events, 'row' );

		if ( $response->ok() ) {
			self::apply_results( $events, $response->get( 'results', array() ) );
			return 'continue';
		}

		switch ( $response->status ) {
			case 400:
				if ( count( $sent ) > 1 ) {
					Queue::send_alone( $sent );
					return 'continue';
				}
				Queue::finish( $sent[0], 'refused', $response->message );
				return 'continue';
			case 401:
				if ( 'key_invalid' === $response->code ) {
					Queue::defer( $sent, time() );
					return 'stop';
				}
				foreach ( $sent as $row ) {
					Queue::retry_later( $row, $response->message );
				}
				return 'stop';
			case 402:
				Queue::defer( $sent, time() + HOUR_IN_SECONDS );
				return 'stop';
			case 429:
				Queue::defer( $sent, time() + max( 1, $response->retry_after ? $response->retry_after : MINUTE_IN_SECONDS ) );
				return 'stop';
			default:
				foreach ( $sent as $row ) {
					Queue::retry_later( $row, $response->message );
				}
				return 'stop';
		}
	}

	/**
	 * A change queued while the owner let purchases or leads go to Meta, and sent after they turned
	 * that off, goes without what was in it for Meta.
	 *
	 * @param object $event The event.
	 * @return object
	 */
	private static function as_allowed_now( $event ) {
		$type = isset( $event->type ) ? $event->type : '';
		if ( ! isset( $event->data ) || ! is_object( $event->data ) ) {
			return $event;
		}
		if ( 'order' === $type && ! Settings::tool( 'meta_purchases' ) ) {
			$event->data->meta = (object) Woo\Order_Payload::no_meta();
		} elseif ( 'form_entry' === $type && ! Settings::tool( 'meta_leads' ) ) {
			$event->data->meta = (object) Forms\Form_Plugins::no_meta();
		}
		// "Ad and visit capture" turned off since: the visit, where they came from and the page's tags stay here.
		if ( ! Settings::tool( 'capture' ) ) {
			if ( isset( $event->data->visit ) ) {
				$event->data->visit = (object) Visit::clean( array() );
			}
			if ( 'form_entry' === $type ) {
				$event->data->referrer = '';
				$event->data->page_url = isset( $event->data->page_url ) ? Visit::without_tags( (string) $event->data->page_url ) : '';
			}
		}
		return $event;
	}

	/**
	 * Up to one batch of due rows, under the size the CRM takes and with at
	 * most ORDERS_PER_BATCH orders; a row sent alone (its batch was refused)
	 * goes in a batch of its own.
	 *
	 * @param object[] $due Due rows, in order.
	 * @return object[]
	 */
	private static function pick( array $due ) {
		$picked = array();
		$bytes  = 0;
		$orders = 0;
		foreach ( $due as $row ) {
			$size  = strlen( (string) $row->payload );
			$order = 'order' === $row->type;
			if ( (int) $row->solo ) {
				return $picked ? $picked : array( $row );
			}
			if ( $picked && ( $bytes + $size > self::MAX_BYTES || ( $order && $orders >= self::ORDERS_PER_BATCH ) ) ) {
				break;
			}
			$picked[] = $row;
			$bytes   += $size;
			$orders  += $order ? 1 : 0;
		}
		return $picked;
	}

	/**
	 * The CRM's answer for each change, in the order they were sent.
	 *
	 * @param array $events  The sent rows and events.
	 * @param mixed $results The answer's results.
	 * @return void
	 */
	private static function apply_results( array $events, $results ) {
		$by_id = array();
		foreach ( is_array( $results ) ? $results : array() as $result ) {
			if ( is_array( $result ) && isset( $result['id'] ) && is_string( $result['id'] ) ) {
				$by_id[ $result['id'] ] = $result;
			}
		}
		foreach ( $events as $i => $item ) {
			$row     = $item['row'];
			$id      = (string) $item['event']->id;
			$result  = isset( $by_id[ $id ] ) ? $by_id[ $id ] : ( isset( $results[ $i ] ) && is_array( $results[ $i ] ) ? $results[ $i ] : null );
			$status  = is_array( $result ) && isset( $result['status'] ) ? $result['status'] : '';
			$message = is_array( $result ) && isset( $result['message'] ) && is_string( $result['message'] ) ? $result['message'] : '';
			if ( 'retry' === $status ) {
				if ( isset( $result['code'] ) && 'time_limit' === $result['code'] ) {
					// Not started (the CRM's time for the batch ran out): in the next batch, not a try.
					Queue::defer( array( $row ), time() );
				} else {
					Queue::retry_later( $row, '' !== $message ? $message : __( 'The CRM could not save this change just now.', 'automatenexus-crm' ) );
				}
				continue;
			}
			if ( ! in_array( $status, array( 'done', 'skipped', 'refused' ), true ) ) {
				Queue::retry_later( $row, __( 'The CRM did not say what it did with this change.', 'automatenexus-crm' ) );
				continue;
			}
			Queue::finish(
				$row,
				$status,
				$message,
				isset( $result['record'] ) && is_array( $result['record'] ) ? $result['record'] : array()
			);
		}
	}

	/**
	 * Schedules the next run for the next due change.
	 *
	 * @return void
	 */
	private static function schedule_next() {
		$next = Queue::next_due();
		if ( ! $next || ! Connection::is_connected() ) {
			return;
		}
		$status = Connection::status();
		if ( 'paused' === $status['state'] ) {
			$next = max( $next, $status['retry_at'] );
		}
		Scheduler::send_at( $next );
	}

	/**
	 * Takes the sender's lock (one sender at a time).
	 *
	 * @return bool
	 */
	private static function lock() {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}
		$held = (int) get_option( self::LOCK );
		if ( $held && time() - $held < 2 * MINUTE_IN_SECONDS ) {
			return false;
		}
		update_option( self::LOCK, time(), false );
		return true;
	}

	/**
	 * Lets go of the lock.
	 *
	 * @return void
	 */
	private static function unlock() {
		delete_option( self::LOCK );
	}
}
