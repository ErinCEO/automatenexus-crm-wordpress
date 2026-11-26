<?php
/**
 * This site's connection to the CRM: its key, what the CRM last said about it
 * (hello), and whether it is working, paused or disconnected.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The connection.
 */
final class Connection {

	const KEY_OPTION    = 'ancrm_key';
	const REMOTE_OPTION = 'ancrm_remote';
	const STATUS_OPTION = 'ancrm_status';
	const LAST_OPTION   = 'ancrm_last_connection';
	const SINCE_OPTION  = 'ancrm_connected_since';
	const MOVED_OPTION  = 'ancrm_moved_to';

	const KEY_PATTERN = '/^ans_[0-9a-f]{48}$/';

	/** How long what hello said is used before it is asked again on a settings screen. */
	const HELLO_FRESH = 600;

	/**
	 * The site key, '' when there is none.
	 *
	 * @return string
	 */
	public static function key() {
		$key = get_option( self::KEY_OPTION, '' );
		return is_string( $key ) && preg_match( self::KEY_PATTERN, $key ) ? $key : '';
	}

	/**
	 * Whether this site has a key the CRM has not refused.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return '' !== self::key() && 'disconnected' !== self::state();
	}

	/**
	 * Whether the sync is paused because the CRM account has no active plan.
	 *
	 * @return bool
	 */
	public static function is_paused() {
		return 'paused' === self::state();
	}

	/**
	 * The connection's state: ok, paused (402) or disconnected (401).
	 *
	 * @return string
	 */
	public static function state() {
		$status = self::status();
		return in_array( $status['state'], array( 'ok', 'paused', 'disconnected' ), true ) ? $status['state'] : 'ok';
	}

	/**
	 * The stored status.
	 *
	 * @return array{state:string,message:string,since:int,retry_at:int}
	 */
	public static function status() {
		$status = get_option( self::STATUS_OPTION, array() );
		$status = is_array( $status ) ? $status : array();
		return array(
			'state'    => isset( $status['state'] ) ? (string) $status['state'] : 'ok',
			'message'  => isset( $status['message'] ) ? (string) $status['message'] : '',
			'since'    => isset( $status['since'] ) ? (int) $status['since'] : 0,
			'retry_at' => isset( $status['retry_at'] ) ? (int) $status['retry_at'] : 0,
		);
	}

	/**
	 * Sets the state.
	 *
	 * @param string $state    ok, paused or disconnected.
	 * @param string $message  The CRM's sentence.
	 * @param int    $retry_at When a paused sync tries again.
	 * @return void
	 */
	public static function set_state( $state, $message = '', $retry_at = 0 ) {
		$current = self::status();
		$since   = $current['state'] === $state && $current['since'] ? $current['since'] : time();
		update_option(
			self::STATUS_OPTION,
			array(
				'state'    => $state,
				'message'  => $message,
				'since'    => $since,
				'retry_at' => (int) $retry_at,
			)
		);
	}

	/**
	 * What an answer says about the connection.
	 *
	 * @param Api_Response $response The CRM's answer.
	 * @return void
	 */
	public static function note_answer( Api_Response $response ) {
		if ( 401 === $response->status ) {
			// Only the CRM saying the key no longer works disconnects the site; any other 401 (a
			// gateway in front of the CRM) is a problem to try again, not a disconnection.
			if ( 'key_invalid' !== $response->code ) {
				return;
			}
			if ( 'disconnected' !== self::state() ) {
				self::set_state( 'disconnected', __( 'This site was disconnected in the CRM. Connect again.', 'automatenexus-crm' ) );
				Scheduler::unschedule_sending();
			}
			return;
		}
		if ( 402 === $response->status ) {
			self::set_state( 'paused', $response->message, time() + HOUR_IN_SECONDS );
			return;
		}
		if ( $response->ok() && 'ok' !== self::state() ) {
			if ( 'paused' === self::state() ) {
				// The plan is back: what waited through the pause gets its day again.
				Queue::extend_deadlines();
			}
			self::set_state( 'ok' );
		}
	}

	/**
	 * Saves a new key and what the CRM said of the connection.
	 *
	 * @param string $key        The site key.
	 * @param array  $connection The CRM's Connection.
	 * @return void
	 */
	public static function save_key( $key, array $connection = array() ) {
		update_option( self::KEY_OPTION, $key, false );
		update_option( self::SINCE_OPTION, time(), false );
		delete_option( self::MOVED_OPTION );
		self::set_state( 'ok' );
		if ( $connection ) {
			$remote               = self::remote();
			$remote['connection'] = self::clean_connection( $connection );
			update_option( self::REMOTE_OPTION, $remote );
		}
	}

	/**
	 * Forgets the key and everything the CRM said (the settings stay, for the next connection).
	 *
	 * @return void
	 */
	public static function forget() {
		$connection = self::connection();
		if ( ! empty( $connection['organization_id'] ) ) {
			update_option( self::LAST_OPTION, self::place( $connection ), false );
		}
		delete_option( self::KEY_OPTION );
		delete_option( self::REMOTE_OPTION );
		delete_option( self::STATUS_OPTION );
		delete_option( self::SINCE_OPTION );
		delete_option( self::MOVED_OPTION );
		Cache::flush();
	}

