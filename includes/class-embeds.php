<?php
/**
 * CRM forms and booking pages on the site: the "CRM form" and "Booking page"
 * blocks, the [automatenexus_form] and [automatenexus_booking] shortcodes, and
 * what the block editor asks for (the workspace's forms and booking pages).
 *
 * On the page each is a frame of the CRM's own public page, inline or behind
 * a button. assets/js/embed.js tells it the page it is on and whether Meta may
 * hear of the visitor, passes the visit on to it when "Ad and visit capture" is
 * on (the ad click, utm tags and where the visitor came from, as the CRM's own
 * embed code does) and fits the frame to the height the page posts
 * (form:height, booking:height), from the CRM's origin only.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * Embedded forms and booking pages.
 */
final class Embeds {

	const FORM_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
	const SLUG    = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,119}$/';

	/**
	 * How many embeds this page has (for unique ids).
	 *
	 * @var int
	 */
	private static $count = 0;

	/**
	 * Hooks the shortcodes, blocks and the editor's route.
	 *
	 * @return void
	 */
	public static function register() {
		add_shortcode( 'automatenexus_form', array( __CLASS__, 'form_shortcode' ) );
		add_shortcode( 'automatenexus_booking', array( __CLASS__, 'booking_shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_blocks' ) );
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	/**
	 * The two blocks, from build/.
	 *
	 * @return void
	 */
	public static function register_blocks() {
		$form = register_block_type( ANCRM_DIR . 'build/blocks/form', array( 'render_callback' => array( __CLASS__, 'render_form_block' ) ) );
		$book = register_block_type( ANCRM_DIR . 'build/blocks/booking', array( 'render_callback' => array( __CLASS__, 'render_booking_block' ) ) );
		foreach ( array( $form, $book ) as $type ) {
			if ( $type && ! empty( $type->editor_script_handles ) ) {
				foreach ( $type->editor_script_handles as $handle ) {
					wp_set_script_translations( $handle, 'automatenexus-crm', ANCRM_DIR . 'languages' );
				}
			}
		}
	}

	/**
	 * The front end's script and styles (enqueued only on pages with an embed).
	 *
	 * @return void
	 */
	public static function register_assets() {
		wp_register_style( 'ancrm-embed', ANCRM_URL . 'assets/css/embed.css', array(), ANCRM_VERSION );
		wp_register_script( 'ancrm-embed', ANCRM_URL . 'assets/js/embed.js', array( Consent::SCRIPT ), ANCRM_VERSION, array( 'in_footer' => true ) );
		wp_add_inline_script(
			'ancrm-embed',
			'window.ancrmEmbed = ' . wp_json_encode(
				array(
					'origin'  => Endpoints::app_origin(),
					// What the owner turned on in Site tools: leads to Meta, and ad and visit capture.
					'leads'   => (bool) Settings::tool( 'meta_leads' ),
					'capture' => (bool) Settings::tool( 'capture' ),
					/* translators: Shown on a CRM form's close button. */
					'close'   => __( 'Close', 'automatenexus-crm' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * [automatenexus_form id="" display="inline|button" text="" width="" corners=""].
	 *
	 * @param array|string $atts The shortcode's attributes.
	 * @return string
	 */
	public static function form_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'id'      => '',
				'display' => 'inline',
				'text'    => '',
				'width'   => 'full',
				'corners' => 'rounded',
			),
			$atts,
			'automatenexus_form'
		);
		return self::render( 'form', (string) $atts['id'], $atts );
	}

	/**
	 * [automatenexus_booking page="" display="inline|button" text="" width="" corners=""].
	 *
	 * @param array|string $atts The shortcode's attributes.
	 * @return string
	 */
	public static function booking_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'page'    => '',
				'display' => 'inline',
				'text'    => '',
				'width'   => 'full',
				'corners' => 'rounded',
			),
			$atts,
			'automatenexus_booking'
		);
		return self::render( 'booking', (string) $atts['page'], $atts );
	}

	/**
	 * The "CRM form" block.
	 *
	 * @param array $attributes The block's attributes.
	 * @return string
	 */
	public static function render_form_block( $attributes ) {
		return self::render( 'form', isset( $attributes['formId'] ) ? (string) $attributes['formId'] : '', self::block_atts( $attributes ) );
	}

	/**
	 * The "Booking page" block.
	 *
	 * @param array $attributes The block's attributes.
	 * @return string
	 */
	public static function render_booking_block( $attributes ) {
		return self::render( 'booking', isset( $attributes['slug'] ) ? (string) $attributes['slug'] : '', self::block_atts( $attributes ) );
	}

	/**
	 * A block's attributes in the shortcodes' names.
	 *
	 * @param array $attributes The block's attributes.
	 * @return array
	 */
	private static function block_atts( $attributes ) {
		return array(
			'class'   => isset( $attributes['className'] ) ? (string) $attributes['className'] : '',
			'display' => isset( $attributes['display'] ) ? (string) $attributes['display'] : 'inline',
			'text'    => isset( $attributes['buttonText'] ) ? (string) $attributes['buttonText'] : '',
			'width'   => isset( $attributes['width'] ) ? (string) $attributes['width'] : 'full',
			'corners' => isset( $attributes['corners'] ) ? (string) $attributes['corners'] : 'rounded',
		);
	}

	/**
	 * One embedded form or booking page.
	 *
	 * @param string $kind form or booking.
	 * @param string $ref  The form's id or the booking page's address name.
	 * @param array  $atts display, text, width, corners, and class (a block's extra class names).
	 * @return string Markup.
	 */
	public static function render( $kind, $ref, array $atts ) {
		$ref = trim( $ref );
		// The CRM's form and booking pages need no key: a site the CRM disconnected keeps showing
		// them to visitors (their entries still reach the CRM) until someone here disconnects it.
		if ( '' === Connection::key() ) {
			return self::editor_hint( __( 'This shows once the site is connected to AutomateNexus CRM.', 'automatenexus-crm' ) );
		}
		if ( 'form' === $kind && ! preg_match( self::FORM_ID, $ref ) ) {
			return self::editor_hint( __( 'Choose which CRM form to show.', 'automatenexus-crm' ) );
		}
		if ( 'booking' === $kind && ! preg_match( self::SLUG, $ref ) ) {
			return self::editor_hint( __( 'Choose which booking page to show.', 'automatenexus-crm' ) );
		}

		$display = 'button' === $atts['display'] ? 'button' : 'inline';
		$width   = in_array( $atts['width'], array( 'full', 'wide', 'narrow' ), true ) ? $atts['width'] : 'full';
		$corners = 'square' === $atts['corners'] ? 'square' : 'rounded';
		// Without Meta as it stands in the page; the script says what this visitor answered, when leads go to Meta.
		$src    = Endpoints::without_meta( 'form' === $kind ? Endpoints::form( strtolower( $ref ) ) : Endpoints::booking( $ref ) );
		$title  = self::title_of( $kind, $ref );
		$height = 'form' === $kind ? 560 : 720;
		$text   = trim( wp_strip_all_tags( (string) $atts['text'] ) );
		if ( '' === $text ) {
			$text = 'form' === $kind ? __( 'Open the form', 'automatenexus-crm' ) : __( 'Book a time', 'automatenexus-crm' );
		}

		wp_enqueue_style( 'ancrm-embed' );
		wp_enqueue_script( 'ancrm-embed' );

		++self::$count;
		$id = 'ancrm-embed-' . self::$count;
		// Markup made for a page builder's editor or a part of a page filled in later (an AJAX or
		// REST answer) may land where the embed script is not: the frame then has its address
		// already (without the visit, which the script adds on a page it runs on).
		$later = wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST );
		$frame = sprintf(
			$later
				? '<iframe class="ancrm-embed__frame" src="%1$s" title="%2$s" style="height:%3$dpx" loading="lazy" allow="payment; clipboard-write"></iframe>'
				: '<iframe class="ancrm-embed__frame" data-ancrm-src="%1$s" data-ax-visit title="%2$s" style="height:%3$dpx" loading="lazy" allow="payment; clipboard-write"></iframe><noscript><iframe class="ancrm-embed__frame" src="%1$s" title="%2$s" style="height:%3$dpx"></iframe></noscript>',
			esc_url( $src ),
			esc_attr( $title ),
			(int) $height
		);
		$class = sprintf( 'ancrm-embed ancrm-embed--%s ancrm-embed--%s is-width-%s is-corners-%s', $kind, $display, $width, $corners );
		if ( ! empty( $atts['class'] ) ) {
			$class .= ' ' . implode( ' ', array_map( 'sanitize_html_class', preg_split( '/\s+/', trim( (string) $atts['class'] ) ) ) );
		}

		if ( 'inline' === $display ) {
			return '<div class="' . esc_attr( $class ) . '">' . $frame . '</div>';
		}

		return '<div class="' . esc_attr( $class ) . '">'
			. '<button type="button" class="ancrm-embed__open wp-element-button" aria-haspopup="dialog" aria-controls="' . esc_attr( $id ) . '">' . esc_html( $text ) . '</button>'
			. '<dialog class="ancrm-embed__dialog is-corners-' . esc_attr( $corners ) . '" id="' . esc_attr( $id ) . '" aria-label="' . esc_attr( $title ) . '">'
			. '<button type="button" class="ancrm-embed__close" aria-label="' . esc_attr__( 'Close', 'automatenexus-crm' ) . '">&#x2715;</button>'
			. str_replace( ' loading="lazy"', '', $frame )
			. '</dialog></div>';
	}

	/**
	 * A form's or booking page's name, from the kept lists ('' when not known).
	 *
	 * @param string $kind form or booking.
	 * @param string $ref  The form's id or the page's address name.
	 * @return string
	 */
	private static function title_of( $kind, $ref ) {
		$kept = get_transient( 'form' === $kind ? 'ancrm_list_forms' : 'ancrm_list_booking_pages' );
		foreach ( is_array( $kept ) ? $kept : array() as $item ) {
			$match = 'form' === $kind ? strtolower( $item['id'] ) === strtolower( $ref ) : $item['slug'] === $ref;
			if ( $match && '' !== $item['name'] ) {
				return $item['name'];
			}
		}
		return 'form' === $kind ? __( 'Form', 'automatenexus-crm' ) : __( 'Booking page', 'automatenexus-crm' );
	}

	/**
	 * A hint for people who can edit the page; nothing for visitors.
	 *
	 * @param string $message The hint.
	 * @return string
	 */
	private static function editor_hint( $message ) {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		return '<p class="ancrm-embed-hint">' . esc_html( $message ) . '</p>';
	}

	/**
	 * GET /wp-json/ancrm/v1/embeds: what the blocks offer in the editor.
	 *
	 * @return void
	 */
	public static function register_route() {
		register_rest_route(
			'ancrm/v1',
			'/embeds',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'route' ),
				'permission_callback' => static function () {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'refresh' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * The workspace's forms and booking pages, with where to change them.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response
	 */
	public static function route( $request ) {
		if ( ! Connection::is_connected() ) {
			return rest_ensure_response(
				array(
					'connected' => false,
					'connect'   => current_user_can( 'manage_options' ) ? Admin::url() : '',
					'forms'     => array(),
					'pages'     => array(),
				)
			);
		}
		$fresh = (bool) $request->get_param( 'refresh' );
		$forms = Cache::list_of( 'forms', $fresh, 60 );
		$pages = Cache::list_of( 'booking_pages', $fresh, 60 );
		$out   = array(
			'connected' => true,
			'workspace' => Connection::label( false ),
			'origin'    => Endpoints::app_origin(),
			'message'   => $forms['ok'] && $pages['ok'] ? '' : ( '' !== $forms['message'] ? $forms['message'] : $pages['message'] ),
			'forms'     => array(),
			'pages'     => array(),
			'manage'    => array(
				'forms'   => Endpoints::page( '/content/forms' ),
				'booking' => Endpoints::page( '/comms/booking' ),
			),
		);
		foreach ( $forms['items'] as $form ) {
			$out['forms'][] = array(
				'id'   => $form['id'],
				'name' => $form['name'],
				// (shown in wp-admin: nothing there goes to Meta)
				'url'  => Endpoints::without_meta( Endpoints::form( $form['id'] ) ),
				'edit' => Endpoints::form_builder( $form['id'] ),
			);
		}
		foreach ( $pages['items'] as $page ) {
			$out['pages'][] = array(
				'id'   => $page['id'],
				'slug' => $page['slug'],
				'name' => $page['name'],
				'url'  => Endpoints::without_meta( Endpoints::booking( $page['slug'] ) ),
			);
		}
		return rest_ensure_response( $out );
	}
}
