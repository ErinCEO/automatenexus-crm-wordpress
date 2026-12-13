<?php
/**
 * Entries of the site's own form plugins (Contact Form 7, WPForms, Gravity
 * Forms, Elementor Pro forms, Fluent Forms) to the CRM as leads
 * (docs/crm-contract.md, `form_entry`). Each form is sent unless it is
 * unticked in Site tools.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Forms;

use AutomateNexus\CRM\Connection;
use AutomateNexus\CRM\Consent;
use AutomateNexus\CRM\Pixel;
use AutomateNexus\CRM\Queue;
use AutomateNexus\CRM\Scheduler;
use AutomateNexus\CRM\Settings;
use AutomateNexus\CRM\Visit;

defined( 'ABSPATH' ) || exit;

/**
 * The form plugins.
 */
final class Form_Plugins {

	/** The CRM's names of the plugins. */
	const NAMES = array(
		'cf7'          => 'Contact Form 7',
		'wpforms'      => 'WPForms',
		'gravityforms' => 'Gravity Forms',
		'elementor'    => 'Elementor',
		'fluentforms'  => 'Fluent Forms',
	);

	/**
	 * The adapters.
	 *
	 * @return string[] Class names.
	 */
	public static function adapters() {
		return array(
			'cf7'          => Contact_Form_7::class,
			'wpforms'      => WPForms::class,
			'gravityforms' => Gravity_Forms::class,
			'elementor'    => Elementor_Forms::class,
			'fluentforms'  => Fluent_Forms::class,
		);
	}

	/**
	 * Hooks each plugin's "entry sent".
	 *
	 * @return void
	 */
	public static function register() {
		foreach ( self::adapters() as $adapter ) {
			$adapter::register();
		}
	}

	/**
	 * Every form of the active plugins, for Site tools.
	 *
	 * @return array[] Each with key (cf7:12), plugin, plugin_name, id and name.
	 */
	public static function all_forms() {
		$forms = array();
		foreach ( self::adapters() as $plugin => $adapter ) {
			if ( ! $adapter::active() ) {
				continue;
			}
			foreach ( $adapter::forms() as $form ) {
				$key = Settings::clean_form_key( $plugin . ':' . $form['id'] );
				if ( '' === $key ) {
					continue;
				}
				$forms[] = array(
					'key'         => $key,
					'plugin'      => $plugin,
					'plugin_name' => self::NAMES[ $plugin ],
					'id'          => (string) $form['id'],
					'name'        => '' !== (string) $form['name'] ? (string) $form['name'] : self::NAMES[ $plugin ],
				);
			}
		}
		return $forms;
	}

	/**
	 * Whether a form's entries go to the CRM.
	 *
	 * @param string $plugin  cf7, wpforms, gravityforms, elementor or fluentforms.
	 * @param string $form_id The form's id in its plugin.
	 * @return bool
	 */
	public static function sends( $plugin, $form_id ) {
		if ( '' === Connection::key() || 'disconnected' === Connection::state() || ! Settings::get( 'form_plugins' ) ) {
			return false;
		}
		$key = Settings::clean_form_key( $plugin . ':' . $form_id );
		return '' !== $key && ! in_array( $key, (array) Settings::tool( 'forms_off' ), true );
	}

