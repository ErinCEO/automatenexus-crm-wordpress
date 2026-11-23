<?php
/**
 * Orders and refunds to the CRM, shaped exactly as the contract says, in both
 * of WooCommerce's order storages (this file runs once with each).
 *
 * @package AutomateNexus\CRM\Tests
 */

namespace AutomateNexus\CRM\Tests;

use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Installer;
use AutomateNexus\CRM\Sender;
use AutomateNexus\CRM\Settings;
use AutomateNexus\CRM\Woo\Counts;
use AutomateNexus\CRM\Woo\Order_Payload;
use AutomateNexus\CRM\Woo\Orders;
use AutomateNexus\CRM\Woo\Product_Box;
use AutomateNexus\CRM\Woo\Store;

/**
 * Orders.
 */
final class OrdersTest extends Test_Case {

	/**
	 * A product.
	 *
	 * @var \WC_Product_Simple
	 */
	private $product;

	public function set_up() {
		parent::set_up();
		$this->connect();
		update_option( 'woocommerce_currency', 'USD' );
		$this->product = new \WC_Product_Simple();
		$this->product->set_name( 'Peony box' );
		$this->product->set_sku( 'PB-1' );
		$this->product->set_regular_price( '64.00' );
		$this->product->update_meta_data( Product_Box::META, array( Stub_CRM::TAG_ID ) );
		$this->product->save();
	}

	/**
	 * An order of one Peony box and a card, with delivery.
	 *
	 * @param string $status Its status.
	 * @return \WC_Order
	 */
	private function order( $status = 'pending' ) {
		$card = new \WC_Product_Simple();
		$card->set_name( 'Card: "Happy birthday"' );
		$card->set_regular_price( '4.00' );
		$card->save();

		$order = wc_create_order();
		$order->add_product( $this->product, 1 );
		$order->add_product( $card, 1 );
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Delivery' );
		$shipping->set_total( '18.00' );
		$order->add_item( $shipping );
		$order->set_address(
			array(
				'first_name' => 'Maya',
				'last_name'  => 'Chen',
				'email'      => 'maya@example.com',
				'phone'      => '+1 555 0100',
				'company'    => 'Chen & Co',
				'address_1'  => '1 Rose Lane',
				'city'       => 'Portland',
				'state'      => 'OR',
				'postcode'   => '97201',
				'country'    => 'US',
			),
			'billing'
		);
		$order->set_payment_method_title( 'Credit card' );
		$order->set_currency( 'USD' );
		$order->calculate_totals();
		$order->set_status( $status );
		$order->save();
		return $order;
	}

