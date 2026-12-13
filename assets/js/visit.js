/*!
 * AutomateNexus CRM: ad and visit capture.
 *
 * Keeps, in this site's own cookie for 90 days, the first page of the visit,
 * where the visitor came from, and the ad click and campaign tags they arrived
 * with; a later visit from an ad or a campaign replaces it. The plugin sends it
 * with orders, carts and form entries, so a sale or lead is credited to the ad
 * in the CRM.
 *
 * Only when the site's owner turned it on. With a cookie plugin, the cookie is
 * written only once the visitor allows marketing cookies, and removed when they
 * no longer do.
 */
( function () {
	'use strict';

	const config = window.ancrmVisit || {};
	const name = config.cookie || 'ancrm_visit';
	const days = config.days || 90;
	const CLICK_IDS =
		/^(fbclid|gclid|gbraid|wbraid|ttclid|li_fat_id|msclkid|epik|ScCid|twclid|ad_id|hsa_ad)$/;
	const UTM = /^utm_(source|medium|campaign|content|term)$/;

	function read() {
		try {
			const match = document.cookie.match(
				new RegExp( '(?:^|;\\s*)' + name + '=([^;]*)' )
			);
			return match
				? JSON.parse( decodeURIComponent( match[ 1 ] ) )
				: null;
		} catch {
			return null;
		}
	}

	function cut( value, max ) {
		return String( value || '' ).slice( 0, max );
	}

	/** This page's visit, when it is the start of one worth keeping. */
	function thisVisit() {
		const utm = {};
		const clicks = {};
		let tagged = false;
		new URLSearchParams( window.location.search ).forEach(
			function ( value, key ) {
				if ( ! value ) {
					return;
				}
				if ( CLICK_IDS.test( key ) ) {
					clicks[ key ] = cut( value, 300 );
					tagged = true;
				} else if ( UTM.test( key ) ) {
					utm[ key.slice( 4 ) ] = cut( value, 150 );
					tagged = true;
				}
			}
		);
		let referrer = '';
		try {
			if (
				document.referrer &&
				new URL( document.referrer ).host !== window.location.host
			) {
				referrer = cut( document.referrer, 500 );
			}
		} catch {
			referrer = '';
		}
		return {
			tagged,
			visit: {
				landing_page: cut(
					window.location.origin +
						window.location.pathname +
						window.location.search,
					500
				),
				referrer,
				first_seen_at: new Date().toISOString(),
				utm,
				click_ids: clicks,
			},
		};
	}

	const consent = window.ancrmConsent || {
		answer() {
			return 'denied';
		},
		onChange() {},
	};
	const now = thisVisit();
	let written = false;

	function attributes( seconds ) {
		return (
			'; Max-Age=' +
			seconds +
			'; Path=' +
			( config.path || '/' ) +
			'; SameSite=Lax' +
			( config.secure ? '; Secure' : '' )
		);
	}

	/** Keeps the visit while the visitor may be remembered, and forgets it when not. */
	function update() {
		if ( consent.answer() === 'denied' ) {
			if ( read() ) {
				document.cookie = name + '=' + attributes( 0 );
			}
			written = false;
			return;
		}
		if ( written || ( read() && ! now.tagged ) ) {
			return;
		}
		written = true;
		document.cookie =
			name +
			'=' +
			encodeURIComponent( JSON.stringify( now.visit ) ) +
			attributes( days * 86400 );
	}

	update();
	consent.onChange( update );
} )();