	/**
	 * When this site was connected (a Unix time), 0 when it is not known.
	 *
	 * @return int
	 */
	public static function connected_since() {
		$since = (int) get_option( self::SINCE_OPTION, 0 );
		if ( $since > 0 ) {
			return $since;
		}
		$connection = self::connection();
		$at         = ! empty( $connection['connected_at'] ) ? strtotime( (string) $connection['connected_at'] ) : false;
		return $at ? (int) $at : 0;
	}

	/**
	 * A site's host as the CRM compares it: lower case, without "www.".
	 *
	 * @param string $url An address.
	 * @return string
	 */
	public static function bare_host( $url ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * The address the site was connected at, when this site's address is now another one; '' when they match.
	 *
	 * @return string
	 */
	public static function moved_from() {
		if ( '' === self::key() ) {
			return '';
		}
		$connection = self::connection();
		$then       = isset( $connection['site_url'] ) ? (string) $connection['site_url'] : '';
		$then_host  = self::bare_host( $then );
		if ( '' === $then_host || self::bare_host( self::own_url() ) === $then_host ) {
			return '';
		}
		return $then;
	}

	/**
	 * Whether this site's address is not the one it was connected at and nobody has said the site
	 * moved: it may be a copy (a staging site) of the connected site, which must not send its
	 * orders and entries to the live site's connection, nor disconnect it.
	 *
	 * @return bool
	 */
	public static function is_copy() {
		return '' !== self::moved_from() && self::bare_host( self::own_url() ) !== (string) get_option( self::MOVED_OPTION, '' );
	}

	/**
	 * The owner said the site moved to its address now: the CRM is told (hello with moved).
	 *
	 * @return void
	 */
	public static function confirm_moved() {
		update_option( self::MOVED_OPTION, self::bare_host( self::own_url() ), false );
	}

	/**
	 * This site's address as saved in its settings (WP_HOME when set), not one a language plugin
	 * gives for the page being shown: what the copy check compares.
	 *
	 * @return string
	 */
	public static function own_url() {
		return (string) get_option( 'home' );
	}

	/**
	 * What hello sends: this site, and that it moved when the owner said so and the CRM has the old address.
	 *
	 * @return array
	 */
	public static function hello_body() {
		$body = array( 'site' => self::site_info() );
		if ( '' !== self::moved_from() && ! self::is_copy() ) {
			$body['moved'] = true;
		}
		return $body;
	}

	/**
	 * What the CRM last said (hello).
	 *
	 * @return array{connection:array,messenger:array,pixel:array,checked_at:int}
	 */
	public static function remote() {
		$remote = get_option( self::REMOTE_OPTION, array() );
		$remote = is_array( $remote ) ? $remote : array();
		return array(
			'connection' => isset( $remote['connection'] ) && is_array( $remote['connection'] ) ? $remote['connection'] : array(),
			'messenger'  => isset( $remote['messenger'] ) && is_array( $remote['messenger'] ) ? $remote['messenger'] : array(
				'key'     => '',
				'enabled' => false,
			),
			'pixel'      => isset( $remote['pixel'] ) && is_array( $remote['pixel'] ) ? $remote['pixel'] : array(
				'pixel_id'      => '',
				'ask_in_europe' => false,
			),
			'checked_at' => isset( $remote['checked_at'] ) ? (int) $remote['checked_at'] : 0,
		);
	}

	/**
	 * The CRM's Connection: organization, workspace, who connected it and when.
	 *
	 * @return array
	 */
	public static function connection() {
		return self::remote()['connection'];
	}

	/**
	 * The site chat's key and whether the chat is on in the CRM.
	 *
	 * @return array{key:string,enabled:bool}
	 */
	public static function messenger() {
		$messenger = self::remote()['messenger'];
		return array(
			'key'     => isset( $messenger['key'] ) && is_string( $messenger['key'] ) ? $messenger['key'] : '',
			'enabled' => ! empty( $messenger['enabled'] ),
		);
	}

	/**
	 * The workspace's Meta pixel.
	 *
	 * @return array{pixel_id:string,ask_in_europe:bool}
	 */
	public static function pixel() {
		$pixel = self::remote()['pixel'];
		return array(
			'pixel_id'      => isset( $pixel['pixel_id'] ) && is_string( $pixel['pixel_id'] ) ? $pixel['pixel_id'] : '',
			'ask_in_europe' => ! empty( $pixel['ask_in_europe'] ),
		);
	}

	/**
	 * "Bloom & Stem · Main workspace", or the account's name alone.
	 *
	 * @param bool $long Whether to say "workspace" after its name.
	 * @return string
	 */
	public static function label( $long = true ) {
		$connection = self::connection();
		$org        = isset( $connection['organization_name'] ) ? (string) $connection['organization_name'] : '';
		$workspace  = isset( $connection['workspace_name'] ) ? (string) $connection['workspace_name'] : '';
		if ( '' === $workspace ) {
			return $org;
		}
		/* translators: %s: a workspace's name, such as "Main". */
		$workspace = $long ? sprintf( __( '%s workspace', 'automatenexus-crm' ), $workspace ) : $workspace;
		return '' === $org ? $workspace : $org . ' · ' . $workspace;
	}

	/**
	 * Asks the CRM about this site (hello) unless it was asked within ten minutes.
	 *
	 * @param bool $force Whether to ask now whatever was asked before.
	 * @return Api_Response|null The answer, or null when nothing was asked.
	 */
	public static function refresh( $force = false ) {
		if ( '' === self::key() ) {
			return null;
		}
		if ( ! $force && time() - self::remote()['checked_at'] < self::HELLO_FRESH ) {
			return null;
		}
		$response = Api::call( 'hello', self::hello_body() );
		if ( $response->ok() ) {
			self::save_hello( $response->data );
		}
		return $response;
	}

	/**
	 * Keeps what hello answered.
	 *
	 * @param array $data The answer.
	 * @return void
	 */
	public static function save_hello( array $data ) {
		$remote = self::remote();
		if ( isset( $data['connection'] ) && is_array( $data['connection'] ) ) {
			$remote['connection'] = self::clean_connection( $data['connection'] );
		}
		if ( isset( $data['messenger'] ) && is_array( $data['messenger'] ) ) {
			$remote['messenger'] = array(
				'key'     => isset( $data['messenger']['key'] ) && is_string( $data['messenger']['key'] ) ? sanitize_text_field( $data['messenger']['key'] ) : '',
				'enabled' => ! empty( $data['messenger']['enabled'] ),
			);
		}
		if ( isset( $data['pixel'] ) && is_array( $data['pixel'] ) ) {
			$pixel_id        = isset( $data['pixel']['pixel_id'] ) && is_string( $data['pixel']['pixel_id'] ) ? $data['pixel']['pixel_id'] : '';
			$remote['pixel'] = array(
				'pixel_id'      => preg_match( '/^\d{5,25}$/', $pixel_id ) ? $pixel_id : '',
				'ask_in_europe' => ! empty( $data['pixel']['ask_in_europe'] ),
			);
		}
		$remote['checked_at'] = time();
		update_option( self::REMOTE_OPTION, $remote );

		if ( isset( $data['settings'] ) && is_array( $data['settings'] ) ) {
			Settings::reconcile( $data['settings'] );
		}
	}

	/**
	 * What hello tells the CRM about this site.
	 *
	 * @return array
	 */
	public static function site_info() {
		return array(
			'url'            => home_url(),
			'name'           => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_VERSION,
			'plugin_version' => ANCRM_VERSION,
			'woo_version'    => defined( 'WC_VERSION' ) ? WC_VERSION : null,
		);
	}

	/**
	 * Where a connection sends: its organization and workspace.
	 *
	 * @param array $connection A Connection.
	 * @return array{organization_id:string,workspace_id:string}
	 */
	public static function place( array $connection ) {
		return array(
			'organization_id' => isset( $connection['organization_id'] ) && is_scalar( $connection['organization_id'] ) ? (string) $connection['organization_id'] : '',
			'workspace_id'    => isset( $connection['workspace_id'] ) && is_scalar( $connection['workspace_id'] ) ? (string) $connection['workspace_id'] : '',
		);
	}

	/**
	 * Whether two connections send to the same workspace of the same organization.
	 *
	 * @param array $a A Connection (or a place).
	 * @param array $b Another.
	 * @return bool
	 */
	public static function same_place( array $a, array $b ) {
		$a = self::place( $a );
		$b = self::place( $b );
		return '' !== $a['organization_id'] && $a['organization_id'] === $b['organization_id'] && $a['workspace_id'] === $b['workspace_id'];
	}

	/**
	 * The organization and workspace of the connection before this one.
	 *
	 * @return array{organization_id:string,workspace_id:string}
	 */
	public static function last() {
		$last = get_option( self::LAST_OPTION, array() );
		return array(
			'organization_id' => is_array( $last ) && isset( $last['organization_id'] ) ? (string) $last['organization_id'] : '',
			'workspace_id'    => is_array( $last ) && isset( $last['workspace_id'] ) ? (string) $last['workspace_id'] : '',
		);
	}

	/**
	 * A Connection as it is kept: the contract's fields, as text.
	 *
	 * @param array $connection The CRM's Connection.
	 * @return array
	 */
	private static function clean_connection( array $connection ) {
		$out = array();
		foreach ( array( 'id', 'organization_id', 'organization_name', 'workspace_id', 'workspace_name', 'site_url', 'connected_by_name', 'connected_at' ) as $field ) {
			$out[ $field ] = isset( $connection[ $field ] ) && is_scalar( $connection[ $field ] ) ? sanitize_text_field( (string) $connection[ $field ] ) : '';
		}
		return $out;
	}
}
