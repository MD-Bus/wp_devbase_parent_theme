<?php

namespace ASENHA\Classes;

/**
 * Class for Change Login URL module
 *
 * @since 6.9.5
 */
class Change_Login_URL {
    /**
     * Nonce action for the hidden marker added to frontend login forms, e.g. the Elementor Pro Login widget.
     *
     * @since 9.3.4
     */
    const FRONTEND_LOGIN_NONCE_ACTION = 'asenha_clu_frontend_login';

    /**
     * POST field name of the frontend login form marker.
     *
     * @since 9.3.4
     */
    const FRONTEND_LOGIN_NONCE_FIELD = 'asenha_clu_login_nonce';

    /**
     * Nonce action for hidden markers added to lostpassword and register forms.
     *
     * @since 9.5.2
     */
    const LOGIN_ACTION_NONCE_ACTION = 'asenha_clu_login_action';

    /**
     * POST field name of the lostpassword / register form marker.
     *
     * @since 9.5.2
     */
    const LOGIN_ACTION_NONCE_FIELD = 'asenha_clu_action_nonce';

    /**
     * Nonce action for signed whitelist tokens emitted on whitelisted frontend login forms.
     *
     * @since 9.5.2
     */
    const WHITELIST_TOKEN_NONCE_ACTION = 'asenha_clu_whitelist';

    /**
     * POST field name of the whitelist token nonce.
     *
     * @since 9.5.2
     */
    const WHITELIST_TOKEN_NONCE_FIELD = 'asenha_clu_whitelist_nonce';

    /**
     * POST field name of the HMAC-signed whitelist path token.
     *
     * @since 9.5.2
     */
    const WHITELIST_TOKEN_FIELD = 'asenha_clu_whitelist_token';

    /**
     * ID of the user that wp_logout() logged out in this request, or 0.
     *
     * Static, because bootstrap.php and other classes create separate instances.
     *
     * @since 9.5.1
     *
     * @var int
     */
    private static $logged_out_user_id = 0;

    /**
     * ID of the user whose password-reset key was verified in this request, or 0.
     *
     * Static, because bootstrap.php and other classes create separate instances.
     *
     * @since 9.5.2
     *
     * @var int
     */
    private static $verified_reset_user_id = 0;

    /**
     * Remember which user was just logged out.
     *
     * Lets visitor_knows_custom_login_slug() keep the custom login slug in the
     * logout redirect that WordPress builds from wp_login_url() on wp-login.php.
     *
     * Hooked to wp_logout.
     *
     * @since 9.5.1
     *
     * @param int $user_id ID of the user that was logged out (WordPress 5.5+).
     */
    public function remember_logged_out_user( $user_id = 0 ) {
        self::$logged_out_user_id = absint( $user_id );
    }

    /**
     * Remember the user whose password-reset key WordPress verified in this request.
     *
     * Hooked to validate_password_reset (runs in wp-login.php only after
     * check_password_reset_key() succeeds).
     *
     * @since 9.5.2
     *
     * @param \WP_Error         $errors Validation errors object.
     * @param \WP_User|\WP_Error $user   Verified user object or error.
     */
    public function remember_verified_reset_user( $errors, $user ) {
        unset($errors);
        if ( $user instanceof \WP_User && $user->ID > 0 ) {
            self::$verified_reset_user_id = (int) $user->ID;
        } else {
            self::$verified_reset_user_id = 0;
        }
    }

    /**
     * Reset the remembered password-reset user ID (used in tests).
     *
     * @since 9.5.2
     */
    public function reset_verified_reset_user() {
        self::$verified_reset_user_id = 0;
    }

    /**
     * Output a hidden nonce field inside lostpassword and register forms when the
     * visitor has already proven they know the custom login slug.
     *
     * Hooked to lostpassword_form and register_form.
     *
     * @since 9.5.2
     */
    public function add_login_action_nonce_field() {
        if ( !$this->visitor_knows_custom_login_slug() ) {
            return;
        }
        wp_nonce_field( self::LOGIN_ACTION_NONCE_ACTION, self::LOGIN_ACTION_NONCE_FIELD, false );
    }

