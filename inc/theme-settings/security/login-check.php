<?php

// The Login tab of Theme Settings > Security: its fields, where the protection stands, and the check that must pass before
// it does anything (login.php). The check is a real one: this browser gets a token with the SAVED keys, and the server
// has the provider confirm it, exactly as a login will.

/** The tab's fields, for the Security field group (settings.php). */
function devbase_login_captcha_fields() {
	return array(
		array(
			'key'   => 'field_devbase_login_captcha_tab',
			'label' => __( 'Login pages', 'devbase_parent_theme' ),
			'name'  => '',
			'type'  => 'tab',
		),
		array(
			'key'           => 'field_devbase_login_captcha_enabled',
			'label'         => __( 'Protect login pages', 'devbase_parent_theme' ),
			'name'          => 'login_captcha_enabled',
			'type'          => 'true_false',
			'ui'            => 1,
			'default_value' => 0,
			'instructions'  => __( 'Asks for the active CAPTCHA (Turnstile or reCAPTCHA) on the WordPress and WooCommerce log in, lost password and registration forms. It starts once the check below has passed.', 'devbase_parent_theme' ),
		),
		array(
			'key'     => 'field_devbase_login_captcha_check',
			'label'   => __( 'Status', 'devbase_parent_theme' ),
			'name'    => '',
			'type'    => 'message',
			'message' => '<p class="devbase-login-captcha-status">' . esc_html( is_admin() ? devbase_login_captcha_status() : '' ) . '</p>'
				. '<div class="devbase-login-captcha-widget"></div>'
				. '<button type="button" class="button devbase-login-captcha-run">' . esc_html__( 'Run the check', 'devbase_parent_theme' ) . '</button> '
				. '<span class="devbase-login-captcha-result" role="status"></span>',
		),
	);
}

/** Where the protection stands, in one sentence. */
function devbase_login_captcha_status() {
	if ( defined( 'DEVBASE_LOGIN_CAPTCHA' ) && ! DEVBASE_LOGIN_CAPTCHA ) {
		return __( 'Off: switched off in wp-config.php (DEVBASE_LOGIN_CAPTCHA).', 'devbase_parent_theme' );
	}

	if ( '' === devbase_login_captcha_fingerprint() ) {
		return __( 'Not protecting: turn on Turnstile or reCAPTCHA with both keys and save first.', 'devbase_parent_theme' );
	}

	if ( ! devbase_login_captcha_checked() ) {
		return __( 'Not protecting: the check has not passed with the current keys and domain. Run it below.', 'devbase_parent_theme' );
	}

	return get_field( 'login_captcha_enabled', 'option' )
		? __( 'On: the login pages are protected.', 'devbase_parent_theme' )
		: __( 'Off: the check has passed. Switch it on and save to protect the login pages.', 'devbase_parent_theme' );
}

add_action( 'admin_enqueue_scripts', function () {
	if ( ! devbase_settings_page_is( 'security-settings' ) ) {
		return;
	}

	$provider = devbase_security_active_provider();
	$file     = '/inc/theme-settings/security/login-check.js';

	wp_enqueue_script( 'devbase-login-captcha-check', get_template_directory_uri() . $file, array(), (string) filemtime( get_template_directory() . $file ), true );
	wp_localize_script( 'devbase-login-captcha-check', 'devbaseLoginCaptcha', array(
		'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
		'nonce'    => wp_create_nonce( 'devbase_login_captcha_check' ),
		'provider' => '' === devbase_login_captcha_fingerprint() ? '' : (string) $provider,
		'siteKey'  => null === $provider ? '' : (string) get_field( $provider . '_site_key', 'option' ),
		'running'  => __( 'Checking…', 'devbase_parent_theme' ),
		'noKeys'   => __( 'Turn on Turnstile or reCAPTCHA with both keys and save first: the check uses the saved settings.', 'devbase_parent_theme' ),
		'noToken'  => __( 'The CAPTCHA did not load or refused this site. Check the site key and that this domain is allowed for it.', 'devbase_parent_theme' ),
		'error'    => __( 'The check could not be run. Reload the page and try again.', 'devbase_parent_theme' ),
	) );
} );

/** Judges the token the browser got. On success, remembers what it passed with. */
function devbase_login_captcha_run_check( $token ) {
	$fingerprint = devbase_login_captcha_fingerprint();

	if ( '' === $fingerprint ) {
		return new WP_Error( 'keys', __( 'Turn on Turnstile or reCAPTCHA with both keys and save first: the check uses the saved settings.', 'devbase_parent_theme' ) );
	}

	$answer = devbase_security_check_token( $token, 'login', devbase_login_captcha_min_score() );

	if ( 'ok' !== $answer['result'] ) {
		if ( 'score' === $answer['reason'] ) {
			/* translators: 1: this visitor's reCAPTCHA score, 2: the lowest score that passes. */
			return new WP_Error( 'score', sprintf( __( 'The keys work, but Google scored you %1$s and logging in needs %2$s: you could be refused. Use Turnstile for the login pages.', 'devbase_parent_theme' ), number_format_i18n( $answer['score'], 1 ), number_format_i18n( devbase_login_captcha_min_score(), 1 ) ) );
		}

		if ( 'hostname' === $answer['reason'] ) {
			return new WP_Error( 'hostname', __( 'The CAPTCHA answered for another domain than this site\'s.', 'devbase_parent_theme' ) );
		}

		return new WP_Error( 'unavailable' === $answer['result'] ? 'unavailable' : 'refused', 'unavailable' === $answer['result']
			? __( 'The provider did not answer or refused the secret key. Check the secret key and try again.', 'devbase_parent_theme' )
			: __( 'The provider refused the token. Check that the site key and the secret key belong together.', 'devbase_parent_theme' ) );
	}

	update_option( 'devbase_login_captcha_check', array( 'fingerprint' => $fingerprint, 'time' => time() ), true );

	return true;
}

add_action( 'wp_ajax_devbase_login_captcha_check', function () {
	check_ajax_referer( 'devbase_login_captcha_check' );

	if ( ! current_user_can( devbase_settings_capability() ) ) {
		wp_send_json_error( array( 'message' => __( 'Permission denied.', 'devbase_parent_theme' ) ) );
	}

	$result = devbase_login_captcha_run_check( isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '' );

	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	wp_send_json_success( array( 'message' => __( 'The check passed.', 'devbase_parent_theme' ), 'status' => devbase_login_captcha_status() ) );
} );
