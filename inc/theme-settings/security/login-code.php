<?php

// A login code by email (Theme Settings > Security > Login code). After a right password, people who work on the site type
// a 6-digit code sent to their address, unless this browser was remembered on this network in the last 30 days.
//
// The question comes BEFORE WordPress logs anyone in: the password is checked on `authenticate`, and no session exists
// until the code is right. Only a password leads here. Brand Relay's one-click login, a host's or a social login, and
// application passwords use none, so they are never asked.
//
// NOBODY MAY BE LOCKED OUT BY BROKEN EMAIL, so:
//   - It can be switched on only by typing a code that arrived, and works only for the domain and email settings that code
//     was sent with. Other settings, or a copy of the site elsewhere, pause it until a new code is confirmed.
//   - When the code cannot be sent (or the person has no valid address), the login goes on without it. The tab says so.
//   - Sending may take 10 seconds, not PHPMailer's five minutes.
// Still locked out? define( 'DEVBASE_LOGIN_CODE', false ); in wp-config.php turns it off.

define( 'DEVBASE_LOGIN_CODE_META', 'devbase_login_code' );
define( 'DEVBASE_LOGIN_CODE_COOKIE', 'wordpress_devbase_code' );
define( 'DEVBASE_LOGIN_CODE_DEVICE_COOKIE', 'wordpress_devbase_device_' );
define( 'DEVBASE_LOGIN_CODE_TTL', 10 * MINUTE_IN_SECONDS );
define( 'DEVBASE_LOGIN_CODE_DAYS', 30 );
define( 'DEVBASE_LOGIN_CODE_MAX', 10 ); // Codes sent per person per hour. Wrong codes: devbase_login_code_max_wrong().
define( 'DEVBASE_LOGIN_CODE_NETWORKS', 5 ); // Networks remembered per browser: home, office, phone…

// --- The tab ----------------------------------------------------------------

/** The tab's fields, for the Security field group (settings.php). */
function devbase_login_code_fields() {
	$on = array( array( array( 'field' => 'field_devbase_login_code_enabled', 'operator' => '==', 'value' => '1' ) ) );

	return array(
		array(
			'key'   => 'field_devbase_login_code_tab',
			'label' => __( 'Login code', 'devbase_parent_theme' ),
			'name'  => '',
			'type'  => 'tab',
		),
		array(
			'key'           => 'field_devbase_login_code_enabled',
			'label'         => __( 'Email a code at login', 'devbase_parent_theme' ),
			'name'          => 'login_code_enabled',
			'type'          => 'true_false',
			'ui'            => 1,
			'default_value' => 0,
			'instructions'  => __( 'After their password, people who work on the site type a code sent to their email address: on a new browser, on a new network, and every 30 days. Customers are not asked.', 'devbase_parent_theme' ),
		),
		array(
			'key'               => 'field_devbase_login_code_confirm',
			'label'             => __( 'Code received', 'devbase_parent_theme' ),
			'name'              => 'login_code_confirm',
			'type'              => 'text',
			'instructions'      => __( 'To switch it on, save once: a code is sent to your own email address. Type it here and save again.', 'devbase_parent_theme' ),
			'conditional_logic' => $on,
		),
		array(
			'key'               => 'field_devbase_login_code_max_wrong',
			'label'             => __( 'Wrong codes allowed per hour', 'devbase_parent_theme' ),
			'name'              => 'login_code_max_wrong',
			'type'              => 'number',
			'default_value'     => 5,
			'min'               => 3,
			'max'               => 20,
			'step'              => 1,
			'instructions'      => __( 'After this many, the person has to wait until the hour is over. From 3 to 20.', 'devbase_parent_theme' ),
			'conditional_logic' => $on,
		),
	);
}

/** How many wrong codes a person may type per hour: the setting, 5 when it was never saved, always between 3 and 20. */
function devbase_login_code_max_wrong() {
	$max = (int) get_field( 'login_code_max_wrong', 'option' );

	return $max ? min( 20, max( 3, $max ) ) : 5;
}

// Never stored, and not shown once it is on.
add_filter( 'acf/update_value/key=field_devbase_login_code_confirm', '__return_empty_string' );
add_filter( 'acf/prepare_field/key=field_devbase_login_code_confirm', function ( $field ) {
	return devbase_login_code_active() ? false : $field;
} );

