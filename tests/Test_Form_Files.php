<?php
// Covers file fields: the check each file goes through (inc/helpers/forms/files.php), and what happens to it once the
// submission is accepted: the private folder, signed links, the email and the webhook, deletion (inc/forms/files.php).
// Above all: a refused submission leaves no file, and a file is never opened without a valid link or an administrator.

class Test_Form_Files extends WP_UnitTestCase {

	private $tmp = array();

	public function set_up() {
		parent::set_up();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		add_filter( 'devbase/forms/accept_local_file', '__return_true' );
		add_filter( 'devbase/forms/rate_limit', function () { return array( 'max' => 0 ); } );
		// Never the site's own uploads: these tests empty the folder.
		add_filter( 'upload_dir', function ( $dir ) {
			$dir['basedir'] = get_temp_dir() . 'devbase-form-files-tests';
			$dir['path']    = $dir['basedir'] . $dir['subdir'];
			return $dir;
		} );
		$this->empty_folder();
	}

	public function tear_down() {
		array_map( function ( $path ) { if ( is_file( $path ) ) { unlink( $path ); } }, $this->tmp );
		$this->empty_folder();
		delete_field( 'destinations', 'option' );
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tear_down();
	}

	private function empty_folder() {
		foreach ( $this->kept() as $path ) {
			unlink( $path );
		}
	}

	/** The files now in the private folder. */
	private function kept() {
		return array_values( array_filter( (array) glob( devbase_form_files_dir() . '/*' ), function ( $path ) { return 'index.php' !== basename( $path ); } ) );
	}

	private function jpeg( $insert = '' ) {
		$image = imagecreatetruecolor( 40, 20 );
		ob_start();
		imagejpeg( $image );
		$data = ob_get_clean();
		return substr( $data, 0, 2 ) . $insert . substr( $data, 2 );
	}

	/** An EXIF block (little endian) with an orientation and a recognisable text. */
	private function exif( $orientation ) {
		$tiff = "II\x2A\0\x08\0\0\0" . "\x01\0" . "\x12\x01\x03\0\x01\0\0\0" . pack( 'v', $orientation ) . "\0\0" . "\0\0\0\0" . 'GPS-SECRET';
		return "\xFF\xE1" . pack( 'n', 8 + strlen( $tiff ) ) . "Exif\0\0" . $tiff;
	}

	/** $_FILES for photos[], from name => bytes. */
	private function sent( array $files, $field = 'photos' ) {
		$out = array( 'name' => array(), 'type' => array(), 'tmp_name' => array(), 'error' => array(), 'size' => array() );
		foreach ( $files as $name => $bytes ) {
			$path = '';
			if ( is_string( $bytes ) ) {
				$path        = tempnam( sys_get_temp_dir(), 'dbf' );
				$this->tmp[] = $path;
				file_put_contents( $path, $bytes );
			}
			$out['name'][]     = $name;
			$out['type'][]     = 'image/jpeg'; // what the browser claims is never believed
			$out['tmp_name'][] = $path;
			$out['error'][]    = is_int( $bytes ) ? $bytes : UPLOAD_ERR_OK;
			$out['size'][]     = is_string( $bytes ) ? strlen( $bytes ) : 0;
		}
		return array( $field => $out );
	}

	private function submit( array $files, array $spec = array(), array $data = array(), array $extra = array() ) {
		return devbase_form_submit( 'devbase_test_form', array_merge( array(
			'data'   => array_merge( array( '_devbase_form_nonce' => wp_create_nonce( 'devbase_form_devbase_test_form' ), 'email' => 'ada@example.org' ), $data ),
			'files'  => $files,
			'fields' => array(
				'email'  => array( 'label' => 'Email', 'sanitize' => 'sanitize_email' ),
				'photos' => array_merge( array( 'label' => 'Photos', 'type' => 'file', 'max_files' => 3 ), $spec ),
			),
		), $extra ) );
	}

	private function submission() {
		$posts = get_posts( array( 'post_type' => 'form_data', 'post_status' => 'any', 'numberposts' => -1 ) );
		return $posts ? $posts[0]->ID : 0;
	}

