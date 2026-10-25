<?php
/**
 * An entry's fields matched by type: email, name (or first and last name),
 * phone, company and message; everything else is kept under its label.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Field matching.
 */
final class Field_Matcher {

	/** Field types that carry nothing to keep. */
	const SKIP_TYPES = array( 'submit', 'hidden', 'html', 'captcha', 'recaptcha', 'hcaptcha', 'turnstile', 'quiz', 'acceptance', 'gdpr', 'gdpr-checkbox', 'password', 'file', 'file-upload', 'fileupload', 'upload', 'page', 'pagebreak', 'section', 'divider', 'step', 'honeypot', 'signature', 'consent', 'terms_and_condition', 'nps' );

	/**
	 * The matched fields.
	 *
	 * @var array<string,string>
	 */
	private $fields = array(
		'email'      => '',
		'first_name' => '',
		'last_name'  => '',
		'name'       => '',
		'phone'      => '',
		'company'    => '',
		'message'    => '',
	);

	/**
	 * Everything else, by label.
	 *
	 * @var array<string,string>
	 */
	private $extra = array();

	/**
	 * Adds a field of the entry.
	 *
	 * @param string       $type  The plugin's type of the field (email, tel, textarea, text, name …).
	 * @param string       $label The field's label (or name).
	 * @param string|array $value Its value.
	 * @param string       $name  The field's name in the form, when it says more than its label.
	 * @return void
	 */
	public function add( $type, $label, $value, $name = '' ) {
		$type  = strtolower( (string) $type );
		$value = self::text( $value );
		if ( '' === $value || in_array( $type, self::SKIP_TYPES, true ) ) {
			return;
		}
		$label = trim( wp_strip_all_tags( (string) $label ) );
		$probe = strtolower( $label . ' ' . $name );

		switch ( true ) {
			case in_array( $type, array( 'email', 'input_email' ), true ):
				$email = sanitize_email( $value );
				if ( '' === $this->fields['email'] && is_email( $email ) ) {
					$this->fields['email'] = $email;
					return;
				}
				break;
			case in_array( $type, array( 'tel', 'phone', 'phone_number', 'input_phone' ), true ):
				if ( '' === $this->fields['phone'] ) {
					$this->fields['phone'] = mb_substr( $value, 0, 40 );
					return;
				}
				break;
			case in_array( $type, array( 'textarea', 'message', 'input_textarea' ), true ):
				if ( '' === $this->fields['message'] ) {
					$this->fields['message'] = mb_substr( $value, 0, 5000 );
					return;
				}
				break;
			case in_array( $type, array( 'text', 'input_text', 'name', 'input_name', 'first_name', 'last_name', '' ), true ):
				if ( $this->match_by_label( $type, $probe, $value ) ) {
					return;
				}
				break;
		}

		if ( '' === $this->fields['email'] && is_email( $value ) && preg_match( '/e-?mail/', $probe ) ) {
			$this->fields['email'] = sanitize_email( $value );
			return;
		}
		$this->extra( '' !== $label ? $label : ( '' !== $name ? $name : $type ), $value );
	}

	/**
	 * Adds a first and a last name given apart (a name field with parts).
	 *
	 * @param string $first The first name.
	 * @param string $last  The last name.
	 * @return void
	 */
	public function add_name_parts( $first, $last ) {
		$first = self::text( $first );
		$last  = self::text( $last );
		if ( '' !== $first && '' === $this->fields['first_name'] ) {
			$this->fields['first_name'] = mb_substr( $first, 0, 100 );
		}
		if ( '' !== $last && '' === $this->fields['last_name'] ) {
			$this->fields['last_name'] = mb_substr( $last, 0, 100 );
		}
	}

	/**
	 * A text field matched by what its label says.
	 *
	 * @param string $type  The field's type.
	 * @param string $probe Its label and name, lower case.
	 * @param string $value Its value.
	 * @return bool Whether it was matched.
	 */
	private function match_by_label( $type, $probe, $value ) {
		$rules = array(
			'email'      => '/\be-?mail\b/',
			'phone'      => '/\b(phone|tel|telephone|mobile|cell|whatsapp)\b/',
			'company'    => '/\b(company|organi[sz]ation|business|firm|employer)\b/',
			'first_name' => '/\b(first|given|fore)[ _-]?name\b|\bfname\b/',
			'last_name'  => '/\b(last|family|sur)[ _-]?name\b|\bsurname\b|\blname\b/',
			'name'       => '/\bname\b/',
			'message'    => '/\b(message|comment|comments|enquiry|inquiry|question|details|notes?)\b/',
		);
		if ( 'first_name' === $type ) {
			$rules = array( 'first_name' => '/./' );
		} elseif ( 'last_name' === $type ) {
			$rules = array( 'last_name' => '/./' );
		} elseif ( in_array( $type, array( 'name', 'input_name' ), true ) ) {
			$rules = array_merge( array( 'name' => '/./' ), $rules );
		}
		foreach ( $rules as $field => $pattern ) {
			if ( ! preg_match( $pattern, $probe ) || '' !== $this->fields[ $field ] ) {
				continue;
			}
			if ( 'email' === $field ) {
				if ( ! is_email( $value ) ) {
					continue;
				}
				$value = sanitize_email( $value );
			}
			$this->fields[ $field ] = mb_substr( $value, 0, 'message' === $field ? 5000 : ( 'phone' === $field ? 40 : 200 ) );
			return true;
		}
		return false;
	}

	/**
	 * Keeps a field under its label.
	 *
	 * @param string $label The label.
	 * @param string $value The value.
	 * @return void
	 */
	public function extra( $label, $value ) {
		$label = mb_substr( trim( (string) $label ), 0, 120 );
		$value = self::text( $value );
		if ( '' === $label || '' === $value || count( $this->extra ) >= 50 ) {
			return;
		}
		$base = $label;
		$n    = 2;
		while ( isset( $this->extra[ $label ] ) ) {
			$label = $base . ' (' . $n . ')';
			++$n;
		}
		$this->extra[ $label ] = mb_substr( $value, 0, 2000 );
	}

	/**
	 * The matched fields, as the contract names them.
	 *
	 * @return array<string,string>
	 */
	public function fields() {
		$fields = $this->fields;
		if ( '' === $fields['name'] && ( '' !== $fields['first_name'] || '' !== $fields['last_name'] ) ) {
			$fields['name'] = trim( $fields['first_name'] . ' ' . $fields['last_name'] );
		}
		return $fields;
	}

	/**
	 * Everything else, by label.
	 *
	 * @return array<string,string>
	 */
	public function extra_fields() {
		return $this->extra;
	}

	/**
	 * A value as text: a list joined with commas, tags taken out, trimmed.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	public static function text( $value ) {
		if ( is_array( $value ) ) {
			$value = implode( ', ', array_filter( array_map( array( __CLASS__, 'text' ), $value ), 'strlen' ) );
		}
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return trim( sanitize_textarea_field( (string) $value ) );
	}
}
