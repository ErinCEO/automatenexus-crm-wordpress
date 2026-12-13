/*!
 * AutomateNexus CRM: CRM forms and booking pages on this site.
 *
 * Each is a frame of the CRM's public page. This script
 *  - tells it which page it is on (ax_page, without ad clicks or utm tags) and
 *    whether Meta may hear of this visitor (ax_consent): never, unless the
 *    site's owner turned "Leads to Meta" on and the visitor did not say no to
 *    marketing cookies; a later answer is passed on to it;
 *  - when the owner turned "Ad and visit capture" on and the visitor did not
 *    say no, passes the visit on too, as the CRM's own embed code does (axVisit,
 *    after the CRM's src/lib/forms/embedVisit.ts): the page's ad clicks (fbclid,
 *    gclid, ...), the ad's id and utm_* tags and where the visitor came from
 *    as ax_ref; when this page has no ad click or campaign tags of its own, the
 *    ones the visitor arrived with (kept by visit.js) go instead;
 *  - fits each frame to the height its page posts ({type: 'form:height'} or
 *    {type: 'booking:height'}), from the CRM's origin only;
 *  - opens a form or booking page shown behind a button in a dialog.
 */
( function () {
	'use strict';

	const config = window.ancrmEmbed || {};
	const origin = config.origin || '';
	const FORWARDED =
		/^(fbclid|gclid|gbraid|wbraid|ttclid|li_fat_id|msclkid|epik|ScCid|twclid|ad_id|hsa_ad|utm_[A-Za-z0-9_]{1,40})$/;
	const MAX_URL = 2000;
	const consent = window.ancrmConsent || {
		answer() {
			return 'denied';
		},
		onChange() {},
	};

	/** What the CRM's page is told about Meta: denied, granted, or ask (no cookie plugin: its own rule). */
	function forMeta() {
		const answer = config.leads ? consent.answer() : 'denied';
		return answer === 'unknown' ? 'ask' : answer;
	}

	/** The visit visit.js kept: {landing_page, referrer, utm, click_ids}, or null. */
	function keptVisit() {
		try {
			const match = document.cookie.match(
				/(?:^|;\s*)ancrm_visit=([^;]*)/
			);
			return match
				? JSON.parse( decodeURIComponent( match[ 1 ] ) )
				: null;
		} catch {
			return null;
		}
	}

	function setPage( to, here ) {
		// A WooCommerce order's key opens the order to whoever has it: it stays on this site.
		if ( /^wc_order_/.test( here.searchParams.get( 'key' ) || '' ) ) {
			here.searchParams.delete( 'key' );
		}
		const page = here.toString();
		to.searchParams.set(
			'ax_page',
			page.length > MAX_URL ? here.origin + here.pathname : page
		);
	}

	function axVisit( src ) {
		try {
			const to = new URL( src, window.location.href );
			if (
				! /^https?:$/.test( window.location.protocol ) ||
				! /^https?:$/.test( to.protocol )
			) {
				return src;
			}
			to.searchParams.set( 'ax_consent', forMeta() );
			const here = new URL( window.location.href );
			here.hash = '';
			if ( ! config.capture || consent.answer() === 'denied' ) {
				new URLSearchParams( here.search ).forEach(
					function ( value, key ) {
						if ( FORWARDED.test( key ) ) {
							here.searchParams.delete( key );
						}
					}
				);
				setPage( to, here );
				return to.toString();
			}
			let tagged = false;
			here.searchParams.forEach( function ( value, key ) {
				if ( value && FORWARDED.test( key ) ) {
					to.searchParams.set( key, value.slice( 0, 500 ) );
					tagged = true;
				}
			} );
			const kept = tagged ? null : keptVisit();
			if ( kept ) {
				const clicks = kept.click_ids || {};
				Object.keys( clicks ).forEach( function ( key ) {
					if ( FORWARDED.test( key ) && clicks[ key ] ) {
						to.searchParams.set(
							key,
							String( clicks[ key ] ).slice( 0, 500 )
						);
					}
				} );
				const utm = kept.utm || {};
				Object.keys( utm ).forEach( function ( key ) {
					if ( /^[a-z]{1,20}$/.test( key ) && utm[ key ] ) {
						to.searchParams.set(
							'utm_' + key,
							String( utm[ key ] ).slice( 0, 500 )
						);
					}
				} );
			}
			setPage( to, here );
			let ref = document.referrer;
			let fromHere = false;
			try {
				fromHere =
					!! ref && new URL( ref ).origin === window.location.origin;
			} catch {
				fromHere = false;
			}
			if ( ( ! ref || fromHere ) && kept && kept.referrer ) {
				ref = kept.referrer;
			}
			if ( ref ) {
				to.searchParams.set(
					'ax_ref',
					String( ref ).slice( 0, MAX_URL )
				);
			}
			return to.toString();
		} catch {
			return src;
		}
	}

	function load( frame ) {
		if ( ! frame || frame.getAttribute( 'src' ) ) {
			return;
		}
		const src = frame.getAttribute( 'data-ancrm-src' );
		if ( src ) {
			frame.ancrmTold = forMeta();
			frame.setAttribute( 'src', axVisit( src ) );
		}
	}

	/**
	 * Tells a form or booking page that is open what the visitor has answered since (it keeps what is typed in it).
	 *
	 * @param {HTMLIFrameElement} frame The frame.
	 */
	function tell( frame ) {
		const word = forMeta();
		if (
			frame.ancrmReady &&
			frame.contentWindow &&
			( frame.ancrmTold || 'denied' ) !== word
		) {
			frame.ancrmTold = word;
			frame.contentWindow.postMessage(
				{ type: 'ax:consent', consent: word },
				origin
			);
		}
	}

	function start() {
		const frames = document.querySelectorAll(
			'.ancrm-embed--inline iframe[data-ancrm-src]'
		);
		for ( let i = 0; i < frames.length; i++ ) {
			load( frames[ i ] );
		}
	}

	window.addEventListener( 'message', function ( event ) {
		if ( ! origin || event.origin !== origin ) {
			return;
		}
		const data = event.data;
		if (
			! data ||
			( data.type !== 'form:height' && data.type !== 'booking:height' ) ||
			typeof data.height !== 'number' ||
			! isFinite( data.height )
		) {
			return;
		}
		const frames = document.querySelectorAll( 'iframe.ancrm-embed__frame' );
		for ( let i = 0; i < frames.length; i++ ) {
			if ( frames[ i ].contentWindow === event.source ) {
				frames[ i ].ancrmReady = true;
				tell( frames[ i ] );
				frames[ i ].style.height =
					Math.max(
						80,
						Math.min( 20000, Math.ceil( data.height ) )
					) + 'px';
			}
		}
	} );

	consent.onChange( function () {
		document
			.querySelectorAll( 'iframe.ancrm-embed__frame' )
			.forEach( tell );
	} );

	function closeDialog( dialog ) {
		if ( typeof dialog.close === 'function' ) {
			dialog.close();
		} else {
			dialog.removeAttribute( 'open' );
		}
	}

	document.addEventListener( 'click', function ( event ) {
		const target = event.target;
		if ( ! target || ! target.closest ) {
			return;
		}
		const opener = target.closest( '.ancrm-embed__open' );
		if ( opener ) {
			const dialog = document.getElementById(
				opener.getAttribute( 'aria-controls' )
			);
			if ( dialog ) {
				load( dialog.querySelector( 'iframe' ) );
				if ( typeof dialog.showModal === 'function' ) {
					dialog.showModal();
				} else {
					dialog.setAttribute( 'open', '' );
				}
			}
			return;
		}
		const closer = target.closest( '.ancrm-embed__close' );
		if ( closer ) {
			closeDialog( closer.closest( 'dialog' ) );
			return;
		}
		if (
			target.classList &&
			target.classList.contains( 'ancrm-embed__dialog' )
		) {
			const box = target.getBoundingClientRect();
			const outside =
				event.clientX < box.left ||
				event.clientX > box.right ||
				event.clientY < box.top ||
				event.clientY > box.bottom;
			if ( outside ) {
				closeDialog( target );
			}
		}
	} );

	// Embeds added after the page loaded (a page builder's popup or tab filled in later) load too.
	let queued = false;
	function watch() {
		if (
			typeof window.MutationObserver !== 'function' ||
			! document.body
		) {
			return;
		}
		new window.MutationObserver( function ( changes ) {
			if ( queued ) {
				return;
			}
			for ( let i = 0; i < changes.length; i++ ) {
				const added = changes[ i ].addedNodes;
				for ( let j = 0; j < added.length; j++ ) {
					const node = added[ j ];
					if (
						node.nodeType === 1 &&
						( node.matches( 'iframe[data-ancrm-src]' ) ||
							node.querySelector( 'iframe[data-ancrm-src]' ) )
					) {
						queued = true;
						window.requestAnimationFrame( function () {
							queued = false;
							start();
						} );
						return;
					}
				}
			}
		} ).observe( document.body, { childList: true, subtree: true } );
	}

	start();
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			start();
			watch();
		} );
	} else {
		watch();
	}
} )();
