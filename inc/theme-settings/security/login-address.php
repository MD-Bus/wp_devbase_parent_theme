<?php

// The site's own login address (Theme Settings > Security > Login address). /your-address opens the login page, and
// wp-login.php sends anyone who has not been through it to the site's own 404 page. Fewer bots; not a lock: passwords, 2FA and the login
// limit are what protect an account.
//
// How it works: the address leaves a signed cookie in the browser and sends it to the real wp-login.php. No server rule
// is needed, and everything built on wp-login.php (2FA, the CAPTCHA, the login limit) keeps working.
//
// The check is on login_init, inside wp-login.php itself, so no way of writing the URL gets around it. It runs last, and
// stops only the screens a stranger has no business on: log in, lost password, register, and any posted password. Every
// other action (a 2FA step, a reset link, logout, a protected post, Brand Relay's one-click login) goes through.
//
// wp-admin needs nothing: WordPress sends a logged-out visitor to wp-login.php, never to the address itself.
//
// Locked out? define( 'DEVBASE_LOGIN_ADDRESS', false ); in wp-config.php turns it off.

define( 'DEVBASE_LOGIN_ADDRESS_COOKIE', 'wordpress_devbase_login' );
define( 'DEVBASE_LOGIN_ADDRESS_FIELD', 'devbase_login_form' );

/** The tab's fields, for the Security field group (settings.php). */
function devbase_login_address_fields() {
	return array(
		array(
			'key'   => 'field_devbase_login_address_tab',
			'label' => __( 'Login address', 'devbase_parent_theme' ),
			'name'  => '',
			'type'  => 'tab',
		),
		array(
			'key'           => 'field_devbase_login_address_enabled',
			'label'         => __( 'Change the login address', 'devbase_parent_theme' ),
			'name'          => 'login_address_enabled',
			'type'          => 'true_false',
			'ui'            => 1,
			'default_value' => 0,
			'instructions'  => __( 'Hides wp-login.php and wp-admin from visitors and bots. Everyone who logs in needs the new address.', 'devbase_parent_theme' ),
		),
		array(
			'key'               => 'field_devbase_login_address_slug',
			'label'             => __( 'New login address', 'devbase_parent_theme' ),
			'name'              => 'login_address_slug',
			'type'              => 'text',
			'required'          => 1,
			'prepend'           => home_url( '/' ),
			'instructions'      => __( 'Small letters, numbers and dashes. Bookmark the address before you log out.', 'devbase_parent_theme' ),
			'conditional_logic' => array(
				array(
					array(
						'field'    => 'field_devbase_login_address_enabled',
						'operator' => '==',
						'value'    => '1',
					),
				),
			),
		),
	);
}

/** The address as typed, tidied: '/My-Login/' is 'my-login'. */
function devbase_login_address_clean( $slug ) {
	return is_string( $slug ) ? strtolower( trim( $slug, " \t\n\r/" ) ) : '';
}

add_filter( 'acf/update_value/key=field_devbase_login_address_slug', 'devbase_login_address_clean' );

/** Why this cannot be the login address, or '' when it can. */
function devbase_login_address_problem( $slug ) {
	if ( ! preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug ) || strlen( $slug ) < 4 ) {
		return __( 'Use at least 4 small letters or numbers, with dashes between words.', 'devbase_parent_theme' );
	}

	$taken = array( 'admin', 'login', 'dashboard', 'wp-admin', 'wp-login', 'wp-content', 'wp-includes', 'wp-json', 'feed', 'page', 'index', 'search', 'author', 'category', 'comments', 'embed' );

	if ( in_array( $slug, $taken, true ) ) {
		return __( 'This address is easy to guess or used by WordPress. Choose another one.', 'devbase_parent_theme' );
	}

	if ( file_exists( ABSPATH . $slug ) || get_page_by_path( $slug, OBJECT, array_values( get_post_types( array( 'public' => true ) ) ) ) ) {
		return __( 'This address is already used on this site. Choose another one.', 'devbase_parent_theme' );
	}

	return '';
}

