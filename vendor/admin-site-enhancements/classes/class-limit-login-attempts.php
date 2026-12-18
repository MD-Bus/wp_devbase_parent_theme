<?php

namespace ASENHA\Classes;

use WP_Error;

/**
 * Class for Limit Login Attempts module
 *
 * @since 6.9.5
 */
class Limit_Login_Attempts {

    /**
     * Maximum length for varchar columns written to the failed logins table.
     *
     * @since 9.0.2
     */
    const FAILED_LOGINS_VARCHAR_MAX = 255;

    /**
     * Value of the info column when failures for more than one username were
     * recorded for the same IP. Such a row is not cleared by a successful login.
     *
     * @since 9.3.4
     */
    const INFO_MULTIPLE_USERNAMES = 'multiple_usernames';

    /**
     * Lockout error recorded when a REST Application Password attempt is blocked.
     *
     * @since 9.5.2
     * @var WP_Error|null
     */
    private $application_password_lockout_error = null;

    /**
     * Ensure failed logins log table schema is up to date.
     *
     * @since 9.0.2
     */
    public function maybe_upgrade_failed_logins_log_table() {
        $activation = new Activation();
        $activation->maybe_upgrade_failed_logins_log_table();
    }

    /**
     * Truncate a string to fit failed logins table varchar columns.
     *
     * @since 9.0.2
     * @param string $value Value to truncate.
     * @return string
     */
    private function truncate_failed_login_db_string( $value ) {
        $value = (string) $value;

        if ( function_exists( 'mb_substr' ) ) {
            return mb_substr( $value, 0, self::FAILED_LOGINS_VARCHAR_MAX );
        }

        return substr( $value, 0, self::FAILED_LOGINS_VARCHAR_MAX );
    }

    /**
     * Log failed logins table write errors when debugging is enabled.
     *
     * @since 9.0.2
     * @param string $operation Database operation that failed.
     */
    private function maybe_log_failed_login_db_error( $operation ) {
        global $wpdb;

        if ( defined( 'WP_DEBUG' ) && WP_DEBUG && ! empty( $wpdb->last_error ) ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( 'ASE Limit Login Attempts: ' . $operation . ' failed. ' . $wpdb->last_error );
        }
    }

    /**
     * Mark the current request as inside a lockout window.
     *
     * @since 9.1.2
     * @since 9.5.2 Accepts explicit $lockout_until timestamp.
     * @param int $lockout_count Number of lockouts recorded for this IP.
     * @param int $last_fail_on  Unix timestamp of the last failed attempt.
     * @param int $lockout_until Optional Unix timestamp when the lockout ends.
     */
    private function mark_within_lockout_period( $lockout_count, $last_fail_on, $lockout_until = 0 ) {
        global $asenha_limit_login;

        if ( ! is_array( $asenha_limit_login ) ) {
            $asenha_limit_login = array();
        }

        $login_lockout_maxcount  = isset( $asenha_limit_login['login_lockout_maxcount'] ) ? max( 1, (int) $asenha_limit_login['login_lockout_maxcount'] ) : 3;
        $default_lockout_period  = isset( $asenha_limit_login['default_lockout_period'] ) ? (int) $asenha_limit_login['default_lockout_period'] : 60 * 15;
        $extended_lockout_period = isset( $asenha_limit_login['extended_lockout_period'] ) ? (int) $asenha_limit_login['extended_lockout_period'] : 24 * 60 * 60;

        $asenha_limit_login['maybe_lockout'] = true;

        if ( (int) $lockout_count >= $login_lockout_maxcount ) {
            $asenha_limit_login['extended_lockout'] = true;
            $lockout_period = $extended_lockout_period;
        } else {
            $asenha_limit_login['extended_lockout'] = false;
            $lockout_period = $default_lockout_period;
        }

        if ( (int) $lockout_until > 0 ) {
            $remaining = (int) $lockout_until - time();
        } else {
            $remaining = $lockout_period - ( time() - (int) $last_fail_on );
        }
        if ( $remaining < 0 ) {
            $remaining = 0;
        }

        $asenha_limit_login['lockout_period']           = $lockout_period;
        $asenha_limit_login['within_lockout_period']    = true;
        $asenha_limit_login['lockout_period_remaining'] = $remaining;
    }

