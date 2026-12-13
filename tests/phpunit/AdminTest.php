<?php
/**
 * The plugin's screens draw in each state (not connected, connected, paused,
 * disconnected in the CRM), the forms they post save, the notice after
 * activation, and the uninstaller.
 *
 * @package AutomateNexus\CRM\Tests
 */

namespace AutomateNexus\CRM\Tests;

use AutomateNexus\CRM\Admin;
use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Installer;
use AutomateNexus\CRM\Notices;
use AutomateNexus\CRM\Queue;
use AutomateNexus\CRM\Settings;
use AutomateNexus\CRM\Uninstaller;

/**
 * Screens.
 */
final class AdminTest extends Test_Case {

	/**
	 * A screen's markup.
	 *
	 * @param string $tab overview, store or tools.
	 * @return string
	 */
	private function screen( $tab ) {
		ob_start();
		call_user_func( array( Admin::class, 'render_' . $tab ) );
		return (string) ob_get_clean();
	}

	public function test_before_connecting_every_screen_offers_connect() {
		foreach ( array( 'overview', 'store', 'tools' ) as $tab ) {
			$html = $this->screen( $tab );
			$this->assertStringContainsString( 'Not connected', $html );
			$this->assertStringContainsString( 'Connect to AutomateNexus CRM', $html );
			$this->assertStringContainsString( 'Paste a connection key instead', $html );
			$this->assertStringContainsString( 'https://crm.test/subscribe/starter', $html );
			$this->assertStringContainsString( 'https://automatenexuscrm.com/privacy', $html );
			$this->assertStringContainsString( 'name="_wpnonce"', $html );
		}
	}

	public function test_the_overview_shows_the_connection_and_each_part() {
		$this->connect();
		$html = $this->screen( 'overview' );
		$this->assertStringContainsString( 'Bloom &amp; Stem · Main workspace', $html );
		$this->assertStringContainsString( 'Connected by Ana Silva on 24 October', $html );
		$this->assertStringContainsString( '1 published', $html );
		$this->assertStringContainsString( '1 page', $html );
		$this->assertStringContainsString( '<code>[automatenexus_form id="' . Stub_CRM::FORM_ID . '"]</code>', $html );
		$this->assertStringContainsString( 'Dataset 4402…1187', $html );
		$this->assertStringContainsString( '0 orders and 0 customers in the CRM', $html );
		$this->assertStringContainsString( 'nothing waiting', $html );
		$this->assertStringContainsString( 'Disconnect', $html );
		$this->assertStringContainsString( 'nav-tab nav-tab-active" aria-current="page">Overview', $html );
	}

