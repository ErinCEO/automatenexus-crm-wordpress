/*!
 * AutomateNexus CRM: on WooCommerce's classic checkout, the email address
 * (with the name and phone) once the shopper has typed it, so a cart left at
 * checkout can be followed up. The block checkout sends it to the store by
 * itself, and the plugin reads it there.
 */
( function () {
	'use strict';

	const config = window.ancrmCheckout;
	if ( ! config || ! config.url || ! window.fetch ) {
		return;
	}
	const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
	const FIELDS = /^billing_(email|first_name|last_name|phone)$/;
	let sent = '';
	// One at a time, so what was typed last always arrives last.
	let busy = false;

	function value( name ) {
		const field = document.querySelector( '[name="' + name + '"]' );
		return field && typeof field.value === 'string'
			? field.value.trim()
			: '';
	}

	function send() {
		const email = value( 'billing_email' );
		const what = [
			email,
			value( 'billing_first_name' ),
			value( 'billing_last_name' ),
			value( 'billing_phone' ),
		].join( '\n' );
		if ( ! EMAIL.test( email ) || what === sent || busy ) {
			return;
		}
		sent = what;
		busy = true;
		const body = new URLSearchParams();
		body.set( 'nonce', config.nonce );
		body.set( 'email', email );
		body.set( 'first_name', value( 'billing_first_name' ) );
		body.set( 'last_name', value( 'billing_last_name' ) );
		body.set( 'phone', value( 'billing_phone' ) );
		window
			.fetch( config.url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/x-www-form-urlencoded',
				},
				body: body.toString(),
			} )
			.then(
				function () {
					busy = false;
					// Typed while this one was on its way: that goes now.
					send();
				},
				function () {
					busy = false;
					sent = '';
				}
			);
	}

	document.addEventListener(
		'change',
		function ( event ) {
			if ( event.target && FIELDS.test( event.target.name || '' ) ) {
				send();
			}
		},
		true
	);

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', send );
	} else {
		send();
	}
} )();
