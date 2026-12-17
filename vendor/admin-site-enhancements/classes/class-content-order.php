<?php

namespace ASENHA\Classes;

use WP_Query;
/**
 * Class for Content Order module
 *
 * @since 6.9.5
 */
class Content_Order {
    /**
     * Whether to render featured image thumbnails on the "Order" admin page.
     *
     * Pro-only feature. Default is false to avoid rendering thumbnails for large lists.
     *
     * @var bool
     */
    private $show_featured_thumbnails = false;

    /**
     * Whether the request-scoped WPML sync_page_ordering suppression filter is active.
     *
     * @var bool
     */
    private $wpml_menu_order_sync_suppression_enabled = false;

    /**
     * Previous SitePress sync_page_ordering value to restore after suppression.
     *
     * @var mixed
     */
    private $wpml_sync_page_ordering_previous = null;

    /**
     * Post types already normalized for WPML menu_order in this request.
     *
     * @var array<string,bool>
     */
    private $normalized_wpml_menu_order_post_types = array();

    /**
     * Request-scoped cache of the settings used by orderby_menu_order(), which runs on every WP_Query.
     *
     * @var array{post_types:string[],frontend:bool}|null
     */
    private $orderby_menu_order_settings = null;

    /**
     * ACF post types that share the single ACF top-level admin menu.
     *
     * acf-field is intentionally excluded. It has no list screen, and ordering it
     * would rewrite each field's menu_order inside its field group.
     *
     * @since 9.4.1
     *
     * @return string[] Post type slugs.
     */
    private function get_acf_shared_menu_post_types() {
        return array(
            'acf-field-group',
            'acf-post-type',
            'acf-taxonomy',
            'acf-ui-options-page'
        );
    }

    /**
     * Derive the capability required to view and reorder a given post type.
     *
     * ACF shared-menu post types always require `manage_options`. All other post
     * types use their registered `edit_others_posts` capability, falling back to
     * `manage_options` when unavailable.
     *
     * @since 9.5.2
     *
     * @param string $post_type_slug Post type slug.
     * @return string Required capability slug.
     */
    private function get_required_capability_for_post_type( $post_type_slug ) {
        if ( in_array( $post_type_slug, $this->get_acf_shared_menu_post_types(), true ) ) {
            return 'manage_options';
        }
        $post_type_object = get_post_type_object( $post_type_slug );
        if ( $post_type_object && !empty( $post_type_object->cap ) && !empty( $post_type_object->cap->edit_others_posts ) && is_string( $post_type_object->cap->edit_others_posts ) ) {
            return $post_type_object->cap->edit_others_posts;
        }
        return 'manage_options';
    }

    /**
     * Whether a post type is registered, not excluded, and enabled for Content Order.
     *
     * @since 9.5.2
     *
     * @param string $post_type_slug Post type slug.
     * @return bool
     */
    private function is_post_type_orderable( $post_type_slug ) {
        if ( !is_string( $post_type_slug ) || '' === $post_type_slug || 'acf-field' === $post_type_slug ) {
            return false;
        }
        if ( !post_type_exists( $post_type_slug ) ) {
            return false;
        }
        return in_array( $post_type_slug, $this->get_content_order_enabled_post_types(), true );
    }

    /**
     * Whether the current user is allowed to order items of the given post type.
     *
     * @since 9.5.2
     *
     * @param string $post_type_slug Post type slug.
     * @return bool
     */
    private function current_user_can_order_post_type( $post_type_slug ) {
        if ( !$this->is_post_type_orderable( $post_type_slug ) ) {
            return false;
        }
        $required_cap = $this->get_required_capability_for_post_type( $post_type_slug );
        if ( !current_user_can( $required_cap ) ) {
            return false;
        }
        if ( 'attachment' === $post_type_slug && !current_user_can( 'upload_files' ) ) {
            return false;
        }
        return true;
    }

