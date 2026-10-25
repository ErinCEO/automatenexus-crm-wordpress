/*!
 * AutomateNexus CRM: ad and visit capture.
 *
 * Keeps, in this site's own cookie for 90 days, the first page of the visit,
 * where the visitor came from, and the ad click and campaign tags they arrived
 * with; a later visit from an ad or a campaign replaces it. The plugin sends it
 * with orders, carts and form entries, so a sale or lead is credited to the ad
 * in the CRM.
 *
 * With a cookie plugin that speaks the WordPress Consent API, the cookie is
 * written only once the visitor allows marketing cookies.
 */
( function () {
	'use strict';

	var config = window.ancrmVisit || {};
	var name = config.cookie || 'ancrm_visit';
	var days = config.days || 90;
	var CLICK_IDS = /^(fbclid|gclid|gbraid|wbraid|ttclid|li_fat_id|msclkid|epik|ScCid|twclid|ad_id|hsa_ad)$/;
	var UTM = /^utm_(source|medium|campaign|content|term)$/;

	function read() {
		try {
			var match = document.cookie.match( new RegExp( '(?:^|;\\s*)' + name + '=([^;]*)' ) );
			return match ? JSON.parse( decodeURIComponent( match[ 1 ] ) ) : null;
		} catch ( e ) {
			return null;
		}
	}

	function cut( value, max ) {
		return String( value || '' ).slice( 0, max );
	}

	/** This page's visit, when it is the start of one worth keeping. */
	function thisVisit() {
		var utm = {};
		var clicks = {};
		var tagged = false;
		new URLSearchParams( location.search ).forEach( function ( value, key ) {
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
		} );
		var referrer = '';
		try {
			if ( document.referrer && new URL( document.referrer ).host !== location.host ) {
				referrer = cut( document.referrer, 500 );
			}
		} catch ( e ) {
			referrer = '';
		}
		return {
			tagged: tagged,
			visit: {
				landing_page: cut( location.origin + location.pathname + location.search, 500 ),
				referrer: referrer,
				first_seen_at: new Date().toISOString(),
				utm: utm,
				click_ids: clicks,
			},
		};
	}

	function cookiePluginDecides() {
		return typeof window.wp_has_consent === 'function' &&
			!! ( window.wp_consent_type || ( window.consent_api && window.consent_api.consent_type ) );
	}

	function allowed() {
		return ! cookiePluginDecides() || window.wp_has_consent( 'marketing' );
	}

	var kept = read();
	var now = thisVisit();
	if ( kept && ! now.tagged ) {
		return;
	}

	function write() {
		var value = encodeURIComponent( JSON.stringify( now.visit ) );
		var cookie = name + '=' + value + '; Max-Age=' + days * 86400 + '; Path=' + ( config.path || '/' ) + '; SameSite=Lax';
		if ( config.secure ) {
			cookie += '; Secure';
		}
		document.cookie = cookie;
	}

	if ( allowed() ) {
		write();
	} else {
		document.addEventListener( 'wp_listen_for_consent_change', function ( event ) {
			var changed = event.detail || {};
			if ( changed.marketing === 'allow' ) {
				write();
			}
		} );
	}
}() );
