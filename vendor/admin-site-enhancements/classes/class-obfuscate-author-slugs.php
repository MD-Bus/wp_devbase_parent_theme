<?php

namespace ASENHA\Classes;

/**
 * Class for Obfuscate Author Slugs module
 *
 * @since 6.9.5
 */
class Obfuscate_Author_Slugs {

    /**
     * If an author name is queried, decrypt it. Used by pre_get_posts action.
     * 
     * @link https://plugins.trac.wordpress.org/browser/smart-user-slug-hider/tags/4.0.2/inc/class-smart-user-slug-hider.php
     * @since 2.1.0
     */
    function alter_author_query( $query ) {

        // Check if it's a query for author data, and that 'author_name' is not empty
        if ( $query->is_author() && ! empty( $query->query_vars['author_name'] ) && is_string( $query->query_vars['author_name'] ) ) {

            $author_name = $query->query_vars['author_name'];

            // Check for even-length hexadecimal string representing an encrypted slug
            if ( ctype_xdigit( $author_name ) && 0 === strlen( $author_name ) % 2 ) {

                // Get user by the decrypted user ID
                $decrypted_user_id = $this->decrypt( $author_name );
                $user = ( false !== $decrypted_user_id ) ? get_user_by( 'id', $decrypted_user_id ) : false;

                if ( $user ) {

                    $query->set( 'author_name', $user->user_nicename );

                } else {

                    // No user found
                    $query->is_404 = true;
                    $query->is_author = false;
                    $query->is_archive = false;

                }

            } else {

                // Not an encrypted hexadecimal slug (e.g. someone attempting to access the original author slug)
                $query->is_404 = true;
                $query->is_author = false;
                $query->is_archive = false;

            }

        }
        
        return;
    }

    /**
     * Replace unobfuscated author nicename and ID classes on author archive pages.
     *
     * WordPress core's get_body_class() outputs `author-{user_nicename}` and
     * `author-{ID}` on every author archive, revealing the real slug and ID even
     * when the archive is loaded via its obfuscated URL.
     *
     * @since 9.5.2
     * @param string[] $classes Body class names.
     * @return string[]
     */
    public function alter_body_class( $classes ) {
        if ( ! is_author() || ! is_array( $classes ) ) {
            return $classes;
        }

        $author = get_queried_object();

        if ( ! $author instanceof \WP_User || empty( $author->ID ) ) {
            return $classes;
        }

        $nicename_class = isset( $author->user_nicename )
            ? 'author-' . sanitize_html_class( $author->user_nicename, $author->ID )
            : '';
        $id_class       = 'author-' . (int) $author->ID;
        $obfuscated     = 'author-' . sanitize_html_class( $this->encrypt( $author->ID ) );

        $filtered = array();
        $replaced = false;

        foreach ( $classes as $class ) {
            if ( $class === $id_class || ( '' !== $nicename_class && $class === $nicename_class ) ) {
                if ( ! $replaced ) {
                    $filtered[] = $obfuscated;
                    $replaced   = true;
                }
                continue;
            }

            $filtered[] = $class;
        }

        return $filtered;
    }

