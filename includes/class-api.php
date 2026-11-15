<?php
/**
 * Calls to the CRM (POST {APP}/functions/v1/wordpress-site, see docs/crm-contract.md).
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The CRM's wordpress-site function.
 */
final class Api {

	const TIMEOUT = 15;

	/** What a screen reads (not the sync): after no answer, these wait a minute before asking again. */
	const READS = array( 'hello', 'forms', 'booking_pages', 'tags' );

	/** What a copy of the connected site may still ask (it changes nothing in the CRM). */
	const COPY_MAY = array( 'forms', 'booking_pages', 'tags' );

	const UNREACHABLE = 'ancrm_crm_unreachable';

	/**
	 * Why a copy of the connected site sends nothing.
	 *
	 * @return string
	 */
	public static function copy_message() {
		return sprintf(
			/* translators: 1: this site's address now, 2: the address it was connected at. */
			__( 'Nothing is sent: this site is at %1$s, but it was connected at %2$s. Say whether the site moved or is a copy.', 'automatenexus-crm' ),
			Connection::bare_host( Connection::own_url() ),
			Connection::bare_host( Connection::moved_from() )
		);
	}

	/**
	 * Calls one action.
	 *
	 * Every answer but exchange's says whether the site is still connected:
	 * 401 key_invalid marks it disconnected, 402 plan_inactive pauses the sync
	 * and a working call ends a pause. A call made with a key of its own (a
	 * pasted key being tried) changes nothing.
	 *
	 * @param string      $action The action (hello, events, …).
	 * @param array       $body   What goes with it.
	 * @param string|null $key    The site key to use; null for the saved one; '' for none (exchange).
	 * @return Api_Response
	 */
	public static function call( $action, array $body = array(), $key = null ) {
		$own_key = null !== $key;
		if ( null === $key ) {
			$key = Connection::key();
			if ( '' === $key ) {
				return new Api_Response( 401, array(), 'key_invalid', __( 'This site is not connected to AutomateNexus CRM.', 'automatenexus-crm' ) );
			}
		}

		// A copy of the connected site (a staging site) reads the forms and booking pages for its
		// editor, and sends nothing until the owner says whether the site moved or is a copy.
		if ( ! $own_key && Connection::is_copy() && ! in_array( $action, self::COPY_MAY, true ) ) {
			return new Api_Response( 409, array(), 'site_copy', self::copy_message() );
		}

		if ( in_array( $action, self::READS, true ) && ! $own_key ) {
			$unreachable = get_transient( self::UNREACHABLE );
			if ( is_string( $unreachable ) && '' !== $unreachable ) {
				return new Api_Response( 0, array(), 'network', $unreachable );
			}
		}

		$headers = array(
			'Content-Type'   => 'application/json',
			'Accept'         => 'application/json',
			'X-ANCRM-Plugin' => ANCRM_VERSION,
		);
		if ( '' !== $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}

		$raw = wp_remote_post(
			Endpoints::site_function(),
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => wp_json_encode( array_merge( array( 'action' => $action ), $body ) ),
				'data_format' => 'body',
			)
		);

		$response = self::read( $raw );
		if ( 0 === $response->status ) {
			// A screen that loads in the next minute does not wait for the CRM again.
			set_transient( self::UNREACHABLE, $response->message, MINUTE_IN_SECONDS );
		} elseif ( $response->status < 500 ) {
			delete_transient( self::UNREACHABLE );
		}

		if ( 'exchange' !== $action && ! $own_key ) {
			Connection::note_answer( $response );
		}

		/**
		 * Fires after each call to the CRM.
		 *
		 * @param string       $action   The action.
		 * @param Api_Response $response The answer.
		 */
		do_action( 'ancrm_api_response', $action, $response );

		return $response;
	}

	/**
	 * The answer of a request.
	 *
	 * @param array|\WP_Error $raw What wp_remote_post() returned.
	 * @return Api_Response
	 */
	private static function read( $raw ) {
		if ( is_wp_error( $raw ) ) {
			return new Api_Response(
				0,
				array(),
				'network',
				/* translators: %s: the error from the site's server, such as "Connection timed out". */
				sprintf( __( 'The CRM could not be reached (%s).', 'automatenexus-crm' ), $raw->get_error_message() )
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $raw );
		$data   = json_decode( (string) wp_remote_retrieve_body( $raw ), true );
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		$retry_after = (int) wp_remote_retrieve_header( $raw, 'retry-after' );

		if ( 200 === $status && ! empty( $data['ok'] ) ) {
			return new Api_Response( $status, $data );
		}

		$code    = isset( $data['error']['code'] ) && is_string( $data['error']['code'] ) ? $data['error']['code'] : '';
		$message = isset( $data['error']['message'] ) && is_string( $data['error']['message'] ) ? $data['error']['message'] : '';
		if ( '' === $code ) {
			$code = $status >= 500 ? 'server' : 'unexpected';
		}
		if ( '' === $message ) {
			$message = $status >= 500
				/* translators: %d: an HTTP status such as 503. */
				? sprintf( __( 'The CRM had a problem (%d). It will be tried again.', 'automatenexus-crm' ), $status )
				/* translators: %d: an HTTP status such as 404. */
				: sprintf( __( 'The CRM gave an answer this plugin did not expect (%d).', 'automatenexus-crm' ), $status );
		}

		return new Api_Response( $status, $data, $code, $message, $retry_after );
	}
}
