/*!
 * AutomateNexus CRM: what this visitor answered about marketing cookies.
 *
 * Read through the WordPress Consent API, which cookie plugins such as
 * Complianz, CookieYes and Cookiebot answer through. The pixel, visit capture
 * and the CRM's forms and booking pages ask here:
 *  - granted: they said yes;
 *  - denied: they said no or have not answered yet, or there is a cookie plugin
 *    whose answer cannot be read;
 *  - unknown: no cookie plugin asks visitors on this site.
 */
( function () {
	'use strict';

	const config = window.ancrmConsentConfig || {};

	function cookiePluginDecides() {
		return (
			typeof window.wp_has_consent === 'function' &&
			!! (
				window.wp_consent_type ||
				( window.consent_api && window.consent_api.consent_type )
			)
		);
	}

	window.ancrmConsent = {
		answer() {
			if ( cookiePluginDecides() ) {
				return window.wp_has_consent( 'marketing' )
					? 'granted'
					: 'denied';
			}
			return config.asks === false ? 'unknown' : 'denied';
		},
		onChange( callback ) {
			[
				'wp_listen_for_consent_change',
				'wp_consent_type_defined',
			].forEach( function ( name ) {
				document.addEventListener( name, function () {
					callback();
				} );
			} );
		},
	};

	// The CRM's site chat asks what it may be told of this page and visitor: Meta may hear of them
	// only when the site's owner turned "Leads to Meta" on and the visitor did not say no; the ad
	// click, campaign tags and where they came from go only with "Ad and visit capture" on.
	const chat = window.ancrmChat;
	if ( chat ) {
		window.AutomateNexusPage = function () {
			const answer = window.ancrmConsent.answer();
			const no =
				! chat.leads ||
				answer === 'denied' ||
				( answer === 'unknown' && chat.askInEurope );
			const said = {
				visit: !! chat.capture && answer !== 'denied',
			};
			if ( no || answer === 'granted' ) {
				said.consent = no ? 'denied' : 'granted';
			}
			return said;
		};
	}
} )();
