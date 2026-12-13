/*!
 * AutomateNexus CRM: the workspace's Meta pixel.
 *
 * Loads Meta's pixel (connect.facebook.net) and sends PageView and this page's
 * events (ViewContent, InitiateCheckout, Purchase with the order's event ID),
 * and AddToCart as products are added. Only when the site's owner turned it on
 * and, where a cookie plugin asks visitors, this one allowed marketing cookies;
 * with no cookie plugin and "ask visitors in Europe first" on in the CRM, not
 * for a visitor whose device is set to a European time zone. A pixel put on the
 * page by someone else first is left alone.
 */
( function () {
	'use strict';

	const config = window.ancrmPixel;
	if ( ! config || ! config.id ) {
		return;
	}
	if ( window.fbq && ! window.fbq.ancrm ) {
		return;
	}

	const consent = window.ancrmConsent || {
		answer() {
			return 'denied';
		},
		onChange() {},
	};

	// The CRM's own rule (src/lib/metaPixel/pixel.ts, inEurope).
	function inEurope() {
		let zone = '';
		try {
			zone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
		} catch {
			return false;
		}
		if ( /^Europe\//.test( zone ) ) {
			return ! /^Europe\/(Moscow|Kirov|Volgograd|Astrakhan|Saratov|Ulyanovsk|Samara|Minsk|Simferopol)$/.test(
				zone
			);
		}
		return /^Atlantic\/(Reykjavik|Canary|Madeira|Azores|Faroe)$/.test(
			zone
		);
	}

	function allowed() {
		const answer = consent.answer();
		if ( answer !== 'unknown' ) {
			return answer === 'granted';
		}
		return ! ( config.askInEurope && inEurope() );
	}

	function send( event ) {
		if ( ! event || ! event.name ) {
			return;
		}
		if ( event.id ) {
			window.fbq( 'track', event.name, event.data || {}, {
				eventID: event.id,
			} );
		} else {
			window.fbq( 'track', event.name, event.data || {} );
		}
	}

	function pull() {
		const found = document.cookie.match(
			new RegExp(
				'(?:^|; )' +
					( config.pullCookie || 'ancrm_px' ) +
					'=([a-f0-9]{32})'
			)
		);
		if ( ! config.pull || ! found || ! window.fetch || ! allowed() ) {
			return;
		}
		window
			.fetch( config.pull, {
				method: 'POST',
				credentials: 'same-origin',
				body: new URLSearchParams( { token: found[ 1 ] } ),
			} )
			.then( function ( response ) {
				return response.ok ? response.json() : { events: [] };
			} )
			.then( function ( data ) {
				( data && data.events ? data.events : [] ).forEach( send );
			} )
			.catch( function () {} );
	}

	let started = false;
	function start() {
		if ( started ) {
			return;
		}
		started = true;
		/* Meta's pixel base code. */
		( function ( f, b, e, v ) {
			if ( f.fbq ) {
				return;
			}
			const n = ( f.fbq = function () {
				if ( n.callMethod ) {
					n.callMethod.apply( n, arguments );
				} else {
					n.queue.push( arguments );
				}
			} );
			if ( ! f._fbq ) {
				f._fbq = n;
			}
			n.push = n;
			n.loaded = true;
			n.version = '2.0';
			n.queue = [];
			const t = b.createElement( e );
			t.async = true;
			t.src = v;
			const s = b.getElementsByTagName( e )[ 0 ];
			s.parentNode.insertBefore( t, s );
		} )(
			window,
			document,
			'script',
			'https://connect.facebook.net/en_US/fbevents.js'
		);
		window.fbq.ancrm = true;
		window.fbq( 'init', config.id );
		window.fbq( 'track', 'PageView' );
		( config.events || [] ).forEach( send );
		pull();
	}

	if ( window.jQuery ) {
		window.jQuery( document.body ).on( 'added_to_cart', function () {
			if ( started ) {
				pull();
			}
		} );
	}
	document.body.addEventListener( 'wc-blocks_added_to_cart', function () {
		if ( started ) {
			pull();
		}
	} );

	/** Starts the pixel once it may run; a visitor who changes their mind stops it. */
	function update() {
		if ( ! allowed() ) {
			if ( started ) {
				window.fbq( 'consent', 'revoke' );
			}
		} else if ( started ) {
			window.fbq( 'consent', 'grant' );
		} else {
			start();
		}
	}

	if ( allowed() ) {
		start();
	}
	consent.onChange( update );
} )();
