<?php
/**
 * What the plugin puts on the site: CRM forms and booking pages (blocks and
 * shortcodes), the site chat, the Meta pixel and its purchase.
 *
 * @package AutomateNexus\CRM\Tests
 */

namespace AutomateNexus\CRM\Tests;

use AutomateNexus\CRM\Embeds;
use AutomateNexus\CRM\Pixel;
use AutomateNexus\CRM\Settings;
use AutomateNexus\CRM\Site_Chat;
use AutomateNexus\CRM\Woo\Order_Payload;
use AutomateNexus\CRM\Woo\Orders;
use AutomateNexus\CRM\Woo\Pixel_Events;

/**
 * The site.
 */
final class SiteTest extends Test_Case {

	public function set_up() {
		parent::set_up();
		$this->connect();
		Settings::save_tools( array_merge( Settings::tools(), array( 'pixel' => true, 'capture' => true, 'meta_purchases' => true ) ) );
	}

	public function test_a_form_shortcode_frames_the_crms_form_for_the_visit_pass() {
		$html = do_shortcode( '[automatenexus_form id="' . Stub_CRM::FORM_ID . '"]' );
		$this->assertStringContainsString( 'class="ancrm-embed ancrm-embed--form ancrm-embed--inline is-width-full is-corners-rounded"', $html );
		$this->assertStringContainsString( 'data-ancrm-src="https://crm.test/form/' . Stub_CRM::FORM_ID . '?ax_consent=denied"', $html );
		$this->assertStringContainsString( 'data-ax-visit', $html );
		$this->assertStringContainsString( '<noscript><iframe class="ancrm-embed__frame" src="https://crm.test/form/' . Stub_CRM::FORM_ID . '?ax_consent=denied"', $html );
		$this->assertTrue( wp_script_is( 'ancrm-embed', 'enqueued' ) );
		$this->assertStringContainsString( '"origin":"https:\/\/crm.test"', wp_scripts()->get_inline_script_data( 'ancrm-embed', 'before' ) );
	}

	public function test_a_booking_page_behind_a_button_opens_in_a_dialog() {
		$html = do_shortcode( '[automatenexus_booking page="consultation" display="button" text="Book a consultation"]' );
		$this->assertStringContainsString( '<button type="button" class="ancrm-embed__open wp-element-button" aria-haspopup="dialog"', $html );
		$this->assertStringContainsString( '>Book a consultation</button>', $html );
		$this->assertStringContainsString( '<dialog class="ancrm-embed__dialog', $html );
		$this->assertStringContainsString( 'data-ancrm-src="https://crm.test/book/consultation?embed=true&#038;ax_consent=denied"', $html );
	}

	public function test_a_wrong_or_missing_form_shows_nothing_to_visitors() {
		wp_set_current_user( 0 );
		$this->assertSame( '', do_shortcode( '[automatenexus_form id="not-a-form"]' ) );
		$this->assertSame( '', do_shortcode( '[automatenexus_booking page="../../etc"]' ) );
		\AutomateNexus\CRM\Connection::forget();
		$this->assertSame( '', do_shortcode( '[automatenexus_form id="' . Stub_CRM::FORM_ID . '"]' ) );
	}

	public function test_both_blocks_render_on_the_page() {
		$this->assertTrue( \WP_Block_Type_Registry::get_instance()->is_registered( 'automatenexus-crm/form' ) );
		$this->assertTrue( \WP_Block_Type_Registry::get_instance()->is_registered( 'automatenexus-crm/booking' ) );
		$html = do_blocks( '<!-- wp:automatenexus-crm/form {"formId":"' . Stub_CRM::FORM_ID . '","width":"narrow","corners":"square"} /-->' );
		$this->assertStringContainsString( 'is-width-narrow is-corners-square', $html );
		$html = do_blocks( '<!-- wp:automatenexus-crm/booking {"slug":"consultation","display":"button"} /-->' );
		$this->assertStringContainsString( 'Book a time', $html );
	}

