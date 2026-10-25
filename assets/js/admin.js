/*!
 * AutomateNexus CRM: the plugin's screens (show and hide parts, tag fields,
 * confirming Disconnect).
 */
( function () {
	'use strict';

	const text = window.ancrmAdmin || {};

	function format( pattern, value ) {
		return String( pattern || '%s' ).replace( '%s', value );
	}

	// Buttons that show or hide a part of the screen.
	document.addEventListener( 'click', function ( event ) {
		const button = event.target.closest
			? event.target.closest( '[data-ancrm-toggle]' )
			: null;
		if ( ! button ) {
			return;
		}
		const part = document.getElementById(
			button.getAttribute( 'data-ancrm-toggle' )
		);
		if ( ! part ) {
			return;
		}
		const open = part.hasAttribute( 'hidden' );
		if ( open ) {
			part.removeAttribute( 'hidden' );
		} else {
			part.setAttribute( 'hidden', '' );
		}
		button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
		if ( open ) {
			const field = part.querySelector(
				'input:not([type=hidden]), select, textarea'
			);
			if ( field ) {
				field.focus();
			}
		}
	} );

	// Disconnect asks first.
	document.addEventListener( 'submit', function ( event ) {
		const form = event.target;
		if (
			form &&
			form.getAttribute &&
			form.getAttribute( 'data-ancrm-confirm' ) === 'disconnect'
		) {
			// eslint-disable-next-line no-alert -- the same native confirm WordPress uses before deleting.
			if ( ! window.confirm( text.confirmDisconnect ) ) {
				event.preventDefault();
			}
		}
	} );

	// "Chosen pages" shows the list of pages.
	document.addEventListener( 'change', function ( event ) {
		const select = event.target;
		if (
			! select ||
			! select.getAttribute ||
			! select.hasAttribute( 'data-ancrm-show-when' )
		) {
			return;
		}
		const part = document.getElementById(
			select.getAttribute( 'data-ancrm-target' )
		);
		if ( part ) {
			if (
				select.value === select.getAttribute( 'data-ancrm-show-when' )
			) {
				part.removeAttribute( 'hidden' );
			} else {
				part.setAttribute( 'hidden', '' );
			}
		}
	} );

	// Tag fields: chips with a remove button, "+ Add tag" for a workspace tag or a new name.
	function setUpTags( box ) {
		const name = box.getAttribute( 'data-name' );
		let tags = [];
		try {
			tags = JSON.parse( box.getAttribute( 'data-tags' ) || '[]' );
		} catch {
			tags = [];
		}
		const input = box.querySelector( '.ancrm-tags__input' );
		const add = box.querySelector( '.ancrm-tags__add' );

		function has( value ) {
			const hidden = box.querySelectorAll( 'input[type=hidden]' );
			for ( let i = 0; i < hidden.length; i++ ) {
				if ( hidden[ i ].value.toLowerCase() === value.toLowerCase() ) {
					return true;
				}
			}
			return false;
		}

		function chip( label, value ) {
			const span = document.createElement( 'span' );
			span.className = 'ancrm-tag';
			span.appendChild( document.createTextNode( label ) );
			const remove = document.createElement( 'button' );
			remove.type = 'button';
			remove.className = 'ancrm-tag__x';
			remove.setAttribute(
				'aria-label',
				format( text.removeTag, label )
			);
			remove.textContent = '✕';
			span.appendChild( remove );
			const hidden = document.createElement( 'input' );
			hidden.type = 'hidden';
			hidden.name = name;
			hidden.value = value;
			span.appendChild( hidden );
			box.insertBefore( span, input );
		}

		function commit() {
			const typed = input.value.trim().slice( 0, 60 );
			input.value = '';
			input.setAttribute( 'hidden', '' );
			add.removeAttribute( 'hidden' );
			if ( ! typed ) {
				add.focus();
				return;
			}
			let found = null;
			for ( let i = 0; i < tags.length; i++ ) {
				if ( tags[ i ].name.toLowerCase() === typed.toLowerCase() ) {
					found = tags[ i ];
				}
			}
			const value = found ? found.id : typed;
			if ( ! has( value ) ) {
				chip(
					found ? found.name : format( text.newTag, typed ),
					value
				);
			}
			add.focus();
		}

		box.addEventListener( 'click', function ( event ) {
			if ( event.target.classList.contains( 'ancrm-tag__x' ) ) {
				const gone = event.target.parentNode;
				gone.parentNode.removeChild( gone );
				add.focus();
			} else if ( event.target === add ) {
				add.setAttribute( 'hidden', '' );
				input.removeAttribute( 'hidden' );
				input.focus();
			}
		} );
		input.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Enter' ) {
				event.preventDefault();
				commit();
			} else if ( event.key === 'Escape' ) {
				input.value = '';
				commit();
			}
		} );
		input.addEventListener( 'blur', commit );
	}

	const boxes = document.querySelectorAll( '[data-ancrm-tags]' );
	for ( let i = 0; i < boxes.length; i++ ) {
		setUpTags( boxes[ i ] );
	}
} )();