// Says when it is on but not asking.
add_filter( 'acf/prepare_field/key=field_devbase_login_code_enabled', function ( $field ) {
	$status = is_array( $field ) ? devbase_login_code_status() : '';

	if ( '' !== $status ) {
		$field['instructions'] .= '<br><strong>' . esc_html( $status ) . '</strong>';
	}

	return $field;
} );

/** What an administrator has to know about it, or ''. */
function devbase_login_code_status() {
	if ( ! get_field( 'login_code_enabled', 'option' ) ) {
		return '';
	}

	if ( defined( 'DEVBASE_LOGIN_CODE' ) && ! DEVBASE_LOGIN_CODE ) {
		return __( 'Paused: switched off in wp-config.php (DEVBASE_LOGIN_CODE).', 'devbase_parent_theme' );
	}

	if ( devbase_login_code_other_plugin() ) {
		return __( 'Paused: another plugin already asks for a second step at login.', 'devbase_parent_theme' );
	}

	if ( ! devbase_login_code_active() ) {
		return __( 'Paused: the email settings or the domain changed. Save to get a new code and confirm that email still arrives.', 'devbase_parent_theme' );
	}

	$failed = (int) get_option( 'devbase_login_code_failed' );

	/* translators: %s: date and time */
	return $failed ? sprintf( __( 'Email is not working: on %s a code could not be sent and the login went on without it.', 'devbase_parent_theme' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $failed ) ) : '';
}

