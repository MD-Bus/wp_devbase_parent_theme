<?php
// Covers inc/theme-settings/security/login.php and login-check.php: the CAPTCHA on the login pages, that nothing walks
// around it, and that a broken CAPTCHA locks nobody out.

class Test_Login_Captcha extends WP_UnitTestCase {

	private $answer   = array();
	private $requests = 0;
	private $failed   = 0;
	private $actions;

	public function set_up() {
		parent::set_up();
		self::factory()->user->create( array( 'user_login' => 'jane', 'user_pass' => 'right-password', 'user_email' => 'jane@example.org' ) );

		$this->actions = $GLOBALS['wp_actions'];
		$_POST         = array();
		delete_transient( 'devbase_login_captcha_provider' );

		add_filter( 'pre_http_request', array( $this, 'provider' ), 10, 3 );
		add_action( 'wp_login_failed', array( $this, 'count_failed' ) );
	}

	public function tear_down() {
		$GLOBALS['wp_actions'] = $this->actions;
		$_POST                 = array();
		foreach ( array( 'turnstile_enabled', 'turnstile_site_key', 'turnstile_secret_key', 'recaptcha_enabled', 'recaptcha_site_key', 'recaptcha_secret_key', 'recaptcha_min_score', 'login_captcha_enabled' ) as $name ) {
			update_field( $name, '', 'option' );
		}
		delete_option( 'devbase_login_captcha_check' );
		delete_transient( 'devbase_login_captcha_provider' );
		parent::tear_down();
	}