	/**
	 * Queues one entry.
	 *
	 * @param string        $plugin   The plugin.
	 * @param string        $form_id  The form's id.
	 * @param string        $name     The form's name.
	 * @param string        $entry_id The entry's id ('' when the plugin keeps none).
	 * @param Field_Matcher $matched  The entry's fields.
	 * @param array         $context  page_url, ip, user_agent (when the plugin knows them better than the request).
	 * @return int The queue row, 0 when it is not sent.
	 */
	public static function send( $plugin, $form_id, $name, $entry_id, Field_Matcher $matched, array $context = array() ) {
		$form_id = (string) $form_id;
		if ( ! self::sends( $plugin, $form_id ) ) {
			return 0;
		}
		$fields = $matched->fields();
		if ( '' === $fields['email'] && '' === $fields['phone'] ) {
			return 0;
		}
		$entry_id = '' !== (string) $entry_id ? (string) $entry_id : wp_generate_uuid4();
		$visit    = Visit::current();
		$answer   = Consent::for_meta( (bool) Settings::tool( 'meta_leads' ) );
		$browser  = Visit::browser( $visit, $answer );
		$page     = isset( $context['page_url'] ) ? esc_url_raw( (string) $context['page_url'], array( 'http', 'https' ) ) : '';
		if ( '' === $page ) {
			$page = self::referring_page();
		}
		$page = Visit::without_order_key( $page );
		// The ad click and utm tags in the page's address stay here unless the visitor may be remembered.
		if ( ! Settings::tool( 'capture' ) || 'denied' === Consent::state( 'marketing' ) ) {
			$page = Visit::without_tags( $page );
		} elseif ( 'granted' !== $answer ) {
			// Meta's ad click in the page's address would let Meta know the visitor: only with their yes.
			// The visit's first page too (the CRM falls back to it), while its click ids keep the ad for the CRM.
			$page = remove_query_arg( 'fbclid', $page );
			if ( '' !== $visit['landing_page'] ) {
				$visit['landing_page'] = remove_query_arg( 'fbclid', $visit['landing_page'] );
			}
		}
		$now  = gmdate( 'Y-m-d\TH:i:s\Z' );
		$data = array(
			'plugin'       => $plugin,
			'form_id'      => $form_id,
			'form_name'    => (string) $name,
			'entry_id'     => $entry_id,
			'fields'       => $fields,
			'extra'        => (object) $matched->extra_fields(),
			'page_url'     => $page,
			'referrer'     => $visit['referrer'],
			'visit'        => $visit,
			'meta'         => self::meta( $browser, $context ),
			'submitted_at' => $now,
		);
		$id   = Queue::add(
			array(
				'id'          => 'form_entry:' . $plugin . ':' . $form_id . ':' . $entry_id,
				'type'        => 'form_entry',
				'occurred_at' => $now,
				'data'        => $data,
			),
			array(
				'object_key' => 'form_entry:' . $plugin . ':' . $form_id,
				'label'      => 'form_entry',
				'summary'    => array(
					'form'  => (string) $name,
					'email' => '' !== $fields['email'] ? $fields['email'] : $fields['phone'],
				),
				'coalesce'   => false,
			)
		);
		if ( $id ) {
			Scheduler::send_at( time() );
		}
		return $id;
	}

	/**
	 * Nothing for Meta, and the CRM told to send Meta nothing.
	 *
	 * @return array
	 */
	public static function no_meta() {
		return array(
			'fbp'        => '',
			'fbc'        => '',
			'consent'    => 'denied',
			'ip'         => '',
			'user_agent' => '',
			'event_id'   => '',
		);
	}

	/**
	 * What the CRM may tell Meta of this entry: nothing unless the owner turned "Leads to Meta" on
	 * and the visitor did not say no; what says which browser it was, only with a yes.
	 *
	 * @param array $browser What Visit::browser() said.
	 * @param array $context ip and user_agent, when the form plugin knows them better than the request.
	 * @return array
	 */
	private static function meta( array $browser, array $context ) {
		if ( 'denied' === $browser['consent'] ) {
			return self::no_meta();
		}
		if ( 'granted' === $browser['consent'] ) {
			if ( ! empty( $context['ip'] ) && filter_var( $context['ip'], FILTER_VALIDATE_IP ) ) {
				$browser['ip'] = (string) $context['ip'];
			}
			if ( ! empty( $context['user_agent'] ) ) {
				$browser['user_agent'] = mb_substr( sanitize_text_field( (string) $context['user_agent'] ), 0, 512 );
			}
		}
		return array_merge( $browser, array( 'event_id' => Pixel::event_id() ) );
	}

	/**
	 * The page the form was sent from (the referrer of the plugin's own request), without its fragment.
	 *
	 * @return string
	 */
	private static function referring_page() {
		$referer = wp_get_raw_referer();
		if ( ! $referer ) {
			return '';
		}
		$url = esc_url_raw( strtok( $referer, '#' ), array( 'http', 'https' ) );
		return is_string( $url ) ? $url : '';
	}
}
