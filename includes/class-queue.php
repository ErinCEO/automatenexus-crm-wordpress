<?php
/**
 * What goes to the CRM, and what happened to it: one row per change in
 * {prefix}ancrm_events, sent in batches by the Sender, kept 30 days and shown
 * as "Recent activity".
 *
 * A change that is still waiting when the same thing changes again (an order
 * paid a second after it was placed) is replaced by the newer state, so the
 * CRM gets the order once, as it is now.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The queue and its log.
 */
final class Queue {

	/** Waits after the 1st, 2nd … 5th failed try (1 min, 5 min, 30 min, 2 h, 12 h). */
	const BACKOFF = array( 60, 300, 1800, 7200, 43200 );

	/** How long a change is tried for. */
	const TRY_FOR = DAY_IN_SECONDS;

	/** How long the log is kept. */
	const KEEP_DAYS = 30;

	/** What a newer change keeps of an older one waiting for the same order. */
	const LABEL_WEIGHT = array(
		'order_refund' => 5,
		'order_paid'   => 4,
		'order_new'    => 3,
		'order_status' => 2,
		'order_update' => 1,
	);

	/**
	 * Adds a change.
	 *
	 * @param array $event The contract's Event: id, type, occurred_at, data.
	 * @param array $opts  object_key (order:1042), label, summary, imported, coalesce.
	 * @return int The row's id, 0 when nothing was added.
	 */
	public static function add( array $event, array $opts ) {
		global $wpdb;
		$table      = Installer::events_table();
		$event_id   = substr( (string) $event['id'], 0, 200 );
		$object_key = substr( (string) $opts['object_key'], 0, 100 );
		$label      = isset( $opts['label'] ) ? (string) $opts['label'] : '';
		$summary    = isset( $opts['summary'] ) ? wp_json_encode( $opts['summary'] ) : null;
		$imported   = ! empty( $opts['imported'] ) ? 1 : 0;
		$payload    = wp_json_encode( $event );
		$now        = self::now();

		if ( '' === $event_id || false === $payload ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$same = $wpdb->get_row( $wpdb->prepare( 'SELECT id, status FROM %i WHERE event_id = %s', $table, $event_id ) );
		if ( $same ) {
			return (int) $same->id;
		}

		if ( ! empty( $opts['coalesce'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$waiting = $wpdb->get_row( $wpdb->prepare( "SELECT id, label FROM %i WHERE object_key = %s AND status = 'queued' AND imported = %d ORDER BY id DESC LIMIT 1", $table, $object_key, $imported ) );
			if ( $waiting ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
				$wpdb->update(
					$table,
					array(
						'event_id'   => $event_id,
						'payload'    => $payload,
						'label'      => self::stronger_label( (string) $waiting->label, $label ),
						'summary'    => $summary,
						'updated_at' => $now,
					),
					array(
						'id'     => (int) $waiting->id,
						'status' => 'queued',
					)
				);
				if ( $wpdb->rows_affected ) {
					return (int) $waiting->id;
				}
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table.
		$added = $wpdb->insert(
			$table,
			array(
				'event_id'        => $event_id,
				'type'            => substr( (string) $event['type'], 0, 20 ),
				'object_key'      => $object_key,
				'label'           => $label,
				'summary'         => $summary,
				'payload'         => $payload,
				'status'          => 'queued',
				'attempts'        => 0,
				'imported'        => $imported,
				'created_at'      => $now,
				'updated_at'      => $now,
				'next_attempt_at' => $now,
				'deadline_at'     => self::now( self::TRY_FOR ),
			)
		);
		return $added ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * The changes due now, live ones first, then past orders being brought in.
	 *
	 * @param int $limit At most this many.
	 * @return object[]
	 */
	public static function due( $limit ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'queued' AND next_attempt_at <= %s ORDER BY imported ASC, id ASC LIMIT %d", Installer::events_table(), self::now(), (int) $limit ) );
	}

	/**
	 * When the next waiting change is due, 0 when nothing waits.
	 *
	 * @return int
	 */
	public static function next_due() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$next = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(next_attempt_at) FROM %i WHERE status = 'queued'", Installer::events_table() ) );
		return $next ? (int) strtotime( $next . ' UTC' ) : 0;
	}

	/**
	 * Marks rows as being sent, so a second sender does not send them too.
	 *
	 * @param int[] $ids The rows.
	 * @return void
	 */
	public static function claim( array $ids ) {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return;
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; $in is a list of %d placeholders.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'sending', updated_at = %s WHERE status = 'queued' AND id IN ($in)", array_merge( array( Installer::events_table(), self::now() ), $ids ) ) );
	}

	/**
	 * Rows left "sending" by a sender that stopped half way go back to waiting.
	 *
	 * @return void
	 */
	public static function release_stale() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'queued' WHERE status = 'sending' AND updated_at < %s", Installer::events_table(), self::now( -10 * MINUTE_IN_SECONDS ) ) );
	}

	/**
	 * What the CRM answered for one change.
	 *
	 * @param object $row    The row.
	 * @param string $status done, skipped or refused.
	 * @param string $message The CRM's sentence.
	 * @param array  $record  The CRM's record: type and id.
	 * @return void
	 */
	public static function finish( $row, $status, $message = '', array $record = array() ) {
		global $wpdb;
		$data = array(
			'status'      => $status,
			'message'     => '' === $message ? null : substr( $message, 0, 500 ),
			'record_type' => isset( $record['type'] ) && is_string( $record['type'] ) ? substr( $record['type'], 0, 40 ) : null,
			'record_id'   => isset( $record['id'] ) && is_scalar( $record['id'] ) ? substr( (string) $record['id'], 0, 64 ) : null,
			'attempts'    => (int) $row->attempts + 1,
			'updated_at'  => self::now(),
			'sent_at'     => self::now(),
		);
		if ( 'refused' !== $status ) {
			// What went is no longer needed in full; the summary stays for the log.
			$data['payload'] = null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->update( Installer::events_table(), $data, array( 'id' => (int) $row->id ) );

		/**
		 * Fires when the CRM has answered for one change.
		 *
		 * @param object $row    The row as it was sent.
		 * @param string $status done, skipped or refused.
		 * @param array  $record The CRM's record.
		 */
		do_action( 'ancrm_event_finished', $row, $status, $record );
	}

	/**
	 * A try that failed: tried again later, or given up after a day.
	 *
	 * @param object $row     The row.
	 * @param string $message Why it failed.
	 * @return void
	 */
	public static function retry_later( $row, $message ) {
		global $wpdb;
		$attempts = (int) $row->attempts + 1;
		$deadline = (int) strtotime( $row->deadline_at . ' UTC' );
		$wait     = self::BACKOFF[ min( $attempts, count( self::BACKOFF ) ) - 1 ];
		$next     = min( time() + $wait, $deadline );
		$data     = array(
			'status'          => 'queued',
			'attempts'        => $attempts,
			'message'         => substr( $message, 0, 500 ),
			'next_attempt_at' => gmdate( 'Y-m-d H:i:s', $next ),
			'updated_at'      => self::now(),
		);
		if ( time() >= $deadline ) {
			$data['status'] = 'failed';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->update( Installer::events_table(), $data, array( 'id' => (int) $row->id ) );
	}

	/**
	 * Puts rows back to wait until $timestamp, without counting a try (429, 402).
	 *
	 * @param object[] $rows      The rows.
	 * @param int      $timestamp When they are due.
	 * @return void
	 */
	public static function defer( array $rows, $timestamp ) {
		global $wpdb;
		foreach ( $rows as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$wpdb->update(
				Installer::events_table(),
				array(
					'status'          => 'queued',
					'next_attempt_at' => gmdate( 'Y-m-d H:i:s', (int) $timestamp ),
					'deadline_at'     => gmdate( 'Y-m-d H:i:s', max( (int) strtotime( $row->deadline_at . ' UTC' ), (int) $timestamp + HOUR_IN_SECONDS ) ),
					'updated_at'      => self::now(),
				),
				array( 'id' => (int) $row->id )
			);
		}
	}

	/**
	 * A row is sent on its own from now on (its batch was refused as a whole).
	 *
	 * @param object[] $rows The rows.
	 * @return void
	 */
	public static function send_alone( array $rows ) {
		global $wpdb;
		foreach ( $rows as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$wpdb->update(
				Installer::events_table(),
				array(
					'status'     => 'queued',
					'solo'       => 1,
					'updated_at' => self::now(),
				),
				array( 'id' => (int) $row->id )
			);
		}
	}

	/**
	 * "Retry now": a waiting or given-up change is sent at once (and tried for another day).
	 *
	 * @param int $id The row.
	 * @return bool Whether there was one to retry.
	 */
	public static function retry_now( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'queued', next_attempt_at = %s, deadline_at = GREATEST(deadline_at, %s), updated_at = %s WHERE id = %d AND status IN ('queued', 'failed') AND payload IS NOT NULL",
				Installer::events_table(),
				self::now(),
				self::now( self::TRY_FOR ),
				self::now(),
				(int) $id
			)
		);
		if ( $changed ) {
			Scheduler::send_at( time() );
		}
		return (bool) $changed;
	}

	/**
	 * Since when the oldest change that is due has waited to be sent (a Unix time), 0 when none is overdue.
	 *
	 * @return int
	 */
	public static function overdue_since() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$oldest = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(next_attempt_at) FROM %i WHERE status = 'queued' AND next_attempt_at <= %s", Installer::events_table(), self::now() ) );
		return $oldest ? (int) strtotime( $oldest . ' UTC' ) : 0;
	}

	/**
	 * Whether a change of this object (order:1042) is waiting or being sent.
	 *
	 * @param string $object_key The object.
	 * @return bool
	 */
	public static function has_open( $object_key ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE object_key = %s AND status IN ('queued', 'sending') LIMIT 1", Installer::events_table(), substr( (string) $object_key, 0, 100 ) ) );
	}

	/**
	 * Waiting changes are given another day (after a pause, or a new connection to the same account).
	 *
	 * @return void
	 */
	public static function extend_deadlines() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET deadline_at = GREATEST(deadline_at, %s) WHERE status IN ('queued', 'sending')", Installer::events_table(), self::now( self::TRY_FOR ) ) );
	}

	/**
	 * Waiting changes are dropped (the site was disconnected, or connected to another account or workspace).
	 *
	 * @param string $message Why.
	 * @return void
	 */
	public static function cancel_waiting( $message ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'cancelled', message = %s, payload = NULL, updated_at = %s WHERE status IN ('queued', 'sending')", Installer::events_table(), $message, self::now() ) );
	}

	/**
	 * Tidies the log: rows older than 30 days go; changes past their day are given up.
	 *
	 * @return void
	 */
	public static function tidy() {
		global $wpdb;
		$table = Installer::events_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE created_at < %s AND status IN ('done', 'skipped', 'refused', 'failed', 'cancelled')", $table, self::now( -self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
		if ( 'ok' === Connection::state() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'failed', updated_at = %s WHERE status = 'queued' AND deadline_at < %s", $table, self::now(), self::now( -HOUR_IN_SECONDS ) ) );
		}
	}

	/**
	 * The newest rows for "Recent activity" (past orders being brought in only when they went wrong).
	 *
	 * @param int    $limit  How many.
	 * @param int    $offset From.
	 * @param string $types  Comma-separated types to show, '' for all.
	 * @return object[]
	 */
	public static function recent( $limit = 20, $offset = 0, $types = '' ) {
		global $wpdb;
		$types = array_filter( array_map( 'trim', explode( ',', $types ) ) );
		if ( $types ) {
			$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; $in is a list of %s placeholders.
			return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE (imported = 0 OR status IN ('refused', 'failed')) AND type IN ($in) ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( array( Installer::events_table() ), $types, array( (int) $limit, (int) $offset ) ) ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE (imported = 0 OR status IN ('refused', 'failed')) ORDER BY id DESC LIMIT %d OFFSET %d", Installer::events_table(), (int) $limit, (int) $offset ) );
	}

	/**
	 * One row.
	 *
	 * @param int $id The row.
	 * @return object|null
	 */
	public static function find( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Installer::events_table(), (int) $id ) );
	}

	/**
	 * How many changes wait to be sent.
	 *
	 * @param bool|null $imported Only past orders (true), only live changes (false), or all (null).
	 * @return int
	 */
	public static function waiting( $imported = null ) {
		global $wpdb;
		if ( null === $imported ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status IN ('queued', 'sending')", Installer::events_table() ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status IN ('queued', 'sending') AND imported = %d", Installer::events_table(), $imported ? 1 : 0 ) );
	}

