/**
 * The AutomateNexus mark: four corner brackets and a blue dot.
 */
import { createElement as el } from '@wordpress/element';
import { SVG, Path, Circle } from '@wordpress/primitives';

export const mark = el(
	SVG,
	{ xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 24 24' },
	el( Path, {
		fill: 'none',
		stroke: 'currentColor',
		strokeWidth: 2.4,
		strokeLinecap: 'round',
		d: 'M3 8V3h5M16 3h5v5M21 16v5h-5M8 21H3v-5',
	} ),
	el( Circle, { cx: 12, cy: 12, r: 2.6, fill: '#2C53F0' } )
);
