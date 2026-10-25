<?php
/**
 * The workspace's tags, for "Every buyer gets", "Left a cart" and a product's
 * "Buyers of this product also get". A tag is kept by its id; a new name is
 * made in the workspace when it is saved (or, when the CRM cannot be reached,
 * sent by name, and the CRM makes it on first use).
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * Tags.
 */
final class Tags {

	/**
	 * The workspace's tags.
	 *
	 * @param bool $fresh Whether to ask the CRM now.
	 * @return array[] Each with id, name and color.
	 */
	public static function all( $fresh = false ) {
		$list = Cache::list_of( 'tags', $fresh );
		return $list['items'];
	}

	/**
	 * Makes the new names among $refs in the workspace and returns every tag by name.
	 *
	 * @param string[] $refs Tag ids and new names.
	 * @return array<string,string> Lower-case name => id.
	 */
	public static function resolve( array $refs ) {
		$names = array();
		foreach ( $refs as $ref ) {
			if ( ! preg_match( Settings::UUID_PATTERN, $ref ) ) {
				$names[] = $ref;
			}
		}
		$tags = self::all();
		if ( $names && Connection::is_connected() ) {
			$known   = self::by_name( $tags );
			$missing = array();
			foreach ( $names as $name ) {
				if ( ! isset( $known[ self::fold( $name ) ] ) ) {
					$missing[] = $name;
				}
			}
			if ( $missing ) {
				$response = Api::call( 'tags', array( 'create' => array_values( array_slice( array_unique( $missing ), 0, 20 ) ) ) );
				if ( $response->ok() ) {
					$tags = Cache::keep( 'tags', (array) $response->get( 'tags', array() ) );
				}
			}
		}
		return self::by_name( $tags );
	}

	/**
	 * Each reference as the tag's id when the workspace has it, else as it was.
	 *
	 * @param string[]             $refs Tag ids and names.
	 * @param array<string,string> $map  Lower-case name => id.
	 * @return string[]
	 */
	public static function map_refs( array $refs, array $map ) {
		$out = array();
		foreach ( $refs as $ref ) {
			if ( ! preg_match( Settings::UUID_PATTERN, $ref ) && isset( $map[ self::fold( $ref ) ] ) ) {
				$ref = $map[ self::fold( $ref ) ];
			}
			if ( ! in_array( $ref, $out, true ) ) {
				$out[] = $ref;
			}
		}
		return Settings::clean_tag_refs( $out );
	}

	/**
	 * A reference's name: the tag's when the workspace has it, else the new name itself.
	 *
	 * @param string $ref A tag id or a name.
	 * @return string
	 */
	public static function name_of( $ref ) {
		if ( ! preg_match( Settings::UUID_PATTERN, $ref ) ) {
			return $ref;
		}
		foreach ( self::all() as $tag ) {
			if ( strtolower( $tag['id'] ) === strtolower( $ref ) ) {
				return $tag['name'];
			}
		}
		return __( 'A tag no longer in the workspace', 'automatenexus-crm' );
	}

	/**
	 * The tags by lower-case name.
	 *
	 * @param array[] $tags Tags.
	 * @return array<string,string>
	 */
	private static function by_name( array $tags ) {
		$map = array();
		foreach ( $tags as $tag ) {
			$map[ self::fold( $tag['name'] ) ] = strtolower( $tag['id'] );
		}
		return $map;
	}

	/**
	 * A name as compared: trimmed, lower case.
	 *
	 * @param string $name The name.
	 * @return string
	 */
	private static function fold( $name ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $name ) ) : strtolower( trim( $name ) );
	}
}
