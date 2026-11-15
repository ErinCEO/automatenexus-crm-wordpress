/*!
 * AutomateNexus CRM: CRM forms and booking pages on this site.
 *
 * Each is a frame of the CRM's public page. This script
 *  - passes the visit on to it, as the CRM's own embed code does (axVisit, a
 *    copy of the CRM's src/lib/forms/embedVisit.ts): the page's ad clicks
 *    (fbclid, gclid, ...), the ad's id and utm_* tags, the page itself as
 *    ax_page and where the visitor came from as ax_ref; when this page has no
 *    ad click or campaign tags of its own, the ones the visitor arrived with
 *    (kept by visit.js) go instead;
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

	function axVisit( src ) {
		try {
			const to = new URL( src, window.location.href );
			if (
				! /^https?:$/.test( window.location.protocol ) ||
				! /^https?:$/.test( to.protocol )
			) {
				return src;
			}
			let tagged = false;
			new URLSearchParams( window.location.search ).forEach(
				function ( value, key ) {
					if ( value && FORWARDED.test( key ) ) {
						to.searchParams.set( key, value.slice( 0, 500 ) );
						tagged = true;
					}
				}
			);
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
			const page =
				window.location.origin +
				window.location.pathname +
				window.location.search;
			to.searchParams.set(
				'ax_page',
				page.length > MAX_URL
					? window.location.origin + window.location.pathname
					: page
			);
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
			frame.setAttribute( 'src', axVisit( src ) );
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
				frames[ i ].style.height =
					Math.max(
						80,
						Math.min( 20000, Math.ceil( data.height ) )
					) + 'px';
			}
		}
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
