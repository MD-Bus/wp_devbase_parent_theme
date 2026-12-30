<?php

// Reusable API for any form in this theme that needs a CAPTCHA: it never
// talks to Turnstile or reCAPTCHA directly. It asks these functions "which
// provider is active" and "does this token check out," and they handle
// whichever one is actually configured. Security Settings enforces that at
// most one provider is enabled at once (see settings.php), so there's never
// an ambiguous "both active" case here.
//
// reCAPTCHA here is v3 ONLY: score-based, invisible, no checkbox. A v2 or an
// Enterprise key is the wrong type and Google answers "Invalid key type". The
// page loads only assets/js/recaptcha-v3.js, which loads Google's script (with the
// site key, render=KEY) the first time a form is touched and keeps a fresh one-use
// token in a hidden g-recaptcha-response field of each form. The server accepts it only when Google says it is
// genuine, is for the expected action, and scores at least the minimum set in
// Security Settings.

/**
 * Which provider (if any) is currently active.
 *
 * @return string|null 'turnstile', 'recaptcha', or null if neither is enabled.
 */
function devbase_security_active_provider() {
	if ( get_field( 'turnstile_enabled', 'option' ) ) {
		return 'turnstile';
	}

	if ( get_field( 'recaptcha_enabled', 'option' ) ) {
		return 'recaptcha';
	}

	return null;
}

/**
 * The widget markup for the currently active provider, ready to echo/print
 * straight into a form. Empty string if no provider is active — forms
 * should just skip rendering (and skip verification) in that case.
 *
 * @param string $action The reCAPTCHA action to make the token for. '' is the forms' own.
 */
function devbase_security_widget_html( $action = '' ) {
	$provider = devbase_security_active_provider();

	if ( 'turnstile' === $provider ) {
		$site_key = get_field( 'turnstile_site_key', 'option' );
		if ( empty( $site_key ) ) {
			return '';
		}

		wp_enqueue_script( 'devbase-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, true );

		return '<div class="cf-turnstile" data-sitekey="' . esc_attr( $site_key ) . '"' . ( 'login' === $action ? ' data-before-interactive-callback="devbaseTurnstileInteractive"' : '' ) . '></div>';
	}

	if ( 'recaptcha' === $provider ) {
		$site_key = get_field( 'recaptcha_site_key', 'option' );
		if ( empty( $site_key ) ) {
			return '';
		}

		// Only OUR script is enqueued. Google's (about 350 KiB, plus a frame, a stylesheet and a font) is
		// loaded by it on demand, the first time someone touches a form, so pages that merely have a form in
		// the footer do not pay for it. The site key travels in the field's data-sitekey.
		wp_enqueue_script( 'devbase-recaptcha-v3', get_template_directory_uri() . '/assets/js/recaptcha-v3.js', array(), (string) filemtime( get_template_directory() . '/assets/js/recaptcha-v3.js' ), array( 'in_footer' => true, 'strategy' => 'defer' ) );

		return '<input type="hidden" name="g-recaptcha-response" value="" data-devbase-recaptcha data-sitekey="' . esc_attr( $site_key ) . '" data-action="' . esc_attr( '' !== $action ? $action : devbase_security_recaptcha_action() ) . '">';
	}

	return '';
}

/**
 * The action name a v3 token is minted for and must be checked against, so a
 * token earned on one kind of page cannot be replayed as another. Filterable.
 */
function devbase_security_recaptcha_action() {
	return (string) apply_filters( 'devbase/security/recaptcha_action', 'submit' );
}

/**
 * The lowest v3 score (0.0 bot ... 1.0 human) that is let through. Set in
 * Security Settings; 0.5 is Google's own default for a form.
 */
function devbase_security_recaptcha_min_score() {
	$score = get_field( 'recaptcha_min_score', 'option' );

	return ( is_numeric( $score ) && (float) $score > 0 && (float) $score <= 1 ) ? (float) $score : 0.5;
}

/**
 * The hostnames a CAPTCHA token may come from: this site's own (home and site address, with and
 * without www). A site served under more names (staging, a second domain) adds them with the
 * devbase/security/allowed_hostnames filter.
 *
 * @return string[]
 */
function devbase_security_allowed_hostnames() {
	$hosts = array();

	foreach ( array( home_url(), site_url() ) as $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

		if ( '' !== $host ) {
			$hosts[] = $host;
			$hosts[] = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host;
		}
	}

	return array_values( array_unique( array_map( 'strtolower', (array) apply_filters( 'devbase/security/allowed_hostnames', $hosts ) ) ) );
}

/**
 * Has the active provider judge a token.
 *
 * 'unavailable' is kept apart from 'refused': the provider did not answer, or it refused OUR secret key. A form treats both
 * as a refusal; the login pages (login.php) must not lock people out over it.
 *
 * @param string $token     The token sent with the form.
 * @param string $action    The reCAPTCHA action it must have been made for.
 * @param float  $min_score The lowest reCAPTCHA score let through.
 * @return array{result:string,reason:string,score:?float} result: 'ok', 'refused' or 'unavailable'.
 */
function devbase_security_check_token( $token, $action, $min_score ) {
	$answer = static function ( $result, $reason = '', $score = null ) {
		return array( 'result' => $result, 'reason' => $reason, 'score' => $score );
	};

	// Refused here, so that a monstrous or malformed "token" cannot make the provider's answer look like a breakdown.
	if ( ! is_string( $token ) || ! preg_match( '/^[A-Za-z0-9._~:+\/=-]{1,8192}$/D', $token ) ) {
		return $answer( 'refused', 'token' );
	}

	$provider = devbase_security_active_provider();

	if ( 'turnstile' === $provider ) {
		$secret = get_field( 'turnstile_secret_key', 'option' );
		$url    = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
	} else {
		$secret = get_field( 'recaptcha_secret_key', 'option' );
		$url    = 'https://www.google.com/recaptcha/api/siteverify';
	}

	if ( empty( $secret ) ) {
		return $answer( 'unavailable', 'secret' );
	}

	$response = wp_remote_post( $url, array(
		'timeout' => 10,
		'body'    => array(
			'secret'   => $secret,
			'response' => $token,
			'remoteip' => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
		),
	) );

	$body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );

	if ( ! is_array( $body ) || ! isset( $body['success'] ) ) {
		return $answer( 'unavailable', 'no-answer' );
	}

	if ( empty( $body['success'] ) ) {
		$ours = array_intersect( (array) ( $body['error-codes'] ?? array() ), array( 'missing-input-secret', 'invalid-input-secret', 'internal-error' ) );

		return $ours ? $answer( 'unavailable', (string) reset( $ours ) ) : $answer( 'refused', 'token' );
	}

	// The token must have been earned on this site. Both providers name the hostname the widget
	// ran on; a token from another site using the same keys is refused.
	if ( isset( $body['hostname'] ) && ! in_array( strtolower( (string) $body['hostname'] ), devbase_security_allowed_hostnames(), true ) ) {
		return $answer( 'refused', 'hostname' );
	}

	if ( 'recaptcha' !== $provider ) {
		return $answer( 'ok' );
	}

	// v3: "success" only means Google recognised the token. Whether to trust the
	// visitor is the score, and the token must be for the action we asked for.
	// An answer with no score is not a v3 answer (a v2 key's, say), so it fails.
	if ( ! isset( $body['score'] ) || ! is_numeric( $body['score'] ) ) {
		return $answer( 'refused', 'not-v3' );
	}

	// A v3 answer always names its action: one without it is not accepted.
	if ( ! isset( $body['action'] ) || $action !== $body['action'] ) {
		return $answer( 'refused', 'action' );
	}

	$score = (float) $body['score'];

	return $score >= $min_score ? $answer( 'ok', '', $score ) : $answer( 'refused', 'score', $score );
}

