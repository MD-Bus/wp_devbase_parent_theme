<?php
// Covers inc/theme-settings/security/login-code.php: the emailed code after the password, when it is asked, and who never is.

class Test_Login_Code extends WP_UnitTestCase {

	private $user;
	private $mails = array();
	private $mail_works = true;

	public function set_up() {
		parent::set_up();
		$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
		$_POST                  = array();
		$_COOKIE                = array();
		$this->mails            = array();
		$this->mail_works       = true;
		$this->user             = self::factory()->user->create_and_get( array( 'user_login' => 'jane', 'user_pass' => 'right-password', 'user_email' => 'jane@example.org', 'role' => 'editor' ) );
		add_filter( 'pre_wp_mail', array( $this, 'mail' ), 10, 2 );
		add_filter( 'send_auth_cookies', '__return_false' );
		add_filter( 'wp_doing_ajax', '__return_true' ); // The answer without a redirect.
		update_field( 'login_code_enabled', 1, 'option' );
		update_option( 'devbase_login_code_confirmed', devbase_login_code_fingerprint() );
	}

	public function tear_down() {
		$_POST   = array();
		$_COOKIE = array();
		update_field( 'login_code_enabled', 0, 'option' );
		delete_option( 'devbase_login_code_confirmed' );
		delete_field( 'login_code_max_wrong', 'option' );
		parent::tear_down();
	}

	public function mail( $pre, $atts ) {
		$this->mails[] = $atts;

		return $this->mail_works;
	}

	private function code() {
		preg_match( '/\b(\d{6})\b/', end( $this->mails )['message'], $match );

		return $match[1];
	}

	private function wrong() {
		return '000000' === $this->code() ? '111111' : '000000';
	}

	private function log_in() {
		return wp_authenticate( 'jane', 'right-password' );
	}

