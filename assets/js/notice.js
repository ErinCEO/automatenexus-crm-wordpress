/*!
 * AutomateNexus CRM: closing the "Connect your CRM" notice keeps it closed.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var button = event.target;
		if ( ! button || ! button.classList || ! button.classList.contains( 'notice-dismiss' ) ) {
			return;
		}
		var notice = button.closest( '.ancrm-connect-notice' );
		if ( ! notice || ! window.ajaxurl || ! window.fetch ) {
			return;
		}
		var body = new URLSearchParams();
		body.set( 'action', 'ancrm_dismiss_notice' );
		body.set( 'nonce', notice.getAttribute( 'data-nonce' ) || '' );
		window.fetch( window.ajaxurl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		} ).catch( function () {} );
	} );
}() );