/**
 * Verifies a submitted CAPTCHA token against whichever provider is active.
 *
 * @param string $token The token submitted with the form (field name
 *                       'cf-turnstile-response' for Turnstile, 'g-recaptcha-response'
 *                       for reCAPTCHA — read the right one before calling this).
 * @return bool True if verification passed, or if no provider is active
 *              (nothing to check, so nothing blocks the form). False only
 *              when a provider is active and the token failed verification.
 */
function devbase_security_verify( $token ) {
	if ( null === devbase_security_active_provider() ) {
		return true;
	}

	return 'ok' === devbase_security_check_token( $token, devbase_security_recaptcha_action(), devbase_security_recaptcha_min_score() )['result'];
}

/**
 * The token sent for the active provider, '' when there is none.
 *
 * @param array|null $data The submitted values, raw (slashed, as in $_POST). Null reads $_POST.
 */
function devbase_security_request_token( $data = null ) {
	$data  = is_array( $data ) ? $data : $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	$field = 'turnstile' === devbase_security_active_provider() ? 'cf-turnstile-response' : 'g-recaptcha-response';

	return isset( $data[ $field ] ) && is_string( $data[ $field ] ) ? sanitize_text_field( wp_unslash( $data[ $field ] ) ) : '';
}

/**
 * Convenience wrapper for the common case: read the right field for whichever
 * provider is active from the submitted data and verify it in one call.
 * Returns true (nothing to check) when no provider is active, same as
 * devbase_security_verify().
 *
 * @param array|null $data The submitted values, raw (slashed, as in $_POST).
 *                         Null reads $_POST.
 */
function devbase_security_verify_request( $data = null ) {
	return devbase_security_verify( devbase_security_request_token( $data ) );
}
