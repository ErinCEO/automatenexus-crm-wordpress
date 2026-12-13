<?php
/**
 * Starts the plugin: what runs on every request, in the admin, on the site
 * and, when WooCommerce is active, in the store.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin.
 */
final class Plugin {

	/**
	 * The one instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * The plugin.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hooks what must be hooked before the other plugins load.
	 *
	 * @return void
	 */
	public function boot() {
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_woocommerce_features' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'loaded' ) );
	}

	/**
	 * Says which WooCommerce features this plugin works with: the order tables
	 * (it reads and writes orders only through WooCommerce's own functions) and
	 * the block cart and checkout.
	 *
	 * @return void
	 */
	public static function declare_woocommerce_features() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ANCRM_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', ANCRM_FILE, true );
		}
	}

	/**
	 * Everything else, once every plugin has loaded.
	 *
	 * @return void
	 */
	public static function loaded() {
		Installer::maybe_upgrade();

		Consent::register();
		Sender::register();
		Connect::register();
		Embeds::register();
		Site_Chat::register();
		Visit::register();
		Pixel::register();
		Privacy::register();
		Forms\Form_Plugins::register();

		if ( class_exists( 'WooCommerce' ) ) {
			Woo\Store::register();
		}

		if ( is_admin() ) {
			Admin::register();
			Notices::register();
		}

		add_action( Scheduler::DAILY, array( __CLASS__, 'daily' ) );
		add_action( 'init', array( 'AutomateNexus\CRM\Scheduler', 'ensure_recurring' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy_text' ) );
	}

	/**
	 * Once a day: tidy the log, ask the CRM about the site, send settings that did not go.
	 *
	 * @return void
	 */
	public static function daily() {
		Queue::tidy();
		if ( class_exists( 'WooCommerce' ) ) {
			Woo\Carts::tidy();
		}
		if ( '' === Connection::key() ) {
			return;
		}
		Connection::refresh( true );
		if ( ! Connection::is_connected() ) {
			return;
		}
		Settings::follow_other_meta_plugin();
		Settings::push_if_unsent();
		$next = Queue::next_due();
		if ( $next ) {
			Scheduler::send_at( $next );
		}
	}

	/**
	 * Suggested words for the site's privacy policy (Settings, Privacy).
	 *
	 * @return void
	 */
	public static function privacy_policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<p class="privacy-policy-tutorial">' . esc_html__( 'AutomateNexus CRM is the customer relationship manager this site is connected to. Adjust these suggestions to what you turned on.', 'automatenexus-crm' ) . '</p>';
		$text .= '<p>' . esc_html__( 'When you fill in a form, book a time or chat with us on this site, what you enter goes to our customer relationship manager, AutomateNexus CRM. When you buy from our store, or type your email address at checkout, your order or cart (your name, email address, phone number, billing address and what you bought) is sent to it too.', 'automatenexus-crm' ) . '</p>';
		$text .= '<p>' . esc_html__( 'If ad and visit capture is on: to know which advertisement or campaign brought you here, this site keeps the address you first arrived at, the page you came from and any advertising click or campaign tags in a cookie named ancrm_visit for 90 days, and sends them with your form entry or order.', 'automatenexus-crm' ) . '</p>';
		$text .= '<p>' . esc_html__( 'If our Meta (Facebook) pixel is on, your browser loads it from connect.facebook.net; it keeps Meta\'s cookies _fbp and, when you came from a Meta ad, _fbc, and tells Meta which pages and products you viewed, what you put in the cart and, if sending purchases to Meta is on, what you bought. A cookie named ancrm_px lasts until you close the browser and lets the page tell the pixel what you just added to the cart. If sending purchases or leads to Meta is on, our customer relationship manager tells Meta of your purchase or enquiry with your name, email address, phone number and address in scrambled (hashed) form and, only if you allowed marketing cookies, Meta\'s browser cookies, your IP address and your browser.', 'automatenexus-crm' ) . '</p>';
		/* translators: %s: the address of AutomateNexus CRM's privacy policy. */
		$text .= '<p>' . sprintf( esc_html__( 'AutomateNexus CRM\'s privacy policy: %s', 'automatenexus-crm' ), esc_url( Endpoints::privacy() ) ) . '</p>';
		wp_add_privacy_policy_content( __( 'AutomateNexus CRM', 'automatenexus-crm' ), wp_kses_post( $text ) );
	}
}
