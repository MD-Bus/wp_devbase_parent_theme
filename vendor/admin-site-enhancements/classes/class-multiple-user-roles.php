<?php

namespace ASENHA\Classes;

/**
 * Class for Multiple User Roles module
 *
 * @since 6.9.5
 */
class Multiple_User_Roles {

    /**
     * Whether the current user holds every granted capability of a role.
     *
     * Prevents non-administrator users with `promote_users` from self-assigning
     * (or assigning to another user) roles whose capabilities exceed their own.
     *
     * @since 9.5.2
     *
     * @param array    $role_info    Role definition from get_editable_roles().
     * @param \WP_User $current_user Current user object.
     * @return bool
     */
    private function current_user_holds_role_capabilities( $role_info, $current_user ) {
        if ( is_multisite() ) {
            if ( is_super_admin() ) {
                return true;
            }
        } elseif ( $current_user instanceof \WP_User && in_array( 'administrator', (array) $current_user->roles, true ) ) {
            // Single-site Administrators are the top-level accounts and can assign any editable role,
            // including roles carrying capabilities the Administrator role itself lacks
            // (e.g. LMS or membership plugin roles). Delegated roles stay restricted below.
            return true;
        }

        if ( ! is_array( $role_info ) || empty( $role_info['capabilities'] ) || ! is_array( $role_info['capabilities'] ) ) {
            return true;
        }

        $actor_caps = is_array( $current_user->allcaps ) ? $current_user->allcaps : array();

        foreach ( $role_info['capabilities'] as $cap => $granted ) {
            if ( ! $granted ) {
                continue;
            }

            if ( empty( $actor_caps[ $cap ] ) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the current user can manage multiple roles for the given screen/target.
     *
     * Uses the per-target `promote_user` and `edit_user` meta capabilities so
     * map_meta_cap protections (e.g. Multisite Super Admin or role-hierarchy plugins)
     * are enforced, and requires `is_admin()` + `create_users` during user creation.
     *
     * @since 9.5.2
     *
     * @param int|null $target_user_id Target user ID, or null on user_new_form.
     * @param bool     $is_creating    True on user_new_form / user_register.
     * @return bool
     */
    private function can_manage_roles_for_target( $target_user_id = null, $is_creating = false ) {
        if ( is_network_admin() ) {
            return false;
        }

        if ( $is_creating ) {
            if ( ! is_admin() || ! current_user_can( 'create_users' ) ) {
                return false;
            }

            if ( null !== $target_user_id && (int) $target_user_id > 0 ) {
                return current_user_can( 'promote_user', (int) $target_user_id );
            }

            return current_user_can( 'promote_users' );
        }

        $target_user_id = (int) $target_user_id;

        if ( $target_user_id <= 0 ) {
            return false;
        }

        return current_user_can( 'promote_user', $target_user_id ) && current_user_can( 'edit_user', $target_user_id );
    }

    /**
     * Add UI to enable multiple user roles selection
     *
     * @since 4.8.0
     */
    public function add_multiple_roles_ui( $user ) {
        if ( is_network_admin() ) {
            return;
        }

        $is_creating    = ! ( $user instanceof \WP_User );
        $target_user_id = $is_creating ? null : (int) $user->ID;

        if ( ! $this->can_manage_roles_for_target( $target_user_id, $is_creating ) ) {
            return;
        }

        // Get user roles that the current user is allowed to edit
        $roles        = get_editable_roles();
        $current_user = wp_get_current_user();

        // Get the roles of the user being shown / edited / created
        if ( ! $is_creating && ! empty( $user->roles ) ) {
            $user_roles = array_intersect( array_values( (array) $user->roles ), array_keys( $roles ) );
        } else {
            $user_roles = array();
        }

        $is_self = (
            ! $is_creating
            && is_object( $current_user )
            && isset( $current_user->ID )
            && (int) $user->ID === (int) $current_user->ID
        );
        $user_is_administrator = ! $is_creating && in_array( 'administrator', (array) $user->roles, true );

        ?>
        <div class="asenha-roles-temporary-container">
            <table class="form-table">
                <tr class="asenha-multiple-roles-row">
                    <th>
                        <label><?php esc_html_e( 'Roles', 'admin-site-enhancements' ); ?></label>
                    </th>
                    <td>
                        <?php
                        foreach ( $roles as $role_slug => $role_info ) {
                            $has_role = in_array( $role_slug, $user_roles, true );

                            // Do not expose roles whose capabilities exceed the current user's own
                            // unless the target user already holds that role.
                            if ( ! $has_role && ! $this->current_user_holds_role_capabilities( $role_info, $current_user ) ) {
                                continue;
                            }

                            $checkbox_id            = $role_slug . '_role';
                            $role_name              = translate_user_role( $role_info['name'] );
                            $is_disabled            = false;
                            $lock_own_administrator = false;

                            // On own profile: lock Administrator checkbox. Only emit a hidden retain field when
                            // the user already has administrator — never force-grant it to non-admins.
                            if ( 'administrator' === $role_slug && $is_self ) {
                                $is_disabled = true;
                                if ( $user_is_administrator ) {
                                    $lock_own_administrator = true;
                                }
                            }

                            // Output roles checkboxes
                            ?>
                            <label for="<?php echo esc_attr( $checkbox_id ); ?>"><input type="checkbox" id="<?php echo esc_attr( $checkbox_id ); ?>" value="<?php echo esc_attr( $role_slug ); ?>" name="asenha_assigned_roles[]" <?php checked( $has_role ); ?> <?php disabled( $is_disabled ); ?>/> <?php echo esc_html( $role_name ); ?></label><br />
                            <?php
                            if ( $lock_own_administrator ) {
                                ?>
                                <input type="hidden" name="asenha_assigned_roles[]" value="administrator" />
                                <?php
                            }
                        }

                        wp_nonce_field( 'asenha_set_multiple_roles', 'asenha_multiple_roles_nonce' );
                        ?>
                    </td>
                </tr>
            </table>
        </div>
        <?php
    }

    /**
     * Save changes in roles assignment
     *
     * @since 4.8.0
     */
    public function save_roles_assignment( $user_id ) {
        if ( is_network_admin() ) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified immediately below.
        if ( ! isset( $_POST['asenha_multiple_roles_nonce'] ) || ! is_string( $_POST['asenha_multiple_roles_nonce'] ) ) {
            return;
        }

        $nonce = sanitize_text_field( wp_unslash( $_POST['asenha_multiple_roles_nonce'] ) );

        if ( ! wp_verify_nonce( $nonce, 'asenha_set_multiple_roles' ) ) {
            return;
        }

        $user_id     = (int) $user_id;
        $is_creating = ( 'user_register' === current_action() );

        if ( ! $this->can_manage_roles_for_target( $user_id, $is_creating ) ) {
            return;
        }

        // Get user roles that the current user is allowed to edit
        $roles        = get_editable_roles();
        $current_user = wp_get_current_user();

        // Get the roles of the user being shown / edited / created
        $user = get_user_by( 'id', $user_id ); // WP_User object

        if ( ! $user ) {
            return;
        }

        $user_roles = array_intersect( array_values( (array) $user->roles ), array_keys( $roles ) ); // Current/existing roles

        $assigned_roles = array();

        if ( isset( $_POST['asenha_assigned_roles'] ) && is_array( $_POST['asenha_assigned_roles'] ) ) {
            $assigned_roles = array_map( 'sanitize_text_field', wp_unslash( $_POST['asenha_assigned_roles'] ) );
        }

        // Make sure only valid editable roles are processed
        $assigned_roles = array_values( array_unique( array_intersect( $assigned_roles, array_keys( $roles ) ) ) );

        // Prevent privilege escalation: do not allow adding any role whose granted capabilities
        // exceed the current user's own capabilities (covers both self-edit and other-user edits).
        $filtered_roles = array();
        foreach ( $assigned_roles as $role_slug ) {
            if ( in_array( $role_slug, $user_roles, true ) ) {
                $filtered_roles[] = $role_slug;
                continue;
            }

            if ( isset( $roles[ $role_slug ] ) && $this->current_user_holds_role_capabilities( $roles[ $role_slug ], $current_user ) ) {
                $filtered_roles[] = $role_slug;
            }
        }
        $assigned_roles = $filtered_roles;

        // Self-edit safeguards: retain administrator only if already held, never allow self-granting
        // administrator, and prevent removing the user's own last promote_users role.
        $is_self               = ( (int) $user->ID === (int) $current_user->ID );
        $user_is_administrator = in_array( 'administrator', (array) $user->roles, true );

        if ( $is_self ) {
            if ( $user_is_administrator ) {
                $assigned_roles[] = 'administrator';
                $assigned_roles   = array_values( array_unique( $assigned_roles ) );
            } else {
                $assigned_roles = array_values( array_diff( $assigned_roles, array( 'administrator' ) ) );
            }

            // Ensure a self-editing user who holds promote_users via editable roles cannot strip all of them.
            $existing_promote_roles = array();
            foreach ( $user_roles as $existing_role_slug ) {
                if ( ! empty( $roles[ $existing_role_slug ]['capabilities']['promote_users'] ) ) {
                    $existing_promote_roles[] = $existing_role_slug;
                }
            }

            if ( ! empty( $existing_promote_roles ) ) {
                $still_has_promote = false;
                foreach ( $assigned_roles as $assigned_role_slug ) {
                    if ( ! empty( $roles[ $assigned_role_slug ]['capabilities']['promote_users'] ) ) {
                        $still_has_promote = true;
                        break;
                    }
                }

                if ( ! $still_has_promote ) {
                    $assigned_roles[] = $existing_promote_roles[0];
                    $assigned_roles   = array_values( array_unique( $assigned_roles ) );
                }
            }
        }

        // Identify and remove roles not present in the newly assigned roles
        $roles_to_remove = array_diff( $user_roles, $assigned_roles );

        if ( ! empty( $roles_to_remove ) ) {
            foreach ( $roles_to_remove as $role_to_remove ) {
                $user->remove_role( $role_to_remove );
            }
        }

        // Identify and add roles not present in the existing roles
        $roles_to_add = array_diff( $assigned_roles, $user_roles );

        if ( ! empty( $roles_to_add ) ) {
            foreach ( $roles_to_add as $role_to_add ) {
                $user->add_role( $role_to_add );
            }
        }

    }

}