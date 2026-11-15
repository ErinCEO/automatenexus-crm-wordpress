<?php
/**
 * What every test of the plugin starts from: a store owner signed in, the
 * plugin not connected, an empty queue, and the stub CRM answering.
 *
 * @package AutomateNexus\CRM\Tests
 */

namespace AutomateNexus\CRM\Tests;

use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Installer;

/**
 * A redirect the code under test made (it would exit right after).
 */
final class Redirected extends \Exception {

	/**
	 * Where to.
	 *
	 * @var string
	 */
	public $location;

	/**
	 * A redirect.
	 *
	 * @param string $location Where to.
	 */
	public function __construct( $location ) {
		parent::__construct( 'Redirected to ' . $location );
		$this->location = $location;
	}
}

/**
 * The tests' base.
 */
abstract class Test_Case extends \WP_UnitTestCase {

	/**
	 * The signed-in administrator.
	 *
	 * @var int
	 */
	protected $admin_id = 0;

	/**
	 * A clean start.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		// Changes noted by an earlier test (its orders are gone with its transaction).
		\AutomateNexus\CRM\Woo\Orders::flush();
		\AutomateNexus\CRM\Woo\Customers::flush();
		Stub_CRM::reset();
		Stub_CRM::install();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'DELETE FROM ' . Installer::events_table() );
		$wpdb->query( 'DELETE FROM ' . Installer::carts_table() );
		// phpcs:enable
		foreach ( array( 'ancrm_key', 'ancrm_remote', 'ancrm_status', 'ancrm_settings', 'ancrm_tools', 'ancrm_settings_unsent', 'ancrm_history', 'ancrm_history_done_for', 'ancrm_counts', 'ancrm_meta_auto', 'ancrm_send_lock', 'ancrm_last_connection', 'ancrm_connected_since', 'ancrm_moved_to', 'active_plugins' ) as $option ) {
			delete_option( $option );
		}
		\AutomateNexus\CRM\Cache::flush();
		delete_transient( \AutomateNexus\CRM\Api::UNREACHABLE );
		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ), 9999 );
	}

	/**
	 * Undoes the hooks of set_up.
	 *
	 * @return void
	 */
	public function tear_down() {
		remove_filter( 'wp_redirect', array( $this, 'catch_redirect' ), 9999 );
		remove_filter( 'pre_http_request', array( Stub_CRM::class, 'intercept' ), 10 );
		parent::tear_down();
	}

	/**
	 * Stops at a redirect.
	 *
	 * @param string $location Where to.
	 * @return void
	 * @throws Redirected Always.
	 */
	public function catch_redirect( $location ) {
		throw new Redirected( $location );
	}

	/**
	 * Runs code that ends in a redirect and returns where it went.
	 *
	 * @param callable $code The code.
	 * @return string
	 */
	protected function redirect_of( callable $code ) {
		try {
			$code();
		} catch ( Redirected $redirect ) {
			return $redirect->location;
		}
		$this->fail( 'Expected a redirect.' );
		return '';
	}

	/**
	 * Connects the site as the CRM would (the key and hello's answer).
	 *
	 * @return void
	 */
	protected function connect() {
		Connection::save_key( Stub_CRM::KEY, Stub_CRM::connection() );
		Connection::refresh( true );
		Stub_CRM::reset();
	}

	/**
	 * The events sent to the CRM, oldest first.
	 *
	 * @param string $type Only of this type ('' for all).
	 * @return array[]
	 */
	protected function sent_events( $type = '' ) {
		$events = array();
		foreach ( Stub_CRM::calls( 'events' ) as $call ) {
			foreach ( $call['body']['events'] as $event ) {
				if ( '' === $type || $event['type'] === $type ) {
					$events[] = $event;
				}
			}
		}
		return $events;
	}

	/**
	 * The rows of the queue, oldest first.
	 *
	 * @return object[]
	 */
	protected function queue_rows() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_results( 'SELECT * FROM ' . Installer::events_table() . ' ORDER BY id ASC' );
	}

	/**
	 * Makes the queue's rows due now (as if the wait had passed).
	 *
	 * @return void
	 */
	protected function make_due() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Installer::events_table() . " SET next_attempt_at = %s WHERE status = 'queued'", gmdate( 'Y-m-d H:i:s', time() - 1 ) ) );
	}

	/**
	 * The keys of an array, sorted, for comparing shapes.
	 *
	 * @param array $data The array.
	 * @return string[]
	 */
	protected static function keys( array $data ) {
		$keys = array_keys( $data );
		sort( $keys );
		return $keys;
	}
}
