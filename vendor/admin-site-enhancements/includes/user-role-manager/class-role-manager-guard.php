<?php

/**
 * User Role Manager: guard rules.
 *
 * Server-side safety rules that are enforced on every write, regardless of what
 * the browser sends: the Administrator role keeps a protected minimum, users
 * cannot grant capabilities they do not hold, core roles cannot be deleted and
 * the current user cannot lock themselves out of the role manager.
 *
 * @package ASENHA\UserRoleManager
 * @since   9.2.0
 */
namespace ASENHA\UserRoleManager;

use WP_Error;
// If this file is called directly, abort.
if ( !defined( 'WPINC' ) ) {
    die;
}
/**
 * Guard rules.
 */
class Role_Manager_Guard {
    /**
     * Capabilities the Administrator role must always keep.
     */
    const PROTECTED_ADMIN_CAPS = array(
        'manage_options',
        'list_users',
        'edit_users',
        'create_users',
        'delete_users',
        'promote_users',
        'activate_plugins'
    );

    /**
     * Slugs of roles that ship with WordPress core.
     */
    const CORE_ROLES = array(
        'administrator',
        'editor',
        'author',
        'contributor',
        'subscriber'
    );

    /**
     * Maximum length of a role slug.
     */
    const MAX_SLUG_LENGTH = 40;

    /**
     * Core meta, primitive, block, network, and internal capability names that must never be used as role slugs.
     *
     * WordPress merges a user's assigned role slugs into WP_User::$allcaps via
     * WP_User::get_role_caps(). Allowing a role slug to match a capability name
     * would implicitly grant that capability to anyone assigned the role, bypassing
     * capability grant checks.
     */
    const RESERVED_CAP_SLUGS = array(
        'do_not_allow',
        'exist',
        // Core meta capabilities (post, page, comment, meta, term, user).
        'edit_post',
        'read_post',
        'delete_post',
        'publish_post',
        'edit_page',
        'read_page',
        'delete_page',
        'edit_comment',
        'edit_post_meta',
        'delete_post_meta',
        'add_post_meta',
        'edit_comment_meta',
        'delete_comment_meta',
        'add_comment_meta',
        'edit_term_meta',
        'delete_term_meta',
        'add_term_meta',
        'edit_user_meta',
        'delete_user_meta',
        'add_user_meta',
        'edit_term',
        'delete_term',
        'assign_term',
        'manage_post_tags',
        'edit_categories',
        'edit_post_tags',
        'delete_categories',
        'delete_post_tags',
        'assign_categories',
        'assign_post_tags',
        'edit_user',
        'delete_user',
        'promote_user',
        'remove_user',
        'read_user',
        // Core primitive / admin / file / plugin / theme / language / health / privacy capabilities.
        'unfiltered_html',
        'unfiltered_upload',
        'edit_css',
        'edit_files',
        'edit_plugins',
        'edit_themes',
        'update_plugins',
        'delete_plugins',
        'install_plugins',
        'upload_plugins',
        'update_themes',
        'delete_themes',
        'install_themes',
        'upload_themes',
        'update_core',
        'install_languages',
        'update_languages',
        'activate_plugins',
        'deactivate_plugins',
        'activate_plugin',
        'deactivate_plugin',
        'resume_plugin',
        'resume_theme',
        'customize',
        'delete_site',
        'manage_links',
        'manage_options',
        'manage_privacy_options',
        'export_others_personal_data',
        'erase_others_personal_data',
        'view_site_health_checks',
        'update_php',
        'update_https',
        // Multisite network capabilities (always reserved, even on single-site installs).
        'setup_network',
        'manage_network',
        'manage_sites',
        'create_sites',
        'delete_sites',
        'manage_network_users',
        'manage_network_plugins',
        'manage_network_themes',
        'manage_network_options',
        'upgrade_network',
        // Application password and block / binding capabilities.
        'create_app_password',
        'list_app_passwords',
        'read_app_password',
        'edit_app_password',
        'delete_app_passwords',
        'delete_app_password',
        'edit_block_binding',
        'edit_blocks',
        'edit_others_blocks',
        'publish_blocks',
        'read_private_blocks',
        'delete_blocks',
        'delete_private_blocks',
        'delete_published_blocks',
        'delete_others_blocks',
        'edit_private_blocks',
        'edit_published_blocks',
        // Common role-management plugin capabilities.
        'create_roles',
        'edit_roles',
        'delete_roles',
        'list_roles',
        'manage_capabilities',
    );

