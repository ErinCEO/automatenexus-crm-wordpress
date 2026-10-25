<?php
/**
 * A stand-in for the CRM's wordpress-site function: every call the plugin
 * makes to https://crm.test is answered here (as docs/crm-contract.md says the
 * CRM answers) and kept, so a test can read exactly what was sent.
 *
 * @package AutomateNexus\CRM\Tests
 */

namespace AutomateNexus\CRM\Tests;

/**
 * The stub CRM.
 */
final class Stub_CRM {

	const KEY      = 'ans_0123456789abcdef0123456789abcdef0123456789abcdef';
	const ORG      = '7d0f8d4c-1111-4c3a-9a77-2b5f1c8e0001';
	const WORKSPACE = '7d0f8d4c-2222-4c3a-9a77-2b5f1c8e0002';
	const FORM_ID  = '5b1d0f7e-3333-4f0a-8c2d-9e8f7a6b5c4d';
	const TAG_ID   = '9a8b7c6d-4444-4e5f-8a9b-0c1d2e3f4a5b';

	/**
	 * Calls made, oldest first: url, action, body, headers.
	 *
	 * @var array[]
	 */
	public static $requests = array();

	/**
	 * Answers waiting per action: [status, body, headers] or a WP_Error.
	 *
	 * @var array<string,array>
	 */
	public static $queued = array();

	/**
	 * Whether the CRM is reachable at all.
	 *
	 * @var bool
	 */
	public static $down = false;

	/**
	 * Hooks it in front of WordPress's HTTP API.
	 *
	 * @return void
	 */
	public static function install() {
		add_filter( 'pre_http_request', array( __CLASS__, 'intercept' ), 10, 3 );
	}

	/**
	 * Forgets everything.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$requests = array();
		self::$queued   = array();
		self::$down     = false;
	}

	/**
	 * The next answer to an action.
	 *
	 * @param string          $action  The action.
	 * @param int|\WP_Error   $status  The HTTP status, or an error (no answer).
	 * @param array           $body    The body.
	 * @param array           $headers Headers.
	 * @return void
	 */
	public static function respond( $action, $status, array $body = array(), array $headers = array() ) {
		self::$queued[ $action ][] = $status instanceof \WP_Error ? $status : array( $status, $body, $headers );
	}

	/**
	 * The calls of one action.
	 *
	 * @param string $action The action.
	 * @return array[]
	 */
	public static function calls( $action ) {
		return array_values(
			array_filter(
				self::$requests,
				static function ( $request ) use ( $action ) {
					return $request['action'] === $action;
				}
			)
		);
	}

	/**
	 * The last call of an action, or null.
	 *
	 * @param string $action The action.
	 * @return array|null
	 */
	public static function last( $action ) {
		$calls = self::calls( $action );
		return $calls ? end( $calls ) : null;
	}

