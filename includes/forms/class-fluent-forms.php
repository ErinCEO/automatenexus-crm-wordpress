<?php
/**
 * Fluent Forms: each entry, once it is saved, to the CRM.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Forms;

use AutomateNexus\CRM\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Fluent Forms.
 */
final class Fluent_Forms {

	/**
	 * Hooks "submission inserted" (fluentform/… since Fluent Forms 5, fluentform_… before).
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'fluentform/submission_inserted', array( __CLASS__, 'on_inserted' ), 20, 3 );
		add_action( 'fluentform_submission_inserted', array( __CLASS__, 'on_inserted_legacy' ), 20, 3 );
	}

	/**
	 * Whether the plugin is active.
	 *
	 * @return bool
	 */
	public static function active() {
		return defined( 'FLUENTFORM' ) || defined( 'FLUENTFORM_VERSION' ) || function_exists( 'wpFluentForm' );
	}

	/**
	 * Its forms.
	 *
	 * @return array[] Each with id and name.
	 */
	public static function forms() {
		global $wpdb;
		$table = $wpdb->prefix . 'fluentform_forms';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fluent Forms' own table, read for the list in Site tools.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, title FROM %i WHERE status = 'published' ORDER BY title ASC LIMIT 200", $table ) );
		$forms = array();
		foreach ( (array) $rows as $row ) {
			$forms[] = array(
				'id'   => (string) $row->id,
				'name' => (string) $row->title,
			);
		}
		return $forms;
	}

	/**
	 * An entry was saved (Fluent Forms 5 and later).
	 *
	 * @param int    $entry_id  The entry.
	 * @param array  $form_data What was sent, by input name.
	 * @param object $form      The form.
	 * @return void
	 */
	public static function on_inserted( $entry_id, $form_data, $form ) {
		self::handle( $entry_id, $form_data, $form );
	}

	/**
	 * An entry was saved (before Fluent Forms 5, which fires only the older hook).
	 *
	 * @param int    $entry_id  The entry.
	 * @param array  $form_data What was sent.
	 * @param object $form      The form.
	 * @return void
	 */
	public static function on_inserted_legacy( $entry_id, $form_data, $form ) {
		if ( did_action( 'fluentform/submission_inserted' ) ) {
			return;
		}
		self::handle( $entry_id, $form_data, $form );
	}

	/**
	 * An entry.
	 *
	 * @param int    $entry_id  The entry.
	 * @param array  $form_data What was sent.
	 * @param object $form      The form.
	 * @return void
	 */
	private static function handle( $entry_id, $form_data, $form ) {
		try {
			$form_id = is_object( $form ) && isset( $form->id ) ? (string) $form->id : '';
			if ( '' === $form_id || ! Form_Plugins::sends( 'fluentforms', $form_id ) ) {
				return;
			}
			$elements = self::elements( is_object( $form ) && isset( $form->form_fields ) ? (string) $form->form_fields : '' );
			$matched  = new Field_Matcher();
			foreach ( (array) $form_data as $name => $value ) {
				$name = (string) $name;
				if ( '' === $name || '_' === $name[0] || 0 === strpos( $name, '__' ) ) {
					continue;
				}
				$element = isset( $elements[ $name ] ) ? $elements[ $name ] : array(
					'element' => '',
					'label'   => $name,
				);
				if ( 'input_name' === $element['element'] && is_array( $value ) ) {
					$matched->add_name_parts( isset( $value['first_name'] ) ? $value['first_name'] : '', isset( $value['last_name'] ) ? $value['last_name'] : '' );
					continue;
				}
				$matched->add( self::type_of( $element['element'] ), $element['label'], $value, $name );
			}
			Form_Plugins::send( 'fluentforms', $form_id, is_object( $form ) && isset( $form->title ) ? (string) $form->title : '', (string) $entry_id, $matched );
		} catch ( \Throwable $e ) {
			Log::error( 'A Fluent Forms entry was not queued: ' . $e->getMessage() );
		}
	}

	/**
	 * The form's inputs by name: their element and label.
	 *
	 * @param string $json The form's fields (Fluent Forms keeps them as JSON).
	 * @return array<string,array{element:string,label:string}>
	 */
	private static function elements( $json ) {
		$data = json_decode( $json, true );
		$out  = array();
		self::walk( isset( $data['fields'] ) && is_array( $data['fields'] ) ? $data['fields'] : array(), $out );
		return $out;
	}

	/**
	 * Collects inputs, inside columns too.
	 *
	 * @param array $fields The fields.
	 * @param array $out    Inputs found so far.
	 * @return void
	 */
	private static function walk( array $fields, array &$out ) {
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			if ( isset( $field['columns'] ) && is_array( $field['columns'] ) ) {
				foreach ( $field['columns'] as $column ) {
					if ( isset( $column['fields'] ) && is_array( $column['fields'] ) ) {
						self::walk( $column['fields'], $out );
					}
				}
				continue;
			}
			$name = isset( $field['attributes']['name'] ) ? (string) $field['attributes']['name'] : '';
			if ( '' === $name ) {
				continue;
			}
			$label        = isset( $field['settings']['admin_field_label'] ) && '' !== $field['settings']['admin_field_label'] ? (string) $field['settings']['admin_field_label'] : ( isset( $field['settings']['label'] ) ? (string) $field['settings']['label'] : $name );
			$out[ $name ] = array(
				'element' => isset( $field['element'] ) ? (string) $field['element'] : '',
				'label'   => '' !== $label ? $label : $name,
			);
		}
	}

	/**
	 * A Fluent Forms element as the matcher's type.
	 *
	 * @param string $element The element.
	 * @return string
	 */
	private static function type_of( $element ) {
		$map = array(
			'input_email'         => 'email',
			'phone'               => 'tel',
			'input_phone'         => 'tel',
			'textarea'            => 'textarea',
			'input_text'          => 'text',
			'input_name'          => 'name',
			'input_hidden'        => 'hidden',
			'input_password'      => 'password',
			'input_file'          => 'file',
			'input_image'         => 'file',
			'terms_and_condition' => 'acceptance',
			'gdpr_agreement'      => 'acceptance',
			'recaptcha'           => 'captcha',
			'hcaptcha'            => 'captcha',
			'turnstile'           => 'captcha',
		);
		return isset( $map[ $element ] ) ? $map[ $element ] : $element;
	}
}
