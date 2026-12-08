<?php

namespace ASENHA\Classes;

/**
 * Class for Redirect After Login module
 *
 * The custom URL is applied in two ways, in this order of preference:
 *
 * 1. The login_redirect filter (filter_login_redirect()). wp-login.php applies it
 *    after a successful sign-in, and two-factor plugins apply it after a valid code.
 * 2. A last-resort redirect on wp_login (redirect_after_login()), for front-end
 *    login forms that call wp_signon() without applying login_redirect. It runs at
 *    the latest priority, so two-factor plugins and every other wp_login callback
 *    run first, and it is skipped whenever another plugin has taken over the login.
 *
 * @since 6.9.5
 */
class Redirect_After_Login {
    /**
     * Whether the auth cookie was cleared during this request.
     *
     * Two-factor plugins that let the password step finish, then end the session
     * until a code is entered, call wp_clear_auth_cookie().
     *
     * @var bool
     */
    private $auth_cookie_cleared = false;

    /**
     * Record that the auth cookie was cleared during this request.
     *
     * Hooked to the clear_auth_cookie action.
     *
     * @since 9.3.4
     */
    public function note_auth_cookie_cleared() {
        $this->auth_cookie_cleared = true;
    }

    /**
     * Last-resort redirect to the custom URL after login, for login forms that do not
     * apply the login_redirect filter.
     *
     * Hooked to wp_login at PHP_INT_MAX, so it never cuts short two-factor plugins or
     * other wp_login callbacks. It does nothing on wp-login.php (core applies
     * login_redirect there), in AJAX, REST, XML-RPC, cron and CLI requests, after the
     * auth cookie was cleared, for users with ASE / Two-Factor 2FA, and for
     * WooCommerce checkout logins.
     *
     * @param string $username Username.
     * @param object $user     Logged-in user's data.
     * @since 1.5.0
     */
    public function redirect_after_login( $username, $user ) {
        // wp-login.php applies login_redirect itself, after its interim-login and admin-email checks.
        if ( $this->is_wp_login_request() ) {
            return;
        }
        // A redirect would break the response of these requests.
        if ( $this->is_non_browser_request() ) {
            return;
        }
        // Another plugin (e.g. WP 2FA) ended the session to ask for a second factor.
        if ( $this->auth_cookie_cleared ) {
            return;
        }
        // ASE's bundled Two-Factor module or the wordpress.org Two-Factor plugin.
        // They apply login_redirect after a valid code.
        if ( class_exists( 'Two_Factor_Core' ) && method_exists( 'Two_Factor_Core', 'is_user_using_two_factor' ) ) {
            if ( \Two_Factor_Core::is_user_using_two_factor( $user ) ) {
                return;
            }
        }
        // WooCommerce sends checkout logins back to checkout itself.
        if ( $this->is_woocommerce_checkout_login() ) {
            return;
        }
        $redirect_url = $this->get_redirect_url_for_user( $user );
        if ( empty( $redirect_url ) ) {
            return;
        }
        /**
         * Filters whether Redirect After Login redirects on wp_login for login forms
         * that do not apply the login_redirect filter.
         *
         * Return false for a form that handles its own redirect, or for a two-factor
         * plugin that ASE does not detect.
         *
         * @since 9.3.4
         *
         * @param bool           $do_redirect  Whether to redirect. Default true.
         * @param WP_User|object $user         Logged-in user.
         * @param string         $redirect_url Custom redirect URL.
         */
        if ( !apply_filters(
            'asenha_redirect_after_login_fallback',
            true,
            $user,
            $redirect_url
        ) ) {
            return;
        }
        wp_safe_redirect( $redirect_url );
        exit;
    }