    /**
     * Whether the current POST carries a valid lostpassword/register form marker.
     *
     * @since 9.5.2
     *
     * @return bool
     */
    public function has_valid_login_action_nonce() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- this is the nonce check.
        if ( !isset( $_POST[self::LOGIN_ACTION_NONCE_FIELD] ) || !is_string( $_POST[self::LOGIN_ACTION_NONCE_FIELD] ) ) {
            return false;
        }
        $nonce = sanitize_text_field( wp_unslash( $_POST[self::LOGIN_ACTION_NONCE_FIELD] ) );
        if ( '' === $nonce ) {
            return false;
        }
        return false !== wp_verify_nonce( $nonce, self::LOGIN_ACTION_NONCE_ACTION );
    }

    /**
     * Add the signed frontend login marker to Paid Memberships Pro login forms
     * so legitimate PMPro forms pass Change Login URL without trusting a
     * spoofable pmpro_login_form_used=1 POST field.
     *
     * Hooked to login_form_top at priority 20. PMPro's pmpro_login_form() adds its
     * pmpro_login_form_used hidden field on login_form_top at priority 10, only while
     * it renders its own wp_login_form(), so that field in $content identifies a PMPro form.
     *
     * @since 9.5.2
     *
     * @param string $content Existing form HTML.
     * @param array  $args    Login form arguments.
     * @return string
     */
    public function add_marker_to_pmpro_login_form( $content, $args = array() ) {
        unset($args);
        $content = (string) $content;
        if ( !$this->is_pmpro_active() ) {
            return $content;
        }
        if ( false !== strpos( $content, self::FRONTEND_LOGIN_NONCE_FIELD ) ) {
            return $content;
        }
        // Only PMPro's own login form carries this field. Other wp_login_form() calls are left alone.
        if ( false === strpos( $content, 'pmpro_login_form_used' ) ) {
            return $content;
        }
        $marker = wp_nonce_field(
            self::FRONTEND_LOGIN_NONCE_ACTION,
            self::FRONTEND_LOGIN_NONCE_FIELD,
            false,
            false
        );
        return $content . $marker;
    }

    /**
     * Output the signed frontend login marker inside Paid Memberships Pro's lost password form.
     *
     * That form posts to wp-login.php?action=lostpassword from PMPro's login page and does
     * not fire the core lostpassword_form action, so it needs its own marker to pass
     * redirect_on_default_login_urls().
     *
     * Hooked to pmpro_lost_password_before_submit_button.
     *
     * @since 9.5.2
     */
    public function output_frontend_login_marker() {
        if ( !$this->is_pmpro_active() ) {
            return;
        }
        wp_nonce_field(
            self::FRONTEND_LOGIN_NONCE_ACTION,
            self::FRONTEND_LOGIN_NONCE_FIELD,
            false,
            true
        );
    }

    /**
     * Run core's /admin, /dashboard and /login shortcut redirects for logged-in users only.
     *
     * Core's wp_redirect_admin_locations() is unhooked while Change Login URL is active,
     * because for logged-out visitors /login would redirect to the login URL. Logged-in
     * users already know the custom login slug, so the shortcuts stay available to them.
     *
     * Hooked to template_redirect at priority 1000.
     *
     * @since 9.5.2
     */
    public function maybe_redirect_admin_locations() {
        if ( !is_user_logged_in() || !function_exists( 'wp_redirect_admin_locations' ) ) {
            return;
        }
        wp_redirect_admin_locations();
    }

    /**
     * Whether Paid Memberships Pro is active on this site or network.
     *
     * @since 9.5.2
     *
     * @return bool
     */
    private function is_pmpro_active() {
        $active_plugins = (array) get_option( 'active_plugins', array() );
        if ( in_array( 'paid-memberships-pro/paid-memberships-pro.php', $active_plugins, true ) ) {
            return true;
        }
        if ( is_multisite() ) {
            $sitewide_plugins = (array) get_site_option( 'active_sitewide_plugins', array() );
            if ( isset( $sitewide_plugins['paid-memberships-pro/paid-memberships-pro.php'] ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Add a hidden marker to the Elementor Pro Login widget's form.
     *
     * The widget posts log/pwd straight to wp-login.php from any page, e.g. an
     * Elementor Maintenance Mode page. The marker lets redirect_on_default_login_urls()
     * accept that POST without the custom login slug in the Referer. It never skips
     * CAPTCHA Protection, which uses its own markers.
     *
     * Hooked to elementor/widget/render_content.
     *
     * @since 9.3.4
     *
     * @param string $content Widget HTML.
     * @param mixed  $widget  Elementor widget instance.
     * @return string
     */
    public function add_marker_to_elementor_login_widget( $content, $widget ) {
        $common_methods = new Common_Methods();
        if ( !$common_methods->is_elementor_frontend_login_widget( $widget ) ) {
            return $content;
        }
        $marker = wp_nonce_field(
            self::FRONTEND_LOGIN_NONCE_ACTION,
            self::FRONTEND_LOGIN_NONCE_FIELD,
            false,
            false
        );
        return $common_methods->insert_into_elementor_login_form( $content, $marker, 'after_form_open' );
    }

    /**
     * Whether the current POST carries a valid frontend login form marker.
     *
     * @since 9.3.4
     *
     * @return bool
     */
    public function has_valid_frontend_login_marker() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- this is the nonce check.
        if ( !isset( $_POST[self::FRONTEND_LOGIN_NONCE_FIELD] ) || !is_string( $_POST[self::FRONTEND_LOGIN_NONCE_FIELD] ) ) {
            return false;
        }
        $nonce = sanitize_text_field( wp_unslash( $_POST[self::FRONTEND_LOGIN_NONCE_FIELD] ) );
        if ( '' === $nonce ) {
            return false;
        }
        return false !== wp_verify_nonce( $nonce, self::FRONTEND_LOGIN_NONCE_ACTION );
    }

    /**
     * Build signed hidden inputs binding a whitelist entry to a fresh WordPress nonce.
     *
     * @since 9.5.2
     *
     * @param string $matched_entry Whitelist entry (`/` or trimmed first segment).
     * @return string Hidden input HTML, or empty string.
     */
    public function create_whitelist_token_fields( $matched_entry ) {
        $html = '';
        foreach ( $this->get_whitelist_token_values( $matched_entry ) as $field_name => $field_value ) {
            $html .= '<input type="hidden" name="' . esc_attr( $field_name ) . '" value="' . esc_attr( $field_value ) . '" />';
        }
        return $html;
    }

    /**
     * Get the signed whitelist token as field name => value pairs.
     *
     * @since 9.5.2
     *
     * @param string $matched_entry Whitelist entry (`/` or trimmed first segment).
     * @return array Field name => value, or an empty array when there is no entry.
     */
    public function get_whitelist_token_values( $matched_entry ) {
        $matched_entry = (string) $matched_entry;
        if ( '' === $matched_entry ) {
            return array();
        }
        $nonce = wp_create_nonce( self::WHITELIST_TOKEN_NONCE_ACTION );
        $token = hash_hmac( 'sha256', $matched_entry . '|' . $nonce, wp_salt( 'nonce' ) );
        return array(
            self::WHITELIST_TOKEN_NONCE_FIELD => $nonce,
            self::WHITELIST_TOKEN_FIELD       => $token,
        );
    }

    /**
     * Enqueue the script that adds the signed whitelist token to hand-built login forms
     * on a path listed in "Allow login from".
     *
     * Forms rendered with wp_login_form(), or firing the login_form action, get the token
     * on the server. Forms built by hand that post straight to wp-login.php (e.g. the Divi
     * Login module) fire neither, so the script adds the same hidden fields in the browser.
     * The token only proves the form was loaded from an allowed page, and it is already
     * part of server-rendered forms on these pages.
     *
     * Hooked to wp_enqueue_scripts.
     *
     * @since 9.5.2
     */
    public function enqueue_whitelist_token_script() {
        if ( is_user_logged_in() || $this->is_wp_login_script_request() ) {
            return;
        }
        $fields = $this->get_whitelist_token_values( $this->get_matching_whitelist_entry( $this->get_raw_request_uri() ) );
        if ( empty( $fields ) ) {
            return;
        }
        wp_enqueue_script(
            'asenha-change-login-url-whitelist-token',
            ASENHA_URL . 'assets/js/change-login-url-whitelist-token.js',
            array(),
            ASENHA_VERSION,
            true
        );
        wp_localize_script( 'asenha-change-login-url-whitelist-token', 'asenhaLoginWhitelistToken', array(
            'fields' => $fields,
        ) );
    }

    /**
     * Inject signed whitelist token fields into frontend wp_login_form() output
     * when rendered on a path listed in "Allow login from".
     *
     * Hooked to login_form_middle.
     *
     * @since 9.5.2
     *
     * @param string $content Existing middle form HTML.
     * @param array  $args    wp_login_form() arguments.
     * @return string
     */
    public function add_whitelist_token_to_login_form_filter( $content, $args = array() ) {
        unset($args);
        $content = (string) $content;
        if ( $this->is_wp_login_script_request() || false !== strpos( $content, self::WHITELIST_TOKEN_FIELD ) ) {
            return $content;
        }
        $matched_entry = $this->get_matching_whitelist_entry( $this->get_raw_request_uri() );
        if ( '' === $matched_entry ) {
            return $content;
        }
        return $content . $this->create_whitelist_token_fields( $matched_entry );
    }

    /**
     * Output signed whitelist token fields inside frontend login forms that fire
     * the `login_form` action on a whitelisted path, and inside frontend lost password
     * and registration forms firing `lostpassword_form` / `register_form` there.
     * Never outputs on wp-login.php.
     *
     * Hooked to login_form, lostpassword_form and register_form.
     *
     * @since 9.5.2
     */
    public function output_whitelist_token_in_login_form() {
        if ( $this->is_wp_login_script_request() ) {
            return;
        }
        $matched_entry = $this->get_matching_whitelist_entry( $this->get_raw_request_uri() );
        if ( '' === $matched_entry ) {
            return;
        }
        echo $this->create_whitelist_token_fields( $matched_entry );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside create_whitelist_token_fields().
    }

    /**
     * Whether the current POST carries a valid signed whitelist token for a configured
     * "Allow login from" path (and optionally bound to a specific matched path entry).
     *
     * Replaces spoofable HTTP_REFERER trust for both Change Login URL and CAPTCHA Protection.
     *
     * @since 9.5.2
     *
     * @param string $expected_entry Optional matched whitelist entry (`/` or segment) to bind against.
     * @return bool
     */
    public function has_valid_whitelist_token( $expected_entry = '' ) {
        $options = get_option( ASENHA_SLUG_U, array() );
        if ( !is_array( $options ) || empty( $options['change_login_url'] ) ) {
            return false;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- this method verifies the nonce and HMAC token.
        if ( !isset( $_POST[self::WHITELIST_TOKEN_NONCE_FIELD], $_POST[self::WHITELIST_TOKEN_FIELD] ) ) {
            return false;
        }
        if ( !is_string( $_POST[self::WHITELIST_TOKEN_NONCE_FIELD] ) || !is_string( $_POST[self::WHITELIST_TOKEN_FIELD] ) ) {
            return false;
        }
        $nonce = sanitize_text_field( wp_unslash( $_POST[self::WHITELIST_TOKEN_NONCE_FIELD] ) );
        $token = sanitize_text_field( wp_unslash( $_POST[self::WHITELIST_TOKEN_FIELD] ) );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        if ( '' === $nonce || '' === $token ) {
            return false;
        }
        if ( false === wp_verify_nonce( $nonce, self::WHITELIST_TOKEN_NONCE_ACTION ) ) {
            return false;
        }
        $allowed_entries = $this->get_custom_login_whitelist_paths();
        if ( $this->is_homepage_whitelisted() ) {
            $allowed_entries[] = '/';
        }
        if ( empty( $allowed_entries ) ) {
            return false;
        }
        $expected_entry = (string) $expected_entry;
        if ( '' !== $expected_entry ) {
            if ( !in_array( $expected_entry, $allowed_entries, true ) ) {
                return false;
            }
            $expected_token = hash_hmac( 'sha256', $expected_entry . '|' . $nonce, wp_salt( 'nonce' ) );
            return hash_equals( $expected_token, $token );
        }
        foreach ( $allowed_entries as $entry ) {
            $expected_token = hash_hmac( 'sha256', $entry . '|' . $nonce, wp_salt( 'nonce' ) );
            if ( hash_equals( $expected_token, $token ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a login POST comes from a frontend login form that Change Login URL allows.
     *
     * Requires a server-issued signed token: either the frontend login marker (e.g. Elementor
     * Pro Login widget or Paid Memberships Pro login form), or a valid whitelist token emitted
     * on a configured "Allow login from" path matching the same-site Referer.
     *
     * @since 9.3.4
     * @since 9.5.2 Requires a signed whitelist token rather than trusting HTTP_REFERER alone.
     *
     * @param string $http_referrer Referer URL of the request.
     * @return bool
     */
    public function is_allowed_frontend_login_form( $http_referrer ) {
        if ( $this->has_valid_frontend_login_marker() ) {
            return true;
        }
        $matched_entry = $this->get_matching_whitelist_entry( $http_referrer );
        if ( '' === $matched_entry ) {
            return false;
        }
        return $this->has_valid_whitelist_token( $matched_entry );
    }

    /**
     * Where to send a failed login from an allowed frontend login form.
     *
     * Back to the page with the form, with `login=failed` added, instead of
     * wp-login.php?{custom-slug}, which would reveal the custom login slug.
     * Falls back to the homepage when the Referer is not a safe redirect target.
     *
     * @since 9.3.4
     *
     * @param string $http_referrer Referer URL of the request.
     * @return string
     */
    public function get_frontend_login_failed_url( $http_referrer ) {
        $target = wp_validate_redirect( (string) $http_referrer, home_url( '/' ) );
        if ( !is_string( $target ) || '' === $target ) {
            $target = home_url( '/' );
        }
        return add_query_arg( 'login', 'failed', remove_query_arg( 'login', $target ) );
    }

    /**
     * Redirect to valid login URL when custom login slug is part of the request URL
     *
     * @link https://plugins.trac.wordpress.org/browser/admin-login-url-change/trunk/admin-login-url-change.php#L134
     * @since 1.4.0
     */
    public function redirect_on_custom_login_url() {
        $options = get_option( ASENHA_SLUG_U );
        $custom_login_slug = $options['custom_login_slug'];
        $url_input = sanitize_text_field( $_SERVER['REQUEST_URI'] );
        // Make sure $url_input ends with /
        if ( false !== strpos( $url_input, $custom_login_slug ) ) {
            if ( substr( $url_input, -1 ) != '/' ) {
                $url_input = $url_input . '/';
            }
        }
        // If URL contains the custom login slug, redirect to the dashboard
        if ( false !== strpos( $url_input, '/' . $custom_login_slug . '/' ) ) {
            if ( is_user_logged_in() ) {
                if ( array_key_exists( 'redirect_after_login', $options ) && $options['redirect_after_login'] ) {
                    $redirect_after_login = new Redirect_After_Login();
                    $redirect_after_login_type = ( isset( $options['redirect_after_login_type'] ) ? $options['redirect_after_login_type'] : 'single_url' );
                    // Does the user have roles data in array form?
                    $user = wp_get_current_user();
                    if ( isset( $user->roles ) && is_array( $user->roles ) ) {
                        $current_user_roles = $user->roles;
                        // sort by value in descending order, so roles with custom redirection enabled comes first
                    }
                    if ( 'single_url' == $redirect_after_login_type && array_key_exists( 'redirect_after_login_for', $options ) && !empty( $options['redirect_after_login_for'] ) ) {
                        $redirect_after_login_to_slug_raw = ( isset( $options['redirect_after_login_to_slug'] ) ? $options['redirect_after_login_to_slug'] : '' );
                        $relative_path = $redirect_after_login->get_redirect_relative_path( $redirect_after_login_to_slug_raw );
                        $redirect_after_login_for = $options['redirect_after_login_for'];
                        if ( isset( $redirect_after_login_for ) && count( $redirect_after_login_for ) > 0 ) {
                            // Assemble single-dimensional array of roles for which custom URL redirection should happen
                            $roles_for_custom_redirect = array();
                            foreach ( $redirect_after_login_for as $role_slug => $custom_redirect ) {
                                if ( $custom_redirect ) {
                                    $roles_for_custom_redirect[] = $role_slug;
                                }
                            }
                            // Set custom redirect URL for roles set in the settings. Otherwise, leave redirect URL to the default, i.e. admin dashboard.
                            foreach ( $current_user_roles as $role ) {
                                if ( in_array( $role, $roles_for_custom_redirect ) ) {
                                    if ( isset( $_GET['action'] ) ) {
                                        // User Switching plugin
                                        if ( 'switch_to_user' == $_GET['action'] || 'switch_to_olduser' == $_GET['action'] ) {
                                            return;
                                            // This ensures user switching proceeds
                                        } else {
                                            wp_safe_redirect( home_url( $relative_path ) );
                                            exit;
                                        }
                                    } else {
                                        // Redirect to custom redirect slug
                                        wp_safe_redirect( home_url( $relative_path ) );
                                        exit;
                                    }
                                } else {
                                    if ( isset( $_GET['action'] ) ) {
                                        // User Switching plugin
                                        if ( 'switch_to_user' == $_GET['action'] || 'switch_to_olduser' == $_GET['action'] ) {
                                            return;
                                            // This ensures user switching proceeds
                                        } else {
                                            // No Redirect After Login rule: honor redirect_to, otherwise the dashboard.
                                            wp_safe_redirect( $this->get_logged_in_fallback_url() );
                                            exit;
                                        }
                                    } else {
                                        // No Redirect After Login rule: honor redirect_to, otherwise the dashboard.
                                        wp_safe_redirect( $this->get_logged_in_fallback_url() );
                                        exit;
                                    }
                                }
                            }
                        } else {
                            if ( isset( $_GET['action'] ) && ('switch_to_user' == $_GET['action'] || 'switch_to_olduser' == $_GET['action']) ) {
                                return;
                                // This ensures user switching proceeds
                            }
                        }
                    } else {
                        if ( 'separate_urls' == $redirect_after_login_type && array_key_exists( 'redirect_after_login_for_separate_role', $options ) && !empty( $options['redirect_after_login_for_separate_role'] ) ) {
                            // No Redirect After Login rule: honor redirect_to, otherwise the dashboard.
                            wp_safe_redirect( $this->get_logged_in_fallback_url() );
                            exit;
                        } else {
                            // No Redirect After Login rule: honor redirect_to, otherwise the dashboard.
                            wp_safe_redirect( $this->get_logged_in_fallback_url() );
                            exit;
                        }
                    }
                } else {
                    if ( isset( $_GET['action'] ) ) {
                        // User Switching plugin
                        if ( 'switch_to_user' == $_GET['action'] || 'switch_to_olduser' == $_GET['action'] ) {
                            return;
                            // This ensures user switching proceeds
                        } else {
                            // No Redirect After Login rule: honor redirect_to, otherwise the dashboard.
                            wp_safe_redirect( $this->get_logged_in_fallback_url() );
                            exit;
                        }
                    } else {
                        // No Redirect After Login rule: honor redirect_to, otherwise the dashboard.
                        wp_safe_redirect( $this->get_logged_in_fallback_url() );
                        exit;
                    }
                }
                // Role rules did not redirect (for example an empty role list). Still honor redirect_to.
                $preserved_redirect_to = $this->get_validated_login_redirect_to();
                if ( '' !== $preserved_redirect_to ) {
                    wp_safe_redirect( $preserved_redirect_to );
                    exit;
                }
            } else {
                // Redirect to the login URL with custom login slug in the query parameters.
                // Carry other query arguments, e.g. FluentAuth's 2FA challenge (fls_2fa, login_hash, action),
                // so plugins that build URLs on wp_login_url() still reach their screen on wp-login.php.
                // Carry redirect_to and reauth so a successful login can return to the original URL.
                $login_url = site_url( '/wp-login.php?' . $custom_login_slug . '&redirect=false' );
                $forwarded = $this->get_forwarded_login_query_args();
                if ( !empty( $forwarded ) ) {
                    // add_query_arg() does not encode newly added values.
                    $login_url = add_query_arg( rawurlencode_deep( $forwarded ), $login_url );
                }
                wp_safe_redirect( $this->append_preserved_login_redirect_args( $login_url ) );
                exit;
            }
        }
    }

    /**
     * Prevent redirect to custom login URL when Gravity Forms is active, and non-logged-in user opens a page with ?gf_page URL string
     * 
     * @since 7.8.5
     */
    public function prevent_redirect_to_custom_login_url() {
        $url_input = sanitize_text_field( $_SERVER['REQUEST_URI'] );
        $options = get_option( ASENHA_SLUG_U );
        $custom_login_slug = $options['custom_login_slug'];
        // Make sure $url_input ends with /
        if ( false !== strpos( $url_input, $custom_login_slug ) ) {
            if ( substr( $url_input, -1 ) != '/' ) {
                $url_input = $url_input . '/';
            }
        }
        if ( false === strpos( $url_input, '/' . $custom_login_slug . '/' ) && 'GET' === $_SERVER['REQUEST_METHOD'] && isset( $_GET['gf_page'] ) && !is_user_logged_in() && !wp_doing_ajax() ) {
            wp_safe_redirect( site_url() );
            exit;
        }
    }

    /**
     * Customize login URL returned when calling wp_login_url(). Add the custom login slug.
     * 
     * @since 5.8.0
     */
    public function customize_login_url( $login_url, $redirect, $force_reauth ) {
        // Keep the slug hidden on wp-login.php and wp-admin from visitors who have not used it.
        if ( $this->should_hide_custom_login_slug() ) {
            return $login_url;
        }
        $options = get_option( ASENHA_SLUG_U );
        $custom_login_slug = $options['custom_login_slug'];
        $login_url = home_url( '/' . $custom_login_slug . '/' );
        if ( !empty( $redirect ) ) {
            // add_query_arg() encodes the value. urlencode() here would double-encode it,
            // so PHP's single query-string decode would leave redirect_to still encoded.
            $login_url = add_query_arg( 'redirect_to', $redirect, $login_url );
        }
        if ( $force_reauth ) {
            $login_url = add_query_arg( 'reauth', '1', $login_url );
        }
        return $login_url;
    }

    /**
     * Customize lost password URL. Add the custom login slug.
     * 
     * @since 5.8.0
     */
    public function customize_lost_password_url( $lostpassword_url ) {
        if ( $this->should_hide_custom_login_slug() ) {
            return $lostpassword_url;
        }
        $options = get_option( ASENHA_SLUG_U );
        $custom_login_slug = $options['custom_login_slug'];
        // return home_url( '/wp-login.php?backend&action=lostpassword' );
        return $lostpassword_url . '&' . $custom_login_slug;
    }

    /**
     * Customize registration URL. Add the custom login slug.
     * 
     * @since 6.2.5
     */
    public function customize_register_url( $registration_url ) {
        if ( $this->should_hide_custom_login_slug() ) {
            return $registration_url;
        }
        $options = get_option( ASENHA_SLUG_U );
        $custom_login_slug = $options['custom_login_slug'];
        // return home_url( '/wp-login.php?action=register&custom_login_slug' );
        return $registration_url . '&' . $custom_login_slug;
    }

    /**
     * Trimmed "Allow login from" path segments, with empty lines removed.
     *
     * Surrounding slashes are stripped so `dashboard/`, `/dashboard`, and
     * `dashboard` all match the first path segment `dashboard`.
     *
     * @since 9.1.3
     *
     * @return string[]
     */
    public function get_custom_login_whitelist_paths() {
        $options = get_option( ASENHA_SLUG_U, array() );
        if ( !is_array( $options ) || !isset( $options['custom_login_whitelist'] ) ) {
            return array();
        }
        $raw = $options['custom_login_whitelist'];
        if ( !is_string( $raw ) || '' === $raw ) {
            return array();
        }
        $paths = array();
        foreach ( explode( PHP_EOL, $raw ) as $path ) {
            $trimmed = trim( $path );
            $trimmed = trim( $trimmed, '/' );
            if ( '' !== $trimmed ) {
                $paths[] = $trimmed;
            }
        }
        return $paths;
    }

    /**
     * Whether "Allow login from" contains the homepage, entered as `/`.
     *
     * get_custom_login_whitelist_paths() drops such lines, because they are empty
     * once surrounding slashes are trimmed. A line made only of slashes means
     * "the homepage" (the home URL with no path below it).
     *
     * @since 9.3.4
     *
     * @return bool
     */
    public function is_homepage_whitelisted() {
        $options = get_option( ASENHA_SLUG_U, array() );
        if ( !is_array( $options ) || !isset( $options['custom_login_whitelist'] ) || !is_string( $options['custom_login_whitelist'] ) ) {
            return false;
        }
        foreach ( preg_split( '/\\r\\n|\\r|\\n/', $options['custom_login_whitelist'] ) as $line ) {
            $trimmed = trim( $line );
            if ( '' !== $trimmed && '' === trim( $trimmed, '/' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Path of a URL or request path relative to the home URL, without surrounding slashes.
     *
     * On a subfolder install (home URL https://example.com/site), the referer
     * https://example.com/site/dashboard/ gives `dashboard`, and the homepage
     * https://example.com/site/ gives an empty string. Query and fragment are ignored.
     *
     * @since 9.3.4
     *
     * @param string $url_or_path Absolute URL or path.
     * @return string|null Relative path, '' for the homepage, or null when the path is outside the home path.
     */
    public function get_home_relative_path( $url_or_path ) {
        $url_or_path = (string) $url_or_path;
        $path = $url_or_path;
        if ( preg_match( '#^https?://#i', $url_or_path ) ) {
            $parsed_path = wp_parse_url( $url_or_path, PHP_URL_PATH );
            $path = ( is_string( $parsed_path ) ? $parsed_path : '' );
        }
        $normalized = $this->normalize_request_path( $path );
        $path_only = wp_parse_url( $normalized, PHP_URL_PATH );
        $path_only = ( is_string( $path_only ) ? trim( $path_only, '/' ) : '' );
        $home_path = wp_parse_url( home_url(), PHP_URL_PATH );
        $home_path = ( is_string( $home_path ) ? trim( $this->normalize_request_path( $home_path ), '/' ) : '' );
        if ( '' === $home_path ) {
            return $path_only;
        }
        if ( $path_only === $home_path ) {
            return '';
        }
        if ( 0 === strpos( $path_only, $home_path . '/' ) ) {
            return trim( substr( $path_only, strlen( $home_path ) ), '/' );
        }
        return null;
    }

    /**
     * Collapse duplicate slashes in a request URI (path plus optional query).
     *
     * REQUEST_URI is a path, never a protocol-relative URL. Collapsing `//`
     * before wp_parse_url() prevents `//wp-login.php` from being parsed as
     * host `wp-login.php` with an empty path.
     *
     * @since 9.1.3
     *
     * @param string $uri Request URI, e.g. `//wp-login.php?slug`.
     * @return string
     */
    public function normalize_request_path( $uri ) {
        $uri = (string) $uri;
        if ( '' === $uri ) {
            return '';
        }
        $query = '';
        $hash = '';
        $hash_pos = strpos( $uri, '#' );
        if ( false !== $hash_pos ) {
            $hash = substr( $uri, $hash_pos );
            $uri = substr( $uri, 0, $hash_pos );
        }
        $query_pos = strpos( $uri, '?' );
        if ( false !== $query_pos ) {
            $query = substr( $uri, $query_pos );
            $uri = substr( $uri, 0, $query_pos );
        }
        $normalized = preg_replace( '#/+#', '/', $uri );
        if ( !is_string( $normalized ) || '' === $normalized ) {
            $normalized = '/';
        }
        return $normalized . $query . $hash;
    }

    /**
     * First non-empty path segment of a full URL or a request path.
     *
     * @since 9.1.3
     *
     * @param string $url_or_path Absolute URL or path, possibly with `//`.
     * @return string Empty string when there is no path segment.
     */
    public function get_first_path_segment( $url_or_path ) {
        $url_or_path = (string) $url_or_path;
        if ( '' === $url_or_path ) {
            return '';
        }
        $path = $url_or_path;
        if ( preg_match( '#^https?://#i', $url_or_path ) ) {
            $parsed_path = wp_parse_url( $url_or_path, PHP_URL_PATH );
            $path = ( is_string( $parsed_path ) ? $parsed_path : '' );
        }
        $normalized = $this->normalize_request_path( $path );
        $path_only = wp_parse_url( $normalized, PHP_URL_PATH );
        if ( !is_string( $path_only ) || '' === $path_only ) {
            return '';
        }
        $segments = array_values( array_filter( explode( '/', trim( $path_only, '/' ) ), 'strlen' ) );
        return ( isset( $segments[0] ) ? $segments[0] : '' );
    }

    /**
     * Whether the Referer host matches this site's host.
     *
     * Strict host comparison. A substring match on get_site_url() would allow
     * `https://site.com.evil.tld/…`.
     *
     * @since 9.1.3
     *
     * @param string $referer Absolute Referer URL.
     * @return bool
     */
    public function is_same_site_referer( $referer ) {
        $referer = (string) $referer;
        if ( '' === $referer ) {
            return false;
        }
        $referer_host = wp_parse_url( $referer, PHP_URL_HOST );
        $site_host = wp_parse_url( home_url(), PHP_URL_HOST );
        if ( !is_string( $referer_host ) || '' === $referer_host || !is_string( $site_host ) || '' === $site_host ) {
            return false;
        }
        return strtolower( $referer_host ) === strtolower( $site_host );
    }

    /**
     * Return the matching "Allow login from" whitelist entry (`/` or path segment)
     * for an absolute URL or request path, or an empty string if not whitelisted.
     *
     * `wp-login.php` and `wp-signup.php` are never treated as whitelist paths.
     *
     * @since 9.5.2
     *
     * @param string $url_or_path Absolute URL or request path.
     * @return string Matched whitelist entry, or empty string.
     */
    public function get_matching_whitelist_entry( $url_or_path ) {
        $url_or_path = (string) $url_or_path;
        if ( '' === $url_or_path ) {
            return '';
        }
        $relative_path = $this->get_home_relative_path( $url_or_path );
        if ( '' === $relative_path && $this->is_homepage_whitelisted() ) {
            return '/';
        }
        $whitelist = $this->get_custom_login_whitelist_paths();
        if ( empty( $whitelist ) ) {
            return '';
        }
        $candidates = array();
        if ( is_string( $relative_path ) ) {
            $relative_segments = explode( '/', $relative_path );
            $candidates[] = $relative_segments[0];
        }
        // Backward compatibility: the first segment of the full path.
        $candidates[] = $this->get_first_path_segment( $url_or_path );
        foreach ( array_unique( $candidates ) as $segment ) {
            if ( '' === $segment || in_array( $segment, array('wp-login.php', 'wp-signup.php'), true ) ) {
                continue;
            }
            if ( in_array( $segment, $whitelist, true ) ) {
                return $segment;
            }
        }
        return '';
    }

    /**
     * Whether the Referer's first path segment is a real "Allow login from" path.
     *
     * The homepage matches only when `/` is listed (see is_homepage_whitelisted()).
     * Other paths are matched by their first segment below the home URL, so
     * subfolder installs work, and by the first segment of the full path, as
     * before 9.3.4. `wp-login.php` and `wp-signup.php` are never treated as
     * whitelist paths, even if listed in the setting.
     *
     * @since 9.1.3
     * @since 9.3.4 Supports `/` for the homepage and subfolder installs.
     *
     * @param string $referer Absolute Referer URL.
     * @return bool
     */
    public function is_whitelisted_login_referer( $referer ) {
        return '' !== $this->get_matching_whitelist_entry( $referer );
    }

    /**
     * Whether the current request is served by a given PHP script.
     *
     * Uses $pagenow, with SCRIPT_FILENAME as fallback when REQUEST_URI is a
     * non-canonical form such as `//wp-login.php`.
     *
     * @since 9.1.3
     *
     * @param string $script_basename Script filename, e.g. wp-login.php.
     * @return bool
     */
    private function is_request_script( $script_basename ) {
        $target = strtolower( (string) $script_basename );
        if ( isset( $GLOBALS['pagenow'] ) && is_string( $GLOBALS['pagenow'] ) && strtolower( $GLOBALS['pagenow'] ) === $target ) {
            return true;
        }
        if ( !empty( $_SERVER['SCRIPT_FILENAME'] ) && is_string( $_SERVER['SCRIPT_FILENAME'] ) ) {
            $script_filename = sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_FILENAME'] ) );
            return strtolower( basename( $script_filename ) ) === $target;
        }
        return false;
    }

    /**
     * Whether the current request is served by wp-login.php.
     *
     * @since 9.1.3
     *
     * @return bool
     */
    public function is_wp_login_script_request() {
        return $this->is_request_script( 'wp-login.php' );
    }

    /**
     * Whether the current request is served by wp-signup.php.
     *
     * @since 9.1.3
     *
     * @return bool
     */
    public function is_wp_signup_script_request() {
        return $this->is_request_script( 'wp-signup.php' );
    }

    /**
     * Whether the current request is the bare wp-login.php login screen.
     *
     * Logout, admin-email confirmation, 2FA, and interim-login must still run
     * while the user is authenticated. The logged-in dashboard redirect should
     * only apply to a plain login page visit (empty action or action=login).
     *
     * @since 9.1.4
     *
     * @return bool
     */
    public function is_plain_login_page_request() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only action detection
        $action = ( isset( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : '' );
        if ( '' !== $action && 'login' !== $action ) {
            return false;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only interim-login detection
        if ( isset( $_GET['interim-login'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['interim-login'] ) ) ) {
            return false;
        }
        return true;
    }

    /**
     * Safe redirect_to from the current request, or an empty string.
     *
     * Accepts only destinations wp_validate_redirect() allows: this site, plus
     * hosts added through the allowed_redirect_hosts filter. A leftover
     * percent-encoding pass from older double-encoded login links is decoded
     * once before validation.
     *
     * @since 9.2.2
     *
     * @return string
     */
    public function get_validated_login_redirect_to() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect target, validated below.
        if ( !isset( $_REQUEST['redirect_to'] ) || !is_string( $_REQUEST['redirect_to'] ) ) {
            return '';
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by wp_validate_redirect() after an optional decode.
        $redirect_to = wp_unslash( $_REQUEST['redirect_to'] );
        if ( !is_string( $redirect_to ) || '' === $redirect_to ) {
            return '';
        }
        // PHP decodes the query string once. A previously double-encoded value
        // still looks like https%3A%2F%2F... and is not yet an absolute or root-relative URL.
        $starts_with_http = 0 === stripos( $redirect_to, 'http://' ) || 0 === stripos( $redirect_to, 'https://' );
        $starts_with_slash = 0 === strpos( $redirect_to, '/' );
        if ( false !== strpos( $redirect_to, '%' ) && !$starts_with_http && !$starts_with_slash ) {
            $decoded = rawurldecode( $redirect_to );
            if ( is_string( $decoded ) && '' !== $decoded && $decoded !== $redirect_to ) {
                $redirect_to = $decoded;
            }
        }
        $validated = wp_validate_redirect( $redirect_to, '' );
        return ( is_string( $validated ) ? $validated : '' );
    }

    /**
     * Append a validated redirect_to and reauth=1 onto a login URL.
     *
     * The custom login slug is already on $url. This does not add it.
     *
     * @since 9.2.2
     *
     * @param string $url Login URL that already contains the custom slug.
     * @return string
     */
    public function append_preserved_login_redirect_args( $url ) {
        $redirect_to = $this->get_validated_login_redirect_to();
        if ( '' !== $redirect_to ) {
            $url = add_query_arg( 'redirect_to', $redirect_to, $url );
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only reauth flag copied onto the login URL.
        $reauth = ( isset( $_REQUEST['reauth'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['reauth'] ) ) : '' );
        if ( '1' === $reauth ) {
            $url = add_query_arg( 'reauth', '1', $url );
        }
        return $url;
    }

    /**
     * Query arguments from a /{custom-slug}/ request to carry over to wp-login.php.
     *
     * Plugins build URLs on wp_login_url(), which returns /{custom-slug}/, and add
     * their own query arguments. For example, FluentAuth's two-factor challenge is
     * /{custom-slug}/?fls_2fa=verify&login_hash=…&action=fls_2fa_verify. Without
     * these arguments wp-login.php shows the plain login form instead.
     *
     * Forwarding them grants nothing new: the destination already contains the
     * custom slug, and anyone who knows it can open wp-login.php?{slug}&… directly.
     *
     * Skipped keys:
     * - the custom login slug, which is already on the destination URL;
     * - `redirect`, which the destination sets to `false`;
     * - `redirect_to` and `reauth`, which append_preserved_login_redirect_args()
     *   adds after validation.
     *
     * Array values, and keys with characters outside [A-Za-z0-9_.-], are dropped.
     * Keys are not lowercased, so case-sensitive arguments from other plugins survive.
     *
     * @since 9.3.3
     *
     * @return array<string,string> Key => sanitized, unencoded value.
     */
    public function get_forwarded_login_query_args() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only query arguments copied onto the login URL.
        if ( empty( $_GET ) || !is_array( $_GET ) ) {
            return array();
        }
        $options = get_option( ASENHA_SLUG_U, array() );
        $custom_login_slug = ( is_array( $options ) && isset( $options['custom_login_slug'] ) ? (string) $options['custom_login_slug'] : '' );
        $skipped_keys = array('redirect', 'redirect_to', 'reauth');
        if ( '' !== $custom_login_slug ) {
            $skipped_keys[] = $custom_login_slug;
        }
        $forwarded = array();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only query arguments copied onto the login URL.
        foreach ( $_GET as $key => $value ) {
            $key = (string) $key;
            if ( in_array( $key, $skipped_keys, true ) ) {
                continue;
            }
            if ( !preg_match( '/^[A-Za-z0-9_.\\-]+$/', $key ) ) {
                continue;
            }
            if ( !is_string( $value ) ) {
                continue;
            }
            $forwarded[$key] = sanitize_text_field( wp_unslash( $value ) );
        }
        return $forwarded;
    }

    /**
     * Get the raw request URI without stripping percent-encoded octets.
     *
     * sanitize_text_field() strips %xx sequences, which would mask encoded path
     * segments such as `/%77p-admin/` or `/%77p-login.php`. The returned value
     * is only parsed and matched against allowlists/denylists, never output or stored.
     *
     * @since 9.5.2
     *
     * @return string
     */
    private function get_raw_request_uri() {
        if ( !isset( $_SERVER['REQUEST_URI'] ) || !is_string( $_SERVER['REQUEST_URI'] ) ) {
            return '';
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Used only for path matching, never output or stored.
        return (string) wp_unslash( $_SERVER['REQUEST_URI'] );
    }

    /**
     * Decode percent-encoding, collapse slashes, and lowercase the path component of a request URI.
     *
     * @since 9.5.2
     *
     * @param string $url_input Normalized request URI (path plus optional query).
     * @return string Lowercased decoded path, or empty string.
     */
    private function get_decoded_request_path_lower( $url_input ) {
        $request_path = wp_parse_url( (string) $url_input, PHP_URL_PATH );
        if ( !is_string( $request_path ) || '' === $request_path ) {
            return '';
        }
        $decoded = rawurldecode( $request_path );
        $decoded = $this->normalize_request_path( $decoded );
        return strtolower( $decoded );
    }

    /**
     * Whether the current request is a legitimate password-protected post form submission
     * to wp-login.php?action=postpass.
     *
     * @since 9.5.2
     *
     * @param string $request_path_lower Lowercased decoded request path.
     * @return bool
     */
    private function is_postpass_request( $request_path_lower ) {
        // phpcs:disable WordPress.Security.NonceVerification
        if ( !isset( $_POST['post_password'] ) || !is_string( $_POST['post_password'] ) || '' === $_POST['post_password'] ) {
            return false;
        }
        if ( isset( $_GET['checkemail'] ) || isset( $_GET['key'] ) ) {
            return false;
        }
        $action = ( isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : '' );
        if ( 'postpass' !== $action ) {
            return false;
        }
        // phpcs:enable WordPress.Security.NonceVerification
        return $this->is_wp_login_script_request() || false !== strpos( (string) $request_path_lower, 'wp-login.php' );
    }

    /**
     * Whether a path has a given segment, e.g. `wp-admin` in `/blog/wp-admin/index.php`.
     *
     * Decodes percent-encoding and compares case-insensitively so `/%77p-admin/`
     * and `/WP-ADMIN/` match `wp-admin`.
     *
     * @since 9.3.4
     * @since 9.5.2 Case-insensitive and percent-decoded comparison.
     *
     * @param string $url_input Normalized request URI.
     * @param string $segment   Path segment to look for.
     * @return bool
     */
    private function request_path_has_segment( $url_input, $segment ) {
        $path = $this->get_decoded_request_path_lower( $url_input );
        if ( '' === $path ) {
            return false;
        }
        return in_array( strtolower( (string) $segment ), explode( '/', trim( $path, '/' ) ), true );
    }

    /**
     * Distinguish WordPress shortcuts from front-end routes such as /account/login/.
     *
     * @param string $request_path_lower Decoded, normalized, lowercased request path.
     * @param bool   $is_core_auth_request Whether this is a wp-login.php or wp-signup.php request.
     * @return bool
     */
    private function has_blocked_login_path( $request_path_lower, $is_core_auth_request ) {
        // Match complete segments, including the last one without a trailing slash.
        $path = '/' . trim( $request_path_lower, '/' ) . '/';
        // Servers can route prefixed paths such as /prefix/wp-admin/ to the real admin.
        foreach ( array('/wp-admin/', '/wp-login/', '/login.php/') as $segment ) {
            if ( false !== strpos( $path, $segment ) ) {
                return true;
            }
        }
        if ( false === strpos( $path, '/login/' ) && false === strpos( $path, '/admin/' ) ) {
            return false;
        }
        if ( $is_core_auth_request || is_admin() ) {
            return true;
        }
        // On the front end, reserve shortcuts at the root and directly under the
        // effective home and site paths (e.g. a language directory or a core subfolder).
        $bases = array('', rtrim( $this->get_decoded_request_path_lower( home_url() ), '/' ), rtrim( $this->get_decoded_request_path_lower( site_url() ), '/' ));
        foreach ( array_unique( $bases ) as $base ) {
            if ( 0 === strpos( $path, $base . '/login/' ) || 0 === strpos( $path, $base . '/admin/' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the current request is a front-end REST API request.
     *
     * REST_REQUEST is not defined yet on wp_loaded (it is set later, in
     * rest_api_loaded() during parse_request), so the request is also detected
     * by `?rest_route=` and by the REST prefix in the path.
     *
     * wp-login.php, wp-signup.php and wp-admin requests are never REST requests,
     * whatever their query string or path info. Otherwise
     * /wp-login.php?rest_route=/, /wp-login.php/wp-json/ and
     * /wp-admin/?rest_route=/ would skip every Change Login URL check.
     *
     * @since 9.3.4
     *
     * @param string $url_input Normalized request URI (path plus query).
     * @return bool
     */
    private function is_rest_api_request( $url_input ) {
        $url_input = (string) $url_input;
        if ( is_admin() || $this->is_wp_login_script_request() || $this->is_wp_signup_script_request() ) {
            return false;
        }
        $request_path = (string) wp_parse_url( $url_input, PHP_URL_PATH );
        $request_path_lower = $this->get_decoded_request_path_lower( $url_input );
        // Fallback for servers where $pagenow / SCRIPT_FILENAME are unusual.
        if ( false !== strpos( $request_path_lower, 'wp-login.php' ) || false !== strpos( $request_path_lower, 'wp-signup.php' ) || $this->request_path_has_segment( $url_input, 'wp-admin' ) || $this->request_path_has_segment( $url_input, 'login.php' ) ) {
            return false;
        }
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            return true;
        }
        if ( isset( $_GET['rest_route'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only route detection
            return true;
        }
        $rest_prefix = trim( rest_get_url_prefix(), '/' );
        // typically 'wp-json'
        if ( '' !== $rest_prefix && '' !== $request_path ) {
            if ( false !== strpos( $request_path, '/' . $rest_prefix . '/' ) || '/' . $rest_prefix === rtrim( $request_path, '/' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the visitor has shown that they know the custom login slug.
     *
     * Used to decide whether login, lost password and registration URLs on
     * wp-login.php and wp-admin may contain the slug.
     *
     * @since 9.3.4
     *
     * @return bool
     */
    public function visitor_knows_custom_login_slug() {
        // wp_login_url() can run while plugins load, before pluggable.php defines
        // is_user_logged_in() (e.g. in the Code Snippets Manager setup in bootstrap.php).
        // The user is unknown then, so rely on the other checks below.
        if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) {
            return true;
        }
        $options = get_option( ASENHA_SLUG_U, array() );
        $custom_login_slug = ( is_array( $options ) && isset( $options['custom_login_slug'] ) ? (string) $options['custom_login_slug'] : '' );
        if ( '' === $custom_login_slug ) {
            return false;
        }
        // The slug is in the request, e.g. wp-login.php?{slug}&redirect=false.
        $request_uri = ( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '' );
        if ( false !== strpos( $request_uri, $custom_login_slug ) ) {
            return true;
        }
        // The visitor comes from a page with the slug, e.g. a lost password form
        // opened at wp-login.php?action=lostpassword&{slug}. Faking it requires knowing the slug.
        $http_referrer = ( isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_url( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '' );
        if ( '' !== $http_referrer && $this->is_same_site_referer( $http_referrer ) && false !== strpos( $http_referrer, $custom_login_slug ) ) {
            return true;
        }
        // Reset password screens. WordPress overrides $action to 'checkemail' whenever
        // $_GET['checkemail'] is set, so never treat checkemail requests as rp/resetpass.
        // For rp/resetpass, require that WordPress has actually verified the reset key
        // in this request via validate_password_reset (remember_verified_reset_user()).
        if ( $this->is_wp_login_script_request() ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only action detection
            $action = ( isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) : '' );
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only checkemail detection matching wp-login.php
            if ( !isset( $_GET['checkemail'] ) && in_array( $action, array('rp', 'resetpass'), true ) && self::$verified_reset_user_id > 0 ) {
                return true;
            }
            // Lostpassword / register form retry after submitting a valid server-issued form nonce.
            if ( in_array( $action, array('lostpassword', 'retrievepassword', 'register'), true ) && $this->has_valid_login_action_nonce() ) {
                return true;
            }
            // Logout. WordPress has verified the log-out nonce and logged a real user out
            // in this request, then builds its redirect from wp_login_url(). Keep the slug
            // there, as before 9.5.0, or the redirect lands on the default login redirect slug (404).
            if ( 'logout' === $action && self::$logged_out_user_id > 0 ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether login, lost password and registration URLs must not contain the custom login slug.
     *
     * True on wp-login.php and wp-admin (except AJAX and admin-post.php) when the
     * visitor has not shown that they know the slug. Front-end links, e.g. the
     * comment form's "log in" link, keep the slug.
     *
     * @since 9.3.4
     *
     * @return bool
     */
    public function should_hide_custom_login_slug() {
        $request_uri_raw = $this->get_raw_request_uri();
        $url_input = $this->normalize_request_path( $request_uri_raw );
        $request_path_lower = $this->get_decoded_request_path_lower( $url_input );
        $is_login_screen = $this->is_wp_login_script_request() || false !== strpos( $request_path_lower, 'wp-login.php' );
        $is_admin_screen = is_admin() && !wp_doing_ajax() && !$this->is_request_script( 'admin-post.php' );
        if ( !$is_login_screen && !$is_admin_screen ) {
            return false;
        }
        return !$this->visitor_knows_custom_login_slug();
    }

    /**
     * Destination for a logged-in visit to the custom login slug when no
     * Redirect After Login role rule applies.
     *
     * A validated redirect_to wins over the dashboard.
     *
     * @since 9.2.2
     *
     * @return string
     */
    private function get_logged_in_fallback_url() {
        $redirect_to = $this->get_validated_login_redirect_to();
        if ( '' !== $redirect_to ) {
            return $redirect_to;
        }
        return get_admin_url();
    }

    /**
     * Redirect to /not_found when login URL does not contain the custom login slug
     * This will redirect /wp-login.php and /wp-admin/ to /not_found/
     *
     * @link https://plugins.trac.wordpress.org/browser/admin-login-url-change/trunk/admin-login-url-change.php#L121
     * @since 1.4.0
     */
    public function redirect_on_default_login_urls() {
        global $interim_login;
        if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
            return;
        }
        if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
            return;
        }
        $request_uri_raw = $this->get_raw_request_uri();
        $url_input = $this->normalize_request_path( $request_uri_raw );
        $request_path_lower = $this->get_decoded_request_path_lower( $url_input );
        // Skip front-end REST API requests, e.g. /wp-json/storeengine/v1/auth/login.
        // Never skips wp-login.php, wp-signup.php or wp-admin requests.
        if ( $this->is_rest_api_request( $url_input ) ) {
            return;
        }
        $options = get_option( ASENHA_SLUG_U );
        $custom_login_slug = $options['custom_login_slug'];
        $redirect_slug = 'not_found';
        if ( isset( $_POST['log'] ) && !empty( $_POST['log'] ) && isset( $_POST['pwd'] ) && !empty( $_POST['pwd'] ) ) {
            // When logging-in
            $http_referrer = ( isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_url( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '' );
            $http_user_agent = ( isset( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : '' );
            if ( !empty( $http_referrer ) && !$this->is_same_site_referer( $http_referrer ) ) {
                // The referer host does not match this site. This is an attempt to do a login POST from an external URL / illegitimate method. Let's redirect that.
                wp_safe_redirect( home_url( $redirect_slug . '/' ), 302 );
                exit;
            } elseif ( !empty( $http_user_agent ) && preg_match( '/^(curl|wget)/i', $http_user_agent ) ) {
                // The post request is coming from a cURL or Wget request, let's redirect that.
                wp_safe_redirect( home_url( $redirect_slug . '/' ), 302 );
                exit;
            } elseif ( empty( $http_referrer ) ) {
                // The login request does not have HTTP_REFERER info. e.g. coming from cURL but with a user agent set to a browser's.
                // Let's redirect that
                wp_safe_redirect( home_url( $redirect_slug . '/' ), 302 );
                exit;
            } elseif ( !empty( $http_referrer ) && false === strpos( $http_referrer, $custom_login_slug ) ) {
                // The referrer URL does not contain the custom login slug. Could be an attempt to login via cURL POST.
                if ( $this->is_allowed_frontend_login_form( $http_referrer ) ) {
                    // Do nothing. i.e. do not redirect to /not_found/. The form is on an "Allow login from" path
                    // (or the homepage, entered as /), or carries the signed frontend login marker (e.g. Elementor Pro Login widget or PMPro login form).
                } else {
                    wp_safe_redirect( home_url( $redirect_slug . '/' ), 302 );
                    exit;
                }
            } else {
                // Do nothing. i.e. do not redirect to /not_found/ as this contains a valin login POST request
                // upon successful login, redirection to logged-in view of /wp-admin/ happens.
                // Without this condition, login attempt will redirect to /not_found/
            }
        } elseif ( $this->is_postpass_request( $request_path_lower ) ) {
            // When entering password for a password-protected post/page via wp-login.php?action=postpass
            // Do nothing. i.e. do not redirect to /not_found/
        } elseif ( is_user_logged_in() ) {
            // Do nothing user is already logged-in
            // Redirect to /wp-admin/ (Dashboard) when accessing the plain login screen
            // without $_POST data. Skip logout, 2FA, interim-login, and other actions
            // that must run while the user is still authenticated.
            if ( ($this->is_wp_login_script_request() || false !== strpos( $request_path_lower, 'wp-login.php' )) && empty( $_POST ) && $this->is_plain_login_page_request() ) {
                wp_safe_redirect( admin_url(), 302 );
                exit;
            }
        } elseif ( !is_user_logged_in() ) {
            // Login page CSS/JS loaders must remain reachable under /wp-admin/ (matched by script, never PATH_INFO).
            $is_allowed_wp_admin_asset = $this->is_request_script( 'load-styles.php' ) || $this->is_request_script( 'load-scripts.php' );
            $is_wp_login_request = $this->is_wp_login_script_request() || false !== strpos( $request_path_lower, 'wp-login.php' );
            $is_wp_signup_request = $this->is_wp_signup_script_request() || false !== strpos( $request_path_lower, 'wp-signup.php' );
            // When trying to access /wp-signup.php without the ?custom_login_slug, redirect to the redirect_slug
            if ( $is_wp_signup_request && false === strpos( $url_input, $custom_login_slug ) ) {
                // Redirect to /not_found/
                wp_safe_redirect( home_url( $redirect_slug . '/' ), 302 );
                exit;
            } elseif ( $this->is_request_script( 'admin-post.php' ) ) {
                // Do nothing. i.e. do not redirect to /not_found/
            } elseif ( !$is_allowed_wp_admin_asset && $this->has_blocked_login_path( $request_path_lower, $is_wp_login_request || $is_wp_signup_request ) ) {
                // Redirect to /not_found/ or custom redirect slug
                wp_safe_redirect( home_url( $redirect_slug . '/' ), 302 );
                exit;
            } elseif ( $is_wp_login_request ) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only action detection
                $login_action = ( isset( $_GET['action'] ) && is_string( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : '' );
                if ( in_array( $login_action, array('logout', 'rp', 'resetpass'), true ) || isset( $_GET['checkemail'] ) && ('confirm' == $_GET['checkemail'] || 'registered' == $_GET['checkemail']) || 'success' == $interim_login ) {
                    // When we're logging out, inside the reset password flow, or landing on checkemail confirmation.
                    // e.g. https://www.example.com/wp-login.php?action=logout&_wpnonce=49bb818269
                    // e.g. https://www.example.com/wp-login.php?action=rp --> reset password
                    // e.g. https://www.example.com/wp-login.php?action=resetpass --> reset password
                    // e.g. https://www.example.com/wp-login.php?checkemail=confirm --> reset password
                    // e.g. https://www.example.com/wp-login.php?checkemail=registered --> register account
                    // Note: interim-login=1 without the custom login slug is no longer allowed; core's auth-check
                    // popup builds its iframe src from wp_login_url(), which already carries the custom login slug.
                    // Do nothing.. proceed...
                } elseif ( in_array( $login_action, array('lostpassword', 'retrievepassword', 'register'), true ) ) {
                    // When resetting password or registering an account
                    if ( isset( $_POST['user_login'] ) ) {
                        // phpcs:ignore WordPress.Security.NonceVerification.Missing
                        $http_referrer = ( isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_url( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '' );
                        $has_slug_in_url = '' !== $custom_login_slug && false !== strpos( $url_input, $custom_login_slug );
                        $has_slug_in_ref = '' !== $custom_login_slug && '' !== $http_referrer && $this->is_same_site_referer( $http_referrer ) && false !== strpos( $http_referrer, $custom_login_slug );
                        $is_allowed_origin = '' !== $http_referrer && $this->is_same_site_referer( $http_referrer ) && $this->is_allowed_frontend_login_form( $http_referrer );
                        if ( !$has_slug_in_url && !$has_slug_in_ref && !$this->has_valid_login_action_nonce() && !$is_allowed_origin ) {
                            wp_safe_redirect( home_url( $redirect_slug . '/' ), 302 );
                            exit;
                        }
                    } else {
                        // When landing on the password reset or registration form
                        // ...and custom login slug is not in the URL
                        if ( false === strpos( $url_input, $custom_login_slug ) ) {
                            // Redirect to /not_found/
                            wp_safe_redirect( home_url( $redirect_slug . '/' ), 302 );
                            exit;
                        }
                        // or, custom login slug is in the url
                        // e.g. https://www.example.com/wp-login.php?action=lostpassword&customloginslug
                        // e.g. https://www.example.com/wp-login.php?action=register&customloginslug
                        // Do nothing... allow reset password or registration
                    }
                } elseif ( 'validate_2fa' === $login_action && has_action( 'login_form_validate_2fa' ) && (false !== strpos( $url_input, $custom_login_slug ) || !empty( $_REQUEST['wp-auth-id'] ) && !empty( $_REQUEST['wp-auth-nonce'] )) ) {
                    // When performing two-factor authentication with an active 2FA handler and challenge token.
                    // Do nothing. Do not redirect. Allow login.
                } elseif ( false === strpos( $url_input, $custom_login_slug ) ) {
                    // When landing on the login form /wp-login.php
                    // ...and custom login slug is not in the URL
                    // Redirect to /not_found/
                    wp_safe_redirect( home_url( $redirect_slug . '/' ), 302 );
                    exit;
                } elseif ( false !== strpos( $url_input, $custom_login_slug ) ) {
                    // When landing on the login form /wp-login.php
                    // ...and custom login slug is in the URL
                    // e.g. https://www.example.com/wp-login.php?customloginslug&redirect=false
                    // Do nothing. Do not redirect. Allow login.
                } else {
                }
            } else {
            }
        } else {
        }
    }

    /**
     * Redirect to custom login URL on failed login
     *
     * @link https://plugins.trac.wordpress.org/browser/admin-login-url-change/trunk/admin-login-url-change.php#L148
     * @since 1.4.0
     *
     * @param string         $username Username or email (WordPress 4.5+).
     * @param \WP_Error|null $error    Authentication error (WordPress 5.4+).
     */
    public function redirect_to_custom_login_url_on_login_fail( $username = '', $error = null ) {
        global $asenha_limit_login;
        $options = get_option( ASENHA_SLUG_U );
        $custom_login_slug = $options['custom_login_slug'];
        if ( isset( $asenha_limit_login ) && is_array( $asenha_limit_login ) && $asenha_limit_login['within_lockout_period'] ) {
            // Do nothing. This prevents redirection loop.
        } else {
            $should_redirect = true;
            // Prevent redirection to wp-login.php if the login process is initiated by a custom login form, e.g. WooCommerce, JetFormBuilder
            // i.e. the POST request will not contain WP login process defaults as follows
            if ( !isset( $_POST['log'] ) && !isset( $_POST['pwd'] ) && !isset( $_POST['wp-submit'] ) && !isset( $_POST['testcookie'] ) ) {
                $should_redirect = false;
            }
            if ( $should_redirect ) {
                $request_uri = ( isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '' );
                $http_referrer = ( isset( $_SERVER['HTTP_REFERER'] ) ? sanitize_url( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '' );
                $has_custom_slug = '' !== $custom_login_slug && (false !== strpos( $request_uri, $custom_login_slug ) || false !== strpos( $http_referrer, $custom_login_slug ));
                $is_frontend_login_form = !$has_custom_slug && $this->is_allowed_frontend_login_form( $http_referrer );
                if ( !$has_custom_slug && !$is_frontend_login_form ) {
                    $redirect_slug = 'not_found';
                    wp_safe_redirect( home_url( $redirect_slug . '/' ), 302 );
                    exit;
                }
                if ( $is_frontend_login_form ) {
                    // Clear the pending Disable User Account flag, as the redirect below does not use it.
                    Disable_User_Account::consume_pending_disabled_login_redirect_user_id();
                    // Send the visitor back to the page with the login form, so the custom login slug stays hidden.
                    wp_safe_redirect( $this->get_frontend_login_failed_url( $http_referrer ), 302 );
                    exit;
                }
                $is_disabled_account = false;
                if ( is_wp_error( $error ) && in_array( Disable_User_Account::ERROR_CODE, $error->get_error_codes(), true ) ) {
                    $is_disabled_account = true;
                    Disable_User_Account::consume_pending_disabled_login_redirect_user_id();
                } else {
                    $pending_disabled_id = Disable_User_Account::consume_pending_disabled_login_redirect_user_id();
                    if ( null !== $pending_disabled_id ) {
                        $is_disabled_account = true;
                    }
                }
                if ( $is_disabled_account ) {
                    // Preserve Disable User Account message (not the generic failed_login copy).
                    $login_url = site_url( 'wp-login.php?' . $custom_login_slug . '&redirect=false&asenha_account_disabled=1' );
                } else {
                    // Append 'failed_login=true' so we can output custom error message above the login form
                    $login_url = site_url( 'wp-login.php?' . $custom_login_slug . '&redirect=false&failed_login=true' );
                }
                wp_safe_redirect( $this->append_preserved_login_redirect_args( $login_url ) );
                exit;
            }
        }
    }

    /**
     * Add login error message on top of the login form. 
     * Only shown if there's a failed_login URL parameter, and Limit Login Attempts module is not enabled. 
     * If LLA module is enabled, the same custom login error message is handled there.
     *
     * @since 6.9.1
     */
    public function add_failed_login_message( $message ) {
        global $asenha_limit_login;
        $asenha_account_disabled = ( isset( $_REQUEST['asenha_account_disabled'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['asenha_account_disabled'] ) ) : '' );
        if ( '1' === $asenha_account_disabled ) {
            $message = '<div id="login_error" class="notice notice-error"><b>' . esc_html__( 'Error:', 'admin-site-enhancements' ) . '</b> ' . esc_html__( 'Your account has been disabled.', 'admin-site-enhancements' ) . '</div>';
            return $message;
        }
        if ( isset( $_REQUEST['failed_login'] ) && $_REQUEST['failed_login'] == 'true' ) {
            if ( is_null( $asenha_limit_login ) ) {
                $message = '<div id="login_error" class="notice notice-error"><b>' . __( 'Error:', 'admin-site-enhancements' ) . '</b> ' . __( 'Invalid username/email or incorrect password.', 'admin-site-enhancements' ) . '</div>';
            }
        }
        return $message;
    }

    /**
     * Redirect to custom login URL on successful logout
     *
     * @link https://plugins.trac.wordpress.org/browser/admin-login-url-change/trunk/admin-login-url-change.php#L148
     * @since 1.4.0
     */
    public function redirect_to_custom_login_url_on_logout_success() {
        $options = get_option( ASENHA_SLUG_U );
        $custom_login_slug = $options['custom_login_slug'];
        // Redirect to the login URL with custom login slug in it
        wp_safe_redirect( home_url( 'wp-login.php?' . $custom_login_slug . '&redirect=false' ) );
        exit;
    }

    /**
     * Customize logout URL by adding the custom login slug to it
     * 
     * @since 7.0.2.3
     */
    public function customize_logout_url( $logout_url, $redirect ) {
        $options = get_option( ASENHA_SLUG_U );
        $custom_login_slug = $options['custom_login_slug'];
        if ( !empty( $redirect ) ) {
            $logout_url = add_query_arg( 'redirect_to', urlencode( $redirect ), $logout_url );
        }
        $logout_url .= '&' . $custom_login_slug;
        return $logout_url;
    }

}
