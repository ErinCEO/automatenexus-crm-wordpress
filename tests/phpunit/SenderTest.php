<?php
/**
 * The queue and the sender: batches of up to 50, what each answer of the CRM
 * does (done, skipped, refused, 400, 401, 402, 429, 5xx, no answer), the
 * backoff (1 min, 5 min, 30 min, 2 h, 12 h, for a day), "Retry now", the log's
 * 30 days.
 *
 * @package AutomateNexus\CRM\Tests
 */

namespace AutomateNexus\CRM\Tests;

use AutomateNexus\CRM\Activity;
use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Installer;
use AutomateNexus\CRM\Queue;
use AutomateNexus\CRM\Sender;

/**
 * Sender.
 */
final class SenderTest extends Test_Case {

	public function set_up() {
		parent::set_up();
		$this->connect();
	}

	/**
	 * Queues a form entry change.
	 *
	 * @param int $n Its number.
	 * @return int The row.
	 */
	private function add( $n ) {
		return Queue::add(
			array(
				'id'          => 'form_entry:cf7:1:entry-' . $n,
				'type'        => 'form_entry',
				'occurred_at' => '2026-10-25T10:00:00Z',
				'data'        => array( 'n' => $n ),
			),
			array(
				'object_key' => 'form_entry:cf7:1',
				'label'      => 'form_entry',
				'summary'    => array( 'form' => 'Contact us' ),
			)
		);
	}

	/**
	 * A row by id.
	 *
	 * @param int $id The row.
	 * @return object
	 */
	private function row( $id ) {
		return Queue::find( $id );
	}

	public function test_sends_in_batches_of_at_most_fifty_and_marks_each_done() {
		for ( $i = 1; $i <= 120; $i++ ) {
			$this->add( $i );
		}
		Sender::run();
		$calls = Stub_CRM::calls( 'events' );
		$this->assertSame( array( 50, 50, 20 ), array_map( 'count', array_column( array_column( $calls, 'body' ), 'events' ) ) );
		$this->assertSame( 'Bearer ' . Stub_CRM::KEY, $calls[0]['headers']['Authorization'] );
		$event = $calls[0]['body']['events'][0];
		$this->assertSame( array( 'id', 'type', 'occurred_at', 'data' ), array_keys( $event ) );
		$this->assertSame( 'form_entry:cf7:1:entry-1', $event['id'] );
		foreach ( $this->queue_rows() as $row ) {
			$this->assertSame( 'done', $row->status );
			$this->assertNull( $row->payload, 'What went is not kept in full.' );
			$this->assertNotEmpty( $row->record_id );
		}
	}

	public function test_skipped_and_refused_are_kept_as_the_crm_said() {
		$a = $this->add( 1 );
		$b = $this->add( 2 );
		$c = $this->add( 3 );
		Stub_CRM::respond(
			'events',
			200,
			array(
				'ok'      => true,
				'results' => array(
					array(
						'id'     => 'form_entry:cf7:1:entry-1',
						'status' => 'skipped',
						'message' => 'Already received.',
					),
					array(
						'id'      => 'form_entry:cf7:1:entry-2',
						'status'  => 'refused',
						'message' => 'The entry has no email address or phone number.',
					),
				),
			)
		);
		Sender::send_batch();
		$this->assertSame( 'skipped', $this->row( $a )->status );
		$this->assertSame( 'refused', $this->row( $b )->status );
		$this->assertSame( 'The entry has no email address or phone number.', $this->row( $b )->message );
		$this->assertSame( 'queued', $this->row( $c )->status, 'A change the CRM said nothing about is tried again.' );
		$this->assertSame( '1', $this->row( $c )->attempts );

		$this->assertSame( 'Not sent', Activity::result( $this->row( $b ) )['pill'] );
		$this->assertSame( 'In the CRM', Activity::result( $this->row( $a ) )['pill'] );
	}