	public function test_the_editor_gets_the_workspaces_forms_and_booking_pages() {
		$request  = new \WP_REST_Request( 'GET', '/ancrm/v1/embeds' );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();
		$this->assertTrue( $data['connected'] );
		$this->assertSame( 'Bloom & Stem · Main', $data['workspace'] );
		$this->assertSame( 'https://crm.test', $data['origin'] );
		$this->assertSame( 'Plan your wedding flowers', $data['forms'][0]['name'] );
		$this->assertSame( 'https://crm.test/content/forms/builder/' . Stub_CRM::FORM_ID, $data['forms'][0]['edit'] );
		$this->assertSame( 'https://crm.test/book/consultation?embed=true&ax_consent=denied', $data['pages'][0]['url'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
	}

	public function test_the_site_chat_loads_with_its_key_on_the_chosen_pages() {
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$other = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertFalse( Site_Chat::shows_here(), 'Off until it is turned on.' );

		Settings::save_tools(
			array_merge(
				Settings::tools(),
				array(
					'chat'       => true,
					'chat_where' => 'pages',
					'chat_pages' => array( $page ),
				)
			)
		);
		$this->go_to( get_permalink( $other ) );
		$this->assertFalse( Site_Chat::shows_here() );
		$this->go_to( get_permalink( $page ) );
		$this->assertTrue( Site_Chat::shows_here() );

		Site_Chat::enqueue();
		$this->assertStringContainsString( 'window.ancrmChat = {"leads":false,"capture":true,"askInEurope":false}', wp_scripts()->get_inline_script_data( \AutomateNexus\CRM\Consent::SCRIPT, 'before' ) );
		$tag = Site_Chat::add_key( '<script src="https://crm.test/messenger.js?ver=1.0.0" id="ancrm-messenger-js" async></script>', 'ancrm-messenger' );
		$this->assertStringStartsWith( '<script data-key="msg_test123" data-consent="ask" src="https://crm.test/messenger.js', $tag );
		$this->assertSame( 'https://crm.test/messenger.js', wp_scripts()->registered['ancrm-messenger']->src );
	}

	public function test_the_pixel_stays_off_when_another_meta_plugin_is_there() {
		$this->assertTrue( Pixel::active() );
		update_option( 'active_plugins', array( 'pixelyoursite/facebook-pixel-master.php' ) );
		$this->assertFalse( Pixel::active() );
		$this->assertSame( 'PixelYourSite', Pixel::other_meta_plugin()['name'] );
	}

	/**
	 * The store's checkout page (WooCommerce's thank-you page is one of its endpoints).
	 *
	 * @return void
	 */
	private function checkout_page() {
		$page = self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Checkout',
			)
		);
		update_option( 'woocommerce_checkout_page_id', $page );
	}

	public function test_the_thank_you_page_sends_purchase_once_with_the_orders_event_id() {
		$this->checkout_page();
		$product = new \WC_Product_Simple();
		$product->set_regular_price( '40.00' );
		$product->save();
		$order = wc_create_order();
		$order->add_product( $product, 2 );
		$order->set_currency( 'USD' );
		$order->calculate_totals();
		$order->save();
		Orders::stamp( $order );
		$order->payment_complete();

		$this->go_to( $order->get_checkout_order_received_url() );
		$_GET['key'] = $order->get_order_key();
		$events      = Pixel_Events::for_page();
		$this->assertCount( 1, $events );
		$this->assertSame( 'Purchase', $events[0]['name'] );
		$this->assertSame( wc_get_order( $order->get_id() )->get_meta( Order_Payload::META_EVENT_ID ), $events[0]['id'] );
		$this->assertSame( 80.0, $events[0]['data']['value'] );
		$this->assertSame( 'USD', $events[0]['data']['currency'] );

		$this->assertSame( array(), Pixel_Events::for_page(), 'Once per order.' );
		unset( $_GET['key'] );
	}

	public function test_no_browser_purchase_when_purchases_to_meta_is_off() {
		$this->checkout_page();
		Settings::save_tools( array_merge( Settings::tools(), array( 'meta_purchases' => false ) ) );
		$order = wc_create_order();
		$order->save();
		$this->go_to( $order->get_checkout_order_received_url() );
		$_GET['key'] = $order->get_order_key();
		$this->assertSame( array(), Pixel_Events::for_page() );
		unset( $_GET['key'] );
	}

	public function test_the_pixel_script_carries_the_workspaces_pixel() {
		Pixel::enqueue();
		$this->assertTrue( wp_script_is( 'ancrm-pixel', 'enqueued' ) );
		$this->assertStringContainsString( '"id":"440211223344551187"', wp_scripts()->get_inline_script_data( 'ancrm-pixel', 'before' ) );
	}

	public function test_the_pixel_and_visit_capture_are_off_until_the_owner_turns_them_on() {
		delete_option( Settings::TOOLS_OPTION );
		$tools = Settings::tools();
		$this->assertFalse( $tools['pixel'] );
		$this->assertFalse( $tools['capture'] );
		$this->assertFalse( Pixel::active() );
		Pixel::enqueue();
		$this->assertFalse( wp_script_is( 'ancrm-pixel', 'enqueued' ) );
	}

	public function tear_down() {
		wp_dequeue_script( 'ancrm-pixel' );
		wp_dequeue_script( 'ancrm-embed' );
		parent::tear_down();
	}
}