	private function content( $post_id ) {
		return json_decode( get_post_meta( $post_id, 'content', true ), true );
	}

	private function assertRefused( array $result, $field = 'photos' ) {
		$this->assertSame( 422, $result['status'] );
		$this->assertSame( $field, $result['data']['field'] );
		$this->assertNotSame( '', $result['data']['message'] );
		$this->assertSame( 0, $this->submission() );
		$this->assertSame( array(), $this->kept() );
	}

	// --- accepted -------------------------------------------------------------------------------

	public function test_files_are_kept_under_random_names_and_listed_in_the_submission() {
		$result = $this->submit( $this->sent( array( 'Kim at home.jpg' => $this->jpeg(), 'two.jpg' => $this->jpeg() ) ) );
		$this->assertSame( 200, $result['status'] );

		$photos = $this->content( $this->submission() )['photos'];
		$this->assertSame( 'Photos', $photos['aria_label'] );
		$this->assertSame( array( 'Kim-at-home.jpg', 'two.jpg' ), $photos['value'] );
		$this->assertSame( array( 'id', 'key', 'name', 'type', 'size' ), array_keys( $photos['files'][0] ) );
		$this->assertCount( 2, $this->kept() );

		foreach ( $photos['files'] as $file ) {
			$this->assertMatchesRegularExpression( '/^[a-f0-9]{40}$/', $file['key'] );
			$this->assertSame( $file['size'], filesize( devbase_form_file_path( $file['key'] ) ) );
		}
	}

	public function test_no_file_is_an_empty_list() {
		$this->assertTrue( $this->submit( array() )['success'] );
		$photos = $this->content( $this->submission() )['photos'];
		$this->assertSame( array(), $photos['value'] );
		$this->assertSame( array(), $photos['files'] );
	}

	public function test_a_single_file_input_works_too() {
		$files = $this->sent( array( 'a.jpg' => $this->jpeg() ) );
		$files = array( 'photos' => array_map( function ( $list ) { return $list[0]; }, $files['photos'] ) );
		$this->assertTrue( $this->submit( $files )['success'] );
		$this->assertCount( 1, $this->kept() );
	}

	public function test_a_file_for_a_field_the_form_does_not_have_is_ignored() {
		$this->assertTrue( $this->submit( $this->sent( array( 'a.jpg' => $this->jpeg() ), 'other' ) )['success'] );
		$this->assertSame( array(), $this->kept() );
	}

	public function test_a_pdf_is_accepted_only_where_the_form_says_so() {
		$pdf = array( 'cv.pdf' => "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n" );
		$this->assertRefused( $this->submit( $this->sent( $pdf ) ) );
		$this->assertTrue( $this->submit( $this->sent( $pdf ), array( 'accept' => array( 'images', 'pdf' ) ) )['success'] );
	}

	// --- refused --------------------------------------------------------------------------------

	public function test_what_is_not_an_image_is_refused_whatever_its_name() {
		foreach ( array(
			'shell.php'     => '<?php echo 1;',
			'shell.jpg'     => '<?php echo 1;',
			'page.html'     => '<html><script>1</script></html>',
			'drawing.svg'   => '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>',
			'photo.jpg.php' => $this->jpeg(),
			'cut.jpg'       => substr( $this->jpeg(), 0, 30 ),
			'empty.jpg'     => '',
		) as $name => $bytes ) {
			$this->assertRefused( $this->submit( $this->sent( array( $name => $bytes ) ) ) );
		}
	}

	public function test_a_form_cannot_accept_what_can_run() {
		$this->assertSame( array(), devbase_form_file_spec( array( 'accept' => array( 'svg', 'php', 'html', 'js', 'htaccess' ) ) )['types'] );
	}

	public function test_too_many_too_large_and_missing_are_refused() {
		$this->assertRefused( $this->submit( $this->sent( array( 'a.jpg' => $this->jpeg(), 'b.jpg' => $this->jpeg() ) ), array( 'max_files' => 1 ) ) );
		$this->assertRefused( $this->submit( $this->sent( array( 'a.jpg' => $this->jpeg() ) ), array( 'max_size' => 0.0001 ) ) );
		$this->assertRefused( $this->submit( $this->sent( array( 'a.jpg' => UPLOAD_ERR_INI_SIZE ) ) ) );
		$this->assertRefused( $this->submit( $this->sent( array( 'a.jpg' => UPLOAD_ERR_PARTIAL ) ) ) );
		$this->assertRefused( $this->submit( $this->sent( array( '' => UPLOAD_ERR_NO_FILE ) ), array( 'required' => true ) ) );
	}