	public function test_failures_back_off_one_five_thirty_minutes_two_and_twelve_hours_for_a_day() {
		$id = $this->add( 1 );
		$waits = array();
		for ( $try = 1; $try <= 5; $try++ ) {
			Stub_CRM::respond( 'events', 503, array( 'ok' => false ) );
			$this->make_due();
			$before = time();
			Sender::send_batch();
			$row     = $this->row( $id );
			$waits[] = (int) strtotime( $row->next_attempt_at . ' UTC' ) - $before;
			$this->assertSame( 'queued', $row->status );
			$this->assertSame( (string) $try, $row->attempts );
		}
		foreach ( array( 60, 300, 1800, 7200, 43200 ) as $i => $wait ) {
			$this->assertEqualsWithDelta( $wait, $waits[ $i ], 2 );
		}
		$this->assertStringContainsString( 'Trying again in', Activity::result( $this->row( $id ) )['pill'] );

		// A day after it was first queued, it is given up.
		global $wpdb;
		$wpdb->update( Installer::events_table(), array( 'deadline_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'id' => $id ) );
		Stub_CRM::respond( 'events', 500, array( 'ok' => false ) );
		$this->make_due();
		Sender::send_batch();
		$this->assertSame( 'failed', $this->row( $id )->status );
		$this->assertTrue( Activity::result( $this->row( $id ) )['retry'] );

		// "Retry now" gives it another day.
		$this->assertTrue( Queue::retry_now( $id ) );
		$this->assertSame( 'queued', $this->row( $id )->status );
		Sender::send_batch();
		$this->assertSame( 'done', $this->row( $id )->status );
	}

	public function test_no_answer_is_tried_again() {
		$id               = $this->add( 1 );
		Stub_CRM::$down = true;
		Sender::send_batch();
		$row = $this->row( $id );
		$this->assertSame( 'queued', $row->status );
		$this->assertSame( '1', $row->attempts );
		$this->assertStringContainsString( 'The CRM could not be reached', $row->message );
	}

	public function test_401_stops_everything_and_keeps_the_queue() {
		$id = $this->add( 1 );
		Stub_CRM::respond(
			'events',
			401,
			array(
				'ok'    => false,
				'error' => array(
					'code'    => 'key_invalid',
					'message' => 'This site was disconnected in the CRM. Connect again.',
				),
			)
		);
		Sender::run();
		$this->assertSame( 'disconnected', Connection::state() );
		$this->assertFalse( Connection::is_connected() );
		$this->assertSame( 'queued', $this->row( $id )->status );
		$this->assertSame( '0', $this->row( $id )->attempts );
		$this->assertCount( 1, Stub_CRM::calls( 'events' ) );

		// Nothing more is sent.
		$this->add( 2 );
		Sender::run();
		$this->assertCount( 1, Stub_CRM::calls( 'events' ) );
		$this->assertSame( 'This site was disconnected in the CRM. Connect again.', Connection::status()['message'] );
	}

	public function test_402_pauses_the_sync_hourly_without_losing_anything() {
		$id = $this->add( 1 );
		Stub_CRM::respond(
			'events',
			402,
			array(
				'ok'    => false,
				'error' => array(
					'code'    => 'plan_inactive',
					'message' => 'The CRM account this site is connected to has no active plan, so nothing is sent until it does.',
				),
			)
		);
		Sender::run();
		$status = Connection::status();
		$this->assertSame( 'paused', $status['state'] );
		$this->assertSame( 'The CRM account this site is connected to has no active plan, so nothing is sent until it does.', $status['message'] );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $status['retry_at'], 2 );
		$row = $this->row( $id );
		$this->assertSame( 'queued', $row->status );
		$this->assertSame( '0', $row->attempts );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, strtotime( $row->next_attempt_at . ' UTC' ), 2 );
		$this->assertSame( 'Paused', Activity::result( $row )['pill'] );

		// While paused, the sender waits for the hour.
		Sender::run();
		$this->assertCount( 1, Stub_CRM::calls( 'events' ) );

		// An hour later the plan is back: it goes, and the pause ends.
		update_option( Connection::STATUS_OPTION, array_merge( Connection::status(), array( 'retry_at' => time() - 1 ) ) );
		$this->make_due();
		Sender::run();
		$this->assertSame( 'done', $this->row( $id )->status );
		$this->assertSame( 'ok', Connection::state() );
	}