	public function provider( $preempt, $args, $url ) {
		if ( false === strpos( $url, 'siteverify' ) ) {
			return $preempt;
		}
		++$this->requests;

		return is_wp_error( $this->answer ) ? $this->answer : array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => is_string( $this->answer ) ? $this->answer : wp_json_encode( $this->answer ) );
	}

	public function count_failed() {
		++$this->failed;
	}

	private function protect( $provider = 'turnstile' ) {
		update_field( $provider . '_enabled', 1, 'option' );
		update_field( $provider . '_site_key', 'site-key', 'option' );
		update_field( $provider . '_secret_key', 'secret', 'option' );
		update_field( 'login_captcha_enabled', 1, 'option' );
		$this->pass();
		$this->assertTrue( devbase_login_captcha_run_check( 'check-token' ) );
		$this->assertTrue( devbase_login_captcha_active() );
		$this->requests = 0;
	}

	private function pass( $score = 0.9 ) {
		$this->answer = array( 'success' => true, 'score' => $score, 'action' => 'login' );
	}

	private function refuse( $code = 'invalid-input-response' ) {
		$this->answer = array( 'success' => false, 'error-codes' => array( $code ) );
	}

	/** Signs in as wp-login.php does. */
	private function log_in( $token, $password = 'right-password' ) {
		$GLOBALS['wp_actions']['login_init'] = 1;
		$_POST                               = array( 'log' => 'jane', 'pwd' => $password );
		if ( '' !== $token ) {
			$_POST['cf-turnstile-response'] = $token;
			$_POST['g-recaptcha-response']  = $token;
		}

		return wp_authenticate( 'jane', $password );
	}

	private function assert_refused( $result ) {
		$this->assertWPError( $result );
		$this->assertStringContainsString( devbase_login_captcha_message(), $result->get_error_message() );
	}

	public function test_it_is_off_until_switched_on() {
		$this->protect();
		update_field( 'login_captcha_enabled', 0, 'option' );

		$this->assertSame( '', devbase_login_captcha_widget() );
		$this->assertInstanceOf( WP_User::class, $this->log_in( '' ) );
		$this->assertSame( 0, $this->requests );
	}

	public function test_the_switch_alone_does_nothing_before_the_check_has_passed() {
		$this->protect();
		delete_option( 'devbase_login_captcha_check' );

		$this->assertFalse( devbase_login_captcha_active() );
		$this->assertInstanceOf( WP_User::class, $this->log_in( '' ) );
	}

	public function test_new_keys_or_another_domain_pause_it() {
		$this->protect();
		update_field( 'turnstile_secret_key', 'other', 'option' );
		$this->assertFalse( devbase_login_captcha_active() );

		update_field( 'turnstile_secret_key', 'secret', 'option' );
		$this->assertTrue( devbase_login_captcha_active() );

		add_filter( 'site_url', function () { return 'https://staging.example.net'; } );
		$this->assertFalse( devbase_login_captcha_active() );
	}

	public function test_a_failed_check_is_not_remembered() {
		$this->protect();
		delete_option( 'devbase_login_captcha_check' );

		$this->refuse();
		$this->assertSame( 'refused', devbase_login_captcha_run_check( 'x1' )->get_error_code() );
		$this->refuse( 'invalid-input-secret' );
		$this->assertSame( 'unavailable', devbase_login_captcha_run_check( 'x2' )->get_error_code() );
		$this->assertFalse( devbase_login_captcha_checked() );
	}

	public function test_an_administrator_with_a_low_score_cannot_turn_it_on_against_themselves() {
		$this->protect( 'recaptcha' );
		delete_option( 'devbase_login_captcha_check' );
		$this->pass( 0.1 );

		$this->assertSame( 'score', devbase_login_captcha_run_check( 'x3' )->get_error_code() );
		$this->assertFalse( devbase_login_captcha_active() );
	}

	public function test_a_good_token_logs_in_with_the_right_password_only() {
		$this->protect();

		$this->assertInstanceOf( WP_User::class, $this->log_in( 'good-1' ) );
		$this->assertWPError( $this->log_in( 'good-2', 'wrong' ) );
		$this->assertSame( 1, $this->failed, 'A wrong password still counts towards the login limit.' );
	}

	public function test_a_refused_or_missing_token_stops_the_right_password_and_counts_as_no_failed_login() {
		$this->protect();
		$this->refuse();

		$this->assert_refused( $this->log_in( 'bad-1' ) );
		$this->assert_refused( $this->log_in( '' ) );
		$this->assert_refused( $this->log_in( '', 'wrong' ) ); // Says nothing about the password.
		$this->assertSame( 0, $this->failed );
	}

	public function test_another_action_of_the_login_page_does_not_walk_around_it() {
		$this->protect();
		$this->refuse();
		$_REQUEST['action'] = 'entered_recovery_mode';
		$result             = $this->log_in( '' );
		unset( $_REQUEST['action'] );

		$this->assert_refused( $result );
	}

	public function test_the_token_is_asked_about_once_per_request() {
		$this->protect();
		$this->log_in( 'once' );
		$this->log_in( 'once' );

		$this->assertSame( 1, $this->requests );
	}

	/** @dataProvider breakdowns */
	public function test_a_provider_breakdown_lets_people_in( $answer, $id ) {
		$this->protect();
		$this->answer = 'wp_error' === $answer ? new WP_Error( 'http', 'timeout' ) : $answer;

		$this->assertInstanceOf( WP_User::class, $this->log_in( 'down-' . $id ) );
		$this->assertInstanceOf( WP_User::class, $this->log_in( '' ), 'The browser could not get a token either.' );
	}

	public function breakdowns() {
		return array(
			'no answer'     => array( 'wp_error', 1 ),
			'an error page' => array( '<html>502</html>', 2 ),
			'our key'       => array( array( 'success' => false, 'error-codes' => array( 'invalid-input-secret' ) ), 3 ),
		);
	}

	public function test_a_malformed_token_is_refused_and_cannot_pass_for_a_breakdown() {
		$this->protect();
		$this->answer = new WP_Error( 'http', 'too large' );

		$this->assert_refused( $this->log_in( str_repeat( 'a', 9000 ) ) );
		$this->assertSame( 0, $this->requests );
	}

	public function test_recaptcha_asks_less_of_a_login_than_of_a_form() {
		$this->protect( 'recaptcha' );
		$this->assertStringContainsString( 'data-action="login"', devbase_login_captcha_widget() );

		$this->pass( 0.3 );
		$this->assertInstanceOf( WP_User::class, $this->log_in( 'score-3' ) );
		$this->assertFalse( devbase_security_verify( 'score-3' ), 'A form keeps its own minimum and action.' );

		$this->pass( 0.2 );
		$this->assert_refused( $this->log_in( 'score-2' ) );
	}

	public function test_a_login_without_the_form_is_not_concerned() {
		$this->protect();
		$this->refuse();

		$this->assertInstanceOf( WP_User::class, wp_authenticate( 'jane', 'right-password' ) );
	}

	public function test_lost_password_and_registration_on_the_login_page() {
		$this->protect();
		$this->refuse();

		$errors = new WP_Error();
		do_action( 'lostpassword_post', $errors, false );
		$this->assertFalse( $errors->has_errors(), 'The reset an administrator sends from the Users screen.' );

		$GLOBALS['wp_actions']['login_init'] = 1;
		do_action( 'lostpassword_post', $errors, false );
		$this->assertSame( array( 'devbase_captcha' ), $errors->get_error_codes() );
		$this->assertContains( 'devbase_captcha', apply_filters( 'registration_errors', new WP_Error(), 'a', 'a@example.org' )->get_error_codes() );
	}

	public function test_woocommerce_forms() {
		$this->protect();

		foreach ( array( 'woocommerce_login_form', 'woocommerce_register_form', 'woocommerce_lostpassword_form' ) as $hook ) {
			$this->assertStringContainsString( 'cf-turnstile', get_echo( 'do_action', array( $hook ) ), $hook );
		}

		$this->refuse();
		foreach ( array( 'woocommerce_process_login_errors', 'woocommerce_process_registration_errors' ) as $hook ) {
			$this->assertSame( array( 'devbase_captcha' ), apply_filters( $hook, new WP_Error(), 'jane', 'x', 'x' )->get_error_codes(), $hook );
		}

		$_POST  = array( 'wc_reset_password' => 'true', 'user_login' => 'jane' );
		$errors = new WP_Error();
		do_action( 'lostpassword_post', $errors, false );
		$this->assertTrue( $errors->has_errors() );
	}
}
