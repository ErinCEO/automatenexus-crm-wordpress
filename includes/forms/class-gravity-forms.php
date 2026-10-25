<?php
/**
 * Gravity Forms: each entry that is not spam, after it is saved, to the CRM.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Forms;

use AutomateNexus\CRM\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Gravity Forms.
 */
final class Gravity_Forms {

	/**
	 * Hooks "after submission".
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'gform_after_submission', array( __CLASS__, 'on_submission' ), 20, 2 );
	}

	/**
	 * Whether the plugin is active.
	 *
	 * @return bool
	 */
	public static function active() {
		return class_exists( 'GFAPI' );
	}

	/**
	 * Its forms.
	 *
	 * @return array[] Each with id and name.
	 */
	public static function forms() {
		$forms = array();
		foreach ( (array) \GFAPI::get_forms() as $form ) {
			if ( isset( $form['id'] ) ) {
				$forms[] = array(
					'id'   => (string) $form['id'],
					'name' => isset( $form['title'] ) ? (string) $form['title'] : '',
				);
			}
		}
		return $forms;
	}

	/**
	 * An entry was saved.
	 *
	 * @param array $entry The entry.
	 * @param array $form  The form.
	 * @return void
	 */
	public static function on_submission( $entry, $form ) {
		try {
			$form_id = isset( $form['id'] ) ? (string) $form['id'] : '';
			if ( '' === $form_id || ! Form_Plugins::sends( 'gravityforms', $form_id ) ) {
				return;
			}
			if ( isset( $entry['status'] ) && 'spam' === $entry['status'] ) {
				return;
			}
			$matched = new Field_Matcher();
			foreach ( isset( $form['fields'] ) ? (array) $form['fields'] : array() as $field ) {
				$type  = self::prop( $field, 'type' );
				$id    = self::prop( $field, 'id' );
				$label = self::prop( $field, 'adminLabel' );
				$label = '' !== $label ? $label : self::prop( $field, 'label' );
				if ( '' === $id ) {
					continue;
				}
				if ( 'name' === $type ) {
					$first = self::value( $entry, $id . '.3' );
					$last  = self::value( $entry, $id . '.6' );
					if ( '' !== $first || '' !== $last ) {
						$matched->add_name_parts( $first, $last );
					} else {
						$matched->add( 'name', $label, self::value( $entry, $id ) );
					}
					continue;
				}
				$inputs = is_object( $field ) && isset( $field->inputs ) ? $field->inputs : ( is_array( $field ) && isset( $field['inputs'] ) ? $field['inputs'] : null );
				if ( is_array( $inputs ) && $inputs ) {
					$parts = array();
					foreach ( $inputs as $input ) {
						$value = self::value( $entry, isset( $input['id'] ) ? (string) $input['id'] : '' );
						if ( '' !== $value ) {
							$parts[] = $value;
						}
					}
					$matched->add( $type, $label, $parts );
					continue;
				}
				$matched->add( $type, $label, self::value( $entry, $id ) );
			}
			Form_Plugins::send(
				'gravityforms',
				$form_id,
				isset( $form['title'] ) ? (string) $form['title'] : '',
				isset( $entry['id'] ) ? (string) $entry['id'] : '',
				$matched,
				array(
					'page_url'   => isset( $entry['source_url'] ) ? (string) $entry['source_url'] : '',
					'ip'         => isset( $entry['ip'] ) ? (string) $entry['ip'] : '',
					'user_agent' => isset( $entry['user_agent'] ) ? (string) $entry['user_agent'] : '',
				)
			);
		} catch ( \Throwable $e ) {
			Log::error( 'A Gravity Forms entry was not queued: ' . $e->getMessage() );
		}
	}

	/**
	 * A field's property (Gravity Forms gives objects, older versions arrays).
	 *
	 * @param object|array $field The field.
	 * @param string       $name  The property.
	 * @return string
	 */
	private static function prop( $field, $name ) {
		if ( is_object( $field ) && isset( $field->$name ) && is_scalar( $field->$name ) ) {
			return (string) $field->$name;
		}
		if ( is_array( $field ) && isset( $field[ $name ] ) && is_scalar( $field[ $name ] ) ) {
			return (string) $field[ $name ];
		}
		return '';
	}

	/**
	 * A value of the entry.
	 *
	 * @param array  $entry The entry.
	 * @param string $key   The input's id.
	 * @return string
	 */
	private static function value( $entry, $key ) {
		return '' !== $key && isset( $entry[ $key ] ) && is_scalar( $entry[ $key ] ) ? (string) $entry[ $key ] : '';
	}
}