	public function test_one_bad_file_refuses_them_all() {
		$this->assertRefused( $this->submit( $this->sent( array( 'a.jpg' => $this->jpeg(), 'b.jpg' => 'no' ) ) ) );
	}

	public function test_a_path_that_is_not_an_upload_is_refused() {
		remove_filter( 'devbase/forms/accept_local_file', '__return_true' );
		$this->assertRefused( $this->submit( $this->sent( array( 'a.jpg' => $this->jpeg() ) ) ) );
	}

	public function test_a_blocked_or_unstored_submission_leaves_no_file() {
		$files = $this->sent( array( 'a.jpg' => $this->jpeg() ) );
		$this->assertSame( 403, $this->submit( $files, array(), array( '_devbase_form_nonce' => 'x' ) )['status'] );
		$this->assertTrue( $this->submit( $files, array(), array(), array( 'before_log' => '__return_false' ) )['success'] );
		$this->assertTrue( $this->submit( $files, array(), array( devbase_form_honeypot_name() => 'x' ) )['success'] );
		$this->assertSame( array(), $this->kept() );
	}

	public function test_a_form_with_its_own_handler_does_not_store_a_refused_file() {
		$content = devbase_form_build_content( array(), array( 'photos' => array( 'type' => 'file', 'label' => 'P' ) ), $this->sent( array( 'a.jpg' => 'no' ) ) );
		$this->assertNotEmpty( $content['photos']['error'] );
		$this->assertFalse( devbase_form_log_submission( 'devbase_test_form', $content, array( '_devbase_form_nonce' => wp_create_nonce( 'devbase_form_devbase_test_form' ) ) ) );
	}

	// --- what a photo says about its author -------------------------------------------------------

	public function test_the_place_is_removed_and_the_orientation_kept() {
		$bytes = $this->jpeg( $this->exif( 6 ) . "\xFF\xFE\0\x0AGPS-NOTE" ) . 'GPS-AFTER-THE-END';
		$this->assertStringContainsString( 'GPS-', $bytes );
		$this->assertTrue( $this->submit( $this->sent( array( 'a.jpg' => $bytes ) ) )['success'] );

		$clean = file_get_contents( $this->kept()[0] );
		$this->assertStringNotContainsString( 'GPS-', $clean );
		$this->assertSame( array( 40, 20 ), array_slice( getimagesize( $this->kept()[0] ), 0, 2 ) );
		$this->assertNotFalse( imagecreatefromstring( $clean ) );

		if ( function_exists( 'exif_read_data' ) ) {
			$this->assertSame( 6, exif_read_data( $this->kept()[0] )['Orientation'] );
		}
	}

	public function test_png_and_webp_are_cleaned_and_still_open() {
		$image = imagecreatetruecolor( 40, 20 );
		ob_start();
		imagepng( $image );
		$png  = ob_get_clean();
		$text = 'tEXt' . "Comment\0GPS-SECRET";
		$png  = substr( $png, 0, 33 ) . pack( 'N', strlen( $text ) - 4 ) . $text . pack( 'N', crc32( $text ) ) . substr( $png, 33 );
		ob_start();
		imagewebp( $image );
		$webp  = ob_get_clean();
		$webp .= 'EXIF' . pack( 'V', 10 ) . 'GPS-SECRET';
		$webp  = 'RIFF' . pack( 'V', strlen( $webp ) - 8 ) . substr( $webp, 8 );

		foreach ( array( devbase_form_clean_png( $png ), devbase_form_clean_webp( $webp ) ) as $clean ) {
			$this->assertStringNotContainsString( 'GPS-', $clean );
			$this->assertNotFalse( imagecreatefromstring( $clean ) );
		}
	}

	// --- links ----------------------------------------------------------------------------------