    /**
     * Human-readable remaining lockout duration.
     *
     * @since 9.1.2
     * @param int $remaining_seconds Seconds remaining in the lockout window.
     * @return string
     */
    private function get_lockout_period_remaining_label( $remaining_seconds ) {
        $remaining_seconds = (int) $remaining_seconds;
        $common_methods    = new Common_Methods();

        if ( $remaining_seconds <= 60 ) {
            return $remaining_seconds . ' seconds';
        } elseif ( $remaining_seconds <= 60 * 60 ) {
            return $common_methods->seconds_to_period( $remaining_seconds, 'to-minutes-seconds' );
        } elseif ( $remaining_seconds > 60 * 60 && $remaining_seconds <= 24 * 60 * 60 ) {
            return $common_methods->seconds_to_period( $remaining_seconds, 'to-hours-minutes-seconds' );
        }

        return $common_methods->seconds_to_period( $remaining_seconds, 'to-days-hours-minutes-seconds' );
    }

    /**
     * Lockout warning shown above the login form.
     *
     * @since 9.1.2
     * @return string
     */
    private function get_lockout_error_message() {
        global $asenha_limit_login;

        $remaining_seconds = isset( $asenha_limit_login['lockout_period_remaining'] ) ? (int) $asenha_limit_login['lockout_period_remaining'] : 0;
        $remaining_label   = $this->get_lockout_period_remaining_label( $remaining_seconds );

        return sprintf(
            /* translators: %s: remaining lockout duration, e.g. "14 minutes and 59 seconds". */
            __( '<b>WARNING:</b> You\'ve been locked out. You can login again in %s.', 'admin-site-enhancements' ),
            $remaining_label
        );
    }

