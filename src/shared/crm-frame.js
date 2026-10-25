/**
 * The real form or booking page inside the editor: a frame of the CRM's
 * public page, fitted to the height it posts (form:height, booking:height)
 * from the CRM's origin. A cover over it lets a click select the block
 * instead of filling the form in.
 */
import {
	createElement as el,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { Spinner } from '@wordpress/components';

export default function CrmFrame( {
	src,
	origin,
	title,
	corners,
	initialHeight,
} ) {
	const ref = useRef( null );
	const [ height, setHeight ] = useState( initialHeight || 560 );
	const [ loaded, setLoaded ] = useState( false );

	useEffect( () => {
		const frame = ref.current;
		if ( ! frame ) {
			return undefined;
		}
		// The editor's canvas is a frame of its own: the form posts to the canvas's window.
		const win = frame.ownerDocument.defaultView;
		const onMessage = ( event ) => {
			const data = event.data;
			if (
				event.origin !== origin ||
				! data ||
				event.source !== frame.contentWindow
			) {
				return;
			}
			if (
				( data.type === 'form:height' ||
					data.type === 'booking:height' ) &&
				typeof data.height === 'number' &&
				isFinite( data.height )
			) {
				setHeight(
					Math.max( 80, Math.min( 20000, Math.ceil( data.height ) ) )
				);
			}
		};
		win.addEventListener( 'message', onMessage );
		return () => win.removeEventListener( 'message', onMessage );
	}, [ origin, src ] );

	return el(
		'div',
		{
			className:
				'ancrm-block-frame' +
				( corners === 'square' ? ' is-square' : '' ),
		},
		! loaded &&
			el(
				'div',
				{ className: 'ancrm-block-frame__loading' },
				el( Spinner )
			),
		el( 'iframe', {
			ref,
			src,
			title,
			tabIndex: -1,
			style: { height: height + 'px' },
			onLoad: () => setLoaded( true ),
		} ),
		el( 'div', {
			className: 'ancrm-block-frame__cover',
			'aria-hidden': true,
		} )
	);
}
