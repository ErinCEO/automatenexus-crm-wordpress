<?php
/**
 * WPForms: each entry, once WPForms has processed it, to the CRM.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Forms;

use AutomateNexus\CRM\Log;

defined( 'ABSPATH' ) || exit;

/**
 * WPForms.
 */
final class WPForms {

	/**
	 * Hooks "process complete".
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'wpforms_process_complete', array( __CLASS__, 'on_complete' ), 20, 4 );
	}

	/**
	 * Whether the plugin is active.
	 *
	 * @return bool
	 */
	public static function active() {
		return function_exists( 'wpforms' ) || defined( 'WPFORMS_VERSION' );
	}

	/**
	 * Its forms.
	 *
	 * @return array[] Each with id and name.
	 */
	public static function forms() {
		$forms = array();
		$posts = get_posts(
			array(
				'post_type'      => 'wpforms',
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		foreach ( $posts as $post ) {
			$forms[] = array(
				'id'   => (string) $post->ID,
				'name' => (string) $post->post_title,
			);
		}
		return $forms;
	}

	/**
	 * An entry was processed.
	 *
	 * @param array $fields    The entry's fields: id => {name, value, type, first, last …}.
	 * @param array $entry     The posted entry.
	 * @param array $form_data The form.
	 * @param int   $entry_id  The kept entry's id (0 when entries are not kept).
	 * @return void
	 */
	public static function on_complete( $fields, $entry, $form_data, $entry_id = 0 ) {
		try {
			$form_id = isset( $form_data['id'] ) ? (string) $form_data['id'] : '';
			if ( '' === $form_id || ! Form_Plugins::sends( 'wpforms', $form_id ) ) {
				return;
			}
			$matched = new Field_Matcher();
			foreach ( (array) $fields as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}
				$type  = isset( $field['type'] ) ? (string) $field['type'] : '';
				$label = isset( $field['name'] ) ? (string) $field['name'] : '';
				if ( 'name' === $type && ( ! empty( $field['first'] ) || ! empty( $field['last'] ) ) ) {
					$matched->add_name_parts( isset( $field['first'] ) ? $field['first'] : '', isset( $field['last'] ) ? $field['last'] : '' );
					continue;
				}
				$matched->add( $type, $label, isset( $field['value'] ) ? $field['value'] : '' );
			}
			$name = isset( $form_data['settings']['form_title'] ) ? (string) $form_data['settings']['form_title'] : '';
			Form_Plugins::send( 'wpforms', $form_id, $name, $entry_id ? (string) $entry_id : '', $matched );
		} catch ( \Throwable $e ) {
			Log::error( 'A WPForms entry was not queued: ' . $e->getMessage() );
		}
	}
}