	public function test_a_right_password_alone_does_not_log_in() {
		$this->assertWPError( $this->log_in() );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'jane@example.org', $this->mails[0]['to'] );
		$this->assertSame( 0, did_action( 'wp_login' ) );
		$this->assertSame( $this->user->ID, devbase_login_code_pending_user()->ID );
	}

	public function test_a_wrong_password_sends_nothing() {
		$this->assertWPError( wp_authenticate( 'jane', 'wrong' ) );
		$this->assertCount( 0, $this->mails );
	}

	public function test_it_is_not_a_failed_login() {
		$failed = did_action( 'wp_login_failed' );
		$this->log_in();
		$this->assertSame( $failed, did_action( 'wp_login_failed' ) );
	}

	public function test_the_code_works_once() {
		$this->log_in();
		$this->assertIsArray( devbase_login_code_check( $this->user, ' ' . $this->code() . ' ' ) );
		$this->assertWPError( devbase_login_code_check( $this->user, $this->code() ) );
		$this->assertNull( devbase_login_code_pending_user() );
	}

	public function test_wrong_codes_run_out_and_a_new_login_does_not_reset_them() {
		$this->log_in();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 'devbase_login_code_wrong', devbase_login_code_check( $this->user, $this->wrong() )->get_error_code() );
		}
		$this->assertSame( 'devbase_login_code_limit', devbase_login_code_check( $this->user, $this->code() )->get_error_code() );
		$this->log_in();
		$this->assertCount( 1, $this->mails );
	}

	public function test_the_number_of_wrong_codes_is_a_setting_within_limits() {
		$this->assertSame( 5, devbase_login_code_max_wrong() );
		foreach ( array( '8' => 8, '1' => 3, '-4' => 3, '500' => 20, 'x' => 5 ) as $saved => $used ) {
			update_field( 'login_code_max_wrong', $saved, 'option' );
			$this->assertSame( $used, devbase_login_code_max_wrong(), (string) $saved );
		}

		update_field( 'login_code_max_wrong', 3, 'option' );
		$this->log_in();
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 'devbase_login_code_wrong', devbase_login_code_check( $this->user, $this->wrong() )->get_error_code() );
		}
		$this->assertSame( 'devbase_login_code_limit', devbase_login_code_check( $this->user, $this->code() )->get_error_code() );
		$this->assertSame( 'devbase_login_code_limit', devbase_login_code_send( $this->user, devbase_login_code_state( $this->user->ID ) )->get_error_code() );
	}

	public function test_a_new_code_replaces_the_earlier_one() {
		$this->log_in();
		$first = $this->code();
		$this->assertTrue( devbase_login_code_send( $this->user, devbase_login_code_state( $this->user->ID ) ) );
		if ( $first !== $this->code() ) {
			$this->assertWPError( devbase_login_code_check( $this->user, $first ) );
		}
		$this->assertIsArray( devbase_login_code_check( $this->user, $this->code() ) );
	}

	public function test_an_expired_code_is_refused() {
		$this->log_in();
		update_user_meta( $this->user->ID, DEVBASE_LOGIN_CODE_META, array_merge( devbase_login_code_state( $this->user->ID ), array( 'expires' => time() - 1 ) ) );
		$this->assertSame( 'devbase_login_code_expired', devbase_login_code_check( $this->user, $this->code() )->get_error_code() );
	}

	public function test_changing_the_password_ends_a_login_in_progress() {
		$this->log_in();
		wp_set_password( 'another', $this->user->ID );
		$this->assertNull( devbase_login_code_pending_user() );
	}

	public function test_a_remembered_browser_is_asked_again_on_a_new_network_only() {
		devbase_login_code_remember_device( $this->user );
		$this->assertInstanceOf( WP_User::class, $this->log_in() );

		$_SERVER['REMOTE_ADDR'] = '198.51.100.99'; // Same network.
		$this->assertInstanceOf( WP_User::class, $this->log_in() );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
		$this->assertWPError( $this->log_in() );

		devbase_login_code_remember_device( $this->user ); // Both are known now.
		$this->assertInstanceOf( WP_User::class, $this->log_in() );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
		$this->assertInstanceOf( WP_User::class, $this->log_in() );
	}

	public function test_an_expired_forged_or_borrowed_device_cookie_is_worth_nothing() {
		$name  = DEVBASE_LOGIN_CODE_DEVICE_COOKIE . $this->user->ID;
		$here  = array( devbase_login_code_this_network() );
		$other = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
		$later = time() + DAY_IN_SECONDS;
		foreach ( array( devbase_login_code_device_value( $this->user, time() - 1, $here ), $later . '.' . $here[0] . '.' . str_repeat( 'a', 64 ), devbase_login_code_device_value( $other, $later, $here ), array( 'x' ) ) as $value ) {
			$_COOKIE[ $name ] = $value;
			$this->assertTrue( devbase_login_code_needed( $this->user ) );
		}
		$_COOKIE[ $name ] = devbase_login_code_device_value( $this->user, $later, $here );
		$this->assertFalse( devbase_login_code_needed( $this->user ) );
		wp_set_password( 'another', $this->user->ID );
		$this->assertTrue( devbase_login_code_needed( get_userdata( $this->user->ID ) ) );
	}

	public function test_ipv6_addresses_of_one_network_are_the_same() {
		$this->assertSame( devbase_login_code_network( '2001:db8:1:2::1' ), devbase_login_code_network( '2001:db8:1:2:ffff::9' ) );
		$this->assertNotSame( devbase_login_code_network( '2001:db8:1:2::1' ), devbase_login_code_network( '2001:db8:1:3::1' ) );
	}

	public function test_customers_are_not_asked() {
		$this->user->set_role( 'subscriber' );
		$this->assertInstanceOf( WP_User::class, $this->log_in() );
	}

	public function test_a_session_cookie_is_not_asked() {
		$this->assertSame( $this->user, devbase_login_code_authenticate( $this->user, '', '' ) );
	}

	public function test_one_click_login_is_not_asked() {
		devbase_remote_login_start_session( $this->user, 'dev', '192.0.2.1' );
		$this->assertSame( $this->user->ID, get_current_user_id() );
		$this->assertCount( 0, $this->mails );
		$this->assertSame( '', get_user_meta( $this->user->ID, DEVBASE_LOGIN_CODE_META, true ) );
	}

	public function test_a_copy_on_another_domain_and_another_2fa_plugin_pause_it() {
		update_option( 'devbase_login_code_confirmed', 'live.example' );
		$this->assertInstanceOf( WP_User::class, $this->log_in() );
		update_option( 'devbase_login_code_confirmed', devbase_login_code_fingerprint() );
		update_option( 'active_plugins', array( 'two-factor/two-factor.php' ) );
		$this->assertInstanceOf( WP_User::class, $this->log_in() );
	}

	public function test_switching_it_on_takes_a_code_that_arrived() {
		delete_option( 'devbase_login_code_confirmed' );
		$this->assertStringContainsString( 'jane@example.org', devbase_login_code_confirm( $this->user, '' ) );
		$this->assertFalse( devbase_login_code_active() );
		$this->assertNotSame( '', devbase_login_code_confirm( $this->user, $this->wrong() ) );
		$this->assertSame( '', devbase_login_code_confirm( $this->user, $this->code() ) );
		$this->assertSame( '', devbase_login_code_confirm( $this->user, $this->code() ) ); // SCF asks twice.
		$this->assertTrue( devbase_login_code_active() );
	}

	public function test_broken_email_lets_the_login_go_on_and_says_so() {
		$this->mail_works = false;
		$this->assertInstanceOf( WP_User::class, $this->log_in() );
		$this->assertStringContainsString( 'Email is not working', devbase_login_code_status() );
		$this->mail_works = true;
		$this->assertWPError( $this->log_in() );
		$this->assertSame( '', devbase_login_code_status() );
	}

	public function test_a_person_without_an_address_is_let_in() {
		global $wpdb;
		$wpdb->update( $wpdb->users, array( 'user_email' => '' ), array( 'ID' => $this->user->ID ) );
		clean_user_cache( $this->user->ID );
		$this->assertInstanceOf( WP_User::class, $this->log_in() );
	}

	public function test_too_many_codes_is_not_broken_email() {
		$this->mail_works = true;
		update_user_meta( $this->user->ID, DEVBASE_LOGIN_CODE_META, array( 'hour' => time(), 'sent' => DEVBASE_LOGIN_CODE_MAX ) );
		$this->assertWPError( $this->log_in() );
	}

	public function test_changed_email_settings_pause_it() {
		update_field( 'smtp_host', 'other.example', 'option' );
		$this->assertInstanceOf( WP_User::class, $this->log_in() );
		$this->assertStringContainsString( 'Paused', devbase_login_code_status() );
		update_field( 'smtp_host', '', 'option' );
		$this->assertWPError( $this->log_in() );
	}

	public function test_it_cannot_be_switched_on_when_email_fails() {
		delete_option( 'devbase_login_code_confirmed' );
		$this->mail_works = false;
		$this->assertStringContainsString( 'could not be sent', devbase_login_code_confirm( $this->user, '' ) );
		$this->assertFalse( devbase_login_code_active() );
	}
}