    /**
     * Capability required to use the User Role Manager.
     *
     * @return string
     */
    public static function get_page_capability() {
        /**
         * Filters the capability required to use the User Role Manager page and REST API.
         *
         * @since 9.2.0
         *
         * @param string $capability Capability. Default `manage_options`.
         */
        $capability = apply_filters( 'asenha_role_manager_capability', 'manage_options' );
        return ( is_string( $capability ) && '' !== $capability ? $capability : 'manage_options' );
    }

    /**
     * Get the capabilities the Administrator role must keep.
     *
     * @return array
     */
    public static function get_protected_admin_caps() {
        /**
         * Filters the capabilities that the Administrator role must always keep.
         *
         * @since 9.2.0
         *
         * @param array $caps Capability slugs.
         */
        $caps = apply_filters( 'asenha_role_manager_protected_admin_caps', self::PROTECTED_ADMIN_CAPS );
        return array_values( array_unique( array_filter( (array) $caps, 'is_string' ) ) );
    }

    /**
     * Whether a role ships with WordPress core.
     *
     * @param string $slug Role slug.
     * @return bool
     */
    public static function is_core_role( $slug ) {
        return in_array( $slug, self::CORE_ROLES, true );
    }

    /**
     * Sanitize a role slug or capability slug.
     *
     * Only lowercase letters, digits, underscores and hyphens are allowed.
     *
     * @param mixed $raw Raw value.
     * @return string Sanitized slug. May be an empty string.
     */
    public static function sanitize_slug( $raw ) {
        if ( !is_scalar( $raw ) ) {
            return '';
        }
        return sanitize_key( (string) $raw );
    }

    /**
     * Whether a role slug is acceptable for a new role.
     *
     * @param string $slug Sanitized slug.
     * @return bool
     */
    public static function is_valid_role_slug( $slug ) {
        return 1 === preg_match( '/^[a-z][a-z0-9_-]{1,' . (self::MAX_SLUG_LENGTH - 1) . '}$/', $slug );
    }

