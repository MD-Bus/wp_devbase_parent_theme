<?php
// Covers inc/public-exposure.php: who may read users through the REST API, feeds without author names, and XML-RPC without its pingback methods.

class Test_Public_Exposure extends WP_UnitTestCase {

	private $author;

	public function set_up() {
		parent::set_up();
		$this->author = self::factory()->user->create( array( 'role' => 'administrator' ) );
		self::factory()->post->create( array( 'post_author' => $this->author ) ); // WordPress shows published authors to anyone.
		wp_set_current_user( 0 );
	}

	public function tear_down() {
		remove_all_filters( 'devbase/public_exposure/users' );
		remove_all_filters( 'devbase/public_exposure/feed_authors' );
		remove_all_filters( 'devbase/public_exposure/pingbacks' );
		parent::tear_down();
	}

	private function status( $route ) {
		return rest_do_request( new WP_REST_Request( 'GET', $route ) )->get_status();
	}

	public function test_a_visitor_cannot_read_users() {
		foreach ( array( '/wp/v2/users', '/wp/v2/users/' . $this->author, '/WP/v2/Users/' . $this->author ) as $route ) {
			$this->assertSame( 401, $this->status( $route ), $route );
		}
	}

	public function test_a_customer_level_account_reads_only_itself() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, $this->status( '/wp/v2/users' ) );
		$this->assertSame( 403, $this->status( '/wp/v2/users/' . $this->author ) );
		$this->assertSame( 200, $this->status( '/wp/v2/users/me' ) );
	}

	public function test_people_who_write_content_still_read_users() {
		foreach ( array( 'administrator', 'editor', 'contributor' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertSame( 200, $this->status( '/wp/v2/users/' . $this->author ), $role );
		}
	}

	public function test_other_public_routes_are_untouched() {
		$this->assertSame( 200, $this->status( '/wp/v2/posts' ) );
	}

	public function test_an_embedded_author_shows_no_name() {
		$server = rest_get_server();
		$data   = $server->response_to_data( rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts' ) ), array( 'author' ) );

		$this->assertNotEmpty( $data );
		$this->assertStringNotContainsString( get_userdata( $this->author )->display_name, wp_json_encode( $data[0]['_embedded'] ?? array() ) );
	}

	public function test_a_site_can_show_its_users_again() {
		add_filter( 'devbase/public_exposure/users', '__return_true' );

		$this->assertSame( 200, $this->status( '/wp/v2/users/' . $this->author ) );
	}

	/** The feed as WordPress prints it. */
	private function feed( $type ) {
		$this->go_to( '/?feed=' . $type );
		ob_start();
		try {
			@require ABSPATH . WPINC . '/feed-' . $type . '.php'; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- it sends headers
			return ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	public function test_feeds_name_the_site_and_not_the_author() {
		update_option( 'blogname', 'Tea & Co' );
		$name = get_userdata( $this->author )->display_name;

		foreach ( array( 'rss2', 'atom', 'rdf' ) as $type ) {
			$xml = $this->feed( $type );
			$this->assertStringNotContainsString( $name, $xml, $type );
			$this->assertMatchesRegularExpression( '#<(dc:creator|name)>(<!\[CDATA\[)?Tea &(amp|\#038);#', $xml, $type );
			$this->assertNotFalse( simplexml_load_string( $xml ), $type );
		}
	}

	public function test_pages_keep_the_author_and_a_site_can_have_it_back_in_feeds() {
		$name = get_userdata( $this->author )->display_name;

		$this->go_to( '/' );
		$this->assertSame( $name, apply_filters( 'the_author', $name ) );

		add_filter( 'devbase/public_exposure/feed_authors', '__return_true' );
		$this->assertStringContainsString( $name, $this->feed( 'rss2' ) );
	}

	public function test_pingbacks_are_off_and_the_rest_of_xmlrpc_stays() {
		$methods = apply_filters( 'xmlrpc_methods', array( 'pingback.ping' => 'a', 'pingback.extensions.getPingbacks' => 'b', 'wp.getPosts' => 'c' ) );

		$this->assertSame( array( 'wp.getPosts' => 'c' ), $methods );
		$this->assertTrue( apply_filters( 'xmlrpc_enabled', true ) );
		$this->assertSame( array( 'Other' => '1' ), apply_filters( 'wp_headers', array( 'X-Pingback' => 'x', 'Other' => '1' ) ) );
	}

	public function test_a_site_can_have_pingbacks_again() {
		add_filter( 'devbase/public_exposure/pingbacks', '__return_true' );

		$this->assertArrayHasKey( 'pingback.ping', apply_filters( 'xmlrpc_methods', array( 'pingback.ping' => 'a' ) ) );
		$this->assertArrayHasKey( 'X-Pingback', apply_filters( 'wp_headers', array( 'X-Pingback' => 'x' ) ) );
	}
}
