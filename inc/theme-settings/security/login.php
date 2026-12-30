<?php

// The CAPTCHA on the login pages: WordPress's own (log in, lost password, register) and WooCommerce's My Account forms
// (log in, register, lost password). Uses the provider and keys of Theme Settings > Security. Off until an administrator
// switches it on AND the check on the Login tab has passed with the current keys (login-check.php).
//
// NOBODY MAY BE LOCKED OUT BY A BROKEN CAPTCHA, so:
//   - It works only for the exact provider, keys and domain the check passed with. New keys, or a copy of the site on
//     another domain, pause it until the check passes again.
//   - A provider that is down, or that refuses our own keys, lets the login through. The login limit (ASE) still counts.
//   - define( 'DEVBASE_LOGIN_CAPTCHA', false ); in wp-config.php turns it off.
//
// Only forms a person fills in are covered. XML-RPC, application passwords and Brand Relay's one-click login have no form.

/** Identifies the provider, keys and domain in use, so a passed check counts for them only. '' without complete keys. */
function devbase_login_captcha_fingerprint() {
	$provider = devbase_security_active_provider();

	if ( null === $provider ) {
		return '';
	}

	$site_key = (string) get_field( $provider . '_site_key', 'option' );
	$secret   = (string) get_field( $provider . '_secret_key', 'option' );

	if ( '' === $site_key || '' === $secret ) {
		return '';
	}

	return hash( 'sha256', implode( '|', array( $provider, $site_key, $secret, (string) wp_parse_url( site_url(), PHP_URL_HOST ), (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) );
}

/** Whether the check has passed for the provider, keys and domain in use now. */
function devbase_login_captcha_checked() {
	$check       = get_option( 'devbase_login_captcha_check' );
	$fingerprint = devbase_login_captcha_fingerprint();

	return '' !== $fingerprint && is_array( $check ) && hash_equals( $fingerprint, (string) ( $check['fingerprint'] ?? '' ) );
}

/** Whether the login pages ask for the CAPTCHA right now. */
function devbase_login_captcha_active() {
	if ( defined( 'DEVBASE_LOGIN_CAPTCHA' ) && ! DEVBASE_LOGIN_CAPTCHA ) {
		return false;
	}

	return function_exists( 'get_field' ) && get_field( 'login_captcha_enabled', 'option' ) && devbase_login_captcha_checked();
}

/**
 * The lowest reCAPTCHA score that may log in: 0.3, or the forms' Minimum Score when that is lower. Gentler than a form
 * because v3 gives a real person with a low score nothing to click, and the password is still checked.
 */
function devbase_login_captcha_min_score() {
	return (float) apply_filters( 'devbase/security/login_min_score', min( 0.3, devbase_security_recaptcha_min_score() ) );
}

/** The widget for a login form, with what makes it wait for its token. '' when the login pages are not protected. */
function devbase_login_captcha_widget() {
	if ( ! devbase_login_captcha_active() ) {
		return '';
	}

	if ( 'turnstile' === devbase_security_active_provider() ) {
		$file = '/assets/js/turnstile-login.js';
		wp_enqueue_script( 'devbase-turnstile-login', get_template_directory_uri() . $file, array(), (string) filemtime( get_template_directory() . $file ), array( 'in_footer' => true ) );
	}

	return '<div class="devbase-login-captcha">' . devbase_security_widget_html( 'login' ) . '</div>';
}

/**
 * Whether this request may go on. Asks the provider once per request, however many hooks ask.
 */
function devbase_login_captcha_passes() {
	static $answers = array();

	if ( ! devbase_login_captcha_active() ) {
		return true;
	}

	$token = devbase_security_request_token();

	if ( ! isset( $answers[ $token ] ) || '' === $token ) {
		// No token: a bot, or a browser that could not load the widget because the provider is down. Ask which.
		$answers[ $token ] = '' === $token
			? devbase_login_captcha_provider_down()
			: 'refused' !== devbase_security_check_token( $token, 'login', devbase_login_captcha_min_score() )['result'];
	}

	return $answers[ $token ];
}

/** Whether the provider cannot answer now. Remembered for a minute: logins without a token are mostly bots. */
function devbase_login_captcha_provider_down() {
	$state = get_transient( 'devbase_login_captcha_provider' );

	if ( ! in_array( $state, array( 'up', 'down' ), true ) ) {
		$state = 'unavailable' === devbase_security_check_token( 'devbase-availability-check', 'login', 0 )['result'] ? 'down' : 'up';
		set_transient( 'devbase_login_captcha_provider', $state, MINUTE_IN_SECONDS );
	}

	return 'down' === $state;
}

function devbase_login_captcha_message() {
	return __( 'The security check did not pass. Please try again.', 'devbase_parent_theme' );
}

/** The same message in the form wp-login.php prints its own errors. */
function devbase_login_captcha_wp_message() {
	return '<strong>' . esc_html__( 'Error:', 'devbase_parent_theme' ) . '</strong> ' . esc_html( devbase_login_captcha_message() );
}

// --- The widget in each form ------------------------------------------------

function devbase_login_captcha_print() {
	echo devbase_login_captcha_widget(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}
foreach ( array( 'login_form', 'lostpassword_form', 'register_form', 'woocommerce_login_form', 'woocommerce_register_form', 'woocommerce_lostpassword_form' ) as $devbase_login_form ) {
	add_action( $devbase_login_form, 'devbase_login_captcha_print' );
}
unset( $devbase_login_form );

// wp_login_form(): a login form a theme prints on a page. It posts to wp-login.php too.
add_filter( 'login_form_middle', function ( $html ) {
	return $html . devbase_login_captcha_widget();
} );

// Turnstile is 300px wide and the login box leaves 272px: let it use the box's padding.
add_action( 'login_enqueue_scripts', function () {
	wp_add_inline_style( 'login', '.login .devbase-login-captcha .cf-turnstile { margin: 0 -14px 16px; }' );
} );

// --- The check on each form -------------------------------------------------

/**
 * wp-login.php. Tied to the sign-in itself and not to the page's `action`: several actions end in the same sign-in, and a
 * check on `action=login` alone could be walked around. Runs last, so it has the final word over the password.
 *
 * The error's code is 'empty_password' on purpose: WordPress does not report that one as a failed login, so a low score
 * does not count towards the login limit (three would shut a real person out), and the username stays filled in.
 */
function devbase_login_captcha_authenticate( $user ) {
	if ( ! did_action( 'login_init' ) || empty( $_POST['log'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return $user;
	}

	// Already refused for a reason that says more: nothing typed, or locked out by the login limit.
	if ( is_wp_error( $user ) && in_array( $user->get_error_code(), array( 'empty_username', 'empty_password', 'ip_address_blocked' ), true ) ) {
		return $user;
	}

	return devbase_login_captcha_passes() ? $user : new WP_Error( 'empty_password', devbase_login_captcha_wp_message() );
}
add_filter( 'authenticate', 'devbase_login_captcha_authenticate', PHP_INT_MAX );

/** Lost password, WordPress's and WooCommerce's. Not the "Send password reset" of the Users screen, which has no widget. */
function devbase_login_captcha_lost_password( $errors ) {
	if ( ! is_wp_error( $errors ) || ( ! did_action( 'login_init' ) && ! isset( $_POST['wc_reset_password'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return;
	}

	if ( ! devbase_login_captcha_passes() ) {
		$errors->add( 'devbase_captcha', did_action( 'login_init' ) ? devbase_login_captcha_wp_message() : devbase_login_captcha_message() );
	}
}
add_action( 'lostpassword_post', 'devbase_login_captcha_lost_password' );

/** wp-login.php?action=register. */
function devbase_login_captcha_registration( $errors ) {
	if ( did_action( 'login_init' ) && ! devbase_login_captcha_passes() ) {
		$errors->add( 'devbase_captcha', devbase_login_captcha_wp_message() );
	}

	return $errors;
}
add_filter( 'registration_errors', 'devbase_login_captcha_registration' );

/** WooCommerce's My Account forms. Runs before the password is looked at; an account made at checkout is not concerned. */
function devbase_login_captcha_woocommerce( $errors ) {
	if ( ! devbase_login_captcha_passes() ) {
		$errors->add( 'devbase_captcha', devbase_login_captcha_message() );
	}

	return $errors;
}
add_filter( 'woocommerce_process_login_errors', 'devbase_login_captcha_woocommerce' );
add_filter( 'woocommerce_process_registration_errors', 'devbase_login_captcha_woocommerce' );
