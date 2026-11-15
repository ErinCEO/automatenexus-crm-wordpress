<?php
/**
 * Entries of the site's own form plugins as `form_entry` events, shaped as the
 * contract says: fields matched by type, the rest kept under their labels.
 *
 * @package AutomateNexus\CRM\Tests
 */

namespace AutomateNexus\CRM\Tests;

require_once __DIR__ . '/includes/class-form-plugin-stand-ins.php';

use AutomateNexus\CRM\Forms\Contact_Form_7;
use AutomateNexus\CRM\Forms\Elementor_Forms;
use AutomateNexus\CRM\Forms\Field_Matcher;
use AutomateNexus\CRM\Forms\Fluent_Forms;
use AutomateNexus\CRM\Forms\Form_Plugins;
use AutomateNexus\CRM\Forms\Gravity_Forms;
use AutomateNexus\CRM\Forms\WPForms;
use AutomateNexus\CRM\Sender;
use AutomateNexus\CRM\Settings;

/**
 * Form plugins.
 */
final class FormsTest extends Test_Case {

	public function set_up() {
		parent::set_up();
		$this->connect();
		$_SERVER['HTTP_REFERER']    = 'https://shop.test/contact/?utm_source=google';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh)';
		$_SERVER['REMOTE_ADDR']     = '203.0.113.9';
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_USER_AGENT'] );
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		\WPCF7_Submission::$instance = null;
		parent::tear_down();
	}

	/**
	 * The one entry sent.
	 *
	 * @return array
	 */
	private function sent_entry() {
		Sender::run();
		$events = $this->sent_events( 'form_entry' );
		$this->assertCount( 1, $events );
		return $events[0];
	}

	public function test_fields_are_matched_by_type_and_label() {
		$m = new Field_Matcher();
		$m->add( 'email', 'Your email', 'ANA@Example.com ' );
		$m->add( 'tel', 'Mobile', '+44 7700 900123' );
		$m->add( 'text', 'Company name', 'Northwind Studio' );
		$m->add( 'text', 'First name', 'Ana' );
		$m->add( 'text', 'Surname', 'Silva' );
		$m->add( 'textarea', 'Tell us about your day', 'June, 120 guests.' );
		$m->add( 'select', 'Budget', array( '£2k–£5k' ) );
		$m->add( 'checkbox', 'Services', array( 'Bouquets', 'Arches' ) );
		$m->add( 'hidden', 'utm_source', 'x' );
		$m->add( 'acceptance', 'I agree', '1' );
		$m->add( 'text', 'Empty', '   ' );
		$this->assertSame(
			array(
				'email'      => 'ANA@Example.com',
				'first_name' => 'Ana',
				'last_name'  => 'Silva',
				'name'       => 'Ana Silva',
				'phone'      => '+44 7700 900123',
				'company'    => 'Northwind Studio',
				'message'    => 'June, 120 guests.',
			),
			$m->fields()
		);
		$this->assertSame(
			array(
				'Budget'   => '£2k–£5k',
				'Services' => 'Bouquets, Arches',
			),
			$m->extra_fields()
		);
	}

	public function test_contact_form_7_entries_go_with_the_contracts_shape() {
		$form = new \WPCF7_ContactForm(
			12,
			'Contact us',
			array(
				new \WPCF7_FormTag( 'text*', 'your-name' ),
				new \WPCF7_FormTag( 'email*', 'your-email' ),
				new \WPCF7_FormTag( 'tel', 'your-phone' ),
				new \WPCF7_FormTag( 'text', 'your-subject' ),
				new \WPCF7_FormTag( 'textarea', 'your-message' ),
				new \WPCF7_FormTag( 'submit', '' ),
			)
		);
		\WPCF7_Submission::$instance = new \WPCF7_Submission(
			array(
				'your-name'    => 'Ana Silva',
				'your-email'   => 'ana@example.com',
				'your-phone'   => '555 0100',
				'your-subject' => 'Wedding in June',
				'your-message' => 'Can you do peonies?',
			),
			array(
				'url'        => 'https://shop.test/contact/',
				'remote_ip'  => '198.51.100.7',
				'user_agent' => 'Mozilla/5.0 (iPhone)',
			)
		);
		Contact_Form_7::on_sent( $form );
		$event = $this->sent_entry();

		$this->assertMatchesRegularExpression( '/^form_entry:cf7:12:[0-9a-f-]{36}$/', $event['id'] );
		$data = $event['data'];
		$this->assertSame( array( 'plugin', 'form_id', 'form_name', 'entry_id', 'fields', 'extra', 'page_url', 'referrer', 'visit', 'meta', 'submitted_at' ), array_keys( $data ) );
		$this->assertSame( 'cf7', $data['plugin'] );
		$this->assertSame( '12', $data['form_id'] );
		$this->assertSame( 'Contact us', $data['form_name'] );
		$this->assertSame( array( 'email', 'first_name', 'last_name', 'name', 'phone', 'company', 'message' ), array_keys( $data['fields'] ) );
		$this->assertSame( 'Ana Silva', $data['fields']['name'] );
		$this->assertSame( 'ana@example.com', $data['fields']['email'] );
		$this->assertSame( '555 0100', $data['fields']['phone'] );
		$this->assertSame( 'Can you do peonies?', $data['fields']['message'] );
		$this->assertSame( array( 'Your subject' => 'Wedding in June' ), $data['extra'] );
		$this->assertSame( 'https://shop.test/contact/', $data['page_url'] );
		$this->assertSame( array( 'fbp', 'fbc', 'consent', 'ip', 'user_agent', 'event_id' ), array_keys( $data['meta'] ) );
		$this->assertSame( '198.51.100.7', $data['meta']['ip'] );
		$this->assertSame( 'Mozilla/5.0 (iPhone)', $data['meta']['user_agent'] );
		$this->assertMatchesRegularExpression( '/^ancrm_[0-9a-f]{32}$/', $data['meta']['event_id'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $data['submitted_at'] );
		$this->assertSame( 'form_entry', $this->queue_rows()[0]->label );
	}

	public function test_wpforms_entries_split_the_name_and_keep_the_entry_id() {
		WPForms::on_complete(
			array(
				1 => array(
					'name'  => 'Name',
					'value' => 'Sam Ortiz',
					'id'    => 1,
					'type'  => 'name',
					'first' => 'Sam',
					'last'  => 'Ortiz',
				),
				2 => array(
					'name'  => 'Email',
					'value' => 'sam@example.com',
					'id'    => 2,
					'type'  => 'email',
				),
				3 => array(
					'name'  => 'Wedding date',
					'value' => '06/14/2027',
					'id'    => 3,
					'type'  => 'date-time',
				),
			),
			array(),
			array(
				'id'       => 44,
				'settings' => array( 'form_title' => 'Wedding enquiry' ),
			),
			901
		);
		$event = $this->sent_entry();
		$this->assertSame( 'form_entry:wpforms:44:901', $event['id'] );
		$this->assertSame( 'Sam', $event['data']['fields']['first_name'] );
		$this->assertSame( 'Ortiz', $event['data']['fields']['last_name'] );
		$this->assertSame( 'Sam Ortiz', $event['data']['fields']['name'] );
		$this->assertSame( array( 'Wedding date' => '06/14/2027' ), $event['data']['extra'] );
		$this->assertSame( 'https://shop.test/contact/?utm_source=google', $event['data']['page_url'] );
		$this->assertSame( '203.0.113.9', $event['data']['meta']['ip'] );
	}

	public function test_gravity_forms_entries_read_name_inputs_and_skip_spam() {
		$form  = array(
			'id'     => 3,
			'title'  => 'Quote request',
			'fields' => array(
				(object) array(
					'id'     => 1,
					'type'   => 'name',
					'label'  => 'Name',
					'inputs' => array(),
				),
				(object) array(
					'id'    => 2,
					'type'  => 'email',
					'label' => 'Email',
				),
				(object) array(
					'id'    => 3,
					'type'  => 'text',
					'label' => 'Organisation',
				),
				(object) array(
					'id'    => 4,
					'type'  => 'number',
					'label' => 'Guests',
				),
			),
		);
		$entry = array(
			'id'         => '77',
			'status'     => 'active',
			'1.3'        => 'Lee',
			'1.6'        => 'Park',
			'2'          => 'lee@example.com',
			'3'          => 'Park Events',
			'4'          => '80',
			'source_url' => 'https://shop.test/quote/',
			'ip'         => '192.0.2.44',
			'user_agent' => 'Mozilla/5.0 (Windows)',
		);
		Gravity_Forms::on_submission( array_merge( $entry, array( 'status' => 'spam' ) ), $form );
		Sender::run();
		$this->assertSame( array(), $this->sent_events( 'form_entry' ) );

		Gravity_Forms::on_submission( $entry, $form );
		$event = $this->sent_entry();
		$this->assertSame( 'form_entry:gravityforms:3:77', $event['id'] );
		$this->assertSame( 'Lee', $event['data']['fields']['first_name'] );
		$this->assertSame( 'Park', $event['data']['fields']['last_name'] );
		$this->assertSame( 'Park Events', $event['data']['fields']['company'] );
		$this->assertSame( array( 'Guests' => '80' ), $event['data']['extra'] );
		$this->assertSame( 'https://shop.test/quote/', $event['data']['page_url'] );
		$this->assertSame( '192.0.2.44', $event['data']['meta']['ip'] );
	}

	public function test_elementor_forms_are_known_by_page_and_widget() {
		$_POST['post_id'] = '120';
		$record           = new class() {
			/**
			 * A record's value.
			 *
			 * @param string $name The value.
			 * @return mixed
			 */
			public function get( $name ) {
				$values = array(
					'fields' => array(
						'name'    => array(
							'id'        => 'name',
							'type'      => 'text',
							'title'     => 'Name',
							'value'     => 'Kim Lee',
							'raw_value' => 'Kim Lee',
						),
						'email'   => array(
							'id'        => 'email',
							'type'      => 'email',
							'title'     => 'Email',
							'value'     => 'kim@example.com',
							'raw_value' => 'kim@example.com',
						),
						'message' => array(
							'id'        => 'message',
							'type'      => 'textarea',
							'title'     => 'Message',
							'value'     => 'Hello',
							'raw_value' => 'Hello',
						),
					),
					'meta'   => array(
						'page_url' => array(
							'title' => 'Page URL',
							'value' => 'https://shop.test/about/',
						),
					),
				);
				return isset( $values[ $name ] ) ? $values[ $name ] : null;
			}

			/**
			 * A form setting.
			 *
			 * @param string $name The setting.
			 * @return string
			 */
			public function get_form_settings( $name ) {
				return 'id' === $name ? '3f9a2c1' : 'Newsletter';
			}
		};
		Elementor_Forms::on_record( $record );
		unset( $_POST['post_id'] );
		$event = $this->sent_entry();
		$this->assertMatchesRegularExpression( '/^form_entry:elementor:120-3f9a2c1:[0-9a-f-]{36}$/', $event['id'] );
		$this->assertSame( '120-3f9a2c1', $event['data']['form_id'] );
		$this->assertSame( 'Newsletter', $event['data']['form_name'] );
		$this->assertSame( 'Kim Lee', $event['data']['fields']['name'] );
		$this->assertSame( 'Hello', $event['data']['fields']['message'] );
		$this->assertSame( 'https://shop.test/about/', $event['data']['page_url'] );
	}

	public function test_fluent_forms_entries_use_the_forms_labels() {
		$form = (object) array(
			'id'          => 5,
			'title'       => 'Book a tasting',
			'form_fields' => wp_json_encode(
				array(
					'fields' => array(
						array(
							'element'    => 'input_name',
							'attributes' => array( 'name' => 'names' ),
							'settings'   => array( 'label' => 'Name' ),
						),
						array(
							'element' => 'container',
							'columns' => array(
								array(
									'fields' => array(
										array(
											'element'    => 'input_email',
											'attributes' => array( 'name' => 'email' ),
											'settings'   => array( 'label' => 'Email' ),
										),
										array(
											'element'    => 'phone',
											'attributes' => array( 'name' => 'phone' ),
											'settings'   => array( 'label' => 'Phone' ),
										),
									),
								),
							),
						),
						array(
							'element'    => 'select',
							'attributes' => array( 'name' => 'dropdown' ),
							'settings'   => array( 'label' => 'Preferred day' ),
						),
					),
				)
			),
		);
		Fluent_Forms::on_inserted(
			31,
			array(
				'names'                   => array(
					'first_name' => 'Ola',
					'last_name'  => 'Nordmann',
				),
				'email'                   => 'ola@example.com',
				'phone'                   => '+47 22 00 00 00',
				'dropdown'                => 'Saturday',
				'_fluentform_5_fluentformnonce' => 'abc',
				'_wp_http_referer'        => '/tasting/',
			),
			$form
		);
		$event = $this->sent_entry();
		$this->assertSame( 'form_entry:fluentforms:5:31', $event['id'] );
		$this->assertSame( 'Ola', $event['data']['fields']['first_name'] );
		$this->assertSame( 'Nordmann', $event['data']['fields']['last_name'] );
		$this->assertSame( '+47 22 00 00 00', $event['data']['fields']['phone'] );
		$this->assertSame( array( 'Preferred day' => 'Saturday' ), $event['data']['extra'] );
	}

	public function test_an_unticked_form_and_an_entry_without_email_or_phone_are_not_sent() {
		Settings::save_tools( array_merge( Settings::tools(), array( 'forms_off' => array( 'wpforms:44' ) ) ) );
		$this->assertFalse( Form_Plugins::sends( 'wpforms', '44' ) );
		$this->assertTrue( Form_Plugins::sends( 'wpforms', '45' ) );

		$m = new Field_Matcher();
		$m->add( 'text', 'Name', 'No contact' );
		$this->assertSame( 0, Form_Plugins::send( 'wpforms', '45', 'Feedback', '1', $m ) );
		$this->assertSame( array(), $this->queue_rows() );
	}

	public function test_no_entries_go_when_form_plugins_are_off_or_the_site_is_not_connected() {
		Settings::save_store( array_merge( Settings::store(), array( 'form_plugins' => false ) ) );
		$this->assertFalse( Form_Plugins::sends( 'cf7', '12' ) );
		Settings::save_store( array_merge( Settings::store(), array( 'form_plugins' => true ) ) );
		\AutomateNexus\CRM\Connection::forget();
		$this->assertFalse( Form_Plugins::sends( 'cf7', '12' ) );
	}

	public function test_site_tools_list_every_form() {
		\WPCF7_ContactForm::$forms = array( new \WPCF7_ContactForm( 12, 'Contact us', array() ) );
		\GFAPI::$forms             = array(
			array(
				'id'    => 3,
				'title' => 'Quote request',
			),
		);
		$keys = wp_list_pluck( Form_Plugins::all_forms(), 'key' );
		\WPCF7_ContactForm::$forms = array();
		\GFAPI::$forms             = array();
		$this->assertContains( 'cf7:12', $keys );
		$this->assertContains( 'gravityforms:3', $keys );
	}

	public function test_contact_form_7_entries_go_also_when_the_sites_email_failed() {
		$this->assertNotFalse( has_action( 'wpcf7_mail_failed', array( \AutomateNexus\CRM\Forms\Contact_Form_7::class, 'on_sent' ) ) );
	}
}
