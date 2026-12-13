<?php
/**
 * A stand-in for the WP Consent API plugin's two functions the plugin reads,
 * answering as that plugin does: with no consent type set (no cookie plugin),
 * everything counts as allowed.
 *
 * phpcs:disable
 *
 * @package AutomateNexus\CRM\Tests
 */

if ( ! function_exists( 'wp_has_consent' ) ) {
	function wp_get_consent_type() {
		return apply_filters( 'wp_get_consent_type', false );
	}

	function wp_has_consent( $category ) {
		return ! wp_get_consent_type() || in_array( $category, (array) apply_filters( 'ancrm_tests_allowed', array( 'functional' ) ), true );
	}
}
