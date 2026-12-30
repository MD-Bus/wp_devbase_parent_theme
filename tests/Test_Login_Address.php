<?php
// Covers inc/theme-settings/security/login-address.php: strangers get no login page, nobody else is stopped, and one-click
// login does not depend on it.

class Test_Login_Address extends WP_UnitTestCase {

	private $actions;
	private $uri;

	public function set_up() {
		parent::set_up();
		$this->actions = $GLOBALS['wp_actions'];
		$this->uri     = $_SERVER['REQUEST_URI'] ?? '';
		$_POST         = array();
		$_GET          = array();
		unset( $_COOKIE[ DEVBASE_LOGIN_ADDRESS_COOKIE ] );
		$this->set_permalink_structure( '/%postname%/' );
		update_field( 'login_address_enabled', 1, 'option' );
		update_field( 'login_address_slug', 'team-door', 'option' );
	}

	public function tear_down() {
		$GLOBALS['wp_actions']  = $this->actions;
		$_SERVER['REQUEST_URI'] = $this->uri;
		$_POST                  = array();
		$_GET                   = array();
		unset( $_COOKIE[ DEVBASE_LOGIN_ADDRESS_COOKIE ] );
		update_field( 'login_address_enabled', 0, 'option' );
		update_field( 'login_address_slug', '', 'option' );
		parent::tear_down();
	}

	private function allows( $action ) {
		return devbase_login_address_allows( $action, 'team-door' );
	}

	public function test_it_is_off_until_switched_on() {
		$this->assertSame( 'team-door', devbase_login_address_slug() );
		update_field( 'login_address_enabled', 0, 'option' );
		$this->assertSame( '', devbase_login_address_slug() );
	}

	public function test_the_address_is_tidied_on_save() {
		update_field( 'field_devbase_login_address_slug', ' /Team-Door/ ', 'option' );
		$this->assertSame( 'team-door', get_field( 'login_address_slug', 'option' ) );
	}

	public function test_an_unusable_stored_address_leaves_the_login_page_open() {
		foreach ( array( '', 'a b', 'x', '../up' ) as $bad ) {
			update_field( 'login_address_slug', $bad, 'option' );
			$this->assertSame( '', devbase_login_address_slug(), $bad );
		}
	}

	public function test_it_steps_aside_for_another_plugin() {
		update_option( 'active_plugins', array( 'wps-hide-login/wps-hide-login.php' ) );
		$this->assertSame( '', devbase_login_address_slug() );
		update_option( 'active_plugins', array() );
		$this->assertSame( 'team-door', devbase_login_address_slug() );
		update_option( 'admin_site_enhancements', array( 'change_login_url' => true ) );
		$this->assertSame( '', devbase_login_address_slug() );
	}