/** Whether another plugin already changes the login address. Two at once would shut everyone out. */
function devbase_login_address_other_plugin() {
	$ase     = get_option( 'admin_site_enhancements' );
	$active  = array_merge( (array) get_option( 'active_plugins', array() ), is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array() );
	$folders = array_map( 'dirname', array_map( 'strval', $active ) );
	$other   = ( is_array( $ase ) && ! empty( $ase['change_login_url'] ) )
		|| array_intersect( $folders, array( 'wps-hide-login', 'change-wp-admin-login', 'rename-wp-login' ) );

	return (bool) apply_filters( 'devbase/login_address/other_plugin', $other );
}

/** The address in use, or '' when wp-login.php is open as usual. */
function devbase_login_address_slug() {
	if ( ( defined( 'DEVBASE_LOGIN_ADDRESS' ) && ! DEVBASE_LOGIN_ADDRESS ) || ! function_exists( 'get_field' ) || ! get_field( 'login_address_enabled', 'option' ) ) {
		return '';
	}

	$slug = devbase_login_address_clean( get_field( 'login_address_slug', 'option' ) );

	// The cookie set on one domain is not seen on the other.
	if ( ! preg_match( '/^[a-z0-9-]{4,}$/', $slug ) || wp_parse_url( home_url(), PHP_URL_HOST ) !== wp_parse_url( site_url(), PHP_URL_HOST ) ) {
		return '';
	}

	return devbase_login_address_other_plugin() ? '' : $slug;
}

/** The full login address. Without pretty permalinks the server may not hand /address to WordPress, so /?address. */
function devbase_login_address_url( $slug ) {
	return get_option( 'permalink_structure' ) ? home_url( '/' . $slug . '/' ) : home_url( '/?' . $slug );
}