    /**
     * Maybe allow login if not locked out. Should return WP_Error object if not allowed to login.
     *
     * @since 2.5.0
     */
    public function maybe_allow_login( $user_or_error, $username, $password ) {
        global $wpdb, $asenha_limit_login;

        $table_name = $wpdb->prefix . 'asenha_failed_logins';

        $this->maybe_upgrade_failed_logins_log_table();

        // Maybe create table if it does not exist yet, e.g. upgraded from previous version of plugin, so, no activation methods are fired
        $query = $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) );

        if ( $wpdb->get_var( $query ) === $table_name ) {
            // Table already exists, do nothing.
        } else {
            $activation = new Activation();
            $activation->create_failed_logins_log_table( false );
        }

        // Get values from options needed to do various checks
        $options = get_option( ASENHA_SLUG_U, array() );
        $login_fails_allowed = $options['login_fails_allowed'];
        $login_lockout_maxcount = $options['login_lockout_maxcount'];

        $ip_address_whitelist_raw = ( isset( $options['limit_login_attempts_ip_whitelist'] ) ) ? explode( PHP_EOL, $options['limit_login_attempts_ip_whitelist'] ) : array();
        $ip_address_whitelist = array();
        if ( ! empty( $ip_address_whitelist_raw ) ) {
            foreach( $ip_address_whitelist_raw as $ip_address ) {
                $ip_address_whitelist[] = trim( $ip_address );
            }           
        }

        $change_login_url = $options['change_login_url'];
        $custom_login_slug = $options['custom_login_slug'];

        // Instantiate object to access common methods
        $common_methods = new Common_Methods;

        // Get user/visitor IP address
        $ip_address = $common_methods->get_user_ip_address( 'ip', 'limit-login-attempts' );
        
        if ( ! in_array( $ip_address, $ip_address_whitelist ) ) { // IP is not whitelisted
            // Check if IP address has failed login attempts recorded in the DB log
            $sql = $wpdb->prepare("SELECT * FROM `" . $table_name . "` Where `ip_address` = %s", $ip_address);
            $result = $wpdb->get_results( $sql, ARRAY_A );

            $result_count = count( $result );

            if ( $result_count > 0 ) { // IP address has been recorded in the database.
                $fail_count    = (int) $result[0]['fail_count'];
                $lockout_count = (int) $result[0]['lockout_count'];
                $last_fail_on  = (int) $result[0]['unixtime'];
                $lockout_until = isset( $result[0]['lockout_until'] ) ? (int) $result[0]['lockout_until'] : 0;
            } else {
                $fail_count    = 0;
                $lockout_count = 0;
                $last_fail_on  = 0;
                $lockout_until = 0;
            }
        } else { // IP is whitelisted
            $result        = array();
            $result_count  = 0;
            $fail_count    = 0;
            $lockout_count = 0;
            $last_fail_on  = 0;
            $lockout_until = 0;
        }
        
        // Initialize the global variable
        $asenha_limit_login = array (
            'ip_address'                => $ip_address,
            'request_uri'               => isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '',
            'ip_address_log'            => $result,
            'fail_count'                => $fail_count,
            'lockout_count'             => $lockout_count,
            'maybe_lockout'             => false,
            'extended_lockout'          => false,
            'within_lockout_period'     => false,
            'lockout_period'            => 0,
            'lockout_period_remaining'  => 0,
            'login_fails_allowed'       => $login_fails_allowed,
            'login_lockout_maxcount'    => $login_lockout_maxcount,
            // 'default_lockout_period'     => 15, // 15 seconds. FOR TESTING.
            // 'default_lockout_period'     => 60, // 1 minutes in seconds
            'default_lockout_period'    => 60*15, // 15 minutes in seconds
            // 'extended_lockout_period'    => 3*60, // 3 minutes in seconds
            'extended_lockout_period'   => 24*60*60, // 24 hours in seconds
            'change_login_url'          => $change_login_url, // is custom login URL enabled?
            'custom_login_slug'         => $custom_login_slug,
        );

        if ( ! in_array( $ip_address, $ip_address_whitelist ) ) { // IP is not whitelisted

            if ( $result_count > 0 ) { // IP address has been recorded in the database.

                $login_fails_allowed    = max( 1, (int) $login_fails_allowed ); // Guard against division by zero.
                $login_lockout_maxcount = max( 1, (int) $login_lockout_maxcount );

                // Backward compatibility for rows written before the lockout_until column existed.
                if ( $lockout_until <= 0 && $fail_count > 0 && ( 0 === $fail_count % $login_fails_allowed ) ) {
                    $legacy_period = ( $lockout_count >= $login_lockout_maxcount )
                        ? $asenha_limit_login['extended_lockout_period']
                        : $asenha_limit_login['default_lockout_period'];
                    $lockout_until = $last_fail_on + $legacy_period;
                }

                // Enforce the persisted lockout_until timestamp directly instead of checking
                // fail_count % login_fails_allowed == 0, so parallel failed attempts that push
                // fail_count past a threshold multiple cannot defeat the lockout window.
                if ( $lockout_until > 0 ) {

                    $asenha_limit_login['maybe_lockout'] = true;

                    // Has reached max / gone beyond number of lockouts allowed?
                    if ( $lockout_count >= $login_lockout_maxcount ) {
                        $asenha_limit_login['extended_lockout'] = true;
                        $lockout_period = $asenha_limit_login['extended_lockout_period'];
                    } else {
                        $asenha_limit_login['extended_lockout'] = false;
                        $lockout_period = $asenha_limit_login['default_lockout_period'];
                    }

                    $asenha_limit_login['lockout_period'] = $lockout_period;

                    $now = time();

                    // User/visitor is still within the lockout period
                    if ( $now < $lockout_until ) {

                        $asenha_limit_login['within_lockout_period'] = true;
                        $asenha_limit_login['lockout_period_remaining'] = $lockout_until - $now;

                        return new WP_Error( 'ip_address_blocked', $this->get_lockout_error_message() );

                    } else { // User/visitor is no longer within the lockout period

                        $asenha_limit_login['within_lockout_period'] = false;

                        if ( $lockout_count >= $login_lockout_maxcount ) {

                            // Remove the DB log entry for the current IP address. i.e. release from extended lockout

                            $where = array( 'ip_address' => $ip_address );
                            $where_format = array( '%s' );

                            // Delete existing data in the database
                            $wpdb->delete(
                                $table_name,
                                $where,
                                $where_format
                            );

                        }

                        return $user_or_error;

                    }

                } else {

                    $asenha_limit_login['maybe_lockout'] = false;

                    return $user_or_error;

                }

            } else { // IP address has not been recorded in the database.

                return $user_or_error;

            }
            
        } else {  // IP is whitelisted
            return $user_or_error;          
        }
    }

    /**
     * Handle login errors
     *
     * @link https://developer.wordpress.org/reference/classes/wp_error/#methods
     * @since 2.5.0
     */
    public function login_error_handler( $errors, $redirect_to ) {
        global $asenha_limit_login;

        if ( ! is_wp_error( $errors ) ) {
            return $errors;
        }

        // Same-request lockout (the 3rd failure just incremented the counter) and later
        // blocked retries both land here. Show only the lockout warning.
        if ( ! empty( $asenha_limit_login['within_lockout_period'] ) ) {
            return new WP_Error( 'ip_address_blocked', $this->get_lockout_error_message() );
        }

        $error_codes = $errors->get_error_codes();

        foreach ( $error_codes as $error_code ) {

            if ( $error_code == 'invalid_username' || $error_code == 'incorrect_password' ) {

                // Remove default error messages that may give out valueable info to hackers

                $errors->remove( 'invalid_username' ); // Outputs info that says username does not exist. May encourage login attempt with a different username instead.

                $errors->remove( 'incorrect_password' ); // Outputs info that implies username exist. May encourage login attempt with a different password.

                // Add a new error message that does not provide useful clues to hackers
                $errors->add( 'invalid_username_or_incorrect_password', '<b>' . __( 'Error:', 'admin-site-enhancements' ) . '</b> ' . __( 'Invalid username/email or incorrect password.', 'admin-site-enhancements' ) );

            }

        }

        return $errors;
    }

    /**
     * Disable login form inputs via CSS
     * 
     * @since 2.5.0
     */
    public function maybe_hide_login_form() {
        global $asenha_limit_login;

        if ( isset( $asenha_limit_login['within_lockout_period'] ) && $asenha_limit_login['within_lockout_period'] ) {

            // Hide logo, login form and the links below it
            ?>
            <script>
                document.addEventListener("DOMContentLoaded", function(event) {
                    var loginForm = document.getElementById("loginform");
                    loginForm.remove();
                });
            </script>
            <style type="text/css">

                body.login {
                    background:#f6d6d7;
                }

                #login h1,
                #loginform,
                #login #nav,
                #backtoblog,
                .language-switcher { 
                    display: none; 
                }

                @media screen and (max-height: 550px) {

                    #login {
                        padding: 80px 0 20px !important;
                    }

                }

            </style>
            <?php
        }
    }

    /**
     * Add login error message on top of the login form
     *
     * @since 2.5.0
     */
    public function add_failed_login_message( $message ) {
        global $asenha_limit_login;

        if ( isset( $_REQUEST['failed_login'] ) && $_REQUEST['failed_login'] == 'true' ) {

            if ( ! is_null( $asenha_limit_login ) && isset( $asenha_limit_login['within_lockout_period'] ) && ! $asenha_limit_login['within_lockout_period'] ) {

                $message = '<div id="login_error" class="notice notice-error"><b>' . __( 'Error:', 'admin-site-enhancements' ) . '</b> ' . __( 'Invalid username/email or incorrect password.', 'admin-site-enhancements' ) . '</div>';

            }

        }

        return $message;
    }
    
    /**
     * Log failed login attempts
     *
     * @since 2.5.0
     */
    public function log_failed_login( $username ) {
        global $wpdb, $asenha_limit_login;

        // wp_signon() fires wp_login_failed for every authenticate WP_Error,
        // including our own lockout. Do not count blocked retries so locked-out
        // requests do not inflate fail_count or extend the window prematurely.
        if ( ! empty( $asenha_limit_login['within_lockout_period'] ) ) {
            return;
        }

        $table_name = $wpdb->prefix . 'asenha_failed_logins';

        $this->maybe_upgrade_failed_logins_log_table();

        $ip_address              = isset( $asenha_limit_login['ip_address'] ) ? $asenha_limit_login['ip_address'] : '';
        $request_uri             = isset( $asenha_limit_login['request_uri'] ) ? $asenha_limit_login['request_uri'] : '';
        $login_fails_allowed     = isset( $asenha_limit_login['login_fails_allowed'] ) ? $asenha_limit_login['login_fails_allowed'] : 3;
        $login_lockout_maxcount  = isset( $asenha_limit_login['login_lockout_maxcount'] ) ? $asenha_limit_login['login_lockout_maxcount'] : 3;
        $default_lockout_period  = isset( $asenha_limit_login['default_lockout_period'] ) ? (int) $asenha_limit_login['default_lockout_period'] : 60 * 15;
        $extended_lockout_period = isset( $asenha_limit_login['extended_lockout_period'] ) ? (int) $asenha_limit_login['extended_lockout_period'] : 24 * 60 * 60;

        $login_fails_allowed    = max( 1, (int) $login_fails_allowed ); // Defensive: never divide by zero.
        $login_lockout_maxcount = max( 1, (int) $login_lockout_maxcount );

        $username    = $this->truncate_failed_login_db_string( $username );
        $request_uri = $this->truncate_failed_login_db_string( $request_uri );

        // Time stamps
        $unixtime = time();
        if ( function_exists( 'wp_date' ) ) {
            $datetime_wp = wp_date( 'Y-m-d H:i:s', $unixtime );
        } else {
            $datetime_wp = date_i18n( 'Y-m-d H:i:s', $unixtime );
        }

        $default_lockout_until  = $unixtime + $default_lockout_period;
        $extended_lockout_until = $unixtime + $extended_lockout_period;

        $initial_lockout_count = ( 1 >= $login_fails_allowed ) ? 1 : 0;
        $initial_lockout_until = 0;
        if ( $initial_lockout_count > 0 ) {
            $initial_lockout_until = ( $initial_lockout_count >= $login_lockout_maxcount ) ? $extended_lockout_until : $default_lockout_until;
        }

        // Atomically insert a fresh row for this IP, or update fail_count, lockout_count,
        // and lockout_until in a single statement serialized by the UNIQUE (ip_address)
        // row lock. Column update order matters across MySQL (left-to-right new values)
        // and SQLite (pre-update values): lockout_until and lockout_count are evaluated
        // BEFORE fail_count is incremented, and info BEFORE username is overwritten, so
        // both drivers read identical pre-update values.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $db_result = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO `{$table_name}`
                    ( ip_address, username, fail_count, lockout_count, request_uri, unixtime, lockout_until, datetime_wp, info )
                VALUES ( %s, %s, 1, %d, %s, %d, %d, %s, '' )
                ON DUPLICATE KEY UPDATE
                    info          = CASE WHEN username = VALUES( username ) THEN info ELSE %s END,
                    username      = VALUES( username ),
                    lockout_until = CASE
                        WHEN ( fail_count + 1 ) >= ( ( lockout_count + 1 ) * %d ) THEN
                            CASE
                                WHEN ( lockout_count + 1 ) >= %d THEN %d
                                ELSE %d
                            END
                        ELSE lockout_until
                    END,
                    lockout_count = CASE
                        WHEN ( fail_count + 1 ) >= ( ( lockout_count + 1 ) * %d ) THEN lockout_count + 1
                        ELSE lockout_count
                    END,
                    fail_count    = fail_count + 1,
                    request_uri   = VALUES( request_uri ),
                    unixtime      = VALUES( unixtime ),
                    datetime_wp   = VALUES( datetime_wp )",
                $ip_address,
                $username,
                $initial_lockout_count,
                $request_uri,
                $unixtime,
                $initial_lockout_until,
                $datetime_wp,
                self::INFO_MULTIPLE_USERNAMES,
                $login_fails_allowed,
                $login_lockout_maxcount,
                $extended_lockout_until,
                $default_lockout_until,
                $login_fails_allowed
            )
        );

        if ( false === $db_result ) {
            $this->maybe_log_failed_login_db_error( 'upsert' );
        }

        // Read back the authoritative, post-increment state committed under the row lock.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare( "SELECT fail_count, lockout_count, lockout_until FROM `{$table_name}` WHERE `ip_address` = %s", $ip_address ),
            ARRAY_A
        );

        $new_fail_count    = isset( $row['fail_count'] ) ? (int) $row['fail_count'] : 0;
        $new_lockout_count = isset( $row['lockout_count'] ) ? (int) $row['lockout_count'] : 0;
        $new_lockout_until = isset( $row['lockout_until'] ) ? (int) $row['lockout_until'] : 0;

        // Update the global so the login-page UI reflects the fresh state.
        $asenha_limit_login['fail_count']    = $new_fail_count;
        $asenha_limit_login['lockout_count'] = $new_lockout_count;

        // The authenticate gate ran before this increment, so within_lockout_period is
        // still false on the request(s) that hit or race past the threshold. Mark it now
        // whenever lockout_until is in the future so the lockout screen renders immediately.
        if ( $new_lockout_until > $unixtime ) {
            $this->mark_within_lockout_period( $new_lockout_count, $unixtime, $new_lockout_until );
        }
    }

    /**
     * Block Application Password authentication before credentials are checked
     * when the current IP is already locked out.
     *
     * WordPress authenticates REST API Basic Auth via wp_validate_application_password()
     * on determine_current_user, bypassing wp_authenticate() and wp_login_failed.
     * Returning false here stops wp_authenticate_application_password() before user
     * lookup and password hashing, while recording a 429 WP_Error for rest_authentication_errors.
     *
     * Hooked to application_password_is_api_request.
     *
     * @since 9.5.2
     * @param bool $is_api_request Whether WordPress considers this an API request.
     * @return bool
     */
    public function maybe_block_locked_out_application_password( $is_api_request ) {
        $this->application_password_lockout_error = null;

        if ( ! $is_api_request ) {
            return $is_api_request;
        }

        if ( ! isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) ) {
            return $is_api_request;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized below; never output raw.
        $username = is_string( $_SERVER['PHP_AUTH_USER'] ) ? sanitize_text_field( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) ) : '';
        $result   = $this->maybe_allow_login( null, $username, '' );

        if ( is_wp_error( $result ) && 'ip_address_blocked' === $result->get_error_code() ) {
            $this->application_password_lockout_error = new WP_Error(
                'ip_address_blocked',
                wp_strip_all_tags( $result->get_error_message() ),
                array( 'status' => 429 )
            );

            return false;
        }

        return $is_api_request;
    }

    /**
     * Defense-in-depth Application Password lockout check in case another filter
     * re-enables application_password_is_api_request after priority 999.
     *
     * Hooked to wp_authenticate_application_password_errors.
     *
     * @since 9.5.2
     * @param WP_Error     $error Validation error bag.
     * @param \WP_User|null $user  Authenticating user.
     */
    public function block_locked_out_application_password_errors( $error, $user = null ) {
        if ( ! is_wp_error( $error ) ) {
            return;
        }

        $username = ( $user instanceof \WP_User ) ? $user->user_login : '';
        $result   = $this->maybe_allow_login( null, $username, '' );

        if ( is_wp_error( $result ) && 'ip_address_blocked' === $result->get_error_code() ) {
            $error->add(
                'ip_address_blocked',
                wp_strip_all_tags( $result->get_error_message() ),
                array( 'status' => 429 )
            );
            $this->application_password_lockout_error = new WP_Error(
                'ip_address_blocked',
                wp_strip_all_tags( $result->get_error_message() ),
                array( 'status' => 429 )
            );
        }
    }

    /**
     * Record a failed REST API Application Password authentication attempt.
     *
     * Hooked to application_password_failed_authentication.
     * Skips when running inside the authenticate filter (e.g. XML-RPC / wp_authenticate()),
     * which already fires wp_login_failed and calls log_failed_login().
     *
     * @since 9.5.2
     * @param WP_Error $error Authentication failure.
     */
    public function log_failed_application_password( $error ) {
        global $asenha_limit_login;

        if ( doing_filter( 'authenticate' ) ) {
            return;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized below; never output raw.
        $username = ( isset( $_SERVER['PHP_AUTH_USER'] ) && is_string( $_SERVER['PHP_AUTH_USER'] ) )
            ? sanitize_text_field( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) )
            : '';

        if ( ! $this->is_countable_application_password_failure( $error, $username ) ) {
            return;
        }

        if ( ! is_array( $asenha_limit_login ) || empty( $asenha_limit_login['ip_address'] ) ) {
            $precheck = $this->maybe_allow_login( null, $username, '' );
            if ( is_wp_error( $precheck ) && 'ip_address_blocked' === $precheck->get_error_code() ) {
                return;
            }
        }

        $this->log_failed_login( $username );

        if ( ! empty( $asenha_limit_login['within_lockout_period'] ) ) {
            $this->application_password_lockout_error = new WP_Error(
                'ip_address_blocked',
                wp_strip_all_tags( $this->get_lockout_error_message() ),
                array( 'status' => 429 )
            );
        }
    }

    /**
     * Whether a failed Application Password authentication should count as a failed login.
     *
     * WordPress tries Application Password authentication on every REST / XML-RPC request
     * that carries HTTP Basic credentials and has no logged-in user. On a site behind
     * server-level HTTP Basic Auth (e.g. a staging site with htpasswd), or one receiving
     * API calls with another service's Basic credentials, those are not WordPress logins
     * at all. Counting them would lock ordinary visitors out of the login page.
     *
     * Only failures that could be a guess at a real Application Password are counted:
     * the username or email resolves to a user, Application Passwords are available for
     * that user, and the user has at least one Application Password.
     *
     * @since 9.5.2
     * @param WP_Error|mixed $error    Authentication failure.
     * @param string         $username Sanitized Basic Auth username.
     * @return bool
     */
    private function is_countable_application_password_failure( $error, $username ) {
        if ( is_wp_error( $error ) ) {
            $not_countable = array(
                'ip_address_blocked',
                'application_passwords_disabled',
                'application_passwords_disabled_for_user',
                'invalid_username',
                'invalid_email',
            );

            if ( in_array( $error->get_error_code(), $not_countable, true ) ) {
                return false;
            }
        }

        if ( '' === $username || ! class_exists( '\WP_Application_Passwords' ) ) {
            return false;
        }

        // Same lookup order as wp_authenticate_application_password().
        $user = get_user_by( 'login', $username );

        if ( ! $user && is_email( $username ) ) {
            $user = get_user_by( 'email', $username );
        }

        if ( ! $user instanceof \WP_User ) {
            return false;
        }

        $application_passwords = \WP_Application_Passwords::get_user_application_passwords( $user->ID );

        return ! empty( $application_passwords );
    }

    /**
     * Clear the IP's failed-login log after a successful Application Password authentication,
     * applying the same single-account restriction as clear_failed_login_log().
     *
     * Hooked to application_password_did_authenticate.
     *
     * @since 9.5.2
     * @param \WP_User $user Authenticated user.
     */
    public function clear_failed_login_log_on_application_password( $user ) {
        global $asenha_limit_login;

        if ( ! $user instanceof \WP_User ) {
            return;
        }

        if ( ! is_array( $asenha_limit_login ) || empty( $asenha_limit_login['ip_address'] ) ) {
            $this->maybe_allow_login( $user, $user->user_login, '' );
        }

        $this->clear_failed_login_log( $user->user_login, $user );
    }

    /**
     * Surface the 429 lockout WP_Error to REST API callers when Application Password
     * authentication was blocked or triggered a lockout on this request.
     *
     * Hooked to rest_authentication_errors at priority 85 (ahead of core's
     * rest_application_password_check_errors at priority 90).
     *
     * @since 9.5.2
     * @param WP_Error|null|true $result Existing REST authentication result.
     * @return WP_Error|null|true
     */
    public function maybe_return_application_password_lockout_error( $result ) {
        global $asenha_limit_login;

        if ( ! empty( $result ) ) {
            return $result;
        }

        if ( $this->application_password_lockout_error instanceof WP_Error ) {
            return $this->application_password_lockout_error;
        }

        if ( isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] )
            && is_array( $asenha_limit_login )
            && ! empty( $asenha_limit_login['within_lockout_period'] )
        ) {
            return new WP_Error(
                'ip_address_blocked',
                wp_strip_all_tags( $this->get_lockout_error_message() ),
                array( 'status' => 429 )
            );
        }

        return $result;
    }

    /**
     * Clear cached Application Password lockout error state (used in tests).
     *
     * @since 9.5.2
     */
    public function reset_application_password_lockout_state() {
        $this->application_password_lockout_error = null;
    }

    /**
     * Clear the failed login attempts log of the current IP after a successful login.
     *
     * The log has one row per IP. The row is cleared only when every failure recorded
     * on it was for the account that just logged in (by username or email). If the IP
     * also failed for another account, the row is kept: otherwise anyone with an
     * account, e.g. a Subscriber, could reset the counter between guesses against
     * another account's password.
     *
     * @since 2.5.0
     * @since 9.3.4 Only clears the row of the account that logged in.
     * @param string       $user_login Username of the user who logged in.
     * @param WP_User|null $user       The user who logged in.
     */
    public function clear_failed_login_log( $user_login = '', $user = null ) {
        global $wpdb, $asenha_limit_login;

        if ( ! $user instanceof \WP_User ) {
            $user = ( '' !== (string) $user_login ) ? get_user_by( 'login', $user_login ) : false;
        }

        if ( ! $user instanceof \WP_User ) {
            return;
        }

        $table_name = $wpdb->prefix . 'asenha_failed_logins';
        $ip_address = isset( $asenha_limit_login['ip_address'] ) ? $asenha_limit_login['ip_address'] : '';

        if ( '' === $ip_address ) {
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare( "SELECT username, info FROM `{$table_name}` WHERE `ip_address` = %s", $ip_address ),
            ARRAY_A
        );

        if ( empty( $row ) ) {
            return;
        }

        // Failures for other accounts were recorded for this IP. Keep counting them.
        if ( isset( $row['info'] ) && self::INFO_MULTIPLE_USERNAMES === $row['info'] ) {
            return;
        }

        $logged_username = $this->normalize_failed_login_username( isset( $row['username'] ) ? $row['username'] : '' );
        $own_usernames   = array(
            $this->normalize_failed_login_username( $user->user_login ),
            $this->normalize_failed_login_username( $user->user_email ),
        );

        if ( '' === $logged_username || ! in_array( $logged_username, $own_usernames, true ) ) {
            return;
        }

        // Remove the DB log entry for the current IP address.
        $wpdb->delete(
            $table_name,
            array( 'ip_address' => $ip_address ),
            array( '%s' )
        );
    }

    /**
     * Normalize a username or email for comparison with the failed logins log.
     *
     * @since 9.3.4
     * @param string $value Username or email.
     * @return string
     */
    private function normalize_failed_login_username( $value ) {
        $value = $this->truncate_failed_login_db_string( $value );

        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value ) : strtolower( $value );
    }

    /**
     * Trigger scheduling of failed login attempts log clean up event.
     *
     * @since 7.1.1
     */
    public function trigger_clear_or_schedule_log_clean_up_by_amount( $option_name ) {
        if ( ASENHA_SLUG_U === $option_name ) {
            $this->clear_or_schedule_log_clean_up_by_amount();
        }
    }

    /**
     * Schedule failed login attempts log clean up event
     * 
     * @link https://plugins.trac.wordpress.org/browser/lana-email-logger/tags/1.1.0/lana-email-logger.php#L750
     * @since 7.8.3
     */
    public function clear_or_schedule_log_clean_up_by_amount() {
        $options = get_option( ASENHA_SLUG_U, array() );
        $limit_login_attempts = isset( $options['limit_login_attempts'] ) ? $options['limit_login_attempts'] : false;
        $failed_login_attempts_log_schedule_cleanup_by_amount = isset( $options['failed_login_attempts_log_schedule_cleanup_by_amount'] ) ? $options['failed_login_attempts_log_schedule_cleanup_by_amount'] : false;
        
        // If module or scheduled clean up is not enabled, clear the schedule.
        if ( ! $limit_login_attempts || ! $failed_login_attempts_log_schedule_cleanup_by_amount ) {
            wp_clear_scheduled_hook( 'asenha_failed_login_attempts_log_cleanup_by_amount' );
            return;            
        }
        
        // If there's no next scheduled clean up event, let's schedule one
        if ( ! wp_next_scheduled( 'asenha_failed_login_attempts_log_cleanup_by_amount' ) ) {
            wp_schedule_event( time(), 'hourly', 'asenha_failed_login_attempts_log_cleanup_by_amount' );
        }
    }

    /**
     * Perform clean up of failed login attempts log by the amount of entries to keep
     * 
     * @link https://plugins.trac.wordpress.org/browser/lana-email-logger/tags/1.1.0/lana-email-logger.php#L768
     * @since 7.8.3
     */
    public function perform_failed_login_attempts_log_clean_up_by_amount() {
        global $wpdb;
        
        $options = get_option( ASENHA_SLUG_U, array() );
        $limit_login_attempts = isset( $options['limit_login_attempts'] ) ? $options['limit_login_attempts'] : false;
        $failed_login_attempts_log_schedule_cleanup_by_amount = isset( $options['failed_login_attempts_log_schedule_cleanup_by_amount'] ) ? $options['failed_login_attempts_log_schedule_cleanup_by_amount'] : false;
        $failed_login_attempts_log_entries_amount_to_keep = 1000;
        
        // Bail and clear any orphan schedule if clean up should not run.
        if ( ! $limit_login_attempts || ! $failed_login_attempts_log_schedule_cleanup_by_amount ) {
            wp_clear_scheduled_hook( 'asenha_failed_login_attempts_log_cleanup_by_amount' );
            return;
        }

        $table_name = $wpdb->prefix . 'asenha_failed_logins';

        // Maybe create table if it does not exist yet, e.g. module enabled but no login attempt yet.
        $query = $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) );

        if ( $wpdb->get_var( $query ) === $table_name ) {
            // Table already exists, do nothing.
        } else {
            $activation = new Activation();
            $activation->create_failed_logins_log_table( false );
        }
        
        $wpdb->query( "DELETE failed_login_entries FROM " . $table_name . " 
                        AS failed_login_entries JOIN ( SELECT id FROM " . $table_name . " ORDER BY id DESC LIMIT 1 OFFSET " . $failed_login_attempts_log_entries_amount_to_keep . " ) 
                        AS failed_login_entries_limit ON failed_login_entries.id <= failed_login_entries_limit.id;" );
    }

}