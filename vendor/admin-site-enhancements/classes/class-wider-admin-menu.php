<?php

namespace ASENHA\Classes;

/**
 * Class for Wider Admin Menu module
 *
 * @since 6.9.5
 */
class Wider_Admin_Menu {

    /**
     * Allowed CSS width values for the custom admin menu width.
     *
     * @since 9.5.2
     *
     * @var string[]
     */
    const ALLOWED_WIDTHS = array( '180px', '200px', '220px', '240px', '260px', '280px', '300px' );

    /**
     * Default CSS width value when none or an invalid value is stored.
     *
     * @since 9.5.2
     *
     * @var string
     */
    const DEFAULT_WIDTH = '200px';

    /**
     * Strictly validate an admin_menu_width value against the fixed allowlist.
     *
     * Accepts legacy unitless numeric defaults (e.g. 200 -> '200px') only when
     * the normalized value matches ALLOWED_WIDTHS; all other values fall back
     * to DEFAULT_WIDTH to prevent CSS injection.
     *
     * @since 9.5.2
     *
     * @param mixed $value Raw admin_menu_width value.
     * @return string Validated width string from ALLOWED_WIDTHS.
     */
    public static function sanitize_admin_menu_width( $value ) {
        if ( is_int( $value ) ) {
            $value = (string) $value . 'px';
        } elseif ( is_string( $value ) ) {
            $value = trim( $value );
            if ( ctype_digit( $value ) ) {
                $value .= 'px';
            }
        } else {
            return self::DEFAULT_WIDTH;
        }

        if ( in_array( $value, self::ALLOWED_WIDTHS, true ) ) {
            return $value;
        }

        return self::DEFAULT_WIDTH;
    }

    /**
     * Set custom admin menu width
     *
     * @since 5.2.0
     */
    public function set_custom_menu_width() {

        $options      = get_option( ASENHA_SLUG_U, array() );
        $raw_width    = ( is_array( $options ) && isset( $options['admin_menu_width'] ) ) ? $options['admin_menu_width'] : self::DEFAULT_WIDTH;
        $custom_width = self::sanitize_admin_menu_width( $raw_width );

        $wp_version = get_bloginfo( 'version' );
        if ( version_compare( $wp_version, '5', '>' ) ) {
            require_once ASENHA_PATH . 'includes/admin-menu-width/wp-v5-greater.php';
        } elseif ( version_compare( $wp_version, '4', '>=' ) ) {
            require_once ASENHA_PATH . 'includes/admin-menu-width/wp-v4-greater.php';
        }

    }

}