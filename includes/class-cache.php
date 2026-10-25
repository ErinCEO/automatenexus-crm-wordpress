<?php
/**
 * The CRM's lists (forms, booking pages, tags), kept a short while so the
 * editor and settings screens do not ask for them on every load.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * Cached lists.
 */
final class Cache {

	const LISTS = array( 'forms', 'booking_pages', 'tags' );

	/**
	 * One of the CRM's lists.
	 *
	 * @param string $action forms, booking_pages or tags.
	 * @param bool   $fresh  Whether to ask the CRM now.
	 * @param int    $ttl    Seconds to keep it.
	 * @return array{ok:bool,items:array,message:string}
	 */
	public static function list_of( $action, $fresh = false, $ttl = 300 ) {
		$name = 'ancrm_list_' . $action;
		if ( ! $fresh ) {
			$kept = get_transient( $name );
			if ( is_array( $kept ) ) {
				return array(
					'ok'      => true,
					'items'   => $kept,
					'message' => '',
				);
			}
		}
		if ( ! Connection::is_connected() ) {
			return array(
				'ok'      => false,
				'items'   => array(),
				'message' => __( 'This site is not connected to AutomateNexus CRM.', 'automatenexus-crm' ),
			);
		}
		$response = Api::call( $action );
		if ( ! $response->ok() ) {
			$kept = get_transient( $name );
			return array(
				'ok'      => false,
				'items'   => is_array( $kept ) ? $kept : array(),
				'message' => $response->message,
			);
		}
		$key   = 'booking_pages' === $action ? 'pages' : $action;
		$items = self::clean_items( $action, $response->get( $key, array() ) );
		set_transient( $name, $items, $ttl );
		return array(
			'ok'      => true,
			'items'   => $items,
			'message' => '',
		);
	}

	/**
	 * Keeps a list the CRM just returned (the tags after new ones were made).
	 *
	 * @param string $action The list.
	 * @param array  $items  Its items, as the CRM sent them.
	 * @return array The items as kept.
	 */
	public static function keep( $action, array $items ) {
		$items = self::clean_items( $action, $items );
		set_transient( 'ancrm_list_' . $action, $items, 300 );
		return $items;
	}

	/**
	 * Forgets every kept list.
	 *
	 * @return void
	 */
	public static function flush() {
		foreach ( self::LISTS as $action ) {
			delete_transient( 'ancrm_list_' . $action );
		}
	}

	/**
	 * A list's items with the fields this plugin reads, as text.
	 *
	 * @param string $action The list.
	 * @param mixed  $items  What the CRM sent.
	 * @return array
	 */
	private static function clean_items( $action, $items ) {
		$fields = array(
			'forms'         => array( 'id', 'name', 'url', 'updated_at' ),
			'booking_pages' => array( 'id', 'slug', 'name', 'url' ),
			'tags'          => array( 'id', 'name', 'color' ),
		);
		$out    = array();
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) ) {
				continue;
			}
			$row = array();
			foreach ( $fields[ $action ] as $field ) {
				$value         = isset( $item[ $field ] ) && is_scalar( $item[ $field ] ) ? (string) $item[ $field ] : '';
				$row[ $field ] = 'url' === $field ? esc_url_raw( $value ) : sanitize_text_field( $value );
			}
			$out[] = $row;
		}
		return $out;
	}
}
