<?php
/**
 * One answer of the CRM's wordpress-site function.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * What the CRM answered, or why it could not be asked.
 */
final class Api_Response {

	/**
	 * The HTTP status, 0 when the CRM could not be reached.
	 *
	 * @var int
	 */
	public $status = 0;

	/**
	 * The answer's body ({"ok": true, …}), empty when there was none.
	 *
	 * @var array
	 */
	public $data = array();

	/**
	 * The error's code (key_invalid, plan_inactive, …), '' when the call worked.
	 *
	 * @var string
	 */
	public $code = '';

	/**
	 * A sentence a person can read, '' when the call worked.
	 *
	 * @var string
	 */
	public $message = '';

	/**
	 * Seconds to wait before calling again (429), 0 when none was given.
	 *
	 * @var int
	 */
	public $retry_after = 0;

	/**
	 * An answer.
	 *
	 * @param int    $status      The HTTP status.
	 * @param array  $data        The decoded body.
	 * @param string $code        The error code.
	 * @param string $message     The error's sentence.
	 * @param int    $retry_after Seconds to wait.
	 */
	public function __construct( $status, array $data = array(), $code = '', $message = '', $retry_after = 0 ) {
		$this->status      = (int) $status;
		$this->data        = $data;
		$this->code        = (string) $code;
		$this->message     = (string) $message;
		$this->retry_after = max( 0, (int) $retry_after );
	}

	/**
	 * Whether the CRM did what was asked.
	 *
	 * @return bool
	 */
	public function ok() {
		return 200 === $this->status && ! empty( $this->data['ok'] );
	}

	/**
	 * Whether the CRM could not be reached or failed on its side (worth trying again later).
	 *
	 * @return bool
	 */
	public function is_temporary() {
		return 0 === $this->status || $this->status >= 500 || ( 200 === $this->status && empty( $this->data['ok'] ) );
	}

	/**
	 * A value of the answer.
	 *
	 * @param string $name    The key.
	 * @param mixed  $fallback What to return when it is missing.
	 * @return mixed
	 */
	public function get( $name, $fallback = null ) {
		return array_key_exists( $name, $this->data ) ? $this->data[ $name ] : $fallback;
	}
}