	public function test_who_may_open_a_file() {
		$this->submit( $this->sent( array( 'a.jpg' => $this->jpeg() ) ) );
		$post = $this->submission();
		$id   = devbase_form_submission_files( $post )[0]['id'];
		$then = time() + 100;
		$key  = devbase_form_file_signature( $post, $id, $then );
		$old  = time() - 1;

		$this->assertSame( 'signed', devbase_form_file_access( $post, $id, $then, $key ) );
		$this->assertSame( '', devbase_form_file_access( $post, $id, $then + 1, $key ), 'The date is part of the signature.' );
		$this->assertSame( '', devbase_form_file_access( $post + 1, $id, $then, $key ) );
		$this->assertSame( '', devbase_form_file_access( $post, str_repeat( 'a', 40 ), $then, $key ) );
		$this->assertSame( '', devbase_form_file_access( $post, $id, 0, '' ) );
		$this->assertSame( 'expired', devbase_form_file_access( $post, $id, $old, devbase_form_file_signature( $post, $id, $old ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', devbase_form_file_access( $post, $id, 0, '' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 'admin', devbase_form_file_access( $post, $id, 0, '' ) );
	}

	public function test_a_key_never_leaves_the_folder() {
		foreach ( array( '../../../wp-config.php', '', 'index.php', str_repeat( 'a', 39 ) . '/', str_repeat( 'A', 40 ), str_repeat( 'a', 40 ) . "\n/" ) as $id ) {
			$this->assertSame( '', devbase_form_file_path( $id ) );
		}
	}

	// --- delivery -------------------------------------------------------------------------------

	/** Sends one submission with a photo to a destination of this type; returns what went out. */
	private function deliver( $type, array $files ) {
		update_field( 'destinations', array( array( 'label' => 'D', 'type' => $type, 'to_email' => 'office@example.org', 'url' => 'https://example.test/hook', 'apply_to' => array( 'devbase_test_form' ) ) ), 'option' );
		$out  = array();
		$http = function ( $pre, $args, $url ) use ( &$out ) {
			if ( 'https://example.test/hook' === $url ) { $out[] = json_decode( $args['body'], true ); }
			return array( 'response' => array( 'code' => 200 ), 'body' => '', 'headers' => array(), 'cookies' => array() );
		};
		$mail = function ( $pre, $args ) use ( &$out ) { $out[] = $args; return true; };
		add_filter( 'pre_http_request', $http, 10, 3 );
		add_filter( 'pre_wp_mail', $mail, 99, 2 );
		$this->submit( $files );
		remove_filter( 'pre_http_request', $http, 10 );
		remove_filter( 'pre_wp_mail', $mail, 99 );
		return $out;
	}

	private function assertLinkOpens( $url, $post ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		$this->assertSame( 'signed', devbase_form_file_access( (int) $args['s'], $args['f'], (int) $args['e'], $args['k'] ) );
		$this->assertSame( $post, (int) $args['s'] );
		$this->assertEqualsWithDelta( time() + 30 * DAY_IN_SECONDS, (int) $args['e'], 5 );
	}

	public function test_the_webhook_gets_one_entry_per_file_and_value_stays_a_list() {
		$out    = $this->deliver( 'webhook', $this->sent( array( 'a.jpg' => $this->jpeg(), 'b.jpg' => $this->jpeg() ) ) );
		$photos = $out[0]['data']['photos'];
		$this->assertCount( 1, $out );
		$this->assertSame( array( 'aria_label' => 'Email', 'value' => 'ada@example.org' ), $out[0]['data']['email'], 'Other fields are sent as before.' );
		$this->assertCount( 2, $photos['files'] );
		$this->assertSame( array( 'name', 'type', 'size', 'url' ), array_keys( $photos['files'][0] ) );
		$this->assertSame( 'image/jpeg', $photos['files'][0]['type'] );
		$this->assertSame( array_column( $photos['files'], 'url' ), $photos['value'] );
		$this->assertLinkOpens( $photos['value'][1], $this->submission() );
	}

	public function test_no_link_tells_where_the_file_is_kept() {
		$sent = $this->deliver( 'webhook', $this->sent( array( 'a.jpg' => $this->jpeg() ) ) );
		$file = devbase_form_submission_files( $this->submission() )[0];
		$this->assertStringNotContainsString( $file['key'], wp_json_encode( $sent ) );
		$this->assertStringNotContainsString( $file['key'], devbase_form_file_url( $this->submission(), $file['id'] ) );
		$this->assertStringNotContainsString( $file['key'], devbase_form_files_html( $this->submission(), $this->content( $this->submission() )['photos'] ) );
	}

	public function test_the_webhook_gets_empty_lists_when_no_file_was_sent() {
		$photos = $this->deliver( 'webhook', array() )[0]['data']['photos'];
		$this->assertSame( array(), $photos['files'] );
		$this->assertSame( array(), $photos['value'] );
	}

	public function test_the_email_has_a_button_per_file_and_no_attachment() {
		$mail = $this->deliver( 'smtp', $this->sent( array( 'a.jpg' => $this->jpeg(), 'b.jpg' => $this->jpeg() ) ) )[0];
		$this->assertSame( 2, preg_match_all( '/<a href="([^"]+devbase_form_file[^"]+)"/', $mail['message'], $links ) );
		$this->assertStringContainsString( 'a.jpg', $mail['message'] );
		$this->assertEmpty( $mail['attachments'] );
		$this->assertLinkOpens( html_entity_decode( $links[1][0], ENT_QUOTES ), $this->submission() );
	}

	// --- deletion and the Media Library ------------------------------------------------------------

	public function test_files_go_with_the_submission_and_stay_while_it_is_in_the_trash() {
		$this->submit( $this->sent( array( 'a.jpg' => $this->jpeg() ) ) );
		wp_trash_post( $this->submission() );
		$this->assertCount( 1, $this->kept() );

		$this->submit( $this->sent( array( 'b.jpg' => $this->jpeg() ) ) );
		$this->assertCount( 2, $this->kept() );
		$erased = devbase_forms_privacy_erase( 'ada@example.org' );
		$this->assertTrue( $erased['items_removed'] );
		foreach ( get_posts( array( 'post_type' => 'form_data', 'post_status' => 'trash' ) ) as $post ) {
			wp_delete_post( $post->ID, true );
		}
		$this->assertSame( array(), $this->kept() );
	}

	public function test_a_copy_in_the_media_library_is_made_once_and_outlives_the_submission() {
		$this->submit( $this->sent( array( 'a.jpg' => $this->jpeg() ) ) );
		$post = $this->submission();
		$id   = devbase_form_submission_files( $post )[0]['id'];
		$copy = devbase_form_file_to_media( $post, $id );
		$this->assertIsInt( $copy );
		$this->assertSame( $copy, devbase_form_file_to_media( $post, $id ) );
		$this->assertWPError( devbase_form_file_to_media( $post, str_repeat( 'a', 40 ) ) );

		wp_delete_post( $post, true );
		$this->assertSame( array(), $this->kept() );
		$this->assertFileExists( get_attached_file( $copy ) );
		wp_delete_attachment( $copy, true );
	}

	public function test_the_submission_screens_show_the_files() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->submit( $this->sent( array( 'a.jpg' => $this->jpeg() ) ) );
		$id = devbase_form_submission_files( $this->submission() )[0]['id'];

		ob_start();
		devbase_app_render_submission( $this->submission() );
		devbase_forms_render_submission_meta_box( get_post( $this->submission() ) );
		$html = ob_get_clean();
		$this->assertGreaterThanOrEqual( 4, substr_count( $html, 'f=' . $id ) );
		$this->assertStringNotContainsString( '&k=', $html, 'The screens print no link that works for others.' );
		$this->assertStringNotContainsString( '&#038;k=', $html );
	}

	public function test_the_input_carries_the_limits() {
		$html = devbase_form_file_input( 'photos', array( 'max_files' => 5 ), array( 'id' => 'p"x' ) );
		$this->assertStringContainsString( 'name="photos[]"', $html );
		$this->assertStringContainsString( ' multiple', $html );
		$this->assertStringNotContainsString( ' required', $html );
		$this->assertStringContainsString( 'image/jpeg', $html );
		$this->assertStringContainsString( 'id="p&quot;x"', $html );
	}
}
