<?php
/**
 * Contact Form 7: each sent entry (after its spam checks) to the CRM.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Forms;

use AutomateNexus\CRM\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Contact Form 7.
 */
final class Contact_Form_7 {

	/**
	 * Hooks an entry that passed Contact Form 7's checks, whether or not the site's own email then
	 * went out (a site whose email is broken still gets its leads into the CRM).
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'wpcf7_mail_sent', array( __CLASS__, 'on_sent' ) );
		add_action( 'wpcf7_mail_failed', array( __CLASS__, 'on_sent' ) );
	}

	/**
	 * Whether the plugin is active.
	 *
	 * @return bool
	 */
	public static function active() {
		return class_exists( 'WPCF7_ContactForm' );
	}

	/**
	 * Its forms.
	 *
	 * @return array[] Each with id and name.
	 */
	public static function forms() {
		$forms = array();
		foreach ( \WPCF7_ContactForm::find( array( 'posts_per_page' => 100 ) ) as $form ) {
			$forms[] = array(
				'id'   => (string) $form->id(),
				'name' => (string) $form->title(),
			);
		}
		return $forms;
	}

	/**
	 * An entry was sent.
	 *
	 * @param \WPCF7_ContactForm $contact_form The form.
	 * @return void
	 */
	public static function on_sent( $contact_form ) {
		try {
			if ( ! is_object( $contact_form ) || ! method_exists( $contact_form, 'id' ) || ! class_exists( 'WPCF7_Submission' ) ) {
				return;
			}
			if ( ! Form_Plugins::sends( 'cf7', (string) $contact_form->id() ) ) {
				return;
			}
			$submission = \WPCF7_Submission::get_instance();
			if ( ! $submission ) {
				return;
			}
			$posted  = (array) $submission->get_posted_data();
			$matched = new Field_Matcher();
			foreach ( $contact_form->scan_form_tags() as $tag ) {
				$name = isset( $tag->name ) ? (string) $tag->name : '';
				if ( '' === $name || ! array_key_exists( $name, $posted ) ) {
					continue;
				}
				$matched->add( isset( $tag->basetype ) ? (string) $tag->basetype : '', self::label_of( $name ), $posted[ $name ], $name );
			}
			Form_Plugins::send(
				'cf7',
				(string) $contact_form->id(),
				(string) $contact_form->title(),
				'',
				$matched,
				array(
					'page_url'   => (string) $submission->get_meta( 'url' ),
					'ip'         => (string) $submission->get_meta( 'remote_ip' ),
					'user_agent' => (string) $submission->get_meta( 'user_agent' ),
				)
			);
		} catch ( \Throwable $e ) {
			Log::error( 'A Contact Form 7 entry was not queued: ' . $e->getMessage() );
		}
	}

	/**
	 * A field's name as a label: "your-name" → "Your name".
	 *
	 * @param string $name The field's name.
	 * @return string
	 */
	private static function label_of( $name ) {
		$words = trim( preg_replace( '/[-_]+/', ' ', $name ) );
		return '' === $words ? $name : ucfirst( $words );
	}
}