    /**
     * Whether the current request is served by wp-login.php.
     *
     * Uses $pagenow, with SCRIPT_FILENAME as fallback. With Change Login URL active,
     * the login form still posts to wp-login.php.
     *
     * @return bool
     * @since 9.3.4
     */
    protected function is_wp_login_request() {
        if ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) {
            return true;
        }
        if ( !empty( $_SERVER['SCRIPT_FILENAME'] ) ) {
            $script_filename = sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_FILENAME'] ) );
            return 'wp-login.php' === basename( $script_filename );
        }
        return false;
    }

    /**
     * Whether the current request is an AJAX, REST, XML-RPC, cron or WP-CLI request.
     *
     * @return bool
     * @since 9.3.4
     */
    protected function is_non_browser_request() {
        return wp_doing_ajax() || wp_doing_cron() || defined( 'REST_REQUEST' ) && REST_REQUEST || defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST || $this->is_cli_request();
    }

    /**
     * Whether the current request runs in WP-CLI.
     *
     * @return bool
     * @since 9.3.4
     */
    protected function is_cli_request() {
        return defined( 'WP_CLI' ) && WP_CLI;
    }

    /**
     * Whether the login was submitted from the WooCommerce checkout page.
     *
     * @return bool
     * @since 9.3.4
     */
    protected function is_woocommerce_checkout_login() {
        if ( !function_exists( 'wc_get_checkout_url' ) ) {
            return false;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- WooCommerce verifies its login nonce; this only reads where the form came from.
        if ( !isset( $_REQUEST['woocommerce-login-nonce'] ) || !isset( $_REQUEST['redirect'] ) ) {
            return false;
        }
        $redirect = esc_url_raw( wp_unslash( $_REQUEST['redirect'] ) );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        return wc_get_checkout_url() === $redirect;
    }

    /**
     * Apply custom redirect URL after login completes, on wp-login.php and after
     * 2FA validation.
     *
     * @param string         $redirect_to           The redirect destination URL.
     * @param string         $requested_redirect_to The requested redirect destination URL passed as a parameter.
     * @param WP_User|object $user                  WP_User object if login was successful.
     * @return string
     * @since 8.2.4
     */
    public function filter_login_redirect( $redirect_to, $requested_redirect_to, $user ) {
        $custom_redirect_url = $this->get_redirect_url_for_user( $user );
        if ( !empty( $custom_redirect_url ) ) {
            return $custom_redirect_url;
        }
        return $redirect_to;
    }

    /**
     * Get the custom redirect URL for a user based on module settings and role.
     *
     * @param WP_User|object $user Logged-in user's data.
     * @return string Custom redirect URL, or empty string if no redirect applies.
     * @since 8.2.4
     */
    public function get_redirect_url_for_user( $user ) {
        $options = get_option( ASENHA_SLUG_U, array() );
        if ( !isset( $user->roles ) || !is_array( $user->roles ) ) {
            return '';
        }
        $current_user_roles = $user->roles;
        $redirect_after_login_to_slug_raw = ( isset( $options['redirect_after_login_to_slug'] ) ? $options['redirect_after_login_to_slug'] : '' );
        $relative_path = $this->get_redirect_relative_path( $redirect_after_login_to_slug_raw );
        $redirect_after_login_for = ( isset( $options['redirect_after_login_for'] ) ? $options['redirect_after_login_for'] : array() );
        if ( !isset( $redirect_after_login_for ) || count( $redirect_after_login_for ) <= 0 ) {
            return '';
        }
        $roles_for_custom_redirect = array();
        foreach ( $redirect_after_login_for as $role_slug => $custom_redirect ) {
            if ( $custom_redirect ) {
                $roles_for_custom_redirect[] = $role_slug;
            }
        }
        foreach ( $current_user_roles as $role ) {
            if ( in_array( $role, $roles_for_custom_redirect, true ) ) {
                return home_url( $relative_path );
            }
        }
        return '';
    }

    /**
     * Get the relative path to redirect to based on the raw redirect slug
     *
     * @since 7.3.3
     */
    public function get_redirect_relative_path( $redirect_after_login_to_slug_raw ) {
        if ( !empty( $redirect_after_login_to_slug_raw ) ) {
            $redirect_after_login_to_slug = trim( trim( $redirect_after_login_to_slug_raw ), '/' );
            if ( false !== strpos( $redirect_after_login_to_slug, '#' ) || false !== strpos( $redirect_after_login_to_slug, '?' ) || false !== strpos( $redirect_after_login_to_slug, '.php' ) || false !== strpos( $redirect_after_login_to_slug, '.html' ) ) {
                $slug_suffix = '';
            } else {
                $slug_suffix = '/';
            }
            $relative_path = $redirect_after_login_to_slug . $slug_suffix;
        } else {
            $relative_path = '';
        }
        return $relative_path;
    }

}