    /**
     * Collect all known capability names that must not be used as a new role slug.
     *
     * Includes WordPress core meta/primitive/network capabilities (regardless of
     * whether Multisite is enabled), baseline role capabilities, legacy user levels,
     * all registered post type and taxonomy capabilities, capabilities present on
     * existing roles, and custom capabilities registered through this module.
     *
     * @param array $roles_data Optional role map (slug => array( name, capabilities )) to include.
     * @return array<string, true> Lowercased reserved slug lookup map.
     */
    public static function get_reserved_role_slugs( array $roles_data = array() ) {
        $reserved = array();
        foreach ( self::RESERVED_CAP_SLUGS as $cap ) {
            $reserved[strtolower( $cap )] = true;
        }
        // Legacy user levels.
        for ($level = 0; $level <= 10; $level++) {
            $reserved['level_' . $level] = true;
        }
        // All core definitions, including multisite-only capability groups regardless of is_multisite().
        $definitions = Role_Manager_Capability_Catalog::get_definitions();
        if ( isset( $definitions['groups'] ) && is_array( $definitions['groups'] ) ) {
            foreach ( $definitions['groups'] as $group ) {
                if ( empty( $group['caps'] ) || !is_array( $group['caps'] ) ) {
                    continue;
                }
                foreach ( array_keys( $group['caps'] ) as $cap ) {
                    if ( is_string( $cap ) && '' !== $cap ) {
                        $reserved[strtolower( $cap )] = true;
                    }
                }
            }
        }
        if ( isset( $definitions['essentials'] ) && is_array( $definitions['essentials'] ) ) {
            foreach ( $definitions['essentials'] as $section ) {
                if ( empty( $section['items'] ) || !is_array( $section['items'] ) ) {
                    continue;
                }
                foreach ( $section['items'] as $item ) {
                    if ( empty( $item['caps'] ) || !is_array( $item['caps'] ) ) {
                        continue;
                    }
                    foreach ( $item['caps'] as $cap ) {
                        if ( is_string( $cap ) && '' !== $cap ) {
                            $reserved[strtolower( $cap )] = true;
                        }
                    }
                }
            }
        }
        if ( isset( $definitions['sensitive'] ) && is_array( $definitions['sensitive'] ) ) {
            foreach ( $definitions['sensitive'] as $cap ) {
                if ( is_string( $cap ) && '' !== $cap ) {
                    $reserved[strtolower( $cap )] = true;
                }
            }
        }
        // Baseline core role capabilities.
        foreach ( Role_Manager_Capability_Catalog::get_baseline() as $details ) {
            if ( empty( $details['caps'] ) || !is_array( $details['caps'] ) ) {
                continue;
            }
            foreach ( $details['caps'] as $cap ) {
                if ( is_string( $cap ) && '' !== $cap ) {
                    $reserved[strtolower( $cap )] = true;
                }
            }
        }
        // Protected admin caps and configured URM access capability.
        foreach ( self::get_protected_admin_caps() as $cap ) {
            if ( is_string( $cap ) && '' !== $cap ) {
                $reserved[strtolower( $cap )] = true;
            }
        }
        $page_cap = self::get_page_capability();
        if ( '' !== $page_cap ) {
            $reserved[strtolower( $page_cap )] = true;
        }
        // All registered post types (including internal / non-UI types).
        foreach ( get_post_types( array(), 'objects' ) as $post_type ) {
            if ( empty( $post_type->cap ) || !is_object( $post_type->cap ) ) {
                continue;
            }
            foreach ( get_object_vars( $post_type->cap ) as $cap ) {
                if ( is_string( $cap ) && '' !== $cap ) {
                    $reserved[strtolower( $cap )] = true;
                }
            }
        }
        // Dynamic CPT meta capabilities registered in WordPress core.
        global $post_type_meta_caps;
        if ( is_array( $post_type_meta_caps ) ) {
            foreach ( $post_type_meta_caps as $meta_cap => $primitive_cap ) {
                if ( is_string( $meta_cap ) && '' !== $meta_cap ) {
                    $reserved[strtolower( $meta_cap )] = true;
                }
                if ( is_string( $primitive_cap ) && '' !== $primitive_cap ) {
                    $reserved[strtolower( $primitive_cap )] = true;
                }
            }
        }
        // All registered taxonomies (including internal / non-UI taxonomies).
        foreach ( get_taxonomies( array(), 'objects' ) as $taxonomy ) {
            if ( empty( $taxonomy->cap ) || !is_object( $taxonomy->cap ) ) {
                continue;
            }
            foreach ( get_object_vars( $taxonomy->cap ) as $cap ) {
                if ( is_string( $cap ) && '' !== $cap ) {
                    $reserved[strtolower( $cap )] = true;
                }
            }
        }
        // All capabilities currently stored on any existing role.
        $wp_roles = wp_roles();
        if ( $wp_roles && is_array( $wp_roles->roles ) ) {
            foreach ( $wp_roles->roles as $role ) {
                if ( empty( $role['capabilities'] ) || !is_array( $role['capabilities'] ) ) {
                    continue;
                }
                foreach ( array_keys( $role['capabilities'] ) as $cap ) {
                    if ( is_string( $cap ) && '' !== $cap ) {
                        $reserved[strtolower( $cap )] = true;
                    }
                }
            }
        }
        // Any capabilities present in the pending roles map being committed.
        foreach ( $roles_data as $role ) {
            if ( empty( $role['capabilities'] ) || !is_array( $role['capabilities'] ) ) {
                continue;
            }
            foreach ( array_keys( $role['capabilities'] ) as $cap ) {
                if ( is_string( $cap ) && '' !== $cap ) {
                    $reserved[strtolower( $cap )] = true;
                }
            }
        }
        // Custom capabilities registered through User Role Manager.
        foreach ( array_keys( Role_Manager_Storage::get_custom_caps() ) as $cap ) {
            if ( is_string( $cap ) && '' !== $cap ) {
                $reserved[strtolower( $cap )] = true;
            }
        }
        /**
         * Filters the list of capability slugs that cannot be used as new role slugs.
         *
         * @since 9.5.2
         *
         * @param string[] $reserved_slugs Reserved capability slugs.
         */
        $filtered = apply_filters( 'asenha_role_manager_reserved_role_slugs', array_keys( $reserved ) );
        $result = array();
        foreach ( (array) $filtered as $cap ) {
            if ( is_string( $cap ) && '' !== $cap ) {
                $result[strtolower( $cap )] = true;
            }
        }
        return $result;
    }

