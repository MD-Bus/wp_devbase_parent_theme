// The "Run the check" button on Theme Settings > Security > Login pages. Gets a real token with the saved site key, as a
// login form does, and has the server confirm it (login-check.php).
document.addEventListener( 'DOMContentLoaded', function () {
	var config = window.devbaseLoginCaptcha;
	var button = document.querySelector( '.devbase-login-captcha-run' );
	if ( ! config || ! button ) {
		return;
	}

	var box    = button.closest( '.acf-field' ); // Not the parent: SCF wraps the message's lines in <p>.
	var status = box.querySelector( '.devbase-login-captcha-status' );
	var result = box.querySelector( '.devbase-login-captcha-result' );
	var holder = box.querySelector( '.devbase-login-captcha-widget' );

	function say( text, colour ) {
		result.textContent = text;
		result.style.color = colour || '';
	}

	function load( src ) {
		return new Promise( function ( resolve, reject ) {
			var script = document.createElement( 'script' );
			script.src     = src;
			script.onload  = resolve;
			script.onerror = reject;
			document.head.appendChild( script );
		} );
	}

	function turnstileToken() {
		return ( window.turnstile ? Promise.resolve() : load( 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit' ) ).then( function () {
			return new Promise( function ( resolve, reject ) {
				holder.textContent = '';
				var slot = holder.appendChild( document.createElement( 'div' ) );
				window.turnstile.render( slot, { sitekey: config.siteKey, callback: resolve, 'error-callback': function () { reject(); return true; } } );
			} );
		} );
	}

	function recaptchaToken() {
		return ( window.grecaptcha ? Promise.resolve() : load( 'https://www.google.com/recaptcha/api.js?render=' + encodeURIComponent( config.siteKey ) ) ).then( function () {
			return new Promise( function ( resolve, reject ) {
				window.grecaptcha.ready( function () {
					try {
						window.grecaptcha.execute( config.siteKey, { action: 'login' } ).then( resolve, reject );
					} catch ( error ) {
						reject( error );
					}
				} );
			} );
		} );
	}

	function confirm( token ) {
		var data = new FormData();
		data.append( 'action', 'devbase_login_captcha_check' );
		data.append( '_wpnonce', config.nonce );
		data.append( 'token', token );

		return fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( response ) { return response.json(); } )
			.then( function ( answer ) {
				say( answer.data.message, answer.success ? '#008a20' : '#d63638' );
				if ( answer.success ) {
					status.textContent = answer.data.status;
				}
			} )
			.catch( function () { say( config.error, '#d63638' ); } );
	}

	button.addEventListener( 'click', function () {
		if ( ! config.provider ) {
			say( config.noKeys, '#d63638' );
			return;
		}

		button.disabled = true;
		say( config.running );

		// A minute covers a person ticking Turnstile's box; a widget that never answers must not hang the button.
		var timeout = new Promise( function ( resolve, reject ) { window.setTimeout( reject, 60000 ); } );

		Promise.race( [ 'turnstile' === config.provider ? turnstileToken() : recaptchaToken(), timeout ] )
			.then( confirm, function () { say( config.noToken, '#d63638' ); } )
			.then( function () { button.disabled = false; } );
	} );
} );