	/**
	 * The newest row of a type that reached the CRM.
	 *
	 * @param string $type The type (order …).
	 * @return object|null
	 */
	public static function last_sent( $type ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE type = %s AND status IN ('done', 'skipped') ORDER BY sent_at DESC LIMIT 1", Installer::events_table(), $type ) );
	}

	/**
	 * Entries sent this week per form ("cf7:12" => 3).
	 *
	 * @return array<string,int>
	 */
	public static function form_counts() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT object_key, COUNT(*) AS n FROM %i WHERE type = 'form_entry' AND created_at >= %s AND status IN ('queued', 'sending', 'done', 'skipped') GROUP BY object_key", Installer::events_table(), self::now( -7 * DAY_IN_SECONDS ) ) );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ preg_replace( '/^form_entry:/', '', $row->object_key ) ] = (int) $row->n;
		}
		return $out;
	}

	/**
	 * The time in the database's form, in UTC, $offset seconds from now.
	 *
	 * @param int $offset Seconds.
	 * @return string
	 */
	public static function now( $offset = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + (int) $offset );
	}

	/**
	 * Of two labels of the same order, the one that says more.
	 *
	 * @param string $waiting The waiting change's label.
	 * @param string $newer   The newer change's label.
	 * @return string
	 */
	private static function stronger_label( $waiting, $newer ) {
		$w_waiting = isset( self::LABEL_WEIGHT[ $waiting ] ) ? self::LABEL_WEIGHT[ $waiting ] : 0;
		$w_newer   = isset( self::LABEL_WEIGHT[ $newer ] ) ? self::LABEL_WEIGHT[ $newer ] : 0;
		return $w_waiting > $w_newer ? $waiting : $newer;
	}
}