    /**
     * Whether a candidate role slug collides with a known capability name.
     *
     * @param string $slug       Sanitized role slug.
     * @param array  $roles_data Optional pending role map to check against.
     * @return bool
     */
    public static function is_reserved_role_slug( $slug, array $roles_data = array() ) {
        if ( !is_string( $slug ) || '' === $slug ) {
            return false;
        }
        $reserved = self::get_reserved_role_slugs( $roles_data );
        return isset( $reserved[strtolower( $slug )] );
    }

    /**
     * Validate that a new role slug does not collide with any capability name.
     *
     * @param string $slug       Sanitized role slug.
     * @param array  $roles_data Optional pending role map to check against.
     * @return true|WP_Error
     */
    public static function check_new_role_slug( $slug, array $roles_data = array() ) {
        if ( self::is_reserved_role_slug( $slug, $roles_data ) ) {
            return new WP_Error('asenha_role_manager_reserved_slug', sprintf( 
                /* translators: %s is a role slug that matches a capability name */
                __( 'The role slug "%s" matches a WordPress capability name and cannot be used for a role.', 'admin-site-enhancements' ),
                $slug
             ), array(
                'status' => 400,
            ));
        }
        return true;
    }

    /**
     * Whether a capability slug is acceptable for a new capability.
     *
     * @param string $cap Sanitized slug.
     * @return bool
     */
    public static function is_valid_cap_slug( $cap ) {
        return 1 === preg_match( '/^[a-z][a-z0-9_-]{1,59}$/', $cap );
    }

    /**
     * Get the merged capabilities a user would have from the given roles.
     *
     * Mirrors WP_User::get_role_caps(): later roles override earlier ones and
     * capabilities stored on the user override role capabilities.
     *
     * @param \WP_User $user       User.
     * @param array    $roles_data Role slug => array( name, capabilities ) to use in place of the stored roles.
     * @return array Capability => bool.
     */
    public static function get_effective_caps( $user, array $roles_data ) {
        $all_caps = array();
        foreach ( (array) $user->roles as $role_slug ) {
            if ( isset( $roles_data[$role_slug]['capabilities'] ) ) {
                $all_caps = array_merge( $all_caps, (array) $roles_data[$role_slug]['capabilities'] );
            }
        }
        // Capabilities stored directly on the user (meta `wp_capabilities`) include role flags; they override role caps.
        return array_merge( $all_caps, (array) $user->caps );
    }

    /**
     * Whether the current user is a Multisite Network Super Admin.
     *
     * On single-site installs WordPress's is_super_admin() simply checks `delete_users`,
     * which would let a restricted custom role holding `delete_users` bypass both
     * anti-escalation and self-lockout checks. Only true Multisite Super Admins
     * bypass role capability resolution in WP_User::has_cap().
     *
     * @since 9.5.2
     *
     * @return bool
     */
    public static function is_network_super_admin() {
        return is_multisite() && is_super_admin();
    }

