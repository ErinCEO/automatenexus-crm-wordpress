<?php
/**
 * The plugin's screens: its own menu item "AutomateNexus CRM" with Overview,
 * WooCommerce (when WooCommerce is active) and Site tools; and the forms they
 * post.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The admin screens.
 */
final class Admin {

	const SLUG       = 'automatenexus-crm';
	const SLUG_STORE = 'automatenexus-crm-woocommerce';
	const SLUG_TOOLS = 'automatenexus-crm-site-tools';

	/**
	 * The screens' hook names, once registered.
	 *
	 * @var string[]
	 */
	private static $hooks = array();

	/**
	 * Hooks the menu, the assets and the forms.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_ancrm_save_store', array( __CLASS__, 'save_store' ) );
		add_action( 'admin_post_ancrm_save_tools', array( __CLASS__, 'save_tools' ) );
		add_action( 'admin_post_ancrm_import', array( __CLASS__, 'import' ) );
		add_action( 'admin_post_ancrm_import_stop', array( __CLASS__, 'import_stop' ) );
		add_action( 'admin_post_ancrm_retry', array( __CLASS__, 'retry' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ANCRM_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * The menu item and its pages.
	 *
	 * @return void
	 */
	public static function menu() {
		self::$hooks['overview'] = add_menu_page(
			__( 'AutomateNexus CRM', 'automatenexus-crm' ),
			__( 'AutomateNexus CRM', 'automatenexus-crm' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render_overview' ),
			Brand::menu_icon(),
			58
		);
		add_submenu_page( self::SLUG, __( 'Overview', 'automatenexus-crm' ), __( 'Overview', 'automatenexus-crm' ), 'manage_options', self::SLUG, array( __CLASS__, 'render_overview' ) );
		if ( class_exists( 'WooCommerce' ) ) {
			self::$hooks['store'] = add_submenu_page( self::SLUG, __( 'WooCommerce', 'automatenexus-crm' ), __( 'WooCommerce', 'automatenexus-crm' ), 'manage_woocommerce', self::SLUG_STORE, array( __CLASS__, 'render_store' ) );
		}
		self::$hooks['tools'] = add_submenu_page( self::SLUG, __( 'Site tools', 'automatenexus-crm' ), __( 'Site tools', 'automatenexus-crm' ), 'manage_options', self::SLUG_TOOLS, array( __CLASS__, 'render_tools' ) );

		foreach ( self::$hooks as $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'on_load' ) );
		}
	}

	/**
	 * A "Settings" link on the Plugins screen.
	 *
	 * @param string[] $links The plugin's links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'automatenexus-crm' ) . '</a>' );
		return $links;
	}

	/**
	 * When one of the screens loads: ask the CRM about the site (cached ten minutes).
	 *
	 * @return void
	 */
	public static function on_load() {
		if ( '' !== Connection::key() ) {
			Connection::refresh();
			Settings::follow_other_meta_plugin();
			Settings::push_if_unsent();
		}
	}

	/**
	 * The screens' styles and script; also on a product's edit screen (its "AutomateNexus CRM" box).
	 *
	 * @param string $hook The screen's hook name.
	 * @return void
	 */
	public static function assets( $hook ) {
		$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$product = $screen && 'product' === $screen->id;
		if ( ! in_array( $hook, self::$hooks, true ) && ! $product ) {
			return;
		}
		wp_enqueue_style( 'ancrm-admin', ANCRM_URL . 'assets/css/admin.css', array(), ANCRM_VERSION );
		wp_enqueue_script( 'ancrm-admin', ANCRM_URL . 'assets/js/admin.js', array(), ANCRM_VERSION, true );
		wp_localize_script(
			'ancrm-admin',
			'ancrmAdmin',
			array(
				'confirmDisconnect' => __( 'Disconnect this site from AutomateNexus CRM? Its forms, chat and sync stop. What is already in the CRM stays.', 'automatenexus-crm' ),
				/* translators: %s: a tag's name. */
				'removeTag'         => __( 'Remove %s', 'automatenexus-crm' ),
				/* translators: %s: a tag's name. */
				'newTag'            => __( '%s (new)', 'automatenexus-crm' ),
			)
		);
	}

	/**
	 * Stops a form post from someone who may not make it, or from elsewhere.
	 *
	 * @param string $action     The nonce's action.
	 * @param string $capability The capability needed.
	 * @return void
	 */
	public static function check( $action, $capability = 'manage_options' ) {
		if ( ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'You are not allowed to change this.', 'automatenexus-crm' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * A message for the next screen this person sees.
	 *
	 * @param string $type    success, info, warning or error.
	 * @param string $message The sentence.
	 * @param string $extra   connect_again to offer Connect beside it.
	 * @return void
	 */
	public static function flash( $type, $message, $extra = '' ) {
		set_transient(
			'ancrm_flash_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
				'extra'   => $extra,
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * The message left for this screen, once.
	 *
	 * @return array|null
	 */
	public static function take_flash() {
		$name  = 'ancrm_flash_' . get_current_user_id();
		$flash = get_transient( $name );
		if ( ! is_array( $flash ) ) {
			return null;
		}
		delete_transient( $name );
		return $flash;
	}

	/**
	 * Overview.
	 *
	 * @return void
	 */
	public static function render_overview() {
		self::page( 'overview' );
	}

	/**
	 * WooCommerce.
	 *
	 * @return void
	 */
	public static function render_store() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		self::page( 'store' );
	}

	/**
	 * Site tools.
	 *
	 * @return void
	 */
	public static function render_tools() {
		self::page( 'tools' );
	}

	/**
	 * A screen: the header, the tabs, then the screen's own view, or Connect
	 * when the site is not connected.
	 *
	 * @param string $tab overview, store or tools.
	 * @return void
	 */
	private static function page( $tab ) {
		$connected = Connection::is_connected();
		$flash     = self::take_flash();
		echo '<div class="wrap ancrm-wrap">';
		self::view(
			'header',
			array(
				'tab'       => $tab,
				'connected' => $connected,
			)
		);
		self::view( 'notices', array( 'flash' => $flash ) );
		if ( ! $connected ) {
			self::view( 'connect', array() );
		} else {
			self::view( $tab, array() );
		}
		echo '</div>';
	}

	/**
	 * Includes a view with its variables.
	 *
	 * @param string $name The view (includes/admin/views/{name}.php).
	 * @param array  $vars Its variables.
	 * @return void
	 */
	public static function view( $name, array $vars ) {
		$file = ANCRM_DIR . 'includes/admin/views/' . $name . '.php';
		if ( ! is_readable( $file ) ) {
			return;
		}
		$ancrm = $vars;
		include $file;
	}

	/**
	 * The address of one of the screens.
	 *
	 * @param string $tab  overview, store or tools.
	 * @param array  $args More of its query.
	 * @return string
	 */
	public static function url( $tab = 'overview', array $args = array() ) {
		$slugs = array(
			'overview' => self::SLUG,
			'store'    => self::SLUG_STORE,
			'tools'    => self::SLUG_TOOLS,
		);
		$slug  = isset( $slugs[ $tab ] ) ? $slugs[ $tab ] : self::SLUG;
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Saves the WooCommerce screen.
	 *
	 * @return void
	 */
	public static function save_store() {
		self::check( 'ancrm_save_store', 'manage_woocommerce' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in self::check().
		$store                 = Settings::store();
		$store['sync']         = array(
			'customers' => ! empty( $_POST['sync_customers'] ),
			'orders'    => ! empty( $_POST['sync_orders'] ),
			'carts'     => ! empty( $_POST['sync_carts'] ),
		);
		$store['cart_minutes'] = isset( $_POST['cart_minutes'] ) ? absint( $_POST['cart_minutes'] ) : 60;
		$to_meta               = ! empty( $_POST['meta_purchases'] );
		$buyer                 = isset( $_POST['buyer_tags'] ) && is_array( $_POST['buyer_tags'] ) ? map_deep( wp_unslash( $_POST['buyer_tags'] ), 'sanitize_text_field' ) : array();
		$cart                  = isset( $_POST['cart_tags'] ) && is_array( $_POST['cart_tags'] ) ? map_deep( wp_unslash( $_POST['cart_tags'] ), 'sanitize_text_field' ) : array();
		$range                 = isset( $_POST['history_range'] ) ? sanitize_key( wp_unslash( $_POST['history_range'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$minutes_given       = $store['cart_minutes'];
		$refs                = Tags::resolve( array_merge( Settings::clean_tag_refs( $buyer ), Settings::clean_tag_refs( $cart ) ) );
		$store['buyer_tags'] = Tags::map_refs( Settings::clean_tag_refs( $buyer ), $refs );
		$store['cart_tags']  = Tags::map_refs( Settings::clean_tag_refs( $cart ), $refs );

		if ( '' !== $range ) {
			Woo\History::set_range( $range );
		}

		Settings::save_tools( array_merge( Settings::tools(), array( 'meta_purchases' => $to_meta ) ) );
		$sent = Settings::save_store( $store );
		$kept = Settings::store();
		if ( $kept['cart_minutes'] !== $minutes_given ) {
			/* translators: %d: minutes. */
			self::flash( 'warning', sprintf( __( 'Saved. A cart counts as left after 15 to 1,440 minutes, so it is now %d.', 'automatenexus-crm' ), $kept['cart_minutes'] ) );
		} elseif ( $sent ) {
			self::flash( 'success', __( 'Saved. The CRM has the change.', 'automatenexus-crm' ) );
		} else {
			self::flash( 'warning', __( 'Saved here. The CRM could not be reached, so it gets the change as soon as it can be.', 'automatenexus-crm' ) );
		}
		wp_safe_redirect( self::url( 'store' ) );
		exit;
	}

	/**
	 * Saves the Site tools screen.
	 *
	 * @return void
	 */
	public static function save_tools() {
		self::check( 'ancrm_save_tools' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in self::check().
		$pages = isset( $_POST['chat_pages'] ) && is_array( $_POST['chat_pages'] ) ? array_map( 'absint', $_POST['chat_pages'] ) : array();
		$shown = isset( $_POST['forms_shown'] ) && is_array( $_POST['forms_shown'] ) ? map_deep( wp_unslash( $_POST['forms_shown'] ), 'sanitize_text_field' ) : array();
		$on    = isset( $_POST['forms_on'] ) && is_array( $_POST['forms_on'] ) ? map_deep( wp_unslash( $_POST['forms_on'] ), 'sanitize_text_field' ) : array();
		$tools = array(
			'chat'       => ! empty( $_POST['chat'] ),
			'chat_where' => isset( $_POST['chat_where'] ) && 'pages' === $_POST['chat_where'] ? 'pages' : 'all',
			'chat_pages' => $pages,
			'pixel'      => ! empty( $_POST['pixel'] ),
			'capture'    => ! empty( $_POST['capture'] ),
			'meta_leads' => ! empty( $_POST['meta_leads'] ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// Forms on this screen that were left unticked are off; forms not shown keep what they had.
		$off   = Settings::tool( 'forms_off' );
		$shown = array_filter( array_map( array( 'AutomateNexus\CRM\Settings', 'clean_form_key' ), $shown ) );
		$on    = array_filter( array_map( array( 'AutomateNexus\CRM\Settings', 'clean_form_key' ), $on ) );
		$off   = array_diff( $off, $shown );
		foreach ( $shown as $key ) {
			if ( ! in_array( $key, $on, true ) ) {
				$off[] = $key;
			}
		}
		$tools['forms_off'] = array_values( $off );

		Settings::save_tools( array_merge( Settings::tools(), $tools ) );

		if ( 'pages' === $tools['chat_where'] && $tools['chat'] && ! Settings::tool( 'chat_pages' ) ) {
			self::flash( 'warning', __( 'Saved. Choose at least one page for the chat, or show it on every page.', 'automatenexus-crm' ) );
		} else {
			self::flash( 'success', __( 'Saved.', 'automatenexus-crm' ) );
		}
		wp_safe_redirect( self::url( 'tools' ) );
		exit;
	}

	/**
	 * "Import" past orders.
	 *
	 * @return void
	 */
	public static function import() {
		self::check( 'ancrm_import', 'manage_woocommerce' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in self::check().
		$range = isset( $_POST['history_range'] ) ? sanitize_key( wp_unslash( $_POST['history_range'] ) ) : '';
		if ( '' !== $range ) {
			Woo\History::set_range( $range );
		}
		if ( 'none' === Woo\History::range() ) {
			self::flash( 'info', __( 'Choose how far back to bring past orders in.', 'automatenexus-crm' ) );
		} elseif ( ! Connection::is_connected() ) {
			self::flash( 'error', __( 'Connect this site first.', 'automatenexus-crm' ) );
		} else {
			Woo\History::start( Woo\History::range() );
			self::flash( 'success', __( 'Bringing past orders in. They go quietly: no workflows start and nothing is sent to Meta.', 'automatenexus-crm' ) );
		}
		wp_safe_redirect( self::url( 'store' ) );
		exit;
	}

	/**
	 * "Stop" the import.
	 *
	 * @return void
	 */
	public static function import_stop() {
		self::check( 'ancrm_import_stop', 'manage_woocommerce' );
		Woo\History::stop();
		self::flash( 'info', __( 'Stopped. Past orders already sent stay in the CRM.', 'automatenexus-crm' ) );
		wp_safe_redirect( self::url( 'store' ) );
		exit;
	}

	/**
	 * "Retry now" on a row of Recent activity.
	 *
	 * @return void
	 */
	public static function retry() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce names the row, so the row is read first; self::check() verifies it.
		$id   = isset( $_GET['row'] ) ? absint( $_GET['row'] ) : 0;
		$back = isset( $_GET['back'] ) && 'tools' === $_GET['back'] ? 'tools' : 'store';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		self::check( 'ancrm_retry_' . $id, 'tools' === $back ? 'manage_options' : 'manage_woocommerce' );
		if ( Queue::retry_now( $id ) ) {
			self::flash( 'success', __( 'Sending it now.', 'automatenexus-crm' ) );
		} else {
			self::flash( 'info', __( 'That change is no longer waiting.', 'automatenexus-crm' ) );
		}
		wp_safe_redirect( self::url( $back ) );
		exit;
	}

	/**
	 * The "Retry now" link of a row.
	 *
	 * @param int    $id   The row.
	 * @param string $back The screen to come back to (store or tools).
	 * @return string
	 */
	public static function retry_url( $id, $back = 'store' ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'ancrm_retry',
					'row'    => (int) $id,
					'back'   => $back,
				),
				admin_url( 'admin-post.php' )
			),
			'ancrm_retry_' . (int) $id
		);
	}

	/**
	 * The CRM's own Meta screen, where the workspace connects Meta.
	 *
	 * @return string
	 */
	public static function meta_in_crm() {
		return Endpoints::page( '/settings/integrations/meta-conversions' );
	}

	/**
	 * Where to add the WP Consent API plugin, '' for someone who cannot add plugins.
	 *
	 * @return string
	 */
	public static function consent_api_install() {
		if ( ! current_user_can( 'install_plugins' ) ) {
			return '';
		}
		return add_query_arg(
			array(
				's'    => 'wp-consent-api',
				'tab'  => 'search',
				'type' => 'term',
			),
			self_admin_url( 'plugin-install.php' )
		);
	}

	/**
	 * What visitors' cookie answers do to purchases or leads sent to Meta, on this site as it is now.
	 *
	 * @param string $what purchases or leads.
	 * @return string
	 */
	public static function meta_consent_sentence( $what ) {
		$leads = 'leads' === $what;
		$name  = Consent::cookie_plugin_name();
		if ( Consent::asks() && ! Consent::has_cookie_plugin() ) {
			return $leads
				/* translators: %s: a cookie plugin's name, such as "Complianz". */
				? sprintf( __( '%s is on this site, but its answers cannot be read, so no lead goes to Meta and the CRM\'s forms and booking pages load no pixel. Add the "WP Consent API" plugin, which cookie plugins answer through.', 'automatenexus-crm' ), $name )
				/* translators: %s: a cookie plugin's name, such as "Complianz". */
				: sprintf( __( '%s is on this site, but its answers cannot be read, so no purchase goes to Meta. Add the "WP Consent API" plugin, which cookie plugins answer through.', 'automatenexus-crm' ), $name );
		}
		if ( Consent::has_cookie_plugin() ) {
			if ( '' === $name ) {
				$name = __( 'your cookie plugin', 'automatenexus-crm' );
			}
			return $leads
				/* translators: %s: a cookie plugin's name, such as "Complianz". */
				? sprintf( __( 'Visitors decide, through %s: only those who allowed marketing cookies are sent, then with Meta\'s browser cookies, their IP address and browser.', 'automatenexus-crm' ), $name )
				/* translators: %s: a cookie plugin's name, such as "Complianz". */
				: sprintf( __( 'Buyers decide, through %s: only those who allowed marketing cookies are sent, then with Meta\'s browser cookies, their IP address and browser.', 'automatenexus-crm' ), $name );
		}
		if ( Connection::pixel()['ask_in_europe'] ) {
			return $leads
				? __( 'There is no cookie plugin on this site to ask visitors, and the CRM asks visitors in Europe first, so no lead of your form plugins or the site chat goes to Meta; the CRM\'s forms and booking pages ask visitors in Europe themselves.', 'automatenexus-crm' )
				: __( 'There is no cookie plugin on this site to ask buyers, and the CRM asks visitors in Europe first, so purchases from Europe do not go, and the others go without Meta\'s browser cookies, the IP address or the browser.', 'automatenexus-crm' );
		}
		return $leads
			? __( 'There is no cookie plugin on this site to ask visitors, so entries go without Meta\'s browser cookies, the IP address or the browser, and the CRM\'s forms and booking pages load the pixel for every visitor.', 'automatenexus-crm' )
			: __( 'There is no cookie plugin on this site to ask buyers, so purchases go without Meta\'s browser cookies, the IP address or the browser.', 'automatenexus-crm' );
	}
}