	public function test_429_waits_as_long_as_the_crm_asks() {
		$id = $this->add( 1 );
		Stub_CRM::respond(
			'events',
			429,
			array(
				'ok'    => false,
				'error' => array(
					'code'    => 'rate_limited',
					'message' => 'Too many calls from this site. It will try again shortly.',
				),
			),
			array( 'Retry-After' => '37' )
		);
		Sender::run();
		$row = $this->row( $id );
		$this->assertSame( 'queued', $row->status );
		$this->assertSame( '0', $row->attempts );
		$this->assertEqualsWithDelta( time() + 37, strtotime( $row->next_attempt_at . ' UTC' ), 2 );
	}

	public function test_a_batch_refused_as_a_whole_is_sent_one_at_a_time_and_only_the_bad_one_is_refused() {
		$a = $this->add( 1 );
		$b = $this->add( 2 );
		$bad = array(
			'ok'    => false,
			'error' => array(
				'code'    => 'bad_request',
				'message' => 'Send between 1 and 50 changes at a time.',
			),
		);
		Stub_CRM::respond( 'events', 400, $bad );
		Sender::send_batch();
		$this->assertSame( '1', $this->row( $a )->solo );
		$this->assertSame( 'queued', $this->row( $a )->status );

		Stub_CRM::respond( 'events', 400, $bad );
		Sender::send_batch();
		Sender::send_batch();
		$this->assertSame( 'refused', $this->row( $a )->status );
		$this->assertSame( 'Send between 1 and 50 changes at a time.', $this->row( $a )->message );
		$this->assertSame( 'done', $this->row( $b )->status );
		$this->assertSame( array( 2, 1, 1 ), array_map( 'count', array_column( array_column( Stub_CRM::calls( 'events' ), 'body' ), 'events' ) ) );
	}

	public function test_the_same_change_is_queued_once() {
		$first  = $this->add( 1 );
		$second = $this->add( 1 );
		$this->assertSame( $first, $second );
		$this->assertCount( 1, $this->queue_rows() );
	}

	public function test_a_newer_state_of_a_waiting_order_replaces_it_and_keeps_the_stronger_label() {
		$first  = Queue::add(
			array(
				'id'   => 'order:7:t1:aaaa',
				'type' => 'order',
				'data' => array( 'status' => 'pending' ),
			),
			array(
				'object_key' => 'order:7',
				'label'      => 'order_paid',
				'coalesce'   => true,
			)
		);
		$second = Queue::add(
			array(
				'id'   => 'order:7:t2:bbbb',
				'type' => 'order',
				'data' => array( 'status' => 'processing' ),
			),
			array(
				'object_key' => 'order:7',
				'label'      => 'order_update',
				'coalesce'   => true,
			)
		);
		$this->assertSame( $first, $second );
		$row = $this->row( $first );
		$this->assertSame( 'order:7:t2:bbbb', $row->event_id );
		$this->assertSame( 'order_paid', $row->label );
		$this->assertStringContainsString( 'processing', $row->payload );
	}