	public function test_a_paid_order_goes_once_with_the_contracts_shape() {
		$order = $this->order();
		$order->payment_complete( 'ch_123' );
		Orders::flush();

		$rows = $this->queue_rows();
		$this->assertCount( 1, $rows, 'Placed and paid in one request: sent once.' );
		$this->assertSame( 'order_paid', $rows[0]->label );

		Sender::run();
		$events = $this->sent_events( 'order' );
		$this->assertCount( 1, $events );
		$event = $events[0];
		$data  = $event['data'];

		$this->assertMatchesRegularExpression( '/^order:' . $order->get_id() . ':\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ:[0-9a-f]{8}$/', $event['id'] );
		$this->assertSame( $data['modified_at'], $event['occurred_at'] );
		$this->assertSame(
			self::keys( array_flip( array( 'id', 'number', 'status', 'currency', 'created_at', 'modified_at', 'paid_at', 'total', 'subtotal', 'tax_total', 'shipping_total', 'discount_total', 'payment_method_title', 'coupons', 'created_via', 'edit_url', 'customer', 'shipping', 'items', 'refunds', 'visit', 'meta', 'imported' ) ) ),
			self::keys( $data )
		);
		$this->assertSame( $order->get_id(), $data['id'] );
		$this->assertSame( (string) $order->get_id(), $data['number'] );
		$this->assertSame( 'processing', $data['status'] );
		$this->assertSame( 'USD', $data['currency'] );
		$this->assertSame( '86.00', $data['total'] );
		$this->assertSame( '68.00', $data['subtotal'] );
		$this->assertSame( '0.00', $data['tax_total'] );
		$this->assertSame( '18.00', $data['shipping_total'] );
		$this->assertSame( '0.00', $data['discount_total'] );
		$this->assertSame( 'Credit card', $data['payment_method_title'] );
		$this->assertSame( array(), $data['coupons'] );
		$this->assertIsString( $data['created_via'] );
		$this->assertMatchesRegularExpression( '/\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ/', $data['paid_at'] );
		$this->assertStringContainsString( (string) $order->get_id(), $data['edit_url'] );
		$this->assertFalse( $data['imported'] );
		$this->assertNull( $data['shipping'] );

		$this->assertSame(
			array(
				'id'         => 0,
				'email'      => 'maya@example.com',
				'first_name' => 'Maya',
				'last_name'  => 'Chen',
				'phone'      => '+1 555 0100',
				'company'    => 'Chen & Co',
				'billing'    => array(
					'address_1' => '1 Rose Lane',
					'address_2' => '',
					'city'      => 'Portland',
					'state'     => 'OR',
					'postcode'  => '97201',
					'country'   => 'US',
				),
			),
			$data['customer']
		);

		$this->assertCount( 2, $data['items'] );
		$line = $data['items'][0];
		$this->assertSame( array( 'id', 'product_id', 'variation_id', 'name', 'sku', 'quantity', 'subtotal', 'total', 'tax', 'tag_ids' ), array_keys( $line ) );
		$this->assertSame( $this->product->get_id(), $line['product_id'] );
		$this->assertSame( 0, $line['variation_id'] );
		$this->assertSame( 'Peony box', $line['name'] );
		$this->assertSame( 'PB-1', $line['sku'] );
		$this->assertSame( 1, $line['quantity'] );
		$this->assertSame( '64.00', $line['subtotal'] );
		$this->assertSame( '64.00', $line['total'] );
		$this->assertSame( '0.00', $line['tax'] );
		$this->assertSame( array( Stub_CRM::TAG_ID ), $line['tag_ids'] );
		$this->assertSame( array(), $data['items'][1]['tag_ids'] );
		$this->assertSame( array(), $data['refunds'] );

		$this->assertSame( array( 'landing_page', 'referrer', 'first_seen_at', 'utm', 'click_ids' ), array_keys( $data['visit'] ) );
		$this->assertSame( array( 'event_id', 'fbp', 'fbc', 'consent', 'ip', 'user_agent', 'page_url' ), array_keys( $data['meta'] ) );
		$this->assertMatchesRegularExpression( '/^ancrm_[0-9a-f]{32}$/', $data['meta']['event_id'] );
		$this->assertSame( $data['meta']['event_id'], wc_get_order( $order->get_id() )->get_meta( Order_Payload::META_EVENT_ID ), 'The event ID is kept on the order.' );
		$this->assertSame( 'unknown', $data['meta']['consent'] );
		$this->assertStringContainsString( 'order-received', $data['meta']['page_url'] );

		// The JSON the CRM reads: empty visit tags are objects, not lists.
		$raw = Stub_CRM::last( 'events' )['raw'];
		$this->assertStringContainsString( '"utm":{}', $raw );
		$this->assertStringContainsString( '"click_ids":{}', $raw );
	}

	public function test_the_crm_having_an_order_counts_it_and_its_buyer() {
		$order = $this->order();
		$order->payment_complete();
		Orders::flush();
		Sender::run();
		$second = $this->order();
		$second->payment_complete();
		Orders::flush();
		Sender::run();
		$this->assertSame(
			array(
				'orders'    => 2,
				'customers' => 1,
			),
			Counts::get()
		);
		$this->assertNotEmpty( wc_get_order( $order->get_id() )->get_meta( Orders::META_SYNCED ) );
	}