	public function test_which_addresses_can_be_chosen() {
		self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'about-us' ) );
		$this->assertSame( '', devbase_login_address_problem( 'team-door' ) );
		foreach ( array( '', 'abc', 'a_b_c_d', 'team--door', '-team', 'login', 'wp-admin', 'about-us' ) as $bad ) {
			$this->assertNotSame( '', devbase_login_address_problem( $bad ), $bad );
		}
	}

	public function test_a_stranger_gets_no_login_screen() {
		foreach ( array( 'login', 'register', 'lostpassword', 'retrievepassword', 'checkemail', 'entered_recovery_mode' ) as $action ) {
			$this->assertFalse( $this->allows( $action ), $action );
		}
	}

	public function test_everything_else_on_wp_login_goes_through() {
		foreach ( array( 'postpass', 'logout', 'rp', 'resetpass', 'confirmaction', 'confirm_admin_email', 'validate_2fa', 'devbase_relay_login' ) as $action ) {
			$this->assertTrue( $this->allows( $action ), $action );
		}
	}

	public function test_a_password_cannot_be_posted_under_another_action() {
		$_POST = array( 'log' => 'jane', 'pwd' => 'x' );
		$this->assertFalse( $this->allows( 'validate_2fa' ) );
		devbase_login_address_remember( 'team-door' );
		$this->assertTrue( $this->allows( 'validate_2fa' ) );
	}

	public function test_the_cookie_opens_the_login_page() {
		devbase_login_address_remember( 'team-door' );
		$this->assertTrue( $this->allows( 'login' ) );
		$this->assertFalse( devbase_login_address_known( 'other-door' ) );
	}

	public function test_a_forged_or_expired_cookie_does_not() {
		$later = time() + DAY_IN_SECONDS;
		foreach ( array( 'x', $later . '.' . str_repeat( 'a', 64 ), devbase_login_address_cookie_value( 'team-door', time() - 1 ), array( 'x' ) ) as $cookie ) {
			$_COOKIE[ DEVBASE_LOGIN_ADDRESS_COOKIE ] = $cookie;
			$this->assertFalse( $this->allows( 'login' ) );
		}
	}

	public function test_a_form_on_the_sites_own_page_can_log_in() {
		$html = wp_login_form( array( 'echo' => false ) );
		$this->assertSame( 1, preg_match( '/name="' . DEVBASE_LOGIN_ADDRESS_FIELD . '" value="([a-f0-9]{64})"/', $html, $match ) );
		$this->assertStringNotContainsString( 'team-door', $html );
		$_POST = array( 'log' => 'jane', 'pwd' => 'x', DEVBASE_LOGIN_ADDRESS_FIELD => $match[1] );
		$this->assertTrue( $this->allows( 'login' ) );
		$_POST[ DEVBASE_LOGIN_ADDRESS_FIELD ] = array( $match[1] );
		$this->assertFalse( $this->allows( 'login' ) );
	}

	public function test_the_address_is_recognised() {
		foreach ( array( '/team-door', '/team-door/', '/Team-Door/?redirect_to=x' ) as $uri ) {
			$this->assertTrue( devbase_login_address_matches( $uri, 'team-door' ), $uri );
		}
		foreach ( array( '/', '/team-door-2/', '/blog/team-door/', '/?team-door', '/?x=/team-door/' ) as $uri ) {
			$this->assertFalse( devbase_login_address_matches( $uri, 'team-door' ), $uri );
		}
	}

	public function test_plain_permalinks_use_a_query() {
		$this->set_permalink_structure( '' );
		$this->assertSame( home_url( '/?team-door' ), devbase_login_address_url( 'team-door' ) );
		$this->assertTrue( devbase_login_address_matches( '/?team-door&reauth=1', 'team-door' ) );
		$this->assertStringEndsWith( '/wp-login.php?reauth=1', devbase_login_address_target( '/?team-door&reauth=1', 'team-door' ) );
	}

	public function test_what_plugins_add_to_the_address_is_kept() {
		$this->assertSame( site_url( 'wp-login.php?fls_2fa=verify&login_hash=ab%2Fc', 'login' ), devbase_login_address_target( '/team-door/?fls_2fa=verify&login_hash=ab%2Fc', 'team-door' ) );
	}

	public function test_only_people_who_work_on_the_site_are_given_the_address() {
		$this->assertStringContainsString( 'wp-login.php', wp_login_url() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertStringNotContainsString( 'team-door', wp_login_url() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringContainsString( '/team-door/?redirect_to=', wp_login_url( admin_url( 'edit.php' ), true ) );
		$this->assertStringContainsString( 'reauth=1', wp_login_url( admin_url(), true ) );
	}

	public function test_logging_out_never_ends_on_a_404() {
		devbase_login_address_remember( 'team-door' );
		foreach ( array( site_url( 'wp-login.php?loggedout=true' ), admin_url( 'edit.php' ) ) as $hidden ) {
			$this->assertSame( home_url( '/' ), apply_filters( 'logout_redirect', $hidden, '', wp_get_current_user() ) );
		}
		$this->assertSame( 'https://x.test/bye', apply_filters( 'logout_redirect', 'https://x.test/bye', 'https://x.test/bye', wp_get_current_user() ) );
		update_field( 'login_address_enabled', 0, 'option' );
		$this->assertSame( admin_url(), apply_filters( 'logout_redirect', admin_url(), '', wp_get_current_user() ) );
	}

	public function test_logging_out_hides_the_login_page_again() {
		devbase_login_address_remember( 'team-door' );
		$GLOBALS['wp_actions']['login_form_logout'] = 1;
		devbase_login_address_logged_out();
		$this->assertFalse( $this->allows( 'login' ) );
	}

	public function test_logging_out_of_my_account_does_too() {
		devbase_login_address_remember( 'team-door' );
		$GLOBALS['wp']->query_vars['customer-logout'] = '';
		devbase_login_address_logged_out();
		unset( $GLOBALS['wp']->query_vars['customer-logout'] );
		$this->assertFalse( $this->allows( 'login' ) );
	}

	public function test_a_plugin_ending_a_session_mid_login_does_not() {
		devbase_login_address_remember( 'team-door' );
		unset( $GLOBALS['wp_actions']['login_form_logout'] );
		devbase_login_address_logged_out();
		$this->assertTrue( $this->allows( 'login' ) );
	}

	public function test_a_stranger_is_sent_to_the_sites_own_404() {
		$GLOBALS['action'] = 'login';
		$sent              = '';
		$catch             = function ( $location ) use ( &$sent ) {
			$sent = $location;
			throw new WPDieException( 'sent' ); // Before the exit.
		};
		$this->assertSame( 9999, has_action( 'login_init', 'devbase_login_address_guard' ) );
		add_filter( 'wp_redirect', $catch );
		try {
			devbase_login_address_guard();
		} catch ( WPDieException $e ) {
			$this->assertSame( 'sent', $e->getMessage() );
		}
		unset( $GLOBALS['action'] );
		$this->assertSame( home_url( '/not-found/' ), $sent );
		$this->go_to( $sent );
		$this->assertTrue( is_404() );
	}

	public function test_the_404_works_without_pretty_permalinks() {
		$this->set_permalink_structure( '' );
		$this->go_to( devbase_login_address_not_found_url() );
		$this->assertTrue( is_404() );
	}

	public function test_a_one_click_login_link_is_recognised_from_its_address() {
		$_GET                   = array( 'action' => 'devbase_relay_login', 'ticket' => str_repeat( 'a', 64 ) );
		$_SERVER['REQUEST_URI'] = '/wp-login.php?action=devbase_relay_login&ticket=' . $_GET['ticket'];
		$this->assertTrue( devbase_remote_login_is_link() );
		$_SERVER['REQUEST_URI'] = '/some-page/?action=devbase_relay_login&ticket=' . $_GET['ticket'];
		$this->assertFalse( devbase_remote_login_is_link() );
	}
}