	public function test_the_store_screen_and_its_recent_activity() {
		$this->connect();
		Queue::add(
			array(
				'id'   => 'order:1042:t:abcd1234',
				'type' => 'order',
				'data' => array(),
			),
			array(
				'object_key' => 'order:1042',
				'label'      => 'order_paid',
				'summary'    => array(
					'number'   => '1042',
					'name'     => 'Maya Chen',
					'total'    => '86.00',
					'currency' => 'USD',
				),
			)
		);
		$html = $this->screen( 'store' );
		foreach ( array( 'What goes to the CRM', 'Customers, as people and accounts', 'Orders and refunds', 'Abandoned carts, counted after', 'Every buyer gets', 'Left a cart', 'Purchases to Meta', 'Past orders', 'Last 90 days', 'Recent activity', 'Order paid', '#1042 · Maya Chen · $86.00', 'Waiting to send' ) as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
	}

	public function test_the_site_tools_screen() {
		$this->connect();
		$html = $this->screen( 'tools' );
		foreach ( array( 'Site chat', 'Show the chat', 'Every page', 'Chosen pages', 'Meta pixel', 'Load the workspace&#039;s pixel on this site', 'There is no cookie plugin on this site, so it loads for every visitor.', 'Ad and visit capture', 'Other form plugins' ) as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
	}

	public function test_paused_and_disconnected_say_so_in_words() {
		$this->connect();
		Connection::set_state( 'paused', 'The CRM account this site is connected to has no active plan, so nothing is sent until it does.', time() + 3600 );
		$html = $this->screen( 'overview' );
		$this->assertStringContainsString( 'has no active plan', $html );
		$this->assertStringContainsString( 'Sync is paused and nothing is lost', $html );

		Connection::set_state( 'disconnected', 'This site was disconnected in the CRM. Connect again.' );
		$html = $this->screen( 'overview' );
		$this->assertStringContainsString( 'This site was disconnected in the CRM. Connect again.', $html );
		$this->assertStringContainsString( 'Connect to AutomateNexus CRM', $html );
	}

	public function test_saving_the_store_screen_sends_the_settings() {
		$this->connect();
		$_POST    = array(
			'sync_orders'    => '1',
			'sync_carts'     => '1',
			'cart_minutes'   => '45',
			'meta_purchases' => '1',
			'buyer_tags'     => array( Stub_CRM::TAG_ID, 'Bloom shop' ),
			'cart_tags'      => array( 'Abandoned cart' ),
			'history_range'  => '12m',
		);
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'ancrm_save_store' ) );
		$this->redirect_of( array( Admin::class, 'save_store' ) );
		$store = Settings::store();
		$this->assertFalse( $store['sync']['customers'] );
		$this->assertTrue( $store['sync']['orders'] );
		$this->assertSame( 45, $store['cart_minutes'] );
		$this->assertTrue( Settings::tool( 'meta_purchases' ) );
		$this->assertSame( 'crm', Stub_CRM::last( 'settings' )['body']['settings']['meta_purchases'] );
		$this->assertSame( array( Stub_CRM::TAG_ID, '00000000-0000-4000-8000-000000000001' ), $store['buyer_tags'] );
		$this->assertSame( '12m', \AutomateNexus\CRM\Woo\History::range() );
		$this->assertSame( 45, Stub_CRM::last( 'settings' )['body']['settings']['cart_minutes'] );
	}

