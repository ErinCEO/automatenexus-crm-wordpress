<?php
/**
 * Connecting the site (docs/crm-contract.md, "Connecting"):
 *
 * 1. "Connect to AutomateNexus CRM" makes a state and a PKCE verifier, keeps
 *    them ten minutes for the person who pressed it, and sends their browser
 *    to {APP}/connect/wordpress with the verifier's challenge.
 * 2. They choose the account and workspace in the CRM and come back here with
 *    ancrm_code and the state (or ancrm_error=declined).
 * 3. The plugin checks the state, swaps the code and verifier for the site's
 *    key (exchange), and says hello.
 *
 * Or a key made in the CRM is pasted, and hello says whether it works.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The Connect flow.
 */
final class Connect {

	const STATE_TTL = 600;

	const VERIFIER_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';

	/**
	 * Hooks the Connect, key and Disconnect forms and the way back from the CRM.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_post_ancrm_connect', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_ancrm_paste_key', array( __CLASS__, 'paste_key' ) );
		add_action( 'admin_post_ancrm_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_finish' ) );
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_app_host' ) );
	}

	/**
	 * The app's host is a place wp_safe_redirect() may send the site owner.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public static function allow_app_host( $hosts ) {
		$host = Endpoints::app_host();
		if ( '' !== $host ) {
			$hosts[] = $host;
		}
		return $hosts;
	}

	/**
	 * Where the CRM sends the person back to.
	 *
	 * @return string
	 */
	public static function return_url() {
		return admin_url( 'admin.php?page=' . Admin::SLUG );
	}

	/**
	 * Step 1: off to the CRM.
	 *
	 * @return void
	 */
	public static function start() {
		Admin::check( 'ancrm_connect' );

		$state    = self::make_state();
		$verifier = self::make_verifier();
		set_transient(
			'ancrm_connect_' . $state,
			array(
				'user_id'  => get_current_user_id(),
				'verifier' => $verifier,
			),
			self::STATE_TTL
		);

		wp_safe_redirect( self::connect_url( $state, self::challenge( $verifier ) ) );
		exit;
	}