// Checked on save, on the server.
add_action( 'acf/validate_save_post', function () {
	$acf = isset( $_POST['acf'] ) && is_array( $_POST['acf'] ) ? wp_unslash( $_POST['acf'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

	if ( empty( $acf['field_devbase_login_address_enabled'] ) ) {
		return;
	}

	if ( devbase_login_address_other_plugin() ) {
		acf_add_validation_error( 'acf[field_devbase_login_address_enabled]', __( 'Another plugin already changes the login address. Switch that off first.', 'devbase_parent_theme' ) );
	}

	$problem = devbase_login_address_problem( devbase_login_address_clean( $acf['field_devbase_login_address_slug'] ?? '' ) );

	if ( '' !== $problem ) {
		acf_add_validation_error( 'acf[field_devbase_login_address_slug]', $problem );
	}
}, 10, 0 );

// --- Who has been through the address ---------------------------------------

/** A signature only this site can make. Changing the address makes every earlier one worthless. */
function devbase_login_address_sign( $slug, $what ) {
	return hash_hmac( 'sha256', 'devbase_login_address|' . $slug . '|' . $what, wp_salt( 'auth' ) );
}

/** The cookie's value: until when, and the signature. */
function devbase_login_address_cookie_value( $slug, $expires ) {
	return $expires . '.' . devbase_login_address_sign( $slug, (string) $expires );
}

/** Remembers this browser for 30 days. */
function devbase_login_address_remember( $slug ) {
	$expires = time() + 30 * DAY_IN_SECONDS;
	$value   = devbase_login_address_cookie_value( $slug, $expires );

	$_COOKIE[ DEVBASE_LOGIN_ADDRESS_COOKIE ] = $value;

	if ( headers_sent() ) {
		return;
	}

	// The site's path and WordPress's own, which differ when WordPress sits in a folder.
	foreach ( array_unique( array( constant( 'COOKIEPATH' ), constant( 'SITECOOKIEPATH' ) ) ) as $path ) {
		setcookie( DEVBASE_LOGIN_ADDRESS_COOKIE, $value, array( 'expires' => $expires, 'path' => $path, 'domain' => (string) COOKIE_DOMAIN, 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
	}
}

/** Whether this browser has been through the address. */
function devbase_login_address_known( $slug ) {
	$cookie = isset( $_COOKIE[ DEVBASE_LOGIN_ADDRESS_COOKIE ] ) ? $_COOKIE[ DEVBASE_LOGIN_ADDRESS_COOKIE ] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with a signature.

	if ( ! is_string( $cookie ) || ! preg_match( '/^(\d{1,12})\.[a-f0-9]{64}$/', $cookie, $match ) || (int) $match[1] < time() ) {
		return false;
	}

	return hash_equals( devbase_login_address_cookie_value( $slug, (int) $match[1] ), $cookie );
}

/** Whether the request carries the field of a login form printed on one of the site's own pages. */
function devbase_login_address_from_own_form( $slug ) {
	$field = isset( $_POST[ DEVBASE_LOGIN_ADDRESS_FIELD ] ) ? $_POST[ DEVBASE_LOGIN_ADDRESS_FIELD ] : ''; // phpcs:ignore WordPress.Security

	return is_string( $field ) && hash_equals( devbase_login_address_sign( $slug, 'form' ), $field );
}

// wp_login_form(): a login form a theme prints on a page. It posts to wp-login.php. The field does not expire, so a
// cached page keeps working.
add_filter( 'login_form_middle', function ( $html ) {
	$slug = devbase_login_address_slug();

	return '' === $slug ? $html : $html . '<input type="hidden" name="' . esc_attr( DEVBASE_LOGIN_ADDRESS_FIELD ) . '" value="' . esc_attr( devbase_login_address_sign( $slug, 'form' ) ) . '" />';
} );

// --- The address ------------------------------------------------------------

/** Whether a request is for the address. */
function devbase_login_address_matches( $request_uri, $slug ) {
	$parts = explode( '?', (string) $request_uri, 2 );
	$home  = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
	$path  = trim( $parts[0], '/' );

	if ( strtolower( $path ) === strtolower( ltrim( $home . '/' . $slug, '/' ) ) ) {
		return true;
	}

	// Without pretty permalinks: /?address.
	return ! get_option( 'permalink_structure' ) && $path === $home && 1 === preg_match( '/^' . preg_quote( $slug, '/' ) . '(=|&|$)/', $parts[1] ?? '' );
}

/** Where the address leads: wp-login.php, with whatever a plugin added to the login URL (redirect_to, a 2FA step…). */
function devbase_login_address_target( $request_uri, $slug ) {
	$query = explode( '?', (string) $request_uri, 2 )[1] ?? '';
	$query = (string) preg_replace( '/^' . preg_quote( $slug, '/' ) . '(=[^&]*)?(&|$)/', '', $query );

	return site_url( 'wp-login.php', 'login' ) . ( '' === $query ? '' : '?' . $query );
}

add_action( 'init', function () {
	$slug = devbase_login_address_slug();
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared, and cleaned by wp_safe_redirect().

	if ( '' === $slug || ! devbase_login_address_matches( $uri, $slug ) ) {
		return;
	}

	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true ); // Cache plugins: this answer sets a cookie.
	}

	nocache_headers();
	header( 'X-Robots-Tag: noindex' );
	devbase_login_address_remember( $slug );
	// 307 keeps a form that posts to wp_login_url() a post.
	wp_safe_redirect( devbase_login_address_target( $uri, $slug ), 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ? 307 : 302 );
	exit;
}, 1 );

// --- wp-login.php -----------------------------------------------------------

/**
 * Whether wp-login.php may answer this request.
 *
 * @param string $action What wp-login.php is about to do. It has already turned an action nobody handles into 'login'.
 */
function devbase_login_address_allows( $action, $slug ) {
	// These end on their own and never sign anyone in.
	$open = in_array( $action, array( 'postpass', 'logout', 'rp', 'resetpass', 'confirmaction', 'confirm_admin_email' ), true );

	if ( ! $open ) {
		$screens = array( 'login', 'register', 'lostpassword', 'retrievepassword', 'checkemail', 'entered_recovery_mode' );
		$gated   = in_array( $action, $screens, true ) || ! empty( $_POST['log'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$open    = ! $gated || is_user_logged_in() || devbase_login_address_known( $slug ) || devbase_login_address_from_own_form( $slug )
			|| wp_is_recovery_mode(); // Opened from WordPress's "your site has a technical issue" email.
	}

	/** Lets a plugin's own way in through, e.g. a social login button on a public page. */
	return (bool) apply_filters( 'devbase/login_address/allow', $open, $action );
}

/** An address that does not exist, so the site shows its own 404 page. */
function devbase_login_address_not_found_url() {
	return get_option( 'permalink_structure' ) ? home_url( '/not-found/' ) : home_url( '/?error=404' );
}

/** Turns a stranger away from wp-login.php. */
function devbase_login_address_guard() {
	$slug = devbase_login_address_slug();

	if ( '' === $slug ) {
		return;
	}

	if ( ! devbase_login_address_allows( isset( $GLOBALS['action'] ) ? (string) $GLOBALS['action'] : 'login', $slug ) ) {
		nocache_headers();
		wp_safe_redirect( devbase_login_address_not_found_url() );
		exit;
	}

	// A wrong password on the site's own form continues on wp-login.php, which prints its form without the field.
	if ( devbase_login_address_from_own_form( $slug ) ) {
		devbase_login_address_remember( $slug );
	}
}
// Last on login_init, so a plugin that answers its own request there has already done so.
add_action( 'login_init', 'devbase_login_address_guard', 9999 );

// An emailed link opened too late: WordPress sends its owner to the lost password screen to ask for another.
add_action( 'login_form_resetpass', function () {
	$slug = devbase_login_address_slug();

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the key is the proof.
	if ( '' === $slug || ! isset( $_GET['key'], $_GET['login'] ) || ! is_string( $_GET['key'] ) || ! is_string( $_GET['login'] ) ) {
		return;
	}

	$user = check_password_reset_key( sanitize_text_field( wp_unslash( $_GET['key'] ) ), sanitize_text_field( wp_unslash( $_GET['login'] ) ) );
	// phpcs:enable

	if ( is_wp_error( $user ) && 'expired_key' === $user->get_error_code() ) {
		devbase_login_address_remember( $slug );
	}
} );

// A new password chosen from the emailed link: the "Log in" link that follows has to work.
add_action( 'after_password_reset', function () {
	$slug = devbase_login_address_slug();

	if ( '' !== $slug && did_action( 'login_init' ) ) {
		devbase_login_address_remember( $slug );
	}
} );

// --- Links ------------------------------------------------------------------

/**
 * wp_login_url() gives the address only to people who work on the site (and so in the emails they send to new users).
 * Everyone else gets wp-login.php, which tells them nothing.
 */
function devbase_login_address_login_url( $url ) {
	$slug = did_action( 'init' ) ? devbase_login_address_slug() : '';

	if ( '' === $slug || ! current_user_can( 'edit_posts' ) ) {
		return $url;
	}

	$query = wp_parse_url( $url, PHP_URL_QUERY );
	$own   = devbase_login_address_url( $slug );

	return $query ? $own . ( false === strpos( $own, '?' ) ? '?' : '&' ) . $query : $own;
}
add_filter( 'login_url', 'devbase_login_address_login_url', 20 );

// After logging out WordPress shows the login page. Someone who never used the address (a customer) goes to the home page.
add_filter( 'logout_redirect', function ( $redirect_to, $requested ) {
	$slug = devbase_login_address_slug();

	return '' === $slug || '' !== (string) $requested || devbase_login_address_known( $slug ) ? $redirect_to : home_url( '/' );
}, 10, 2 );
