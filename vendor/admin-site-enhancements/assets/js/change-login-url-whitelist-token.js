/**
 * Change Login URL: add the signed "Allow login from" token to hand-built login forms.
 *
 * Forms rendered with wp_login_form() get the token on the server. Forms built by hand
 * that post straight to wp-login.php (e.g. the Divi Login module) do not, so the same
 * hidden fields are added here. Data comes from wp_localize_script() as
 * asenhaLoginWhitelistToken.fields (field name => value).
 *
 * @since 9.5.2
 */
( function () {
	'use strict';

	var data = window.asenhaLoginWhitelistToken;

	if ( ! data || ! data.fields || 'object' !== typeof data.fields ) {
		return;
	}

	/**
	 * Whether a form posts to this site's wp-login.php.
	 *
	 * @param {HTMLFormElement} form Form element.
	 * @return {boolean} True for a same-site POST form targeting wp-login.php.
	 */
	function isWpLoginForm( form ) {
		var method, action, url;

		if ( ! form || 'FORM' !== form.nodeName ) {
			return false;
		}

		method = ( form.getAttribute( 'method' ) || '' ).toLowerCase();
		action = form.getAttribute( 'action' ) || '';

		if ( 'post' !== method || '' === action ) {
			return false;
		}

		try {
			url = new URL( action, window.location.href );
		} catch ( error ) {
			return false;
		}

		return url.origin === window.location.origin && /\/wp-login\.php$/.test( url.pathname );
	}

	/**
	 * Append the token fields a form does not have yet.
	 *
	 * @param {HTMLFormElement} form Form element.
	 */
	function addTokenFields( form ) {
		Object.keys( data.fields ).forEach( function ( name ) {
			var i, input;

			for ( i = 0; i < form.elements.length; i++ ) {
				if ( form.elements[ i ].name === name ) {
					return;
				}
			}

			input = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = name;
			input.value = String( data.fields[ name ] );
			form.appendChild( input );
		} );
	}

	function addTokenFieldsToAllForms() {
		Array.prototype.forEach.call( document.querySelectorAll( 'form' ), function ( form ) {
			if ( isWpLoginForm( form ) ) {
				addTokenFields( form );
			}
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', addTokenFieldsToAllForms );
	} else {
		addTokenFieldsToAllForms();
	}

	// Forms added after page load (popups, off-canvas panels) get the fields when submitted.
	document.addEventListener(
		'submit',
		function ( event ) {
			if ( isWpLoginForm( event.target ) ) {
				addTokenFields( event.target );
			}
		},
		true
	);
} )();