	public function test_the_log_keeps_thirty_days() {
		global $wpdb;
		$old = $this->add( 1 );
		$new = $this->add( 2 );
		Sender::run();
		$wpdb->update( Installer::events_table(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ) ), array( 'id' => $old ) );
		Queue::tidy();
		$this->assertNull( $this->row( $old ) );
		$this->assertNotNull( $this->row( $new ) );
	}

	public function test_nothing_is_sent_when_not_connected() {
		Connection::forget();
		$this->add( 1 );
		Sender::run();
		$this->assertSame( array(), Stub_CRM::calls( 'events' ) );
	}

	public function test_a_run_schedules_the_next_one_for_what_is_still_waiting() {
		$id = $this->add( 1 );
		Stub_CRM::respond( 'events', 502, array( 'ok' => false ) );
		Sender::run();
		$next = as_next_scheduled_action( 'ancrm_send', array(), 'automatenexus-crm' );
		$this->assertIsInt( $next );
		$this->assertEqualsWithDelta( strtotime( $this->row( $id )->next_attempt_at . ' UTC' ), $next, 2 );
	}

	public function test_retry_is_sent_again_with_the_crms_message_and_a_batch_out_of_time_goes_next_without_a_try() {
		$a = $this->add( 1 );
		$b = $this->add( 2 );
		$c = $this->add( 3 );
		Stub_CRM::respond(
			'events',
			200,
			array(
				'ok'      => true,
				'results' => array(
					array(
						'id'      => 'form_entry:cf7:1:entry-1',
						'status'  => 'retry',
						'message' => 'The CRM could not save this change just now. The site sends it again shortly.',
					),
					array(
						'id'      => 'form_entry:cf7:1:entry-2',
						'status'  => 'retry',
						'code'    => 'time_limit',
						'message' => 'The CRM ran out of time for this batch. The site sends this change again shortly.',
					),
					array(
						'id'     => 'form_entry:cf7:1:entry-3',
						'status' => 'done',
					),
				),
			)
		);
		Sender::send_batch();
		$row = $this->row( $a );
		$this->assertSame( 'queued', $row->status );
		$this->assertSame( '1', $row->attempts );
		$this->assertSame( 'The CRM could not save this change just now. The site sends it again shortly.', $row->message, 'The CRM\'s words, not "did not say".' );
		$this->assertEqualsWithDelta( time() + MINUTE_IN_SECONDS, strtotime( $row->next_attempt_at . ' UTC' ), 5 );
		$row = $this->row( $b );
		$this->assertSame( 'queued', $row->status );
		$this->assertSame( '0', $row->attempts, 'Never started: not a try.' );
		$this->assertLessThanOrEqual( time(), strtotime( $row->next_attempt_at . ' UTC' ) );
		$this->assertSame( 'done', $this->row( $c )->status );

		Sender::send_batch();
		$this->assertSame( array( 'form_entry:cf7:1:entry-2' ), array_column( Stub_CRM::calls( 'events' )[1]['body']['events'], 'id' ), 'In the very next batch.' );
		$this->assertSame( 'done', $this->row( $b )->status );
		$this->assertSame( 'queued', $this->row( $a )->status, 'Still waiting its minute.' );
	}

	public function test_a_batch_carries_at_most_ten_orders() {
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->add( $i );
		}
		for ( $i = 1; $i <= 23; $i++ ) {
			Queue::add(
				array(
					'id'          => 'order:' . $i . ':1761386400:abcdef12',
					'type'        => 'order',
					'occurred_at' => '2026-10-25T10:00:00Z',
					'data'        => array( 'id' => $i ),
				),
				array(
					'object_key' => 'order:' . $i,
					'label'      => 'order_import',
					'summary'    => array( 'number' => (string) $i ),
					'imported'   => true,
				)
			);
		}
		Sender::run();
		$batches = array_column( array_column( Stub_CRM::calls( 'events' ), 'body' ), 'events' );
		$this->assertSame( array( 13, 10, 3 ), array_map( 'count', $batches ), 'The 3 form entries and 10 orders, then 10 orders, then 3.' );
		$this->assertSame( array( 'form_entry', 'form_entry', 'form_entry' ), array_slice( array_column( $batches[0], 'type' ), 0, 3 ) );
		foreach ( $this->queue_rows() as $row ) {
			$this->assertSame( 'done', $row->status );
		}
	}

	public function test_a_401_that_is_not_key_invalid_is_tried_again_without_disconnecting() {
		$id = $this->add( 1 );
		Stub_CRM::respond( 'events', 401, array( 'message' => 'Invalid JWT' ) );
		Sender::run();
		$this->assertSame( 'ok', Connection::state() );
		$this->assertTrue( Connection::is_connected() );
		$row = $this->row( $id );
		$this->assertSame( 'queued', $row->status );
		$this->assertSame( '1', $row->attempts, 'Counted as a try, like a 5xx.' );
	}

	public function test_what_waited_through_a_pause_gets_its_day_again() {
		$id = $this->add( 1 );
		Connection::set_state( 'paused', 'No plan', time() - 1 );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \AutomateNexus\CRM\Installer::events_table() . ' SET deadline_at = %s', gmdate( 'Y-m-d H:i:s', time() + MINUTE_IN_SECONDS ) ) );
		Connection::note_answer( new \AutomateNexus\CRM\Api_Response( 200, array( 'ok' => true ) ) );
		$this->assertSame( 'ok', Connection::state() );
		$this->assertGreaterThan( time() + 23 * HOUR_IN_SECONDS, strtotime( $this->row( $id )->deadline_at . ' UTC' ) );
	}
}
