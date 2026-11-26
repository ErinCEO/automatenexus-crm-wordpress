<?php
/**
 * Past orders: the last 90 days on connect (or 12 months, everything, none),
 * sent with `imported: true`, never twice.
 *
 * @package AutomateNexus\CRM\Tests
 */

namespace AutomateNexus\CRM\Tests;

use AutomateNexus\CRM\Connect;
use AutomateNexus\CRM\Sender;
use AutomateNexus\CRM\Woo\History;
use AutomateNexus\CRM\Woo\Orders;

/**
 * History.
 */
final class HistoryTest extends Test_Case {

	/**
	 * A paid order made $days ago.
	 *
	 * @param int    $days  How long ago.
	 * @param string $email The buyer.
	 * @return \WC_Order
	 */
	private function past_order( $days, $email ) {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Rose stem' );
		$product->set_regular_price( '5.00' );
		$product->save();
		$order = wc_create_order();
		$order->add_product( $product, 3 );
		$order->set_billing_email( $email );
		$order->set_currency( 'USD' );
		$order->set_date_created( time() - $days * DAY_IN_SECONDS );
		$order->calculate_totals();
		$order->set_status( 'completed' );
		$order->save();
		return $order;
	}

	public function set_up() {
		parent::set_up();
		$this->connect();
	}

	public function test_connecting_a_store_brings_in_the_last_ninety_days_quietly() {
		$recent  = $this->past_order( 10, 'a@example.com' );
		$another = $this->past_order( 40, 'a@example.com' );
		$third   = $this->past_order( 80, 'b@example.com' );
		$old     = $this->past_order( 200, 'c@example.com' );
		Orders::flush();
		$this->clear_queue();

		Connect::connected( \AutomateNexus\CRM\Tests\Stub_CRM::KEY, Stub_CRM::connection(), null );
		$this->assertSame( 'running', History::status()['state'] );
		History::batch();
		Sender::run();

		$status = History::status();
		$this->assertSame( 'done', $status['state'] );
		$this->assertSame( 3, $status['orders'] );
		$this->assertSame( 2, $status['customers'] );
		$sent = wp_list_pluck( wp_list_pluck( $this->sent_events( 'order' ), 'data' ), 'id' );
		sort( $sent );
		$this->assertSame( array( $recent->get_id(), $another->get_id(), $third->get_id() ), $sent );
		foreach ( $this->sent_events( 'order' ) as $event ) {
			$this->assertTrue( $event['data']['imported'] );
		}
		$this->assertNotContains( $old->get_id(), $sent );
		$this->assertStringStartsWith( 'Done ', History::status_sentence( $status ) );
	}

	public function test_a_second_connection_to_the_same_account_does_not_bring_them_in_again() {
		$this->past_order( 5, 'a@example.com' );
		Orders::flush();
		$this->clear_queue();
		Connect::connected( Stub_CRM::KEY, Stub_CRM::connection(), null );
		History::batch();
		Connect::connected( Stub_CRM::KEY, Stub_CRM::connection(), null );
		$this->assertSame( 'done', History::status()['state'] );
	}

	public function test_a_connection_to_another_workspace_of_the_account_brings_them_in_there() {
		$this->past_order( 5, 'a@example.com' );
		Orders::flush();
		$this->clear_queue();
		Connect::connected( Stub_CRM::KEY, Stub_CRM::connection(), null );
		History::batch();
		$this->assertSame( 'done', History::status()['state'] );

		$other                 = Stub_CRM::connection();
		$other['workspace_id'] = '88888888-8888-4888-8888-888888888888';
		Connect::connected( Stub_CRM::KEY, $other, array( 'connection' => $other ) );
		$this->assertSame( 'running', History::status()['state'] );
	}

	public function test_none_brings_nothing_in_and_twelve_months_goes_further_back() {
		$this->past_order( 200, 'c@example.com' );
		Orders::flush();
		$this->clear_queue();
		History::set_range( 'none' );
		Connect::connected( Stub_CRM::KEY, Stub_CRM::connection(), null );
		$this->assertNotSame( 'running', History::status()['state'] );

		History::start( '12m' );
		History::batch();
		$this->assertSame( 1, History::status()['orders'] );
	}

	public function test_orders_the_crm_already_has_are_not_sent_again() {
		$order = $this->past_order( 3, 'a@example.com' );
		Orders::flush();
		Sender::run();
		$this->clear_queue();
		Stub_CRM::reset();
		History::start( '90d' );
		History::batch();
		$this->assertSame( 0, History::status()['orders'] );
		unset( $order );
	}

	public function test_stop_ends_the_import() {
		History::start( 'all' );
		History::stop();
		History::batch();
		$this->assertSame( 'stopped', History::status()['state'] );
		$this->assertSame( 0, History::status()['orders'] );
	}

	/**
	 * Empties the queue.
	 *
	 * @return void
	 */
	private function clear_queue() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'DELETE FROM ' . \AutomateNexus\CRM\Installer::events_table() );
	}
}