	public function test_purchases_to_meta_is_off_on_the_store_screen_until_ticked_and_off_again_when_not() {
		$this->connect();
		$html = $this->screen( 'store' );
		$this->assertMatchesRegularExpression( '/<input type="checkbox" role="switch" name="meta_purchases" value="1"\s*>/', $html );
		$this->assertStringContainsString( 'Off, nothing of an order goes to Meta.', $html );
		Settings::save_tools( array_merge( Settings::tools(), array( 'meta_purchases' => true, 'meta_leads' => true ) ) );
		$this->assertMatchesRegularExpression( '/name="meta_purchases" value="1"\s+checked=/', $this->screen( 'store' ) );

		$_POST    = array( 'sync_orders' => '1' );
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'ancrm_save_store' ) );
		$this->redirect_of( array( Admin::class, 'save_store' ) );
		$this->assertFalse( Settings::tool( 'meta_purchases' ) );
		$this->assertTrue( Settings::tool( 'meta_leads' ), 'The other screen\'s switch stays.' );
		$this->assertSame( 'other', Stub_CRM::last( 'settings' )['body']['settings']['meta_purchases'] );
	}

	public function test_the_meta_boxes_say_what_is_missing_and_where_to_get_it() {
		$this->connect();
		$remote                      = Connection::remote();
		$remote['pixel']['pixel_id'] = '';
		update_option( Connection::REMOTE_OPTION, $remote );
		foreach ( array( 'overview', 'store', 'tools' ) as $tab ) {
			$html = $this->screen( $tab );
			$this->assertStringContainsString( 'https://crm.test/settings/integrations/meta-conversions', $html, $tab );
			$this->assertStringContainsString( 'Connect Meta in the CRM', $html, $tab );
		}
		$this->assertStringContainsString( 'Meta is not connected in the CRM yet, so nothing goes until it is.', $this->screen( 'store' ) );

		$this->connect();
		update_option( 'active_plugins', array( 'cookie-law-info/cookie-law-info.php' ) );
		$store = $this->screen( 'store' );
		$this->assertStringContainsString( 'CookieYes is on this site, but its answers cannot be read, so no purchase goes to Meta.', $store );
		$this->assertStringContainsString( 'plugin-install.php?s=wp-consent-api', $store );
		$this->assertStringContainsString( 'Add WP Consent API', $this->screen( 'tools' ) );
	}

	public function test_saving_site_tools() {
		$this->connect();
		Settings::save_tools( array_merge( Settings::tools(), array( 'meta_purchases' => true ) ) );
		$_POST    = array(
			'chat'        => '1',
			'chat_where'  => 'pages',
			'chat_pages'  => array( '12', 'x' ),
			'capture'     => '1',
			'meta_leads'  => '1',
			'forms_shown' => array( 'cf7:1', 'cf7:2' ),
			'forms_on'    => array( 'cf7:1' ),
		);
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'ancrm_save_tools' ) );
		$this->redirect_of( array( Admin::class, 'save_tools' ) );
		$tools = Settings::tools();
		$this->assertTrue( $tools['chat'] );
		$this->assertSame( 'pages', $tools['chat_where'] );
		$this->assertSame( array( 12 ), $tools['chat_pages'] );
		$this->assertFalse( $tools['pixel'] );
		$this->assertTrue( $tools['meta_leads'] );
		$this->assertTrue( $tools['meta_purchases'], 'The store screen\'s switch stays.' );
		$this->assertSame( array( 'cf7:2' ), $tools['forms_off'] );
	}

	public function test_a_shop_manager_cannot_save_site_tools() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'ancrm_save_tools' ) );
		$this->expectException( \WPDieException::class );
		Admin::save_tools();
	}

	public function test_the_connect_notice_shows_after_activation_until_connected_or_closed() {
		update_option( Installer::NOTICE_OPTION, 1 );
		set_current_screen( 'dashboard' );
		ob_start();
		Notices::connect_notice();
		$this->assertStringContainsString( 'Connect your CRM', (string) ob_get_clean() );

		update_user_meta( $this->admin_id, Notices::DISMISSED, 1 );
		ob_start();
		Notices::connect_notice();
		$this->assertSame( '', (string) ob_get_clean() );

		delete_user_meta( $this->admin_id, Notices::DISMISSED );
		$this->connect();
		ob_start();
		Notices::connect_notice();
		$this->assertSame( '', (string) ob_get_clean() );
		set_current_screen( 'front' );
	}

	public function test_uninstalling_tells_the_crm_and_removes_everything() {
		global $wpdb;
		$this->connect();
		Settings::save_store( Settings::store() );
		set_transient( 'ancrm_list_forms', array(), 60 );
		$product = self::factory()->post->create( array( 'post_type' => 'product' ) );
		update_post_meta( $product, '_ancrm_tag_ids', array( Stub_CRM::TAG_ID ) );
		update_user_meta( $this->admin_id, 'ancrm_connect_notice_dismissed', 1 );

		$queries = array();
		$record  = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $record, 1 );
		Uninstaller::run_site();
		remove_filter( 'query', $record, 1 );

		$this->assertSame( 'Bearer ' . Stub_CRM::KEY, Stub_CRM::last( 'disconnect' )['headers']['Authorization'] );
		$this->assertNotEmpty( preg_grep( '/^DROP TABLE IF EXISTS `' . $wpdb->prefix . 'ancrm_events`$/', $queries ) );
		$this->assertNotEmpty( preg_grep( '/^DROP TABLE IF EXISTS `' . $wpdb->prefix . 'ancrm_carts`$/', $queries ) );
		wp_cache_flush();
		$this->assertFalse( get_option( 'ancrm_key' ) );
		$this->assertFalse( get_option( 'ancrm_settings' ) );
		$this->assertFalse( get_transient( 'ancrm_list_forms' ) );
		$this->assertSame( '', get_post_meta( $product, '_ancrm_tag_ids', true ) );
		$this->assertSame( '', get_user_meta( $this->admin_id, 'ancrm_connect_notice_dismissed', true ) );
	}

	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}
}
