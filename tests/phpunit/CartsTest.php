<?php
/**
 * Abandoned carts: followed once an email is typed, left after the store's
 * minutes, recovered when that shopper pays, never sent while open, and offered
 * by their link: put back only by the shopper's own press of its button.
 *
 * @package AutomateNexus\CRM\Tests
 */

namespace AutomateNexus\CRM\Tests;

use AutomateNexus\CRM\Installer;
use AutomateNexus\CRM\Queue;
use AutomateNexus\CRM\Sender;
use AutomateNexus\CRM\Settings;
use AutomateNexus\CRM\Woo\Carts;
use AutomateNexus\CRM\Woo\Orders;

/**
 * Carts.
 */
final class CartsTest extends Test_Case {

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
		$this->product->set_name( 'Tulip bunch' );
		$this->product->set_regular_price( '25.00' );
		$this->product->save();
		wc_load_cart();
		WC()->session->set( Carts::SESSION_KEY, '' );
		WC()->session->set( Carts::SESSION_CONTACT, null );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $this->product->get_id(), 2 );
		WC()->cart->calculate_totals();
	}

	public function tear_down() {
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
		$_GET  = array();
		$_POST = array();
		remove_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		parent::tear_down();
	}

	/**
	 * This visitor's browser: its WooCommerce session, with its cookie.
	 *
	 * @param string $customer_id The session's customer ID.
	 * @return void
	 */
	private function as_browser( $customer_id ) {
		add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		$property = new \ReflectionProperty( WC()->session, '_customer_id' );
		$property->setAccessible( true );
		$property->setValue( WC()->session, $customer_id );
		WC()->session->set_customer_session_cookie( true );
	}

	/**
	 * A cart left and sent, and its link opened later in another browser, not signed in.
	 *
	 * @return array{0:int,1:string} The cart's row and key.
	 */
	private function left_and_opened_elsewhere() {
		$id  = Carts::capture( 'jo@example.com', 'Jo', 'Rivera', '' );
		$key = $this->cart( $id )->cart_key;
		$this->idle( $id, 61 );
		Carts::check( $id );
		wp_set_current_user( 0 );
		$this->as_browser( str_repeat( 'b', 32 ) );
		WC()->cart->empty_cart();
		WC()->session->set( Carts::SESSION_KEY, '' );
		// A browser of its own: none of the details an earlier test kept in the session.
		WC()->session->set( 'customer', null );
		WC()->customer = new \WC_Customer( 0, true );
		return array( $id, $key );
	}

	/**
	 * The cart's row.
	 *
	 * @param int $id The row.
	 * @return object
	 */
	private function cart( $id ) {
		return Carts::find( $id );
	}

	/**
	 * Moves a cart's last activity back.
	 *
	 * @param int $id      The row.
	 * @param int $minutes How long ago.
	 * @return void
	 */
	private function idle( $id, $minutes ) {
		global $wpdb;
		$wpdb->update( Installer::carts_table(), array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - $minutes * MINUTE_IN_SECONDS ) ), array( 'id' => $id ) );
	}

	public function test_a_cart_key_does_not_come_from_wordpress_salts() {
		$key  = Carts::session_cart_key();
		$salt = static function () {
			return 'a-new-salt';
		};
		add_filter( 'salt', $salt );
		$same = Carts::session_cart_key();
		remove_filter( 'salt', $salt );
		$this->assertMatchesRegularExpression( Carts::KEY_PATTERN, $key );
		$this->assertSame( $key, $same );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', get_option( Carts::SECRET_OPTION ) );
	}

	public function test_a_cart_is_followed_only_once_an_email_is_typed() {
		Carts::flush();
		$this->assertSame( array(), $this->carts_rows() );
		$id = Carts::capture( 'Jo.R@Example.com', 'Jo', 'Rivera', '+1 555 0111' );
		$this->assertGreaterThan( 0, $id );
		$row = $this->cart( $id );
		$this->assertSame( 'open', $row->status );
		$this->assertSame( 'jo.r@example.com', $row->email );
		$this->assertSame( '50.00', $row->total );
		$next = as_next_scheduled_action( 'ancrm_cart_check', array( $id ), 'automatenexus-crm' );
		$this->assertEqualsWithDelta( time() + 60 * MINUTE_IN_SECONDS, $next, 5 );
	}

	public function test_a_shopper_has_one_cart_and_a_later_update_without_their_name_keeps_it() {
		$first  = Carts::capture( 'jo@example.com', 'Jo', 'Rivera', '+1 555 0111' );
		$second = Carts::capture( 'jo@example.com', '', '', '' );
		$this->assertSame( $first, $second );
		$this->assertCount( 1, $this->carts_rows() );
		$row = $this->cart( $first );
		$this->assertSame( 'Jo', $row->first_name );
		$this->assertSame( 'Rivera', $row->last_name );
		$this->assertSame( '+1 555 0111', $row->phone );
	}

	public function test_a_checkout_update_after_the_order_is_not_a_new_cart() {
		$id    = Carts::capture( 'jo@example.com', 'Jo', '', '' );
		$order = $this->order_for( 'jo@example.com' );
		Carts::order_created( $order );
		$this->assertSame( 0, Carts::capture( 'jo@example.com', 'Jo', '', '' ) );
		$this->assertCount( 1, $this->carts_rows() );
		$this->assertSame( 'ordered', $this->cart( $id )->status );

		// Something else in the cart afterwards is a new cart.
		$other = new \WC_Product_Simple();
		$other->set_name( 'Vase' );
		$other->set_regular_price( '30.00' );
		$other->save();
		WC()->cart->add_to_cart( $other->get_id(), 1 );
		WC()->cart->calculate_totals();
		$next = Carts::capture( 'jo@example.com', 'Jo', '', '' );
		$this->assertGreaterThan( $id, $next );
		$this->assertNotSame( $this->cart( $id )->cart_key, $this->cart( $next )->cart_key );
	}

	public function test_an_open_cart_is_never_sent() {
		$id = Carts::capture( 'jo@example.com', 'Jo', '', '' );
		Carts::check( $id );
		$this->idle( $id, 59 );
		Carts::check( $id );
		$this->assertSame( 'open', $this->cart( $id )->status );
		$this->assertSame( array(), $this->queue_rows() );
		$next = as_next_scheduled_action( 'ancrm_cart_check', array( $id ), 'automatenexus-crm' );
		$this->assertEqualsWithDelta( time() + MINUTE_IN_SECONDS, $next, 5, 'Looked at again when it is due.' );
	}

	public function test_left_after_the_minutes_it_goes_as_abandoned_with_a_link_back() {
		$id = Carts::capture( 'jo@example.com', 'Jo', 'Rivera', '+1 555 0111' );
		$this->idle( $id, 61 );
		Carts::check( $id );
		$row = $this->cart( $id );
		$this->assertSame( 'abandoned', $row->status );
		Sender::run();

		$events = $this->sent_events( 'cart' );
		$this->assertCount( 1, $events );
		$this->assertSame( 'cart:' . $row->cart_key . ':abandoned:' . gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $row->abandoned_at . ' UTC' ) ), $events[0]['id'] );
		$data = $events[0]['data'];
		$this->assertSame( array( 'key', 'status', 'email', 'first_name', 'last_name', 'phone', 'currency', 'total', 'items', 'recovery_url', 'updated_at', 'order_id', 'visit' ), array_keys( $data ) );
		$this->assertSame( $row->cart_key, $data['key'] );
		$this->assertSame( 'abandoned', $data['status'] );
		$this->assertSame( 'jo@example.com', $data['email'] );
		$this->assertSame( 'Jo', $data['first_name'] );
		$this->assertSame( 'Rivera', $data['last_name'] );
		$this->assertSame( '+1 555 0111', $data['phone'] );
		$this->assertSame( 'USD', $data['currency'] );
		$this->assertSame( '50.00', $data['total'] );
		$this->assertSame(
			array(
				array(
					'product_id'   => $this->product->get_id(),
					'variation_id' => 0,
					'name'         => 'Tulip bunch',
					'quantity'     => 2,
					'total'        => '50.00',
				),
			),
			$data['items']
		);
		$this->assertSame( add_query_arg( 'ancrm_cart', $row->cart_key, wc_get_page_id( 'cart' ) > 0 ? wc_get_cart_url() : wc_get_checkout_url() ), $data['recovery_url'] );
		$this->assertNull( $data['order_id'] );
		$this->assertSame( array( 'landing_page', 'referrer', 'first_seen_at', 'utm', 'click_ids' ), array_keys( $data['visit'] ) );
		$this->assertSame( 'cart_left', $this->queue_rows()[0]->label );
	}

	public function test_a_cart_noticed_late_goes_as_left_when_it_was_left() {
		$id = Carts::capture( 'jo@example.com', 'Jo', '', '' );
		$this->idle( $id, 3 * 24 * 60 );
		$updated = strtotime( $this->cart( $id )->updated_at . ' UTC' );
		Carts::check( $id );
		$row = $this->cart( $id );
		$this->assertSame( 'abandoned', $row->status );
		$this->assertSame( $updated + 60 * MINUTE_IN_SECONDS, strtotime( $row->abandoned_at . ' UTC' ), 'Its last change and the store\'s minutes, not when the check ran.' );
		Sender::run();
		$events = $this->sent_events( 'cart' );
		$this->assertCount( 1, $events );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', $updated + 60 * MINUTE_IN_SECONDS ), $events[0]['occurred_at'], 'Three days ago: the CRM keeps it quietly, with no reminder.' );
	}

	public function test_the_stores_minutes_decide_when_a_cart_is_left() {
		$store                 = Settings::store();
		$store['cart_minutes'] = 15;
		Settings::save_store( $store );
		$id = Carts::capture( 'jo@example.com', 'Jo', '', '' );
		$this->idle( $id, 14 );
		Carts::check( $id );
		$this->assertSame( 'open', $this->cart( $id )->status );
		$this->idle( $id, 16 );
		Carts::check( $id );
		$this->assertSame( 'abandoned', $this->cart( $id )->status );
	}

	public function test_a_left_cart_paid_for_later_goes_as_recovered() {
		$id = Carts::capture( 'jo@example.com', 'Jo', 'Rivera', '' );
		$this->idle( $id, 90 );
		Carts::check( $id );
		Sender::run();
		Stub_CRM::reset();

		$order = $this->order_for( 'jo@example.com' );
		$order->payment_complete();
		Orders::flush();
		Sender::run();

		$row = $this->cart( $id );
		$this->assertSame( 'recovered', $row->status );
		$this->assertSame( (string) $order->get_id(), $row->order_id );
		$carts = $this->sent_events( 'cart' );
		$this->assertCount( 1, $carts );
		$this->assertSame( 'cart:' . $row->cart_key . ':recovered:' . $order->get_id(), $carts[0]['id'] );
		$this->assertSame( 'recovered', $carts[0]['data']['status'] );
		$this->assertSame( $order->get_id(), $carts[0]['data']['order_id'] );
		$this->assertCount( 1, $this->sent_events( 'order' ) );
	}

	public function test_saving_an_older_order_of_the_same_shopper_does_not_close_their_new_cart() {
		$older = $this->order_for( 'jo@example.com' );
		$older->set_date_created( time() - DAY_IN_SECONDS );
		$older->payment_complete();
		Orders::flush();

		$id = Carts::capture( 'jo@example.com', 'Jo', '', '' );
		$older->update_status( 'completed' );
		Orders::flush();
		$this->assertSame( 'open', $this->cart( $id )->status );

		$this->idle( $id, 61 );
		Carts::check( $id );
		$this->assertSame( 'abandoned', $this->cart( $id )->status );
	}

	public function test_a_cart_bought_before_it_was_left_is_never_sent() {
		$id    = Carts::capture( 'jo@example.com', 'Jo', '', '' );
		$order = $this->order_for( 'jo@example.com' );
		Carts::order_created( $order );
		$order->payment_complete();
		Orders::flush();
		$this->idle( $id, 120 );
		Carts::check( $id );
		$this->assertSame( 'bought', $this->cart( $id )->status );
		Sender::run();
		$this->assertSame( array(), $this->sent_events( 'cart' ) );
	}

	public function test_an_order_left_unpaid_counts_as_a_left_cart() {
		$id    = Carts::capture( 'jo@example.com', 'Jo', '', '' );
		$order = $this->order_for( 'jo@example.com' );
		Carts::order_created( $order );
		$this->assertSame( 'ordered', $this->cart( $id )->status );
		$this->idle( $id, 61 );
		Carts::check( $id );
		$row = $this->cart( $id );
		$this->assertSame( 'abandoned', $row->status );
		$this->assertSame( (string) $order->get_id(), $row->order_id );
	}

	public function test_an_order_on_hold_is_not_a_left_cart() {
		$id    = Carts::capture( 'jo@example.com', 'Jo', '', '' );
		$order = $this->order_for( 'jo@example.com' );
		Carts::order_created( $order );
		$order->update_status( 'on-hold' );
		Orders::flush();
		$this->idle( $id, 61 );
		Carts::check( $id );
		$this->assertSame( 'ordered', $this->cart( $id )->status );
		$this->assertSame( array(), $this->sent_events( 'cart' ) );
	}

	public function test_an_emptied_cart_is_no_longer_followed() {
		$id = Carts::capture( 'jo@example.com', 'Jo', '', '' );
		WC()->cart->empty_cart();
		$this->assertSame( 'empty', $this->cart( $id )->status );
		$this->idle( $id, 61 );
		Carts::check( $id );
		$this->assertSame( array(), $this->queue_rows() );
	}

	public function test_carts_are_not_followed_when_that_is_off() {
		$store                  = Settings::store();
		$store['sync']['carts'] = false;
		Settings::save_store( $store );
		$this->assertSame( 0, Carts::capture( 'jo@example.com', 'Jo', '', '' ) );
	}

	public function test_the_block_checkout_hands_the_email_over() {
		$customer = new \WC_Customer();
		$customer->set_billing_email( 'sam@example.com' );
		$customer->set_billing_first_name( 'Sam' );
		Carts::store_api_contact( $customer );
		$rows = $this->carts_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'sam@example.com', $rows[0]->email );
		$this->assertSame( 'Sam', $rows[0]->first_name );
	}

	public function test_opening_a_carts_link_changes_nothing_and_offers_the_cart() {
		list( $id, $key ) = $this->left_and_opened_elsewhere();
		$other            = new \WC_Product_Simple();
		$other->set_name( 'Rose stem' );
		$other->set_regular_price( '4.00' );
		$other->save();
		WC()->cart->add_to_cart( $other->get_id(), 1 );

		$_GET = array(
			'ancrm_cart' => $key,
			'utm_source' => 'crm',
		);
		Carts::maybe_restore();

		$lines = array_values( WC()->cart->get_cart() );
		$this->assertCount( 1, $lines, 'Opening the link alone does not touch the cart.' );
		$this->assertSame( $other->get_id(), $lines[0]['product_id'] );
		$this->assertSame( '', (string) WC()->customer->get_billing_email() );
		$this->assertSame( '', (string) WC()->session->get( Carts::SESSION_KEY, '' ) );
		$this->assertSame( 'abandoned', $this->cart( $id )->status );

		ob_start();
		do_action( 'woocommerce_before_cart' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'class="woocommerce-info ancrm-saved-cart"', $html, 'Above the classic cart.' );
		ob_start();
		do_action( 'woocommerce_cart_is_empty' );
		$this->assertStringNotContainsString( 'ancrm-saved-cart', (string) ob_get_clean(), 'Shown once.' );
		$this->assertStringContainsString( 'wc-block-components-notice-banner', Carts::offer_html( $this->cart( $id ), 'block' ) );
		$this->assertStringContainsString( 'Put my cart back', $html );
		$this->assertStringContainsString( 'Tulip bunch', $html );
		$this->assertStringContainsString( 'It takes the place of what is in your cart now.', $html );
		$this->assertSame( 1, preg_match( '/<input(?=[^>]*\bname="ancrm_restore_nonce")[^>]*\bvalue="([0-9a-f]{10})"/', $html, $nonce ) );
		$this->assertSame( 1, wp_verify_nonce( $nonce[1], Carts::RESTORE_ACTION . $key ) );
		$this->assertSame( 1, preg_match( '/<form(?=[^>]*\bmethod="post")[^>]*\baction="([^"]+)"/', $html, $action ) );
		$this->assertStringContainsString( 'utm_source=crm', html_entity_decode( $action[1] ) );
		$this->assertStringNotContainsString( 'ancrm_cart=', $action[1] );
	}

	public function test_the_button_puts_the_cart_back_and_goes_to_checkout() {
		list( $id, $key ) = $this->left_and_opened_elsewhere();

		$_GET     = array(
			'utm_source'   => 'crm',
			'utm_campaign' => 'left-cart',
		);
		$_POST    = array(
			Carts::RESTORE_FIELD => $key,
			Carts::NONCE_FIELD   => wp_create_nonce( Carts::RESTORE_ACTION . $key ),
		);
		$location = $this->redirect_of( array( Carts::class, 'maybe_restore' ) );

		$this->assertStringStartsWith( wc_get_checkout_url(), $location );
		$this->assertStringContainsString( 'utm_campaign=left-cart', $location );
		$this->assertStringNotContainsString( 'ancrm_cart', $location );
		$lines = array_values( WC()->cart->get_cart() );
		$this->assertCount( 1, $lines );
		$this->assertSame( $this->product->get_id(), $lines[0]['product_id'] );
		$this->assertSame( 2, $lines[0]['quantity'] );
		$this->assertSame( $key, Carts::session_cart_key() );
		$this->assertSame( 'jo@example.com', WC()->customer->get_billing_email() );
		$this->assertSame( 'open', $this->cart( $id )->status );
		$this->assertNotNull( $this->cart( $id )->abandoned_at, 'Bought now, it is recovered.' );
	}

	public function test_a_button_made_in_another_browser_changes_nothing() {
		list( $id, $key ) = $this->left_and_opened_elsewhere();
		// Someone else's own page, with their own nonce, sent on to this shopper.
		$theirs = wp_create_nonce( Carts::RESTORE_ACTION . $key );
		$this->as_browser( str_repeat( 'c', 32 ) );

		$_POST    = array(
			Carts::RESTORE_FIELD => $key,
			Carts::NONCE_FIELD   => $theirs,
		);
		$location = $this->redirect_of( array( Carts::class, 'maybe_restore' ) );

		$this->assertStringContainsString( 'ancrm_cart=' . $key, $location, 'The cart is only offered again.' );
		$this->assertTrue( WC()->cart->is_empty() );
		$this->assertSame( '', (string) WC()->customer->get_billing_email() );
		$this->assertSame( '', (string) WC()->session->get( Carts::SESSION_KEY, '' ) );
		$this->assertSame( 'abandoned', $this->cart( $id )->status );

		// Nor does a button made for another cart.
		$_POST = array(
			Carts::RESTORE_FIELD => $key,
			Carts::NONCE_FIELD   => wp_create_nonce( Carts::RESTORE_ACTION . str_repeat( 'f', 32 ) ),
		);
		$this->redirect_of( array( Carts::class, 'maybe_restore' ) );
		$this->assertTrue( WC()->cart->is_empty() );
	}

	public function test_shoppers_not_signed_in_get_checkout_nonces_of_their_own() {
		wp_set_current_user( 0 );
		$this->as_browser( str_repeat( 'a', 32 ) );
		$mine = wp_create_nonce( Carts::CHECKOUT_ACTION );
		$this->assertSame( 1, wp_verify_nonce( $mine, Carts::CHECKOUT_ACTION ) );
		$this->as_browser( str_repeat( 'b', 32 ) );
		$this->assertNotSame( $mine, wp_create_nonce( Carts::CHECKOUT_ACTION ) );
		$this->assertFalse( wp_verify_nonce( $mine, Carts::CHECKOUT_ACTION ) );
		$this->assertFalse( wp_verify_nonce( $mine, 'ancrm-something-else' ), 'Only its own actions are moved.' );
	}

	public function test_the_link_in_the_browser_still_holding_the_cart_goes_straight_to_checkout() {
		$id  = Carts::capture( 'jo@example.com', 'Jo', 'Rivera', '' );
		$key = $this->cart( $id )->cart_key;
		$this->idle( $id, 61 );
		Carts::check( $id );

		$_GET     = array( 'ancrm_cart' => $key );
		$location = $this->redirect_of( array( Carts::class, 'maybe_restore' ) );
		$this->assertStringStartsWith( wc_get_checkout_url(), $location );
		$this->assertCount( 1, WC()->cart->get_cart() );
	}

	public function test_a_bought_carts_link_only_opens_the_cart_page() {
		$id  = Carts::capture( 'jo@example.com', 'Jo', 'Rivera', '' );
		$key = $this->cart( $id )->cart_key;
		global $wpdb;
		$wpdb->update( Installer::carts_table(), array( 'status' => 'bought' ), array( 'id' => $id ) );
		$_GET = array( 'ancrm_cart' => $key );
		$this->assertSame( wc_get_cart_url(), $this->redirect_of( array( Carts::class, 'maybe_restore' ) ) );
	}

	/**
	 * An order of this cart's product.
	 *
	 * @param string $email The buyer.
	 * @return \WC_Order
	 */
	private function order_for( $email ) {
		$order = wc_create_order();
		$order->add_product( $this->product, 2 );
		$order->set_billing_email( $email );
		$order->set_currency( 'USD' );
		$order->calculate_totals();
		$order->save();
		return $order;
	}

	/**
	 * Every cart's row.
	 *
	 * @return object[]
	 */
	private function carts_rows() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_results( 'SELECT * FROM ' . Installer::carts_table() . ' ORDER BY id ASC' );
	}

	public function test_someone_signed_in_following_a_link_keeps_their_own_account() {
		$id  = Carts::capture( 'jo@example.com', 'Jo', 'Rivera', '+1 555 0111' );
		$key = $this->cart( $id )->cart_key;
		$this->idle( $id, 61 );
		Carts::check( $id );
		WC()->cart->empty_cart();
		WC()->session->set( Carts::SESSION_KEY, '' );
		$admin = get_userdata( $this->admin_id );
		WC()->customer = new \WC_Customer( $this->admin_id );

		$_GET     = array( 'x' => array( '1' ) );
		$_POST    = array(
			Carts::RESTORE_FIELD => $key,
			Carts::NONCE_FIELD   => wp_create_nonce( Carts::RESTORE_ACTION . $key ),
		);
		$location = $this->redirect_of( array( Carts::class, 'maybe_restore' ) );
		$this->assertStringStartsWith( wc_get_checkout_url(), $location, 'A list in the link is left out, not a fatal error.' );
		$this->assertStringNotContainsString( 'x%5B', $location );
		$this->assertCount( 1, WC()->cart->get_cart(), 'The cart is put back.' );
		$this->assertNotSame( 'jo@example.com', ( new \WC_Customer( $this->admin_id ) )->get_billing_email(), 'The shopper\'s details are not saved onto the signed-in account.' );
		$this->assertSame( '', (string) get_user_meta( $admin->ID, 'billing_phone', true ) );
	}

	public function test_a_persons_carts_and_log_are_exported_and_erased() {
		$id = Carts::capture( 'jo@example.com', 'Jo', 'Rivera', '+1 555 0111' );
		$this->idle( $id, 61 );
		Carts::check( $id );
		$this->assertNotEmpty( $this->queue_rows() );

		$export = \AutomateNexus\CRM\Privacy::export( 'jo@example.com' );
		$groups = array_unique( wp_list_pluck( $export['data'], 'group_id' ) );
		$this->assertContains( 'ancrm-carts', $groups );
		$this->assertContains( 'ancrm-log', $groups );
		$this->assertTrue( $export['done'] );

		$erased = \AutomateNexus\CRM\Privacy::erase( 'jo@example.com' );
		$this->assertTrue( $erased['items_removed'] );
		$this->assertNull( Carts::find( $id ) );
		$this->assertSame( array(), $this->queue_rows() );
		$this->assertSame( array(), \AutomateNexus\CRM\Privacy::export( 'jo@example.com' )['data'] );
		$this->assertArrayHasKey( 'automatenexus-crm', apply_filters( 'wp_privacy_personal_data_erasers', array() ) );
	}
}
