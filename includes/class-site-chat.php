<?php
/**
 * The CRM's site chat (its Messenger) on every page or on chosen pages:
 * {APP}/messenger.js with the account's chat key.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * Site chat.
 */
final class Site_Chat {

	const HANDLE = 'ancrm-messenger';

	/**
	 * Hooks the chat.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'script_loader_tag', array( __CLASS__, 'add_key' ), 10, 2 );
	}

	/**
	 * Whether the chat shows on this page.
	 *
	 * @return bool
	 */
	public static function shows_here() {
		if ( ! Connection::is_connected() || ! Settings::tool( 'chat' ) ) {
			return false;
		}
		$messenger = Connection::messenger();
		if ( '' === $messenger['key'] || ! $messenger['enabled'] ) {
			return false;
		}
		if ( 'pages' !== Settings::tool( 'chat_where' ) ) {
			return true;
		}
		$pages = Settings::tool( 'chat_pages' );
		return $pages && is_page( $pages );
	}

	/**
	 * The chat's script.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( ! self::shows_here() ) {
			return;
		}
		// What the chat may be told of the page and the visitor (assets/js/consent.js).
		wp_enqueue_script( Consent::SCRIPT );
		wp_add_inline_script(
			Consent::SCRIPT,
			'window.ancrmChat = ' . wp_json_encode(
				array(
					'leads'       => (bool) Settings::tool( 'meta_leads' ),
					'capture'     => (bool) Settings::tool( 'capture' ),
					'askInEurope' => (bool) Connection::pixel()['ask_in_europe'],
				)
			) . ';',
			'before'
		);
		wp_enqueue_script(
			self::HANDLE,
			Endpoints::messenger_script(),
			array(),
			ANCRM_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'async',
			)
		);
	}

	/**
	 * The chat key on the chat's script tag (data-key), as the CRM's install code has it, and
	 * data-consent="ask": the chat asks the page what it may be told, and until it answers passes
	 * on no ad tags and tells Meta nothing.
	 *
	 * @param string $tag    The tag.
	 * @param string $handle The script's handle.
	 * @return string
	 */
	public static function add_key( $tag, $handle ) {
		if ( self::HANDLE !== $handle ) {
			return $tag;
		}
		$key = Connection::messenger()['key'];
		if ( '' === $key || false !== strpos( $tag, 'data-key=' ) ) {
			return $tag;
		}
		return preg_replace( '/<script\b/', '<script data-key="' . esc_attr( $key ) . '" data-consent="ask"', $tag, 1 );
	}
}