    /**
     * Prevent unauthenticated/non-privileged REST API /wp/v2/users queries from
     * enumerating real user_nicename or user_login values via ?slug=, ?search=,
     * ?search_columns=, or ?orderby=slug.
     *
     * Hooked to rest_user_query.
     *
     * @since 9.5.2
     * @param array            $prepared_args WP_User_Query arguments.
     * @param \WP_REST_Request $request       Current REST request.
     * @return array
     */
    public function alter_rest_user_query( $prepared_args, $request ) {
        if ( current_user_can( 'list_users' ) ) {
            return $prepared_args;
        }

        // 1. Handle ?slug= (nicename__in): only accept valid obfuscated slugs, never raw user_nicename.
        if ( ! empty( $prepared_args['nicename__in'] ) ) {
            $requested_slugs = (array) $prepared_args['nicename__in'];
            $resolved_names  = array();

            foreach ( $requested_slugs as $requested_slug ) {
                if ( ! is_string( $requested_slug ) || '' === $requested_slug ) {
                    continue;
                }

                $user_id = $this->decrypt( $requested_slug );
                if ( false !== $user_id ) {
                    $user = get_user_by( 'id', $user_id );
                    if ( $user instanceof \WP_User ) {
                        $resolved_names[] = $user->user_nicename;
                    }
                }
            }

            if ( ! empty( $resolved_names ) ) {
                $prepared_args['nicename__in'] = array_values( array_unique( $resolved_names ) );
            } else {
                unset( $prepared_args['nicename__in'] );
                $prepared_args['include'] = array( 0 );
            }
        }

        // 2. Prevent ?search= / ?search_columns= from probing user_login or user_nicename.
        if ( ! empty( $prepared_args['search'] ) ) {
            $current_columns = isset( $prepared_args['search_columns'] ) && is_array( $prepared_args['search_columns'] )
                ? $prepared_args['search_columns']
                : array( 'ID', 'user_login', 'user_nicename', 'display_name' );

            $safe_columns = array_values(
                array_diff( $current_columns, array( 'user_login', 'user_nicename' ) )
            );

            if ( empty( $safe_columns ) ) {
                // Caller explicitly requested only username/slug columns; return empty set.
                $prepared_args['include']        = array( 0 );
                $prepared_args['search_columns'] = array( 'display_name' );
            } else {
                $prepared_args['search_columns'] = $safe_columns;
            }
        }

        // 3. Prevent ?orderby=slug from revealing alphabetical ordering of real user_nicename.
        if ( isset( $prepared_args['orderby'] ) && 'user_nicename' === $prepared_args['orderby'] ) {
            $prepared_args['orderby'] = 'display_name';
        }

        return $prepared_args;
    }

    /**
     * Replace author slug in author link to encrypted value. Used by author_link filter.
     * 
     * @link https://plugins.trac.wordpress.org/browser/smart-user-slug-hider/tags/4.0.2/inc/class-smart-user-slug-hider.php
     * @since 2.1.0
     */
    function alter_author_link( $link, $user_id, $author_slug ) {

        $encrypted_author_slug = $this->encrypt( $user_id );

        return str_replace ( '/' . $author_slug, '/' . $encrypted_author_slug, $link );

    }

    /**
     * Replace author slug in REST API /users/ endpoint to encrypted value. Used by rest_prepare_user filter.
     *
     * @link https://plugins.trac.wordpress.org/browser/smart-user-slug-hider/tags/4.0.2/inc/class-smart-user-slug-hider.php
     * @since 2.1.0
     * @since 9.5.2 Use $user->ID and check array_key_exists( 'slug', $data ) for ?_fields= and HEAD requests.
     */
    function alter_json_users( $response, $user, $request ) {

        $data = $response->get_data();

        if ( is_array( $data ) && array_key_exists( 'slug', $data ) && $user instanceof \WP_User && $user->ID > 0 ) {
            $data['slug'] = $this->encrypt( $user->ID );
            $response->set_data( $data );
        }

        return $response;

    }

    /**
     * Helper function to return an encrypted user ID, which will then be used to replace the author slug.
     * 
     * @link https://plugins.trac.wordpress.org/browser/smart-user-slug-hider/trunk/inc/class-smart-user-slug-hider.php
     * @since 2.1.0
     */
    private function encrypt( $user_id ) {

        // Returns encrypted author slug from user ID, e.g. encrypt user ID 3 to a 32-char hexadecimal slug.
        // Deterministic by design (ECB, single block) so author URLs stay stable across requests.
        return bin2hex( openssl_encrypt( base_convert( $user_id, 10, 36 ), 'aes-256-ecb', self::encryption_key(), OPENSSL_RAW_DATA ) );
    }

