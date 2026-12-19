( function () {
	'use strict';

	var CHECK_SVG =
		'<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>';

	function bindEditionSelector() {
		var wrap = document.getElementById( 'zpwc-ed-wrap' );
		if ( ! wrap ) {
			return;
		}
		wrap.addEventListener( 'change', function () {
			var cards = wrap.querySelectorAll( '.zpwc-ed-card' );
			cards.forEach( function ( card ) {
				var input = card.querySelector( 'input' );
				card.classList.toggle( 'is-selected', Boolean( input && input.checked ) );
			} );
		} );
	}

	function copyText( text ) {
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			return navigator.clipboard.writeText( text );
		}
		return new Promise( function ( resolve, reject ) {
			try {
				var field = document.createElement( 'textarea' );
				field.value = text;
				field.setAttribute( 'readonly', '' );
				field.style.position = 'fixed';
				field.style.opacity = '0';
				document.body.appendChild( field );
				field.select();
				var ok = document.execCommand( 'copy' );
				document.body.removeChild( field );
				if ( ok ) {
					resolve();
				} else {
					reject( new Error( 'Copy failed' ) );
				}
			} catch ( err ) {
				reject( err );
			}
		} );
	}

	function bindActions() {
		document.addEventListener( 'click', function ( event ) {
			var disconnect = event.target.closest( '.zpwc-disconnect-btn' );
			if ( disconnect ) {
				var msg = disconnect.getAttribute( 'data-confirm' ) || '';
				if ( msg && ! window.confirm( msg ) ) {
					event.preventDefault();
				}
				return;
			}

			var button = event.target.closest( '.zpwc-copy-btn' );
			if ( ! button ) {
				return;
			}

			var value = button.getAttribute( 'data-copy' ) || '';
			if ( ! value ) {
				return;
			}

			copyText( value )
				.then( function () {
					var original = button.getAttribute( 'data-orig' ) || button.innerHTML;
					button.setAttribute( 'data-orig', original );
					button.innerHTML = CHECK_SVG;
					button.classList.add( 'is-copied' );
					window.setTimeout( function () {
						button.innerHTML = original;
						button.classList.remove( 'is-copied' );
					}, 1500 );
				} )
				.catch( function () {
					// Clipboard permission denied or unavailable.
				} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function () {
			bindEditionSelector();
			bindActions();
		} );
	} else {
		bindEditionSelector();
		bindActions();
	}
} )();
