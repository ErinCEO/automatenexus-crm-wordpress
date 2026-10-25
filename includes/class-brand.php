<?php
/**
 * The AutomateNexus mark (a viewfinder: four corner brackets and a blue dot)
 * as the menu icon and in the screens' header.
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The brand's mark.
 */
final class Brand {

	/** The dot on dark backgrounds. */
	const BLUE_ON_DARK = '#5478FF';

	/** The dot on light backgrounds. */
	const BLUE = '#2C53F0';

	/**
	 * The brackets as filled shapes, so WordPress paints them in the admin's
	 * colour scheme (the dot keeps its own colour through a style, which
	 * WordPress leaves alone).
	 */
	const BRACKETS = 'M1.8 8a1.2 1.2 0 0 0 2.4 0V4.2H8a1.2 1.2 0 0 0 0-2.4H3A1.2 1.2 0 0 0 1.8 3z'
		. 'M22.2 8a1.2 1.2 0 0 1-2.4 0V4.2H16a1.2 1.2 0 0 1 0-2.4h5a1.2 1.2 0 0 1 1.2 1.2z'
		. 'M22.2 16a1.2 1.2 0 0 0-2.4 0v3.8H16a1.2 1.2 0 0 0 0 2.4h5a1.2 1.2 0 0 0 1.2-1.2z'
		. 'M1.8 16a1.2 1.2 0 0 1 2.4 0v3.8H8a1.2 1.2 0 0 1 0 2.4H3a1.2 1.2 0 0 1-1.2-1.2z';

	/**
	 * The menu item's icon, as WordPress takes it (a data URI).
	 *
	 * @return string
	 */
	public static function menu_icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="#a7aaad" d="' . self::BRACKETS . '"/><circle cx="12" cy="12" r="2.6" style="fill:' . self::BLUE_ON_DARK . '"/></svg>';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress takes a menu icon as a base64 data URI; the SVG is written out above.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/**
	 * The mark for the screens' header: white brackets and the blue dot on a dark tile.
	 *
	 * @param int $size The tile's size in pixels.
	 * @return string Markup (static, safe).
	 */
	public static function header_mark( $size = 30 ) {
		$icon = (int) round( $size * 0.6 );
		return '<span class="ancrm-header__mark" style="width:' . (int) $size . 'px;height:' . (int) $size . 'px" aria-hidden="true">'
			. '<svg width="' . $icon . '" height="' . $icon . '" viewBox="0 0 24 24" focusable="false"><g fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round"><path d="M3 8V3h5M16 3h5v5M21 16v5h-5M8 21H3v-5"/></g><circle cx="12" cy="12" r="2.6" fill="' . self::BLUE_ON_DARK . '"/></svg>'
			. '</span>';
	}

	/**
	 * The markup the header's mark may contain, for wp_kses().
	 *
	 * @return array
	 */
	public static function allowed_svg() {
		return array(
			'span'   => array(
				'class'       => true,
				'style'       => true,
				'aria-hidden' => true,
			),
			'svg'    => array(
				'width'     => true,
				'height'    => true,
				'viewbox'   => true,
				'focusable' => true,
			),
			'g'      => array(
				'fill'           => true,
				'stroke'         => true,
				'stroke-width'   => true,
				'stroke-linecap' => true,
			),
			'path'   => array( 'd' => true ),
			'circle' => array(
				'cx'   => true,
				'cy'   => true,
				'r'    => true,
				'fill' => true,
			),
		);
	}
}