    /**
     * Encryption key derived from site salts (never from public data).
     * 
     * @since 9.1.2
     * @return string 32-byte binary key for AES-256.
     */
    private static function encryption_key() {

        return hash( 'sha256', 'asenha_author_slug|' . wp_salt( 'auth' ), true );
    }

    
    /**
     * Helper function to decrypt an (encrypted) author slug and returns the user ID
     * 
     * @link https://plugins.trac.wordpress.org/browser/smart-user-slug-hider/trunk/inc/class-smart-user-slug-hider.php
     * @since 2.1.0
     * @since 9.5.2 Validate even-length hex input and disable legacy public-key 3DES decryption by default.
     */
    private function decrypt( $encrypted_author_slug ) {
        if ( ! is_string( $encrypted_author_slug )
            || '' === $encrypted_author_slug
            || ! ctype_xdigit( $encrypted_author_slug )
            || 0 !== strlen( $encrypted_author_slug ) % 2
        ) {
            return false;
        }

        // Returns user ID, e.g. decrypts a 32-char hexadecimal author slug into user ID 3
        $user_id = $this->decrypt_current( $encrypted_author_slug );

        if ( false === $user_id ) {
            /**
             * Filters whether legacy pre-9.1.2 3DES/md5(ASENHA_URL) author slugs are still accepted.
             *
             * Disabled by default because the legacy key is derivable from the public plugin URL,
             * which allowed anyone to forge obfuscated slugs for arbitrary sequential user IDs.
             *
             * @since 9.5.2
             *
             * @param bool $allow Whether to allow legacy 3DES decryption. Default false.
             */
            if ( apply_filters( 'asenha_obfuscate_author_slugs_allow_legacy_decryption', false ) ) {
                $user_id = $this->decrypt_legacy( $encrypted_author_slug );
            }
        }

        return $user_id; // false when undecryptable; caller 404s via get_user_by()

    }

    /**
     * Decrypt an author slug produced by the current AES-256 scheme.
     * 
     * @since 9.1.2
     * @param string $encrypted_author_slug Hexadecimal encrypted author slug.
     * @return string|false User ID as numeric string, false on failure.
     */
    private function decrypt_current( $encrypted_author_slug ) {
        if ( 0 !== strlen( $encrypted_author_slug ) % 32 ) {
            return false;
        }

        $decrypted = openssl_decrypt( pack( 'H*', $encrypted_author_slug ), 'aes-256-ecb', self::encryption_key(), OPENSSL_RAW_DATA );

        return $this->validated_user_id( $decrypted );
    }

    /**
     * Decrypt an author slug produced by the pre-9.1.2 3DES/md5(ASENHA_URL) scheme.
     * 
     * Deprecated and disabled by default (opt-in via `asenha_obfuscate_author_slugs_allow_legacy_decryption`).
     * The legacy key is public knowledge; do not use for new slugs.
     * 
     * @since 9.1.2
     * @param string $encrypted_author_slug Hexadecimal encrypted author slug.
     * @return string|false User ID as numeric string, false on failure.
     */
    private function decrypt_legacy( $encrypted_author_slug ) {
        if ( 0 !== strlen( $encrypted_author_slug ) % 16 ) {
            return false;
        }

        $decrypted = openssl_decrypt( pack( 'H*', $encrypted_author_slug ), 'DES-EDE3', md5( ASENHA_URL ), OPENSSL_RAW_DATA );

        return $this->validated_user_id( $decrypted );
    }

    /**
     * Base36-decode and validate a decrypted user ID.
     * 
     * @since 9.1.2
     * @param string|false $decrypted Raw openssl_decrypt() output.
     * @return string|false User ID as numeric string, false on failure.
     */
    private function validated_user_id( $decrypted ) {

        if ( false === $decrypted || '' === $decrypted ) {
            return false;
        }

        $user_id = base_convert( $decrypted, 36, 10 );

        return ( ctype_digit( $user_id ) && (int) $user_id > 0 ) ? $user_id : false;
    }

}