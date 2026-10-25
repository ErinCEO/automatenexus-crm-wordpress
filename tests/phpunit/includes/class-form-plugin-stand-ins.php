<?php
/**
 * Stand-ins for the parts of Contact Form 7 and Gravity Forms the plugin calls
 * (WPCF7_ContactForm, WPCF7_Submission, GFAPI), with the same methods and
 * shapes, for the tests of a site where those plugins are not installed.
 * WPForms, Elementor Pro and Fluent Forms hand their entries over as plain
 * values, which the tests build as those plugins do.
 *
 * phpcs:disable
 *
 * @package AutomateNexus\CRM\Tests
 */

if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
	class WPCF7_FormTag {
		public $type;
		public $basetype;
		public $name;
		public function __construct( $type, $name ) {
			$this->type     = $type;
			$this->basetype = rtrim( $type, '*' );
			$this->name     = $name;
		}
	}

	class WPCF7_ContactForm {
		public static $forms = array();
		private $id;
		private $title;
		private $tags;
		public function __construct( $id, $title, array $tags ) {
			$this->id    = $id;
			$this->title = $title;
			$this->tags  = $tags;
		}
		public function id() {
			return $this->id;
		}
		public function title() {
			return $this->title;
		}
		public function scan_form_tags() {
			return $this->tags;
		}
		public static function find( $args = array() ) {
			return self::$forms;
		}
	}

	class WPCF7_Submission {
		public static $instance = null;
		private $posted;
		private $meta;
		public function __construct( array $posted, array $meta ) {
			$this->posted = $posted;
			$this->meta   = $meta;
		}
		public static function get_instance() {
			return self::$instance;
		}
		public function get_posted_data() {
			return $this->posted;
		}
		public function get_meta( $name ) {
			return isset( $this->meta[ $name ] ) ? $this->meta[ $name ] : null;
		}
	}
}

if ( ! class_exists( 'GFAPI' ) ) {
	class GFAPI {
		public static $forms = array();
		public static function get_forms() {
			return self::$forms;
		}
	}
}