/** Identifies the domain and the way the site sends email, so a confirmed code counts for them only. */
function devbase_login_code_fingerprint() {
	$parts = array( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

	foreach ( array( 'smtp_enabled', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'smtp_password', 'smtp_from_email', 'mail_api_enabled' ) as $name ) {
		$parts[] = (string) get_field( $name, 'option' );
	}

	$api     = devbase_mail_api_active_provider();
	$parts[] = $api ? $api . wp_json_encode( devbase_mail_api_settings( $api ) ) : '';

	return hash( 'sha256', implode( '|', $parts ) );
}

/** Whether another plugin already asks for a second step. */
function devbase_login_code_other_plugin() {
	$active  = array_merge( (array) get_option( 'active_plugins', array() ), is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array() );
	$folders = array_map( 'dirname', array_map( 'strval', $active ) );
	$other   = array_intersect( $folders, array( 'two-factor', 'wp-2fa', 'wp-2fa-premium', 'wordfence-login-security', 'miniorange-2-factor-authentication', 'two-factor-authentication' ) );

	return (bool) apply_filters( 'devbase/login_code/other_plugin', (bool) $other );
}

/** Whether logins ask for a code now. */
function devbase_login_code_active() {
	if ( ( defined( 'DEVBASE_LOGIN_CODE' ) && ! DEVBASE_LOGIN_CODE ) || ! function_exists( 'get_field' ) || ! get_field( 'login_code_enabled', 'option' ) ) {
		return false;
	}

	return get_option( 'devbase_login_code_confirmed' ) === devbase_login_code_fingerprint() && ! devbase_login_code_other_plugin();
}

/** Switching it on takes a code that arrived. Returns why not yet, or ''. */
function devbase_login_code_confirm( WP_User $user, $typed ) {
	$key     = 'devbase_login_code_confirm_' . $user->ID;
	$pending = get_transient( $key );
	$typed   = preg_replace( '/\D/', '', is_string( $typed ) ? $typed : '' );

	if ( '' !== $typed && is_string( $pending ) ) {
		if ( hash_equals( $pending, devbase_login_code_hash( $typed, 'confirm' . $user->ID ) ) ) {
			// Kept: SCF validates a save twice.
			update_option( 'devbase_login_code_confirmed', devbase_login_code_fingerprint(), true );
			delete_option( 'devbase_login_code_failed' );

			return '';
		}

		return __( 'This is not the code that was sent. Check the latest email and try again.', 'devbase_parent_theme' );
	}

	$code = devbase_login_code_make();

	if ( ! devbase_login_code_mail( $user, $code ) ) {
		return __( 'The email could not be sent, so the login code cannot be switched on. Check the email settings first.', 'devbase_parent_theme' );
	}

	set_transient( $key, devbase_login_code_hash( $code, 'confirm' . $user->ID ), DEVBASE_LOGIN_CODE_TTL );

	/* translators: %s: email address */
	return sprintf( __( 'A code was sent to %s. Type it in "Code received" and save again.', 'devbase_parent_theme' ), $user->user_email );
}

add_action( 'acf/validate_save_post', function () {
	$acf = isset( $_POST['acf'] ) && is_array( $_POST['acf'] ) ? wp_unslash( $_POST['acf'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

	if ( empty( $acf['field_devbase_login_code_enabled'] ) || devbase_login_code_active() || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( devbase_login_code_other_plugin() ) {
		acf_add_validation_error( 'acf[field_devbase_login_code_enabled]', __( 'Another plugin already asks for a second step at login. Switch that off first.', 'devbase_parent_theme' ) );

		return;
	}

	$problem = devbase_login_code_confirm( wp_get_current_user(), $acf['field_devbase_login_code_confirm'] ?? '' );

	if ( '' !== $problem ) {
		acf_add_validation_error( 'acf[field_devbase_login_code_confirm]', $problem );
	}
}, 10, 0 );

// --- The code ---------------------------------------------------------------

function devbase_login_code_make() {
	return str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
}

/** What is stored in place of a code or a token. */
function devbase_login_code_hash( $secret, $context ) {
	return hash_hmac( 'sha256', 'devbase_login_code|' . $context . '|' . $secret, wp_salt( 'auth' ) );
}

/** A mail server that does not answer must not hold the login page. */
function devbase_login_code_timeout( $phpmailer ) {
	$phpmailer->Timeout = 10; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
}

/** Sends a code. False when WordPress, the mail server or the email service says it did not go. */
function devbase_login_code_mail( WP_User $user, $code ) {
	if ( ! is_email( $user->user_email ) ) {
		return false;
	}

	$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	$ip   = devbase_form_client_ip();

	add_action( 'phpmailer_init', 'devbase_login_code_timeout', 999 );
	$sent = wp_mail(
		$user->user_email,
		/* translators: %s: site name */
		sprintf( __( '[%s] Your login code', 'devbase_parent_theme' ), $site ),
		sprintf(
			/* translators: 1: code, 2: site name, 3: minutes, 4: IP address */
			__( "Your login code for %2\$s is:\n\n%1\$s\n\nIt works once, for %3\$d minutes. The request came from %4\$s.\n\nIf this was not you, someone knows your password: change it now.", 'devbase_parent_theme' ),
			$code,
			$site,
			DEVBASE_LOGIN_CODE_TTL / MINUTE_IN_SECONDS,
			$ip
		)
	);
	remove_action( 'phpmailer_init', 'devbase_login_code_timeout', 999 );

	return (bool) $sent;
}

/** A person's pending login, with this hour's counts. */
function devbase_login_code_state( $user_id ) {
	$state = get_user_meta( $user_id, DEVBASE_LOGIN_CODE_META, true );
	$state = array_merge( array( 'token' => '', 'until' => 0, 'code' => '', 'expires' => 0, 'remember' => false, 'redirect' => '', 'interim' => false, 'hour' => 0, 'sent' => 0, 'wrong' => 0 ), is_array( $state ) ? $state : array() );

	if ( $state['hour'] + HOUR_IN_SECONDS < time() ) {
		$state = array_merge( $state, array( 'hour' => time(), 'sent' => 0, 'wrong' => 0 ) );
	}

	return $state;
}

function devbase_login_code_too_many() {
	return new WP_Error( 'devbase_login_code_limit', __( 'Too many attempts. Wait an hour, then log in again.', 'devbase_parent_theme' ) );
}

function devbase_login_code_busy() {
	return new WP_Error( 'devbase_login_code_busy', __( 'Please try again.', 'devbase_parent_theme' ) );
}

/** Makes a new code for a pending login and sends it. */
function devbase_login_code_send( WP_User $user, array $state ) {
	if ( $state['sent'] >= DEVBASE_LOGIN_CODE_MAX || $state['wrong'] >= devbase_login_code_max_wrong() ) {
		return devbase_login_code_too_many();
	}

	$stored           = get_user_meta( $user->ID, DEVBASE_LOGIN_CODE_META, true );
	$code             = devbase_login_code_make();
	$state['code']    = devbase_login_code_hash( $code, $state['token'] );
	$state['expires'] = time() + DEVBASE_LOGIN_CODE_TTL;
	++$state['sent'];

	// Only over the value just read (see devbase_login_code_check()).
	if ( ! update_user_meta( $user->ID, DEVBASE_LOGIN_CODE_META, $state, $stored ) ) {
		return devbase_login_code_busy();
	}

	if ( devbase_login_code_mail( $user, $code ) ) {
		delete_option( 'devbase_login_code_failed' );

		return true;
	}

	update_option( 'devbase_login_code_failed', time(), false );

	// The callers let the login go on.
	return new WP_Error( 'devbase_login_code_mail', 'The code could not be sent.' );
}

/**
 * After a right password: remembers the login in progress and sends the code.
 *
 * @return string|WP_Error What this browser has to show to go on (the cookie's value).
 */
function devbase_login_code_start( WP_User $user, $remember, $redirect, $interim = false ) {
	$token = bin2hex( random_bytes( 32 ) );
	$state = array_merge( devbase_login_code_state( $user->ID ), array(
		'token'    => devbase_login_code_hash( $token, 'token' . $user->user_pass ), // Ends when the password changes.
		'until'    => time() + HOUR_IN_SECONDS,
		'remember' => (bool) $remember,
		'redirect' => (string) $redirect,
		'interim'  => (bool) $interim,
	) );
	$sent  = devbase_login_code_send( $user, $state );

	return is_wp_error( $sent ) ? $sent : $user->ID . '.' . $token;
}

/** Who is logging in in this browser, or null. */
function devbase_login_code_pending_user() {
	$cookie = $_COOKIE[ DEVBASE_LOGIN_CODE_COOKIE ] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with a hash.

	if ( ! is_string( $cookie ) || ! preg_match( '/^(\d+)\.([a-f0-9]{64})$/', $cookie, $match ) ) {
		return null;
	}

	$user  = get_userdata( (int) $match[1] );
	$state = $user ? devbase_login_code_state( $user->ID ) : array( 'token' => '', 'until' => 0 );

	return $user && '' !== $state['token'] && $state['until'] >= time() && hash_equals( $state['token'], devbase_login_code_hash( $match[2], 'token' . $user->user_pass ) ) ? $user : null;
}

/**
 * Checks a typed code. A right one is used up.
 *
 * @return array|WP_Error The login that may now go on.
 */
function devbase_login_code_check( WP_User $user, $typed ) {
	$stored = get_user_meta( $user->ID, DEVBASE_LOGIN_CODE_META, true );
	$state  = devbase_login_code_state( $user->ID );

	if ( $state['wrong'] >= devbase_login_code_max_wrong() ) {
		return devbase_login_code_too_many();
	}

	if ( '' === $state['code'] || $state['expires'] < time() ) {
		return new WP_Error( 'devbase_login_code_expired', __( 'This code has expired. Ask for a new one.', 'devbase_parent_theme' ) );
	}

	$right = hash_equals( $state['code'], devbase_login_code_hash( (string) preg_replace( '/\D/', '', is_string( $typed ) ? $typed : '' ), $state['token'] ) );
	$after = $right
		? array_merge( $state, array( 'token' => '', 'code' => '', 'expires' => 0, 'redirect' => '', 'sent' => 0, 'wrong' => 0 ) )
		: array_merge( $state, array( 'wrong' => $state['wrong'] + 1 ) );

	// Written only over the value just read, so many guesses sent at once cannot share one count, nor two share one code.
	if ( ! update_user_meta( $user->ID, DEVBASE_LOGIN_CODE_META, $after, $stored ) ) {
		return devbase_login_code_busy();
	}

	return $right ? $state : new WP_Error( 'devbase_login_code_wrong', __( 'This code is not right.', 'devbase_parent_theme' ) );
}

// --- Remembered browsers ----------------------------------------------------

/** The visitor's network: the first three parts of an IPv4 address, the /64 of an IPv6 one, whose end changes daily. */
function devbase_login_code_network( $ip ) {
	$packed = filter_var( $ip, FILTER_VALIDATE_IP ) ? (string) inet_pton( $ip ) : '';

	return substr( hash( 'sha256', substr( $packed, 0, 16 === strlen( $packed ) ? 8 : 3 ) . wp_salt( 'auth' ) ), 0, 16 );
}

/** Behind a proxy, `devbase/forms/client_ip` gives the visitor's own address. */
function devbase_login_code_this_network() {
	return devbase_login_code_network( devbase_form_client_ip() );
}

/** The device cookie's value. The password is part of the signature: changing it forgets every browser. */
function devbase_login_code_device_value( WP_User $user, $expires, array $networks ) {
	$data = $expires . '.' . implode( '-', $networks );

	return $data . '.' . devbase_login_code_hash( $data . '|' . $user->user_pass, 'device' . $user->ID );
}

/** The networks this browser is remembered on for a person; none when unknown, forged or expired. */
function devbase_login_code_known_networks( WP_User $user ) {
	$cookie = $_COOKIE[ DEVBASE_LOGIN_CODE_DEVICE_COOKIE . $user->ID ] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with a signature.

	if ( ! is_string( $cookie ) || ! preg_match( '/^(\d{1,12})\.([a-f0-9-]+)\.[a-f0-9]{64}$/', $cookie, $match ) || (int) $match[1] < time() ) {
		return array();
	}

	$networks = explode( '-', $match[2] );

	return hash_equals( devbase_login_code_device_value( $user, (int) $match[1], $networks ), $cookie ) ? $networks : array();
}

function devbase_login_code_set_cookie( $name, $value, $expires ) {
	$_COOKIE[ $name ] = $value;

	if ( headers_sent() ) {
		return;
	}

	// The site's path and WordPress's own, which differ when WordPress sits in a folder.
	foreach ( array_unique( array( constant( 'COOKIEPATH' ), constant( 'SITECOOKIEPATH' ) ) ) as $path ) {
		setcookie( $name, $value, array( 'expires' => $expires, 'path' => $path, 'domain' => (string) COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
	}
}

/** Remembers this browser on this network, beside the networks it already knew. */
function devbase_login_code_remember_device( WP_User $user ) {
	$networks = array_slice( array_values( array_unique( array_merge( array( devbase_login_code_this_network() ), devbase_login_code_known_networks( $user ) ) ) ), 0, DEVBASE_LOGIN_CODE_NETWORKS );
	$expires  = time() + DEVBASE_LOGIN_CODE_DAYS * DAY_IN_SECONDS;

	devbase_login_code_set_cookie( DEVBASE_LOGIN_CODE_DEVICE_COOKIE . $user->ID, devbase_login_code_device_value( $user, $expires, $networks ), $expires );
}

/** Whether this person has to type a code in this browser now. */
function devbase_login_code_needed( WP_User $user ) {
	/** Who is asked at all. By default people who work on the site, not customers or subscribers. */
	if ( ! devbase_login_code_active() || ! apply_filters( 'devbase/login_code/required', user_can( $user, 'edit_posts' ), $user ) ) {
		return false;
	}

	return ! in_array( devbase_login_code_this_network(), devbase_login_code_known_networks( $user ), true );
}

// --- After the password -----------------------------------------------------

/** Where the code is typed. Goes through the login address's check, as every action of its own does. */
function devbase_login_code_url() {
	return site_url( 'wp-login.php?action=devbase_login_code', 'login' );
}

/**
 * Stops a password login that needs a code. Last, after the password, the CAPTCHA and the login limit have had their say.
 *
 * The errors' code is 'empty_password' on purpose: the password was right, and WordPress does not report that one as a
 * failed login, so it does not count towards the login limit.
 */
function devbase_login_code_authenticate( $user, $username = '', $password = '' ) {
	// No password: WordPress reading its own session cookie. Application passwords are made for what cannot type a code.
	if ( ! $user instanceof WP_User || '' === (string) $password || did_action( 'application_password_did_authenticate' ) || ! devbase_login_code_needed( $user ) ) {
		return $user;
	}

	// Nobody there to type a code, so no email either.
	if ( ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return new WP_Error( 'empty_password', esc_html__( 'This account needs a login code. Use an application password.', 'devbase_parent_theme' ) );
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- a login form has none.
	$asked = $_POST['redirect_to'] ?? $_POST['redirect'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$value = devbase_login_code_start( $user, ! empty( $_POST['rememberme'] ), is_string( $asked ) ? esc_url_raw( wp_unslash( $asked ) ) : '', isset( $_REQUEST['interim-login'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	// phpcs:enable

	// Email does not work: the password alone has to do, or nobody could get in to repair it.
	if ( is_wp_error( $value ) && 'devbase_login_code_mail' === $value->get_error_code() ) {
		return $user;
	}

	if ( is_wp_error( $value ) ) {
		return new WP_Error( 'empty_password', esc_html( $value->get_error_message() ) );
	}

	devbase_login_code_set_cookie( DEVBASE_LOGIN_CODE_COOKIE, $value, 0 );

	// A login form that works without reloading the page shows this message, with the way on.
	if ( wp_doing_ajax() || wp_is_json_request() || headers_sent() ) {
		return new WP_Error( 'empty_password', '<a href="' . esc_url( devbase_login_code_url() ) . '">' . esc_html__( 'Type the code sent to your email address to finish logging in.', 'devbase_parent_theme' ) . '</a>' );
	}

	nocache_headers();
	wp_safe_redirect( devbase_login_code_url() );
	exit;
}
add_filter( 'authenticate', 'devbase_login_code_authenticate', PHP_INT_MAX, 3 );

// --- The page the code is typed on ------------------------------------------

/** Logs the person in as wp-login.php would have, and sends them on. */
function devbase_login_code_finish( WP_User $user, array $login ) {
	devbase_login_code_set_cookie( DEVBASE_LOGIN_CODE_COOKIE, '', 1 );
	wp_set_auth_cookie( $user->ID, $login['remember'] );
	wp_set_current_user( $user->ID );
	do_action( 'wp_login', $user->user_login, $user );

	// The "session expired" window over wp-admin closes itself on the page wp-login.php prints at this point.
	if ( $login['interim'] ) {
		$GLOBALS['interim_login'] = 'success';
		login_header( '', '<p class="message">' . esc_html__( 'You have logged in successfully.', 'devbase_parent_theme' ) . '</p>' );
		echo '</div>';
		do_action( 'login_footer' );
		echo '</body></html>';
		exit;
	}

	$to = '' !== $login['redirect'] ? $login['redirect'] : admin_url();

	wp_safe_redirect( apply_filters( 'login_redirect', $to, $login['redirect'], $user ) );
	exit;
}

add_action( 'login_form_devbase_login_code', function () {
	$user   = devbase_login_code_pending_user();
	$errors = new WP_Error();
	$note   = '';

	if ( ! $user ) {
		wp_safe_redirect( is_user_logged_in() ? admin_url() : wp_login_url() );
		exit;
	}

	if ( devbase_login_code_state( $user->ID )['interim'] ) {
		$GLOBALS['interim_login'] = true; // Prints the page for the small window.
	}

	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		check_admin_referer( 'devbase_login_code' );

		if ( isset( $_POST['devbase_resend'] ) ) {
			$sent   = devbase_login_code_send( $user, devbase_login_code_state( $user->ID ) );

			if ( is_wp_error( $sent ) && 'devbase_login_code_mail' === $sent->get_error_code() ) {
				$login = devbase_login_code_state( $user->ID );
				delete_user_meta( $user->ID, DEVBASE_LOGIN_CODE_META );
				devbase_login_code_finish( $user, $login );
			}

			$note   = is_wp_error( $sent ) ? '' : __( 'A new code was sent. Earlier ones no longer work.', 'devbase_parent_theme' );
			$errors = is_wp_error( $sent ) ? $sent : $errors;
		} else {
			$login = devbase_login_code_check( $user, isset( $_POST['devbase_code'] ) ? sanitize_text_field( wp_unslash( $_POST['devbase_code'] ) ) : '' );

			if ( ! is_wp_error( $login ) ) {
				if ( ! empty( $_POST['devbase_remember_device'] ) ) {
					devbase_login_code_remember_device( $user );
				}
				devbase_login_code_finish( $user, $login );
			}

			$errors = $login;
		}
	}

	$note = '' !== $note ? $note : __( 'A 6-digit code was sent to your email address. It works for 10 minutes.', 'devbase_parent_theme' );

	login_header( __( 'Login code', 'devbase_parent_theme' ), '<p class="message">' . esc_html( $note ) . '</p>', $errors );
	?>
	<form method="post" action="<?php echo esc_url( devbase_login_code_url() ); ?>">
		<?php wp_nonce_field( 'devbase_login_code' ); ?>
		<p>
			<label for="devbase_code"><?php esc_html_e( 'Login code', 'devbase_parent_theme' ); ?></label>
			<input type="text" name="devbase_code" id="devbase_code" class="input" size="20" inputmode="numeric" autocomplete="one-time-code" maxlength="10" autofocus />
		</p>
		<p class="forgetmenot">
			<input type="checkbox" name="devbase_remember_device" id="devbase_remember_device" value="1" />
			<label for="devbase_remember_device"><?php esc_html_e( 'Do not ask here for 30 days', 'devbase_parent_theme' ); ?></label>
		</p>
		<p class="submit"><input type="submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Log in', 'devbase_parent_theme' ); ?>" /></p>
		<p style="clear:both;padding-top:16px"><button type="submit" name="devbase_resend" value="1" class="button-link"><?php esc_html_e( 'Send a new code', 'devbase_parent_theme' ); ?></button></p>
	</form>
	<?php
	login_footer( 'devbase_code' );
	exit;
} );