    /**
     * Whether the current user may grant capabilities they do not hold themselves.
     *
     * True for Multisite Network Super Admins, and for users with the Administrator
     * role on a single site. An Administrator is the top-level account there and has
     * to be able to add new custom capabilities (which no one holds yet), grant
     * post type or third-party capabilities, and restore capabilities removed from
     * the Administrator role.
     *
     * The role is checked, not `delete_users` or `manage_options`: a delegated custom
     * role holding those capabilities stays restricted to granting what it holds.
     * On Multisite, site Administrators stay restricted too.
     *
     * @since 9.5.2
     *
     * @return bool
     */
    public static function can_bypass_grant_checks() {
        if ( self::is_network_super_admin() ) {
            return true;
        }
        if ( is_multisite() ) {
            return false;
        }
        $user = wp_get_current_user();
        return $user instanceof \WP_User && $user->exists() && in_array( 'administrator', (array) $user->roles, true );
    }

    /**
     * Validate the final capability set of a role before it is written.
     *
     * @param string $slug         Role slug.
     * @param array  $before_caps  Capability => bool before the change. Empty for new roles.
     * @param array  $after_caps   Capability => bool after the change.
     * @return true|WP_Error
     */
    public static function check_role_caps( $slug, array $before_caps, array $after_caps ) {
        // The Administrator role keeps its protected minimum.
        if ( 'administrator' === $slug ) {
            foreach ( self::get_protected_admin_caps() as $protected_cap ) {
                if ( empty( $after_caps[$protected_cap] ) ) {
                    return new WP_Error('asenha_role_manager_protected_cap', sprintf( 
                        /* translators: %s is a capability slug, e.g. manage_options */
                        __( 'The Administrator role must keep the "%s" capability.', 'admin-site-enhancements' ),
                        $protected_cap
                     ), array(
                        'status' => 400,
                    ));
                }
            }
        }
        // A user cannot grant capabilities they do not hold (Multisite network super admins and
        // single-site Administrators are exempt, see can_bypass_grant_checks()).
        if ( !self::can_bypass_grant_checks() ) {
            foreach ( $after_caps as $cap => $granted ) {
                if ( !$granted ) {
                    continue;
                }
                if ( !empty( $before_caps[$cap] ) ) {
                    continue;
                    // Already granted before this change.
                }
                if ( !current_user_can( $cap ) ) {
                    return new WP_Error('asenha_role_manager_cannot_grant', sprintf( 
                        /* translators: %s is a capability slug, e.g. install_plugins */
                        __( 'You cannot grant the "%s" capability because your own account does not have it.', 'admin-site-enhancements' ),
                        $cap
                     ), array(
                        'status' => 403,
                    ));
                }
            }
        }
        return true;
    }

    /**
     * Make sure the current user still has access to the role manager after roles are changed.
     *
     * @param array $roles_after Role slug => array( name, capabilities ) as it would be stored after the change.
     * @return true|WP_Error
     */
    public static function check_current_user_access( array $roles_after ) {
        if ( self::is_network_super_admin() ) {
            return true;
        }
        $user = wp_get_current_user();
        if ( !$user || !$user->exists() ) {
            return new WP_Error('asenha_role_manager_no_user', __( 'You must be logged in.', 'admin-site-enhancements' ), array(
                'status' => 401,
            ));
        }
        $effective = self::get_effective_caps( $user, $roles_after );
        $required = self::get_page_capability();
        if ( empty( $effective[$required] ) ) {
            return new WP_Error('asenha_role_manager_lockout', __( 'This change would remove your own access to the User Role Manager, so it was not saved.', 'admin-site-enhancements' ), array(
                'status' => 400,
            ));
        }
        return true;
    }

