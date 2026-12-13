<?php
/**
 * Nothing goes to Meta, and nothing is kept or sent about a visitor's browser,
 * unless the site's owner turned it on and the visitor did not say no: the two
 * switches ("Purchases to Meta", "Leads to Meta"), the cookie plugin's answer,
 * visitors in Europe, what waited in the queue, another account, and the pages
 * of the CRM framed on the site.
 *
 * @package AutomateNexus\CRM\Tests
 */

namespace AutomateNexus\CRM\Tests;

use AutomateNexus\CRM\Connect;
use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Consent;
use AutomateNexus\CRM\Embeds;
use AutomateNexus\CRM\Forms\Field_Matcher;
use AutomateNexus\CRM\Forms\Form_Plugins;
use AutomateNexus\CRM\Pixel;
use AutomateNexus\CRM\Sender;
use AutomateNexus\CRM\Settings;
use AutomateNexus\CRM\Visit;
use AutomateNexus\CRM\Woo\Order_Payload;
use AutomateNexus\CRM\Woo\Orders;
use AutomateNexus\CRM\Woo\Pixel_Events;

require_once __DIR__ . '/includes/consent-api-stand-in.php';

/**
 * Consent.
 */
final class ConsentTest extends Test_Case {

	const NO_ORDER = array(
		'event_id'   => '',
		'fbp'        => '',
		'fbc'        => '',
		'consent'    => 'denied',
		'ip'         => '',
		'user_agent' => '',
		'page_url'   => '',
	);

	const NO_ENTRY = array(
		'fbp'        => '',
		'fbc'        => '',
		'consent'    => 'denied',
		'ip'         => '',
		'user_agent' => '',
		'event_id'   => '',
	);

