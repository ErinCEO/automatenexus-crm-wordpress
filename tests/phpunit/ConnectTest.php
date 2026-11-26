<?php
/**
 * Connecting: state and PKCE, the CRM's way back, exchange, hello, a pasted
 * key, disconnecting.
 *
 * @package AutomateNexus\CRM\Tests
 */

namespace AutomateNexus\CRM\Tests;

use AutomateNexus\CRM\Admin;
use AutomateNexus\CRM\Api;
use AutomateNexus\CRM\Connect;
use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Installer;
use AutomateNexus\CRM\Queue;
use AutomateNexus\CRM\Settings;

/**
 * Connect.
 */
final class ConnectTest extends Test_Case {

	public function test_state_verifier_and_challenge_are_as_the_contract_says() {
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', Connect::make_state() );
		$this->assertNotSame( Connect::make_state(), Connect::make_state() );
		$verifier = Connect::make_verifier();
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9._~-]{64}$/', $verifier );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', Connect::challenge( $verifier ) );
		// RFC 7636, appendix B.
		$this->assertSame( 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', Connect::challenge( 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk' ) );
	}

	public function test_connect_sends_the_browser_to_the_crm_with_a_kept_state() {
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'ancrm_connect' );
		$location             = $this->redirect_of( array( Connect::class, 'start' ) );
		unset( $_REQUEST['_wpnonce'] );

		$this->assertStringStartsWith( 'https://crm.test/connect/wordpress?', $location );
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
		$this->assertSame( array( 'site', 'name', 'return', 'state', 'challenge', 'woo', 'v' ), array_keys( $query ) );
		$this->assertSame( home_url(), $query['site'] );
		$this->assertSame( 'Bloom & Stem', $query['name'] );
		$this->assertSame( admin_url( 'admin.php?page=automatenexus-crm' ), $query['return'] );
		$this->assertSame( '1', $query['woo'] );
		$this->assertSame( ANCRM_VERSION, $query['v'] );

		$kept = get_transient( 'ancrm_connect_' . $query['state'] );
		$this->assertSame( $this->admin_id, $kept['user_id'] );
		$this->assertSame( Connect::challenge( $kept['verifier'] ), $query['challenge'] );
	}

	public function test_connect_needs_the_nonce() {
		$this->expectException( \WPDieException::class );
		Connect::start();
	}

	public function test_the_way_back_swaps_the_code_and_connects() {
		set_transient(
			'ancrm_connect_' . str_repeat( 'a', 32 ),
			array(
				'user_id'  => $this->admin_id,
				'verifier' => str_repeat( 'v', 64 ),
			),
			600
		);
		$_GET = array(
			'page'       => 'automatenexus-crm',
			'ancrm_code' => str_repeat( 'c', 64 ),
			'state'      => str_repeat( 'a', 32 ),
		);
		update_option( Installer::NOTICE_OPTION, 1 );

		$location = $this->redirect_of( array( Connect::class, 'maybe_finish' ) );

		$this->assertSame( admin_url( 'admin.php?page=automatenexus-crm' ), $location );
		$exchange = Stub_CRM::last( 'exchange' );
		$this->assertSame(
			array(
				'action'   => 'exchange',
				'code'     => str_repeat( 'c', 64 ),
				'verifier' => str_repeat( 'v', 64 ),
				'site_url' => home_url(),
			),
			$exchange['body']
		);
		$this->assertArrayNotHasKey( 'Authorization', $exchange['headers'] );
		$this->assertSame( 'https://crm.test/functions/v1/wordpress-site', $exchange['url'] );
		$this->assertSame( 15, $exchange['timeout'] );

		$this->assertSame( Stub_CRM::KEY, Connection::key() );
		$this->assertTrue( Connection::is_connected() );
		$this->assertSame( 'Bloom & Stem · Main workspace', Connection::label() );
		$this->assertFalse( get_transient( 'ancrm_connect_' . str_repeat( 'a', 32 ) ), 'The state is used once.' );
		$this->assertFalse( get_option( Installer::NOTICE_OPTION ) );

		$hello = Stub_CRM::last( 'hello' );
		$this->assertSame( 'Bearer ' . Stub_CRM::KEY, $hello['headers']['Authorization'] );
		$this->assertSame( ANCRM_VERSION, $hello['headers']['X-ANCRM-Plugin'] );
		$this->assertSame( 'application/json', $hello['headers']['Content-Type'] );
		$this->assertSame( array( 'url', 'name', 'wp_version', 'php_version', 'plugin_version', 'woo_version' ), array_keys( $hello['body']['site'] ) );
		$this->assertSame( WC_VERSION, $hello['body']['site']['woo_version'] );
		$this->assertSame( 'msg_test123', Connection::messenger()['key'] );
		$this->assertSame( '440211223344551187', Connection::pixel()['pixel_id'] );
		$this->assertNotNull( Stub_CRM::last( 'settings' ), 'The settings go to the CRM.' );

		$flash = Admin::take_flash();
		$this->assertSame( 'success', $flash['type'] );
		$this->assertSame( 'Connected to Bloom & Stem · Main workspace.', $flash['message'] );
	}

	public function test_the_key_is_not_autoloaded() {
		global $wpdb;
		Connection::save_key( Stub_CRM::KEY, Stub_CRM::connection() );
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'ancrm_key' ) );
		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}

	public function test_a_state_kept_for_someone_else_is_not_used() {
		set_transient(
			'ancrm_connect_' . str_repeat( 'b', 32 ),
			array(
				'user_id'  => $this->admin_id + 1000,
				'verifier' => str_repeat( 'v', 64 ),
			),
			600
		);
		$_GET = array(
			'page'       => 'automatenexus-crm',
			'ancrm_code' => str_repeat( 'c', 64 ),
			'state'      => str_repeat( 'b', 32 ),
		);
		$this->redirect_of( array( Connect::class, 'maybe_finish' ) );
		$this->assertNull( Stub_CRM::last( 'exchange' ) );
		$this->assertSame( '', Connection::key() );
		$this->assertSame( 'error', Admin::take_flash()['type'] );
	}

	public function test_an_unknown_state_is_not_used() {
		$_GET = array(
			'page'       => 'automatenexus-crm',
			'ancrm_code' => str_repeat( 'c', 64 ),
			'state'      => str_repeat( 'd', 32 ),
		);
		$this->redirect_of( array( Connect::class, 'maybe_finish' ) );
		$this->assertNull( Stub_CRM::last( 'exchange' ) );
		$this->assertSame( '', Connection::key() );
	}

	public function test_cancel_in_the_crm_connects_nothing() {
		set_transient(
			'ancrm_connect_' . str_repeat( 'e', 32 ),
			array(
				'user_id'  => $this->admin_id,
				'verifier' => str_repeat( 'v', 64 ),
			),
			600
		);
		$_GET = array(
			'page'        => 'automatenexus-crm',
			'ancrm_error' => 'declined',
			'state'       => str_repeat( 'e', 32 ),
		);
		$this->redirect_of( array( Connect::class, 'maybe_finish' ) );
		$this->assertNull( Stub_CRM::last( 'exchange' ) );
		$this->assertSame( 'Nothing was connected.', Admin::take_flash()['message'] );
	}

	/**
	 * The exchange's 409s.
	 *
	 * @dataProvider exchange_refusals
	 *
	 * @param string $code    The CRM's code.
	 * @param string $message Its sentence.
	 */
	public function test_a_used_or_expired_code_says_why_and_offers_connect_again( $code, $message ) {
		set_transient(
			'ancrm_connect_' . str_repeat( 'f', 32 ),
			array(
				'user_id'  => $this->admin_id,
				'verifier' => str_repeat( 'v', 64 ),
			),
			600
		);
		Stub_CRM::respond(
			'exchange',
			409,
			array(
				'ok'    => false,
				'error' => array(
					'code'    => $code,
					'message' => $message,
				),
			)
		);
		$_GET = array(
			'page'       => 'automatenexus-crm',
			'ancrm_code' => str_repeat( 'c', 64 ),
			'state'      => str_repeat( 'f', 32 ),
		);
		$this->redirect_of( array( Connect::class, 'maybe_finish' ) );
		$flash = Admin::take_flash();
		$this->assertSame( 'error', $flash['type'] );
		$this->assertSame( $message, $flash['message'] );
		$this->assertSame( 'connect_again', $flash['extra'] );
		$this->assertSame( '', Connection::key() );
	}

	/**
	 * The exchange's refusals.
	 *
	 * @return array[]
	 */
	public function exchange_refusals() {
		return array(
			array( 'code_used', 'This connection request was already used. Connect again from WordPress.' ),
			array( 'code_expired', 'This connection request has expired. Connect again from WordPress.' ),
			array( 'challenge_mismatch', 'This connection request was not started by this site. Connect again from WordPress.' ),
		);
	}

	public function test_a_pasted_key_is_checked_with_hello() {
		$_POST['ancrm_key']   = '  ' . Stub_CRM::KEY . ' ';
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'ancrm_paste_key' );
		$this->redirect_of( array( Connect::class, 'paste_key' ) );
		$this->assertSame( 'Bearer ' . Stub_CRM::KEY, Stub_CRM::last( 'hello' )['headers']['Authorization'] );
		$this->assertSame( Stub_CRM::KEY, Connection::key() );
		$this->assertSame( 'Bloom & Stem', Connection::connection()['organization_name'] );
	}

	public function test_a_pasted_key_the_crm_does_not_know_is_not_kept() {
		Stub_CRM::respond(
			'hello',
			401,
			array(
				'ok'    => false,
				'error' => array(
					'code'    => 'key_invalid',
					'message' => 'This site was disconnected in the CRM. Connect again.',
				),
			)
		);
		$_POST['ancrm_key']   = Stub_CRM::KEY;
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'ancrm_paste_key' );
		$this->redirect_of( array( Connect::class, 'paste_key' ) );
		$this->assertSame( '', Connection::key() );
		$this->assertStringContainsString( 'Connect with a key', Admin::take_flash()['message'] );
	}

	public function test_something_that_is_not_a_key_is_not_sent() {
		$_POST['ancrm_key']   = 'sk_live_123';
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'ancrm_paste_key' );
		$this->redirect_of( array( Connect::class, 'paste_key' ) );
		$this->assertSame( array(), Stub_CRM::$requests );
		$this->assertSame( '', Connection::key() );
	}

	public function test_disconnect_tells_the_crm_and_forgets_the_key_keeping_the_settings() {
		$this->connect();
		Settings::save_store( array_merge( Settings::store(), array( 'cart_minutes' => 90 ) ) );
		Queue::add(
			array(
				'id'   => 'order:1:x',
				'type' => 'order',
				'data' => array(),
			),
			array( 'object_key' => 'order:1' )
		);
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'ancrm_disconnect' );
		$this->redirect_of( array( Connect::class, 'disconnect' ) );

		$this->assertSame( 'Bearer ' . Stub_CRM::KEY, Stub_CRM::last( 'disconnect' )['headers']['Authorization'] );
		$this->assertSame( '', Connection::key() );
		$this->assertFalse( Connection::is_connected() );
		$this->assertSame( array(), Connection::connection() );
		$this->assertSame( 90, Settings::get( 'cart_minutes' ) );
		$this->assertSame( 'cancelled', $this->queue_rows()[0]->status );
	}

	public function test_only_administrators_connect() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'ancrm_connect' );
		$this->expectException( \WPDieException::class );
		Connect::start();
	}

	public function test_after_the_crm_revokes_the_key_another_account_gets_nothing_that_waited() {
		$this->connect();
		$id = Queue::add(
			array(
				'id'      => 'customer:7:1',
				'type'    => 'customer.upserted',
				'payload' => array( 'email' => 'jo@example.com' ),
			),
			array(
				'object_key' => 'customer:7',
				'label'      => 'customer_synced',
			)
		);
		Connection::set_state( 'disconnected' );

		$other                    = Connection::connection();
		$other['organization_id'] = '99999999-9999-4999-8999-999999999999';
		Connect::connected( str_replace( 'a', 'b', Connection::key() ), $other, array( 'connection' => $other ) );

		$this->assertSame( 'cancelled', Queue::find( $id )->status );
	}

	/**
	 * A change waiting to be sent, then the CRM revokes the site's key.
	 *
	 * @return int The waiting row.
	 */
	private function waiting_then_revoked() {
		$this->connect();
		$id = Queue::add(
			array(
				'id'      => 'customer:7:1',
				'type'    => 'customer.upserted',
				'payload' => array( 'email' => 'jo@example.com' ),
			),
			array(
				'object_key' => 'customer:7',
				'label'      => 'customer_synced',
			)
		);
		Connection::set_state( 'disconnected' );
		return $id;
	}

	public function test_after_the_crm_revokes_the_key_another_workspace_of_the_account_gets_nothing_that_waited() {
		$id = $this->waiting_then_revoked();

		$other                 = Connection::connection();
		$other['workspace_id'] = '88888888-8888-4888-8888-888888888888';
		Connect::connected( str_replace( 'a', 'b', Connection::key() ), $other, array( 'connection' => $other ) );

		$this->assertSame( 'cancelled', Queue::find( $id )->status );
	}

	public function test_after_the_crm_revokes_the_key_the_same_workspace_gets_what_waited() {
		$id = $this->waiting_then_revoked();

		$same = Connection::connection();
		Connect::connected( str_replace( 'a', 'b', Connection::key() ), $same, array( 'connection' => $same ) );

		$this->assertSame( 'queued', Queue::find( $id )->status );
	}

	public function test_a_place_is_its_organization_and_workspace() {
		$here = Stub_CRM::connection();
		$this->assertTrue( Connection::same_place( $here, $here ) );
		$this->assertFalse( Connection::same_place( $here, array_merge( $here, array( 'workspace_id' => '' ) ) ) );
		$this->assertFalse( Connection::same_place( $here, array_merge( $here, array( 'organization_id' => '99999999-9999-4999-8999-999999999999' ) ) ) );
		$this->assertFalse( Connection::same_place( array(), array() ), 'No organization is nowhere.' );
	}

	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * The site as connected at another address (it was copied to this one).
	 *
	 * @return void
	 */
	private function connected_elsewhere() {
		$this->connect();
		$remote                           = get_option( Connection::REMOTE_OPTION );
		$remote['connection']['site_url'] = 'https://www.bloomandstem.example';
		update_option( Connection::REMOTE_OPTION, $remote );
	}

	public function test_a_copy_of_the_site_sends_nothing_and_does_not_disconnect_the_live_one() {
		$this->connected_elsewhere();
		$this->assertTrue( Connection::is_copy() );
		Queue::add(
			array(
				'id'   => 'order:7:x',
				'type' => 'order',
				'data' => array( 'id' => 7 ),
			),
			array( 'object_key' => 'order:7' )
		);

		$events = Api::call( 'events', array( 'events' => array() ) );
		$this->assertSame( 409, $events->status );
		$this->assertSame( 'site_copy', $events->code );
		$this->assertStringContainsString( 'bloomandstem.example', $events->message );
		$this->assertCount( 0, Stub_CRM::calls( 'events' ) );
		$this->assertSame( 'ok', Api::call( 'forms' )->ok() ? 'ok' : 'not ok', 'Its editor still reads the forms.' );

		\AutomateNexus\CRM\Sender::run();
		$this->assertCount( 0, Stub_CRM::calls( 'events' ) );
		$this->assertSame( 'queued', $this->queue_rows()[0]->status, 'Kept, in case the site moved.' );

		ob_start();
		Connect::copy_notice();
		$notice = ob_get_clean();
		$this->assertStringContainsString( 'has stopped sending', $notice );
		$this->assertStringContainsString( 'ancrm_site_moved', $notice );
		$this->assertStringContainsString( 'ancrm_site_copy', $notice );

		// "This is a copy": only the copy lets go; the live site's key is not switched off.
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'ancrm_site_copy' );
		$this->redirect_of( array( Connect::class, 'site_copy' ) );
		$this->assertCount( 0, Stub_CRM::calls( 'disconnect' ) );
		$this->assertSame( '', Connection::key() );
		$this->assertSame( 'cancelled', $this->queue_rows()[0]->status );
	}

	public function test_disconnect_on_a_copy_does_not_switch_off_the_live_sites_key() {
		$this->connected_elsewhere();
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'ancrm_disconnect' );
		$this->redirect_of( array( Connect::class, 'disconnect' ) );
		$this->assertCount( 0, Stub_CRM::calls( 'disconnect' ) );
		$this->assertSame( '', Connection::key() );
	}

	public function test_a_site_that_moved_tells_the_crm_and_sends_again() {
		$this->connected_elsewhere();
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'ancrm_site_moved' );
		$this->redirect_of( array( Connect::class, 'site_moved' ) );
		$hello = Stub_CRM::last( 'hello' );
		$this->assertTrue( $hello['body']['moved'] );
		$this->assertSame( home_url(), $hello['body']['site']['url'] );
		$this->assertFalse( Connection::is_copy() );
		$this->assertSame( 200, Api::call( 'events', array( 'events' => array() ) )->status );
	}

	public function test_www_is_the_same_site() {
		$this->connect();
		$remote                           = get_option( Connection::REMOTE_OPTION );
		$host                             = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$remote['connection']['site_url'] = 'https://www.' . $host . '/';
		update_option( Connection::REMOTE_OPTION, $remote );
		$this->assertFalse( Connection::is_copy() );
		$this->assertSame( array(), Connect::split_hosts() );
	}

	public function test_a_site_whose_admin_is_on_another_host_connects_with_a_key() {
		$filter = static function ( $url ) {
			return str_replace( (string) wp_parse_url( $url, PHP_URL_HOST ), 'wp.bloomandstem.example', $url );
		};
		add_filter( 'admin_url', $filter );
		try {
			$this->assertSame( array( Connection::bare_host( home_url() ), 'wp.bloomandstem.example' ), Connect::split_hosts() );
		} finally {
			remove_filter( 'admin_url', $filter );
		}
	}

	public function test_connect_waits_an_hour_for_the_way_back() {
		$this->assertSame( HOUR_IN_SECONDS, Connect::STATE_TTL );
	}
}