	public function test_a_partial_refund_goes_with_its_lines_and_an_amount_only_refund_with_none() {
		$order = $this->order( 'processing' );
		Orders::flush();
		Sender::run();
		Stub_CRM::reset();

		$items = $order->get_items( 'line_item' );
		$first = array_key_first( $items );
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '24.00',
				'reason'     => 'Bruised petals',
				'line_items' => array(
					$first => array(
						'qty'          => 0,
						'refund_total' => '24.00',
					),
				),
			)
		);
		Orders::flush();
		Sender::run();
		$rows = $this->queue_rows();
		$this->assertSame( 'order_refund', end( $rows )->label );
		$data = $this->sent_events( 'order' )[0]['data'];
		$this->assertCount( 1, $data['refunds'] );
		$refund = $data['refunds'][0];
		$this->assertSame( array( 'id', 'amount', 'reason', 'created_at', 'items' ), array_keys( $refund ) );
		$this->assertSame( '24.00', $refund['amount'] );
		$this->assertSame( 'Bruised petals', $refund['reason'] );
		$this->assertSame(
			array(
				array(
					'item_id' => $first,
					'amount'  => '24.00',
				),
			),
			$refund['items']
		);

		Stub_CRM::reset();
		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '10.00',
				'reason'   => 'Late delivery',
			)
		);
		Orders::flush();
		Sender::run();
		$data = $this->sent_events( 'order' )[0]['data'];
		$this->assertCount( 2, $data['refunds'] );
		$this->assertSame( '10.00', $data['refunds'][1]['amount'] );
		$this->assertSame( array(), $data['refunds'][1]['items'] );
	}

	public function test_a_full_refund_reads_refunded() {
		$order = $this->order( 'processing' );
		Orders::flush();
		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '86.00',
			)
		);
		Orders::flush();
		Sender::run();
		$events = $this->sent_events( 'order' );
		$this->assertSame( 'refunded', end( $events )['data']['status'] );
	}

	public function test_a_checkout_draft_is_never_sent() {
		$this->order( 'checkout-draft' );
		Orders::flush();
		$this->assertSame( array(), $this->queue_rows() );
	}

	public function test_orders_are_not_sent_when_that_is_off() {
		$store                    = Settings::store();
		$store['sync']['orders'] = false;
		Settings::save_store( $store );
		$this->order( 'processing' );
		Orders::flush();
		$this->assertSame( array(), $this->queue_rows() );
	}

	public function test_a_status_change_is_a_new_change() {
		$order = $this->order( 'processing' );
		Orders::flush();
		Sender::run();
		$order->update_status( 'completed' );
		Orders::flush();
		Sender::run();
		$events = $this->sent_events( 'order' );
		$this->assertCount( 2, $events );
		$this->assertSame( 'completed', $events[1]['data']['status'] );
		$this->assertNotSame( $events[0]['id'], $events[1]['id'] );
	}

	public function test_the_checkout_stamp_keeps_the_visit_and_metas_cookies() {
		Settings::save_tools( array_merge( Settings::tools(), array( 'capture' => true ) ) );
		$_COOKIE['ancrm_visit'] = wp_json_encode(
			array(
				'landing_page'  => 'https://shop.test/peonies/?utm_source=facebook&fbclid=IwAR123',
				'referrer'      => 'https://www.facebook.com/',
				'first_seen_at' => '2026-10-20T08:00:00.000Z',
				'utm'           => array(
					'source'   => 'facebook',
					'campaign' => 'spring',
					'evil'     => 'x',
				),
				'click_ids'     => array(
					'fbclid' => 'IwAR123',
					'nope'   => 'y',
				),
			)
		);
		$_COOKIE['_fbp']        = 'fb.1.1700000000000.1234567890';
		$order                  = $this->order();
		Orders::stamp( $order );
		$order->save();
		unset( $_COOKIE['ancrm_visit'], $_COOKIE['_fbp'] );
		$order->payment_complete();
		Orders::flush();
		Sender::run();

		$data = $this->sent_events( 'order' )[0]['data'];
		$this->assertSame(
			array(
				'landing_page'  => 'https://shop.test/peonies/?utm_source=facebook&fbclid=IwAR123',
				'referrer'      => 'https://www.facebook.com/',
				'first_seen_at' => '2026-10-20T08:00:00Z',
				'utm'           => array(
					'source'   => 'facebook',
					'campaign' => 'spring',
				),
				'click_ids'     => array( 'fbclid' => 'IwAR123' ),
			),
			$data['visit']
		);
		$this->assertSame( 'fb.1.1700000000000.1234567890', $data['meta']['fbp'] );
		$this->assertSame( 'fb.1.' . strtotime( '2026-10-20T08:00:00Z' ) * 1000 . '.IwAR123', $data['meta']['fbc'] );
	}

	public function test_registered_customers_go_as_people_and_staff_do_not() {
		$user = self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_email' => 'jo@example.com',
				'first_name' => 'Jo',
				'last_name'  => 'Rivera',
			)
		);
		$customer = new \WC_Customer( $user );
		$customer->set_billing_phone( '+1 555 0111' );
		$customer->set_billing_city( 'Austin' );
		$customer->save();
		\AutomateNexus\CRM\Woo\Customers::flush();

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		\AutomateNexus\CRM\Woo\Customers::touch( $editor );
		\AutomateNexus\CRM\Woo\Customers::flush();

		Sender::run();
		$events = $this->sent_events( 'customer' );
		$this->assertCount( 1, $events );
		$this->assertMatchesRegularExpression( '/^customer:' . $user . ':.+:[0-9a-f]{8}$/', $events[0]['id'] );
		$data = $events[0]['data'];
		$this->assertSame( array( 'id', 'email', 'first_name', 'last_name', 'phone', 'company', 'billing', 'created_at' ), array_keys( $data ) );
		$this->assertSame( $user, $data['id'] );
		$this->assertSame( 'jo@example.com', $data['email'] );
		$this->assertSame( 'Jo', $data['first_name'] );
		$this->assertSame( 'Rivera', $data['last_name'] );
		$this->assertSame( '+1 555 0111', $data['phone'] );
		$this->assertSame( 'Austin', $data['billing']['city'] );
	}

	public function test_customers_are_not_sent_when_that_is_off() {
		$store                       = Settings::store();
		$store['sync']['customers'] = false;
		Settings::save_store( $store );
		$user = self::factory()->user->create( array( 'role' => 'customer' ) );
		\AutomateNexus\CRM\Woo\Customers::touch( $user );
		\AutomateNexus\CRM\Woo\Customers::flush();
		$this->assertSame( array(), $this->queue_rows() );
	}

	public function tear_down() {
		$_COOKIE = array();
		parent::tear_down();
	}

	public function test_an_order_saved_again_with_nothing_changed_is_not_sent_again() {
		$order = $this->order( 'processing' );
		Orders::flush();
		Sender::run();
		$this->assertCount( 1, $this->sent_events( 'order' ) );
		Stub_CRM::reset();

		// Another plugin saving every order, or WooCommerce saving it after a note: only the modified time moves.
		$order = wc_get_order( $order->get_id() );
		$order->save();
		Orders::flush();
		Sender::run();
		$this->assertCount( 0, $this->sent_events( 'order' ), 'The CRM has it as it is.' );

		// A real change still goes.
		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'completed' );
		$order->save();
		Orders::flush();
		Sender::run();
		$this->assertCount( 1, $this->sent_events( 'order' ) );
		$this->assertSame( 'completed', $this->sent_events( 'order' )[0]['data']['status'] );
	}

	public function test_the_plugins_own_notes_on_an_order_are_not_a_change_of_it() {
		$order = $this->order( 'processing' );
		Orders::flush();
		Sender::run();
		Stub_CRM::reset();
		$before = count( $this->queue_rows() );

		// WooCommerce's order tables save the whole order after a note when the order last changed
		// in an earlier second: made to here, so that save happens on every storage that has it.
		add_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', '__return_true', 1000 );
		try {
			Orders::save_own_meta( wc_get_order( $order->get_id() ), array( Orders::META_SYNCED => time() ) );
		} finally {
			remove_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', '__return_true', 1000 );
		}
		Orders::flush();
		$this->assertCount( $before, $this->queue_rows(), 'Nothing queued for the plugin\'s own note.' );
		$this->assertFalse( Orders::no_full_save(), 'WooCommerce 8.8 and later are told not to save the whole order.' );
	}

	public function test_an_order_from_before_the_site_was_connected_is_kept_quietly() {
		$order = $this->order( 'processing' );
		$order->set_date_created( time() - DAY_IN_SECONDS );
		$order->set_date_paid( time() - DAY_IN_SECONDS );
		$order->save();
		Orders::flush();
		update_option( Connection::SINCE_OPTION, time() - HOUR_IN_SECONDS, false );
		Stub_CRM::reset();
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'DELETE FROM ' . Installer::events_table() );

		// A note added to it today, by someone or another plugin.
		$order = wc_get_order( $order->get_id() );
		$order->set_customer_note( 'Leave by the door' );
		$order->save();
		Orders::flush();
		Sender::run();
		$events = $this->sent_events( 'order' );
		$this->assertCount( 1, $events );
		$this->assertTrue( $events[0]['data']['imported'], 'Paid before the site was connected: no "Purchase paid" now.' );

		// An order placed before but paid after the connection is a sale of today.
		$later = $this->order( 'pending' );
		$later->set_date_created( time() - DAY_IN_SECONDS );
		$later->save();
		Orders::flush();
		Stub_CRM::reset();
		$later = wc_get_order( $later->get_id() );
		$later->payment_complete();
		Orders::flush();
		Sender::run();
		$events = $this->sent_events( 'order' );
		$this->assertFalse( end( $events )['data']['imported'] );
	}

	public function test_coupons_are_sent_and_an_erased_order_is_not() {
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'spring10' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();
		$order = $this->order( 'pending' );
		$order->apply_coupon( 'spring10' );
		$order->payment_complete();
		Orders::flush();
		Sender::run();
		$this->assertSame( array( 'spring10' ), $this->sent_events( 'order' )[0]['data']['coupons'] );
		Stub_CRM::reset();

		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( '_anonymized', 'yes' );
		$order->set_billing_email( 'deleted@site.invalid' );
		$order->save();
		Orders::flush();
		Sender::run();
		$this->assertCount( 0, $this->sent_events( 'order' ), 'Its personal data erased: nothing goes to the CRM.' );
	}

	public function test_money_keeps_the_decimals_of_the_orders_currency() {
		update_option( 'woocommerce_price_num_decimals', 0 );
		$this->assertSame( '12.99', Store::money( 12.99 ) );
		$this->assertSame( '1500.00', Store::money( '1500' ) );
		$this->assertSame( '1.25', Store::money( 1.250 ) );
		$this->assertSame( '1.255', Store::money( '1.255' ) );
		$this->assertSame( '0.00', Store::money( -0.0 ) );
		$this->assertSame( '-24.00', Store::money( -24 ) );
		$this->assertSame( '0.30', Store::money( 0.1 + 0.2 ) );
		update_option( 'woocommerce_price_num_decimals', 2 );
	}

	public function test_subscriptions_do_not_copy_the_plugins_notes_into_renewals() {
		$this->assertSame(
			array( '_billing_email' => 'maya@example.com' ),
			Orders::drop_own_meta(
				array(
					'_billing_email'    => 'maya@example.com',
					'_ancrm_event_id'   => 'ancrm_1',
					'_ancrm_visit'      => array( 'landing_page' => 'x' ),
					'_ancrm_synced_at'  => 1,
				)
			)
		);
		$this->assertSame(
			array( array( 'meta_key' => '_billing_email', 'meta_value' => 'maya@example.com' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			array_values(
				Orders::drop_own_meta(
					array(
						array( 'meta_key' => '_billing_email', 'meta_value' => 'maya@example.com' ), // phpcs:ignore WordPress.DB.SlowDBQuery
						array( 'meta_key' => '_ancrm_event_id', 'meta_value' => 'ancrm_1' ), // phpcs:ignore WordPress.DB.SlowDBQuery
					)
				)
			)
		);
		$this->assertNotFalse( has_filter( 'wc_subscriptions_renewal_order_data', array( Orders::class, 'drop_own_meta' ) ) );
	}

	public function test_a_note_on_an_order_changed_an_hour_ago_does_not_touch_or_resend_it() {
		$order = $this->order( 'processing' );
		Orders::flush();
		Sender::run();
		Stub_CRM::reset();

		$order = wc_get_order( $order->get_id() );
		$order->set_date_modified( time() - HOUR_IN_SECONDS );
		$order->save();
		Orders::flush();
		$order = wc_get_order( $order->get_id() );
		$then  = $order->get_date_modified()->getTimestamp();
		if ( $then > time() - MINUTE_IN_SECONDS ) {
			$this->markTestSkipped( 'This storage sets the modified time itself.' );
		}
		$rows = count( $this->queue_rows() );

		// What the CRM's "done" writes, a request later.
		Orders::save_own_meta( $order, array( Orders::META_SYNCED => time() ) );
		Orders::flush();
		Sender::run();
		$this->assertCount( $rows, $this->queue_rows(), 'Nothing queued.' );
		$this->assertCount( 0, $this->sent_events( 'order' ), 'Nothing sent again.' );
		if ( version_compare( WC_VERSION, '8.8', '>=' ) ) {
			$this->assertSame( $then, wc_get_order( $order->get_id() )->get_date_modified()->getTimestamp(), 'The order did not change.' );
		}
	}
}
