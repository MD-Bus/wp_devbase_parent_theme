<?php

namespace ASENHA\Classes;

use WP_Error;
/**
 * Class for Disable REST API module
 *
 * @since 6.9.5
 */
class Disable_REST_API {
    /**
     * REST API access gate (runs after core authentication handlers).
     *
     * Role checks use the logged-in auth cookie when core has cleared the current user
     * for requests without an X-WP-Nonce (see rest_cookie_check_errors at priority 100).
     *
     * @since 2.9.0
     *
     * @param WP_Error|null|true $errors Prior filter value from rest_authentication_errors.
     * @return WP_Error|null|true
     */
    public function disable_rest_api( $errors ) {
        // Respect prior filter callbacks — e.g. core incorrect_password or rest_cookie_invalid_nonce.
        if ( is_wp_error( $errors ) ) {
            return $errors;
        }
        $allow_rest_api_access = false;
        // Get the REST API route being requested, e.g. wp/v2/posts | altcha/v1/challenge (without leading/trailing slashes).
        // Ref: https://developer.wordpress.org/reference/hooks/rest_authentication_errors/#comment-6463
        $route = '';
        if ( isset( $GLOBALS['wp'] ) && is_object( $GLOBALS['wp'] ) && isset( $GLOBALS['wp']->query_vars['rest_route'] ) && is_string( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
            $route = trim( $GLOBALS['wp']->query_vars['rest_route'], '/' );
        }
        // The User Role Manager REST namespace is always reachable while the module is enabled.
        // Its routes enforce capability, nonce and same-origin checks themselves.
        $common_methods = new Common_Methods();
        $is_user_role_manager_route = $common_methods->is_user_role_manager_rest_request();
        if ( '' === $route ) {
            // This is when visiting /wp-json root
            $allow_rest_api_access = false;
        } elseif ( $is_user_role_manager_route || $this->route_matches_prefix( $route, 'altcha/v1' ) && $this->is_altcha_rest_exemption_active() || $this->route_matches_prefix( $route, 'two-factor/1.0' ) && $this->is_two_factor_rest_exemption_active() || ($this->route_matches_prefix( $route, 'novamira/v1/oauth' ) || $this->route_matches_prefix( $route, 'mcp/novamira-oauth' ) || $this->route_matches_prefix( $route, 'mcp/novamira' )) && $this->is_plugin_active_anywhere( 'novamira/' ) || $common_methods->is_mcp_toolkit_auth_request() || $this->is_mcp_toolkit_memory_rest_route( $route ) || $this->route_matches_prefix( $route, 'contact-form-7' ) && $this->is_plugin_active_anywhere( 'contact-form-7/wp-contact-form-7.php' ) || $this->route_matches_prefix( $route, 'tribe' ) && $this->is_plugin_active_anywhere( 'the-events-calendar/the-events-calendar.php' ) ) {
            $allow_rest_api_access = true;
        } else {
        }
        $user = $this->get_user_for_rest_access_check();
        if ( $user->exists() ) {
            $allow_rest_api_access = true;
        }
        if ( !$allow_rest_api_access ) {
            return new WP_Error('rest_api_authentication_required', __( 'The REST API has been restricted to authenticated users.', 'admin-site-enhancements' ), array(
                'status' => rest_authorization_required_code(),
            ));
        }
        // Allow path: pass through unchanged so core's `true` is preserved.
        return $errors;
    }

    /**
     * Whether a normalized REST route equals a prefix or continues with a slash.
     *
     * Prevents unanchored substring bypasses (e.g. wp/v2/posts/altcha/v1) and
     * sibling-prefix collisions (e.g. mcp/novamira-oauth-extra).
     *
     * @since 9.5.2
     *
     * @param string $route  REST route without leading or trailing slash.
     * @param string $prefix Allowed route prefix without leading or trailing slash.
     * @return bool
     */
    private function route_matches_prefix( $route, $prefix ) {
        $route = trim( (string) $route, '/' );
        $prefix = trim( (string) $prefix, '/' );
        if ( '' === $route || '' === $prefix ) {
            return false;
        }
        return $route === $prefix || 0 === strpos( $route, $prefix . '/' );
    }

    /**
     * Get active plugin basenames across the current site and Multisite network.
     *
     * @since 9.5.2
     *
     * @return string[]
     */
    private function get_active_plugin_basenames() {
        $active_plugins = get_option( 'active_plugins', array() );
        if ( !is_array( $active_plugins ) ) {
            $active_plugins = array();
        }
        if ( is_multisite() ) {
            $sitewide_plugins = get_site_option( 'active_sitewide_plugins', array() );
            if ( is_array( $sitewide_plugins ) ) {
                $active_plugins = array_merge( $active_plugins, array_keys( $sitewide_plugins ) );
            }
        }
        return $active_plugins;
    }

    /**
     * Whether a plugin (by exact basename or directory prefix ending in '/') is active on this site or network-wide.
     *
     * @since 9.5.2
     *
     * @param string $plugin_or_dir Exact plugin basename (e.g. 'contact-form-7/wp-contact-form-7.php')
     *                              or directory prefix ending with '/' (e.g. 'novamira/').
     * @return bool
     */
    private function is_plugin_active_anywhere( $plugin_or_dir ) {
        $plugin_or_dir = (string) $plugin_or_dir;
        if ( '' === $plugin_or_dir ) {
            return false;
        }
        $active_plugins = $this->get_active_plugin_basenames();
        $is_dir_prefix = '/' === substr( $plugin_or_dir, -1 );
        foreach ( $active_plugins as $plugin_basename ) {
            if ( !is_string( $plugin_basename ) ) {
                continue;
            }
            if ( $is_dir_prefix ) {
                if ( 0 === strpos( $plugin_basename, $plugin_or_dir ) ) {
                    return true;
                }
            } elseif ( $plugin_basename === $plugin_or_dir ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the altcha/v1 REST exemption should be active.
     *
     * Enabled when ASE Pro CAPTCHA Protection uses ALTCHA or when a standalone
     * ALTCHA plugin is active on this site or network-wide.
     *
     * @since 9.5.2
     *
     * @return bool
     */
    private function is_altcha_rest_exemption_active() {
        return $this->is_plugin_active_anywhere( 'altcha-spam-protection/' ) || $this->is_plugin_active_anywhere( 'altcha/' ) || class_exists( 'AltchaPlugin', false );
    }

    /**
     * Whether the two-factor/1.0 REST exemption should be active.
     *
     * Enabled when ASE Pro Two-Factor Authentication is enabled or when the
     * standalone Two-Factor plugin is active on this site or network-wide.
     *
     * @since 9.5.2
     *
     * @return bool
     */
    private function is_two_factor_rest_exemption_active() {
        return $this->is_plugin_active_anywhere( 'two-factor/' ) || class_exists( 'Two_Factor_Core', false );
    }

    /**
     * Whether a REST route is in the MCP Toolkit memory namespace.
     *
     * Slash-boundary match so mcp-toolkit/v1 does not also allow mcp-toolkit/v1-extra.
     * The namespace stays reachable so each route can apply its own permission callback.
     *
     * @since 9.2.0
     *
     * @param string $route REST route without leading or trailing slash.
     * @return bool
     */
    private function is_mcp_toolkit_memory_rest_route( $route ) {
        return $this->route_matches_prefix( $route, 'mcp-toolkit/v1' );
    }

    /**
     * User to evaluate for REST role allowlist.
     *
     * rest_cookie_check_errors (priority 100) may clear the current user when no REST nonce
     * is sent, so fall back to the logged-in auth cookie for role checks at priority 200.
     *
     * @since 8.8.2
     *
     * @return \WP_User
     */
    private function get_user_for_rest_access_check() {
        $user = wp_get_current_user();
        if ( $user->exists() ) {
            return $user;
        }
        $user_id = wp_validate_auth_cookie( '', 'logged_in' );
        if ( $user_id ) {
            $user = get_userdata( $user_id );
            if ( $user instanceof \WP_User ) {
                return $user;
            }
        }
        return new \WP_User(0);
    }

}