    /**
     * Whether a role is too privileged to be assigned automatically as WordPress's `default_role`.
     *
     * Blocks `administrator` and any custom role granting administrative capabilities
     * so deleting a custom default role cannot silently open new-user registration to
     * privileged accounts.
     *
     * @since 9.5.2
     *
     * @param string $slug Role slug.
     * @return bool
     */
    public static function is_privileged_default_role( $slug ) {
        if ( 'administrator' === $slug ) {
            return true;
        }
        $roles = wp_roles();
        if ( !$roles || !isset( $roles->roles[$slug]['capabilities'] ) || !is_array( $roles->roles[$slug]['capabilities'] ) ) {
            return false;
        }
        $privileged_caps = array_unique( array_merge( self::get_protected_admin_caps(), array(
            'install_plugins',
            'update_plugins',
            'delete_plugins',
            'edit_plugins',
            'install_themes',
            'update_themes',
            'delete_themes',
            'edit_themes',
            'switch_themes',
            'update_core',
            'unfiltered_html',
            'manage_network',
            'manage_network_options',
            'manage_network_users',
            'manage_network_plugins',
            'manage_network_themes'
        ) ) );
        $caps = $roles->roles[$slug]['capabilities'];
        foreach ( $privileged_caps as $cap ) {
            if ( !empty( $caps[$cap] ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Validate the deletion of a role.
     *
     * @param string $slug        Role slug.
     * @param string $reassign_to Slug of the role users are moved to.
     * @return true|WP_Error
     */
    public static function check_delete_role( $slug, $reassign_to ) {
        if ( self::is_core_role( $slug ) ) {
            return new WP_Error('asenha_role_manager_core_role', __( 'WordPress core roles cannot be deleted. You can reset them to their defaults instead.', 'admin-site-enhancements' ), array(
                'status' => 400,
            ));
        }
        $roles = wp_roles();
        if ( !$roles->is_role( $slug ) ) {
            return new WP_Error('asenha_role_manager_unknown_role', __( 'That role does not exist.', 'admin-site-enhancements' ), array(
                'status' => 404,
            ));
        }
        $allow_any_custom = false;
        if ( !$allow_any_custom ) {
            $roles_meta = Role_Manager_Storage::get_roles_meta();
            $created = ( isset( $roles_meta[$slug]['created'] ) ? (int) $roles_meta[$slug]['created'] : 0 );
            if ( $created < 1 ) {
                return new WP_Error('asenha_role_manager_not_managed', __( 'Only roles created with User Role Manager can be deleted.', 'admin-site-enhancements' ), array(
                    'status' => 400,
                ));
            }
        }
        if ( '' === $reassign_to || $reassign_to === $slug || !$roles->is_role( $reassign_to ) ) {
            return new WP_Error('asenha_role_manager_reassign_required', __( 'Choose another existing role to move the users of this role to.', 'admin-site-enhancements' ), array(
                'status' => 400,
            ));
        }
        // Reassigning users requires promote_users and that the caller holds every capability
        // granted by the destination role (Multisite network super admins and single-site
        // Administrators are exempt, see can_bypass_grant_checks()).
        if ( !self::can_bypass_grant_checks() ) {
            if ( !current_user_can( 'promote_users' ) ) {
                return new WP_Error('asenha_role_manager_cannot_reassign', __( 'You do not have permission to reassign users to another role.', 'admin-site-enhancements' ), array(
                    'status' => 403,
                ));
            }
            $reassign_caps = ( isset( $roles->roles[$reassign_to]['capabilities'] ) && is_array( $roles->roles[$reassign_to]['capabilities'] ) ? $roles->roles[$reassign_to]['capabilities'] : array() );
            foreach ( $reassign_caps as $cap => $granted ) {
                if ( !$granted ) {
                    continue;
                }
                if ( !current_user_can( $cap ) ) {
                    return new WP_Error('asenha_role_manager_cannot_reassign_role', sprintf( 
                        /* translators: %s is a capability slug, e.g. activate_plugins */
                        __( 'You cannot move users to that role because it grants the "%s" capability, which your own account does not have.', 'admin-site-enhancements' ),
                        $cap
                     ), array(
                        'status' => 403,
                    ));
                }
            }
        }
        return true;
    }

}