	/**
	 * Answers a request to the CRM (others are refused: tests never reach the network).
	 *
	 * @param false|array $pre  The pre-empted answer.
	 * @param array       $args The request.
	 * @param string      $url  Where it goes.
	 * @return array|\WP_Error
	 */
	public static function intercept( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, 'https://crm.test/' ) ) {
			return new \WP_Error( 'http_request_blocked', 'Tests do not reach the network: ' . $url );
		}
		$body   = json_decode( isset( $args['body'] ) ? (string) $args['body'] : '', true );
		$body   = is_array( $body ) ? $body : array();
		$action = isset( $body['action'] ) ? (string) $body['action'] : '';

		self::$requests[] = array(
			'url'     => $url,
			'action'  => $action,
			'body'    => $body,
			'raw'     => isset( $args['body'] ) ? (string) $args['body'] : '',
			'headers' => isset( $args['headers'] ) ? (array) $args['headers'] : array(),
			'timeout' => isset( $args['timeout'] ) ? $args['timeout'] : null,
		);

		if ( self::$down ) {
			return new \WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out after 15001 milliseconds' );
		}
		if ( ! empty( self::$queued[ $action ] ) ) {
			$answer = array_shift( self::$queued[ $action ] );
		} else {
			$answer = self::answer( $action, $body );
		}
		if ( $answer instanceof \WP_Error ) {
			return $answer;
		}
		list( $status, $data, $headers ) = $answer;
		return array(
			'headers'  => array_change_key_case( $headers, CASE_LOWER ),
			'body'     => wp_json_encode( $data ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * The CRM's Connection.
	 *
	 * @return array
	 */
	public static function connection() {
		return array(
			'id'                => 'c0nn-0001',
			'organization_id'   => self::ORG,
			'organization_name' => 'Bloom & Stem',
			'workspace_id'      => self::WORKSPACE,
			'workspace_name'    => 'Main',
			'site_url'          => home_url(),
			'connected_by_name' => 'Ana Silva',
			'connected_at'      => '2026-10-24T10:00:00.000Z',
		);
	}

	/**
	 * What the CRM answers by default.
	 *
	 * @param string $action The action.
	 * @param array  $body   The body.
	 * @return array [status, body, headers]
	 */
	private static function answer( $action, array $body ) {
		switch ( $action ) {
			case 'exchange':
				return array(
					200,
					array(
						'ok'         => true,
						'key'        => self::KEY,
						'connection' => self::connection(),
					),
					array(),
				);
			case 'hello':
				return array(
					200,
					array(
						'ok'         => true,
						'connection' => self::connection(),
						'messenger'  => array(
							'key'     => 'msg_test123',
							'enabled' => true,
						),
						'pixel'      => array(
							'pixel_id'      => '440211223344551187',
							'ask_in_europe' => false,
						),
						'settings'   => \AutomateNexus\CRM\Settings::store_defaults(),
					),
					array(),
				);
			case 'settings':
				return array(
					200,
					array(
						'ok'       => true,
						'settings' => isset( $body['settings'] ) ? $body['settings'] : array(),
					),
					array(),
				);
			case 'forms':
				return array(
					200,
					array(
						'ok'    => true,
						'forms' => array(
							array(
								'id'         => self::FORM_ID,
								'name'       => 'Plan your wedding flowers',
								'url'        => 'https://crm.test/form/' . self::FORM_ID,
								'updated_at' => '2026-10-20T09:00:00Z',
							),
						),
					),
					array(),
				);
			case 'booking_pages':
				return array(
					200,
					array(
						'ok'    => true,
						'pages' => array(
							array(
								'id'   => 'b00k-0001',
								'slug' => 'consultation',
								'name' => 'Wedding consultation',
								'url'  => 'https://crm.test/book/consultation',
							),
						),
					),
					array(),
				);
			case 'tags':
				$tags = array(
					array(
						'id'    => self::TAG_ID,
						'name'  => 'Customer',
						'color' => '#2C53F0',
					),
				);
				foreach ( isset( $body['create'] ) ? (array) $body['create'] : array() as $i => $name ) {
					$tags[] = array(
						'id'    => sprintf( '00000000-0000-4000-8000-%012d', $i + 1 ),
						'name'  => $name,
						'color' => '#888888',
					);
				}
				return array(
					200,
					array(
						'ok'   => true,
						'tags' => $tags,
					),
					array(),
				);
			case 'events':
				$results = array();
				foreach ( isset( $body['events'] ) ? (array) $body['events'] : array() as $event ) {
					$results[] = array(
						'id'     => $event['id'],
						'status' => 'done',
						'record' => array(
							'type' => $event['type'],
							'id'   => wp_generate_uuid4(),
						),
					);
				}
				return array(
					200,
					array(
						'ok'      => true,
						'results' => $results,
					),
					array(),
				);
			case 'disconnect':
				return array( 200, array( 'ok' => true ), array() );
		}
		return array(
			400,
			array(
				'ok'    => false,
				'error' => array(
					'code'    => 'bad_request',
					'message' => 'The CRM does not know this action.',
				),
			),
			array(),
		);
	}
}
