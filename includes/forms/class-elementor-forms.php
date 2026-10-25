<?php
/**
 * Elementor Pro forms: each new record to the CRM. A form lives inside a page,
 * so it is known by the page and the form widget's id ("120-3f9a2c1").
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Forms;

use AutomateNexus\CRM\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Elementor Pro forms.
 */
final class Elementor_Forms {

	/**
	 * Hooks "new record".
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'elementor_pro/forms/new_record', array( __CLASS__, 'on_record' ), 20, 2 );
	}

	/**
	 * Whether Elementor Pro (with its forms) is active.
	 *
	 * @return bool
	 */
	public static function active() {
		return defined( 'ELEMENTOR_PRO_VERSION' ) || class_exists( '\ElementorPro\Plugin' );
	}

	/**
	 * Its forms: the form widgets on published pages (kept ten minutes).
	 *
	 * @return array[] Each with id and name.
	 */
	public static function forms() {
		$kept = get_transient( 'ancrm_elementor_forms' );
		if ( is_array( $kept ) ) {
			return $kept;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Elementor keeps its widgets in post meta; found once, kept ten minutes.
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, m.meta_value FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE m.meta_key = %s AND m.meta_value LIKE %s AND p.post_status = 'publish' AND p.post_type NOT IN ('revision', 'nav_menu_item') LIMIT 200",
				'_elementor_data',
				'%' . $wpdb->esc_like( '"widgetType":"form"' ) . '%'
			)
		);
		$forms = array();
		foreach ( (array) $rows as $row ) {
			$data = json_decode( (string) $row->meta_value, true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			foreach ( self::form_widgets( $data ) as $widget ) {
				$name    = isset( $widget['settings']['form_name'] ) && '' !== $widget['settings']['form_name'] ? (string) $widget['settings']['form_name'] : (string) $row->post_title;
				$forms[] = array(
					'id'   => (int) $row->ID . '-' . preg_replace( '/[^A-Za-z0-9]/', '', (string) $widget['id'] ),
					/* translators: 1: a form's name, 2: the page it is on. */
					'name' => sprintf( __( '%1$s (on %2$s)', 'automatenexus-crm' ), $name, (string) $row->post_title ),
				);
			}
		}
		set_transient( 'ancrm_elementor_forms', $forms, 10 * MINUTE_IN_SECONDS );
		return $forms;
	}

	/**
	 * The form widgets in a page's Elementor data.
	 *
	 * @param array $elements The page's elements.
	 * @return array[]
	 */
	private static function form_widgets( array $elements ) {
		$found = array();
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( isset( $element['widgetType'] ) && 'form' === $element['widgetType'] && ! empty( $element['id'] ) ) {
				$found[] = $element;
			}
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$found = array_merge( $found, self::form_widgets( $element['elements'] ) );
			}
		}
		return $found;
	}

	/**
	 * A new record.
	 *
	 * @param \ElementorPro\Modules\Forms\Classes\Form_Record $record The record.
	 * @return void
	 */
	public static function on_record( $record ) {
		try {
			if ( ! is_object( $record ) || ! method_exists( $record, 'get' ) || ! method_exists( $record, 'get_form_settings' ) ) {
				return;
			}
			$widget  = preg_replace( '/[^A-Za-z0-9]/', '', (string) $record->get_form_settings( 'id' ) );
			$post_id = self::post_id( $record );
			$form_id = $post_id . '-' . $widget;
			if ( '' === $widget || ! Form_Plugins::sends( 'elementor', $form_id ) ) {
				return;
			}
			$matched = new Field_Matcher();
			foreach ( (array) $record->get( 'fields' ) as $key => $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}
				$type  = isset( $field['type'] ) ? (string) $field['type'] : '';
				$label = isset( $field['title'] ) && '' !== $field['title'] ? (string) $field['title'] : (string) $key;
				$value = isset( $field['raw_value'] ) ? $field['raw_value'] : ( isset( $field['value'] ) ? $field['value'] : '' );
				$matched->add( $type, $label, $value, isset( $field['id'] ) ? (string) $field['id'] : (string) $key );
			}
			$meta = (array) $record->get( 'meta' );
			Form_Plugins::send(
				'elementor',
				$form_id,
				(string) $record->get_form_settings( 'form_name' ),
				'',
				$matched,
				array(
					'page_url'   => isset( $meta['page_url']['value'] ) ? (string) $meta['page_url']['value'] : '',
					'ip'         => isset( $meta['remote_ip']['value'] ) ? (string) $meta['remote_ip']['value'] : '',
					'user_agent' => isset( $meta['user_agent']['value'] ) ? (string) $meta['user_agent']['value'] : '',
				)
			);
		} catch ( \Throwable $e ) {
			Log::error( 'An Elementor form entry was not queued: ' . $e->getMessage() );
		}
	}

	/**
	 * The page the form is on (Elementor posts it as post_id, or the queried id).
	 *
	 * @param object $record The record.
	 * @return int
	 */
	private static function post_id( $record ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Elementor has checked its own request; only the page's id is read.
		if ( isset( $_POST['post_id'] ) ) {
			return absint( $_POST['post_id'] );
		}
		if ( isset( $_POST['queried_id'] ) ) {
			return absint( $_POST['queried_id'] );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$sent = (array) $record->get( 'sent_data' );
		return isset( $sent['post_id'] ) ? absint( $sent['post_id'] ) : 0;
	}
}