	public function set_up() {
		parent::set_up();
		$this->connect();
		$_COOKIE['_fbp']            = 'fb.1.1700000000000.1234567890';
		$_COOKIE['_fbc']            = 'fb.1.1700000000000.IwAR_own';
		$_COOKIE['ancrm_visit']     = wp_json_encode(
			array(
				'landing_page'  => 'https://shop.test/?fbclid=IwAR123',
				'referrer'      => 'https://www.facebook.com/',
				'first_seen_at' => '2026-10-20T08:00:00.000Z',
				'utm'           => array( 'source' => 'facebook' ),
				'click_ids'     => array( 'fbclid' => 'IwAR123' ),
			)
		);
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh)';
		$_SERVER['REMOTE_ADDR']     = '203.0.113.9';
	}

	public function tear_down() {
		unset( $_COOKIE['_fbp'], $_COOKIE['_fbc'], $_COOKIE['ancrm_visit'], $_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_REFERER'], $_GET['key'] );
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		wp_dequeue_script( 'ancrm-embed' );
		parent::tear_down();
	}

	/**
	 * Turns switches of the site's own on.
	 *
	 * @param string ...$names meta_purchases, meta_leads, pixel, capture.
	 * @return void
	 */
	private function turn_on( ...$names ) {
		Settings::save_tools( array_merge( Settings::tools(), array_fill_keys( $names, true ) ) );
	}

	/**
	 * A cookie plugin that answers through the Consent API.
	 *
	 * @param bool $marketing Whether the visitor allows marketing cookies.
	 * @return void
	 */
	private function visitor_answers( $marketing ) {
		add_filter(
			'wp_get_consent_type',
			static function () {
				return 'optin';
			}
		);
		add_filter(
			'ancrm_tests_allowed',
			static function () use ( $marketing ) {
				return $marketing ? array( 'functional', 'marketing' ) : array( 'functional' );
			}
		);
	}

	/**
	 * "Ask visitors in Europe first", as hello says it.
	 *
	 * @return void
	 */
	private function ask_in_europe() {
		$remote                           = Connection::remote();
		$remote['pixel']['ask_in_europe'] = true;
		update_option( Connection::REMOTE_OPTION, $remote );
		$this->assertTrue( Connection::pixel()['ask_in_europe'] );
	}

	/**
	 * An order placed at checkout and paid, and what went to the CRM of it.
	 *
	 * @param string $country The buyer's country.
	 * @return array The event's data.
	 */
	private function bought( $country = 'US' ) {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Peony box' );
		$product->set_regular_price( '64.00' );
		$product->save();
		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->set_billing_email( 'maya@example.com' );
		$order->set_billing_country( $country );
		$order->set_customer_ip_address( '203.0.113.9' );
		$order->set_customer_user_agent( 'Mozilla/5.0 (Macintosh)' );
		$order->calculate_totals();
		Orders::stamp( $order );
		$order->save();
		$order->payment_complete();
		Orders::flush();
		Sender::run();
		$events = $this->sent_events( 'order' );
		return end( $events )['data'];
	}

	/**
	 * A form plugin's entry, and what went to the CRM of it.
	 *
	 * @return array The event's data.
	 */
	private function entered() {
		$m = new Field_Matcher();
		$m->add( 'email', 'Email', 'ana@example.com' );
		Form_Plugins::send(
			'cf7',
			'12',
			'Contact us',
			'',
			$m,
			array(
				'page_url'   => 'https://shop.test/contact/?page_id=2&fbclid=IwAR9&utm_source=facebook&utm_id=7',
				'ip'         => '198.51.100.7',
				'user_agent' => 'Mozilla/5.0 (iPhone)',
			)
		);
		Sender::run();
		$events = $this->sent_events( 'form_entry' );
		return end( $events )['data'];
	}

	public function test_every_switch_is_off_until_the_owner_turns_it_on() {
		foreach ( array( 'pixel', 'capture', 'meta_purchases', 'meta_leads' ) as $name ) {
			$this->assertFalse( Settings::tool( $name ), $name );
		}
		$this->assertSame( 'other', Settings::for_crm()['meta_purchases'], 'The CRM is told to send Meta no purchases.' );
	}

	public function test_only_a_yes_kept_as_one_counts() {
		foreach ( array( 'crm', '1', 1, 'true' ) as $kept ) {
			$this->assertFalse( Settings::clean_tools( array( 'meta_purchases' => $kept ) )['meta_purchases'] );
			$this->assertFalse( Settings::clean_tools( array( 'meta_leads' => $kept ) )['meta_leads'] );
		}
		update_option( Settings::STORE_OPTION, array( 'meta_purchases' => 'crm' ) );
		$this->assertSame( 'other', Settings::for_crm()['meta_purchases'], 'What an older build kept without asking is not a yes.' );
	}

	public function test_connecting_never_turns_purchases_on_even_when_the_crms_copy_says_so() {
		Settings::reconcile( array_merge( Settings::store_defaults(), array( 'meta_purchases' => 'crm' ) ) );
		$this->assertFalse( Settings::tool( 'meta_purchases' ) );
		$this->assertSame( 'other', Stub_CRM::last( 'settings' )['body']['settings']['meta_purchases'], 'The CRM is told.' );
	}

	public function test_by_default_an_order_says_nothing_for_meta() {
		$data = $this->bought();
		$this->assertSame( self::NO_ORDER, $data['meta'] );
		$this->assertSame( '', $data['visit']['landing_page'] );
		$order = wc_get_order( $data['id'] );
		$this->assertSame( '', $order->get_meta( Order_Payload::META_EVENT_ID ) );
		$this->assertSame( '', $order->get_meta( Order_Payload::META_BROWSER ) );
		$this->assertSame( '', $order->get_meta( Order_Payload::META_VISIT ) );
		$raw = Stub_CRM::last( 'events' )['raw'];
		foreach ( array( '203.0.113.9', 'Macintosh', 'IwAR', '1234567890', 'facebook' ) as $never ) {
			$this->assertStringNotContainsString( $never, $raw );
		}
	}

	public function test_the_pixel_alone_does_not_send_purchases() {
		$this->turn_on( 'pixel', 'capture', 'meta_leads' );
		$this->assertSame( self::NO_ORDER, $this->bought()['meta'] );
	}

	public function test_turned_on_with_no_cookie_plugin_a_purchase_goes_without_the_browser() {
		$this->turn_on( 'meta_purchases', 'capture' );
		$data = $this->bought();
		$meta = $data['meta'];
		$this->assertSame( 'unknown', $meta['consent'] );
		$this->assertMatchesRegularExpression( '/^ancrm_[0-9a-f]{32}$/', $meta['event_id'] );
		$this->assertStringContainsString( 'order-received', $meta['page_url'] );
		$this->assertStringNotContainsString( 'key=', $meta['page_url'], 'Not the key that opens the order.' );
		foreach ( array( 'fbp', 'fbc', 'ip', 'user_agent' ) as $name ) {
			$this->assertSame( '', $meta[ $name ], $name );
		}
	}

	public function test_turned_on_and_allowed_a_purchase_goes_with_the_browser() {
		$this->turn_on( 'meta_purchases' );
		$this->visitor_answers( true );
		$meta = $this->bought()['meta'];
		$this->assertSame( 'granted', $meta['consent'] );
		$this->assertSame( 'fb.1.1700000000000.1234567890', $meta['fbp'] );
		$this->assertSame( 'fb.1.1700000000000.IwAR_own', $meta['fbc'] );
		$this->assertSame( '203.0.113.9', $meta['ip'] );
		$this->assertSame( 'Mozilla/5.0 (Macintosh)', $meta['user_agent'] );
	}

	public function test_a_visitor_who_said_no_is_not_sent_nor_remembered() {
		$this->turn_on( 'meta_purchases', 'meta_leads', 'capture' );
		$this->visitor_answers( false );
		$this->assertTrue( Visit::is_empty( Visit::current() ), 'A visit kept before they said no is not sent.' );
		$data = $this->bought();
		$this->assertSame( self::NO_ORDER, $data['meta'] );
		$this->assertSame( '', $data['visit']['landing_page'] );
		$data = $this->entered();
		$this->assertSame( self::NO_ENTRY, $data['meta'] );
		$this->assertSame( 'https://shop.test/contact/?page_id=2', $data['page_url'] );
	}

	public function test_a_known_cookie_plugin_whose_answer_cannot_be_read_is_a_no() {
		$this->turn_on( 'meta_purchases', 'meta_leads', 'capture', 'pixel' );
		update_option( 'active_plugins', array( 'complianz-gdpr/complianz-gpdr.php' ) );
		$this->assertTrue( Consent::asks() );
		$this->assertSame( 'denied', Consent::state() );
		$this->assertSame( self::NO_ORDER, $this->bought()['meta'] );
		$this->assertSame( self::NO_ENTRY, $this->entered()['meta'] );
		$this->assertStringContainsString( 'Complianz is on this site, but its answer cannot be read', Pixel::consent_sentence( false ) );
	}

	public function test_europe_first_with_no_cookie_plugin() {
		$this->turn_on( 'meta_purchases', 'meta_leads' );
		$this->ask_in_europe();
		$this->assertSame( self::NO_ORDER, $this->bought( 'DE' )['meta'] );
		$this->assertSame( self::NO_ORDER, $this->bought( '' )['meta'], 'A country not known may be one in Europe.' );
		$this->assertSame( 'unknown', $this->bought( 'US' )['meta']['consent'] );
		$this->assertSame( self::NO_ENTRY, $this->entered()['meta'], 'A form entry has no country.' );
	}

	public function test_form_entries_by_default_say_nothing_for_meta() {
		$data = $this->entered();
		$this->assertSame( self::NO_ENTRY, $data['meta'] );
		$this->assertSame( '', $data['referrer'] );
		$this->assertSame( 'https://shop.test/contact/?page_id=2', $data['page_url'] );
		$raw = Stub_CRM::last( 'events' )['raw'];
		foreach ( array( '203.0.113.9', '198.51.100.7', 'Macintosh', 'iPhone', 'IwAR', '1234567890' ) as $never ) {
			$this->assertStringNotContainsString( $never, $raw );
		}
	}

	public function test_form_entries_with_leads_on() {
		$this->turn_on( 'meta_leads', 'capture' );
		$data = $this->entered();
		$this->assertSame( 'unknown', $data['meta']['consent'] );
		$this->assertSame( '', $data['meta']['fbp'] );
		$this->assertSame( '', $data['meta']['ip'] );
		$this->assertMatchesRegularExpression( '/^ancrm_[0-9a-f]{32}$/', $data['meta']['event_id'] );
		$this->assertStringContainsString( 'utm_source=facebook', $data['page_url'], 'With visit capture on.' );
		$this->assertStringNotContainsString( 'fbclid', $data['page_url'], 'Meta\'s ad click only with a yes.' );
		$this->assertStringNotContainsString( 'fbclid', $data['visit']['landing_page'], 'Nor in the first page, which the CRM falls back to.' );
		$this->assertSame( 'IwAR123', $data['visit']['click_ids']['fbclid'], 'The CRM still credits the ad.' );

		$this->visitor_answers( true );
		$data = $this->entered();
		$this->assertSame( 'granted', $data['meta']['consent'] );
		$this->assertStringContainsString( 'fbclid=IwAR9', $data['page_url'] );
		$this->assertSame( 'https://shop.test/?fbclid=IwAR123', $data['visit']['landing_page'] );
		$this->assertSame( 'fb.1.1700000000000.1234567890', $data['meta']['fbp'] );
		$this->assertSame( '198.51.100.7', $data['meta']['ip'] );
		$this->assertSame( 'Mozilla/5.0 (iPhone)', $data['meta']['user_agent'] );
	}

	public function test_what_waited_goes_without_meta_once_it_is_turned_off() {
		$this->turn_on( 'meta_purchases', 'meta_leads' );
		$this->visitor_answers( true );
		Stub_CRM::$down = true;
		$this->bought();
		$this->entered();
		Stub_CRM::$down = false;
		Settings::save_tools( array_merge( Settings::tools(), array( 'meta_purchases' => false, 'meta_leads' => false ) ) );
		Stub_CRM::reset();
		$this->make_due();
		Sender::run();
		$this->assertSame( self::NO_ORDER, $this->sent_events( 'order' )[0]['data']['meta'] );
		$this->assertSame( self::NO_ENTRY, $this->sent_events( 'form_entry' )[0]['data']['meta'] );
		$raw = wp_json_encode( Stub_CRM::calls( 'events' ) );
		$this->assertStringNotContainsString( '1234567890', $raw );
	}

	public function test_an_order_nobody_answered_for_says_nothing_for_meta() {
		$this->turn_on( 'meta_purchases' );
		$order = wc_create_order();
		$order->set_billing_email( 'maya@example.com' );
		$order->save();
		$order->payment_complete();
		$this->assertSame( self::NO_ORDER, Order_Payload::build( wc_get_order( $order->get_id() ) )['meta'] );
		Orders::stamp( $order );
		$this->assertSame( 'unknown', Order_Payload::build( $order )['meta']['consent'] );
		$this->assertSame( self::NO_ORDER, Order_Payload::build( $order, true )['meta'], 'Nor a past order.' );
	}

	public function test_another_account_or_workspace_starts_with_meta_off() {
		$this->turn_on( 'pixel', 'meta_purchases', 'meta_leads', 'capture' );
		$same = Connection::connection();
		Connect::connected( 'ans_' . str_repeat( 'b1', 24 ), $same, array( 'connection' => $same ) );
		$this->assertTrue( Settings::tool( 'meta_purchases' ), 'The same workspace keeps it.' );

		$other                 = Connection::connection();
		$other['workspace_id'] = '88888888-8888-4888-8888-888888888888';
		Stub_CRM::reset();
		Connect::connected( 'ans_' . str_repeat( 'c2', 24 ), $other, array( 'connection' => $other ) );
		foreach ( array( 'pixel', 'meta_purchases', 'meta_leads' ) as $name ) {
			$this->assertFalse( Settings::tool( $name ), $name );
		}
		$this->assertNotEmpty( Stub_CRM::calls( 'settings' ) );
		foreach ( Stub_CRM::calls( 'settings' ) as $call ) {
			$this->assertSame( 'other', $call['body']['settings']['meta_purchases'], 'The new workspace never hears the old choice.' );
		}
	}

	public function test_disconnecting_turns_meta_off_so_the_next_connection_starts_with_it_off() {
		$this->turn_on( 'pixel', 'meta_purchases', 'meta_leads', 'capture' );
		Connect::disconnect_now();
		foreach ( array( 'pixel', 'meta_purchases', 'meta_leads' ) as $name ) {
			$this->assertFalse( Settings::tool( $name ), $name );
		}
		$this->assertTrue( Settings::tool( 'capture' ), 'Visit capture is not about Meta.' );

		$this->connect();
		$this->assertFalse( Settings::tool( 'meta_purchases' ) );
		$this->assertSame( 'other', Settings::for_crm()['meta_purchases'] );
	}

	public function test_an_answer_kept_under_earlier_rules_counts_for_nothing() {
		$this->turn_on( 'meta_purchases' );
		$order = wc_create_order();
		$order->set_billing_email( 'maya@example.com' );
		$order->update_meta_data( Order_Payload::META_EVENT_ID, 'ancrm_' . str_repeat( 'a', 32 ) );
		$order->update_meta_data(
			Order_Payload::META_BROWSER,
			array(
				'fbp'     => 'fb.1.1700000000000.1234567890',
				'fbc'     => '',
				'consent' => 'granted',
			)
		);
		$order->set_customer_ip_address( '203.0.113.9' );
		$order->save();
		$this->assertSame( self::NO_ORDER, Order_Payload::build( wc_get_order( $order->get_id() ) )['meta'] );
	}

	public function test_a_visit_goes_only_while_capture_is_on_and_a_no_since_clears_it() {
		$this->turn_on( 'capture' );
		$order = wc_create_order();
		$order->set_billing_email( 'maya@example.com' );
		Orders::stamp( $order );
		$order->save();
		$clicks = (array) Order_Payload::build( $order )['visit']['click_ids'];
		$this->assertSame( 'IwAR123', $clicks['fbclid'] );

		Settings::save_tools( array_merge( Settings::tools(), array( 'capture' => false ) ) );
		$this->assertTrue( Visit::is_empty( Order_Payload::build( $order )['visit'] ), 'Capture turned off since.' );

		$this->turn_on( 'capture' );
		$this->visitor_answers( false );
		Orders::stamp( $order );
		$order->save();
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( Order_Payload::META_VISIT ), 'The block checkout\'s draft, stamped again after a no.' );
	}

	public function test_a_visit_that_waited_stays_here_once_capture_is_turned_off() {
		$this->turn_on( 'capture' );
		Stub_CRM::$down = true;
		$this->entered();
		Stub_CRM::$down = false;
		Settings::save_tools( array_merge( Settings::tools(), array( 'capture' => false ) ) );
		Stub_CRM::reset();
		$this->make_due();
		Sender::run();
		$raw = wp_json_encode( Stub_CRM::calls( 'events' ) );
		foreach ( array( 'IwAR', 'facebook', 'utm_' ) as $never ) {
			$this->assertStringNotContainsString( $never, $raw );
		}
	}

	public function test_an_orders_key_never_leaves_the_site() {
		$this->assertSame( 'https://shop.test/checkout/order-received/5/?x=1', Visit::without_order_key( 'https://shop.test/checkout/order-received/5/?key=wc_order_Ab12&x=1' ) );
		$this->assertSame( 'https://shop.test/?key=pear', Visit::without_order_key( 'https://shop.test/?key=pear' ) );
		$this->assertSame( '', Visit::without_order_key( '' ) );
		$m = new Field_Matcher();
		$m->add( 'email', 'Email', 'ana@example.com' );
		Form_Plugins::send( 'cf7', '12', 'Survey', '', $m, array( 'page_url' => 'https://shop.test/checkout/order-received/5/?key=wc_order_Ab12' ) );
		Sender::run();
		$events = $this->sent_events( 'form_entry' );
		$this->assertSame( 'https://shop.test/checkout/order-received/5/', end( $events )['data']['page_url'] );
	}

	public function test_no_browser_purchase_until_purchases_to_meta_is_on() {
		$this->turn_on( 'pixel' );
		$page = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Checkout',
			)
		);
		update_option( 'woocommerce_checkout_page_id', $page );
		$order = wc_create_order();
		$order->set_total( '10' );
		$order->save();
		$order->payment_complete();
		$this->go_to( $order->get_checkout_order_received_url() );
		$_GET['key'] = $order->get_order_key();
		$this->assertSame( array(), Pixel_Events::for_page() );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( Order_Payload::META_EVENT_ID ) );
		$this->turn_on( 'meta_purchases' );
		$this->assertSame( 'Purchase', Pixel_Events::for_page()[0]['name'] );
	}

	public function test_the_crms_pages_framed_on_the_site_are_told_meta_may_not_hear() {
		$html = do_shortcode( '[automatenexus_form id="' . Stub_CRM::FORM_ID . '"]' ) . do_shortcode( '[automatenexus_booking page="consultation"]' );
		$this->assertStringContainsString( 'data-ancrm-src="https://crm.test/form/' . Stub_CRM::FORM_ID . '?ax_consent=denied"', $html );
		$this->assertSame( 4, substr_count( $html, 'ax_consent=denied' ), 'Without scripts too.' );
		$data = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/ancrm/v1/embeds' ) )->get_data();
		$this->assertStringContainsString( 'ax_consent=denied', $data['forms'][0]['url'], 'In the editor.' );
		$this->assertStringContainsString( 'ax_consent=denied', $data['pages'][0]['url'] );
	}

	public function test_the_scripts_read_the_answer_in_one_place_after_the_consent_api() {
		Embeds::register_assets();
		wp_register_script( 'wp-consent-api', 'https://shop.test/wp-consent-api.js', array(), '1', true );
		Consent::after_consent_api();
		Consent::after_consent_api();
		$scripts = wp_scripts();
		$this->assertSame( array( 'wp-consent-api' ), $scripts->registered[ Consent::SCRIPT ]->deps );
		$this->assertContains( Consent::SCRIPT, $scripts->registered['ancrm-embed']->deps );
		$this->assertStringContainsString( '"asks":false', $scripts->get_inline_script_data( Consent::SCRIPT, 'before' ) );
		$this->assertTrue( apply_filters( 'wp_consent_api_registered_' . plugin_basename( ANCRM_FILE ), false ) );
		wp_deregister_script( 'wp-consent-api' );
	}

	public function test_no_pixel_cookie_for_a_visitor_who_said_no() {
		$this->turn_on( 'pixel' );
		$this->visitor_answers( false );
		WC()->initialize_session();
		$before = WC()->session->get( 'ancrm_pixel_events' );
		Pixel::queue_event( array( 'name' => 'AddToCart' ) );
		$this->assertSame( $before, WC()->session->get( 'ancrm_pixel_events' ) );
	}

	public function test_addresses_without_the_tags_a_visitor_arrived_with() {
		$this->assertSame( '', Visit::without_tags( '' ) );
		$this->assertSame( 'https://shop.test/a/', Visit::without_tags( 'https://shop.test/a/?gclid=1&utm_source=x&utm_anything=y&ScCid=2' ) );
		$this->assertSame( 'https://shop.test/?p=4', Visit::without_tags( 'https://shop.test/?p=4&fbclid=IwAR' ) );
		$this->assertSame( 'https://shop.test/?p=4', Visit::without_tags( 'https://shop.test/?p=4' ) );
	}
}
