<?php
/**
 * The store's settings: cleaned as the CRM cleans them, sent to the CRM, and
 * "Purchases to Meta" following another Meta plugin.
 *
 * @package AutomateNexus\CRM\Tests
 */

namespace AutomateNexus\CRM\Tests;

use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Settings;
use AutomateNexus\CRM\Tags;

/**
 * Settings.
 */
final class SettingsTest extends Test_Case {

	public function test_defaults_are_the_contracts() {
		$this->assertSame(
			array(
				'sync'           => array(
					'customers' => true,
					'orders'    => true,
					'carts'     => true,
				),
				'cart_minutes'   => 60,
				'buyer_tags'     => array(),
				'cart_tags'      => array(),
				'form_plugins'   => true,
			),
			Settings::store()
		);
	}

	public function test_cleaned_as_the_crm_cleans_them() {
		$long  = str_repeat( 'x', 61 );
		$clean = Settings::clean_store(
			array(
				'sync'           => array( 'orders' => false ),
				'cart_minutes'   => 5,
				'buyer_tags'     => array_merge( array( ' Customer ', 'Customer', $long, '9A8B7C6D-4444-4E5F-8A9B-0C1D2E3F4A5B' ), range( 1, 30 ) ),
			)
		);
		$this->assertFalse( $clean['sync']['orders'] );
		$this->assertTrue( $clean['sync']['customers'] );
		$this->assertSame( 15, $clean['cart_minutes'] );
		$this->assertSame( 1440, Settings::clean_store( array( 'cart_minutes' => 99999 ) )['cart_minutes'] );
		$this->assertCount( 20, $clean['buyer_tags'] );
		$this->assertSame( 'Customer', $clean['buyer_tags'][0] );
		$this->assertSame( '9a8b7c6d-4444-4e5f-8a9b-0c1d2e3f4a5b', $clean['buyer_tags'][1] );
		$this->assertNotContains( $long, $clean['buyer_tags'] );
		$this->assertArrayNotHasKey( 'meta_purchases', Settings::clean_store( array( 'meta_purchases' => 'crm' ) ), 'Purchases to Meta is a switch of the site\'s own, not part of the settings kept with the CRM.' );
	}

	public function test_saving_sends_them_to_the_crm_and_an_unreached_crm_gets_them_later() {
		$this->connect();
		$store                 = Settings::store();
		$store['cart_minutes'] = 120;
		$this->assertTrue( Settings::save_store( $store ) );
		$this->assertSame( 120, Stub_CRM::last( 'settings' )['body']['settings']['cart_minutes'] );
		$this->assertSame( array( 'sync', 'cart_minutes', 'buyer_tags', 'cart_tags', 'meta_purchases', 'form_plugins' ), array_keys( Stub_CRM::last( 'settings' )['body']['settings'] ) );

		Stub_CRM::$down = true;
		$store['cart_minutes'] = 30;
		$this->assertFalse( Settings::save_store( $store ) );
		Stub_CRM::$down = false;
		Settings::push_if_unsent();
		$this->assertSame( 30, Stub_CRM::last( 'settings' )['body']['settings']['cart_minutes'] );
		$this->assertFalse( get_option( Settings::DIRTY_OPTION ) );
	}

	public function test_a_site_that_never_saved_settings_takes_the_crms_copy() {
		$crm = array_merge( Settings::store_defaults(), array( 'cart_minutes' => 240 ) );
		Settings::reconcile( $crm );
		$this->assertSame( 240, Settings::get( 'cart_minutes' ) );
	}

	public function test_new_tag_names_are_made_in_the_workspace_and_kept_by_id() {
		$this->connect();
		$map  = Tags::resolve( array( 'Customer', 'Peony box buyer' ) );
		$refs = Tags::map_refs( array( 'Customer', 'Peony box buyer' ), $map );
		$this->assertSame( array( 'Peony box buyer' ), Stub_CRM::last( 'tags' )['body']['create'] );
		$this->assertSame( array( Stub_CRM::TAG_ID, '00000000-0000-4000-8000-000000000001' ), $refs );
		$this->assertSame( 'Peony box buyer', Tags::name_of( '00000000-0000-4000-8000-000000000001' ) );
	}

	public function test_a_tag_name_stays_a_name_when_the_crm_cannot_be_reached() {
		$this->connect();
		Stub_CRM::$down = true;
		$this->assertSame( array( 'Gifting' ), Tags::map_refs( array( 'Gifting' ), Tags::resolve( array( 'Gifting' ) ) ) );
	}

	public function test_another_meta_plugin_turns_purchases_off_once() {
		$this->connect();
		Settings::save_tools( array_merge( Settings::tools(), array( 'meta_purchases' => true ) ) );
		$this->assertSame( 'crm', Settings::for_crm()['meta_purchases'] );
		update_option( 'active_plugins', array( 'facebook-for-woocommerce/facebook-for-woocommerce.php' ) );
		Settings::follow_other_meta_plugin();
		$this->assertFalse( Settings::tool( 'meta_purchases' ) );
		$this->assertSame( 'other', Stub_CRM::last( 'settings' )['body']['settings']['meta_purchases'] );

		// The owner turns it back on: it stays.
		Settings::save_tools( array_merge( Settings::tools(), array( 'meta_purchases' => true ) ) );
		Settings::follow_other_meta_plugin();
		$this->assertTrue( Settings::tool( 'meta_purchases' ) );
	}

	public function test_screens_do_not_wait_for_an_unreachable_crm_twice_in_a_minute_but_the_sync_still_tries() {
		$this->connect();
		Stub_CRM::$down = true;
		$this->assertSame( 0, Connection::refresh( true )->status );
		$this->assertSame( 0, Connection::refresh( true )->status );
		$this->assertCount( 1, Stub_CRM::calls( 'hello' ), 'The second screen load did not wait.' );
		\AutomateNexus\CRM\Api::call( 'events', array( 'events' => array() ) );
		$this->assertCount( 1, Stub_CRM::calls( 'events' ) );

		Stub_CRM::$down = false;
		delete_transient( \AutomateNexus\CRM\Api::UNREACHABLE );
		$this->assertTrue( Connection::refresh( true )->ok() );
	}

	public function test_hello_from_a_settings_screen_is_kept_ten_minutes() {
		$this->connect();
		$this->assertNull( Connection::refresh() );
		update_option( Connection::REMOTE_OPTION, array_merge( Connection::remote(), array( 'checked_at' => time() - 601 ) ) );
		$this->assertNotNull( Connection::refresh() );
		$this->assertCount( 1, Stub_CRM::calls( 'hello' ) );
	}
}