	/**
	 * The CRM's Connect page for this site.
	 *
	 * @param string $state     The state.
	 * @param string $challenge The verifier's challenge.
	 * @return string
	 */
	public static function connect_url( $state, $challenge ) {
		$params = array(
			'site'      => home_url(),
			'name'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'return'    => self::return_url(),
			'state'     => $state,
			'challenge' => $challenge,
			'woo'       => class_exists( 'WooCommerce' ) ? '1' : '0',
			'v'         => ANCRM_VERSION,
		);
		return Endpoints::page( '/connect/wordpress' ) . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Step 3, when the CRM has sent the person back to the plugin's page.
	 *
	 * @return void
	 */
	public static function maybe_finish() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the CRM's return is checked against the state this site made (a one-time value kept for this user), which is the nonce of this hand-off.
		if ( ! isset( $_GET['page'] ) || Admin::SLUG !== $_GET['page'] ) {
			return;
		}
		if ( ! isset( $_GET['ancrm_code'] ) && ! isset( $_GET['ancrm_error'] ) ) {
			return;
		}
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['ancrm_code'] ) ? sanitize_text_field( wp_unslash( $_GET['ancrm_code'] ) ) : '';
		$error = isset( $_GET['ancrm_error'] ) ? sanitize_key( wp_unslash( $_GET['ancrm_error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$kept = preg_match( '/^[A-Za-z0-9_-]{16,128}$/', $state ) ? get_transient( 'ancrm_connect_' . $state ) : false;
		if ( $kept ) {
			delete_transient( 'ancrm_connect_' . $state );
		}
		if ( ! is_array( $kept ) || get_current_user_id() !== (int) $kept['user_id'] ) {
			Admin::flash( 'error', __( 'This connection was started somewhere else or more than ten minutes ago, so it was not used. Connect again.', 'automatenexus-crm' ) );
			self::back();
		}

		if ( '' !== $error || '' === $code ) {
			Admin::flash( 'info', __( 'Nothing was connected.', 'automatenexus-crm' ) );
			self::back();
		}

		$result = self::exchange( $code, (string) $kept['verifier'] );
		if ( true !== $result ) {
			Admin::flash( 'error', $result, 'connect_again' );
			self::back();
		}

		Admin::flash(
			'success',
			sprintf(
				/* translators: %s: where the site was connected, such as "Bloom & Stem · Main workspace". */
				__( 'Connected to %s.', 'automatenexus-crm' ),
				'' !== Connection::label() ? Connection::label() : __( 'AutomateNexus CRM', 'automatenexus-crm' )
			)
		);
		self::back();
	}

	/**
	 * Swaps the CRM's one-time code and the verifier for the site's key.
	 *
	 * @param string $code     The one-time code.
	 * @param string $verifier The PKCE verifier.
	 * @return true|string True, or why it did not work.
	 */
	public static function exchange( $code, $verifier ) {
		$response = Api::call(
			'exchange',
			array(
				'code'     => $code,
				'verifier' => $verifier,
				'site_url' => home_url(),
			),
			''
		);
		if ( ! $response->ok() ) {
			return '' !== $response->message ? $response->message : __( 'The site could not be connected. Connect again.', 'automatenexus-crm' );
		}
		$key = $response->get( 'key', '' );
		if ( ! is_string( $key ) || ! preg_match( Connection::KEY_PATTERN, $key ) ) {
			return __( 'The CRM did not send a key this plugin can use. Connect again.', 'automatenexus-crm' );
		}
		$connection = $response->get( 'connection', array() );
		self::connected( $key, is_array( $connection ) ? $connection : array() );
		return true;
	}

	/**
	 * "Paste a connection key instead".
	 *
	 * @return void
	 */
	public static function paste_key() {
		Admin::check( 'ancrm_paste_key' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in Admin::check() above.
		$key = isset( $_POST['ancrm_key'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_POST['ancrm_key'] ) ) ) ) : '';
		if ( ! preg_match( Connection::KEY_PATTERN, $key ) ) {
			Admin::flash( 'error', __( 'That is not a connection key. A key starts with ans_ and is followed by 48 letters and numbers; copy it again from the CRM.', 'automatenexus-crm' ) );
			self::back();
		}
		$response = Api::call( 'hello', array( 'site' => Connection::site_info() ), $key );
		if ( ! $response->ok() ) {
			$message = 401 === $response->status
				? __( 'The CRM does not know this key, or it was disconnected. Make a new one in the CRM: Settings, Integrations, WordPress, "Connect with a key".', 'automatenexus-crm' )
				: $response->message;
			Admin::flash( 'error', $message );
			self::back();
		}
		$connection = $response->get( 'connection', array() );
		self::connected( $key, is_array( $connection ) ? $connection : array(), $response->data );
		Admin::flash(
			'success',
			sprintf(
				/* translators: %s: where the site was connected, such as "Bloom & Stem · Main workspace". */
				__( 'Connected to %s.', 'automatenexus-crm' ),
				'' !== Connection::label() ? Connection::label() : __( 'AutomateNexus CRM', 'automatenexus-crm' )
			)
		);
		self::back();
	}

	/**
	 * After a key is in hand: keep it, say hello, send the settings, start the
	 * sync and, for a store, bring in its past orders.
	 *
	 * @param string     $key        The site key.
	 * @param array      $connection The CRM's Connection.
	 * @param array|null $hello      What hello already answered, if it was asked.
	 * @return void
	 */
	public static function connected( $key, array $connection, $hello = null ) {
		$last = Connection::last();
		Connection::save_key( $key, $connection );
		delete_option( Installer::NOTICE_OPTION );

		if ( is_array( $hello ) ) {
			Connection::save_hello( $hello );
		} else {
			Connection::refresh( true );
		}
		Settings::follow_other_meta_plugin();
		Settings::push();

		// What waited from an earlier connection goes on only to the same account.
		$now = Connection::connection();
		if ( '' !== $last['organization_id'] && isset( $now['organization_id'] ) && $now['organization_id'] !== $last['organization_id'] ) {
			Queue::cancel_waiting( __( 'Not sent: the site was connected to another account.', 'automatenexus-crm' ) );
		} else {
			Queue::extend_deadlines();
		}
		delete_option( Connection::LAST_OPTION );

		Scheduler::ensure_recurring();
		Scheduler::send_at( time() );

		/**
		 * Fires when the site has been connected.
		 *
		 * @param array $connection The CRM's Connection.
		 */
		do_action( 'ancrm_connected', Connection::connection() );
	}

	/**
	 * "Disconnect": the key stops working in the CRM and here; what is in the CRM stays.
	 *
	 * @return void
	 */
	public static function disconnect() {
		Admin::check( 'ancrm_disconnect' );
		self::disconnect_now();
		Admin::flash( 'info', __( 'This site is no longer connected. What it sent stays in the CRM.', 'automatenexus-crm' ) );
		self::back();
	}

	/**
	 * Disconnects (also used when the plugin is deleted).
	 *
	 * @return void
	 */
	public static function disconnect_now() {
		if ( '' !== Connection::key() ) {
			Api::call( 'disconnect' );
		}
		Queue::cancel_waiting( __( 'Not sent: the site was disconnected.', 'automatenexus-crm' ) );
		Scheduler::unschedule_sending();
		Connection::forget();
		delete_option( Connection::LAST_OPTION );

		/**
		 * Fires when the site has been disconnected.
		 */
		do_action( 'ancrm_disconnected' );
	}

	/**
	 * A random state: 32 hex characters.
	 *
	 * @return string
	 */
	public static function make_state() {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * A PKCE verifier: 64 characters of [A-Za-z0-9-._~].
	 *
	 * @return string
	 */
	public static function make_verifier() {
		$chars = self::VERIFIER_CHARS;
		$max   = strlen( $chars ) - 1;
		$out   = '';
		for ( $i = 0; $i < 64; $i++ ) {
			$out .= $chars[ random_int( 0, $max ) ];
		}
		return $out;
	}

	/**
	 * The verifier's challenge: base64url(sha256(verifier)) without padding.
	 *
	 * @param string $verifier The verifier.
	 * @return string
	 */
	public static function challenge( $verifier ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE (RFC 7636) defines the challenge as base64url of the hash.
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
	}

	/**
	 * Back to the plugin's page, without the CRM's parameters.
	 *
	 * @return void
	 */
	private static function back() {
		wp_safe_redirect( self::return_url() );
		exit;
	}
}