    /**
     * Resolve the post type slug for the active Content Order admin screen.
     *
     * Used by both custom_order_page_output() and enqueue_content_order_scripts()
     * so the localized post-type-bound nonce always matches the rendered screen.
     *
     * @since 9.5.2
     *
     * @return string Post type slug.
     */
    private function get_current_order_screen_post_type() {
        $acf_order_post_type = $this->get_acf_order_post_type_from_request();
        if ( '' !== $acf_order_post_type ) {
            return $acf_order_post_type;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin page slug.
        $page_slug = ( isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '' );
        if ( 'custom-order-posts' === $page_slug ) {
            return 'post';
        }
        if ( 'custom-order-attachments' === $page_slug ) {
            return 'attachment';
        }
        if ( 0 === strpos( $page_slug, 'custom-order-' ) ) {
            $slug_from_page = substr( $page_slug, strlen( 'custom-order-' ) );
            if ( '' !== $slug_from_page && post_type_exists( $slug_from_page ) ) {
                return $slug_from_page;
            }
        }
        $parent_slug = get_admin_page_parent();
        if ( 'edit.php' === $parent_slug ) {
            return 'post';
        }
        if ( 'upload.php' === $parent_slug ) {
            return 'attachment';
        }
        if ( is_string( $parent_slug ) && 0 === strpos( $parent_slug, 'edit.php?post_type=' ) ) {
            return sanitize_key( str_replace( 'edit.php?post_type=', '', $parent_slug ) );
        }
        global $typenow;
        return ( is_string( $typenow ) && '' !== $typenow ? sanitize_key( $typenow ) : 'post' );
    }

    /**
     * Register the Order submenu for one enabled post type.
     *
     * @since 9.4.1
     *
     * @param string $post_type_slug   Post type slug.
     * @param object $post_type_object Post type object.
     */
    private function register_order_submenu_for_post_type( $post_type_slug, $post_type_object ) {
        if ( 'acf-field' === $post_type_slug ) {
            return;
        }
        $post_type_name_plural = $post_type_object->labels->name;
        $menu_slug = 'custom-order-' . $post_type_slug;
        if ( 'post' === $post_type_slug ) {
            $this->add_order_submenu_page(
                'edit.php',
                'post',
                $post_type_name_plural . ' Order',
                __( 'Order', 'admin-site-enhancements' ),
                'custom-order-posts'
            );
            return;
        }
        if ( 'attachment' === $post_type_slug ) {
            $this->add_order_submenu_page(
                'upload.php',
                'attachment',
                $post_type_name_plural . ' Order',
                __( 'Order', 'admin-site-enhancements' ),
                'custom-order-attachments'
            );
            return;
        }
        if ( 'sfwd-courses' === $post_type_slug ) {
            $page_title = $post_type_name_plural . ' ' . __( 'Order', 'admin-site-enhancements' );
            // Visible item under the LearnDash menu. admin_init redirects it to the edit.php screen.
            $this->add_order_submenu_page(
                'learndash-lms',
                $post_type_slug,
                $page_title,
                $page_title,
                $menu_slug
            );
            // Functional screen at edit.php?post_type=sfwd-courses&page=custom-order-sfwd-courses.
            $this->add_order_submenu_page(
                'edit.php?post_type=' . $post_type_slug,
                $post_type_slug,
                $page_title,
                $page_title,
                $menu_slug
            );
            return;
        }
        if ( in_array( $post_type_slug, $this->get_acf_shared_menu_post_types(), true ) ) {
            $this->register_acf_order_submenu( $post_type_slug, $post_type_name_plural );
            return;
        }
        $this->add_order_submenu_page(
            'edit.php?post_type=' . $post_type_slug,
            $post_type_slug,
            $post_type_name_plural . ' Order',
            __( 'Order', 'admin-site-enhancements' ),
            $menu_slug
        );
    }

    /**
     * Add one labeled Order item to the shared ACF menu.
     *
     * The parent slug is always the ACF menu. The page slug identifies which type is ordered.
     *
     * @since 9.4.1
     *
     * @param string $post_type_slug         Post type slug.
     * @param string $post_type_name_plural  Plural label, already translated by the post type.
     */
    private function register_acf_order_submenu( $post_type_slug, $post_type_name_plural ) {
        $parent_slug = 'edit.php?post_type=acf-field-group';
        $menu_slug = 'custom-order-' . $post_type_slug;
        /* translators: %s: plural post type label, e.g. Field Groups. */
        $order_title = sprintf( __( 'Order %s', 'admin-site-enhancements' ), $post_type_name_plural );
        $this->add_order_submenu_page(
            $parent_slug,
            $post_type_slug,
            $order_title,
            $order_title,
            $menu_slug
        );
        $this->place_acf_order_submenu_after_list( $parent_slug, 'edit.php?post_type=' . $post_type_slug, $menu_slug );
    }

    /**
     * Add an Order admin page and alias every hook name WordPress may look up for it.
     *
     * @since 9.4.1
     *
     * @param string $parent_slug    Parent menu slug.
     * @param string $post_type_slug Post type the screen orders.
     * @param string $page_title     Page title.
     * @param string $menu_title     Menu title.
     * @param string $menu_slug      Page slug.
     */
    private function add_order_submenu_page(
        $parent_slug,
        $post_type_slug,
        $page_title,
        $menu_title,
        $menu_slug
    ) {
        $required_cap = $this->get_required_capability_for_post_type( $post_type_slug );
        if ( 'edit.php' === $parent_slug && 'custom-order-posts' === $menu_slug ) {
            $hook_suffix = add_posts_page(
                $page_title,
                $menu_title,
                $required_cap,
                $menu_slug,
                [$this, 'custom_order_page_output']
            );
        } elseif ( 'upload.php' === $parent_slug && 'custom-order-attachments' === $menu_slug ) {
            $hook_suffix = add_media_page(
                $page_title,
                $menu_title,
                $required_cap,
                $menu_slug,
                [$this, 'custom_order_page_output']
            );
        } else {
            $hook_suffix = add_submenu_page(
                $parent_slug,
                $page_title,
                $menu_title,
                $required_cap,
                $menu_slug,
                [$this, 'custom_order_page_output'],
                9999
            );
        }
        if ( !is_string( $hook_suffix ) || '' === $hook_suffix ) {
            return;
        }
        $this->alias_content_order_page_hooks(
            $hook_suffix,
            $parent_slug,
            $post_type_slug,
            $menu_slug
        );
    }

    /**
     * Attach the Order screen callback to every hook prefix WordPress might resolve.
     *
     * Registration and lookup can disagree when a parent menu is created during admin_menu
     * (ACF sets the prefix to "acf") or when a list URL is a submenu of another menu.
     *
     * @since 9.4.1
     *
     * @param string $hook_suffix     Hook returned by add_submenu_page().
     * @param string $parent_slug     Parent menu slug used at registration.
     * @param string $post_type_slug  Post type the screen orders.
     * @param string $menu_slug       Page slug.
     */
    private function alias_content_order_page_hooks(
        $hook_suffix,
        $parent_slug,
        $post_type_slug,
        $menu_slug
    ) {
        global $admin_page_hooks, $_registered_pages;
        $menu_slug_hook = preg_replace( '!\\.php!', '', $menu_slug );
        $prefixes = array('admin');
        if ( is_string( $post_type_slug ) && '' !== $post_type_slug ) {
            $prefixes[] = sanitize_title( $post_type_slug );
        }
        if ( isset( $admin_page_hooks[$parent_slug] ) && is_string( $admin_page_hooks[$parent_slug] ) && '' !== $admin_page_hooks[$parent_slug] ) {
            $prefixes[] = $admin_page_hooks[$parent_slug];
        }
        if ( is_string( $hook_suffix ) && false !== strpos( $hook_suffix, '_page_' ) ) {
            $prefixes[] = substr( $hook_suffix, 0, strpos( $hook_suffix, '_page_' ) );
        }
        // List-table Order buttons use edit.php?post_type={type}, which WordPress resolves to the ACF menu.
        if ( in_array( $post_type_slug, $this->get_acf_shared_menu_post_types(), true ) ) {
            $acf_parent = 'edit.php?post_type=acf-field-group';
            if ( isset( $admin_page_hooks[$acf_parent] ) && is_string( $admin_page_hooks[$acf_parent] ) && '' !== $admin_page_hooks[$acf_parent] ) {
                $prefixes[] = $admin_page_hooks[$acf_parent];
            } else {
                $prefixes[] = 'acf';
            }
        }
        $prefixes = array_unique( array_filter( $prefixes ) );
        foreach ( $prefixes as $prefix ) {
            $alias_hook = $prefix . '_page_' . $menu_slug_hook;
            if ( !has_action( $alias_hook, [$this, 'custom_order_page_output'] ) ) {
                add_action( $alias_hook, [$this, 'custom_order_page_output'] );
            }
            $_registered_pages[$alias_hook] = true;
            add_action( 'admin_print_styles-' . $alias_hook, [$this, 'enqueue_content_order_styles'] );
            add_action( 'admin_print_scripts-' . $alias_hook, [$this, 'enqueue_content_order_scripts'] );
            if ( in_array( $post_type_slug, $this->get_acf_shared_menu_post_types(), true ) ) {
                add_action( 'load-' . $alias_hook, [$this, 'prepare_acf_order_screen'] );
            }
        }
    }

    /**
     * Set the ACF Order screen title before the admin header is printed.
     *
     * List-table Order buttons use edit.php?post_type={type}, and WordPress then
     * cannot match the submenu title because every ACF Order item is registered
     * on the shared ACF menu.
     *
     * @since 9.4.1
     */
    public function prepare_acf_order_screen() {
        $post_type_slug = $this->get_acf_order_post_type_from_request();
        if ( '' === $post_type_slug ) {
            return;
        }
        $post_type_object = get_post_type_object( $post_type_slug );
        if ( !is_object( $post_type_object ) || empty( $post_type_object->labels->name ) ) {
            return;
        }
        global $title, $submenu_file;
        /* translators: %s: plural post type label, e.g. Field Groups. */
        $title = sprintf( __( 'Order %s', 'admin-site-enhancements' ), $post_type_object->labels->name );
        $submenu_file = 'custom-order-' . $post_type_slug;
    }

    /**
     * Move an ACF Order submenu so it sits directly after that type's list item.
     *
     * Leaves the item where add_submenu_page() appended it when the list entry is missing.
     *
     * @since 9.4.1
     *
     * @param string $parent_slug Parent menu slug.
     * @param string $list_slug   Existing submenu slug for the type's list screen.
     * @param string $menu_slug   Order page slug to move.
     */
    private function place_acf_order_submenu_after_list( $parent_slug, $list_slug, $menu_slug ) {
        global $submenu;
        if ( empty( $submenu[$parent_slug] ) || !is_array( $submenu[$parent_slug] ) ) {
            return;
        }
        $items = array_values( $submenu[$parent_slug] );
        $order_item = null;
        $order_index = null;
        $list_index = null;
        foreach ( $items as $index => $item ) {
            if ( !isset( $item[2] ) ) {
                continue;
            }
            if ( $menu_slug === $item[2] ) {
                $order_item = $item;
                $order_index = $index;
            }
            if ( null === $list_index && $list_slug === $item[2] ) {
                $list_index = $index;
            }
        }
        if ( null === $order_item || null === $list_index || $order_index === $list_index + 1 ) {
            return;
        }
        array_splice( $items, $order_index, 1 );
        if ( $list_index > $order_index ) {
            $list_index--;
        }
        array_splice(
            $items,
            $list_index + 1,
            0,
            array($order_item)
        );
        $submenu[$parent_slug] = $items;
    }

    /**
     * Post type ordered by the current ACF Order screen, taken from the page slug.
     *
     * Every ACF Order item is registered on the ACF menu, so get_admin_page_parent()
     * reports acf-field-group for all of them.
     *
     * @since 9.4.1
     *
     * @return string Post type slug, or an empty string when this is not an ACF Order screen.
     */
    private function get_acf_order_post_type_from_request() {
        if ( !isset( $_GET['page'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return '';
        }
        $page = sanitize_key( wp_unslash( $_GET['page'] ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $prefix = 'custom-order-';
        if ( 0 !== strpos( $page, $prefix ) ) {
            return '';
        }
        $candidate = substr( $page, strlen( $prefix ) );
        if ( in_array( $candidate, $this->get_acf_shared_menu_post_types(), true ) && post_type_exists( $candidate ) ) {
            return $candidate;
        }
        return '';
    }

    /** 
     * Add "Custom Order" sub-menu for post types
     * 
     * @since 5.0.0
     */
    public function add_content_order_submenu( $context ) {
        $options = get_option( ASENHA_SLUG_U, array() );
        $content_order_for = ( isset( $options['content_order_for'] ) ? $options['content_order_for'] : array() );
        $content_order_enabled_post_types = array();
        if ( is_array( $content_order_for ) && count( $content_order_for ) > 0 ) {
            foreach ( $content_order_for as $post_type_slug => $is_custom_order_enabled ) {
                if ( $is_custom_order_enabled ) {
                    $post_type_object = get_post_type_object( $post_type_slug );
                    if ( is_object( $post_type_object ) && property_exists( $post_type_object, 'labels' ) ) {
                        $this->register_order_submenu_for_post_type( $post_type_slug, $post_type_object );
                    }
                }
            }
        }
    }

    /**
     * Add additinal HTML elements on list tables
     * 
     * @since 7.6.10
     */
    public function add_additional_elements() {
        global $pagenow, $typenow;
        // List tables of pages, posts and CPTs for users authorized to order the current post type.
        if ( 'edit.php' == $pagenow && $this->current_user_can_order_post_type( $typenow ) ) {
            // Add "Order" button
            $order_slug = ( 'post' === $typenow ? 'posts' : $typenow );
            ?>
            <div id="content-order-button">
                <a class="button" href="<?php 
            echo esc_url( get_admin_url() );
            ?>edit.php?post_type=<?php 
            echo esc_attr( $order_slug );
            ?>&page=custom-order-<?php 
            echo esc_attr( $order_slug );
            ?>"><?php 
            esc_html_e( 'Order', 'admin-site-enhancements' );
            ?></a>
            </div>
            <?php 
        }
    }

    /**
     * Add scripts for content list tables
     * 
     * @since 7.6.10
     */
    public function add_list_tables_scripts( $hook_suffix ) {
        global $typenow;
        // List tables of pages, posts and CPTs
        if ( 'edit.php' == $hook_suffix && $this->current_user_can_order_post_type( $typenow ) ) {
            wp_enqueue_style(
                'asenha-list-tables-content-order',
                ASENHA_URL . 'assets/css/list-tables-content-order.css',
                array(),
                ASENHA_VERSION
            );
            wp_enqueue_script(
                'asenha-list-tables-content-order',
                ASENHA_URL . 'assets/js/list-tables-content-order.js',
                array('jquery'),
                ASENHA_VERSION,
                false
            );
        }
    }

    /**
     * Maybe perform redirects from the 'Order' submenu link
     * 
     * @since 7.6.9
     */
    public function maybe_perform_menu_link_redirects() {
        $request_uri = sanitize_text_field( $_SERVER['REQUEST_URI'] );
        // e.g. /wp-admin/index.php?page=page-slug
        // Redirect for LearnDash LMS Courses post type ('sfwd-courses')
        if ( in_array( 'sfwd-lms/sfwd_lms.php', get_option( 'active_plugins', array() ) ) ) {
            if ( false !== strpos( $request_uri, 'admin.php?page=custom-order-sfwd-courses' ) ) {
                wp_safe_redirect( get_admin_url() . 'edit.php?post_type=sfwd-courses&page=custom-order-sfwd-courses' );
                exit;
            }
        }
    }

    /**
     * Output content for the custom order page for each enabled post types
     * Not using settings API because all done via AJAX
     * 
     * @since 5.0.0
     */
    public function custom_order_page_output() {
        $post_type_slug = $this->get_current_order_screen_post_type();
        if ( !$this->current_user_can_order_post_type( $post_type_slug ) ) {
            wp_die( esc_html__( 'Sorry, you are not allowed to order items of this post type.', 'admin-site-enhancements' ), esc_html__( 'Content Order', 'admin-site-enhancements' ), array(
                'response' => 403,
            ) );
        }
        $post_status = ( 'attachment' === $post_type_slug ? array('inherit', 'private') : array(
            'publish',
            'future',
            'draft',
            'pending',
            'private'
        ) );
        // Pro-only: featured image thumbnails are rendered only when explicitly enabled via query arg.
        $this->show_featured_thumbnails = false;
        // Object with properties for each post status and the count of posts for each status
        // $post_count_object = wp_count_posts( $post_type_slug );
        // Number of items with the status 'publish(ed)', 'future' (scheduled), 'draft', 'pending' and 'private'
        // $post_count = absint( $post_count_object->publish )
        //            + absint( $post_count_object->future )
        //            + absint( $post_count_object->draft )
        //            + absint( $post_count_object->pending )
        //            + absint( $post_count_object->private );
        ?>
        <div class="wrap">
            <div class="page-header">
                <h2>
                    <?php 
        echo esc_html( get_admin_page_title() );
        ?>
                </h2>
                <?php 
        ?>
            </div>
        <?php 
        // Get posts
        $args = array(
            'post_type'   => $post_type_slug,
            'numberposts' => -1,
            'orderby'     => 'menu_order title',
            'order'       => 'ASC',
            'post_status' => $post_status,
        );
        // Add the following to non-attachment post types
        if ( 'attachment' != $post_type_slug && is_post_type_hierarchical( $post_type_slug ) ) {
            // In hierarchical post types, only return non-child posts as we currently only sort parent posts
            $args['post_parent'] = 0;
        }
        $posts = get_posts( $args );
        if ( !empty( $posts ) ) {
            ?>
            <ul id="item-list" class="asenha-content-order">
            <?php 
            foreach ( $posts as $post ) {
                $this->custom_order_single_item_output( $post );
            }
            ?>
            </ul>
            <div id="updating-order-notice" class="updating-order-notice" style="display: none;"><img src="<?php 
            echo esc_attr( ASENHA_URL ) . 'assets/img/oval.svg';
            ?>" id="spinner-img" class="spinner-img" /><span class="dashicons dashicons-saved" style="display:none;"></span>Updating order...</div>
            <?php 
        } else {
            ?>
            <h3>There is nothing to sort for this post type.</h3>
            <?php 
        }
        ?>
        </div> <!-- End of div.wrap -->
        <?php 
    }

    /**
     * Output single item sortable for custom content order
     * 
     * @since 5.0.0
     */
    private function custom_order_single_item_output( $post ) {
        if ( is_post_type_hierarchical( $post->post_type ) ) {
            $post_type_object = get_post_type_object( $post->post_type );
            $children = get_pages( array(
                'child_of'  => $post->ID,
                'post_type' => $post->post_type,
            ) );
            if ( count( $children ) > 0 ) {
                $has_child_label = '<span class="has-child-label"> <span class="dashicons dashicons-arrow-right"></span> Has child ' . strtolower( $post_type_object->label ) . '</span>';
                $has_child = 'true';
            } else {
                $has_child_label = '';
                $has_child = 'false';
            }
        } else {
            $has_child_label = '';
            $has_child = 'false';
        }
        $post_status_label_class = ( $post->post_status == 'publish' ? ' item-status-hidden' : '' );
        $post_status_object = get_post_status_object( $post->post_status );
        if ( 'attachment' == $post->post_type ) {
            $post_status_label_separator = '';
            $post_status_label = '';
            // Attachments / media only has the post status 'inherit'. Let's not show it.
        } else {
            $post_status_label_separator = ' — ';
            $post_status_label = $post_status_object->label;
        }
        $short_excerpt = '';
        $taxonomies_and_terms = '';
        // If WPML plugin is active (Pro), filter to the current admin language.
        $same_language = true;
        // Only render sortable for posts that have the same language as the current chosen language
        if ( $same_language ) {
            ?>
        <li id="list_<?php 
            echo esc_attr( $post->ID );
            ?>" class="list-item" data-id="<?php 
            echo esc_attr( $post->ID );
            ?>" data-menu-order="<?php 
            echo esc_attr( $post->menu_order );
            ?>" data-parent="<?php 
            echo esc_attr( $post->post_parent );
            ?>" data-has-child="<?php 
            echo esc_attr( $has_child );
            ?>" data-post-type="<?php 
            echo esc_attr( $post->post_type );
            ?>">
            <div class="row">
                <div class="row-content">
                    <?php 
            echo '<div class="content-main">
                                    <span class="dashicons dashicons-menu"></span><a href="' . esc_attr( get_edit_post_link( $post->ID ) ) . '" class="item-title">' . esc_html( $post->post_title ) . '</a><span class="item-status' . esc_attr( $post_status_label_class ) . '">' . esc_html( $post_status_label_separator ) . esc_html( $post_status_label ) . '</span>' . wp_kses_post( $has_child_label ) . '<div class="fader"></div>
                                </div>';
            if ( !in_array( $post->post_type, array('asenha_code_snippet') ) ) {
                echo '<div class="content-additional">
                                <a href="' . esc_attr( get_the_permalink( $post->ID ) ) . '" target="_blank" class="button item-view-link">View</a>
                            </div>';
            }
            ?>
                </div>
            </div>
            <?php 
            ?>
        </li>
        <?php 
        }
        // if ( $same_language )
    }

    /**
     * Enqueue styles for content order pages
     * 
     * @since 5.0.0
     */
    public function enqueue_content_order_styles() {
        wp_enqueue_style(
            'content-order-style',
            ASENHA_URL . 'assets/css/content-order.css',
            array(),
            ASENHA_VERSION
        );
    }

    /**
     * Enqueue scripts for content order pages
     * 
     * @since 5.0.0
     */
    public function enqueue_content_order_scripts() {
        $post_type_slug = $this->get_current_order_screen_post_type();
        if ( !$this->current_user_can_order_post_type( $post_type_slug ) ) {
            return;
        }
        $is_hierarchical = is_post_type_hierarchical( $post_type_slug );
        wp_enqueue_script(
            'content-order-jquery-ui-touch-punch',
            ASENHA_URL . 'assets/js/jquery.ui.touch-punch.min.js',
            array('jquery-ui-sortable'),
            '0.2.3',
            true
        );
        wp_register_script(
            'content-order-nested-sortable',
            ASENHA_URL . 'assets/js/jquery.mjs.nestedSortable.js',
            array('content-order-jquery-ui-touch-punch'),
            '2.0.0',
            true
        );
        wp_enqueue_script(
            'content-order-sort',
            ASENHA_URL . 'assets/js/content-order-sort.js',
            array('content-order-nested-sortable'),
            ASENHA_VERSION,
            true
        );
        wp_localize_script( 'content-order-sort', 'contentOrderSort', array(
            'action'       => 'save_custom_order',
            'nonce'        => wp_create_nonce( 'order_sorting_nonce_' . $post_type_slug ),
            'hierarchical' => ( $is_hierarchical ? 'true' : 'false' ),
            'hirarchical'  => ( $is_hierarchical ? 'true' : 'false' ),
        ) );
    }

    /**
     * Save custom content order coming from ajax call
     * 
     * @since 5.0.0
     */
    public function save_custom_content_order() {
        global $wpdb;
        // Validate post type against enabled orderable post types (never allows acf-field or disabled CPTs).
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce is bound to post_type and verified immediately below.
        $post_type = ( isset( $_POST['post_type'] ) && is_string( $_POST['post_type'] ) ? sanitize_key( wp_unslash( $_POST['post_type'] ) ) : '' );
        $nonce = ( isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '' );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        if ( '' === $post_type || !$this->current_user_can_order_post_type( $post_type ) ) {
            wp_send_json_error( array(
                'message' => __( 'Something went wrong.', 'admin-site-enhancements' ),
            ), 403 );
        }
        // Verify post-type-bound nonce.
        if ( '' === $nonce || !wp_verify_nonce( $nonce, 'order_sorting_nonce_' . $post_type ) ) {
            wp_send_json_error( array(
                'message' => __( 'Something went wrong.', 'admin-site-enhancements' ),
            ), 403 );
        }
        // Get ajax variables.
        $item_parent = ( isset( $_POST['item_parent'] ) ? absint( $_POST['item_parent'] ) : 0 );
        $post_id = ( isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0 );
        $item_menu_order = ( isset( $_POST['menu_order'] ) ? absint( $_POST['menu_order'] ) : 0 );
        if ( $post_id <= 0 ) {
            wp_send_json_error( array(
                'message' => __( 'Something went wrong.', 'admin-site-enhancements' ),
            ), 400 );
        }
        $target_post = get_post( $post_id );
        if ( !$target_post instanceof \WP_Post || $target_post->post_type !== $post_type || !current_user_can( 'edit_post', $post_id ) ) {
            wp_send_json_error( array(
                'message' => __( 'Something went wrong.', 'admin-site-enhancements' ),
            ), 403 );
        }
        $is_hierarchical_post_type = is_post_type_hierarchical( $post_type );
        $allow_parent_updates = 'attachment' === $post_type || $is_hierarchical_post_type;
        if ( !$allow_parent_updates ) {
            $item_parent = 0;
        } elseif ( $item_parent > 0 && 'attachment' !== $post_type ) {
            $parent_post = get_post( $item_parent );
            if ( !$parent_post instanceof \WP_Post || $parent_post->post_type !== $post_type || !current_user_can( 'edit_post', $item_parent ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Something went wrong.', 'admin-site-enhancements' ),
                ), 403 );
            }
        }
        // Make processing faster by removing certain actions
        remove_action( 'pre_post_update', 'wp_save_post_revision' );
        // $response array for ajax response
        $response = array();
        if ( 'attachment' == $post_type ) {
            $post_status = array('inherit', 'private');
        } else {
            $post_status = array(
                'publish',
                'future',
                'draft',
                'pending',
                'private'
            );
        }
        if ( $post_id > 0 && !isset( $_POST['more_posts'] ) && $post_type ) {
            // Load siblings (including the moved post) for a full 0..N splice reindex.
            $query_args = array(
                'post_type'              => $post_type,
                'orderby'                => 'menu_order title',
                'order'                  => 'ASC',
                'posts_per_page'         => -1,
                'suppress_filters'       => true,
                'ignore_sticky_posts'    => true,
                'post_status'            => $post_status,
                'update_post_term_cache' => false,
                'update_post_meta_cache' => false,
            );
            if ( 'attachment' === $post_type ) {
                // Media items can be attached to other posts; do not filter by post_parent.
            } elseif ( $is_hierarchical_post_type ) {
                $query_args['post_parent'] = $item_parent;
            }
            $posts_query = new WP_Query($query_args);
            $siblings = ( is_array( $posts_query->posts ) ? $posts_query->posts : array() );
            $moved_post = null;
            $ordered = array();
            foreach ( $siblings as $post ) {
                if ( (int) $post->ID === (int) $post_id ) {
                    $moved_post = $post;
                    continue;
                }
                $ordered[] = $post;
            }
            if ( !$moved_post ) {
                $moved_post = get_post( $post_id );
            }
            if ( $moved_post ) {
                $insert_at = min( max( 0, (int) $item_menu_order ), count( $ordered ) );
                array_splice(
                    $ordered,
                    $insert_at,
                    0,
                    array($moved_post)
                );
                foreach ( $ordered as $menu_order => $post ) {
                    $wpdb->update( $wpdb->posts, array(
                        'menu_order' => (int) $menu_order,
                    ), array(
                        'ID' => $post->ID,
                    ) );
                    clean_post_cache( $post->ID );
                }
            }
        }
        $this->finish_custom_content_order_save(
            $response,
            $post_type,
            $post_id,
            $post_status,
            $item_parent,
            $is_hierarchical_post_type
        );
    }

    /**
     * Finish Content Order AJAX save: heal other WPML languages, drop sync suppression, respond.
     *
     * @since 8.8.5
     *
     * @param array        $response                   AJAX response payload.
     * @param string|false $post_type                  Post type slug.
     * @param int          $post_id                    Moved post ID.
     * @param array        $post_status                Post statuses used in queries.
     * @param int          $item_parent                Parent ID for hierarchical reindex.
     * @param bool         $is_hierarchical_post_type  Whether the post type is hierarchical.
     */
    private function finish_custom_content_order_save(
        $response,
        $post_type,
        $post_id,
        $post_status,
        $item_parent,
        $is_hierarchical_post_type
    ) {
        die( wp_json_encode( $response ) );
    }

    /**
     * Set default ordering of list tables of sortable post types by 'menu_order'
     * 
     * @link https://developer.wordpress.org/reference/classes/wp_query/#methods
     * @since 5.0.0
     */
    public function orderby_menu_order( $query ) {
        global $pagenow, $typenow;
        $orderby_settings = $this->get_orderby_menu_order_settings();
        // All post types that should be custom ordered
        $content_order_post_types = $orderby_settings['post_types'];
        // Use custom order in wp-admin listing pages/tables for enabled post types
        if ( is_admin() && ('edit.php' == $pagenow || 'upload.php' == $pagenow) && !isset( $_GET['orderby'] ) ) {
            if ( in_array( $typenow, $content_order_post_types ) ) {
                $query->set( 'orderby', 'menu_order title' );
                $query->set( 'order', 'ASC' );
            }
        }
    }

    /**
     * Make sure newly created posts are assigned the highest menu_order so it's added at the bottom of the existing order
     * 
     * @since 6.2.1
     */
    public function set_menu_order_for_new_posts( $post_id, $post, $update ) {
        $options = get_option( ASENHA_SLUG_U, array() );
        $content_order_for = ( isset( $options['content_order_for'] ) ? $options['content_order_for'] : array() );
        $content_order_enabled_post_types = array();
        if ( is_array( $content_order_for ) && count( $content_order_for ) > 0 ) {
            foreach ( $content_order_for as $post_type_slug => $is_custom_order_enabled ) {
                if ( $is_custom_order_enabled ) {
                    $content_order_enabled_post_types[] = $post_type_slug;
                }
            }
        }
        // Only assign menu_order if there are none assigned when creating the post, i.e. menu_order is 0
        if ( in_array( $post->post_type, $content_order_enabled_post_types ) && ('auto-draft' == $post->post_status || 'publish' == $post->post_status) && $post->menu_order == '0' && false === $update ) {
            $highest_menu_order_args = array(
                'post_type'      => $post->post_type,
                'posts_per_page' => 1,
                'orderby'        => 'menu_order',
                'order'          => 'DESC',
            );
            $post_with_highest_menu_order = get_posts( $highest_menu_order_args );
            if ( $post_with_highest_menu_order ) {
                $new_menu_order = (int) $post_with_highest_menu_order[0]->menu_order + 1;
                // Assign the one higher menu_order to the new post
                $args = array(
                    'ID'         => $post_id,
                    'menu_order' => $new_menu_order,
                );
                wp_update_post( $args );
            }
        }
    }

    /**
     * Get the settings used by orderby_menu_order(), memoized for the current request.
     *
     * @return array{post_types:string[],frontend:bool}
     */
    private function get_orderby_menu_order_settings() {
        if ( null === $this->orderby_menu_order_settings ) {
            $options = get_option( ASENHA_SLUG_U, array() );
            $this->orderby_menu_order_settings = array(
                'post_types' => $this->get_content_order_enabled_post_types(),
                'frontend'   => !empty( $options['content_order_frontend'] ),
            );
        }
        return $this->orderby_menu_order_settings;
    }

    /**
     * Reset the memoized orderby_menu_order() settings after ASE settings are updated.
     *
     * @return void
     */
    public function reset_orderby_menu_order_settings() {
        $this->orderby_menu_order_settings = null;
    }

    /**
     * Get post type slugs that have Content Order enabled.
     *
     * @since 8.8.5
     *
     * @return string[]
     */
    private function get_content_order_enabled_post_types() {
        $options = get_option( ASENHA_SLUG_U, array() );
        $enabled = array();
        $content_order_for = ( isset( $options['content_order_for'] ) ? $options['content_order_for'] : array() );
        if ( is_array( $content_order_for ) ) {
            foreach ( $content_order_for as $post_type_slug => $is_enabled ) {
                if ( $is_enabled ) {
                    $enabled[] = $post_type_slug;
                }
            }
        }
        return array_values( array_unique( $enabled ) );
    }

}
